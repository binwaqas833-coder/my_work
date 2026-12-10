<?php
/**
 * kliqo_client.php
 * ------------------------------------------------------------------
 * Mteja (client) wa Kliqo — SMS. https://api.kliqo.klikcel.com/v1/
 *
 * Faili hii HAIGUSI database kabisa, kama snippe_client.php. Kila
 * function inarudisha array; HAKUNA exception inayotoka nje, ili SMS
 * isiyoenda isiwahi kuvunja ukurasa wa mteja wala cron ya malipo.
 *
 * ── TOFAUTI KUBWA NA SNIPPE ──
 *
 * Snippe inahamisha pesa ZA MTEJA. Kliqo inatumia pesa ZETU (pochi ya
 * Kliqo). Hivyo kosa la Kliqo si dharura ya kifedha — ni taarifa
 * ambayo haikufika. SMS HAIPASWI KAMWE kuzuia malipo, kuingia kwa
 * mteja, wala kukatwa kwa muda. Ndiyo kanuni ya msingi ya faili hii.
 *
 * ── BEI: 402 NI JIBU LA KAWAIDA, SIYO HITILAFU ──
 *
 * Key yetu (klq_live_...) HAINA scope ya `wallet.view` wala
 * `usage.view`, na POST /v1/sms/quote inarudisha 404
 * ("This endpoint isn't available for business API keys").
 * Nimejaribu zote mbili. Hivyo:
 *
 *   HATUWEZI kujua salio kabla ya kutuma, na HATUWEZI kuuliza bei.
 *
 * Maana yake: salio lililoisha linajulikana TU wakati wa kutuma, kwa
 * HTTP 402 yenye `required_tzs`. Hiyo siyo bug — ni muundo. Kila
 * mahali kinachoitumia hii kinapaswa kuwa tayari kupokea 402 kama
 * jibu la kawaida, siyo kama kitu cha kushtukia.
 *
 * ── SEHEMU (segments) NA BEI ──
 *
 * Herufi 160 kwa Kilatini, 70 ikiwa na emoji au herufi za pekee. KILA
 * sehemu inalipiwa. kliqoSegments() inakadiria hesabu KABLA ya kutuma
 * ili tuonye mapema, lakini hesabu HALISI inarudi kwenye jibu
 * (`segments`) — ndiyo tunayohifadhi.
 *
 * ── CHANZO ──
 *
 * Docs ni SPA (JavaScript tu), haisomeki kwa HTTP ya kawaida. Nilipata
 * maelezo haya kwa kushusha bundle yake ya JS na kuchakata maandishi,
 * kisha nikathibitisha kila kitu kwa key halisi:
 *   GET /v1/me          -> 200, biashara "Tech 5G WiFi", environment live
 *   GET /v1/sms/senders -> 200, "TECH5G WIFI" imeidhinishwa (own+default)
 *   POST /v1/sms/quote  -> 404 (haipo kwa business keys)
 *   GET /v1/wallet      -> 403 (scope haipo)
 * ------------------------------------------------------------------
 */

require_once __DIR__ . '/config.php';

// Mipaka ya herufi kwa sehemu moja (kutoka docs).
if (!defined('KLIQO_GSM_MOJA'))   define('KLIQO_GSM_MOJA', 160);
if (!defined('KLIQO_GSM_NYINGI')) define('KLIQO_GSM_NYINGI', 153); // header ya UDH inachukua 7
if (!defined('KLIQO_UCS_MOJA'))   define('KLIQO_UCS_MOJA', 70);
if (!defined('KLIQO_UCS_NYINGI')) define('KLIQO_UCS_NYINGI', 67);

// ══════════════════════════════════════════════════════════════════
//  1. NAMBA ZA SIMU
// ══════════════════════════════════════════════════════════════════

/** Rudisha namba kwa muundo wa ndani: 0XXXXXXXXX */
function kliqoLocalPhone(string $namba): string
{
    $namba = preg_replace('/[^0-9]/', '', $namba);
    if (strpos($namba, '255') === 0) {
        $namba = '0' . substr($namba, 3);
    }
    // Watu wengi wanaandika '7XXXXXXXX' bila sifuri.
    if (strlen($namba) === 9 && $namba[0] !== '0') {
        $namba = '0' . $namba;
    }
    return $namba;
}

/** Muundo wa kimataifa: 255XXXXXXXXX */
function kliqoMsisdn(string $namba): string
{
    return '255' . ltrim(kliqoLocalPhone($namba), '0');
}

/**
 * Je namba inaweza kutumwa SMS?
 *
 * Tofauti na snippeNetworkName(), hapa TTCL (073) INAKUBALIWA — SMS
 * inafika mtandao wowote; ni mobile money pekee ambayo TTCL hawana.
 * Kutumia ramani ya malipo hapa kungemnyima mteja wa TTCL taarifa
 * zake bila sababu.
 */
function kliqoPhoneValid(string $namba): bool
{
    $ndani = kliqoLocalPhone($namba);
    return (bool) preg_match('/^0(6[0-9]|7[0-9])[0-9]{7}$/', $ndani);
}

// ══════════════════════════════════════════════════════════════════
//  2. SEHEMU ZA UJUMBE
// ══════════════════════════════════════════════════════════════════

/**
 * Je ujumbe unatoshea alfabeti ya GSM-7 (bei ya 160) au unahitaji
 * UCS-2 (bei ya 70)?
 *
 * Kwa Kiswahili hii ni muhimu: maandishi ya kawaida yanatoshea GSM-7,
 * lakini alama MOJA ya kupita (mfano emoji, au '—' badala ya '-')
 * inapunguza ujumbe kutoka 160 hadi 70 — na SMS moja inakuwa tatu.
 * Ndiyo maana template zote kwenye sms_helper.php zinatumia ASCII.
 */
function kliqoNiGsm7(string $ujumbe): bool
{
    // Seti ya GSM 03.38 pamoja na extension table.
    //
    // NUKUU MOJA (single quotes) NI LAZIMA HAPA. Kwa nukuu mbili, PHP
    // iliona "$¥èéùìòÇ" kama VARIABLE na kuiweka tupu — hivyo alfabeti
    // ilikuwa imepungua herufi kimya kimya, na ujumbe wa GSM-7 halali
    // ulionekana kama UCS-2 (bei mara mbili). Warning ya PHP ndiyo
    // iliyofichua hili wakati wa majaribio.
    static $gsm = null;
    if ($gsm === null) {
        $gsm = '@£$¥èéùìòÇ' . "\n" . 'Øø' . "\r" . 'Åå' . 'ΔΦΓΛΩΠΨΣΘΞ_'
             . 'ÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?'
             . '¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§'
             . '¿abcdefghijklmnopqrstuvwxyzäöñüà'
             . "\x0c" . '^{}\\[~]|€';
    }

    $herufi = preg_split('//u', $ujumbe, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($herufi as $h) {
        if (mb_strpos($gsm, $h) === false) {
            return false;
        }
    }
    return true;
}

/**
 * Kadiria sehemu ngapi (= SMS ngapi za kulipia).
 *
 * Hii ni KADIRIO. Hesabu halisi inarudi kutoka Kliqo kwenye jibu.
 *
 * ── KWA NINI UCS-2 INAHESABIWA KWA UTF-16, SIYO mb_strlen ──
 *
 * SMS ya UCS-2 inapima VIPANDE vya byte-mbili, siyo herufi. Emoji
 * nyingi (🙏, 😀) ziko juu ya U+FFFF, hivyo zinachukua VIPANDE MBILI —
 * mb_strlen inasema "1" lakini mtandao unahesabu "2". Emoji mbili
 * zinaweza kumaliza bajeti ya herufi 4 bila mb_strlen kuonyesha.
 * Ndiyo maana hapa tunahesabu UTF-16, na ndiyo maana template zote
 * ni ASCII tupu.
 */
function kliqoSegments(string $ujumbe): int
{
    if ($ujumbe === '') {
        return 0;
    }

    $gsm = kliqoNiGsm7($ujumbe);

    if ($gsm) {
        $urefu = mb_strlen($ujumbe);
        // Hizi zinachukua nafasi MBILI kwenye GSM-7 (extension table).
        $urefu += (int) preg_match_all('/[\^{}\[\]~|\\\\€]/u', $ujumbe);
        $moja   = KLIQO_GSM_MOJA;
        $nyingi = KLIQO_GSM_NYINGI;
    } else {
        // Vipande vya UTF-16, siyo herufi.
        $utf16 = mb_convert_encoding($ujumbe, 'UTF-16BE', 'UTF-8');
        $urefu = (int) (strlen($utf16) / 2);
        $moja   = KLIQO_UCS_MOJA;
        $nyingi = KLIQO_UCS_NYINGI;
    }

    if ($urefu <= $moja) {
        return 1;
    }
    return (int) ceil($urefu / $nyingi);
}

// ══════════════════════════════════════════════════════════════════
//  3. USAFIRISHAJI (HTTP)
// ══════════════════════════════════════════════════════════════════

/**
 * Ombi MOJA kwa Kliqo.
 *
 * Inarudisha:
 *   ok         bool  — jibu la mafanikio (2xx)
 *   sent       bool  — ombi LILIFIKA kwao (hata likikataliwa)
 *   http       int   — 0 kama mtandao umeshindikana
 *   data       array|null
 *   error_code string — code ya Kliqo ('INSUFFICIENT_BALANCE', ...)
 *   definitive bool  — TUNAJUA hali ya mwisho? false = jaribu tena
 *   retry_after int  — sekunde (429 pekee), 0 kama haipo
 *   error      string — ujumbe wa kibinadamu
 *
 * `definitive` ni muhimu kwa money-adjacent code: 402 ni definitive
 * (hakuna kilichotumwa, hakuna kilichokatwa), lakini mtandao
 * uliokatika SIYO — SMS inaweza kuwa imeenda na pesa zimekatwa.
 */
function kliqoRequest(string $method, string $path, ?array $payload = null, array $extra_headers = [], int $timeout = 30): array
{
    if (!KLIQO_ENABLED) {
        return ['ok' => false, 'sent' => false, 'http' => 0, 'data' => null,
                'error_code' => 'not_configured', 'definitive' => true, 'retry_after' => 0,
                'error' => 'Lango la SMS halijasanidiwa (KLIQO_API_KEY haijawekwa).'];
    }

    $ch = curl_init(KLIQO_BASE_URL . '/v1/' . ltrim($path, '/'));

    $headers = array_merge([
        'Authorization: Bearer ' . KLIQO_API_KEY,
        'Accept: application/json',
    ], $extra_headers);

    // Retry-After inakuja kama header, siyo mwilini — tunaikamata.
    $retry_after_header = 0;
    $kamataHeader = function ($ch, $mstari) use (&$retry_after_header) {
        if (stripos($mstari, 'retry-after:') === 0) {
            $retry_after_header = (int) trim(substr($mstari, 12));
        }
        return strlen($mstari);
    };

    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => $kamataHeader,
    ];

    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE);
    }

    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $raw  = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr = curl_error($ch);
    // curl_close() HAIPO: haina athari tangu PHP 8.0, na ni deprecated
    // tangu 8.5 (dev ina 8.5, production ina 8.3). Handle inafungwa
    // yenyewe ikitoka kwenye scope.

    if ($raw === false) {
        // HATUJUI kama SMS imeenda. Pesa zinaweza kuwa zimekatwa.
        return ['ok' => false, 'sent' => false, 'http' => 0, 'data' => null,
                'error_code' => 'network', 'definitive' => false, 'retry_after' => 0,
                'error' => 'Mtandao: ' . $cerr];
    }

    $body = json_decode($raw, true);

    if (!is_array($body)) {
        return ['ok' => false, 'sent' => true, 'http' => $http, 'data' => null,
                'error_code' => 'bad_response', 'definitive' => false, 'retry_after' => 0,
                'error' => 'Jibu la Kliqo halikueleweka (HTTP ' . $http . ').'];
    }

    if ($http >= 200 && $http < 300) {
        return ['ok' => true, 'sent' => true, 'http' => $http, 'data' => $body,
                'error_code' => '', 'definitive' => true, 'retry_after' => 0, 'error' => ''];
    }

    // Muundo wa kosa (docs): {"error":{"code":"...","message":"..."}}
    $kosa   = is_array($body['error'] ?? null) ? $body['error'] : [];
    $code   = (string) ($kosa['code'] ?? '');
    $ujumbe = (string) ($kosa['message'] ?? '');

    // retry_after inaweza kuwa mwilini AU kwenye header.
    $retry = (int) ($body['retry_after'] ?? $kosa['retry_after'] ?? 0);
    if ($retry <= 0) {
        $retry = $retry_after_header;
    }

    // Je tunajua hali ya mwisho?
    //   400 validation, 401 key, 402 salio, 403 scope, 404, 409, 422
    //       -> ndiyo: HAKUNA SMS iliyotumwa
    //   429 -> hakuna iliyotumwa, lakini jaribu tena baadaye
    //   502 -> docs: "Nothing was charged" (definitive)
    //   5xx nyingine -> hatujui
    $definitive = in_array($http, [400, 401, 402, 403, 404, 409, 422, 502], true);

    return [
        'ok'          => false,
        'sent'        => true,
        'http'        => $http,
        'data'        => $body,
        'error_code'  => $code !== '' ? $code : ('http_' . $http),
        'definitive'  => $definitive,
        'retry_after' => $retry,
        'error'       => $ujumbe !== '' ? $ujumbe : ('Kliqo wamekataa ombi (HTTP ' . $http . ').'),
    ];
}

// ══════════════════════════════════════════════════════════════════
//  4. NJIA ZA SMS
// ══════════════════════════════════════════════════════════════════

/**
 * Tuma SMS MOJA.
 *
 * `to` inakubali namba MOJA pekee — Kliqo hawakubali orodha. Kutuma
 * kwa watu wengi ni maombi mengi (au campaign, ambayo docs wanaipendekeza
 * ukizidi maelfu).
 *
 * $reference ni jina LETU, linarudi kwenye reads na webhooks — ndiyo
 * tunavyounganisha tukio la webhook na rekodi yetu. Linatumwa PIA kama
 * Idempotency-Key, hivyo ombi lililorudiwa HALITUMI SMS ya pili bali
 * linarudisha ya kwanza.
 */
function kliqoSendSms(string $phone, string $message, string $reference, ?string $sender = null): array
{
    if (!kliqoPhoneValid($phone)) {
        return ['ok' => false, 'sent' => false, 'http' => 0, 'data' => null,
                'error_code' => 'bad_phone', 'definitive' => true, 'retry_after' => 0,
                'error' => 'Namba ya simu haijakubaliwa: ' . $phone];
    }
    if (trim($message) === '') {
        return ['ok' => false, 'sent' => false, 'http' => 0, 'data' => null,
                'error_code' => 'empty_message', 'definitive' => true, 'retry_after' => 0,
                'error' => 'Ujumbe ni mtupu.'];
    }

    $payload = [
        'to'      => kliqoLocalPhone($phone),
        'message' => $message,
    ];

    $jina = $sender !== null ? $sender : KLIQO_SENDER;
    if ($jina !== '') {
        $payload['sender'] = $jina;
    }
    if ($reference !== '') {
        $payload['reference'] = $reference;
    }

    $headers = [];
    if ($reference !== '') {
        // 422 ikirudi hapa, maana yake reference ile ile imetumika kwa
        // ujumbe TOFAUTI — bug yetu, siyo ya Kliqo.
        $headers[] = 'Idempotency-Key: ' . $reference;
    }

    return kliqoRequest('POST', 'sms', $payload, $headers);
}

/** Hali ya SMS moja: queued|sending|sent|delivered|failed */
function kliqoGetSms(string $id): array
{
    return kliqoRequest('GET', 'sms/' . rawurlencode($id), null, [], 15);
}

/**
 * Tafuta SMS kwa reference YETU.
 *
 * Hii inatatua swali moja ambalo vinginevyo hakuna jibu lake: ombi
 * lililokatika mtandaoni liliacha rekodi ya 'pending' na HATUJUI kama
 * SMS ilienda. Reference ni yetu, inarudi kwenye reads — hivyo
 * tunaweza kuuliza "SMS yenye jina hili ipo?" badala ya kubahatisha
 * au kutuma tena na kulipa mara mbili.
 */
function kliqoFindByReference(string $reference): array
{
    return kliqoRequest('GET', 'sms?reference=' . rawurlencode($reference), null, [], 15);
}

/** Majina ya mtumaji yaliyoidhinishwa kwa biashara yetu. */
function kliqoSenders(): array
{
    return kliqoRequest('GET', 'sms/senders', null, [], 15);
}

/**
 * Salio la pochi.
 *
 * ⚠️ Key yetu ya sasa INARUDISHA 403: haina scope ya `wallet.view`.
 * Imejaribiwa 2026-12-09. Function hii ipo tayari ili ukurasa wa
 * admin uwe sahihi mara scope ikiongezwa kwenye console ya Kliqo -
 * bila kubadilisha code.
 *
 * Tunaiita na kushughulikia 403 kama jibu, siyo kama hitilafu:
 * "hatuna ruhusa kuona salio" ni taarifa muhimu kwa admin, tofauti
 * kabisa na "salio ni sifuri".
 */
function kliqoWallet(): array
{
    return kliqoRequest('GET', 'wallet', null, [], 15);
}

/** Matumizi na gharama. Pia inahitaji scope tusiyo nayo (`usage.view`). */
function kliqoUsage(int $siku = 30): array
{
    return kliqoRequest('GET', 'usage?days=' . $siku, null, [], 15);
}

/** Kampeni za SMS zilizoundwa kwenye console yao (KUSOMA pekee). */
function kliqoSmsCampaigns(): array
{
    return kliqoRequest('GET', 'sms/campaigns', null, [], 15);
}

/** Thibitisha key inafanya kazi (na uone scopes zake). */
function kliqoMe(): array
{
    return kliqoRequest('GET', 'me', null, [], 15);
}
