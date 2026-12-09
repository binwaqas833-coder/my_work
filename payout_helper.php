<?php
/**
 * payout_helper.php
 * ------------------------------------------------------------------
 * KUTOA PESA (cash-out ya reseller) kupitia Snippe Payouts API.
 *
 * Mtiririko kamili:
 *   1. cash_out.php   - reseller anaomba kwa ROUTER MOJA. Ombi lenyewe
 *                       ndilo linaloshikilia pesa (balance_helper.php
 *                       inalipunguza kwenye salio la router hiyo mara moja),
 *                       ombi linakuwa 'pending'.
 *   2. admin.php      - admin abonyeza "Thibitisha" -> sendPayoutToGateway()
 *                       inaituma Snippe. Hali inakuwa 'awaiting_approval'.
 *   3. Snippe         - wanachakata malipo kwenda mtandao wa mpokeaji.
 *   4. snippe_webhook.php (haraka) + poll_payouts.php (cron, kinga) -
 *                       zinathibitisha hali mpaka 'success' au 'failed'.
 *
 * MITANDAO: Snippe hutambua mtandao WENYEWE kutoka namba ya simu, hivyo
 * hatutumi jina la provider. Mitandao yote minne (Vodacom, Tigo/Yas,
 * Airtel, Halotel) inafanya kazi - ikiwemo Vodacom, ambayo gateway
 * iliyotangulia haikuweza kuilipa.
 *
 * ⚠️ ADA YA SNIPPE: Snippe hukata KIASI + ADA YAO kwenye salio LETU la
 * merchant. Ada hiyo ni ya kwetu kubeba - reseller anapokea kiasi kamili
 * alichoomba. Hivyo salio letu la Snippe lazima liwe kubwa kuliko jumla
 * ya maombi yanayosubiri.
 *
 * KANUNI YA MSINGI YA PESA ZINAZOTOKA: kamwe usirudishe salio ikiwa
 * HUJUI hali halisi ya malipo. Kurudisha salio kimakosa kunamaanisha
 * reseller ana pesa yake mkononi NA salio lake bado lipo - hasara mara
 * mbili. Ni bora ombi likwame likisubiri ukaguzi wa mkono.
 * ------------------------------------------------------------------
 */

require_once __DIR__ . '/snippe_client.php';
require_once __DIR__ . '/error_logger.php';
require_once __DIR__ . '/sms_helper.php';   // SMS ya cash-out (Kliqo)
require_once __DIR__ . '/balance_helper.php';  // getRouterBalance() - uthibitisho kabla ya kutuma
require_once __DIR__ . '/payout_hold_helper.php';  // payoutActiveHold() - hold ya reseller mmoja

/**
 * Rudisha salio la reseller na weka hali ya mwisho ya ombi.
 * Inatumika pale TU tunapojua kwa uhakika pesa HAIKUTOKA.
 *
 * TANGU 2026-08-22: salio HALIHIFADHIWI kwenye users.balance tena -
 * linakokotolewa kutoka payment_transactions.net_amount kasoro maombi
 * yaliyopo (balance_helper.php). Hivyo "kurudisha salio" ni kubadilisha
 * hali ya ombi kuwa 'failed'/'rejected' TU: mara hali inapobadilika,
 * ombi hilo halihesabiki tena kwenye vilivyoshikiliwa na pesa inarudi
 * YENYEWE kwenye salio la router husika.
 *
 * Faida: hakuna njia ya kuongeza salio mara mbili kwa ombi lilelile.
 * Ulinzi wa 'FOR UPDATE' + ukaguzi wa hali umebaki kwa sababu bado
 * hatutaki ombi lililofika mwisho likabadilishwa tena.
 */
function refundPayout($conn, int $payout_id, string $status, string $reason): bool
{
    $reason = mb_substr($reason, 0, 255);
    $conn->begin_transaction();
    try {
        // Shika row ili tusirudishe salio mara mbili kwa ombi lilelile
        $g = $conn->prepare("SELECT user_id, amount, status FROM payout_requests WHERE id = ? FOR UPDATE");
        $g->bind_param("i", $payout_id);
        $g->execute();
        $row = $g->get_result()->fetch_assoc();
        $g->close();

        if (!$row || in_array($row['status'], ['success', 'failed', 'rejected'], true)) {
            $conn->rollback();
            return false; // tayari imefika mwisho - usiguse salio tena
        }

        $u = $conn->prepare("UPDATE payout_requests SET status=?, fail_reason=?, updated_at=NOW() WHERE id=?");
        $u->bind_param("ssi", $status, $reason, $payout_id);
        $u->execute();
        $u->close();

        // Hakuna "UPDATE users SET balance = balance + ?" hapa tena - angalia
        // maelezo juu. UPDATE ya hali hapo juu ndiyo inayorudisha pesa.

        $conn->commit();
        return true;
    } catch (\Throwable $e) {
        $conn->rollback();
        logSystemError($conn, 'payout_helper.php', 'refundPayout imeshindikana: ' . $e->getMessage(),
            ['context' => ['payout_id' => $payout_id]]);
        return false;
    }
}

/**
 * Tuma ombi la cash-out kwenye Snippe. Inaitwa na admin.php baada ya
 * admin kuidhinisha.
 *
 * @return array ['ok'=>bool, 'status'=>string, 'message'=>string]
 */
function sendPayoutToGateway($conn, int $payout_id, int $admin_id): array
{
    // ── 0a. SWICHI YA DHARURA ──
    // Hapa ndipo pesa INATOKA kweli, hivyo swichi LAZIMA iwe hapa pia -
    // siyo kwenye ukurasa wa kuomba peke yake. Maombi yaliyokwisha kuwa
    // 'pending' yangeweza kuidhinishwa na pesa kutoka wakati swichi imezimwa.
    if (defined('PAYOUTS_ENABLED') && !PAYOUTS_ENABLED) {
        return ['ok' => false, 'status' => 'unchanged',
                'message' => 'Kutuma cash-out kumesimamishwa kwa muda (PAYOUTS_ENABLED=0). '
                           . 'Ombi limeachwa kama lilivyo.'];
    }

    // ── 0a2. HOLD YA RESELLER MMOJA ──
    // Hapa ndipo pesa INATOKA, hivyo hold LAZIMA ikaguliwe hapa pia.
    // Kuzuia kuomba pekee hakutoshi: maombi yaliyokwisha kuwa 'pending'
    // kabla hold iwekwe yangeweza kuidhinishwa na pesa kutoka. Hii ni
    // safu ya pili, siyo kurudia bure.
    //
    // Ombi linasomwa mapema kidogo kuliko ilivyokuwa, kwa sababu
    // tunahitaji user_id na router_id kujua hold ipi inatumika.
    $who = $conn->prepare(
        "SELECT user_id, router_id, amount FROM payout_requests WHERE id = ? LIMIT 1"
    );
    $who->bind_param("i", $payout_id);
    $who->execute();
    $w = $who->get_result()->fetch_assoc();
    $who->close();

    if ($w) {
        $hold = payoutActiveHold($conn, (int)$w['user_id'],
                    $w['router_id'] !== null ? (int)$w['router_id'] : null);
        if (!empty($hold['found'])) {
            payoutHoldEvent($conn, [
                'hold_id'   => isset($hold['hold']['id']) ? (int)$hold['hold']['id'] : null,
                'user_id'   => (int)$w['user_id'],
                'actor_user_id' => $admin_id,
                'actor_role'    => 'admin',
                'action'    => 'dispatch.blocked',
                'scope'     => (string)($hold['hold']['scope'] ?? ''),
                'router_id' => $w['router_id'] !== null ? (int)$w['router_id'] : null,
                'amount'    => (string)$w['amount'],
                'reason'    => (string)($hold['hold']['reason'] ?? ($hold['error'] ?? '')),
                'authorization_ref' => $hold['hold']['authorization_ref'] ?? null,
                'detail'    => ['payout_id' => $payout_id, 'error' => $hold['error'] ?? null],
            ]);
            logSystemError($conn, 'payout_helper.php',
                'Kutuma cash-out kumezuiwa na hold ya reseller.',
                ['user_id' => (int)$w['user_id'],
                 'router_id' => $w['router_id'] !== null ? (int)$w['router_id'] : null,
                 'context' => ['payout_id' => $payout_id,
                               'hold_ref'  => $hold['hold']['hold_ref'] ?? null,
                               'error'     => $hold['error'] ?? null]]);
            return ['ok' => false, 'status' => 'unchanged', 'held' => true,
                    'message' => payoutHoldBlockMessage($hold, true)
                               . ' Ombi limeachwa kama lilivyo.'];
        }
    }

    // ── 0b. THIBITISHA TENA KABLA YA KUTUMA ──
    // Salio linaweza kuwa limebadilika kati ya kuomba na kuidhinisha -
    // na muhimu zaidi, upatanishi unaweza kuwa umeweka alama kwenye
    // miamala iliyozalisha salio hilo.
    //
    // Tukio la 2026-10-28: maombi #98 (390,000) na #99 (440,000) yalitoka
    // kwenye mkopo wa hewa. Yote mawili yalikuwa 'pending' yakisubiri
    // admin. Bila ukaguzi huu, mbofyo mmoja wa admin ungetoa pesa ambayo
    // HAIKUWAHI KUINGIA.
    //
    // net_position tayari inahesabu hold ya ombi hili lenyewe, hivyo
    // thamani HASI inamaanisha: ombi hili halisimamiwi na mapato
    // yaliyothibitishwa.
    $chk = $conn->prepare(
        "SELECT user_id, router_id, amount, fee_amount, status
           FROM payout_requests WHERE id = ? LIMIT 1"
    );
    $chk->bind_param("i", $payout_id);
    $chk->execute();
    $ombi = $chk->get_result()->fetch_assoc();
    $chk->close();

    if (!$ombi) {
        return ['ok' => false, 'status' => 'unchanged', 'message' => 'Ombi halijapatikana.'];
    }

    if ($ombi['router_id'] !== null) {
        $bal = getRouterBalance($conn, (int)$ombi['user_id'], (int)$ombi['router_id']);
        $nafasi = (float)($bal['net_position'] ?? 0);
        $mashakani = (float)($bal['under_review'] ?? 0);

        if ($nafasi < 0) {
            logSystemError($conn, 'payout_helper.php',
                'Kutuma cash-out kumezuiwa: ombi halisimamiwi na mapato yaliyothibitishwa.',
                ['user_id' => (int)$ombi['user_id'], 'router_id' => (int)$ombi['router_id'],
                 'context' => ['payout_id'    => $payout_id,
                               'kiasi'        => (float)$ombi['amount'],
                               'net_position' => $nafasi,
                               'mashakani'    => $mashakani]]);

            return ['ok' => false, 'status' => 'unchanged',
                    'message' => 'Ombi hili haliwezi kutumwa: salio lake linatokana na miamala '
                               . 'TSh ' . number_format($mashakani, 2) . ' ambayo upatanishi na '
                               . 'Snippe unaonyesha HAIKULIPWA. Ombi limeachwa kama lilivyo '
                               . '(hakuna pesa iliyotoka). Linahitaji uamuzi wa biashara.'];
        }
    }

    // ── 0c. FLOAT YETU INATOSHA? ──
    // Snippe hukata kiasi + ada kwenye float YETU. Float isipotosha, ombi
    // linafeli upande wao - lakini tunaweza kuliona mapema na kuliacha
    // 'pending' badala ya kuliharibu. HATUPUNGUZI haki ya mmiliki: ombi
    // linabaki, pesa yake inabaki, float pekee ndiyo inayosubiriwa.
    $jumla = (float)$ombi['amount'] + (float)$ombi['fee_amount'];
    $float = snippeBalance();
    if ($float['ok'] && $float['available'] !== null && (float)$float['available'] < $jumla) {
        logSystemError($conn, 'payout_helper.php',
            'Float ya Snippe haitoshi kwa ombi hili - limeachwa pending.',
            ['user_id' => (int)$ombi['user_id'],
             'context' => ['payout_id' => $payout_id, 'inahitajika' => $jumla,
                           'float' => (float)$float['available']]]);

        return ['ok' => false, 'status' => 'unchanged',
                'message' => 'Float ya Snippe haitoshi kwa sasa (inahitajika TSh '
                           . number_format($jumla, 2) . ', ipo TSh '
                           . number_format((float)$float['available'], 2) . '). '
                           . 'Ongeza float kisha jaribu tena - ombi na salio la mmiliki ni salama.'];
    }

    // ── 1. DAI OMBI HILI (atomic) ──
    // external_id inawekwa HAPA, kabla ya kuita API, na ni UNIQUE. Hii
    // ndiyo inayozuia malipo mawili endapo admin atabofya mara mbili au
    // admin wawili watabofya kwa pamoja: mmoja tu ndiye atafanikiwa.
    $external_id = 'PO-' . strtoupper(bin2hex(random_bytes(6)));

    $claim = $conn->prepare(
        "UPDATE payout_requests
            SET status='awaiting_approval', external_id=?, approved_by=?, approved_at=NOW(), updated_at=NOW()
          WHERE id=? AND status='pending'"
    );
    $claim->bind_param("sii", $external_id, $admin_id, $payout_id);
    $claim->execute();
    $claimed = ($claim->affected_rows === 1);
    $claim->close();

    if (!$claimed) {
        return ['ok' => false, 'status' => 'unchanged',
                'message' => 'Ombi halijapatikana au tayari lilishachakatwa.'];
    }

    // ── 2. Taarifa za mpokeaji ──
    $q = $conn->prepare(
        "SELECT p.amount, p.phone_number, u.username, u.id AS user_id
           FROM payout_requests p JOIN users u ON u.id = p.user_id
          WHERE p.id = ? LIMIT 1"
    );
    $q->bind_param("i", $payout_id);
    $q->execute();
    $po = $q->get_result()->fetch_assoc();
    $q->close();

    if (!$po) {
        return ['ok' => false, 'status' => 'awaiting_approval', 'message' => 'Ombi halijapatikana.'];
    }

    // ── 3. Ituma ──
    // external_id inatumika pia kama Idempotency-Key ya Snippe: hata kama
    // ombi hili litatumwa mara mbili (mfano timeout kisha jaribio jipya),
    // Snippe hulipa MARA MOJA tu.
    $res = snippeCreatePayout(
        $po['phone_number'],
        (float)$po['amount'],
        $external_id,
        $po['username'],
        'Cash-out Tech5G'
    );

    if ($res['ok']) {
        $g = $conn->prepare(
            "UPDATE payout_requests SET gateway_uuid=?, gateway_reference=?, updated_at=NOW() WHERE id=?"
        );
        $g->bind_param("ssi", $res['reference'], $res['reference'], $payout_id);
        $g->execute();
        $g->close();

        $ada = $res['fee'] !== null
             ? ' (ada ya Snippe: TSh ' . number_format($res['fee']) . ' - inatoka kwetu, siyo kwa reseller)'
             : '';

        return ['ok' => true, 'status' => 'awaiting_approval',
                'message' => 'Ombi limetumwa Snippe na linachakatwa. Pesa BADO haijathibitishwa kufika.' . $ada];
    }

    // ── 4. Imeshindikana: tofautisha "imekataliwa" na "hatujui" ──
    //
    // Hii ndiyo sehemu nyeti kuliko zote. Kurudisha salio kimakosa
    // kunamaanisha reseller ana pesa yake mkononi NA salio lake bado lipo.
    //
    // 'definitive' inatoka snippe_client.php: Snippe walipokea ombi na
    // wakalikataa kwa uamuzi (jibu lao lina error_code), hivyo HAKUNA
    // PESA ILIYOSONGA -> ni salama kurudisha salio.
    //
    // MUHIMU: hatutegemei msimbo wa HTTP hapa. Snippe hurudisha 500 kwa
    // "insufficient balance" - hiyo ni 500 YENYE UAMUZI. Kanuni ya zamani
    // ya "4xx = imekataliwa, 5xx = hatujui" ingelishikilia salio la
    // reseller milele kwa hitilafu ya kawaida kabisa ya salio letu.
    if ($res['definitive']) {
        refundPayout($conn, $payout_id, 'failed', $res['error']);
        logSystemError($conn, 'payout_helper.php', 'Cash-out imekataliwa: ' . $res['error'],
            ['user_id' => (int)$po['user_id'],
             'context' => ['payout_id'  => $payout_id,
                           'http'       => (int)($res['http'] ?? 0),
                           'error_code' => (string)($res['error_code'] ?? ''),
                           'ilitumwa'   => (bool)($res['sent'] ?? false)]]);
        return ['ok' => false, 'status' => 'failed',
                'message' => $res['error'] . ' (salio limerudishwa - hakuna pesa iliyotoka)'];
    }

    // Mtandao umekatika au jibu halikueleweka: HATUJUI kama malipo
    // yameanzishwa. Usirudishe salio. Ombi linabaki 'awaiting_approval'
    // likisubiri ukaguzi - na poll_payouts.php itaendelea kuuliza.
    $note = 'HALI HAIJULIKANI - kagua dashboard ya Snippe kabla ya kujaribu tena: ' . $res['error'];
    $u = $conn->prepare("UPDATE payout_requests SET fail_reason=?, updated_at=NOW() WHERE id=?");
    $nt = mb_substr($note, 0, 255);
    $u->bind_param("si", $nt, $payout_id);
    $u->execute();
    $u->close();

    logSystemError($conn, 'payout_helper.php', $note,
        ['user_id' => (int)$po['user_id'], 'context' => ['payout_id' => $payout_id, 'external_id' => $external_id]]);

    return ['ok' => false, 'status' => 'awaiting_approval',
            'message' => 'Mawasiliano na gateway yamekatika. Salio HALIJARUDISHWA kwa makusudi - '
                       . 'kagua Snippe kama malipo yameanzishwa (rejea: ' . $external_id . ').'];
}

/**
 * Uliza gateway hali ya ombi moja lililo 'awaiting_approval' na ukamilishe.
 * Inaitwa na poll_payouts.php (cron).
 *
 * @return string hali mpya ('awaiting_approval' kama bado haijabadilika)
 */
function pollPayoutStatus($conn, array $payout): string
{
    // ── OMBI BILA REFERENCE YAO: TAFUTA KWA REJEA YETU ──
    // Ombi lililoisha muda wakati wa kutuma halina gateway_reference, na
    // hapo awali tawi hili lilirudisha 'awaiting_approval' MILELE - hivyo
    // ombi #12 (TSh 23,000) likakwama mwezi mzima wakati Snippe walikwisha
    // tuma pesa 2026-09-26. Cron ilikuwa inaliruka kila dakika 5.
    //
    // Hatubahatishi: tunaorodhesha cash-out zao na kulinganisha
    // metadata.payout_id. Tusipoipata KWA UHAKIKA (orodha imekwisha),
    // ndiyo pale tunasema haikuwahi kutumwa.
    if (empty($payout['gateway_reference'])) {
        $tafuta = snippeFindPayoutByOurRef((string)$payout['external_id']);

        if (!$tafuta['ok']) {
            return 'awaiting_approval'; // hatujui bado - jaribu tena baadaye
        }

        if (!$tafuta['found']) {
            // UHAKIKA: Snippe hawakutengeneza chochote - hakuna pesa iliyosonga.
            refundPayout($conn, (int)$payout['id'], 'failed',
                'Snippe hawana rekodi ya ombi hili - hakuna pesa iliyotoka.');
            return 'failed';
        }

        // Tumeipata. Hifadhi reference yao ili mara ijayo iwe ya haraka.
        $id  = (int)$payout['id'];
        $ref = (string)$tafuta['reference'];
        $g = $conn->prepare("UPDATE payout_requests SET gateway_reference=?, updated_at=NOW() WHERE id=? AND gateway_reference IS NULL");
        $g->bind_param("si", $ref, $id);
        $g->execute();
        $g->close();

        $hali = ['ok' => true, 'status' => $tafuta['status'], 'error' => ''];
    } else {
        $hali = snippePayoutStatus($payout['gateway_reference']);
    }

    if (!$hali['ok']) {
        return 'awaiting_approval'; // hitilafu ya mtandao - jaribu tena baadaye
    }

    $id = (int)$payout['id'];

    if ($hali['status'] === 'success') {
        $u = $conn->prepare("UPDATE payout_requests SET status='success', updated_at=NOW() WHERE id=? AND status='awaiting_approval'");
        $u->bind_param("i", $id);
        $u->execute();
        $zimebadilika = $u->affected_rows;
        $u->close();

        // ── SMS: pesa zimetumwa ──
        // affected_rows > 0 pekee: poll inakimbia kila dakika 5, na
        // hali ikiwa 'success' tayari, SMS ya pili haitakiwi. Reference
        // ya payout_id ni kinga ya pili.
        if ($zimebadilika > 0 && function_exists('smsCashOutImelipwa')) {
            smsCashOutImelipwa($conn, (int) $payout['user_id'], $id,
                               $payout['phone_number'] ?? null,
                               $payout['amount'] ?? 0);
        }

        return 'success';
    }

    if ($hali['status'] === 'failed') {
        // Snippe hurudisha pesa kwenye salio LETU la merchant kiotomatiki;
        // sisi tunarudisha kwenye salio la reseller ndani ya mfumo wetu.
        refundPayout($conn, $id, 'failed', 'Malipo yameshindikana Snippe.');
        return 'failed';
    }

    return 'awaiting_approval';
}

/**
 * Mjulishe reseller kuwa pesa IMEFIKA kweli.
 *
 * Iko hapa (siyo ndani ya poll_payouts.php) kwa sababu njia MBILI sasa
 * zinaweza kukamilisha ombi: cron na snippe_webhook.php.
 * Ujumbe ni mmoja, sehemu moja.
 */
function payoutNotifyResellerSuccess($conn, int $user_id, float $amount): bool
{
    $u = $conn->prepare("SELECT email, username FROM users WHERE id = ? LIMIT 1");
    $u->bind_param("i", $user_id);
    $u->execute();
    $mtu = $u->get_result()->fetch_assoc();
    $u->close();

    if (!$mtu || empty($mtu['email'])) {
        return false;
    }

    require_once __DIR__ . '/email_helper.php';

    return (bool)sendStatusEmail(
        $mtu['email'],
        $mtu['username'],
        'Pesa Yako Imetumwa! 💸',
        'Habari <strong>' . htmlspecialchars($mtu['username'], ENT_QUOTES) . '</strong>,<br><br>'
        . 'Cash Out yako ya <strong>TSh ' . number_format($amount, 2) . '</strong> '
        . 'imetumwa kikamilifu kwenye namba yako ya simu.<br><br>'
        . 'Asante kwa kuendelea kufanya kazi na Tech 5G!'
    );
}
