<?php
/**
 * KUSOMA PEKEE. Huthibitisha kila kitu cha Hatua 1-6 dhidi ya router
 * HALISI. Haiandiki chochote kwenye router wala kwenye database.
 *
 * Amri zote zinapita kwenye ptpRouterRead() - whitelist ileile ya
 * production. /export nayo inasoma tu (/export file=... ndiyo ingeandika).
 */
foreach (file('/etc/php/8.3/fpm/pool.d/tech5g.conf', FILE_IGNORE_NEW_LINES) as $l) {
    if (preg_match('/^env\[([A-Z_]+)\]\s*=\s*(.*)$/', $l, $m)) {
        $v = trim($m[2]);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0])
            $v = substr($v, 1, -1);
        putenv($m[1] . '=' . $v);
    }
}
require_once '/var/www/tech5g/app/config.php';
require_once '/var/www/tech5g/app/routeros_api.class.php';
require_once '/var/www/tech5g/app/ptp_router_helper.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
$hai  = explode(',', $argv[1] ?? '');

$rs = $conn->query("SELECT router_id, router_label, mikrotik_ip, api_port, api_user, api_pass
                      FROM mikrotik_configs ORDER BY mikrotik_ip");
$kwa_ip = [];
foreach ($rs->fetch_all(MYSQLI_ASSOC) as $r) $kwa_ip[$r['mikrotik_ip']] = $r;

$muhtasari = [];
foreach ($hai as $ip) {
    $ip = trim($ip);
    if ($ip === '' || !isset($kwa_ip[$ip])) continue;
    $r = $kwa_ip[$ip];
    echo str_repeat('=', 62) . PHP_EOL;
    printf("%s  (%s)%s", $ip, $r['router_label'], PHP_EOL);

    $API = new RouterosAPI();
    $API->port = (int)($r['api_port'] ?: 8728);
    $API->attempts = 1; $API->timeout = 5; $API->delay = 0;
    if (!$API->connect($ip, $r['api_user'], mt_decrypt($r['api_pass']))) {
        echo "  MUUNGANISHO UMESHINDIKANA" . PHP_EOL;
        $muhtasari[$ip] = ['ok' => false];
        continue;
    }
    echo "  muunganisho: OK" . PHP_EOL;

    // 1. Whitelist nzima
    $matokeo = [];
    foreach (PTP_READ_ONLY_COMMANDS as $amri) {
        $t0 = microtime(true);
        $out = ptpRouterRead($API, $amri);
        $ms  = round((microtime(true) - $t0) * 1000);
        $matokeo[$amri] = $out === null ? 'NULL' : count($out) . " safu ({$ms}ms)";
    }
    foreach ($matokeo as $a => $m) printf("    %-44s %s%s", $a, $m, PHP_EOL);

    // 2. Toleo la RouterOS (swali la wazi #3)
    $res = ptpRouterRead($API, '/system/resource/print');
    $toleo = $res[0]['version'] ?? '(haijulikani)';
    $board = $res[0]['board-name'] ?? '?';
    printf("  TOLEO: %s   board: %s%s", $toleo, $board, PHP_EOL);

    // 3. Kuzuiwa kwa amri isiyo kwenye whitelist
    $kataa = ptpRouterRead($API, '/ip/firewall/filter/print');
    $kataa2 = ptpRouterRead($API, '/system/reboot');
    printf("  whitelist inakataa: firewall=%s reboot=%s%s",
           $kataa === null ? 'NDIYO' : 'HAPANA(!!)',
           $kataa2 === null ? 'NDIYO' : 'HAPANA(!!)', PHP_EOL);

    // 4. /export - mtihani halisi wa parser ya backup
    $t0 = microtime(true);
    $txt = ptpExportConfig($API);
    $ms  = round((microtime(true) - $t0) * 1000);
    if ($txt === null) {
        echo "  /export: IMESHINDIKANA (parser imerudisha null)" . PHP_EOL;
        $mistari = 0;
    } else {
        $mistari = substr_count($txt, "\n") + 1;
        $kwanza  = strtok($txt, "\n");
        printf("  /export: mistari=%d  baiti=%d  (%dms)%s", $mistari, strlen($txt), $ms, PHP_EOL);
        printf("    mstari wa kwanza: %.70s%s", $kwanza, PHP_EOL);
        printf("    ina '# ' header: %s | ina 'add ': %s | ina 'set ': %s%s",
            str_contains($txt, '# ') ? 'ndiyo' : 'hapana',
            str_contains($txt, 'add ') ? 'ndiyo' : 'hapana',
            str_contains($txt, 'set ') ? 'ndiyo' : 'hapana', PHP_EOL);
        // 5. Je, diff inaona export mbili mfululizo kuwa SAWA?
        $txt2 = ptpExportConfig($API);
        if ($txt2 !== null) {
            $d = ptpConfigDiff($txt, $txt2);
            printf("    export mbili mfululizo: imebadilika=%s (timestamp lazima ipuuzwe)%s",
                   $d['imebadilika'] ? 'NDIYO (!!)' : 'hapana', PHP_EOL);
        }
    }
    $muhtasari[$ip] = ['ok' => true, 'toleo' => $toleo, 'board' => $board,
                       'mistari' => $mistari, 'label' => $r['router_label']];
    $API->disconnect();
}

echo PHP_EOL . str_repeat('=', 62) . PHP_EOL . "MUHTASARI" . PHP_EOL;
$matoleo = [];
foreach ($muhtasari as $ip => $m) {
    if (!$m['ok']) { printf("  %-13s IMESHINDIKANA%s", $ip, PHP_EOL); continue; }
    printf("  %-13s %-22s v%-12s export=%d mistari%s",
           $ip, $m['label'], $m['toleo'], $m['mistari'], PHP_EOL);
    $matoleo[explode('.', $m['toleo'])[0]] = ($matoleo[explode('.', $m['toleo'])[0]] ?? 0) + 1;
}
echo "  matoleo makuu: ";
foreach ($matoleo as $k => $v) echo "v$k=$v ";
echo PHP_EOL;
