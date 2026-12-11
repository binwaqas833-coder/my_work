<?php
/**
 * KUSOMA PEKEE. Huthibitisha safu ya usalama wa kuandika (router_safety.php)
 * na snapshot ya PPPoE dhidi ya router HALISI. Haiandiki chochote kwenye
 * router wala kwenye database.
 *
 * LENGO: kujua kama lango la kuandika (pppWriteAllowed) lingekubali. Lango
 * linahitaji snapshot mbili zinazofanana; kama hazifanani, hakuna andiko
 * linalofanyika kabisa - ndiyo tabia inayotakiwa, lakini inamaanisha
 * hakuna PPPoE pia. Hapa tunapima hiyo kabla ya mteja wa kwanza.
 *
 * Amri zote zinapita kwenye rtrRead() - whitelist ileile ya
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
require_once '/var/www/tech5g/app/router_safety.php';
require_once '/var/www/tech5g/app/ppp_helper.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
t5WekaSaaZaMysql($conn);   // saa za Tanzania kwa cron pia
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
    foreach (RTR_READ_ONLY_COMMANDS as $amri) {
        $t0 = microtime(true);
        $out = rtrRead($API, $amri);
        $ms  = round((microtime(true) - $t0) * 1000);
        $matokeo[$amri] = $out === null ? 'NULL' : count($out) . " safu ({$ms}ms)";
    }
    foreach ($matokeo as $a => $m) printf("    %-44s %s%s", $a, $m, PHP_EOL);

    // 2. Toleo la RouterOS (swali la wazi #3)
    $res = rtrRead($API, '/system/resource/print');
    $toleo = $res[0]['version'] ?? '(haijulikani)';
    $board = $res[0]['board-name'] ?? '?';
    printf("  TOLEO: %s   board: %s%s", $toleo, $board, PHP_EOL);

    // 3. Kuzuiwa kwa amri isiyo kwenye whitelist
    $kataa = rtrRead($API, '/ip/firewall/filter/print');
    $kataa2 = rtrRead($API, '/system/reboot');
    printf("  whitelist inakataa: firewall=%s reboot=%s%s",
           $kataa === null ? 'NDIYO' : 'HAPANA(!!)',
           $kataa2 === null ? 'NDIYO' : 'HAPANA(!!)', PHP_EOL);

    // 4. /export - inathibitisha tu kwamba HAIFANYI KAZI kupitia API
    $ex = $API->comm('/export');
    printf("  /export kupitia API: %s%s",
        (is_array($ex) && count($ex) === 0) ? 'tupu (kama inavyotarajiwa)'
            : ('umbo lisilotarajiwa: ' . gettype($ex) . ' ' . (is_array($ex) ? count($ex) : '')),
        PHP_EOL);

    // 5. rtrConfigSnapshot() - NJIA HALISI ya backup, lango la andiko
    $t0 = microtime(true);
    $s1 = rtrConfigSnapshot($API);
    $ms = round((microtime(true) - $t0) * 1000);
    if ($s1 === null) {
        echo "  SNAPSHOT IMESHINDIKANA (null)" . PHP_EOL;
        $mistari = 0; $thabiti = false;
    } else {
        $mistari = substr_count($s1, "\n") + 1;
        printf("  snapshot: mistari=%d baiti=%d (%dms)%s", $mistari, strlen($s1), $ms, PHP_EOL);
        $kwa_sehemu = [];
        foreach (explode("\n", $s1) as $m2) {
            $sk = strtok($m2, ' ');
            $kwa_sehemu[$sk] = ($kwa_sehemu[$sk] ?? 0) + 1;
        }
        $vip = [];
        foreach ($kwa_sehemu as $k => $v) $vip[] = basename(dirname($k)) . "=$v";
        echo "    sehemu: " . implode(' ', $vip) . PHP_EOL;

        $mbaya = [];
        foreach (['rx-byte=', 'tx-byte=', 'fp-rx-byte=', 'uptime='] as $k)
            if (str_contains($s1, $k)) $mbaya[] = $k;
        printf("    kaunta zimeondolewa: %s%s",
               $mbaya ? ('HAPANA - ' . implode(' ', $mbaya)) : 'ndiyo', PHP_EOL);

        // MTIHANI MKUU: je, lango lingebaki wazi?
        sleep(3);
        $s2 = rtrConfigSnapshot($API);
        $d  = ($s2 === null) ? null : rtrConfigDiff($s1, $s2);
        $thabiti = ($d !== null && $d['imebadilika'] === false);
        printf("    snapshot mbili (sek 3): %s%s",
               $thabiti ? 'ZINAFANANA - lango liko salama'
                        : 'ZINATOFAUTIANA (!! lango lingefungwa milele)', PHP_EOL);
    }

    // 6. Snapshot ya PPPoE - HII ndiyo lango halisi la mteja wa kwanza
    $p1 = pppConfigSnapshot($API);
    if ($p1 === null) {
        echo "  SNAPSHOT YA PPPoE IMESHINDIKANA (null)" . PHP_EOL;
        $ppp_thabiti = false; $ppp_mistari = 0;
    } else {
        $ppp_mistari = substr_count($p1, "\n") + 1;
        $maelezo = [];
        foreach (['/ppp/profile/' => 'profile', '/ppp/secret/' => 'secret'] as $pre => $jina)
            $maelezo[] = $jina . '=' . substr_count($p1, $pre);
        printf("  snapshot ya PPPoE: mistari=%d  %s%s",
               $ppp_mistari, implode(' ', $maelezo), PHP_EOL);

        // Nywila HAIPASWI kuwa kwenye backup hata mara moja
        printf("    nywila haimo: %s%s",
               str_contains($p1, 'password=') ? 'HAPANA (!! SIRI INAVUJA)' : 'ndiyo', PHP_EOL);

        sleep(3);
        $p2 = pppConfigSnapshot($API);
        $pd = ($p2 === null) ? null : rtrConfigDiff($p1, $p2);
        $ppp_thabiti = ($pd !== null && $pd['imebadilika'] === false);
        printf("    PPPoE snapshot mbili: %s%s",
               $ppp_thabiti ? 'ZINAFANANA - andiko la PPPoE linaruhusiwa'
                            : 'ZINATOFAUTIANA (!! PPPoE haitaandika)', PHP_EOL);
    }

    $muhtasari[$ip] = ['ok' => true, 'toleo' => $toleo, 'board' => $board,
                       'mistari' => $mistari, 'thabiti' => $thabiti,
                       'ppp_mistari' => $ppp_mistari ?? 0,
                       'ppp_thabiti' => $ppp_thabiti ?? false,
                       'label' => $r['router_label']];
    $API->disconnect();
}

echo PHP_EOL . str_repeat('=', 62) . PHP_EOL . "MUHTASARI" . PHP_EOL;
$matoleo = [];
foreach ($muhtasari as $ip => $m) {
    if (!$m['ok']) { printf("  %-13s IMESHINDIKANA%s", $ip, PHP_EOL); continue; }
    printf("  %-13s %-20s v%-9s snap=%-3d %-10s ppp=%-3d %s%s",
           $ip, $m['label'], $m['toleo'], $m['mistari'],
           $m['thabiti'] ? 'thabiti' : 'SI THABITI',
           $m['ppp_mistari'], $m['ppp_thabiti'] ? 'thabiti' : 'SI THABITI', PHP_EOL);
    $matoleo[explode('.', $m['toleo'])[0]] = ($matoleo[explode('.', $m['toleo'])[0]] ?? 0) + 1;
}
echo "  matoleo makuu: ";
foreach ($matoleo as $k => $v) echo "v$k=$v ";
echo PHP_EOL;
