<?php
/**
 * ptp_link_poller.php — CLI TU (cron, kila dakika 5)
 * =====================================================================
 * Hatua ya 2 ya PtP: kugeuza link za PtP kutoka "hatujui" kuwa "tunajua".
 *
 * Kwa kila link kwenye `ptp_links`:
 *   1. inasoma router ya upande mmoja (KUSOMA PEKEE, `/print` tu),
 *   2. inachukua signal, CCQ na counters za interface,
 *   3. inapiga ping kupima latency na upotevu wa packet,
 *   4. inaandika bucket ya dakika 5 kwenye `link_metrics`,
 *   5. inabadilisha hali ya link PALE INAPOBADILIKA, na kuandika
 *      tukio kwenye `network_events`.
 *
 * ── HAIANDIKI KWENYE ROUTER ──
 * Kama Hatua ya 1: kila amri inapita `ptpRouterRead()`, ambayo inakataa
 * chochote kisichoishia `/print`. Kuandika ni Hatua ya 3, na HAIRUHUSIWI
 * kabla backup na rollback kuwepo.
 *
 * ── KWA NINI KASI (tx_mbps) INAHITAJI BUCKET ILIYOPITA ──
 * RouterOS haitoi "Mbps"; inatoa counter inayoongezeka tu. Kasi ni
 * tofauti ya counters kugawanywa na sekunde zilizopita. Hivyo bucket
 * ya sasa inahifadhi counters mbichi, na mzunguko ujao unazitumia.
 * Mzunguko wa KWANZA kwa link mpya hauna kasi - ni sahihi, siyo kosa.
 * Counter ikirudi nyuma (router imewashwa upya) tunaacha kasi NULL
 * badala ya kuandika namba ya kipuuzi.
 *
 * ── UGONJWA WA MFULULIZO (flap suppression) ──
 * Link ya wireless hukatika kwa sekunde mara kwa mara. Kutangaza "down"
 * kwa kushindwa mara moja kunazalisha kelele ambayo mtu huacha kuisoma.
 * Hivyo tunatumia enum ILIYOPO (hakuna column mpya):
 *
 *     inajibu            -> up
 *     imeshindwa, ilikuwa up      -> degraded   (onyo)
 *     imeshindwa, ilikuwa degraded-> down       (hatari)
 *     imeshindwa, ilikuwa down    -> down       (kimya)
 *
 * Yaani "down" inahitaji kushindwa MARA MBILI mfululizo = dakika 10.
 *
 * ── CONCURRENCY ──
 * Link 50 x sekunde 4 za timeout = sekunde 200 kwa mfululizo. Hiyo
 * inapita dirisha la cron la dakika 5. Hivyo tunagawa link kwa watoto
 * (`pcntl_fork`) - watoto PTP_WAFANYAKAZI kwa wakati mmoja.
 *
 * MUHIMU: mysqli HAIWEZI kushirikishwa kuvuka fork() - watoto wawili
 * wanaotumia socket moja wanaharibu protocol. Hivyo mzazi ANAFUNGA
 * connection yake KABLA ya kufork, na kila mtoto anafungua yake
 * mwenyewe. Hili siyo la hiari.
 *
 * Matumizi (VPS):
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php /var/www/tech5g/app/ptp_link_poller.php
 *
 * Bendera:
 *   --once        endesha mfululizo (bila fork) - kwa kutatua matatizo
 *   --link=<id>   link moja pekee
 *   --dry-run     soma na onyesha, USIANDIKE chochote kwenye database
 * =====================================================================
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

$APP_DIR = getenv('TECH5G_DIR') ?: __DIR__;
if (!file_exists($APP_DIR . '/login_signup.php') && file_exists('/var/www/tech5g/app/login_signup.php')) {
    $APP_DIR = '/var/www/tech5g/app';
}
chdir($APP_DIR);
require_once $APP_DIR . '/login_signup.php';        // config.php + $conn
require_once $APP_DIR . '/routeros_api.class.php';
require_once $APP_DIR . '/error_logger.php';
require_once $APP_DIR . '/ptp_router_helper.php';

// ── Vigezo ──
const PTP_WAFANYAKAZI   = 6;     // watoto kwa wakati mmoja (VPS ina cores 8)
const PTP_BUCKET_DAKIKA = 5;     // ukubwa wa bucket; LINGANE na cron
const PTP_RETENTION_SIKU = 30;   // kumbukumbu za zaidi ya hapa zinafutwa
const PTP_FUTA_KWA_MZUNGUKO = 5000;  // kikomo cha kufuta kwa mzunguko mmoja

$args     = $argv ?? [];
$ni_dry   = in_array('--dry-run', $args, true);
$mfululizo_pekee = in_array('--once', $args, true);
$link_moja = 0;
foreach ($args as $a) {
    if (strncmp($a, '--link=', 7) === 0) $link_moja = (int) substr($a, 7);
}

$ts = date('Y-m-d H:i:s');
// Bucket inasawazishwa kwenye dakika 5 ILI mizunguko miwili ya cron
// isiandike bucket mbili tofauti kwa dirisha moja.
$bucket = date('Y-m-d H:i:00', (int) (floor(time() / (PTP_BUCKET_DAKIKA * 60)) * PTP_BUCKET_DAKIKA * 60));

/* =====================================================================
 * 1. ORODHA YA LINK
 * ===================================================================*/
$sql = "
    SELECT l.id, l.user_id, l.jina, l.link_type, l.status,
           na.endpoint_id AS a_ep, nb.endpoint_id AS b_ep,
           ea.mgmt_ip AS a_ip, ea.api_port AS a_port, ea.api_user AS a_user, ea.api_pass AS a_pass,
           eb.mgmt_ip AS b_ip, eb.api_port AS b_port, eb.api_user AS b_user, eb.api_pass AS b_pass
      FROM ptp_links l
      JOIN network_nodes na ON na.id = l.a_node_id
      JOIN network_nodes nb ON nb.id = l.b_node_id
      LEFT JOIN router_endpoints ea ON ea.id = na.endpoint_id
      LEFT JOIN router_endpoints eb ON eb.id = nb.endpoint_id
     WHERE l.status <> 'planned'" . ($link_moja ? " AND l.id = " . $link_moja : "") . "
     ORDER BY l.id ASC";

$res = $conn->query($sql);
if (!$res) {
    echo "[$ts] Query imeshindikana: " . $conn->error . "\n";
    exit(1);
}
$links = $res->fetch_all(MYSQLI_ASSOC);
$res->free();

if (!$links) {
    echo "[$ts] Hakuna link ya kupima (link za 'planned' zinaachwa).\n";
    // Retention bado inaendeshwa - kumbukumbu za zamani zinaweza kuwepo.
    if (!$ni_dry) futaZaZamani($conn, $ts);
    exit(0);
}

echo "[$ts] link " . count($links) . " · bucket $bucket"
   . ($ni_dry ? ' · DRY-RUN' : '') . "\n";

/* =====================================================================
 * 2. KUPIMA — kwa mfululizo au kwa watoto
 * ===================================================================*/
if ($mfululizo_pekee || $ni_dry || count($links) === 1 || !function_exists('pcntl_fork')) {
    foreach ($links as $l) {
        pimaLink($l, $conn, $bucket, $ni_dry);
    }
} else {
    // Gawa link kwa watoto, kwa mzunguko (round-robin) ili link za
    // polepole zisijikusanye kwa mtoto mmoja.
    $vikundi = array_fill(0, PTP_WAFANYAKAZI, []);
    foreach ($links as $i => $l) {
        $vikundi[$i % PTP_WAFANYAKAZI][] = $l;
    }

    // LAZIMA: funga connection ya mzazi KABLA ya fork. mysqli
    // haiwezi kushirikishwa kuvuka fork().
    $conn->close();

    $watoto = [];
    foreach ($vikundi as $kundi) {
        if (!$kundi) continue;
        $pid = pcntl_fork();
        if ($pid === -1) {
            // Fork imeshindikana - fanya kundi hili kwenye mzazi badala
            // ya kuliacha. Kushindwa kufork si sababu ya kuacha kupima.
            $c = mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
            foreach ($kundi as $l) pimaLink($l, $c, $bucket, false);
            $c->close();
        } elseif ($pid === 0) {
            // ── MTOTO ── connection YAKE MWENYEWE
            $c = mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
            if (!$c) exit(1);
            $c->set_charset('utf8mb4');
            foreach ($kundi as $l) pimaLink($l, $c, $bucket, false);
            $c->close();
            exit(0);               // mtoto HASIENDELEI kwenye msimbo wa mzazi
        } else {
            $watoto[] = $pid;
        }
    }
    foreach ($watoto as $pid) pcntl_waitpid($pid, $hali);

    // Mzazi anafungua connection mpya kwa muhtasari na retention.
    $conn = mysqli_connect(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    $conn->set_charset('utf8mb4');
}

/* =====================================================================
 * 3. RETENTION — kidogo kwa kila mzunguko, siyo wimbi moja kubwa
 * ===================================================================*/
if (!$ni_dry) {
    futaZaZamani($conn, $ts);
}

$muhtasari = $conn->query(
    "SELECT status, COUNT(*) n FROM ptp_links GROUP BY status"
);
$sehemu = [];
while ($m = $muhtasari->fetch_assoc()) $sehemu[] = $m['status'] . '=' . $m['n'];
echo '[' . date('Y-m-d H:i:s') . '] imekamilika · ' . implode(' ', $sehemu) . "\n";
exit(0);


/* =====================================================================
 * FUNCTIONS
 * ===================================================================*/

/**
 * Pima link MOJA: soma router, pima ping, andika bucket, badilisha hali.
 */
function pimaLink(array $l, $conn, string $bucket, bool $ni_dry): void
{
    $link_id = (int) $l['id'];

    // Upande wa kupima: tunapendelea A, tukikosa tunatumia B. Upande
    // mmoja unatosha - registration-table inaonyesha signal YA UPANDE
    // MWINGINE, ambayo ndiyo tunayotaka.
    $pande = [];
    if (!empty($l['a_ip']) && !empty($l['a_user'])) {
        $pande[] = ['ip' => $l['a_ip'], 'port' => (int)($l['a_port'] ?: 8728),
                    'user' => $l['a_user'], 'pass' => $l['a_pass'], 'mbali' => $l['b_ip']];
    }
    if (!empty($l['b_ip']) && !empty($l['b_user'])) {
        $pande[] = ['ip' => $l['b_ip'], 'port' => (int)($l['b_port'] ?: 8728),
                    'user' => $l['b_user'], 'pass' => $l['b_pass'], 'mbali' => $l['a_ip']];
    }

    $m = ['signal' => null, 'ccq' => null, 'tx' => null, 'rx' => null,
          'latency' => null, 'loss' => null];
    $imefanikiwa = false;
    $kosa = 'hakuna endpoint yenye anwani na mtumiaji';

    foreach ($pande as $p) {
        $API = new RouterosAPI();
        $API->port     = $p['port'];
        $API->attempts = 1;
        $API->timeout  = 4;
        $API->delay    = 0;

        if (!$API->connect($p['ip'], $p['user'], mt_decrypt($p['pass']))) {
            $kosa = "muunganisho umeshindikana ({$p['ip']})";
            continue;
        }

        // ── KUSOMA PEKEE ──
        $reg    = ptpRouterRead($API, '/interface/wireless/registration-table/print') ?? [];
        $ifaces = ptpRouterRead($API, '/interface/print') ?? [];
        $API->disconnect();

        $iface_jina = null;
        if ($reg) {
            $r0 = $reg[0];
            $m['signal']  = ptpParseSignal($r0['signal-strength'] ?? '');
            $m['ccq']     = isset($r0['tx-ccq']) && $r0['tx-ccq'] !== ''
                          ? max(0, min(100, (int) $r0['tx-ccq'])) : null;
            $iface_jina   = $r0['interface'] ?? null;
            $imefanikiwa  = true;
        }

        // Counters: interface ya registration ikijulikana tunaitumia;
        // vinginevyo link ya ethernet/fiber - tunachukua interface ya
        // kwanza inayoendesha.
        foreach ($ifaces as $i) {
            $jina = $i['name'] ?? '';
            if ($iface_jina !== null && $jina !== $iface_jina) continue;
            if ($iface_jina === null && (($i['running'] ?? 'false') !== 'true')) continue;
            $m['tx'] = isset($i['tx-byte']) ? (int) $i['tx-byte'] : null;
            $m['rx'] = isset($i['rx-byte']) ? (int) $i['rx-byte'] : null;
            if (($i['running'] ?? 'false') === 'true') $imefanikiwa = true;
            break;
        }

        if ($imefanikiwa) {
            // Ping kwa upande wa MBALI: hii inapima link yenyewe, siyo
            // tunnel pekee.
            if (!empty($p['mbali'])) {
                [$m['latency'], $m['loss']] = ptpPingHost($p['mbali']);
            }
            $kosa = '';
            break;
        }
        $kosa = "imefikiwa lakini hakuna link hai ({$p['ip']})";
    }

    // ── Hali mpya (state machine ya hatua mbili) ──
    $ya_zamani = $l['status'];
    if ($imefanikiwa) {
        $mpya = 'up';
    } elseif ($ya_zamani === 'up') {
        $mpya = 'degraded';          // kushindwa kwa kwanza
    } else {
        $mpya = 'down';              // kushindwa kwa pili (au zaidi)
    }

    $kasi = '';
    if ($ni_dry) {
        printf("  link %-3d %-22s %s -> %s  signal=%s ccq=%s tx=%s rx=%s lat=%s loss=%s %s\n",
            $link_id, mb_substr($l['jina'], 0, 22), $ya_zamani, $mpya,
            $m['signal'] ?? '-', $m['ccq'] ?? '-', $m['tx'] ?? '-', $m['rx'] ?? '-',
            $m['latency'] ?? '-', $m['loss'] ?? '-', $kosa);
        return;
    }

    // ── Kasi kutoka bucket iliyopita ──
    [$tx_mbps, $rx_mbps] = ptpThroughput($conn, $link_id, $bucket, $m['tx'], $m['rx']);

    // ── Andika bucket ──
    $st = $conn->prepare(
        "INSERT INTO link_metrics
            (link_id, bucket_start, tx_mbps, rx_mbps, tx_bytes, rx_bytes,
             signal_dbm, ccq, latency_ms, loss_pct)
         VALUES (?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
            tx_mbps=VALUES(tx_mbps), rx_mbps=VALUES(rx_mbps),
            tx_bytes=VALUES(tx_bytes), rx_bytes=VALUES(rx_bytes),
            signal_dbm=VALUES(signal_dbm), ccq=VALUES(ccq),
            latency_ms=VALUES(latency_ms), loss_pct=VALUES(loss_pct)"
    );
    if ($st) {
        $st->bind_param("isddiiiidd", $link_id, $bucket, $tx_mbps, $rx_mbps,
            $m['tx'], $m['rx'], $m['signal'], $m['ccq'], $m['latency'], $m['loss']);
        try { $st->execute(); } catch (mysqli_sql_exception $e) {
            if (function_exists('logSystemError')) {
                logSystemError($conn, 'ptp_link_poller.php', $e->getMessage(), ['link_id' => $link_id]);
            }
        }
        $st->close();
    }

    // ── Hali ikibadilika: hifadhi + andika tukio (siyo kila mzunguko) ──
    if ($mpya !== $ya_zamani) {
        $up = $conn->prepare("UPDATE ptp_links SET status=?, last_state_at=NOW() WHERE id=?");
        $up->bind_param("si", $mpya, $link_id);
        try { $up->execute(); } catch (mysqli_sql_exception $e) { /* iachwe */ }
        $up->close();

        $uzito = ($mpya === 'down') ? 'critical' : (($mpya === 'degraded') ? 'warning' : 'info');
        $ujumbe = "Link \"{$l['jina']}\": $ya_zamani -> $mpya"
                . ($kosa !== '' ? " ($kosa)" : '')
                . ($m['signal'] !== null ? " signal {$m['signal']} dBm" : '');
        ptpLogEvent($conn, (int) $l['user_id'], 'link_state', $ujumbe, null, $link_id, $uzito);

        printf("  link %d: %s -> %s %s\n", $link_id, $ya_zamani, $mpya, $kosa);
    }
}

/**
 * Futa kumbukumbu za zamani - KIDOGO kwa kila mzunguko.
 *
 * LIMIT inazuia kufuta mamilioni ya rows kwa mara moja na kushikilia
 * lock ya jedwali. Kwa mizunguko ya kila dakika 5, rows 5000 kwa
 * mzunguko inazidi kwa mbali kasi ya kuzaliwa kwao.
 */
function futaZaZamani($conn, string $ts): void
{
    try {
        $d = $conn->prepare(
            "DELETE FROM link_metrics
              WHERE bucket_start < (NOW() - INTERVAL " . PTP_RETENTION_SIKU . " DAY)
              LIMIT " . PTP_FUTA_KWA_MZUNGUKO
        );
        if (!$d) return;
        $d->execute();
        $n = $d->affected_rows;
        $d->close();
        if ($n > 0) echo "[$ts] retention: rows $n zimefutwa\n";
    } catch (mysqli_sql_exception $e) {
        if (function_exists('logSystemError')) {
            logSystemError($conn, 'ptp_link_poller.php', 'retention: ' . $e->getMessage(), []);
        }
    }
}
