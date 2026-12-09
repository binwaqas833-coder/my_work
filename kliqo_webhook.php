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
 *  JAMBO MUHIMU KULIKO YOTE: SAINI HAIJAANDIKWA KWENYE DOCS
 * ══════════════════════════════════════════════════════════════════
 *
 * Docs ya Kliqo inasema, kwa maneno yao: "Every delivery is signed and
 * carries an event id and a timestamp. Verify the signature before
 * acting, reject anything older than a few minutes, and de-duplicate
 * on the event id - delivery is at-least-once, so the same event can
 * arrive twice."
 *
 * Wanaagiza kuthibitisha saini — LAKINI HAWATAJI jina la header wala
 * algorithm. Nilitafuta kwenye bundle yote ya docs yao: hakuna 'hmac',
 * 'signing', 'whsec', 'sha256=', 'X-Kliqo-Signature' — kitu chochote.
 * Maneno 'kliqo-' matatu yaliyopo ni njia ya logo na ufunguo wa theme.
 *
 * Hivyo faili hii ina hali MBILI:
 *
 *  1. SAINI HAIJASANIDIWA (KLIQO_WEBHOOK_READY = false) — hali ya sasa.
 *     Tunaandika tukio, tunaandika HEADER ZOTE zilizofika kwenye
 *     error_logs, na HATUTENDI CHOCHOTE. Tukio moja halisi linatosha
 *     kutufichua jina la header na muundo wake (hex au base64, urefu
 *     wake unasema sha1 au sha256). Kisha tunaweka KLIQO_WEBHOOK_SECRET,
 *     KLIQO_WEBHOOK_SIG_HEADER na scheme — na hali ya 2 inaanza.
 *
 *  2. SAINI IMESANIDIWA — tunathibitisha KABLA ya kutenda, na tukio
 *     lenye saini mbaya linakataliwa kwa 401.
 *
 * ── KWA NINI TUNAJIBU 200 TUSIPOWEZA KUTHIBITISHA ──
 *
 * Docs: "An endpoint that keeps failing is disabled, and you are told."
 * Kama tungejibu 401 kwa kila tukio wakati hatujui saini, Kliqo
 * wangeizima endpoint — na tungepoteza NJIA YENYEWE ya kujifunza
 * muundo wa saini. Hivyo tunakubali kupokea, tunakataa KUTENDA.
 *
 * Hii inakubalika HAPA kwa sababu MOJA tu, na ni muhimu kuitaja:
 * matukio haya ni TAARIFA. Thamani yao kubwa ni kugeuza 'sent' kuwa
 * 'delivered' kwenye safu ya hali. Kupoteza tukio HAKUGHARIMU pesa,
 * hakumnyimi mteja intaneti, na hakutoi vocha. Kama hii ingekuwa
 * webhook ya MALIPO, jibu lingekuwa 500 — ili wajaribu tena hadi
 * tuweze kuthibitisha. Tofauti hiyo ndiyo inayofanya 200 kuwa sahihi
 * hapa na kuwa kosa kubwa huko.
 * ------------------------------------------------------------------
 */

include 'login_signup.php';
require_once 'sms_helper.php';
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

/**
 * Thibitisha saini kwa muundo ULIOSANIDIWA.
 *
 * HAIKISII. Kama scheme haijulikani, inarudisha false — siyo true.
 * Validator inayokubali kwa kutokuwa na uhakika si validator.
 */
function kliqoVerifyWebhook(string $raw, string $saini, string $timestamp): bool
{
    if (!KLIQO_WEBHOOK_READY || $saini === '') {
        return false;
    }

    // Baadhi ya langos wanatanguliza 'sha256='. Tunaiondoa kama ipo.
    $saini = trim($saini);
    if (($p = strpos($saini, '=')) !== false && $p <= 8) {
        $saini = substr($saini, $p + 1);
    }

    $scheme = KLIQO_WEBHOOK_SIG_SCHEME;
    $data   = (strpos($scheme, 'ts.') === 0) ? ($timestamp . '.' . $raw) : $raw;
    $b64    = (substr($scheme, -4) === '.b64');

    $hesabu = hash_hmac('sha256', $data, KLIQO_WEBHOOK_SECRET, $b64);
    if ($b64) {
        $hesabu = base64_encode($hesabu);
    }

    return hash_equals($hesabu, $saini);
}

$hdrs      = kliqoKusanyaHeaders();
$sig_key   = KLIQO_WEBHOOK_SIG_HEADER;
$ts_key    = KLIQO_WEBHOOK_TS_HEADER;
$signature = $sig_key !== '' ? (string) ($_SERVER[$sig_key] ?? '') : '';
$timestamp = $ts_key  !== '' ? (string) ($_SERVER[$ts_key]  ?? '') : '';

$imethibitishwa = kliqoVerifyWebhook($rawBody, $signature, $timestamp);

// ── 2. Soma tukio (tunahitaji event id ili ku-dedupe, hata
//       tusipotenda) ──
$event = json_decode($rawBody, true);
if (!is_array($event)) {
    kliqoJibu(400, ['received' => false, 'message' => 'Payload haieleweki.']);
}

$aina     = (string) ($event['type'] ?? $event['event'] ?? '');
$data     = is_array($event['data'] ?? null) ? $event['data'] : $event;
$event_id = (string) ($event['id'] ?? $event['event_id'] ?? $data['event_id'] ?? '');

// ── 3. SAINI HAIJAJULIKANA: andika, fichua, SIMAMA ──
if (!KLIQO_WEBHOOK_READY) {
    logSystemError($conn, 'kliqo_webhook.php',
        'Tukio la Kliqo limefika LAKINI saini haijasanidiwa - HAKUNA kilichotendwa. '
      . 'Header zilizo hapa chini zinaonyesha jina la saini; weka '
      . 'KLIQO_WEBHOOK_SIG_HEADER + KLIQO_WEBHOOK_SECRET kwenye secrets.env.', [
        'context' => [
            'aina'     => mb_substr($aina, 0, 60),
            'event_id' => mb_substr($event_id, 0, 80),
            'headers'  => $hdrs,
            'body'     => mb_substr($rawBody, 0, 1500),
        ],
    ]);
    // 200 kwa makusudi — angalia maelezo juu ya faili.
    kliqoJibu(200, ['received' => true,
                    'message'  => 'Imepokelewa; uthibitishaji wa saini haujasanidiwa.']);
}

// ── 4. Saini ipo lakini si sahihi: KATAA ──
if (!$imethibitishwa) {
    logSystemError($conn, 'kliqo_webhook.php', 'Webhook ya Kliqo yenye saini isiyo sahihi imekataliwa.', [
        'context' => [
            'ip'        => $_SERVER['REMOTE_ADDR'] ?? '',
            'ina_saini' => $signature !== '',
            'aina'      => mb_substr($aina, 0, 60),
        ],
    ]);
    kliqoJibu(401, ['received' => false, 'message' => 'Saini si sahihi.']);
}

// ── 5. Tukio la zamani: kataa (docs: "reject anything older than a
//       few minutes") ──
if ($timestamp !== '') {
    $ts = is_numeric($timestamp) ? (int) $timestamp : (int) strtotime($timestamp);
    if ($ts > 0 && abs(time() - $ts) > KLIQO_WEBHOOK_MAX_AGE) {
        kliqoJibu(400, ['received' => false, 'message' => 'Tukio ni la zamani sana.']);
    }
}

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
