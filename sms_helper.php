<?php
/**
 * sms_helper.php
 * ------------------------------------------------------------------
 * Safu ya database kwa SMS, pamoja na template zote za Tech5G.
 *
 * kliqo_client.php = mtandao (haigusi DB).
 * sms_helper.php   = DB + maamuzi (hii).
 *
 * ── KANUNI MOJA INAYOTAWALA FAILI HII ──
 *
 *   SMS HAIPASWI KAMWE KUVUNJA KITU KINGINE.
 *
 * Mteja amelipa, muda umeongezwa, router imewashwa — kisha SMS
 * ikashindikana. Hilo SIYO sababu ya kurudisha kosa kwa mteja, siyo
 * sababu ya cron kusimama, na SIYO sababu ya webhook kujibu 500
 * (ambayo ingefanya Snippe wajaribu tena malipo yaliyokwisha!).
 *
 * Hivyo smsTuma() HAITUPI exception KAMWE. Kila kitu kimezungushwa
 * kwenye try/catch, na jibu ni array tu. Kama kila kitu kitashindikana,
 * matokeo ni rekodi ya 'failed' kwenye sms_messages — ambayo ni rahisi
 * kuikagua baadaye, tofauti na ukurasa mweupe.
 *
 * (Hii ni kinyume cha mysqli STRICT: execute() INATUPA exception, siyo
 * kurudisha false. Ndiyo maana kila njia ya kuandika iko kwenye
 * try/catch — somo lililojifunzwa kwa ukurasa mweupe wa mteja.)
 *
 * ── KINGA YA KUTUMA MARA MBILI ──
 *
 * `reference` ina UNIQUE KEY. Tunaandika rekodi KABLA ya kutuma. Hivyo
 * INSERT ya pili ya reference ile ile inagonga duplicate key na
 * smsTuma() inarudi mapema BILA kugusa mtandao. Hii ni atomic — ni
 * mfumo ule ule wa gateway_payment_claims kwenye malipo.
 *
 * Reference inajengwa ili iwe na maana: 'SMS-PPPEXP-412-20261209'
 * inamaanisha "onyo la kuisha muda, mteja 412, leo". Cron ikikimbia
 * mara 5 leo, SMS inaenda MARA MOJA. Kesho reference inabadilika,
 * hivyo onyo la kesho linaenda. Hakuna safu ya 'onyo_limetumwa'
 * inayohitajika kwenye ppp_customers.
 * ------------------------------------------------------------------
 */

require_once __DIR__ . '/config.php';

if (!function_exists('kliqoSendSms')) {
    require_once __DIR__ . '/kliqo_client.php';
}

// Urefu wa juu wa template zetu. Zote zinapaswa kutoshea SMS MOJA.
if (!defined('SMS_UREFU_MMOJA')) define('SMS_UREFU_MMOJA', 160);

/**
 * Je aina hii ya SMS imezimwa kwa mkono?
 *
 * Swichi ya kila aina. Bei ya SMS haijulikani (ona config.php), hivyo
 * uwezo wa kuzima aina MOJA bila kugusa code ni muhimu - mfano
 * kuzima SMS za vocha (~1,350 kwa mwezi) na kuacha zile za malipo.
 */
function smsAinaImezimwa(string $aina): bool
{
    if (SMS_AINA_ZIMEZIMWA === '') {
        return false;
    }
    $zimezimwa = array_map('trim', explode(',', strtolower(SMS_AINA_ZIMEZIMWA)));
    return in_array(strtolower($aina), $zimezimwa, true);
}

// ══════════════════════════════════════════════════════════════════
//  1. REFERENCE
// ══════════════════════════════════════════════════════════════════

/**
 * Jenga reference inayojieleza NA inayojikinga.
 *
 * $ufunguo ni kitu kinachotofautisha tukio: id ya mteja, id ya malipo.
 * $kipindi ni dirisha la muda ambalo ujumbe UNAPASWA kutumwa mara moja
 * ndani yake — 'Ymd' = mara moja kwa siku, '' = mara moja kabisa.
 */
function smsRef(string $aina, $ufunguo, string $kipindi = 'Ymd'): string
{
    $sehemu = ['SMS', strtoupper($aina), (string) $ufunguo];
    if ($kipindi !== '') {
        $sehemu[] = date($kipindi);
    }
    // Kliqo: Idempotency-Key. Jedwali: VARCHAR(64).
    return mb_substr(implode('-', $sehemu), 0, 64);
}

// ══════════════════════════════════════════════════════════════════
//  2. TEMPLATE
// ══════════════════════════════════════════════════════════════════
//
// ZOTE ni ASCII kwa makusudi. Alama MOJA ya kupita GSM-7 (emoji, au
// '—' badala ya '-') inapunguza ujumbe kutoka herufi 160 hadi 70 —
// na SMS moja inakuwa tatu, kwa bei mara tatu. tests/test_kliqo_sms.php
// inakagua kila template: ni GSM-7 na ni sehemu MOJA.

/** Namba kwa muundo wa Kitanzania: 12,500 */
function smsPesa($kiasi): string
{
    return number_format((float) $kiasi, 0, '.', ',');
}

/** Tarehe fupi: 15/12 */
function smsTarehe(?string $tarehe): string
{
    if (!$tarehe) {
        return '-';
    }
    $t = strtotime($tarehe);
    return $t ? date('d/m', $t) : '-';
}

/** Onyo: muda unaisha karibu. */
function smsTemplatePppOnyo(string $jina, ?string $paid_until, $bei): string
{
    return 'Tech5G: Habari ' . $jina . ', intaneti yako inaisha '
         . smsTarehe($paid_until) . '. Lipia TSh ' . smsPesa($bei)
         . ' kuendelea bila kukatika. Asante.';
}

/** Muda umeisha; mteja amekatwa. */
function smsTemplatePppImeisha(string $jina, $bei): string
{
    return 'Tech5G: Habari ' . $jina . ', muda wako wa intaneti umeisha. '
         . 'Lipia TSh ' . smsPesa($bei) . ' ili kuwashwa tena. Asante.';
}

/** Malipo yamepokelewa; muda umeongezwa. */
function smsTemplatePppMalipo(string $jina, $kiasi, ?string $paid_until): string
{
    return 'Tech5G: Asante ' . $jina . '. Tumepokea TSh ' . smsPesa($kiasi)
         . '. Intaneti yako inaendelea hadi ' . smsTarehe($paid_until) . '.';
}

/**
 * Malipo yamepokelewa LAKINI router haipatikani.
 *
 * Huu ni ujumbe wa UKWELI, siyo wa kutuliza. Mteja amelipa na
 * HATAINGIA mpaka router irekebishwe. Kumwambia "umeunganishwa"
 * kungekuwa uongo, na angepiga simu akiwa amekasirika zaidi.
 */
function smsTemplatePppMalipoOffline(string $jina, $kiasi): string
{
    return 'Tech5G: Asante ' . $jina . '. Tumepokea TSh ' . smsPesa($kiasi)
         . '. Kuna hitilafu ya kiufundi; tunaishughulikia na utawashwa hivi punde.';
}

/** Ujumbe wa jaribio. */
function smsTemplateJaribio(): string
{
    return 'Tech5G: Huu ni ujumbe wa jaribio kutoka mfumo wa Tech5G. '
         . 'Hakuna hatua inayohitajika. Asante.';
}

// ══════════════════════════════════════════════════════════════════
//  3. KUANDIKA
// ══════════════════════════════════════════════════════════════════

/**
 * Andika rekodi ya 'pending' KABLA ya kutuma.
 *
 * @return int|null  id ya rekodi, au null kama reference imetumika
 *                   (= SMS hii imeshatumwa; HAKUNA kinachotakiwa)
 */
function smsAndikaOmbi($conn, string $ref, string $phone, string $message,
                       string $aina, ?int $user_id): ?int
{
    try {
        $st = $conn->prepare(
            "INSERT INTO sms_messages (user_id, reference, phone, message, sender, aina, hali, segments)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)"
        );
        $uid  = $user_id;
        $send = KLIQO_SENDER;
        $seg  = kliqoSegments($message);
        $st->bind_param('isssssi', $uid, $ref, $phone, $message, $send, $aina, $seg);
        $st->execute();
        $id = (int) $conn->insert_id;
        $st->close();
        return $id;
    } catch (mysqli_sql_exception $e) {
        if ((int) $e->getCode() === 1062) {
            return null; // duplicate reference — imeshatumwa
        }
        throw $e;
    }
}

/** Rekebisha rekodi kutoka jibu la Kliqo. */
function smsSasishaKutokaJibu($conn, int $id, array $r): void
{
    $data = is_array($r['data'] ?? null) ? $r['data'] : [];

    if ($r['ok']) {
        $hali = (string) ($data['status'] ?? 'sent');
        // Ramani ya Kliqo -> yetu. 'queued'/'sending' ni 'sent' kwetu:
        // Kliqo wamekubali, simu haijathibitisha.
        if (in_array($hali, ['queued', 'sending', 'sent'], true)) {
            $hali = 'sent';
        } elseif ($hali !== 'delivered' && $hali !== 'failed') {
            $hali = 'sent';
        }
    } else {
        // Mtandao uliokatika SIYO 'failed' kwa uhakika — SMS inaweza
        // kuwa imeenda. Tunaiacha 'pending' ili ikaguliwe, siyo
        // kudanganya kwamba haikuenda.
        $hali = $r['definitive'] ? 'failed' : 'pending';
    }

    $kliqo_id = isset($data['id']) ? mb_substr((string) $data['id'], 0, 64) : null;
    $outcome  = isset($data['outcome']) ? mb_substr((string) $data['outcome'], 0, 20) : null;
    $segments = isset($data['segments']) ? (int) $data['segments'] : 0;
    // Docs: bei inarudi kama STRING ya decimal. Tunaihifadhi kama ilivyo.
    $bei      = isset($data['price_tzs']) ? (string) $data['price_tzs'] : null;
    $code     = mb_substr((string) ($r['error_code'] ?? ''), 0, 64);
    $kosa     = mb_substr((string) ($r['error'] ?? ''), 0, 255);
    $http     = (int) ($r['http'] ?? 0);

    try {
        $st = $conn->prepare(
            "UPDATE sms_messages
                SET hali = ?, kliqo_id = COALESCE(?, kliqo_id), outcome = ?,
                    segments = IF(? > 0, ?, segments), price_tzs = COALESCE(?, price_tzs),
                    error_code = ?, kosa = ?, http = ?
              WHERE id = ?"
        );
        $st->bind_param('sssiisssii', $hali, $kliqo_id, $outcome, $segments, $segments,
                        $bei, $code, $kosa, $http, $id);
        $st->execute();
        $st->close();
    } catch (Throwable $e) {
        // Rekodi imeshindikana kurekebishwa. SMS bado imeenda. Hakuna
        // kinachoweza kufanywa hapa ambacho ni bora kuliko kuendelea.
    }
}

// ══════════════════════════════════════════════════════════════════
//  4. NJIA KUU
// ══════════════════════════════════════════════════════════════════

/**
 * Tuma SMS. HAITUPI exception KAMWE.
 *
 * @return array{
 *   ok: bool,            jibu la Kliqo lilifanikiwa?
 *   imetumwa: bool,      SMS imeenda (au imeshaenda awali)?
 *   duplicate: bool,     reference imeshatumika = imeshatumwa
 *   id: int|null,        id ya rekodi
 *   hali: string,
 *   kosa: string
 * }
 */
function smsTuma($conn, string $phone, string $message, string $ref,
                 string $aina = 'other', ?int $user_id = null): array
{
    $jibu = function (bool $ok, bool $imetumwa, bool $dup, ?int $id, string $hali, string $kosa = '') {
        return ['ok' => $ok, 'imetumwa' => $imetumwa, 'duplicate' => $dup,
                'id' => $id, 'hali' => $hali, 'kosa' => $kosa];
    };

    try {
        if (!SMS_ENABLED) {
            return $jibu(false, false, false, null, 'off', 'SMS zimezimwa (SMS_ENABLED=0).');
        }
        // Aina hii imezimwa kwa mkono? Tunarudi KABLA ya kuandika
        // rekodi: aina iliyozimwa haipaswi kuacha athari, vinginevyo
        // ukurasa wa matumizi ungeonyesha SMS ambazo hazikuwahi
        // kuwaza kutumwa.
        if (smsAinaImezimwa($aina)) {
            return $jibu(false, false, false, null, 'imezimwa',
                         'Aina "' . $aina . '" imezimwa (SMS_AINA_ZIMEZIMWA).');
        }
        if (!kliqoPhoneValid($phone)) {
            return $jibu(false, false, false, null, 'bad_phone',
                         'Namba ya simu haijakubaliwa: ' . $phone);
        }

        $id = smsAndikaOmbi($conn, $ref, $phone, $message, $aina, $user_id);

        if ($id === null) {
            // Reference imeshatumika. SMS hii IMESHATUMWA. Hii siyo
            // kosa — ndiyo kinga ikifanya kazi.
            return $jibu(true, true, true, null, 'duplicate');
        }

        if (!KLIQO_ENABLED) {
            // Mfano wa dev: rekodi ipo, HAKUNA ombi lililotumwa.
            try {
                $st = $conn->prepare(
                    "UPDATE sms_messages SET hali = 'skipped', kosa = ? WHERE id = ?"
                );
                $s = 'Lango la SMS halijasanidiwa; hakuna ombi lililotumwa.';
                $st->bind_param('si', $s, $id);
                $st->execute();
                $st->close();
            } catch (Throwable $e) {
            }
            return $jibu(false, false, false, $id, 'skipped',
                         'Lango la SMS halijasanidiwa (KLIQO_API_KEY haijawekwa).');
        }

        $r = kliqoSendSms($phone, $message, $ref);
        smsSasishaKutokaJibu($conn, $id, $r);

        if ($r['ok']) {
            return $jibu(true, true, false, $id, 'sent');
        }

        return $jibu(false, false, false, $id,
                     $r['definitive'] ? 'failed' : 'pending',
                     (string) $r['error']);
    } catch (Throwable $e) {
        // Hapa ni mwisho wa ulinzi. Kila kitu kingine kimeshindikana.
        // Tunarudisha array, SIYO exception, kwa sababu mlaji wetu
        // anaweza kuwa webhook ya malipo — na 500 hapo ingefanya
        // Snippe wajaribu tena malipo yaliyokwisha kufanikiwa.
        return $jibu(false, false, false, null, 'exception', $e->getMessage());
    }
}

// ══════════════════════════════════════════════════════════════════
//  5. KUSOMA
// ══════════════════════════════════════════════════════════════════

function smsPataKwaRef($conn, string $ref): ?array
{
    $st = $conn->prepare("SELECT * FROM sms_messages WHERE reference = ? LIMIT 1");
    $st->bind_param('s', $ref);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

function smsPataKwaKliqoId($conn, string $kliqo_id): ?array
{
    $st = $conn->prepare("SELECT * FROM sms_messages WHERE kliqo_id = ? LIMIT 1");
    $st->bind_param('s', $kliqo_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

/**
 * Rekebisha hali kutoka tukio la webhook.
 *
 * Tunatafuta kwa kliqo_id KWANZA, kisha reference — kwa sababu tukio
 * la Kliqo linaweza kuwa na lolote kati ya hizo, na muundo halisi wa
 * matukio ya SMS haujaandikwa kwenye docs zao.
 */
function smsSasishaKutokaTukio($conn, string $kliqo_id, string $ref,
                               string $hali, ?string $outcome, ?string $sababu): bool
{
    $rekodi = null;
    if ($kliqo_id !== '') {
        $rekodi = smsPataKwaKliqoId($conn, $kliqo_id);
    }
    if (!$rekodi && $ref !== '') {
        $rekodi = smsPataKwaRef($conn, $ref);
    }
    if (!$rekodi) {
        return false;
    }

    // 'delivered' ni hali ya mwisho. Tukio la 'sent' lililofika KUCHELEWA
    // haliruhusiwi kuirudisha nyuma.
    if ($rekodi['hali'] === 'delivered' && $hali !== 'failed') {
        return true;
    }

    try {
        $st = $conn->prepare(
            "UPDATE sms_messages
                SET hali = ?, outcome = COALESCE(?, outcome),
                    kosa = COALESCE(?, kosa),
                    kliqo_id = COALESCE(NULLIF(?, ''), kliqo_id)
              WHERE id = ?"
        );
        $rid = (int) $rekodi['id'];
        $sb  = $sababu !== null ? mb_substr($sababu, 0, 255) : null;
        $st->bind_param('ssssi', $hali, $outcome, $sb, $kliqo_id, $rid);
        $st->execute();
        $st->close();
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

// ══════════════════════════════════════════════════════════════════
//  6. KUUNGANISHA NA PPPoE
// ══════════════════════════════════════════════════════════════════
//
// Hizi ndizo njia TATU ambazo mfumo unatuma SMS. Zote zinafuata kanuni
// ile ile: zinarudisha array, hazitupi exception, na HAKUNA moja
// inayoruhusiwa kuzuia kazi iliyoiita.
//
// Mlaji wa smsPppMalipo() ni pppCompletePayment() — njia ya PESA.
// Hivyo kama kuna faili moja kwenye mradi huu ambapo "SMS isivunje
// kitu kingine" ni sheria na siyo ushauri, ni hii.

/** Jina la kwanza pekee. 'Amiri Mussa Juma' -> 'Amiri'. */
function smsJinaFupi(?string $kamili, string $chaguo = 'mteja'): string
{
    $kamili = trim((string) $kamili);
    if ($kamili === '') {
        return $chaguo;
    }
    $sehemu = preg_split('/\s+/', $kamili);
    $jina   = $sehemu[0] ?? $chaguo;
    // Jina refu lisivunje bajeti ya herufi 160.
    return mb_substr($jina, 0, 20);
}

/**
 * Bei ya kulipa kwa mteja huyu.
 *
 * bei_maalum inashinda bei ya plan — ni sheria ile ile ya
 * pppHesabuOmbi(). Tunaisoma hapa tena badala ya kuipokea kwa sababu
 * mlaji (cron) hana plan kwenye row yake.
 */
function smsPppBei($conn, array $mteja): float
{
    if (isset($mteja['bei_maalum']) && $mteja['bei_maalum'] !== null && (float) $mteja['bei_maalum'] > 0) {
        return (float) $mteja['bei_maalum'];
    }
    if (isset($mteja['bei']) && $mteja['bei'] !== null) {
        return (float) $mteja['bei'];
    }
    if (empty($mteja['plan_id'])) {
        return 0.0;
    }
    try {
        $st = $conn->prepare("SELECT bei, bei_ya_ofa FROM ppp_plans WHERE id = ? LIMIT 1");
        $pid = (int) $mteja['plan_id'];
        $st->bind_param('i', $pid);
        $st->execute();
        $p = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$p) {
            return 0.0;
        }
        $ofa = $p['bei_ya_ofa'];
        return ($ofa !== null && (float) $ofa > 0) ? (float) $ofa : (float) $p['bei'];
    } catch (Throwable $e) {
        return 0.0;
    }
}

/**
 * ONYO: muda unaisha karibu.
 *
 * Reference ina tarehe, hivyo cron inayokimbia kila dakika 5
 * (= mara 288 kwa siku) inatuma SMS MOJA. Bila hiyo tungelipia 288.
 */
function smsPppOnyo($conn, array $mteja): array
{
    $simu = (string) ($mteja['simu'] ?? '');
    if ($simu === '') {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Mteja hana namba ya simu.'];
    }

    return smsTuma(
        $conn,
        $simu,
        smsTemplatePppOnyo(
            smsJinaFupi($mteja['jina_kamili'] ?? null),
            $mteja['paid_until'] ?? null,
            smsPppBei($conn, $mteja)
        ),
        smsRef('PPPONYO', (int) $mteja['id']),
        'ppp_expiry_warning',
        (int) $mteja['user_id']
    );
}

/**
 * IMEISHA: mteja amekatwa.
 *
 * Inaitwa TU pale router IMEKUBALI kukata. Kumwambia mteja "umekatwa"
 * wakati router ilikuwa chini na bado anatumia intaneti kungekuwa
 * uongo — na simu ya kulalamika. Ndiyo maana ppp_expire.php inaiita
 * kwenye tawi la 'imekatwa' pekee.
 */
function smsPppImeisha($conn, array $mteja): array
{
    $simu = (string) ($mteja['simu'] ?? '');
    if ($simu === '') {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Mteja hana namba ya simu.'];
    }

    return smsTuma(
        $conn,
        $simu,
        smsTemplatePppImeisha(
            smsJinaFupi($mteja['jina_kamili'] ?? null),
            smsPppBei($conn, $mteja)
        ),
        smsRef('PPPCUT', (int) $mteja['id']),
        'ppp_expired',
        (int) $mteja['user_id']
    );
}

/**
 * MALIPO: tumepokea pesa.
 *
 * $offline = true inamaanisha malipo yamehifadhiwa LAKINI router
 * haijarekebishwa — mteja AMELIPA na HAINGII. Ujumbe wake ni wa
 * ukweli, siyo wa kutuliza: kumwambia "umeunganishwa" wakati haingii
 * kungemfanya apige simu akiwa amekasirika zaidi, na tungekuwa
 * tumedanganya.
 *
 * Reference HAINA tarehe ('' kama kipindi): inatokana na payment_id,
 * ambayo ni ya mara moja kabisa. Webhook ya Snippe ikifika mara tano
 * (wanajaribu tena), SMS inaenda MARA MOJA.
 */
function smsPppMalipo($conn, array $mteja, $kiasi, ?string $paid_until,
                      int $payment_id, bool $offline = false): array
{
    $simu = (string) ($mteja['simu'] ?? '');
    if ($simu === '') {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Mteja hana namba ya simu.'];
    }

    $jina = smsJinaFupi($mteja['jina_kamili'] ?? null);

    $ujumbe = $offline
        ? smsTemplatePppMalipoOffline($jina, $kiasi)
        : smsTemplatePppMalipo($jina, $kiasi, $paid_until);

    return smsTuma(
        $conn,
        $simu,
        $ujumbe,
        smsRef('PPPPAY', $payment_id, ''),
        'ppp_payment',
        (int) $mteja['user_id']
    );
}

// ══════════════════════════════════════════════════════════════════
//  7. LEDGER YETU WENYEWE
// ══════════════════════════════════════════════════════════════════
//
// Hii ndiyo chanzo CHETU cha ukweli kuhusu matumizi ya SMS, na kwa
// sasa ndiyo chanzo PEKEE: GET /v1/wallet na GET /v1/usage zinarudisha
// 403 kwa key yetu (hakuna wallet.view wala usage.view).
//
// `price_tzs` inatoka KWA KLIQO kwenye kila jibu la kutuma, hivyo
// jumla yake ni gharama HALISI waliyotuambia - siyo kadirio letu.
// Ikiwa 0 kila mahali, hiyo yenyewe ni taarifa (kifurushi cha bure,
// au bei inapangwa baadaye), siyo bug.

/** Muhtasari wa SMS zote: hesabu, sehemu, na gharama kwa hali. */
function smsLedger($conn, ?int $user_id = null, int $siku = 30): array
{
    $kifungo = $user_id !== null ? ' AND user_id = ?' : '';

    $sql = "SELECT hali,
                   COUNT(*)            AS hesabu,
                   SUM(segments)       AS sehemu,
                   SUM(COALESCE(price_tzs,0)) AS gharama
              FROM sms_messages
             WHERE created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)" . $kifungo . "
          GROUP BY hali";

    $st = $conn->prepare($sql);
    if ($user_id !== null) { $st->bind_param('ii', $siku, $user_id); }
    else                   { $st->bind_param('i', $siku); }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $out = ['kwa_hali' => [], 'jumla' => 0, 'sehemu' => 0, 'gharama' => 0.0];
    foreach ($rows as $r) {
        $out['kwa_hali'][$r['hali']] = [
            'hesabu'  => (int) $r['hesabu'],
            'sehemu'  => (int) $r['sehemu'],
            'gharama' => (float) $r['gharama'],
        ];
        // 'skipped' HAIHESABIWI kwenye jumla: hakuna ombi lililotumwa,
        // hivyo haikugharimu kitu.
        if ($r['hali'] !== 'skipped') {
            $out['jumla']   += (int) $r['hesabu'];
            $out['sehemu']  += (int) $r['sehemu'];
            $out['gharama'] += (float) $r['gharama'];
        }
    }
    return $out;
}

/** Matumizi kwa aina ya ujumbe - kujua ni nini kinatumia pesa. */
function smsLedgerKwaAina($conn, ?int $user_id = null, int $siku = 30): array
{
    $kifungo = $user_id !== null ? ' AND user_id = ?' : '';
    $sql = "SELECT aina, COUNT(*) hesabu, SUM(segments) sehemu,
                   SUM(COALESCE(price_tzs,0)) gharama
              FROM sms_messages
             WHERE hali <> 'skipped'
               AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)" . $kifungo . "
          GROUP BY aina ORDER BY hesabu DESC";
    $st = $conn->prepare($sql);
    if ($user_id !== null) { $st->bind_param('ii', $siku, $user_id); }
    else                   { $st->bind_param('i', $siku); }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

/** SMS za hivi karibuni, kwa ukurasa wa admin. */
function smsZaKaribuni($conn, ?int $user_id = null, int $kikomo = 50): array
{
    $kifungo = $user_id !== null ? ' WHERE user_id = ?' : '';
    $sql = "SELECT id, phone, aina, hali, outcome, segments, price_tzs,
                   LEFT(message, 90) AS ujumbe, kosa, created_at
              FROM sms_messages" . $kifungo . "
          ORDER BY id DESC LIMIT ?";
    $st = $conn->prepare($sql);
    if ($user_id !== null) { $st->bind_param('ii', $user_id, $kikomo); }
    else                   { $st->bind_param('i', $kikomo); }
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

// ══════════════════════════════════════════════════════════════════
//  8. HOTSPOT (VOCHA) NA RESELLER
// ══════════════════════════════════════════════════════════════════
//
// Hizi ni SMS za wateja HALISI wa Tech5G. Awamu ya kwanza ya SMS
// iligusa PPPoE pekee, na ppp_customers ni TUPU - hivyo mfumo wote wa
// SMS ulikuwa umejengwa lakini haukufika mtu hata mmoja. Wateja wa
// kweli ni wa hotspot: ~69 vocha kwa siku, ~1,353 kwa mwezi zenye
// namba ya simu.
//
// ── URefu: KILA TEMPLATE NI SEHEMU MOJA, HATA KWA DATA MBAYA ──
//
// Jina la reseller, label ya router na kodi ya vocha zote zinatoka
// kwa watumiaji, hivyo zinaweza kuwa ndefu kupita kiasi. Zote
// zinakatwa kwa mb_substr KABLA ya kuingia kwenye template.
// tests/test_kliqo_sms.php inakagua kila moja kwa data ya hali
// mbaya zaidi (jina la herufi 60, label ya herufi 60).

/** Mzunguko kwa Kiswahili, kwa ujumbe wa vocha. */
function smsMuda(int $siku): string
{
    if ($siku === 1)  return 'siku 1';
    if ($siku === 7)  return 'wiki 1';
    if ($siku === 30) return 'mwezi 1';
    return 'siku ' . $siku;
}

/**
 * VOCHA IMETOLEWA - ujumbe muhimu kuliko zote hapa.
 *
 * Mteja amelipa na kodi yake inaonekana kwenye SKRINI pekee. Akifunga
 * ukurasa, au intaneti ikikatika kabla aione, amelipa na hana kitu -
 * na hali ya 'paid-pending-voucher' inathibitisha hilo hutokea.
 * SMS inafanya kodi IREJESHEKE: iko kwenye simu yake, haiwezi
 * kupotea kwa kufunga ukurasa.
 */
function smsTemplateVocha(string $kodi, int $siku): string
{
    return 'Tech5G: Vocha yako ni ' . mb_substr($kodi, 0, 16)
         . '. Muda: ' . smsMuda($siku)
         . '. Hifadhi namba hii ili uingie tena. Asante.';
}

/**
 * ONYO: vocha inakaribia kuisha.
 *
 * ── KWA NINI VOCHA ZA SIKU MOJA HAZIPATI ONYO ──
 *
 * Vocha 4,817 kati ya 5,061 ni za SIKU MOJA. Onyo kwa hizo
 * lingemfikia mteja masaa machache baada ya kununua - hakuna
 * kinachoweza kufanywa nalo, na ni SMS inayolipiwa. Onyo lina maana
 * tu pale muda ni mrefu kiasi kwamba mteja anaweza kupanga: wiki na
 * mwezi (244 pekee, lakini ndizo zinazogharimu zaidi kupoteza).
 */
function smsTemplateVochaOnyo(string $kodi, ?string $inaisha): string
{
    return 'Tech5G: Vocha yako ' . mb_substr($kodi, 0, 16)
         . ' inaisha ' . smsTarehe($inaisha)
         . '. Nunua nyingine mapema ili intaneti yako isikatike. Asante.';
}

/** Vocha muda wake umeisha. */
function smsTemplateVochaImeisha(string $kodi): string
{
    return 'Tech5G: Vocha ' . mb_substr($kodi, 0, 16)
         . ' muda wake umeisha. Nunua nyingine ili kuendelea na intaneti. Asante.';
}

/** Reseller amethibitisha barua pepe - akaunti ni hai. */
function smsTemplateResellerKaribu(string $jina): string
{
    return 'Tech5G: Hongera ' . smsJinaFupi($jina, 'rafiki')
         . '! Akaunti yako imethibitishwa. Ingia tech5g.co.tz kuanza kutoa vocha. Karibu.';
}

/** Usajili (subscription) umeanza. */
function smsTemplateUsajiliHai(string $jina, ?string $unaisha): string
{
    return 'Tech5G: Hongera ' . smsJinaFupi($jina, 'rafiki')
         . '! Usajili wako umeanza, unaisha ' . smsTarehe($unaisha)
         . '. Karibu Tech5G.';
}

/** Cash-out imefanikiwa. */
function smsTemplateCashOut($kiasi, string $simu): string
{
    return 'Tech5G: Malipo yako ya TSh ' . smsPesa($kiasi)
         . ' yametumwa kwa ' . kliqoLocalPhone($simu) . '. Asante.';
}

/**
 * Router imezima au imerudi.
 *
 * Ujumbe wa kuzima unasema WAZI athari kwa mteja ("wateja hawatapata
 * vocha") na kwamba pesa HAZIPOTEI - hiyo ndiyo swali la kwanza la
 * reseller, na barua pepe iliyopo inalijibu vivyo hivyo.
 */
function smsTemplateRouterHali(string $label, bool $imezima): string
{
    $l = mb_substr($label, 0, 24);
    return $imezima
        ? 'Tech5G: Router ' . $l . ' haifikiki. Wateja hawatapata vocha mpaka irudi. '
          . 'Pesa zao HAZIPOTEI. Angalia umeme na intaneti.'
        : 'Tech5G: Router ' . $l . ' imerudi mtandaoni. Vocha zilizosubiri zinatolewa sasa.';
}

// ── Wiring ──
//
// Zote zinarudisha array na HAZITUPI exception (smsTuma inashughulikia
// hilo). Zote zinakagua namba kwanza: mteja asiye na namba HAACHI
// rekodi, kwa sababu hakuna kitu kilichokuwa kinaweza kutumwa.

/** Vocha imetolewa. Reference ni ya vocha - mara MOJA kabisa. */
function smsVochaImetolewa($conn, int $user_id, int $voucher_id, ?string $simu,
                           string $kodi, int $siku): array
{
    if (!$simu) {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Hakuna namba ya simu.'];
    }
    return smsTuma($conn, $simu, smsTemplateVocha($kodi, $siku),
                   smsRef('VOCHA', $voucher_id, ''), 'voucher_issued', $user_id);
}

/**
 * Onyo la vocha. Reference HAINA tarehe: vocha moja inaisha MARA MOJA,
 * hivyo onyo ni mara moja kabisa. Dirisha la siku 2 pamoja na cron ya
 * dakika 5 kungemaanisha SMS 576 bila kinga hii.
 */
function smsVochaOnyo($conn, int $user_id, int $voucher_id, ?string $simu,
                      string $kodi, ?string $inaisha): array
{
    if (!$simu) {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Hakuna namba ya simu.'];
    }
    return smsTuma($conn, $simu, smsTemplateVochaOnyo($kodi, $inaisha),
                   smsRef('VOCHAONYO', $voucher_id, ''), 'voucher_warning', $user_id);
}

/** Vocha imeisha muda. */
function smsVochaImeisha($conn, int $user_id, int $voucher_id, ?string $simu,
                         string $kodi): array
{
    if (!$simu) {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Hakuna namba ya simu.'];
    }
    return smsTuma($conn, $simu, smsTemplateVochaImeisha($kodi),
                   smsRef('VOCHAEXP', $voucher_id, ''), 'voucher_expired', $user_id);
}

/** Reseller amethibitishwa. */
function smsResellerKaribu($conn, int $user_id, ?string $simu, string $jina): array
{
    if (!$simu) {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Hakuna namba ya simu.'];
    }
    return smsTuma($conn, $simu, smsTemplateResellerKaribu($jina),
                   smsRef('KARIBU', $user_id, ''), 'reseller_welcome', $user_id);
}

/** Usajili umeanza. Reference ina mwaka: usajili ni wa mwaka mmoja. */
function smsUsajiliHai($conn, int $user_id, ?string $simu, string $jina,
                       ?string $unaisha): array
{
    if (!$simu) {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Hakuna namba ya simu.'];
    }
    return smsTuma($conn, $simu, smsTemplateUsajiliHai($jina, $unaisha),
                   smsRef('USAJILI', $user_id, 'Y'), 'subscription_active', $user_id);
}

/** Cash-out imefanikiwa. Reference ni ya payout - mara MOJA kabisa. */
function smsCashOutImelipwa($conn, int $user_id, int $payout_id, ?string $simu,
                            $kiasi): array
{
    if (!$simu) {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Hakuna namba ya simu.'];
    }
    return smsTuma($conn, $simu, smsTemplateCashOut($kiasi, $simu),
                   smsRef('CASHOUT', $payout_id, ''), 'cashout_paid', $user_id);
}

/**
 * Router imezima/imerudi.
 *
 * Reference ina SAA, siyo siku: router inayoparuka (flapping) ingeweza
 * kutuma SMS nyingi kwa siku moja, lakini mara moja kwa saa kwa kila
 * mpito ni kiwango kinachovumilika. (router_health_check.php yenyewe
 * inatangaza kwa MABADILIKO ya hali pekee, hivyo hii ni safu ya pili.)
 */
function smsRouterHali($conn, int $user_id, int $router_id, ?string $simu,
                       string $label, bool $imezima): array
{
    if (!$simu) {
        return ['ok' => false, 'imetumwa' => false, 'duplicate' => false,
                'id' => null, 'hali' => 'no_phone', 'kosa' => 'Hakuna namba ya simu.'];
    }
    $hali = $imezima ? 'DOWN' : 'UP';
    return smsTuma($conn, $simu, smsTemplateRouterHali($label, $imezima),
                   smsRef('RTR' . $hali, $router_id, 'YmdH'), 'router_alert', $user_id);
}
