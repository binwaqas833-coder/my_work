<?php
/**
 * lang.php
 * -------------------------------------------------------------
 * Tafsiri ya EN/SW kwa kurasa za reseller.
 *
 * ── KWA NINI SERVER-SIDE NA SIYO JAVASCRIPT ──
 *
 * welcome.php (ukurasa wa kutua) ina swichi ya JS inayobadilisha
 * maandishi kwa `data-translate`. Hiyo inafaa pale, lakini SIYO hapa:
 *
 *   1. Chaguo lake linakufa ukibadilisha ukurasa - kila ukurasa
 *      ungeanza Kiswahili kisha "ukarukaruka" kwenda Kiingereza.
 *   2. Maandishi yanayotoka kwenye PHP (ujumbe wa makosa, majina ya
 *      hali, lebo zinazotegemea data) hayawezi kufikiwa na JS.
 *   3. JS ikishindikana, mtumiaji anabaki na lugha moja tu.
 *
 * unganisha_vocha.php tayari ina mfumo SAHIHI:
 *     $lang = $_SESSION['lang'] ?? 'sw';
 * na kamusi ya ['sw' => [...], 'en' => [...]]. Huu ndio tunaoupanua
 * badala ya kuanzisha mwingine - brief inasema "preserve existing
 * language preferences", na hiyo session ndiyo chaguo lake.
 *
 * ── MATUMIZI ──
 *
 *     require_once 'lang.php';
 *     echo t('wateja');                       // lebo rahisi
 *     echo t('wateja_n', ['n' => 24]);        // yenye kigezo
 *     echo h(t('futa_mteja'));                // daima escape pale inapotoka kwa data
 *
 * Ufunguo usiopatikana unarudishwa KAMA ULIVYO. Hiyo ni kwa makusudi:
 * ukurasa usiotafsiriwa bado unasomeka, na ufunguo unaokosekana
 * unaonekana wazi wakati wa kujaribu badala ya kuwa nafasi tupu.
 *
 * ── KUBADILISHA LUGHA ──
 *
 *     ?lang=en  au  ?lang=sw   -> inahifadhiwa kwenye session
 *
 * Inakubali hizo MBILI pekee. Thamani nyingine yoyote inapuuzwa -
 * $_GET haiaminiwi kuchagua faili ya kupakia.
 * -------------------------------------------------------------
 */

if (!defined('LUGHA_ZINAZOKUBALIWA')) {
    define('LUGHA_ZINAZOKUBALIWA', ['sw', 'en']);
}

/** Kiswahili ndiyo chaguo-msingi (uamuzi wa 2026-12-09). */
if (!defined('LUGHA_CHAGUO_MSINGI')) {
    define('LUGHA_CHAGUO_MSINGI', 'sw');
}

/**
 * Amua lugha ya ombi hili, na uihifadhi.
 *
 * Mpangilio: ?lang= (ikiwa halali) -> session -> chaguo-msingi.
 */
function langAnzisha(): string
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $omba = $_GET['lang'] ?? null;
    if ($omba !== null && in_array($omba, LUGHA_ZINAZOKUBALIWA, true)) {
        $_SESSION['lang'] = $omba;
    }

    $lang = $_SESSION['lang'] ?? LUGHA_CHAGUO_MSINGI;

    // Session inaweza kuwa na thamani ya zamani au iliyoharibika.
    if (!in_array($lang, LUGHA_ZINAZOKUBALIWA, true)) {
        $lang = LUGHA_CHAGUO_MSINGI;
        $_SESSION['lang'] = $lang;
    }

    return $lang;
}

/** Lugha ya sasa. */
function lang(): string
{
    static $l = null;
    if ($l === null) { $l = langAnzisha(); }
    return $l;
}

/**
 * Kamusi ya lugha ya sasa, ikianguka kwenye Kiswahili.
 *
 * Kiswahili kinapakiwa DAIMA kama msingi, hivyo ufunguo
 * usiotafsiriwa bado unatoa maandishi yenye maana badala ya
 * ufunguo mbichi.
 */
function langKamusi(): array
{
    static $k = null;
    if ($k !== null) { return $k; }

    $msingi = __DIR__ . '/lang/sw.php';
    $k = is_readable($msingi) ? (require $msingi) : [];

    $l = lang();
    if ($l !== 'sw') {
        $f = __DIR__ . '/lang/' . $l . '.php';
        if (is_readable($f)) {
            $k = array_merge($k, require $f);
        }
    }
    return $k;
}

/**
 * Tafsiri.
 *
 * @param string $ufunguo
 * @param array  $vigezo  mfano ['n' => 24] inabadilisha {n}
 */
function t(string $ufunguo, array $vigezo = []): string
{
    $k = langKamusi();
    $s = $k[$ufunguo] ?? $ufunguo;

    if ($vigezo) {
        foreach ($vigezo as $jina => $thamani) {
            $s = str_replace('{' . $jina . '}', (string) $thamani, $s);
        }
    }
    return $s;
}

/** t() iliyokwisha escape - kwa pale inapoingia moja kwa moja kwenye HTML. */
function te(string $ufunguo, array $vigezo = []): string
{
    return htmlspecialchars(t($ufunguo, $vigezo), ENT_QUOTES, 'UTF-8');
}

/**
 * URL ya ukurasa huu kwa lugha nyingine.
 *
 * Inahifadhi query string iliyopo (mfano ?id=5&siku=30) na kuongeza
 * au kubadilisha lang= pekee - mtumiaji hapotezi mahali alipo.
 */
function langUrl(string $lugha): string
{
    $q = $_GET;
    $q['lang'] = $lugha;
    $path = strtok($_SERVER['REQUEST_URI'] ?? 'index.php', '?');
    return $path . '?' . http_build_query($q);
}
