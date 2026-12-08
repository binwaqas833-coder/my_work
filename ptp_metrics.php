<?php
/**
 * ptp_metrics.php — Hatua ya 2 (KUSOMA PEKEE)
 * ---------------------------------------------------------------------
 * Inatoa kumbukumbu za afya ya link MOJA kama JSON, kwa chati za
 * ptp_topology.php. Haigusi router hata kidogo - inasoma `link_metrics`
 * iliyoandikwa na ptp_link_poller.php.
 *
 * Umiliki unathibitishwa KWANZA: reseller haweza kuona kumbukumbu za
 * link ya reseller mwingine kwa kubadilisha link_id.
 * ---------------------------------------------------------------------
 */

session_start();
include 'login_signup.php';            // $conn
require_once 'config.php';
require_once 'ptp_router_helper.php';  // ptpOwns()

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Hujalogin.']);
    exit();
}

$user_id = (int) $_SESSION['user_id'];
$link_id = (int) ($_GET['link_id'] ?? 0);
$saa     = (int) ($_GET['saa'] ?? 24);
$saa     = max(1, min(168, $saa));     // saa 1 hadi siku 7

if ($link_id <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Link haijabainishwa.']);
    exit();
}
if (!ptpOwns('ptp_links', $link_id, $user_id, $conn)) {
    echo json_encode(['status' => 'error', 'message' => 'Link hiyo haipo au si yako.']);
    exit();
}

$st = $conn->prepare(
    "SELECT bucket_start, tx_mbps, rx_mbps, signal_dbm, ccq, latency_ms, loss_pct
       FROM link_metrics
      WHERE link_id = ? AND bucket_start >= (NOW() - INTERVAL ? HOUR)
      ORDER BY bucket_start ASC"
);
$st->bind_param("ii", $link_id, $saa);
$st->execute();
$rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
$st->close();

// Hali ya link yenyewe, kwa kichwa cha chati.
$l = $conn->prepare("SELECT jina, status, link_type, expected_mbps, last_state_at
                       FROM ptp_links WHERE id = ? AND user_id = ? LIMIT 1");
$l->bind_param("ii", $link_id, $user_id);
$l->execute();
$link = $l->get_result()->fetch_assoc();
$l->close();

$muda = []; $signal = []; $ccq = []; $tx = []; $rx = []; $lat = []; $loss = [];
foreach ($rows as $r) {
    $muda[]   = $r['bucket_start'];
    $signal[] = $r['signal_dbm'] === null ? null : (int) $r['signal_dbm'];
    $ccq[]    = $r['ccq']        === null ? null : (int) $r['ccq'];
    $tx[]     = $r['tx_mbps']    === null ? null : (float) $r['tx_mbps'];
    $rx[]     = $r['rx_mbps']    === null ? null : (float) $r['rx_mbps'];
    $lat[]    = $r['latency_ms'] === null ? null : (float) $r['latency_ms'];
    $loss[]   = $r['loss_pct']   === null ? null : (float) $r['loss_pct'];
}

// Muhtasari wa kipindi - namba moja kwa kila kipimo, ya kuonyesha
// kando ya chati (siyo namba kwenye kila nukta).
$wastani = function (array $v) {
    $v = array_values(array_filter($v, fn($x) => $x !== null));
    return $v ? round(array_sum($v) / count($v), 2) : null;
};

echo json_encode([
    'status'   => 'success',
    'link'     => [
        'jina'          => $link['jina']          ?? '',
        'hali'          => $link['status']        ?? 'unknown',
        'aina'          => $link['link_type']     ?? '',
        'expected_mbps' => $link['expected_mbps'] !== null ? (int) $link['expected_mbps'] : null,
        'last_state_at' => $link['last_state_at'] ?? null,
    ],
    'saa'      => $saa,
    'idadi'    => count($rows),
    'muda'     => $muda,
    'mfululizo' => [
        'signal'  => ['jina' => 'Signal',   'kipimo' => 'dBm',  'data' => $signal,
                      'wastani' => $wastani($signal)],
        'ccq'     => ['jina' => 'CCQ',      'kipimo' => '%',    'data' => $ccq,
                      'wastani' => $wastani($ccq)],
        'tx'      => ['jina' => 'Kutuma',   'kipimo' => 'Mbps', 'data' => $tx,
                      'wastani' => $wastani($tx)],
        'rx'      => ['jina' => 'Kupokea',  'kipimo' => 'Mbps', 'data' => $rx,
                      'wastani' => $wastani($rx)],
        'latency' => ['jina' => 'Latency',  'kipimo' => 'ms',   'data' => $lat,
                      'wastani' => $wastani($lat)],
        'loss'    => ['jina' => 'Upotevu',  'kipimo' => '%',    'data' => $loss,
                      'wastani' => $wastani($loss)],
    ],
], JSON_UNESCAPED_UNICODE);
