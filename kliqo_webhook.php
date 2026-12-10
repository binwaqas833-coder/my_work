<?php
/**
 * kliqo_webhook.php
 * ------------------------------------------------------------------
 * Inaitwa NA KLIQO YENYEWE, siyo na browser ya mtu.
 *
 * Matukio ya SMS:  sms.sent | sms.delivered | sms.failed
 *
 * URL hii inasajiliwa kwenye CONSOLE ya Kliqo — docs yao wanasema
 * wazi: "Endpoints are managed from the console - there is no API for
 * registering one yet." Hivyo tofauti na Snippe (ambapo tunatuma
 * webhook_url kwenye kila ombi), hii inahitaji mtu kuiweka kwa mkono:
 *
 *     https://tech5g.co.tz/kliqo_webhook.php
 *
 * ══════════════════════════════════════════════════════════════════
 *  SAINI: SIRI TUNAYO, MUUNDO HATUJUI (BADO)
 * ══════════════════════════════════════════════════════════════════
 *
 * Docs ya Kliqo inaagiza, kwa maneno yao: "Every delivery is signed
 * and carries an event id and a timestamp. Verify the signature
 * before acting, reject anything older than a few minutes, and
 * de-duplicate on the event id - delivery is at-least-once, so the
 * same event can arrive twice."
 *
 * Wanaagiza kuthibitisha - LAKINI HAWATAJI jina la header wala
 * algorithm. Nilitafuta bundle yote ya docs yao: hakuna 'hmac',
 * 'signing', 'whsec', 'sha256=', 'X-Kliqo-Signature'.
 *
 * Tunayo siri (`whsec_...`). Hivyo kliqoWebhookVerify() inachambua
 * header ZOTE na kujaribu miundo 18 (payload x ufunguo x usimbaji).
 *
 * ── KUJARIBU MIUNDO MINGI *SI* KUDHOOFISHA USALAMA ──
 *
 * Kila muundo ni HMAC HALISI kwa siri yetu. Mtu asiyekuwa na siri
 * HAWEZI kutoa saini sahihi kwa muundo WOWOTE - majaribio ya 'siri
 * ya mshambuliaji' kwenye tests/test_kliqo_webhook.php yanathibitisha
 * hili kwa miundo sita. Udhaifu ungekuwa KUKUBALI ombi
 * tusiloweza kuthibitisha, na hilo HATUFANYI kamwe.
 *
 * ── HALI TATU ──
 *
 *  1. Siri haipo       -> andika header, HAITENDI, jibu 200.
 *  2. Siri ipo, muundo haujabanwa:
 *       - umelingana   -> TENDA, na andika muundo ili ubanwe.
 *       - haukulingana -> andika header, HAITENDI, jibu 200.
 *  3. Muundo UMEBANWA  -> umelingana: tenda. Haukulingana: 401.
 *
 * ── KWA NINI 200 NA SIYO 401 KABLA YA KUBANA ──
 *
 * Docs: "An endpoint that keeps failing is disabled, and you are
 * told." Kujibu 401 kwa kila tukio wakati bado tunajifunza muundo
 * kungesababisha Kliqo kuizima endpoint - na hiyo ndiyo NJIA YENYEWE
 * ya kujifunza muundo. Tunakubali kupokea, tunakataa KUTENDA.
 *
 * Hii inakubalika kwa sababu MOJA: matukio haya ni TAARIFA. Kupoteza
 * tukio hakughalimu pesa, hakumnyimi mteja intaneti, hakutoi vocha.
 * Kwa webhook ya MALIPO jibu lingekuwa 500 - ili wajaribu tena hadi
 * tuweze kuthibitisha. Tofauti hiyo ndiyo inayofanya 200 kuwa sahihi
 * hapa na kuwa kosa kubwa huko.
 * ------------------------------------------------------------------
 */

include 'login_signup.php';
require_once 'sms_helper.php';
require_once 'kliqo_webhook_verify.php';
require_once 'error_logger.php';

header('Content-Type: application/json');

function kliqoJibu(int $code, array $data)
{
    http_response_code($code);
    echo json_encode($data);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    kliqoJibu(405, ['received' => false, 'message' => 'POST pekee.']);
}

// ── 1. BODY GHAFI (siyo $_POST — saini ni ya bytes halisi) ──
$rawBody = file_get_contents('php://input');

/**
 * Kusanya header ZOTE zilizofika, bila siri.
 *
 * Saini YENYEWE si siri — inasafiri wazi na ni MAC, siyo key. Hivyo
 * tunaiandika, na ndiyo inayotufichua algorithm. Authorization na
 * Cookie ZINAFICHWA kwa sababu zile ni siri halisi.
 */
function kliqoKusanyaHeaders(): array
{
    $out = [];
    foreach ($_SERVER as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) !== 0) {
            continue;
        }
        if (in_array($k, ['HTTP_AUTHORIZATION', 'HTTP_COOKIE', 'HTTP_PROXY_AUTHORIZATION'], true)) {
            $out[$k] = '[imefichwa]';
            continue;
        }
        $out[$k] = mb_substr((string) $v, 0, 200);
    }
    return $out;
}

$hdrs = kliqoKusanyaHeaders();

// Thibitisha. kliqoWebhookVerify() inachambua header zote yenyewe -
// hatuhitaji kujua jina la saini mapema, na inatuambia MUUNDO
// uliolingana ili tuubane baadaye.
$uth = kliqoWebhookVerify(
    $rawBody,
    $_SERVER,
    KLIQO_WEBHOOK_SECRET,
    KLIQO_WEBHOOK_MAX_AGE,
    KLIQO_WEBHOOK_SIG_SCHEME ?: null
);
$imethibitishwa = $uth['ok'];
$timestamp      = $uth['ts'] !== null ? (string) $uth['ts'] : '';

// ── 2. Soma tukio (tunahitaji event id ili ku-dedupe, hata
//       tusipotenda) ──
$event = json_decode($rawBody, true);
if (!is_array($event)) {
    kliqoJibu(400, ['received' => false, 'message' => 'Payload haieleweki.']);
}

$aina     = (string) ($event['type'] ?? $event['event'] ?? '');
$data     = is_array($event['data'] ?? null) ? $event['data'] : $event;
$event_id = (string) ($event['id'] ?? $event['event_id'] ?? $data['event_id'] ?? '');

// ── 3. HAIJATHIBITISHWA ──
if (!$imethibitishwa) {

    // (a) Hakuna siri kabisa: hali ya awali ya kusanidi.
    if (!KLIQO_WEBHOOK_READY) {
        logSystemError($conn, 'kliqo_webhook.php',
            'Tukio la Kliqo limefika LAKINI KLIQO_WEBHOOK_SECRET haipo - HAKUNA kilichotendwa.', [
            'context' => ['aina' => mb_substr($aina, 0, 60),
                          'event_id' => mb_substr($event_id, 0, 80),
                          'headers' => $hdrs, 'body' => mb_substr($rawBody, 0, 1500)],
        ]);
        kliqoJibu(200, ['received' => true,
                        'message'  => 'Imepokelewa; siri ya webhook haijasanidiwa.']);
    }

    // (b) Siri ipo na muundo UMEBANWA: hii ni jambo la kutiliwa shaka.
    //     Tunajua muundo unafanya kazi, hivyo kushindwa kunamaanisha
    //     saini si sahihi kweli -> kataa.
    if (KLIQO_WEBHOOK_STRICT) {
        logSystemError($conn, 'kliqo_webhook.php',
            'Webhook ya Kliqo yenye saini ISIYO SAHIHI imekataliwa (muundo umebanwa).', [
            'context' => ['ip' => $_SERVER['REMOTE_ADDR'] ?? '',
                          'sababu' => $uth['sababu'],
                          'saini_zilizoonekana' => $uth['saini_zilizoonekana'],
                          'aina' => mb_substr($aina, 0, 60)],
        ]);
        kliqoJibu(401, ['received' => false, 'message' => 'Saini si sahihi.']);
    }

    // (c) Siri ipo lakini muundo HAUJABANWA bado, na hakuna muundo
    //     uliolingana. Mbili zinawezekana: saini ya uongo, AU Kliqo
    //     wanatumia muundo usiomo kwenye 18 yetu.
    //
    //     HATUTENDI CHOCHOTE - hiyo ni sehemu ya usalama na
    //     haibadiliki. Lakini tunajibu 200, kwa sababu docs yao
    //     wanasema endpoint inayoshindikana INAZIMWA, na hiyo
    //     ingetunyima njia ya kujifunza muundo. Header zote
    //     zinaandikwa ili tuone muundo halisi.
    logSystemError($conn, 'kliqo_webhook.php',
        'Tukio la Kliqo HALIKUTHIBITISHWA kwa muundo wowote wa 18 - HAKUNA kilichotendwa. '
      . 'Header zipo hapa chini; kama hili ni tukio halisi, muundo wao hauko kwenye '
      . 'orodha yetu na unahitaji kuongezwa.', [
        'context' => ['aina' => mb_substr($aina, 0, 60),
                      'sababu' => $uth['sababu'],
                      'saini_zilizoonekana' => $uth['saini_zilizoonekana'],
                      'headers' => $hdrs, 'body' => mb_substr($rawBody, 0, 1500)],
    ]);
    kliqoJibu(200, ['received' => true,
                    'message'  => 'Imepokelewa; saini haijathibitishwa.']);
}

// ── 4. IMETHIBITISHWA. Andika MUUNDO mara ya kwanza ──
// Hii ndiyo kusudi la hali ya kujifunza: tukio HALISI linatuambia
// muundo wao. Baada ya kuona hii, weka KLIQO_WEBHOOK_SIG_SCHEME na
// kuanzia hapo muundo mmoja pekee unakaguliwa (na saini mbaya
// inapata 401).
if (!KLIQO_WEBHOOK_STRICT) {
    logSystemError($conn, 'kliqo_webhook.php',
        'MUUNDO WA SAINI YA KLIQO UMEJULIKANA: ' . $uth['scheme']
      . ' (header: ' . $uth['header'] . ')'
      . ' -- weka KLIQO_WEBHOOK_SIG_SCHEME="' . $uth['scheme'] . '" kwenye secrets.env '
      . 'na FPM pool, kisha reload. Baada ya hapo saini mbaya itapata 401.', [
        'context' => ['scheme' => $uth['scheme'], 'header' => $uth['header'],
                      'aina' => mb_substr($aina, 0, 60)],
    ]);
}

// Ukaguzi wa muda umefanywa NDANI ya kliqoWebhookVerify() - baada ya
// saini kuthibitishwa, siyo kabla. Mpangilio huo ni wa makusudi: mtu
// asiyekuwa na siri hapaswi kuwa na njia ya kujua kwamba muda wake
// ulikataliwa.

if ($aina === '') {
    kliqoJibu(400, ['received' => false, 'message' => 'Aina ya tukio haipo.']);
}

// ── 6. DEDUPE: event id ni PRIMARY KEY ──
// Docs: "de-duplicate on the event id - delivery is at-least-once".
// INSERT inayogonga duplicate key = tukio hili limeshachakatwa.
if ($event_id !== '') {
    try {
        $st = $conn->prepare(
            "INSERT INTO sms_webhook_events (event_id, aina, payload) VALUES (?, ?, ?)"
        );
        $eid = mb_substr($event_id, 0, 128);
        $an  = mb_substr($aina, 0, 64);
        $pl  = mb_substr($rawBody, 0, 60000);
        $st->bind_param('sss', $eid, $an, $pl);
        $st->execute();
        $st->close();
    } catch (mysqli_sql_exception $e) {
        if ((int) $e->getCode() === 1062) {
            kliqoJibu(200, ['received' => true, 'message' => 'Tukio limeshachakatwa.']);
        }
        // Kosa lingine la DB: tunaendelea. Kuchakata tukio mara mbili
        // hapa ni salama (ni UPDATE ya hali), kupoteza ni hasara.
    }
}

// ── 7. Tenda ──
try {
    $kliqo_id = (string) ($data['id'] ?? $data['sms_id'] ?? '');
    $ref      = (string) ($data['reference'] ?? '');
    $outcome  = isset($data['outcome']) ? (string) $data['outcome'] : null;
    $sababu   = isset($data['reason']) ? (string) $data['reason'] : null;

    $ramani = [
        'sms.sent'      => 'sent',
        'sms.delivered' => 'delivered',
        'sms.failed'    => 'failed',
    ];

    if (!isset($ramani[$aina])) {
        // Matukio ya campaign, WhatsApp, verification — hatuyatumii bado.
        kliqoJibu(200, ['received' => true, 'message' => 'Aina haitumiki: ' . $aina]);
    }

    $imepatikana = smsSasishaKutokaTukio(
        $conn, $kliqo_id, $ref, $ramani[$aina], $outcome, $sababu
    );

    if (!$imepatikana) {
        // Tukio halali la SMS tusiyoijua. Inaweza kuwa SMS iliyotumwa
        // kutoka console yao, siyo kutoka mfumo huu.
        logSystemError($conn, 'kliqo_webhook.php',
            'Tukio la SMS ambayo haipo kwenye sms_messages.', [
            'context' => ['aina' => $aina, 'kliqo_id' => mb_substr($kliqo_id, 0, 64),
                          'reference' => mb_substr($ref, 0, 64)],
        ]);
    }

    kliqoJibu(200, ['received' => true, 'imepatikana' => $imepatikana]);
} catch (Throwable $e) {
    // Jibu 200: tukio hili ni taarifa. Kulirudia hakutarekebisha bug
    // ya kwetu, na 500 zinazorudiwa zinazima endpoint.
    logSystemError($conn, 'kliqo_webhook.php', 'Hitilafu wakati wa kuchakata tukio la SMS.', [
        'context' => ['aina' => $aina, 'kosa' => $e->getMessage()],
    ]);
    kliqoJibu(200, ['received' => true, 'message' => 'Imepokelewa; kuchakata kumeshindikana.']);
}
