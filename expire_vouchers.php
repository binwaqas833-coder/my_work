<?php
/**
 * expire_vouchers.php — CLI TU (cron, kila dakika 5)
 * ------------------------------------------------------------------
 * HII NDIYO AHADI YA MFUMO KWA MTOA HUDUMA:
 * "Vocha ikiisha muda, intaneti INAKATIKA - siyo baadaye, siyo
 *  akikumbuka mtu, bali ndani ya dakika 5."
 *
 * ── KWA NINI IPO ──
 * Tarehe 2026-09-16 ilibainika kuwa wateja wenye vocha ZILIZOISHA
 * MUDA walikuwa BADO wanapata intaneti. Sababu ni MBILI, zote mbili
 * zinaungana:
 *
 *   1. HAKUKUWA NA CRON HATA MOJA ya ku-expire vocha. /etc/cron.d/tech5g
 *      ilikuwa na kazi tatu (vouchers, router-health, payouts) - hakuna
 *      ya muda kuisha. Uthibitisho: safu ya vouchers.status='expired'
 *      ilikuwa na rekodi SIFURI tangu mfumo uanze. Hakuna kilichowahi
 *      kuzima vocha hata mara moja.
 *
 *   2. `limit-uptime` YA MIKROTIK SIYO KALENDA. Tunapotoa vocha ya siku
 *      moja tunaweka limit-uptime=1d - lakini MikroTik huhesabu MUDA
 *      ALIOUNGANISHWA, siyo muda uliopita. Mteja anayetumia saa 1 kwa
 *      siku huendesha vocha ya "siku moja" kwa SIKU 24.
 *
 *      Mfano halisi kutoka router ya TAVETA (2026-09-16):
 *        SK-7441  - muda uliisha 2026-09-14, uptime 14m10s / 1d
 *        637671   - muda uliisha 2026-09-15, uptime 48m19s / 1d
 *      Wote wawili walikuwa bado na haki ya kuingia.
 *
 * expiry_date ya database ndiyo UKWELI. limit-uptime ni backstop tu
 * (uptime kamwe haizidi muda uliopita, hivyo haiwezi kumkata mtu KABLA
 * ya wakati wake - inachelewa tu). Cron hii ndiyo inayotekeleza kalenda.
 *
 * ── HATUA TATU, ZOTE LAZIMA ──
 * Kuondoa session PEKEE hakutoshi - somo tulilojifunza kwenye
 * kick_user.php: hotspot profile zetu zina login-by=cookie na
 * http-cookie-lifetime=3d, hivyo kivinjari hujirudisha SEKUNDE ILE ILE.
 *   (a) futa cookie zake      - asijirudishe mwenyewe
 *   (b) kata session zote     - vocha ya shared-users inaweza kuwa na vifaa kadhaa
 *   (c) zima user kwenye MikroTik - asiandike code ile ile tena
 *
 * ── KWA NINI 'disabled' NA SIYO 'remove' ──
 * renew.php inahitaji user AWEPO kwenye MikroTik ili ku-renew
 * (renewHotspotUser() hurudisha false kama hayupo). Tukimfuta,
 * "Renew" ya reseller ingevunjika kwa kila mteja aliyewahi kuisha muda.
 * Kuzima kunakata intaneti vilevile lakini kunabakisha njia ya kurudi.
 *
 * ── HAIGUSI DATABASE KAMA MIKROTIK HAIJATHIBITISHA ──
 * Vocha inawekwa 'expired' TU baada ya router kuthibitisha kuwa user
 * amezimwa (au hayupo kabisa). Router ikiwa imezima, vocha inabaki
 * 'used' na cron ijayo itajaribu tena. Vinginevyo dashboard ingesema
 * "amezimwa" wakati mteja bado yupo mtandaoni - uongo mbaya kuliko
 * kutofanya kitu.
 *
 * Matumizi (VPS):
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php /var/www/tech5g/app/expire_vouchers.php
 *
 * Bendera:
 *   --dry-run   onyesha kitakachofanyika, usibadilishe chochote
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

$APP_DIR = getenv('TECH5G_DIR') ?: __DIR__;
if (!file_exists($APP_DIR . '/login_signup.php') && file_exists('/var/www/tech5g/app/login_signup.php')) {
    // Kwenye VPS code iko /var/www/tech5g/app, siyo /var/www/tech5g.
    $APP_DIR = '/var/www/tech5g/app';
}
chdir($APP_DIR);
require_once $APP_DIR . '/login_signup.php';        // config.php + $conn
require_once $APP_DIR . '/routeros_api.class.php';
require_once $APP_DIR . '/error_logger.php';
require_once $APP_DIR . '/mikrotik_helper.php';
require_once __DIR__ . '/sms_helper.php';   // SMS ya vocha (Kliqo)

$DRY = in_array('--dry-run', $argv ?? [], true);
$ts  = date('Y-m-d H:i:s');

// LIMIT: router iliyokufa hugharimu ~9s kuunganisha. Kikomo kinazuia
// cron ya dakika 5 kuingiliana na yenyewe. Zilizobaki huchukuliwa
// mzunguko ujao - hakuna inayopotea.
const KIKOMO_KWA_MZUNGUKO = 200;

// ── 1. CHUKUA VOCHA ZILIZOISHA MUDA ──
// status='used' peke yake ndiyo yenye mteja hai. 'unused' haijaanza
// (expiry_date ni NULL), 'expired' ishashughulikiwa, 'pending' bado
// haijatoka. expiry_date IS NOT NULL ni ulinzi: vocha 'used' isiyo na
// tarehe ni data mbovu, na NULL < NOW() haitoi matokeo yanayotabirika.
$sql = "
    SELECT v.id, v.voucher_code, v.router_id, v.phone, v.package_type,
           v.expiry_date, m.user_id, m.router_label
      FROM vouchers v
      JOIN mikrotik_configs m ON m.router_id = v.router_id
     WHERE v.status = 'used'
       AND v.expiry_date IS NOT NULL
       AND v.expiry_date < NOW()
     ORDER BY v.router_id, v.expiry_date
     LIMIT " . KIKOMO_KWA_MZUNGUKO;

$res = $conn->query($sql);
if (!$res) {
    fwrite(STDERR, "[$ts] Query imeshindikana: " . $conn->error . "\n");
    exit(1);
}

// Panga kwa router: muunganisho MMOJA kwa router, siyo mmoja kwa vocha.
// Router ya TAVETA ilikuwa na vocha 18 zilizoisha - hiyo ingekuwa
// miunganisho 18 ya TCP kwenye tunnel ya WireGuard kwa mzunguko mmoja.
$kwa_router = [];
while ($row = $res->fetch_assoc()) {
    $kwa_router[(int)$row['router_id']][] = $row;
}
$res->free();

if (!$kwa_router) {
    echo "[$ts] Hakuna vocha iliyoisha muda. Hakuna kazi.\n";
    exit(0);
}

$jumla_zilizokatwa = 0;
$jumla_zilizoshindwa = 0;
$jumla_session = 0;
$jumla_cookie = 0;

foreach ($kwa_router as $router_id => $vocha) {
    $user_id = (int)$vocha[0]['user_id'];
    $label   = $vocha[0]['router_label'];
    $idadi   = count($vocha);

    echo "[$ts] Router {$router_id} ({$label}): vocha {$idadi} zimeisha muda.\n";

    if ($DRY) {
        foreach ($vocha as $v) {
            echo "    [DRY] {$v['voucher_code']} (muda uliisha {$v['expiry_date']})\n";
        }
        continue;
    }

    $API = getMikrotikConnection($router_id, $user_id, $conn);
    if (!$API) {
        // Router imezima. Vocha ZINABAKI 'used' - cron ijayo itajaribu tena.
        // getMikrotikConnection() tayari imeandika kwenye error_logs, hivyo
        // hatuandiki mara mbili (cron ya dakika 5 ingejaza jedwali).
        $jumla_zilizoshindwa += $idadi;
        echo "    Router haipatikani - vocha {$idadi} zitajaribiwa tena mzunguko ujao.\n";
        continue;
    }

    foreach ($vocha as $v) {
        $code = (string)$v['voucher_code'];

        // (a) COOKIE KWANZA. Zikibaki, kukata session hakumaanishi kitu -
        //     kivinjari hujilogi tena kabla mteja hajagundua.
        $cookies = removeHotspotCookies($API, $code);
        $jumla_cookie += $cookies;

        // (b) SESSION ZOTE za code hii (shared-users > 1 = vifaa vingi).
        $sessions = 0;
        $active   = getActiveHotspotUsers($API);
        if (is_array($active)) {
            foreach ($active as $a) {
                if (isset($a['user'], $a['.id']) && $a['user'] === $code) {
                    $r = disconnectActiveUser($API, $a['.id']);
                    if ($r !== false && !isset($r['!trap'])) {
                        $sessions++;
                    }
                }
            }
        }
        $jumla_session += $sessions;

        // (c) ZIMA user - asiandike code ile ile tena.
        $imezimwa = disableHotspotUserOnMikrotik($API, $code);

        if ($imezimwa === false) {
            // MikroTik imekataa. Usiguse database - cron ijayo ijaribu tena.
            $jumla_zilizoshindwa++;
            echo "    {$code}: IMESHINDIKANA kuzima kwenye MikroTik - itajaribiwa tena.\n";
            logSystemError($conn, 'expire_vouchers.php',
                "Imeshindikana kuzima vocha {$code} iliyoisha muda kwenye MikroTik.",
                ['user_id' => $user_id, 'router_id' => $router_id,
                 'context' => ['voucher_code' => $code, 'expiry_date' => $v['expiry_date']]]);
            continue;
        }

        // $imezimwa === null maana yake user hayupo kabisa kwenye MikroTik
        // (mfano alishafutwa kwa mkono). Hiyo ni mafanikio: hakuna njia ya
        // kuingia. Tunaiweka 'expired' ili isirudi kila mzunguko milele.
        $upd = $conn->prepare("UPDATE vouchers SET status = 'expired' WHERE id = ? AND status = 'used'");
        $upd->bind_param("i", $v['id']);
        $upd->execute();
        $zimebadilika = $upd->affected_rows;
        $upd->close();

        // SMS inatumwa TU kama safu imebadilika KWELI. affected_rows = 0
        // maana yake mzunguko mwingine ulitangulia (au hali ilikuwa si
        // 'used'), na kutuma hapo kungemaanisha SMS mbili kwa vocha moja.
        // Reference ya vocha ni kinga ya pili, lakini hii ni ya kwanza
        // na ni ya bure.
        if ($zimebadilika > 0 && function_exists('smsVochaImeisha')) {
            smsVochaImeisha($conn, (int) $user_id, (int) $v['id'],
                            $v['phone'] ?? null, (string) $code);
        }

        $jumla_zilizokatwa++;
        $hali = ($imezimwa === null) ? 'hakuwepo MikroTik' : 'amezimwa';
        echo "    {$code}: {$hali}, session {$sessions} zimekatwa, cookie {$cookies} zimefutwa.\n";
    }

    $API->disconnect();
}

echo "[$ts] JUMLA: vocha {$jumla_zilizokatwa} zimezimwa, "
   . "session {$jumla_session} zimekatwa, cookie {$jumla_cookie} zimefutwa, "
   . "{$jumla_zilizoshindwa} zitajaribiwa tena.\n";

// ══════════════════════════════════════════════════════════════════
//  AWAMU YA PILI: ONYO kwa vocha za WIKI na MWEZI pekee
// ══════════════════════════════════════════════════════════════════
//
// Awamu ya kwanza inakata vocha zilizokwisha. Hii inaonya zile
// zinazokaribia - na ni ya KUZUIA: mteja aliyeendelea ni bora kuliko
// mteja aliyekatika.
//
// ── KWA NINI SIKU MOJA HAIPATI ONYO ──
//
// Vocha 4,817 kati ya 5,061 ni za SIKU MOJA. Onyo kwa hizo
// lingemfikia mteja masaa machache baada ya kununua: hakuna
// kinachoweza kufanywa nalo, na ni SMS inayolipiwa. Onyo lina maana
// tu pale muda ni mrefu kiasi mteja aweze kupanga. Hivyo
// duration_days >= 7 PEKEE.
//
// ── DIRISHA LINAFUATA UREFU WA VOCHA ──
//
//   mwezi (>=30) -> siku 2 kabla   (mtu anahitaji muda kutafuta pesa)
//   wiki  (7-29) -> siku 1 kabla   (siku 2 ingekuwa 29% ya muda wake)
//
// Dirisha moja kwa zote lingekuwa baya pande zote mbili: siku 1 ni
// finyu kwa vocha ya mwezi, siku 2 ni nyingi kwa vocha ya wiki.
//
// ── KINGA YA KUTUMA MARA NYINGI ──
//
// Reference ni 'SMS-VOCHAONYO-{voucher_id}' BILA tarehe: vocha moja
// inaisha MARA MOJA, hivyo onyo ni mara moja kabisa. Cron hii
// inakimbia kila dakika 5; dirisha la siku 2 lingemaanisha SMS 576
// kwa vocha MOJA bila kinga hii.
//
// expiry_date ipo kwa vocha za 'used' pekee (inawekwa pale mteja
// anapoingia kwanza). Vocha isiyotumika haina saa inayokwenda, hivyo
// haipati onyo - ni sahihi.
const VOCHA_ONYO_SIKU_NDOGO = 7;    // kiwango cha chini cha urefu
const VOCHA_ONYO_MWEZI      = 30;

$onyo_sent = 0; $onyo_dup = 0; $onyo_feli = 0; $onyo_jumla = 0;

try {
    $q = $conn->prepare(
        "SELECT id, user_id, voucher_code, phone, expiry_date, duration_days
           FROM vouchers
          WHERE status = 'used'
            AND phone IS NOT NULL AND phone <> ''
            AND expiry_date IS NOT NULL
            AND expiry_date > NOW()
            AND duration_days >= ?
            AND (
                  (duration_days >= ? AND expiry_date <= DATE_ADD(NOW(), INTERVAL 2 DAY))
               OR (duration_days <  ? AND expiry_date <= DATE_ADD(NOW(), INTERVAL 1 DAY))
                )
       ORDER BY expiry_date ASC
          LIMIT 300"
    );
    $ndogo = VOCHA_ONYO_SIKU_NDOGO;
    $mwezi = VOCHA_ONYO_MWEZI;
    $q->bind_param('iii', $ndogo, $mwezi, $mwezi);
    $q->execute();
    $wa_onyo = $q->get_result()->fetch_all(MYSQLI_ASSOC);
    $q->close();
} catch (Throwable $e) {
    // Onyo ni ZIADA. Kushindikana kwake HAKUPASWI kuzima cron
    // inayokata vocha - hiyo ndiyo kazi ya msingi.
    $wa_onyo = [];
    echo "[$ts] ONYO: kusoma kumeshindikana - " . $e->getMessage() . "\n";
}

foreach ($wa_onyo as $v) {
    $onyo_jumla++;
    if (!function_exists('smsVochaOnyo')) {
        break;
    }
    $r = smsVochaOnyo($conn, (int) $v['user_id'], (int) $v['id'],
                      $v['phone'], (string) $v['voucher_code'], $v['expiry_date']);

    if ($r['duplicate'])            { $onyo_dup++; }
    elseif ($r['ok'])               { $onyo_sent++;
        echo "    ONYO {$v['voucher_code']} -> {$v['phone']} (inaisha {$v['expiry_date']})\n"; }
    elseif ($r['hali'] !== 'no_phone' && $r['hali'] !== 'imezimwa') { $onyo_feli++;
        echo "    ONYO IMESHINDIKANA {$v['voucher_code']}: {$r['kosa']}\n"; }
}

if ($onyo_jumla > 0) {
    echo "[$ts] ONYO: {$onyo_sent} zimetumwa, {$onyo_dup} zilikwisha tumwa, "
       . "{$onyo_feli} zimeshindikana (kati ya {$onyo_jumla}).\n";
}

exit(0);
