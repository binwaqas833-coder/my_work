<?php
/**
 * ppp_expire.php  —  CRON, kila dakika 5
 * -------------------------------------------------------------
 * Mteja wa PPPoE muda wake ukiisha, intaneti LAZIMA ikatike.
 *
 * KWA NINI CRON NA SIYO ROUTER: RouterOS haina dhana ya "tarehe ya
 * mwisho" kwa /ppp/secret. `limit-uptime` inahesabu muda ULIOUNGANA,
 * siyo kalenda - mteja anayetumia saa 2 kwa siku angeishi miezi.
 * Hili ndilo somo lile lile la vocha (ona expire_vouchers.php).
 *
 * ── HAIANDIKI 'expired' MPAKA ROUTER IKUBALI ──
 * Router ikiwa chini, hatuwezi kumkata. Kuandika hali='expired'
 * hapo kungekuwa UONGO: database ingesema amekatwa wakati bado
 * anatumia intaneti. Badala yake tunamwacha 'active', tunaandika
 * kwenye ppp_expiry_runs, na tunajaribu tena mzunguko ujao - mpaka
 * router ipatikane. Idadi ya majaribio inaonekana, kwa hiyo router
 * iliyokaa chini siku tatu haijifichi.
 *
 * ── KUKATA KIPINDI NI LAZIMA, SIYO ZIADA ──
 * pppSuspendCustomer() huzima secret NA kukata kipindi hai. Kuzima
 * secret pekee humwacha mteja aliye ndani akiendelea mpaka ajikate
 * mwenyewe - kwa router iliyoachwa wazi, siku nyingi.
 *
 * AWAMU TATU, kwa makusudi:
 *   1. Waliokwisha muda  -> kukatwa (+ SMS).
 *   2. Waliolipa lakini router haiwajui -> kusawazishwa.
 *   3. Wanaokaribia kuisha -> SMS ya onyo.
 * Mbili za kwanza ni kinyume cha kila moja, na zote mbili ni uongo wa
 * database ukiachwa: "amekatwa" akiwa mtandaoni, au "yuko hai" akiwa
 * amekatwa. Awamu ya pili ndiyo inayomwokoa mteja aliyelipa pale
 * router ilikuwa chini. Awamu ya tatu ni ya kuzuia: mteja aliyelipwa
 * ni bora kuliko mteja aliyekatwa.
 *
 * AWAMU YOYOTE HAIZUII NYINGINE. Awamu ya tatu (SMS) ikishindikana
 * kabisa, awamu ya kwanza (kukata muda) imeshakwisha kufanyika.
 *
 * ENDESHA:
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php /var/www/tech5g/app/ppp_expire.php
 *
 * MUHIMU: `php ppp_expire.php` BILA kusoma secrets.env hutumia
 * secrets.local.php yenye funguo YALIYOKUFA. Utaona "imeshindikana"
 * kila mahali na utatafuta tatizo lisilokuwepo.
 * -------------------------------------------------------------
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("ppp_expire.php ni ya CLI pekee.\n");
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/routeros_api.class.php';
require_once __DIR__ . '/error_logger.php';
require_once __DIR__ . '/router_safety.php';
require_once __DIR__ . '/ppp_helper.php';
require_once __DIR__ . '/sms_helper.php';

/** Kikomo cha wateja kwa mzunguko mmoja. Kuzuia mzunguko usiomalizika. */
const PPP_EXPIRE_KIKOMO = 300;

/**
 * Siku ngapi kabla ya kuisha tunatuma onyo.
 *
 * MBILI, siyo moja: mtu analipa kwa mobile money, na siku moja
 * haitoshi kwa mtu aliyeko shambani asiye na salio leo. Siyo saba:
 * onyo la mapema mno linasahaulika, na SMS zote zinalipiwa.
 */
const PPP_ONYO_SIKU = 2;

function pppLog(string $ujumbe): void
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $ujumbe . PHP_EOL;
}

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
t5WekaSaaZaMysql($conn);   // saa za Tanzania kwa cron pia
if ($conn->connect_error) {
    pppLog('DATABASE HAIPATIKANI: ' . $conn->connect_error);
    exit(1);
}
$conn->set_charset('utf8mb4');

// ── Wateja wote waliokwisha muda, wa resellers WOTE ──
// Tunauliza mara moja kwa wote badala ya kuzungusha kwa kila reseller:
// query moja badala ya 12, na mpangilio wa paid_until unamaanisha
// aliyekwisha muda zamani zaidi anakatwa kwanza.
try {
    $st = $conn->prepare(
        "SELECT c.*, mc.router_label, mc.mikrotik_ip
           FROM ppp_customers c
      LEFT JOIN mikrotik_configs mc
                 ON mc.router_id = c.router_id AND mc.user_id = c.user_id
          WHERE c.hali = 'active'
            AND c.paid_until IS NOT NULL
            AND c.paid_until <= NOW()
       ORDER BY c.paid_until ASC
          LIMIT ?");
    $kikomo = PPP_EXPIRE_KIKOMO;
    $st->bind_param('i', $kikomo);
    $st->execute();
    $wateja = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
} catch (Throwable $e) {
    pppLog('KUSOMA WATEJA KUMESHINDIKANA: ' . $e->getMessage());
    logSystemError($conn, 'ppp_expire.php', 'Kusoma wateja kumeshindikana: ' . $e->getMessage());
    exit(1);
}

// HAKUNA exit() hapa. Awamu ya pili (kusawazisha waliolipa) HAITEGEMEI
// kuwa na mtu aliyekwisha muda - na "hakuna aliyekwisha muda" ni hali
// ya KAWAIDA, kwa hiyo exit hapa ilizuia awamu ya pili karibu kila mara.
if (!$wateja) {
    pppLog('Hakuna mteja aliyekwisha muda.');
}

$imekatwa = 0; $router_chini = 0; $lango_kataa = 0; $makosa = 0;

/** Huandika matokeo ya jaribio. Bila hii, "mara 47" na "mara 1" zinafanana. */
function pppAndikaJaribio($conn, array $m, string $matokeo, ?string $maelezo): void
{
    try {
        $st = $conn->prepare(
            "INSERT INTO ppp_expiry_runs
                (customer_id, user_id, router_id, paid_until, matokeo, maelezo)
             VALUES (?,?,?,?,?,?)");
        $cid = (int) $m['id'];
        $uid = (int) $m['user_id'];
        $rid = (int) $m['router_id'];
        $pu  = $m['paid_until'];
        $mz  = $maelezo === null ? null : mb_substr($maelezo, 0, 255);
        $st->bind_param('iiisss', $cid, $uid, $rid, $pu, $matokeo, $mz);
        $st->execute();
        $st->close();
    } catch (Throwable $e) {
        // Kumbukumbu ikishindikana HAIZUII kumkata mteja.
    }
}

foreach ($wateja as $m) {
    $jina   = $m['username'];
    $router = $m['router_label'] ?: ($m['mikrotik_ip'] ?: ('router ' . $m['router_id']));
    $siku   = (int) floor((time() - strtotime((string) $m['paid_until'])) / 86400);

    try {
        $API = pppRouterApi($conn, (int) $m['user_id'], (int) $m['router_id']);

        // Kanuni nzima ("router ikubali kwanza") imo kwenye
        // pppKataMtejaAliyeisha(), ambapo inajaribiwa.
        $maelezo = null;
        $matokeo = pppKataMtejaAliyeisha($conn, $m, $API, $maelezo);
        if ($API !== null) $API->disconnect();

        if ($matokeo === 'router_haipatikani') {
            $router_chini++;
            pppLog("  $jina ($router): ROUTER HAIPATIKANI - bado 'active', itajaribiwa tena.");
        } elseif ($matokeo === 'lango_limekataa') {
            $lango_kataa++;
            pppLog("  $jina ($router): LANGO LIMEKATAA - $maelezo");
        } else {
            $imekatwa++;
            pppLog("  $jina ($router): imekatwa (muda uliisha siku $siku zilizopita).");

            // SMS INATUMWA HAPA PEKEE — kwenye tawi la 'imekatwa'.
            // Kumwambia mteja "umekatwa" wakati router ilikuwa chini
            // na bado anatumia intaneti kungekuwa uongo, na simu ya
            // kulalamika. Matawi mawili ya juu HAYATUMI.
            $sms = smsPppImeisha($conn, $m);
            if ($sms['duplicate']) {
                pppLog("    SMS: ilikwisha tumwa leo.");
            } elseif ($sms['ok']) {
                pppLog("    SMS: imetumwa kwa " . $m['simu']);
            } elseif ($sms['hali'] !== 'no_phone') {
                pppLog("    SMS IMESHINDIKANA: " . $sms['kosa']);
            }
        }
        pppAndikaJaribio($conn, $m, $matokeo, $maelezo);

    } catch (Throwable $e) {
        $makosa++;
        pppLog("  $jina ($router): KOSA - " . $e->getMessage());
        pppAndikaJaribio($conn, $m, 'kosa', $e->getMessage());
        logSystemError($conn, 'ppp_expire.php',
            "Kumkata $jina kumeshindikana: " . $e->getMessage(),
            ['user_id' => (int) $m['user_id'], 'router_id' => (int) $m['router_id'],
             'context' => ['customer_id' => (int) $m['id'], 'username' => $jina]]);
    }
}

if ($wateja) {
    pppLog(sprintf('JUMLA: %d zimekatwa, %d router haipatikani, %d lango limekataa, %d makosa (kati ya %d).',
        $imekatwa, $router_chini, $lango_kataa, $makosa, count($wateja)));
}

// ══════════════════════════════════════════════════════════════════
//  AWAMU YA PILI: wateja WALIOLIPA ambao router haiwajui
// ══════════════════════════════════════════════════════════════════
// Hawa ni kinyume cha wa juu: wamelipa, muda haujaisha, database
// inasema 'active' - lakini imesawazishwa=0, kwa hiyo secret yao
// kwenye router inaweza kuwa bado disabled au haipo kabisa. Mteja
// AMELIPA na hana intaneti.
//
// Hutokea pale malipo yakikamilika router ikiwa chini, au lango la
// kuandika likikataa kwa sababu snapshot haikutulia. Bila awamu hii
// mtu ANGELAZIMIKA kuona na kubonyeza "Sawazisha" - na hakuna
// anayeangalia ukurasa kila dakika tano.
$kusawazisha = pppWanaohitajiKusawazishwa($conn);
if ($kusawazisha) {
    pppLog(sprintf('KUSAWAZISHA: wateja %d waliolipa lakini router haiwajui.',
        count($kusawazisha)));
    $sawa = 0; $imeshindikana = 0;

    foreach ($kusawazisha as $m) {
        $jina = $m['username'];
        try {
            $API = pppRouterApi($conn, (int) $m['user_id'], (int) $m['router_id']);
            if ($API === null) {
                $imeshindikana++;
                pppLog("  $jina: router haipatikani - itajaribiwa tena.");
                continue;
            }

            // pppSyncCustomer inahitaji jina la profile na nywila halisi.
            $st = $conn->prepare("SELECT c.*, p.jina AS profile_jina
                                    FROM ppp_customers c
                                    JOIN ppp_profiles p ON p.id = c.profile_id
                                   WHERE c.id = ? LIMIT 1");
            $cid = (int) $m['id'];
            $st->bind_param('i', $cid);
            $st->execute();
            $kamili = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$kamili) { $imeshindikana++; $API->disconnect(); continue; }

            $kosa = null;
            $ok = pppSyncCustomer($conn, (int) $m['user_id'], $kamili,
                                  mt_decrypt($kamili['password_enc']), $API, $kosa);
            $API->disconnect();

            if ($ok) { $sawa++; pppLog("  $jina: amesawazishwa."); }
            else     { $imeshindikana++; pppLog("  $jina: $kosa"); }

        } catch (Throwable $e) {
            $imeshindikana++;
            pppLog("  $jina: KOSA - " . $e->getMessage());
        }
    }

    pppLog(sprintf('KUSAWAZISHA JUMLA: %d wamesawazishwa, %d wameshindikana.',
        $sawa, $imeshindikana));

    // Mteja aliyelipa na hana intaneti ni tatizo la kulipiwa fedha.
    if ($imeshindikana > 0) {
        logSystemError($conn, 'ppp_expire.php',
            "Wateja $imeshindikana WALIOLIPA hawajaingia kwenye router. "
          . 'Wana muda uliobaki lakini hawana intaneti.',
            ['context' => ['imeshindikana' => $imeshindikana,
                           'wamesawazishwa' => $sawa]]);
    }
}

// ══════════════════════════════════════════════════════════════════
//  AWAMU YA TATU: ONYO kabla ya kuisha
// ══════════════════════════════════════════════════════════════════
// Awamu mbili za juu zinashughulikia UKWELI uliokwisha kutokea. Hii
// inashughulikia unaokuja: mteja ambaye muda wake unaisha ndani ya
// PPP_ONYO_SIKU. Lengo ni rahisi — mteja aliyelipwa ni bora kuliko
// mteja aliyekatwa, na SMS moja ni nafuu kuliko simu ya kulalamika.
//
// KINGA YA KUTUMA MARA MBILI NI MUHIMU HAPA KULIKO MAHALI POPOTE.
// Cron hii inakimbia kila dakika 5 = mara 288 kwa siku. Bila kinga,
// mteja mmoja angepata onyo lile lile mara 288, na tungelipia zote.
// Kinga ni reference yenye tarehe ('SMS-PPPONYO-412-20261209') na
// UNIQUE KEY kwenye sms_messages — hivyo SMS moja kwa siku kwa mteja,
// bila safu yoyote mpya kwenye ppp_customers na bila SELECT ya
// kuangalia kwanza (ambayo cron mbili zinazokimbia pamoja
// zingeipitiliza).
try {
    $st = $conn->prepare(
        "SELECT c.*, p.bei, p.bei_ya_ofa
           FROM ppp_customers c
      LEFT JOIN ppp_plans p ON p.id = c.plan_id
          WHERE c.hali = 'active'
            AND c.simu IS NOT NULL AND c.simu <> ''
            AND c.paid_until IS NOT NULL
            AND c.paid_until > NOW()
            AND c.paid_until <= DATE_ADD(NOW(), INTERVAL ? DAY)
       ORDER BY c.paid_until ASC
          LIMIT ?");
    $siku_onyo = PPP_ONYO_SIKU;
    $kikomo_o  = PPP_EXPIRE_KIKOMO;
    $st->bind_param('ii', $siku_onyo, $kikomo_o);
    $st->execute();
    $wa_onyo = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
} catch (Throwable $e) {
    // Onyo ni ZIADA. Kushindikana kwake HAKUPASWI kuzima cron
    // inayokata muda — hiyo ndiyo kazi ya msingi.
    $wa_onyo = [];
    pppLog('KUSOMA WA ONYO KUMESHINDIKANA: ' . $e->getMessage());
}

if ($wa_onyo) {
    $onyo_sent = 0; $onyo_dup = 0; $onyo_fail = 0;

    foreach ($wa_onyo as $m) {
        // bei_ya_ofa inashinda bei — sheria ileile ya pppHesabuOmbi().
        if (!empty($m['bei_ya_ofa']) && (float) $m['bei_ya_ofa'] > 0) {
            $m['bei'] = $m['bei_ya_ofa'];
        }

        $sms = smsPppOnyo($conn, $m);

        if ($sms['duplicate'])      { $onyo_dup++; }
        elseif ($sms['ok'])         { $onyo_sent++;
            pppLog("  ONYO: {$m['username']} -> {$m['simu']} (inaisha {$m['paid_until']})"); }
        else                        { $onyo_fail++;
            pppLog("  ONYO IMESHINDIKANA: {$m['username']} - {$sms['kosa']}"); }
    }

    pppLog(sprintf('ONYO JUMLA: %d zimetumwa, %d zilikwisha tumwa leo, %d zimeshindikana (kati ya %d).',
        $onyo_sent, $onyo_dup, $onyo_fail, count($wa_onyo)));

    // SMS zinazoshindikana ZOTE zinamaanisha kitu kimoja mara nyingi:
    // salio la pochi ya Kliqo limeisha. Key yetu HAINA scope ya
    // wallet.view, hivyo HATUWEZI kuangalia salio kabla — 402 wakati wa
    // kutuma ndiyo njia PEKEE ya kujua. Ndiyo maana inaandikwa hapa.
    if ($onyo_fail > 0 && $onyo_sent === 0) {
        logSystemError($conn, 'ppp_expire.php',
            "SMS za onyo $onyo_fail ZOTE zimeshindikana, hakuna iliyofanikiwa. "
          . 'Angalia salio la pochi ya Kliqo (hatuwezi kuliuliza kwa API).',
            ['context' => ['zimeshindikana' => $onyo_fail, 'jumla' => count($wa_onyo)]]);
    }
}

// Router iliyokaa chini ni tatizo la kweli: mteja asiyelipa bado
// anatumia intaneti. Baada ya kikomo, inaandikwa kwenye error_logs
// ili ionekane kwenye ukurasa wa admin, siyo kwenye log ya maandishi
// ambayo hakuna anayeisoma.
if ($router_chini > 0) {
    logSystemError($conn, 'ppp_expire.php',
        "Wateja $router_chini waliokwisha muda HAWAKUKATWA - router haipatikani. "
      . 'Wanaendelea kutumia intaneti bila kulipa.',
        ['context' => ['router_haipatikani' => $router_chini, 'jumla' => count($wateja)]]);
}

exit(0);
