<?php
/**
 * ptp_probe.php  —  PtP Phase 1 (KUSOMA PEKEE)
 * ---------------------------------------------------------------------
 * Inaitwa kwa fetch() kutoka ptp_topology.php. Inaunganisha na endpoint
 * MOJA ya miundombinu na kurudisha hali yake halisi kama JSON.
 *
 * **HAKUNA ANDIKO KWENYE ROUTER.** Kila amri inapita kwenye
 * ptpRouterRead(), ambayo inakataa chochote kisichokuwa `/print`.
 *
 * Andiko LA PEKEE ni kwenye database yetu wenyewe: `routeros_version`
 * na `network_events`. Router yenyewe haiguswi hata kidogo.
 *
 * Kwa nini ni muhimu: hii ndiyo mara ya KWANZA mfumo huu unasoma kitu
 * kingine zaidi ya hotspot kwenye router. Ni msingi wa Phase 2
 * (ufuatiliaji wa link) - bila kuwa na uwezo wa kuona interfaces,
 * anwani na signal, hakuna kitu cha kufuatilia.
 * ---------------------------------------------------------------------
 */

session_start();
include 'login_signup.php';            // $conn
require_once 'config.php';             // mt_decrypt()
require_once 'routeros_api.class.php';
require_once 'error_logger.php';       // logSystemError()
require_once 'ptp_router_helper.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['status' => 'error', 'message' => 'Hujalogin. Tafadhali login kwanza.']);
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Njia si sahihi.']);
    exit();
}

$user_id     = (int) $_SESSION['user_id'];
$endpoint_id = (int) ($_POST['endpoint_id'] ?? 0);

if ($endpoint_id <= 0) {
    echo json_encode(['status' => 'error', 'message' => 'Endpoint haijabainishwa.']);
    exit();
}

// Umiliki KABLA ya kugusa mtandao.
if (!ptpOwns('router_endpoints', $endpoint_id, $user_id, $conn)) {
    echo json_encode(['status' => 'error', 'message' => 'Endpoint hiyo haipo au si yako. 🚫']);
    exit();
}

$API = ptpEndpointConnection($endpoint_id, $user_id, $conn);

if (!$API) {
    // Kushindwa kufikia router SI kosa la mfumo - site ya mbali inaweza
    // kuwa imezimika, au link ya PtP imeanguka. Ndiyo habari muhimu.
    ptpLogEvent($conn, $user_id, 'probe_failed',
        "Endpoint #$endpoint_id haijafikiwa.", null, null, 'warning');
    echo json_encode([
        'status'  => 'unreachable',
        'message' => 'Router haijafikiwa. Angalia kuwa link ya PtP iko juu, '
                   . 'anwani ya kusimamia ni sahihi, na API (8728) imewashwa.'
    ]);
    exit();
}

// ── KUSOMA PEKEE ──
$identity   = ptpRouterRead($API, '/system/identity/print')                        ?? [];
$resource   = ptpRouterRead($API, '/system/resource/print')                        ?? [];
$interfaces = ptpRouterRead($API, '/interface/print')                              ?? [];
$addresses  = ptpRouterRead($API, '/ip/address/print')                             ?? [];
$routes     = ptpRouterRead($API, '/ip/route/print')                               ?? [];
$wireless   = ptpRouterRead($API, '/interface/wireless/registration-table/print')  ?? [];

$API->disconnect();

// Toa sehemu MUHIMU pekee - usirudishe kila field ya RouterOS kwa browser.
$iface_out = [];
foreach ($interfaces as $i) {
    $iface_out[] = [
        'jina'    => $i['name']    ?? '?',
        'aina'    => $i['type']    ?? '?',
        'running' => (($i['running'] ?? 'false') === 'true'),
        'disabled'=> (($i['disabled'] ?? 'false') === 'true'),
        'rx'      => $i['rx-byte'] ?? null,
        'tx'      => $i['tx-byte'] ?? null,
    ];
}

$addr_out = [];
foreach ($addresses as $a) {
    $addr_out[] = [
        'anwani'    => $a['address']   ?? '?',
        'interface' => $a['interface'] ?? '?',
        'dynamic'   => (($a['dynamic'] ?? 'false') === 'true'),
    ];
}

// Route za static pekee - jedwali kamili la route linaweza kuwa kubwa
// na si la maana kwa topology.
$route_out = [];
foreach ($routes as $r) {
    if (($r['dynamic'] ?? 'false') === 'true') continue;
    $route_out[] = [
        'lengo'   => $r['dst-address'] ?? '?',
        'gateway' => $r['gateway']     ?? '',
        'distance'=> $r['distance']    ?? '',
        'active'  => (($r['active'] ?? 'false') === 'true'),
    ];
}

// Signal ya wireless: hii ndiyo afya ya link ya PtP.
$wl_out = [];
foreach ($wireless as $w) {
    $wl_out[] = [
        'mac'       => $w['mac-address']      ?? '?',
        'interface' => $w['interface']        ?? '?',
        'signal'    => $w['signal-strength']  ?? '',
        'tx_ccq'    => $w['tx-ccq']           ?? '',
        'muda'      => $w['uptime']           ?? '',
        'distance'  => $w['distance']         ?? '',
    ];
}

$version = $resource[0]['version'] ?? null;
$board   = $resource[0]['board-name'] ?? null;

// Andiko kwenye DATABASE YETU (siyo router): hifadhi toleo
// lililoonekana, ili kurasa zisihitaji kupiga router kila mara.
if ($version) {
    $u = $conn->prepare("UPDATE router_endpoints SET routeros_version = ?
                          WHERE id = ? AND user_id = ?");
    if ($u) {
        $u->bind_param("sii", $version, $endpoint_id, $user_id);
        $u->execute();
        $u->close();
    }
}

ptpLogEvent($conn, $user_id, 'probe_ok',
    "Endpoint #$endpoint_id imesomwa: interfaces " . count($iface_out)
    . ", anwani " . count($addr_out) . ", wireless " . count($wl_out) . '.');

echo json_encode([
    'status'     => 'success',
    'identity'   => $identity[0]['name'] ?? '',
    'version'    => $version,
    'board'      => $board,
    'uptime'     => $resource[0]['uptime'] ?? '',
    'cpu_load'   => $resource[0]['cpu-load'] ?? '',
    'interfaces' => $iface_out,
    'anwani'     => $addr_out,
    'routes'     => $route_out,
    'wireless'   => $wl_out,
], JSON_UNESCAPED_UNICODE);
