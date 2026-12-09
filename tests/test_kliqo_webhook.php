<?php
/**
 * tests/test_kliqo_webhook.php — kuthibitisha saini ya webhook
 *
 * Muundo wa saini ya Kliqo HAUJAANDIKWA kwenye docs zao. Tunayo siri
 * (`whsec_...`) lakini hatujui payload, ufunguo, wala usimbaji. Hivyo
 * kliqoWebhookVerify() inajaribu miundo 18.
 *
 * MAJARIBIO HAYA YANATHIBITISHA JAMBO MOJA MUHIMU KULIKO YOTE:
 *
 *   kujaribu miundo mingi HAKUDHOOFISHI usalama.
 *
 * Kila muundo ni HMAC halisi kwa siri yetu. Hivyo:
 *   - saini sahihi ya muundo WOWOTE  -> inakubaliwa (na muundo unajulikana)
 *   - siri TOFAUTI                   -> inakataliwa kwa miundo YOTE
 *   - body iliyobadilishwa           -> inakataliwa
 *   - saini iliyokosekana            -> inakataliwa
 *
 * Jaribio la "siri tofauti" ndilo linalothibitisha hoja: kama
 * kujaribu miundo 18 kungeruhusu mtu kuingia, jaribio hilo
 * lingefeli.
 */
$ROOT = dirname(__DIR__);
require_once $ROOT . '/kliqo_webhook_verify.php';

$SIRI = 'whsec_' . base64_encode('siri_ya_jaribio_ya_kliqo_32_bytes!');
$BODY = '{"id":"evt_abc123","type":"sms.delivered","data":{"id":"28","outcome":"delivered"}}';
$TS   = (string) time();

/** Jenga saini kwa muundo mahususi, kama lango lingefanya. */
function saini(string $payload, string $key, string $enc): string
{
    return $enc === 'hex'
        ? hash_hmac('sha256', $payload, $key)
        : base64_encode(hash_hmac('sha256', $payload, $key, true));
}

$bila   = substr($SIRI, 6);
$kbytes = base64_decode($bila, true);

kikundi('Webhook: miundo ya kawaida inakubaliwa');

// ── Standard Webhooks / Svix ──
// payload {id}.{ts}.{body}, ufunguo = base64_decode, base64, 'v1,'
$sig = saini('evt_abc123.' . $TS . '.' . $BODY, $kbytes, 'base64');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_WEBHOOK_ID'        => 'evt_abc123',
    'HTTP_WEBHOOK_TIMESTAMP' => $TS,
    'HTTP_WEBHOOK_SIGNATURE' => 'v1,' . $sig,
], $SIRI);
thibitisha($r['ok'], 'Svix/Standard Webhooks inakubaliwa');
linganisha('id.ts.body|base64|base64', $r['scheme'], 'muundo wa Svix unatambuliwa kwa jina');

// Svix kwa majina ya 'svix-*'
$r = kliqoWebhookVerify($BODY, [
    'HTTP_SVIX_ID'        => 'evt_abc123',
    'HTTP_SVIX_TIMESTAMP' => $TS,
    'HTTP_SVIX_SIGNATURE' => 'v1,' . $sig,
], $SIRI);
thibitisha($r['ok'], 'majina ya svix-* yanakubaliwa pia');

// ── Stripe ──
// payload {t}.{body}, ufunguo = siri kamili, hex, 't=..,v1=..'
$sig = saini($TS . '.' . $BODY, $SIRI, 'hex');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_KLIQO_SIGNATURE' => 't=' . $TS . ',v1=' . $sig,
], $SIRI);
thibitisha($r['ok'], 'muundo wa Stripe (t=..,v1=hex) inakubaliwa');
linganisha('ts.body|kamili|hex', $r['scheme'], 'muundo wa Stripe unatambuliwa');

// ── Rahisi: body pekee, hex ──
$sig = saini($BODY, $SIRI, 'hex');
$r = kliqoWebhookVerify($BODY, ['HTTP_X_KLIQO_SIGNATURE' => $sig], $SIRI);
thibitisha($r['ok'], 'body-pekee hex inakubaliwa');
linganisha('body|kamili|hex', $r['scheme'], 'muundo rahisi unatambuliwa');

// ── 'sha256=' prefix (GitHub) ──
$r = kliqoWebhookVerify($BODY, ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . $sig], $SIRI);
thibitisha($r['ok'], "prefix 'sha256=' inaondolewa");

// ── ts.body kwa ufunguo bila prefix, base64 ──
$sig = saini($TS . '.' . $BODY, $bila, 'base64');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_X_SIGNATURE' => $sig,
    'HTTP_X_TIMESTAMP' => $TS,
], $SIRI);
thibitisha($r['ok'], 'ufunguo bila prefix + base64 inakubaliwa');
linganisha('ts.body|bila_prefix|base64', $r['scheme'], 'muundo huo unatambuliwa');

// ── Saini nyingi kwenye header moja (Svix wakati siri inazungushwa) ──
$halali = saini('evt_abc123.' . $TS . '.' . $BODY, $kbytes, 'base64');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_WEBHOOK_ID'        => 'evt_abc123',
    'HTTP_WEBHOOK_TIMESTAMP' => $TS,
    'HTTP_WEBHOOK_SIGNATURE' => 'v1,AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= v1,' . $halali,
], $SIRI);
thibitisha($r['ok'], 'saini halali kati ya nyingi inapatikana');

kikundi('Webhook: ufunguo wa hex');

// Siri HALISI ya Kliqo ni 'whsec_' + herufi 48 za HEX. Lango
// linaloandika siri kwa hex huwa linamaanisha BYTES, hivyo hex2bin ni
// muundo unaowezekana ZAIDI kuliko base64 kwa siri ya namna hii.
//
// Siri hapa ni YA KUBUNI yenye MUUNDO ule ule (herufi 48 za hex).
// Siri halisi HAIINGII kwenye faili inayoenda git - hiyo ni kanuni,
// na nilikaribia kuivunja hapa.
$SIRI_HEX = 'whsec_' . str_repeat('ab', 24);
$kh = hex2bin(substr($SIRI_HEX, 6));
thibitisha($kh !== false && strlen($kh) === 24, 'siri ya hex inasimbuliwa kuwa byte 24');

$sig = saini($TS . '.' . $BODY, $kh, 'hex');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_X_KLIQO_SIGNATURE' => $sig,
    'HTTP_X_KLIQO_TIMESTAMP' => $TS,
], $SIRI_HEX);
thibitisha($r['ok'], 'ufunguo wa hex2bin + ts.body + hex inakubaliwa');
linganisha('ts.body|hex_decode|hex', $r['scheme'], 'muundo wa hex unatambuliwa kwa jina');

$sig = saini('evt_abc123.' . $TS . '.' . $BODY, $kh, 'base64');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_WEBHOOK_ID'        => 'evt_abc123',
    'HTTP_WEBHOOK_TIMESTAMP' => $TS,
    'HTTP_WEBHOOK_SIGNATURE' => 'v1,' . $sig,
], $SIRI_HEX);
thibitisha($r['ok'], 'ufunguo wa hex2bin + Svix payload + base64 inakubaliwa');

// Siri ya hex ya MSHAMBULIAJI, muundo ule ule: INAKATALIWA.
$SIRI_HEX_M = 'whsec_' . str_repeat('cd', 24);
$sig = saini($TS . '.' . $BODY, hex2bin(substr($SIRI_HEX_M, 6)), 'hex');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_X_KLIQO_SIGNATURE' => $sig,
    'HTTP_X_KLIQO_TIMESTAMP' => $TS,
], $SIRI_HEX);
thibitisha($r['ok'] === false, 'siri ya hex ya mshambuliaji INAKATALIWA');

kikundi('Webhook: HOJA YA USALAMA - siri tofauti inakataliwa KWA MIUNDO YOTE');

// Hili ni jaribio muhimu kuliko yote kwenye faili hii. Kama kujaribu
// miundo 18 kungedhoofisha usalama, hapa ndipo lingedhihirika.
$SIRI_YA_MSHAMBULIAJI = 'whsec_' . base64_encode('siri_ya_mshambuliaji_32_bytes!!!!');
$bila_m = substr($SIRI_YA_MSHAMBULIAJI, 6);
$kb_m   = base64_decode($bila_m, true);

$miundo = [
    ['evt_abc123.' . $TS . '.' . $BODY, $kb_m,                 'base64', 'Svix'],
    [$TS . '.' . $BODY,                 $SIRI_YA_MSHAMBULIAJI, 'hex',    'Stripe'],
    [$BODY,                             $SIRI_YA_MSHAMBULIAJI, 'hex',    'body hex'],
    [$BODY,                             $SIRI_YA_MSHAMBULIAJI, 'base64', 'body base64'],
    [$TS . '.' . $BODY,                 $bila_m,               'base64', 'bila prefix'],
    [$TS . '.' . $BODY,                 $kb_m,                 'hex',    'base64 key hex'],
];
if (preg_match('/^(?:[0-9a-f]{2})+$/i', $bila_m)) {
    $kh_m = hex2bin($bila_m);
    if ($kh_m !== false && $kh_m !== '') {
        $miundo[] = [$TS . '.' . $BODY, $kh_m, 'hex', 'hex key'];
    }
}

foreach ($miundo as [$p, $k, $e, $jina]) {
    $r = kliqoWebhookVerify($BODY, [
        'HTTP_WEBHOOK_ID'        => 'evt_abc123',
        'HTTP_WEBHOOK_TIMESTAMP' => $TS,
        'HTTP_WEBHOOK_SIGNATURE' => 'v1,' . saini($p, $k, $e),
    ], $SIRI);
    thibitisha($r['ok'] === false, "siri ya mshambuliaji ($jina) INAKATALIWA");
}

kikundi('Webhook: kuchezea');

// Body iliyobadilishwa baada ya kusainiwa.
$sig = saini($TS . '.' . $BODY, $SIRI, 'hex');
$r = kliqoWebhookVerify(
    '{"id":"evt_abc123","type":"sms.delivered","data":{"id":"99","outcome":"delivered"}}',
    ['HTTP_KLIQO_SIGNATURE' => 't=' . $TS . ',v1=' . $sig], $SIRI);
thibitisha($r['ok'] === false, 'body iliyobadilishwa inakataliwa');

// Hakuna saini kabisa.
$r = kliqoWebhookVerify($BODY, ['HTTP_HOST' => 'tech5g.co.tz'], $SIRI);
thibitisha($r['ok'] === false, 'bila saini inakataliwa');
linganisha('hakuna_saini_kwenye_header', $r['sababu'], 'sababu ni wazi');

// Siri tupu: HAIKUBALI, siyo "haijasanidiwa hivyo kila kitu ni sawa".
$r = kliqoWebhookVerify($BODY, ['HTTP_X_SIGNATURE' => $sig], '');
thibitisha($r['ok'] === false, 'siri tupu INAKATALIWA (fail-closed)');
linganisha('hakuna_siri', $r['sababu'], 'sababu ni hakuna_siri');

// Saini ya kubahatisha.
$r = kliqoWebhookVerify($BODY, [
    'HTTP_X_KLIQO_SIGNATURE' => str_repeat('a', 64),
], $SIRI);
thibitisha($r['ok'] === false, 'saini ya kubahatisha inakataliwa');

// Authorization HAITUMIKI kama saini, hata ikiwa na muundo sahihi.
$sig_body = saini($BODY, $SIRI, 'hex');
$r = kliqoWebhookVerify($BODY, ['HTTP_AUTHORIZATION' => $sig_body], $SIRI);
thibitisha($r['ok'] === false, 'HTTP_AUTHORIZATION haichukuliwi kama saini');

kikundi('Webhook: muda');

// Tukio la zamani: saini NI SAHIHI lakini linakataliwa.
$ts_zamani = (string) (time() - 3600);
$sig = saini($ts_zamani . '.' . $BODY, $SIRI, 'hex');
$r = kliqoWebhookVerify($BODY, [
    'HTTP_KLIQO_SIGNATURE' => 't=' . $ts_zamani . ',v1=' . $sig,
], $SIRI);
thibitisha($r['ok'] === false, 'tukio la saa 1 iliyopita linakataliwa');
linganisha('ni_la_zamani', $r['sababu'], 'sababu ni ni_la_zamani, SIYO saini mbaya');
thibitisha($r['scheme'] !== null, 'muundo unajulikana hata tukio likikataliwa kwa muda');

// Dirisha linaweza kupanuliwa.
$r = kliqoWebhookVerify($BODY, [
    'HTTP_KLIQO_SIGNATURE' => 't=' . $ts_zamani . ',v1=' . $sig,
], $SIRI, 7200);
thibitisha($r['ok'], 'dirisha la saa 2 linakubali tukio la saa 1');

kikundi('Webhook: muundo uliobanwa (pin)');

$sig = saini($BODY, $SIRI, 'hex');
$hdr = ['HTTP_X_KLIQO_SIGNATURE' => $sig];

$r = kliqoWebhookVerify($BODY, $hdr, $SIRI, 300, 'body|kamili|hex');
thibitisha($r['ok'], 'muundo uliobanwa unaolingana unakubaliwa');

// Hii ndiyo faida ya kubana: muundo MWINGINE haukaguliwi kabisa.
$r = kliqoWebhookVerify($BODY, $hdr, $SIRI, 300, 'id.ts.body|base64|base64');
thibitisha($r['ok'] === false, 'ukibana muundo mwingine, saini hii INAKATALIWA');
