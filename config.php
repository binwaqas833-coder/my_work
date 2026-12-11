<?php
/**
 * config.php — Mipangilio ya kati ya mfumo (production-ready)
 * ------------------------------------------------------------------
 * Hii ndiyo sehemu MOJA ya kuweka: database, URL ya umma ya seva,
 * ufunguo wa encryption, na mipangilio ya error/HTTPS.
 *
 * Inaletwa moja kwa moja na login_signup.php, hivyo kila ukurasa
 * unaotumia $conn tayari una config hii.
 *
 * KWENYE PRODUCTION (VPS): weka thamani kupitia environment variables
 * (mfano kwenye Apache/nginx au .env) BADALA ya kuandika siri hapa.
 * ------------------------------------------------------------------
 */

// ── SIRI ZA DEVELOPMENT (PC yako pekee) ──
// Production hupokea siri kama env[...] ndani ya FPM pool. Kwa PC yako,
// weka faili 'secrets.local.php' inayorudisha array ya thamani. Faili
// hiyo IMEZUIWA kwenye git (.gitignore: *.local.php) - hivyo siri
// haziwezi kuingia kwenye repo hata kwa bahati mbaya.
//
// Env HALISI (ya seva) daima inashinda faili hii, ili production isiweze
// kutekwa na faili iliyosahaulika.
$__secrets_local = __DIR__ . '/secrets.local.php';
if (is_readable($__secrets_local)) {
    $__s = require $__secrets_local;
    if (is_array($__s)) {
        foreach ($__s as $__k => $__v) {
            if (getenv($__k) === false) {
                putenv("$__k=$__v");
            }
        }
    }
    unset($__s, $__k, $__v);
}
unset($__secrets_local);

// ── SAA ZA TANZANIA ──
// Seva iko UTC (timedatectl: Etc/UTC) na php.ini ya FPM haikuweka
// date.timezone kabisa. MySQL nayo ilikuwa time_zone=SYSTEM = UTC.
// Matokeo: KILA muhuri wa saa ulikuwa nyuma kwa saa 3 kuliko saa halisi
// za Dar es Salaam, na "leo" kwenye ripoti ilikuwa inaanza saa 3 usiku
// badala ya saa 6 usiku (CURDATE() ya UTC).
//
// EAT HAINA daylight saving - offset ni +03:00 mwaka mzima, hivyo
// '+03:00' na 'Africa/Dar_es_Salaam' hazitofautiani kamwe.
//
// MUHIMU: PHP pekee HAITOSHI. Nusu ya mfumo unatumia NOW()/CURDATE()
// za MySQL, ambazo hazijui chochote kuhusu timezone ya PHP. Lazima
// pande ZOTE MBILI ziwekwe, vinginevyo saa mbili tofauti zingelinganishwa
// (mfano expiry_date ya PHP dhidi ya NOW() ya MySQL).
define('APP_TIMEZONE', getenv('APP_TIMEZONE') ?: 'Africa/Dar_es_Salaam');
define('APP_TIMEZONE_OFFSET', getenv('APP_TIMEZONE_OFFSET') ?: '+03:00');
date_default_timezone_set(APP_TIMEZONE);

/**
 * Weka timezone ya MySQL kwa muunganisho huu.
 *
 * Inaitwa mara tu baada ya kila mysqli kuundwa (login_signup.php na
 * kila script ya cron). Tunatumia offset '+03:00' na SIYO jina
 * 'Africa/Dar_es_Salaam': majina yanahitaji majedwali ya
 * mysql.time_zone_name ambayo HAYAJAPAKIWA kwenye seva hii, na
 * yangeshindwa kimyakimya yakiachwa hivyo.
 *
 * Ikishindikana hatuzimi ukurasa - tunarekodi tu. Ukurasa unaofanya
 * kazi kwa saa isiyo sahihi ni bora kuliko ukurasa usiofunguka.
 */
function t5WekaSaaZaMysql($conn): bool
{
    if (!($conn instanceof mysqli)) return false;
    try {
        $tz = APP_TIMEZONE_OFFSET;
        $st = $conn->prepare("SET time_zone = ?");
        $st->bind_param('s', $tz);
        $ok = $st->execute();
        $st->close();
        return (bool) $ok;
    } catch (Throwable $e) {
        error_log('t5WekaSaaZaMysql: ' . $e->getMessage());
        return false;
    }
}

// ── Mazingira: 'development' (PC yako) au 'production' (VPS ya online) ──
// Badilisha kuwa 'production' pindi utakapoiweka online (au weka env APP_ENV).
define('APP_ENV', getenv('APP_ENV') ?: 'development');

// ── Database ──
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');
define('DB_NAME', getenv('DB_NAME') ?: 'login_signup');

// ── URL ya umma ya seva (BILA '/' mwishoni) ──
// Hii ndiyo inayowekwa kwenye login.html (serverPHPUrl) na callbacks za malipo.
// Production hutumia domain halisi; development hutumia localhost. Unaweza
// ku-override kila wakati kwa environment variable APP_BASE_URL.
define('APP_BASE_URL', rtrim(
    getenv('APP_BASE_URL') ?: (APP_ENV === 'production'
        ? 'https://tech5g.co.tz'
        : 'http://localhost/my_work'),
    '/'
));

// ── Ufunguo wa ku-encrypt API password za MikroTik (mikrotik_configs.api_pass) ──
// LAZIMA uwe siri na UBAKI ILE ILE. Ukiubadilisha, password zilizo-encrypt-iwa
// hazitasomeka tena. Tengeneza mpya kwa: php -r "echo bin2hex(random_bytes(32));"
define('MIKROTIK_ENC_KEY', getenv('MIKROTIK_ENC_KEY') ?: 'CHANGE_ME_dev_key_override_in_production');

// ── Snippe — gateway ya malipo (https://snippe.sh) ──
// SIRI HIZI HAZIANDIKWI HAPA KAMWE. Production huzipokea kama env[...]
// ndani ya FPM pool (/etc/php-fpm-tech5g/pool.d/tech5g.conf) —
// angalia DEPLOY_SNIPPE.md. Ukiziandika hapa zitaingia kwenye git.
define('SNIPPE_BASE_URL', rtrim(getenv('SNIPPE_BASE_URL') ?: 'https://api.snippe.sh', '/'));

// API key (snp_...). Scopes zinazohitajika:
//   collection:read, collection:create, disbursement:read, disbursement:create
define('SNIPPE_API_KEY', getenv('SNIPPE_API_KEY') ?: '');

// Webhook signing key (whsec_...) — Dashboard: Settings -> Webhook Secret.
// Bila hii, KILA webhook inakataliwa. Ni sahihi: bila kuthibitisha saini,
// yeyote anayejua URL angeweza kutuma "payment.completed" ya uongo na
// kujipa vocha bure.
define('SNIPPE_WEBHOOK_SECRET', getenv('SNIPPE_WEBHOOK_SECRET') ?: '');

// Umri wa juu wa webhook (sekunde). Snippe wanashauri dakika 5.
// Inazuia mtu kurudia webhook halali ya zamani.
define('SNIPPE_WEBHOOK_MAX_AGE', (int)(getenv('SNIPPE_WEBHOOK_MAX_AGE') ?: 300));

// Kiasi cha chini kinachokubalika na Snippe (TZS).
// ⚠️ Tariff yoyote iliyo chini ya hapa HAIWEZI kulipiwa - angalia
// DEPLOY_SNIPPE.md §2 kwa query ya kuzitafuta kabla ya kuwasha.
define('SNIPPE_MIN_AMOUNT', (int)(getenv('SNIPPE_MIN_AMOUNT') ?: 500));

// ══════════════════════════════════════════════════════════════════
//  VIKOMO VYA CASH-OUT (tukio la 2026-10-28)
// ══════════════════════════════════════════════════════════════════
// Hizi ni vikomo VYA SNIPPE, siyo matakwa yetu. Zimethibitishwa kwa
// majibu HALISI ya gateway, siyo kudhania:
//
//   max 1,000,000 - ombi #95 (TSh 1,135,000) lilikataliwa 2026-10-28:
//                   "amount 1135000 exceeds maximum of 1000000"
//   min     5,000 - "VAL_001 amount 1 is below minimum of 5000" (2026-09-22)
//
// ⚠️ cash_out.php ilikuwa na MAX_PAYOUT = 5,000,000 - MARA TANO kikomo
// halisi. Ombi la 1,135,000 lilipita ukaguzi WETU wote na likazuiwa na
// Snippe pekee. Kikomo kinapaswa kuwa chetu, siyo cha bahati.
//
// Vikomo vya Snippe vinaweza kubadilika na vinaweza kutofautiana kwa
// kila njia ya kutuma. Vinaweza kupangwa kwa env bila kugusa code.
define('SNIPPE_PAYOUT_MIN', (int)(getenv('SNIPPE_PAYOUT_MIN') ?: 5000));
define('SNIPPE_PAYOUT_MAX', (int)(getenv('SNIPPE_PAYOUT_MAX') ?: 1000000));

// ── SWICHI YA KUZIMA CASH-OUT (containment) ──
// Inazuia maombi MAPYA ya cash-out bila kuzima kitu kingine: kuingia,
// kuona salio, kuuza vocha na uchunguzi vyote vinaendelea.
//
// Kuzima:  PAYOUTS_ENABLED=0  kwenye /var/www/tech5g/private/secrets.env
//          kisha: systemctl reload php8.3-fpm
// Kuwasha: PAYOUTS_ENABLED=1 (au iondoe kabisa) kisha reload ile ile.
//
// SIYO mbadala wa uthibitisho - ni kizuizi cha dharura wakati
// tunachunguza. Angalia incident/2026-10-28-payment-integrity/.
define('PAYOUTS_ENABLED', strtolower((string)(getenv('PAYOUTS_ENABLED') ?: '1')) !== '0');

// Domain ya barua pepe za kujaza nafasi kwa wateja wa hotspot (Snippe
// inalazimisha email kwa kila malipo; mteja wa vocha hatupi barua pepe).
// Haitumiki kutuma chochote.
define('SNIPPE_PLACEHOLDER_EMAIL_DOMAIN', getenv('SNIPPE_PLACEHOLDER_EMAIL_DOMAIN') ?: 'hotspot.tech5g.co.tz');

// Gateway inafanya kazi tu ikiwa API key ipo.
define('SNIPPE_ENABLED', SNIPPE_API_KEY !== '');

// ══════════════════════════════════════════════════════════════════
//  KLIQO — SMS (api.kliqo.klikcel.com)
// ══════════════════════════════════════════════════════════════════
//
// Lango la SMS. Tofauti na Snippe (malipo), hii HAIGUSI pesa za mteja —
// inagusa pochi (wallet) yetu ya Kliqo. Kila SMS inalipiwa kwa sehemu
// (segment): herufi 160 kwa Kilatini, 70 ikiwa na emoji/herufi za pekee.
// Hivyo ujumbe mrefu = SMS mbili = bei mara mbili. Ndiyo maana kila
// template kwenye sms_helper.php imepimwa iwe chini ya 160.
//
// KINACHOJULIKANA (kutoka docs.kliqo.klikcel.com, 2026-12-09):
//   POST /v1/sms          {to, message, sender?, reference?} + Idempotency-Key
//   GET  /v1/sms/{id}     status: queued|sending|sent|delivered|failed
//                         outcome: delivered|failed|waiting|no_report
//   GET  /v1/sms/senders  majina yaliyoidhinishwa
//
// KISICHOJULIKANA: jina la header ya saini ya webhook wala algorithm.
// Docs wanasema "verify the signature before acting" lakini HAWATAJI
// header yake popote. Hivyo kliqo_webhook.php imeandikwa FAIL-CLOSED:
// bila KLIQO_WEBHOOK_SECRET + KLIQO_WEBHOOK_SIG_HEADER, inakataa kutenda
// LAKINI inaandika header zote zilizofika, ili tukio moja halisi
// litufichulie muundo. Angalia DEPLOY_KLIQO.md.
define('KLIQO_BASE_URL', rtrim(getenv('KLIQO_BASE_URL') ?: 'https://api.kliqo.klikcel.com', '/'));

// Siri. Haipo kwenye git. Inatoka secrets.env (seva) au secrets.local.php (dev).
define('KLIQO_API_KEY', getenv('KLIQO_API_KEY') ?: '');

// Jina la mtumaji lililoidhinishwa. Likiwa tupu, Kliqo wanatumia la
// kwanza la biashara yetu. Tunalitaja wazi ili tujue kinachoonekana
// kwenye simu ya mteja.
define('KLIQO_SENDER', getenv('KLIQO_SENDER') ?: 'TECH5G WIFI');

// Saini ya webhook. Inatoka console ya Kliqo (hakuna API ya kuisajili).
define('KLIQO_WEBHOOK_SECRET', getenv('KLIQO_WEBHOOK_SECRET') ?: '');
// Majina ya header ya saini na ya muda: HAYAHITAJIKI TENA.
// kliqoWebhookVerify() inachambua header ZOTE na kutambua saini kwa
// muundo wake, hivyo hatuhitaji kujua jina mapema. Zimebaki hapa kwa
// utangamano tu; hazitumiki.
define('KLIQO_WEBHOOK_SIG_HEADER', getenv('KLIQO_WEBHOOK_SIG_HEADER') ?: '');
define('KLIQO_WEBHOOK_TS_HEADER',  getenv('KLIQO_WEBHOOK_TS_HEADER')  ?: '');

// MUUNDO ULIOBANWA, mfano 'id.ts.body|base64|base64'.
//
// Tupu = hali ya KUJIFUNZA: tunajaribu miundo 18. YOTE ni HMAC halisi
// kwa siri yetu, hivyo hakuna udhaifu - mtu asiyekuwa na siri hawezi
// kutoa saini sahihi kwa muundo wowote (ona kliqo_webhook_verify.php,
// na majaribio ya 'siri ya mshambuliaji'). Tukio la kwanza
// linaloingia linaandika muundo uliolingana kwenye error_logs; weka
// thamani hiyo hapa.
//
// Kubana pia hubadilisha jibu kwa saini mbaya: ukiwa umebana, tunajua
// muundo unafanya kazi, hivyo kushindwa ni jambo la kutiliwa shaka
// -> 401. Bila kubana tunajibu 200 BILA KUTENDA, ili Kliqo wasizime
// endpoint kabla tujifunze muundo.
define('KLIQO_WEBHOOK_SIG_SCHEME', getenv('KLIQO_WEBHOOK_SIG_SCHEME') ?: '');

// Webhook inaweza kuthibitisha mara SIRI ipo. Jina la header
// haihitajiki - verifier inalitafuta yenyewe.
define('KLIQO_WEBHOOK_READY', KLIQO_WEBHOOK_SECRET !== '');

// Tumebana muundo? Ikiwa ndiyo, saini mbaya inapata 401.
define('KLIQO_WEBHOOK_STRICT', KLIQO_WEBHOOK_SIG_SCHEME !== '');

// Tukio la zamani linakataliwa (sekunde). Docs: "reject anything older
// than a few minutes".
define('KLIQO_WEBHOOK_MAX_AGE', (int)(getenv('KLIQO_WEBHOOK_MAX_AGE') ?: 300));

// Lango linafanya kazi tu kama kuna key. Bila hiyo, sms_helper.php
// inaandika rekodi ya 'skipped' na HAITUMI chochote (mfano wa dev).
define('KLIQO_ENABLED', KLIQO_API_KEY !== '');

// Swichi ya mkono: inaweza kuzima SMS zote bila kuondoa key.
define('SMS_ENABLED', strtolower((string)(getenv('SMS_ENABLED') ?: '1')) !== '0');

// Bei ya SEHEMU MOJA ya SMS, kwa TSh.
//
// KWA NINI HII IMEWEKWA KWA MKONO NA HAIULIZWI: key yetu haina scope
// ya `wallet.view` wala `usage.view`, na POST /v1/sms/quote inarudisha
// 404 kwa business keys. Zote zimejaribiwa. Hivyo HAKUNA njia ya
// kuuliza bei kwa API - kadirio la kampeni lingekuwa sifuri bila
// thamani hii.
//
// 0 inamaanisha "hatujui": UI itasema "bei haijulikani" badala ya
// kuonyesha TSh 0 ambayo ni uongo. Weka thamani halisi kutoka
// console ya Kliqo (Billing -> Pricing) ili kadirio la kampeni liwe
// na maana.
define('SMS_BEI_KWA_SEHEMU', (float)(getenv('SMS_BEI_KWA_SEHEMU') ?: 0));

// Aina za SMS ZILIZOZIMWA, zikitenganishwa kwa koma.
//
// KWA NINI HII IPO: bei ya SMS moja HAIJULIKANI (quote ni 404,
// wallet.view haipo, na price_tzs inarudi 0.00). Vocha ni ~45 kwa
// siku, hivyo SMS ya vocha pekee ni ~1,350 kwa mwezi. Bila swichi
// hii, njia PEKEE ya kuzima aina moja ingekuwa kubadilisha code na
// kupeleka upya - na hiyo si kitu unachotaka kufanya saa 11 usiku
// salio likiisha.
//
// Mfano: SMS_AINA_ZIMEZIMWA="voucher_expired,router_alert"
// Aina: voucher_issued, voucher_expired, reseller_welcome,
//       subscription_active, cashout_paid, router_alert,
//       ppp_expiry_warning, ppp_expired, ppp_payment
define('SMS_AINA_ZIMEZIMWA', getenv('SMS_AINA_ZIMEZIMWA') ?: '');

// MOCK: bila API key (mfano PC yako ya development) mfumo unaiga malipo
// yanayofanikiwa baada ya sekunde chache, ili uweze kutest bila pesa halisi.
// Hakuna njia ya kuwasha mock pale API key ilipo — production KAMWE
// haitoi vocha bila malipo halisi kuthibitika.
define('PAYMENT_MOCK_MODE', !SNIPPE_ENABLED);
define('PAYMENT_MOCK_DELAY_SECONDS', 6);

// ── Error display: zima kwenye production (log badala ya kuonyesha) ──
if (APP_ENV === 'production') {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
} else {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
}

/**
 * Lazimisha HTTPS kwenye production (GET pages tu).
 * - Haiguzi CLI (test_router.php n.k.), localhost, wala POST (callbacks za malipo/fomu).
 * - Inaongeza HSTS header pindi tayari uko kwenye HTTPS.
 */
function force_https_if_production() {
    if (APP_ENV !== 'production' || PHP_SAPI === 'cli') return;

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
          || (($_SERVER['SERVER_PORT'] ?? '') == 443);

    if ($https) {
        if (!headers_sent()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
        return;
    }
    // Redirect GET tu (tusipoteze data ya POST)
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
        && !empty($_SERVER['HTTP_HOST']) && !headers_sent()) {
        header('Location: https://' . $_SERVER['HTTP_HOST'] . ($_SERVER['REQUEST_URI'] ?? ''), true, 301);
        exit();
    }
}
force_https_if_production();

/**
 * mt_encrypt() — encrypt API password ya MikroTik kabla ya kuihifadhi.
 * Inarudisha 'enc:v1:<base64(iv|tag|ciphertext)>' (AES-256-GCM).
 */
function mt_encrypt($plaintext) {
    if ($plaintext === null || $plaintext === '') return '';
    $key = hash('sha256', MIKROTIK_ENC_KEY, true);
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) return $plaintext; // fallback (haitokei kawaida)
    return 'enc:v1:' . base64_encode($iv . $tag . $ct);
}

/**
 * mt_decrypt() — soma API password.
 * Backward-compatible: kama thamani si ya 'enc:v1:' (data ya zamani ya plaintext),
 * inairudisha kama ilivyo. Hivyo rows za zamani zinaendelea kufanya kazi mpaka
 * zitakapohifadhiwa upya (ndipo zitakuwa encrypted).
 */
function mt_decrypt($stored) {
    if ($stored === null || $stored === '') return '';
    if (strncmp($stored, 'enc:v1:', 7) !== 0) {
        return $stored; // legacy plaintext
    }
    $raw = base64_decode(substr($stored, 7), true);
    if ($raw === false || strlen($raw) < 28) return '';
    $iv  = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ct  = substr($raw, 28);
    $key = hash('sha256', MIKROTIK_ENC_KEY, true);
    $pt  = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $pt === false ? '' : $pt;
}
