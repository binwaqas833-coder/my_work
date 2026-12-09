<?php
/**
 * payment_helper.php
 * -------------------------------------------------------------
 * Mantiki YA PAMOJA ya "malipo yamekamilika -> tengeneza voucher -> panda
 * MikroTik -> auto-login". Inaitwa na WATATU:
 *   1. snippe_webhook.php       - Snippe wanatuambia malipo yamekamilika
 *   2. check_payment_status.php - poll ya ukurasa wa mteja (KINGA, endapo
 *      webhook itapotea njiani)
 *   3. retry_payment.php        - admin abonyeza "Kukamilisha"
 *
 * Ulinzi wa claimed_at ni MUHIMU: webhook na poll zinaweza kufika sekunde
 * moja, na Snippe hujaribu webhook mara 5. Vocha inatengenezwa MARA MOJA tu.
 *
 * MUHIMU (MULTI-ROUTER): txn (payment_transactions) sasa ina router_id
 * yake yenyewe (iliyowekwa na lipia.php) - hii ndiyo chanzo cha ukweli
 * cha "vocha hii inaenda router ipi", SIYO tena "router ya kwanza ya
 * user huyu" kama ilivyokuwa awali.
 *
 * ── SHERIA MUHIMU KULIKO ZOTE HAPA (2026-09-04) ──
 * PESA IKISHAINGIA, MUAMALA HAUWEZI KAMWE KUWA 'failed'.
 *
 * Tarehe 2026-09-04 mteja alilipa TZS 1,000, Snippe wakapokea pesa,
 * lakini router ya reseller haikufikika kwenye tunnel. Mfumo uliweka
 * 'failed' - na kwa sababu completeVoucherPayment() inarudi mapema
 * kwa rekodi ya 'failed', hakuna kilichojaribu tena hata router
 * ilipofikika. Mteja alipoteza pesa kimya kimya.
 *
 * Sasa kuna hali ya kati: 'paid_pending_voucher' = "amelipa, vocha
 * bado". Ni DENI. retry_pending_vouchers.php inaendelea kujaribu
 * mpaka vocha itoke, na admin anaarifiwa ikichukua muda mrefu.
 *
 * Hivyo, unapoongeza tawi jipya la kushindwa hapa chini, jiulize swali
 * MOJA: "je pesa ya mteja tayari ipo kwa gateway?"
 *   NDIYO -> markTransactionPaidPendingVoucher()   (itajaribiwa tena)
 *   HAPANA -> markTransactionFailed()              (mwisho wa safari)
 * -------------------------------------------------------------
 */

require_once 'routeros_api.class.php';
require_once 'mikrotik_helper.php';   // toleo JIPYA (multi-router)
require_once 'error_logger.php';
require_once 'balance_helper.php';    // ada ya 3.8% - CHANZO KIMOJA cha ukweli
require_once 'snippe_client.php';     // snippePaymentStatus() - lango la uthibitisho
require_once 'payment_proof.php';     // LANGO: hakuna mkopo bila uthibitisho

/**
 * Kamilisha malipo ya "pending" transaction: tengeneza voucher ya kipekee,
 * ipandishe MikroTik (router iliyohifadhiwa kwenye txn), fanya auto-login
 * kama mac/ip zipo, kisha sasisha rekodi za payment_transactions na vouchers.
 *
 * @param string $uthibitisho LAZIMA - UTHIBITISHO_* inayoeleza pesa
 *        imethibitishwaje. Angalia kwaniniHatuwezikukopesha().
 */
function completeVoucherPayment($conn, $transaction_id, string $uthibitisho)
{
    $t_stmt = $conn->prepare("SELECT * FROM payment_transactions WHERE transaction_id = ? LIMIT 1");
    $t_stmt->bind_param("s", $transaction_id);
    $t_stmt->execute();
    $txn = $t_stmt->get_result()->fetch_assoc();
    $t_stmt->close();

    if (!$txn) {
        return ['status' => 'failed', 'voucher_code' => null, 'message' => 'Transaction haipo.'];
    }

    if ($txn['status'] === 'completed') {
        return ['status' => 'completed', 'voucher_code' => $txn['voucher_code'], 'message' => 'Malipo yamekamilika.'];
    }
    if ($txn['status'] === 'failed') {
        // 'failed' sasa ina maana MOJA: hakuna pesa iliyopokelewa.
        // Muamala uliolipiwa hauwezi kufika hapa (angalia maelezo ya juu).
        return ['status' => 'failed', 'voucher_code' => null, 'message' => 'Malipo yalishindikana.'];
    }
    if ($txn['status'] === 'duplicate') {
        // Rekodi hii inaelekeza kwenye malipo ambayo tayari yametolewa
        // vocha kupitia muamala mwingine. Mteja ANA vocha yake - tunamrudishia
        // ile ile, siyo kumtengenezea nyingine.
        return ['status'       => 'duplicate',
                'voucher_code' => voucherYaMalipoYaleYale($conn, $txn['gateway_reference']),
                'message'      => 'Malipo haya tayari yametolewa vocha.'];
    }

    // ── LANGO: HAKUNA MKOPO BILA UTHIBITISHO ──
    // Kuanzia hapa chini kila njia inaelekea kwenye kumkopesha mmiliki,
    // hivyo hapa ndipo tunasimama. Kukataa kunaandikwa kwenye error_logs
    // kwa sababu ni jaribio la kutengeneza pesa, siyo kosa la kawaida.
    $kosa_la_lango = kwaniniHatuwezikukopesha($txn, $uthibitisho);
    if ($kosa_la_lango !== '') {
        logSystemError($conn, 'payment_helper.php',
            'LANGO LA UTHIBITISHO limekataa kumkopesha mmiliki: ' . $kosa_la_lango,
            ['user_id'   => (int)($txn['user_id'] ?? 0),
             'router_id' => (int)($txn['router_id'] ?? 0),
             'context'   => ['transaction_id'    => $transaction_id,
                             'gateway_reference' => $txn['gateway_reference'] ?? '',
                             'hali'              => $txn['status'],
                             'uthibitisho'       => $uthibitisho]]);

        return ['status' => 'failed', 'voucher_code' => null,
                'message' => 'Malipo haya hayakuthibitishwa, hivyo vocha haiwezi kutolewa.'];
    }

    // ── MALIPO MAMOJA YA GATEWAY = VOCHA MOJA = MKOPO MMOJA ──
    // (2026-09-18) Mteja anapobonyeza "Lipa" mara mbili, lipia.php ilikuwa
    // inatengeneza rekodi MBILI - lakini Snippe hawaanzishi malipo mapya kwa
    // namba na kiasi kile kile ndani ya sekunde ~90: wanarudisha reference
    // ILE ILE. Rekodi zetu mbili zikaelekeza kwenye MALIPO MAMOJA, zote
    // zikakamilika (moja kwa webhook, nyingine kwa poll), na reseller
    // akalipwa MARA MBILI kwa pesa iliyotoka MARA MOJA.
    //
    // Ulinzi wa claimed_at hapa chini HAUTOSHI: unalinda rekodi MOJA
    // isishughulikiwe na watu wawili, siyo MALIPO MOJA yasitengeneze vocha
    // mbili kupitia rekodi tofauti.
    //
    // gateway_payment_claims ina PRIMARY KEY juu ya gateway_reference,
    // hivyo INSERT inafanikiwa kwa muamala MMOJA tu kwa kila malipo halisi.
    // Tunaidai KABLA ya kutengeneza vocha - siyo baada - ili aliyeshindwa
    // asiwahi kugusa MikroTik wala salio.
    if (!empty($txn['gateway_reference'])) {
        $mmiliki = daiMalipoYaGateway($conn, $txn['gateway_reference'], $transaction_id);

        if ($mmiliki !== $transaction_id) {
            // Muamala MWINGINE tayari ameyadai malipo haya.
            markTransactionDuplicate($conn, $transaction_id, $mmiliki);
            return ['status'       => 'duplicate',
                    'voucher_code' => voucherYaMalipoYaleYale($conn, $txn['gateway_reference']),
                    'message'      => 'Malipo haya tayari yametolewa vocha.'];
        }
    }

    // ── ULINZI DHIDI YA VOCHA MBILI KWA MALIPO MAMOJA ──
    // Webhook ya gateway na poll ya ukurasa wa mteja zinaweza kufika
    // SEKUNDE MOJA. Bila ulinzi, zote mbili zingeona 'pending' na kila
    // moja ingetengeneza vocha yake - mteja mmoja, vocha mbili, hasara
    // kwa reseller. UPDATE ya masharti hapa chini inafanikiwa kwa MMOJA
    // tu (MySQL inaifanya atomic); mwingine anaona affected_rows = 0.
    //
    // 'paid_pending_voucher' inaruhusiwa kudaiwa pia: ndiyo hasa hali
    // ambayo cron ya kujaribu tena inaikuta, na ulinzi ule ule wa
    // claimed_at unaizuia isigongane na poll ya mteja.
    $claim = $conn->prepare(
        "UPDATE payment_transactions SET claimed_at = NOW()
         WHERE transaction_id = ?
           AND status IN ('pending','paid_pending_voucher')
           AND claimed_at IS NULL"
    );
    $claim->bind_param("s", $transaction_id);
    $claim->execute();
    $nimeidai = ($claim->affected_rows === 1);
    $claim->close();

    if (!$nimeidai) {
        // Mwingine anaishughulikia SASA HIVI. Poll ijayo ya mteja itaona
        // 'completed' pindi atakapomaliza.
        return ['status' => 'pending', 'voucher_code' => null, 'message' => 'Malipo yanachakatwa...'];
    }

    // Kuanzia hapa tunajua PESA IMEINGIA (mwitaji - webhook, poll, au cron -
    // amethibitisha na gateway kabla ya kutuita). Kila njia ya kutoka chini
    // ni ama 'completed' ama 'paid_pending_voucher'; hakuna 'failed'.

    $user_id      = (int)$txn['user_id'];
    $router_id    = (int)($txn['router_id'] ?? 0);
    $package_type = $txn['package_type'];

    if ($router_id <= 0) {
        // Data mbovu - cron haiwezi kuitatua yenyewe, lakini pesa IPO.
        // Inabaki 'paid_pending_voucher' ili ionekane kwenye orodha ya
        // madeni na admin aingilie kwa mkono (siyo kufichwa kama 'failed').
        markTransactionPaidPendingVoucher($conn, $transaction_id, 'Router haijulikani kwenye transaction hii.');
        logSystemError($conn, 'payment_helper.php', "Transaction {$transaction_id} haina router_id.", ['user_id' => $user_id]);
        return ['status' => 'paid_pending_voucher', 'voucher_code' => null, 'message' => 'Router haijulikani kwenye transaction hii.'];
    }

    // Tariff HALISI - sasa kwa router_id (chanzo cha ukweli)
    $t2 = $conn->prepare("SELECT * FROM tariffs WHERE router_id = ? AND package_type = ? LIMIT 1");
    $t2->bind_param("is", $router_id, $package_type);
    $t2->execute();
    $tariff = $t2->get_result()->fetch_assoc();
    $t2->close();

    if (!$tariff) {
        // Reseller amefuta/kubadilisha tariff kati ya mteja kulipa na vocha
        // kutolewa. Ni tatizo linaloweza kurekebishwa (arudishe tariff), na
        // pesa tayari ipo - hivyo ni deni, siyo 'failed'.
        markTransactionPaidPendingVoucher($conn, $transaction_id, 'Kifurushi hakipatikani tena.');
        logSystemError($conn, 'payment_helper.php',
            "Tariff '{$package_type}' haipo tena kwa router_id={$router_id} - vocha ya {$transaction_id} imekwama.",
            ['user_id' => $user_id, 'router_id' => $router_id]);
        return ['status' => 'paid_pending_voucher', 'voucher_code' => null, 'message' => 'Kifurushi hakipatikani tena.'];
    }

    $duration_days = (int)$tariff['duration_days'];
    $profile_name  = $tariff['profile_name'];

    do {
        $voucher_code = random_int(100000, 999999);
        $chk = $conn->query("SELECT id FROM vouchers WHERE voucher_code='$voucher_code' AND user_id='$user_id' LIMIT 1");
    } while ($chk && $chk->num_rows > 0);

    // Unganisha na router SAHIHI (iliyohifadhiwa kwenye txn, siyo "ya kwanza tuliyoipata")
    // HII NDIYO SEHEMU ILIYOPOTEZA PESA YA MTEJA TAREHE 2026-09-04.
    // Router chini = tatizo LETU la muda, siyo mteja kushindwa kulipa.
    $API = getMikrotikConnection($router_id, $user_id, $conn);
    if (!$API) {
        markTransactionPaidPendingVoucher($conn, $transaction_id, 'Router ya mtoa huduma haipatikani.');
        return ['status' => 'paid_pending_voucher', 'voucher_code' => null,
                'message' => 'Malipo yamepokelewa. Vocha itatolewa router itakaporudi.'];
    }

    $limit_uptime = ($duration_days >= 1) ? ($duration_days . "d") : "1h";
    $add_response = addHotspotUserToMikrotik($API, $voucher_code, $voucher_code, $profile_name, ['limit-uptime' => $limit_uptime]);

    if (isset($add_response['!trap'])) {
        $API->disconnect();
        // Tunaunganika na router lakini imekataa amri (mfano profile
        // haipo, au user amejaa). Bado ni tatizo la router - pesa ipo.
        $sababu_trap = $add_response['!trap'][0]['message'] ?? '';
        markTransactionPaidPendingVoucher($conn, $transaction_id, 'Imeshindikana kupandisha MikroTik.');
        logSystemError($conn, 'payment_helper.php',
            "MikroTik imekataa kuunda hotspot user kwa {$transaction_id}: " . ($sababu_trap ?: 'hakuna maelezo'),
            ['user_id' => $user_id, 'router_id' => $router_id,
             'context' => ['profile' => $profile_name, 'trap' => $sababu_trap]]);
        return ['status' => 'paid_pending_voucher', 'voucher_code' => null,
                'message' => 'Malipo yamepokelewa. Vocha inaandaliwa.'];
    }

    $mikrotik_synced   = 1;
    $login_imefanikiwa = false;

    if (!empty($txn['client_mac']) && !empty($txn['client_ip'])) {
        $login_response = loginHotspotUser($API, $voucher_code, $voucher_code, $txn['client_mac'], $txn['client_ip']);
        if (!isset($login_response['!trap'])) {
            $login_imefanikiwa = true;
        }
    }
    $API->disconnect();

    $status_voucher  = $login_imefanikiwa ? 'used' : 'unused';
    $mtandao_wa_simu = tambuaMtandaoWaSimuHelper($txn['phone']);

    $ins = $conn->prepare("
        INSERT INTO vouchers
            (user_id, router_id, phone, mac_address, voucher_code, package_type, price, duration_days,
             mikrotik_profile, status, payment_method, type, mikrotik_synced, transaction_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'paid', ?, ?)
    ");
    $ins->bind_param(
        "iissssdisssis",
        $user_id, $router_id, $txn['phone'], $txn['client_mac'], $voucher_code, $package_type, $tariff['price'], $duration_days,
        $profile_name, $status_voucher, $mtandao_wa_simu, $mikrotik_synced, $transaction_id
    );
    $ins->execute();
    $voucher_db_id = $conn->insert_id;
    $ins->close();

    if ($login_imefanikiwa) {
        $conn->query("UPDATE vouchers SET expiry_date = DATE_ADD(NOW(), INTERVAL $duration_days DAY), last_login_at = NOW() WHERE id = $voucher_db_id");
    }

    // ── ADA YA SNIPPE (2.5%) INAKOKOTOLEWA HAPA, MARA MOJA TU ──
    // Hii ndiyo sehemu PEKEE inayogeuza gross kuwa net. cash_out.php
    // inasoma net_amount hii kama ilivyo - HAIKATI asilimia mara ya pili.
    // SIYO faida ya Tech5G: ni gharama halisi ya Snippe inayopitishwa
    // kwa mmiliki wa router. (Angalia balance_helper.php.)
    $gross = (float)$txn['amount'];
    $fee   = calculateTransactionFee($gross);
    $net   = calculateNetAmount($gross);
    $fee_p = GATEWAY_FEE_PERCENT;

    // next_attempt_at inafutwa: deni limelipwa, cron isiiguse tena.
    // fail_reason inafutwa pia - vinginevyo sababu ya jaribio lililoshindwa
    // ingebaki ikionekana kwenye rekodi iliyofanikiwa.
    //
    // try/catch: uq_completed_gateway_ref inaweza kukataa UPDATE hii endapo
    // reference hii tayari ina muamala 'completed' (hali ambayo claim ya
    // hapo juu inapaswa kuwa imezuia - hivyo ni ishara ya data mbovu, siyo
    // mtiririko wa kawaida). Vocha TAYARI imetengenezwa na kupandishwa
    // router, na mteja anaisubiri; hivyo tunamkabidhi vocha yake na kuacha
    // kelele kwenye error_logs badala ya kumtupia 500 - webhook ikipata 500
    // Snippe huanza mzunguko wa kujaribu tena bila mwisho.
    try {
        $u = $conn->prepare(
            "UPDATE payment_transactions
                SET status='completed', voucher_code=?,
                    fee_percent=?, fee_amount=?, net_amount=?,
                    fail_reason=NULL, next_attempt_at=NULL, updated_at=NOW()
              WHERE transaction_id=?"
        );
        $u->bind_param("sddds", $voucher_code, $fee_p, $fee, $net, $transaction_id);
        $u->execute();
        $u->close();
    } catch (\Throwable $e) {
        logSystemError($conn, 'payment_helper.php',
            "Imeshindikana kuweka {$transaction_id} 'completed': " . $e->getMessage(),
            ['user_id' => $user_id, 'router_id' => $router_id,
             'context' => ['voucher_code' => $voucher_code,
                           'gateway_reference' => $txn['gateway_reference'] ?? '']]);
    }

    // ── SMS YA VOCHA ──
    //
    // HATUA YA MWISHO KWA MAKUSUDI. Vocha imetengenezwa, imepandishwa
    // router, muamala umewekwa 'completed', ada imekokotolewa. Kila
    // kitu cha thamani kimekwisha, hivyo SMS haiwezi kuvunja chochote.
    //
    // KWA NINI HII NI MUHIMU KULIKO SMS ZOTE NYINGINE: kodi ya vocha
    // inaonekana kwenye SKRINI pekee. Mteja akifunga ukurasa, au
    // intaneti ikikatika kabla aione, AMELIPA NA HANA KITU. Hali ya
    // 'paid-pending-voucher' kwenye mfumo huu ni uthibitisho kwamba
    // hilo hutokea. SMS inafanya kodi IREJESHEKE - iko kwenye simu
    // yake, haiwezi kupotea kwa kufunga ukurasa.
    //
    // function_exists(): payment_helper.php HAIPAKII sms_helper.php,
    // kwa makusudi - ni mfumo ule ule wa ppp_helper.php. Majaribio ya
    // njia ya malipo hayahitaji jedwali za SMS, na mfumo unaweza
    // kukimbia bila lango la SMS kabisa. Bila module, hakuna SMS;
    // kuna vocha, ambayo ndiyo muhimu.
    if (function_exists('smsVochaImetolewa')) {
        smsVochaImetolewa($conn, (int) $user_id, (int) $voucher_db_id,
                          $txn['phone'] ?? null, $voucher_code, (int) $duration_days);
    }

    return ['status' => 'completed', 'voucher_code' => $voucher_code, 'message' => 'Malipo yamekamilika.'];
}

/**
 * DAI MALIPO MAMOJA YA GATEWAY KWA NIABA YA MUAMALA MMOJA.
 *
 * Inarudisha transaction_id ya MMILIKI HALALI wa malipo haya - ambaye
 * anaweza kuwa mwitaji mwenyewe (ameshinda, aendelee) au mwingine
 * (mwitaji ni nakala, asimame).
 *
 * KWA NINI JEDWALI TOFAUTI NA SIYO ukaguzi wa kawaida wa SELECT?
 * Kwa sababu SELECT-kisha-INSERT ina mwanya wa mbio: miamala miwili
 * ingeweza kusoma "hakuna aliyedai" kwa wakati mmoja na wote wakaendelea.
 * Tarehe 2026-09-18 tofauti kati ya nyakati mbili za kudai ilikuwa
 * SEKUNDE TATU - mwanya halisi, siyo wa kinadharia. PRIMARY KEY ya
 * MySQL haina mwanya: INSERT ya pili inashindikana, hakuna namna.
 */
function daiMalipoYaGateway($conn, string $gateway_reference, string $transaction_id): string
{
    try {
        $ins = $conn->prepare(
            "INSERT INTO gateway_payment_claims (gateway_reference, transaction_id) VALUES (?, ?)"
        );
        $ins->bind_param("ss", $gateway_reference, $transaction_id);
        $ins->execute();
        $ins->close();

        return $transaction_id;   // tumeshinda - malipo haya ni yetu
    } catch (\Throwable $e) {
        // Duplicate key (1062) = mwingine alishadai. Hitilafu nyingine
        // yoyote ya database tunaichukulia vivyo hivyo: kutokujua ni
        // nani mmiliki ni sababu ya KUSIMAMA, siyo ya kuendelea kutoa
        // vocha ambayo inaweza kuwa ya pili.
        $q = $conn->prepare(
            "SELECT transaction_id FROM gateway_payment_claims WHERE gateway_reference = ? LIMIT 1"
        );
        $q->bind_param("s", $gateway_reference);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();

        return $row['transaction_id'] ?? '';
    }
}

/**
 * Vocha iliyotolewa kwa malipo fulani ya gateway (ya muamala ULIOSHINDA).
 *
 * Mteja aliyelipa MARA MOJA anastahili kuona vocha YAKE, hata kama
 * ukurasa anaoutazama ni wa rekodi ya nakala. Hivyo poll ya rekodi ya
 * nakala inarudisha kodi hii - siyo "hitilafu", wala siyo kodi mpya.
 */
function voucherYaMalipoYaleYale($conn, ?string $gateway_reference): ?string
{
    if (empty($gateway_reference)) {
        return null;
    }

    $q = $conn->prepare(
        "SELECT voucher_code FROM payment_transactions
          WHERE gateway_reference = ? AND status = 'completed' AND voucher_code IS NOT NULL
          LIMIT 1"
    );
    $q->bind_param("s", $gateway_reference);
    $q->execute();
    $row = $q->get_result()->fetch_assoc();
    $q->close();

    return $row['voucher_code'] ?? null;
}

/**
 * REKODI HII NI NAKALA YA MALIPO YALE YALE - haitoi vocha, haiingii
 * kwenye salio.
 *
 * ⚠️ SIYO 'failed'. 'failed' ina maana "mteja HAKULIPA" (angalia
 * markTransactionFailed), na hapa mteja ALILIPA - mara moja tu, na
 * akapata vocha yake kupitia muamala mwenzake. Kuiita 'failed'
 * kungeficha ukweli na kuvuruga ripoti za malipo yaliyoshindikana.
 *
 * net_amount na fee_amount zinawekwa 0: balance_helper.php inahesabu
 * status='completed' pekee, lakini tunazifuta pia ili rekodi isidanganye
 * yeyote anayeisoma moja kwa moja.
 */
function markTransactionDuplicate($conn, string $transaction_id, string $mmiliki): void
{
    $sababu = mb_substr(
        $mmiliki !== ''
            ? "Nakala ya malipo yale yale ya Snippe - vocha ilitolewa kwenye $mmiliki."
            : 'Nakala ya malipo yale yale ya Snippe - vocha ilitolewa kwenye muamala mwingine.',
        0, 255
    );

    $u = $conn->prepare(
        "UPDATE payment_transactions
            SET status='duplicate', fee_amount=0, net_amount=0, fail_reason=?,
                claimed_at=NULL, next_attempt_at=NULL, updated_at=NOW()
          WHERE transaction_id=?
            AND status NOT IN ('completed','duplicate')"
    );
    $u->bind_param("ss", $sababu, $transaction_id);
    $u->execute();
    $u->close();
}

/**
 * PESA IMEPOKELEWA, VOCHA HAIJATOKA - hali ya kati inayojaribiwa tena.
 *
 * Tumia HII (siyo markTransactionFailed) kila tatizo linapokuwa la KWETU:
 * router chini, MikroTik imekataa amri, tariff imefutwa. Mteja amelipa;
 * deni haliwezi kufutwa kwa kuandika 'failed'.
 *
 * BACKOFF: router iliyokufa isipigwe kila dakika 2 milele - ingejaza
 * error_logs na kuchelewesha cron. Muda unaongezeka 2, 4, 8, 16 dakika
 * ... mpaka dakika 30, kisha unabaki hapo. Router ikirudi baada ya saa
 * kadhaa, jaribio linalofuata bado litakuja - hakuna kikomo cha majaribio,
 * kwa sababu hakuna kikomo cha deni.
 *
 * claimed_at inarudishwa NULL: bila hivyo hakuna anayeweza kuudai tena
 * muamala huu (cron wala admin) na ungebaki umekwama milele.
 */
function markTransactionPaidPendingVoucher($conn, $transaction_id, $reason)
{
    $reason = mb_substr((string)$reason, 0, 255);

    // delivery_attempts + 1 inahesabiwa ndani ya SQL ili majaribio ya
    // wakati mmoja (webhook + cron) yasipoteze hesabu ya mwenzake.
    $u = $conn->prepare(
        "UPDATE payment_transactions
            SET status            = 'paid_pending_voucher',
                fail_reason       = ?,
                claimed_at        = NULL,
                delivery_attempts = delivery_attempts + 1,
                next_attempt_at   = DATE_ADD(NOW(), INTERVAL LEAST(POW(2, LEAST(delivery_attempts + 1, 5)), 30) MINUTE),
                updated_at        = NOW()
          WHERE transaction_id = ?
            AND status NOT IN ('completed','duplicate')"
    );
    $u->bind_param("ss", $reason, $transaction_id);
    $u->execute();
    $u->close();
}

/**
 * Weka alama ya kushindikana + SABABU. Sababu inahifadhiwa (fail_reason)
 * ili admin aone kwenye malipo_status.php kwa nini muamala ulikwama,
 * badala ya "failed" tupu isiyoeleza kitu.
 *
 * ⚠️ TUMIA HII PALE TU MTEJA HAKULIPA (amekataa prompt, salio halitoshi,
 * muda umeisha, gateway imesema 'failed'). Kwa tatizo lolote la KWETU
 * baada ya pesa kuingia, tumia markTransactionPaidPendingVoucher().
 *
 * Ulinzi: rekodi iliyokwisha kulipiwa haiwezi kurudishwa 'failed'.
 * 'completed' ni dhahiri; 'paid_pending_voucher' pia inalindwa kwa
 * sababu ni deni lililothibitishwa - webhook ya "failed" iliyochelewa
 * (mfano jaribio la pili la mteja lililoshindwa likifika baada ya la
 * kwanza kufanikiwa) isije ikafuta deni halali.
 *
 * claimed_at inarudishwa NULL ili "Kukamilisha" ya admin iweze kujaribu tena.
 */
function markTransactionFailed($conn, $transaction_id, $reason)
{
    $reason = mb_substr((string)$reason, 0, 255);
    $u = $conn->prepare(
        "UPDATE payment_transactions
         SET status='failed', fail_reason=?, claimed_at=NULL, next_attempt_at=NULL, updated_at=NOW()
         WHERE transaction_id=?
           AND status NOT IN ('completed','paid_pending_voucher','duplicate')"
    );
    $u->bind_param("ss", $reason, $transaction_id);
    $u->execute();
    $u->close();
}

/**
 * Jaribu tena muamala uliokwama (button ya "Kukamilisha" kwenye
 * malipo_status.php). HAITUMII PESA MPYA - inadhania tayari umethibitisha
 * kwenye dashboard ya Snippe kuwa mteja KWELI amelipa.
 *
 * Inafuta claimed_at kwanza: muamala unaweza kuwa umekwama kwa sababu
 * mchakato uliokuwa umeudai ulikufa katikati (mfano PHP timeout wakati
 * router ilikuwa chini), na bila kufuta alama hiyo hakuna anayeweza
 * kuudai tena - ungebaki 'pending' milele.
 */
function retryPaymentTransaction($conn, $transaction_id, int $mtendaji_id = 0)
{
    $t = $conn->prepare(
        "SELECT user_id, router_id, status, amount, voucher_code, gateway_reference
           FROM payment_transactions WHERE transaction_id = ? LIMIT 1"
    );
    $t->bind_param("s", $transaction_id);
    $t->execute();
    $txn = $t->get_result()->fetch_assoc();
    $t->close();

    if (!$txn) {
        return ['status' => 'failed', 'voucher_code' => null, 'message' => 'Transaction haipo.'];
    }

    // Tayari imekamilika - rudisha vocha ile ile. Hakuna mkopo wa pili.
    if ($txn['status'] === 'completed') {
        andikaJaribioLaKurejesha($conn, $transaction_id, $mtendaji_id, $txn,
            'completed', 'tayari ilikuwa imekamilika - hakuna kilichobadilika');
        return ['status' => 'completed', 'voucher_code' => $txn['voucher_code'],
                'message' => 'Malipo yamekamilika.'];
    }

    // ── DENI: pesa ilikwisha thibitishwa, vocha pekee imekwama ──
    // Hapa hakuna haja ya kuuliza gateway tena: hali hii HAIWEKWI bila
    // uthibitisho (markTransactionPaidPendingVoucher huitwa tu baada ya
    // pesa kuingia). Tunaruhusu jaribio la haraka la kutengeneza vocha.
    if ($txn['status'] === 'paid_pending_voucher') {
        $d = $conn->prepare(
            "UPDATE payment_transactions
                SET claimed_at=NULL, next_attempt_at=NULL
              WHERE transaction_id=? AND status='paid_pending_voucher'"
        );
        $d->bind_param("s", $transaction_id);
        $d->execute();
        $d->close();

        $res = completeVoucherPayment($conn, $transaction_id, UTHIBITISHO_DENI);
        andikaJaribioLaKurejesha($conn, $transaction_id, $mtendaji_id, $txn,
            $res['status'], "deni lililothibitishwa - jaribio la vocha: {$res['status']}");
        return $res;
    }

    // ── 'failed' / 'pending': LAZIMA TUULIZE GATEWAY ──
    // HII NDIYO ILIYOKOSEKANA (tukio la 2026-10-28). Maandishi ya awali
    // yalisema "admin amethibitisha kwenye dashboard ya Snippe", lakini
    // hakuna kitu kilichokuwa kinalazimisha hilo, hivyo button hii
    // ilikuwa njia ya kugeuza muamala wa mteja ASIYELIPA kuwa salio.
    //
    // Uthibitisho sasa unafanyika HAPA, ndani ya safu ya huduma, siyo
    // kwenye endpoint moja - hivyo mwitaji YEYOTE mpya analindwa pia.
    if (empty($txn['gateway_reference'])) {
        andikaJaribioLaKurejesha($conn, $transaction_id, $mtendaji_id, $txn,
            'imekataliwa', 'hakuna gateway_reference - hakuna ushahidi wa malipo');
        return ['status' => 'failed', 'voucher_code' => null,
                'message' => 'Muamala huu hauna rejea ya gateway, hivyo hauwezi kuthibitishwa.'];
    }

    if (!function_exists('snippePaymentStatus')) {
        andikaJaribioLaKurejesha($conn, $transaction_id, $mtendaji_id, $txn,
            'imekataliwa', 'snippe_client.php haijapakiwa - hatuwezi kuthibitisha');
        return ['status' => 'failed', 'voucher_code' => null,
                'message' => 'Mfumo wa uthibitisho haupatikani kwa sasa.'];
    }

    $hali = snippePaymentStatus($txn['gateway_reference']);

    // FAIL CLOSED: "hatujui" SIYO "amelipa".
    if (!$hali['ok']) {
        andikaJaribioLaKurejesha($conn, $transaction_id, $mtendaji_id, $txn,
            'haijulikani', 'gateway haipatikani: ' . mb_substr((string)$hali['error'], 0, 120));
        return ['status' => 'failed', 'voucher_code' => null,
                'message' => 'Imeshindikana kuthibitisha malipo na Snippe kwa sasa. Jaribu tena baadaye.'];
    }

    if ($hali['status'] !== 'success') {
        andikaJaribioLaKurejesha($conn, $transaction_id, $mtendaji_id, $txn,
            'imekataliwa', "Snippe inasema '{$hali['status']}' - pesa haikuingia");
        return ['status' => 'failed', 'voucher_code' => null,
                'message' => 'Snippe inasema malipo haya hayakufanikiwa, hivyo vocha '
                           . 'haiwezi kutolewa na salio haliwezi kuongezwa.'];
    }

    // Gateway imethibitisha. Sasa - na sasa pekee - inaruhusiwa kudaiwa.
    $u = $conn->prepare(
        "UPDATE payment_transactions
            SET status='pending', claimed_at=NULL, next_attempt_at=NULL
          WHERE transaction_id=? AND status IN ('failed','pending')"
    );
    $u->bind_param("s", $transaction_id);
    $u->execute();
    $u->close();

    $res = completeVoucherPayment($conn, $transaction_id, UTHIBITISHO_POLL);
    andikaJaribioLaKurejesha($conn, $transaction_id, $mtendaji_id, $txn,
        $res['status'], "Snippe imethibitisha 'success' - matokeo: {$res['status']}");

    return $res;
}

/**
 * Rekodi ya kila jaribio la kurejesha muamala kwa mkono.
 *
 * Tukio la 2026-10-28 lilichukua masaa kuchunguza kwa sababu HAKUKUWA na
 * rekodi ya nani alibonyeza "Kukamilisha", lini, kwa muamala upi, na
 * gateway ilisema nini. Jedwali hili linazuia hilo lisirudie.
 *
 * Haivunji mtiririko: ikiwa jedwali halipo (migration haijaendeshwa),
 * tunaandika kwenye error_logs badala yake.
 */
function andikaJaribioLaKurejesha($conn, string $transaction_id, int $mtendaji_id,
                                  array $txn, string $matokeo, string $maelezo): void
{
    try {
        $s = $conn->prepare(
            "INSERT INTO manual_payment_recoveries
                (transaction_id, operator_user_id, owner_user_id, router_id,
                 amount, status_before, gateway_reference, outcome, evidence)
             VALUES (?,?,?,?,?,?,?,?,?)"
        );
        $owner  = (int)($txn['user_id'] ?? 0);
        $router = (int)($txn['router_id'] ?? 0);
        $amount = (float)($txn['amount'] ?? 0);
        $before = (string)($txn['status'] ?? '');
        $ref    = (string)($txn['gateway_reference'] ?? '');
        $s->bind_param("siiidssss", $transaction_id, $mtendaji_id, $owner, $router,
                       $amount, $before, $ref, $matokeo, $maelezo);
        $s->execute();
        $s->close();
    } catch (\Throwable $e) {
        logSystemError($conn, 'payment_helper.php',
            "Jaribio la kurejesha muamala (jedwali la audit halipatikani): {$maelezo}",
            ['user_id' => $mtendaji_id, 'router_id' => (int)($txn['router_id'] ?? 0),
             'context' => ['transaction_id' => $transaction_id,
                           'hali_kabla'     => $txn['status'] ?? '',
                           'matokeo'        => $matokeo]]);
    }
}

function tambuaMtandaoWaSimuHelper($namba)
{
    $namba = preg_replace('/[^0-9]/', '', $namba);
    if (strpos($namba, '255') === 0) {
        $namba = '0' . substr($namba, 3);
    }
    $prefix3 = substr($namba, 0, 3);

    $ramani = [
        '074' => 'Vodacom (M-Pesa)', '075' => 'Vodacom (M-Pesa)', '076' => 'Vodacom (M-Pesa)',
        '065' => 'Yas/Tigo (Mixx by Yas)', '067' => 'Yas/Tigo (Mixx by Yas)', '071' => 'Yas/Tigo (Mixx by Yas)',
        '068' => 'Airtel Money', '069' => 'Airtel Money', '078' => 'Airtel Money',
        '061' => 'Halotel (HaloPesa)', '062' => 'Halotel (HaloPesa)',
        '077' => 'Yas/Tigo (Mixx by Yas)',
        '073' => 'TTCL',
    ];

    return $ramani[$prefix3] ?? 'Haijatambulika';
}