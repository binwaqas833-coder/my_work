<?php
/**
 * ptp_topology.php  —  PtP Phase 1
 * =====================================================================
 * Ukurasa wa miundombinu ya Point-to-Point: sites, endpoints za
 * miundombinu, node za topology, na link za PtP.
 *
 * **PHASE 1 HAIANDIKI KWENYE ROUTER HATA MARA MOJA.** Andiko lote ni
 * kwenye database yetu. Kitufe cha "Soma" kinasoma router (interfaces,
 * anwani, signal) kupitia ptp_probe.php - `/print` pekee.
 *
 * MALIPO: endpoints hizi zinakaa kwenye `router_endpoints`, SIYO
 * `mikrotik_configs`. countUserRouters() inahesabu mikrotik_configs
 * pekee, hivyo miundombinu ya PtP HAIWEZI kuingia kwenye max_routers
 * wala kurasa za mapato. Hii ni kwa muundo, siyo kwa bahati.
 *
 * MULTI-RESELLER: kila query ina user_id. Kila kitendo kinathibitisha
 * umiliki KABLA ya kubadilisha chochote.
 * =====================================================================
 */

session_start();
include 'auth_check.php';
include 'login_signup.php';            // $conn, mt_encrypt(), mt_decrypt()
require_once 'config.php';
require_once 'routeros_api.class.php';
require_once 'error_logger.php';
require_once 'ptp_router_helper.php';

$user_id  = (int) $_SESSION['user_id'];
$is_admin = (($_SESSION['role'] ?? '') === 'admin');
$toast    = null;

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* =====================================================================
 * MAOMBI (POST)
 * ===================================================================*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $toast = ['type' => 'error', 'msg' => 'Kipindi chako kimepita. Jaribu tena. 🔄'];
    } else {
        $kitendo = $_POST['kitendo'] ?? '';

        // MUHIMU: mradi huu unaendesha mysqli kwa MYSQLI_REPORT_STRICT
        // (default ya PHP 8.1+), hivyo execute() HUTUPA mysqli_sql_exception
        // badala ya kurudisha false. Bila try/catch hii, kuvunja constraint
        // yoyote - mfano site moja kupewa node mbili - kunauwa ukurasa wote
        // na mtumiaji anaona ukurasa MTUPU, siyo ujumbe. `if ($s->execute())`
        // pekee HAITOSHI kwenye mradi huu.
        try {

        /* ── SITES ── */
        if ($kitendo === 'site_add' || $kitendo === 'site_edit') {
            $site_id = (int) ($_POST['site_id'] ?? 0);
            $jina    = trim($_POST['jina'] ?? '');
            $eneo    = trim($_POST['eneo'] ?? '');
            $status  = in_array($_POST['status'] ?? '', ['active','planned','suspended'], true)
                     ? $_POST['status'] : 'planned';
            $lat     = ($_POST['latitudo']  ?? '') === '' ? null : (float) $_POST['latitudo'];
            $lon     = ($_POST['longitudo'] ?? '') === '' ? null : (float) $_POST['longitudo'];

            if ($jina === '') {
                $toast = ['type' => 'error', 'msg' => 'Jina la site linahitajika. ⚠️'];
            } elseif ($kitendo === 'site_edit' && !ptpOwns('sites', $site_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Site hiyo haipo au si yako. 🚫'];
            } else {
                if ($kitendo === 'site_add') {
                    $s = $conn->prepare("INSERT INTO sites (user_id, jina, eneo, latitudo, longitudo, status)
                                         VALUES (?,?,?,?,?,?)");
                    $s->bind_param("issdds", $user_id, $jina, $eneo, $lat, $lon, $status);
                } else {
                    $s = $conn->prepare("UPDATE sites SET jina=?, eneo=?, latitudo=?, longitudo=?, status=?
                                          WHERE id=? AND user_id=?");
                    $s->bind_param("ssddsii", $jina, $eneo, $lat, $lon, $status, $site_id, $user_id);
                }
                if ($s->execute()) {
                    $toast = ['type' => 'success', 'msg' => 'Site imehifadhiwa. ✅'];
                    ptpLogEvent($conn, $user_id, 'site_saved', "Site \"$jina\" imehifadhiwa.");
                } else {
                    $toast = ['type' => 'error', 'msg' => 'Imeshindikana kuhifadhi site. ❌'];
                }
                $s->close();
            }
        }

        elseif ($kitendo === 'site_delete') {
            $site_id = (int) ($_POST['site_id'] ?? 0);
            if (!ptpOwns('sites', $site_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Site hiyo haipo au si yako. 🚫'];
            } else {
                // network_nodes ina ON DELETE CASCADE kwenye site_id, hivyo
                // kufuta site kunafuta node yake na link zake. Onya kwanza.
                $d = $conn->prepare("DELETE FROM sites WHERE id=? AND user_id=?");
                $d->bind_param("ii", $site_id, $user_id);
                $d->execute();
                $n = $d->affected_rows;      // KABLA ya close() - PHP 8
                $d->close();
                $toast = $n > 0
                    ? ['type' => 'success', 'msg' => 'Site imefutwa pamoja na node na link zake. 🗑️']
                    : ['type' => 'error',   'msg' => 'Hakuna site iliyofutwa. ❌'];
            }
        }

        /* ── ENDPOINTS (routers za miundombinu) ── */
        elseif ($kitendo === 'ep_add' || $kitendo === 'ep_edit') {
            $ep_id    = (int) ($_POST['ep_id'] ?? 0);
            $jina     = trim($_POST['jina'] ?? '');
            $site_id  = (int) ($_POST['site_id'] ?? 0) ?: null;
            $mgmt_ip  = trim($_POST['mgmt_ip'] ?? '');
            $api_port = (int) ($_POST['api_port'] ?? 8728) ?: 8728;
            $api_user = trim($_POST['api_user'] ?? '');
            $api_pass = (string) ($_POST['api_pass'] ?? '');

            $site_ok = ($site_id === null) || ptpOwns('sites', $site_id, $user_id, $conn);

            if ($jina === '') {
                $toast = ['type' => 'error', 'msg' => 'Jina la endpoint linahitajika. ⚠️'];
            } elseif (!$site_ok) {
                $toast = ['type' => 'error', 'msg' => 'Site uliyochagua si yako. 🚫'];
            } elseif ($kitendo === 'ep_edit' && !ptpOwns('router_endpoints', $ep_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Endpoint hiyo haipo au si yako. 🚫'];
            } else {
                if ($kitendo === 'ep_add') {
                    // is_infrastructure = 1 kila wakati hapa. Ukurasa huu
                    // HAUTENGENEZI router zinazolipiwa - hizo ni my_mikrotiks.php.
                    $enc = $api_pass === '' ? null : mt_encrypt($api_pass);
                    $s = $conn->prepare(
                        "INSERT INTO router_endpoints
                            (user_id, site_id, jina, mgmt_ip, api_port, api_user, api_pass, is_infrastructure)
                         VALUES (?,?,?,?,?,?,?,1)");
                    $s->bind_param("iississ", $user_id, $site_id, $jina, $mgmt_ip, $api_port, $api_user, $enc);
                } else {
                    // Nywila tupu = IACHE ILIVYO (somo kutoka save_mikrotik.php:
                    // kuandika tupu kunaharibu credentials zilizokuwa sahihi).
                    if ($api_pass === '') {
                        $s = $conn->prepare(
                            "UPDATE router_endpoints
                                SET site_id=?, jina=?, mgmt_ip=?, api_port=?, api_user=?
                              WHERE id=? AND user_id=?");
                        $s->bind_param("issisii", $site_id, $jina, $mgmt_ip, $api_port, $api_user, $ep_id, $user_id);
                    } else {
                        $enc = mt_encrypt($api_pass);
                        $s = $conn->prepare(
                            "UPDATE router_endpoints
                                SET site_id=?, jina=?, mgmt_ip=?, api_port=?, api_user=?, api_pass=?
                              WHERE id=? AND user_id=?");
                        $s->bind_param("ississii", $site_id, $jina, $mgmt_ip, $api_port, $api_user, $enc, $ep_id, $user_id);
                    }
                }
                if ($s->execute()) {
                    $toast = ['type' => 'success', 'msg' => 'Endpoint imehifadhiwa (miundombinu - HAILIPIWI). ✅'];
                    ptpLogEvent($conn, $user_id, 'endpoint_saved', "Endpoint \"$jina\" imehifadhiwa.");
                } else {
                    $toast = ['type' => 'error', 'msg' => 'Imeshindikana kuhifadhi endpoint. ❌'];
                }
                $s->close();
            }
        }

        elseif ($kitendo === 'ep_delete') {
            $ep_id = (int) ($_POST['ep_id'] ?? 0);
            if (!ptpOwns('router_endpoints', $ep_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Endpoint hiyo haipo au si yako. 🚫'];
            } else {
                $d = $conn->prepare("DELETE FROM router_endpoints WHERE id=? AND user_id=?");
                $d->bind_param("ii", $ep_id, $user_id);
                $d->execute();
                $n = $d->affected_rows;
                $d->close();
                $toast = $n > 0
                    ? ['type' => 'success', 'msg' => 'Endpoint imefutwa. 🗑️']
                    : ['type' => 'error',   'msg' => 'Hakuna endpoint iliyofutwa. ❌'];
            }
        }

        /* ── NODES ── */
        elseif ($kitendo === 'node_add' || $kitendo === 'node_edit') {
            $node_id = (int) ($_POST['node_id'] ?? 0);
            $site_id = (int) ($_POST['site_id'] ?? 0);
            $ep_id   = (int) ($_POST['endpoint_id'] ?? 0) ?: null;
            $role    = in_array($_POST['node_role'] ?? '', ['hub','relay','edge'], true)
                     ? $_POST['node_role'] : 'edge';
            $peer    = (int) ($_POST['wg_peer_id'] ?? 0) ?: null;
            $via     = (int) ($_POST['reached_via_node_id'] ?? 0) ?: null;

            // Kanuni ya "tunnel moja kwa hub"
            $kosa = ptpValidateNodeRole($role, $peer, $via);

            if (!ptpOwns('sites', $site_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Site hiyo haipo au si yako. 🚫'];
            } elseif ($ep_id !== null && !ptpOwns('router_endpoints', $ep_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Endpoint hiyo si yako. 🚫'];
            } elseif ($via !== null && !ptpOwns('network_nodes', $via, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Node ya kufikia si yako. 🚫'];
            } elseif ($via !== null && $via === $node_id) {
                $toast = ['type' => 'error', 'msg' => 'Node haiwezi kufikiwa kupitia yenyewe. ⚠️'];
            } elseif ($kosa !== null) {
                $toast = ['type' => 'error', 'msg' => $kosa . ' ⚠️'];
            } elseif ($kitendo === 'node_edit' && !ptpOwns('network_nodes', $node_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Node hiyo haipo au si yako. 🚫'];
            } else {
                if ($kitendo === 'node_add') {
                    $s = $conn->prepare(
                        "INSERT INTO network_nodes
                            (user_id, site_id, endpoint_id, node_role, wg_peer_id, reached_via_node_id)
                         VALUES (?,?,?,?,?,?)");
                    $s->bind_param("iiisii", $user_id, $site_id, $ep_id, $role, $peer, $via);
                } else {
                    $s = $conn->prepare(
                        "UPDATE network_nodes
                            SET site_id=?, endpoint_id=?, node_role=?, wg_peer_id=?, reached_via_node_id=?
                          WHERE id=? AND user_id=?");
                    $s->bind_param("iisiiii", $site_id, $ep_id, $role, $peer, $via, $node_id, $user_id);
                }
                if ($s->execute()) {
                    $toast = ['type' => 'success', 'msg' => 'Node imehifadhiwa. ✅'];
                    ptpLogEvent($conn, $user_id, 'node_saved', "Node ya aina \"$role\" imehifadhiwa.");
                } else {
                    // uq_node_site: site moja = node moja
                    $toast = ['type' => 'error', 'msg' => 'Imeshindikana. Site hiyo inaweza kuwa tayari ina node. ❌'];
                }
                $s->close();
            }
        }

        elseif ($kitendo === 'node_delete') {
            $node_id = (int) ($_POST['node_id'] ?? 0);
            if (!ptpOwns('network_nodes', $node_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Node hiyo haipo au si yako. 🚫'];
            } else {
                $d = $conn->prepare("DELETE FROM network_nodes WHERE id=? AND user_id=?");
                $d->bind_param("ii", $node_id, $user_id);
                $d->execute();
                $n = $d->affected_rows;
                $d->close();
                $toast = $n > 0
                    ? ['type' => 'success', 'msg' => 'Node imefutwa pamoja na link zake. 🗑️']
                    : ['type' => 'error',   'msg' => 'Hakuna node iliyofutwa. ❌'];
            }
        }

        /* ── LINKS ── */
        elseif ($kitendo === 'link_add' || $kitendo === 'link_edit') {
            $link_id = (int) ($_POST['link_id'] ?? 0);
            $jina    = trim($_POST['jina'] ?? '');
            $a       = (int) ($_POST['a_node_id'] ?? 0);
            $b       = (int) ($_POST['b_node_id'] ?? 0);
            $aina    = in_array($_POST['link_type'] ?? '', ['wireless','ethernet','fiber'], true)
                     ? $_POST['link_type'] : 'wireless';
            $status  = in_array($_POST['status'] ?? '', ['up','down','degraded','planned','unknown'], true)
                     ? $_POST['status'] : 'planned';
            $freq    = ($_POST['frequency_mhz'] ?? '') === '' ? null : (int) $_POST['frequency_mhz'];
            $width   = ($_POST['channel_width'] ?? '') === '' ? null : (int) $_POST['channel_width'];
            $mbps    = ($_POST['expected_mbps'] ?? '') === '' ? null : (int) $_POST['expected_mbps'];
            $km      = ($_POST['distance_km']   ?? '') === '' ? null : (float) $_POST['distance_km'];

            if ($jina === '') {
                $toast = ['type' => 'error', 'msg' => 'Jina la link linahitajika. ⚠️'];
            } elseif ($a === $b) {
                $toast = ['type' => 'error', 'msg' => 'Link inahitaji node MBILI tofauti. ⚠️'];
            } elseif (!ptpOwns('network_nodes', $a, $user_id, $conn) ||
                      !ptpOwns('network_nodes', $b, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Node za link hazipo au si zako. 🚫'];
            } elseif ($kitendo === 'link_edit' && !ptpOwns('ptp_links', $link_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Link hiyo haipo au si yako. 🚫'];
            } else {
                if ($kitendo === 'link_add') {
                    $s = $conn->prepare(
                        "INSERT INTO ptp_links
                            (user_id, jina, a_node_id, b_node_id, link_type,
                             frequency_mhz, channel_width, expected_mbps, distance_km, status)
                         VALUES (?,?,?,?,?,?,?,?,?,?)");
                    $s->bind_param("isiisiiids", $user_id, $jina, $a, $b, $aina,
                                   $freq, $width, $mbps, $km, $status);
                } else {
                    $s = $conn->prepare(
                        "UPDATE ptp_links
                            SET jina=?, a_node_id=?, b_node_id=?, link_type=?,
                                frequency_mhz=?, channel_width=?, expected_mbps=?,
                                distance_km=?, status=?
                          WHERE id=? AND user_id=?");
                    $s->bind_param("siisiiidsii", $jina, $a, $b, $aina,
                                   $freq, $width, $mbps, $km, $status, $link_id, $user_id);
                }
                if ($s->execute()) {
                    $toast = ['type' => 'success', 'msg' => 'Link imehifadhiwa. ✅'];
                    ptpLogEvent($conn, $user_id, 'link_saved', "Link \"$jina\" imehifadhiwa.", null,
                                $kitendo === 'link_edit' ? $link_id : null);
                } else {
                    $toast = ['type' => 'error', 'msg' => 'Imeshindikana kuhifadhi link. ❌'];
                }
                $s->close();
            }
        }

        elseif ($kitendo === 'link_delete') {
            $link_id = (int) ($_POST['link_id'] ?? 0);
            if (!ptpOwns('ptp_links', $link_id, $user_id, $conn)) {
                $toast = ['type' => 'error', 'msg' => 'Link hiyo haipo au si yako. 🚫'];
            } else {
                $d = $conn->prepare("DELETE FROM ptp_links WHERE id=? AND user_id=?");
                $d->bind_param("ii", $link_id, $user_id);
                $d->execute();
                $n = $d->affected_rows;
                $d->close();
                $toast = $n > 0
                    ? ['type' => 'success', 'msg' => 'Link imefutwa. 🗑️']
                    : ['type' => 'error',   'msg' => 'Hakuna link iliyofutwa. ❌'];
            }
        }

        } catch (mysqli_sql_exception $e) {
            $toast = ['type' => 'error', 'msg' => ptpDbErrorMsg($e)];
            if (function_exists('logSystemError')) {
                logSystemError($conn, 'ptp_topology.php', $e->getMessage(),
                    ['user_id' => $user_id, 'kitendo' => $kitendo]);
            }
        }
    }
}

/* =====================================================================
 * KUSOMA HALI YA SASA
 * ===================================================================*/
$sites     = ptpGetSites($user_id, $conn);
$endpoints = ptpGetEndpoints($user_id, $conn);
$nodes     = ptpGetNodes($user_id, $conn);
$links     = ptpGetLinks($user_id, $conn);
$peers     = ptpGetAvailablePeers($user_id, 0, $conn);
$matukio   = ptpRecentEvents($user_id, $conn, 12);
$idadi_mi  = ptpCountInfrastructure($user_id, $conn);
$hubs      = array_values(array_filter($nodes, fn($n) => $n['node_role'] === 'hub'));

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Mtandao wa PtP · Tech 5G Wi-Fi</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="icon" type="image/png" sizes="32x32" href="favicon-32.png">
<link rel="icon" type="image/png" sizes="16x16" href="favicon-16.png">
<link rel="apple-touch-icon" sizes="192x192" href="favicon-192.png">
<link rel="preload" as="image" href="beach5.jpg">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Space+Mono:wght@400;700&family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
    :root{
        --surface: rgba(255,255,255,0.18);
        --surface2: rgba(255,255,255,0.10);
        --border: rgba(255,255,255,0.35);
        --border2: rgba(255,255,255,0.20);
        --accent: #07f793;
        --accent2: #3fc7fd;
        --accent3: #ff6b35;
        --text: #fff;
        --text-dim: rgba(255,255,255,0.65);
        --text-muted: rgba(255,255,255,0.40);
        --red: #ff3d57;
        --radius: 14px;
        --blur: blur(18px);
    }
    *{box-sizing:border-box;margin:0;padding:0;}
    body{
        font-family:'DM Sans',sans-serif;
        background-color:#0d1b17;
        background-image:linear-gradient(rgba(0,0,0,0.55),rgba(0,0,0,0.55)),url(beach5.jpg);
        background-size:cover;background-position:center;background-attachment:fixed;
        color:var(--text);min-height:100vh;padding:22px 16px 60px;
    }
    .wrap{max-width:1180px;margin:0 auto;}
    a{color:var(--accent2);text-decoration:none;}
    h1{font-family:'Syne',sans-serif;font-size:1.7rem;font-weight:800;letter-spacing:-.5px;}
    h2{font-family:'Syne',sans-serif;font-size:1.12rem;font-weight:700;margin-bottom:12px;}
    .top{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:6px;}
    .back{font-size:.9rem;color:var(--text-dim);}
    .sub{color:var(--text-dim);font-size:.9rem;margin-bottom:20px;max-width:760px;line-height:1.55;}

    .card{background:var(--surface2);backdrop-filter:var(--blur);border:1px solid var(--border2);
          border-radius:var(--radius);padding:18px;margin-bottom:18px;}
    .ro{display:inline-flex;align-items:center;gap:7px;background:rgba(7,247,147,.12);
        border:1px solid rgba(7,247,147,.45);color:var(--accent);border-radius:999px;
        padding:5px 13px;font-size:.78rem;font-weight:600;}
    .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:18px;}
    .stat{background:var(--surface2);border:1px solid var(--border2);border-radius:var(--radius);padding:14px;}
    .stat b{display:block;font-family:'Syne',sans-serif;font-size:1.6rem;line-height:1.1;}
    .stat span{color:var(--text-muted);font-size:.78rem;text-transform:uppercase;letter-spacing:.6px;}

    table{width:100%;border-collapse:collapse;font-size:.88rem;}
    th{text-align:left;color:var(--text-muted);font-size:.72rem;text-transform:uppercase;
       letter-spacing:.7px;padding:8px 9px;border-bottom:1px solid var(--border2);white-space:nowrap;}
    td{padding:9px;border-bottom:1px solid rgba(255,255,255,.07);vertical-align:middle;}
    tr:last-child td{border-bottom:none;}
    .mono{font-family:'Space Mono',monospace;font-size:.84rem;}
    .empty{color:var(--text-muted);font-style:italic;padding:14px 2px;font-size:.88rem;}

    .pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.72rem;font-weight:700;}
    .p-hub{background:rgba(7,247,147,.16);color:var(--accent);border:1px solid rgba(7,247,147,.4);}
    .p-relay{background:rgba(63,199,253,.16);color:var(--accent2);border:1px solid rgba(63,199,253,.4);}
    .p-edge{background:rgba(255,255,255,.1);color:var(--text-dim);border:1px solid var(--border2);}
    .p-up{background:rgba(7,247,147,.16);color:var(--accent);}
    .p-down{background:rgba(255,61,87,.18);color:var(--red);}
    .p-planned{background:rgba(255,255,255,.1);color:var(--text-muted);}
    .p-degraded{background:rgba(255,107,53,.18);color:var(--accent3);}

    label{display:block;font-size:.76rem;color:var(--text-dim);margin-bottom:4px;}
    input,select{width:100%;padding:9px 11px;border-radius:10px;border:1px solid var(--border2);
                 background:rgba(0,0,0,.28);color:var(--text);font-family:inherit;font-size:.88rem;}
    input:focus,select:focus{outline:none;border-color:var(--accent);}
    .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:11px;margin-bottom:12px;}
    .btn{display:inline-flex;align-items:center;gap:7px;padding:9px 16px;border-radius:10px;
         border:1px solid var(--accent);background:rgba(7,247,147,.15);color:var(--accent);
         font-weight:600;font-size:.86rem;cursor:pointer;font-family:inherit;}
    .btn:hover{background:rgba(7,247,147,.26);}
    .btn-sm{padding:5px 10px;font-size:.78rem;border-radius:8px;}
    .btn-ghost{border-color:var(--border2);background:rgba(255,255,255,.07);color:var(--text-dim);}
    .btn-red{border-color:rgba(255,61,87,.5);background:rgba(255,61,87,.12);color:var(--red);}
    details{margin-top:14px;}
    details>summary{cursor:pointer;color:var(--accent2);font-size:.88rem;font-weight:600;
                    padding:8px 0;list-style:none;}
    details>summary::-webkit-details-marker{display:none;}
    details>summary::before{content:"＋ ";font-weight:700;}
    details[open]>summary::before{content:"− ";}

    .note{background:rgba(63,199,253,.08);border-left:3px solid var(--accent2);
          border-radius:8px;padding:11px 13px;font-size:.84rem;color:var(--text-dim);
          line-height:1.5;margin-top:12px;}
    .warn{background:rgba(255,107,53,.09);border-left:3px solid var(--accent3);
          border-radius:8px;padding:11px 13px;font-size:.84rem;color:var(--text-dim);
          line-height:1.5;margin-top:12px;}

    #toast{position:fixed;top:18px;right:18px;z-index:99;padding:13px 18px;border-radius:12px;
           font-size:.9rem;font-weight:600;backdrop-filter:var(--blur);max-width:360px;
           border:1px solid var(--border);animation:slide .3s ease;}
    #toast.success{background:rgba(7,247,147,.2);border-color:rgba(7,247,147,.6);}
    #toast.error{background:rgba(255,61,87,.22);border-color:rgba(255,61,87,.6);}
    @keyframes slide{from{opacity:0;transform:translateX(26px);}to{opacity:1;transform:none;}}

    .probe{margin-top:10px;padding:12px;border-radius:10px;background:rgba(0,0,0,.3);
           border:1px solid var(--border2);font-size:.83rem;display:none;}
    .probe table{font-size:.8rem;}
    .probe h4{font-family:'Syne',sans-serif;font-size:.84rem;margin:10px 0 5px;color:var(--accent2);}
    .ok{color:var(--accent);}.no{color:var(--red);}
    @media(max-width:700px){
        .tscroll{overflow-x:auto;}
        body{padding:16px 10px 50px;}
    }
</style>
</head>
<body>
<?php if ($toast): ?>
<div id="toast" class="<?= h($toast['type']) ?>"><?= h($toast['msg']) ?></div>
<script>setTimeout(()=>{const t=document.getElementById('toast');if(t)t.remove();},5200);</script>
<?php endif; ?>

<div class="wrap">

  <div class="top">
    <h1><i class="fa-solid fa-tower-broadcast"></i> Mtandao wa PtP</h1>
    <a class="back" href="user_dashboard.php"><i class="fa-solid fa-arrow-left"></i> Rudi Dashboard</a>
  </div>

  <p class="sub">
    Sehemu hii ni ya <strong>miundombinu</strong>: site zako, router zinazoziunganisha,
    na link za Point-to-Point kati yao. Hazihesabiwi kwenye kikomo cha routers cha
    mpango wako, na hazionekani kwenye mapato - ni vifaa vya kuunganisha, siyo
    vya kuuza vocha.
  </p>

  <div class="card" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <span class="ro"><i class="fa-solid fa-lock"></i> Hatua ya 1 — KUSOMA PEKEE</span>
    <span style="color:var(--text-muted);font-size:.83rem;max-width:720px;">
      Mfumo <strong>hauandiki</strong> chochote kwenye router katika hatua hii. Kitufe cha
      <em>Soma</em> kinaleta hali halisi (interfaces, anwani, signal) bila kubadilisha kitu.
      Kuandika kutaruhusiwa tu baada ya backup na rollback kuwepo.
    </span>
  </div>

  <div class="stats">
    <div class="stat"><b><?= count($sites) ?></b><span>Sites</span></div>
    <div class="stat"><b><?= count($hubs) ?></b><span>Hubs</span></div>
    <div class="stat"><b><?= count($nodes) ?></b><span>Nodes</span></div>
    <div class="stat"><b><?= count($links) ?></b><span>Link za PtP</span></div>
    <div class="stat"><b><?= $idadi_mi ?></b><span>Endpoints (hailipiwi)</span></div>
  </div>

  <!-- ══════════ SITES ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-location-dot"></i> Sites</h2>
    <?php if (!$sites): ?>
      <p class="empty">Hakuna site bado. Anza kwa kuongeza site ya kwanza - mara nyingi ndipo
         internet yako kuu inaingia (hub).</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Jina</th><th>Eneo</th><th>Hali</th><th>Node</th><th></th></tr>
      <?php foreach ($sites as $s): ?>
      <tr>
        <td><strong><?= h($s['jina']) ?></strong></td>
        <td style="color:var(--text-dim)"><?= h($s['eneo'] ?: '—') ?></td>
        <td><span class="pill p-<?= $s['status']==='active'?'up':($s['status']==='suspended'?'down':'planned') ?>"><?= h($s['status']) ?></span></td>
        <td><?= $s['ina_node'] ? '<span class="ok">✓</span>' : '<span style="color:var(--text-muted)">—</span>' ?></td>
        <td style="text-align:right;white-space:nowrap;">
          <details style="display:inline-block;margin:0;">
            <summary style="padding:0;">Hariri</summary>
            <form method="POST" style="margin-top:9px;text-align:left;min-width:260px;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="site_edit">
              <input type="hidden" name="site_id" value="<?= (int)$s['id'] ?>">
              <div class="grid">
                <div><label>Jina</label><input name="jina" value="<?= h($s['jina']) ?>" required></div>
                <div><label>Eneo</label><input name="eneo" value="<?= h($s['eneo']) ?>"></div>
                <div><label>Hali</label><select name="status">
                  <?php foreach (['planned','active','suspended'] as $st): ?>
                    <option value="<?= $st ?>" <?= $s['status']===$st?'selected':'' ?>><?= $st ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Latitudo</label><input name="latitudo" value="<?= h($s['latitudo']) ?>" placeholder="-6.1659"></div>
                <div><label>Longitudo</label><input name="longitudo" value="<?= h($s['longitudo']) ?>" placeholder="39.1979"></div>
              </div>
              <button class="btn btn-sm" type="submit">Hifadhi</button>
            </form>
            <form method="POST" style="margin-top:8px;text-align:left;"
                  onsubmit="return confirm('Kufuta site hii kutafuta pia node yake na link zake zote. Endelea?');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="site_delete">
              <input type="hidden" name="site_id" value="<?= (int)$s['id'] ?>">
              <button class="btn btn-sm btn-red" type="submit"><i class="fa-solid fa-trash"></i> Futa site</button>
            </form>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <details>
      <summary>Ongeza site</summary>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="site_add">
        <div class="grid">
          <div><label>Jina *</label><input name="jina" required placeholder="Kituo Kikuu"></div>
          <div><label>Eneo</label><input name="eneo" placeholder="Mjini, Zanzibar"></div>
          <div><label>Hali</label><select name="status">
            <option value="planned">planned</option><option value="active">active</option>
            <option value="suspended">suspended</option></select></div>
          <div><label>Latitudo</label><input name="latitudo" placeholder="-6.1659"></div>
          <div><label>Longitudo</label><input name="longitudo" placeholder="39.1979"></div>
        </div>
        <button class="btn" type="submit"><i class="fa-solid fa-plus"></i> Ongeza site</button>
      </form>
    </details>
  </div>

  <!-- ══════════ ENDPOINTS ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-server"></i> Router za miundombinu</h2>
    <p style="color:var(--text-muted);font-size:.84rem;margin-bottom:12px;">
      Hizi ni router zinazounda mtandao. Zinakaa kwenye jedwali lake lenyewe,
      hivyo <strong>haziingii</strong> kwenye kikomo cha mpango wako.
      Router zinazouza vocha zinasimamiwa kwenye <a href="my_mikrotiks.php">My Mikrotiks</a>.
    </p>
    <?php if (!$endpoints): ?>
      <p class="empty">Hakuna endpoint bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Jina</th><th>Site</th><th>Anwani ya kusimamia</th><th>RouterOS</th><th></th></tr>
      <?php foreach ($endpoints as $e): ?>
      <tr>
        <td><strong><?= h($e['jina']) ?></strong></td>
        <td style="color:var(--text-dim)"><?= h($e['site_jina'] ?: '—') ?></td>
        <td class="mono"><?= h($e['mgmt_ip'] ?: '—') ?><?= $e['api_port'] && $e['api_port']!=8728 ? ':'.(int)$e['api_port'] : '' ?></td>
        <td class="mono" style="color:var(--text-muted)"><?= h($e['routeros_version'] ?: '—') ?></td>
        <td style="text-align:right;white-space:nowrap;">
          <?php if ($e['mgmt_ip'] && $e['api_user']): ?>
          <button class="btn btn-sm btn-ghost" onclick="soma(<?= (int)$e['id'] ?>)">
            <i class="fa-solid fa-magnifying-glass"></i> Soma
          </button>
          <?php endif; ?>
          <details style="display:inline-block;margin:0;">
            <summary style="padding:0;">Hariri</summary>
            <form method="POST" style="margin-top:9px;text-align:left;min-width:280px;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="ep_edit">
              <input type="hidden" name="ep_id" value="<?= (int)$e['id'] ?>">
              <div class="grid">
                <div><label>Jina</label><input name="jina" value="<?= h($e['jina']) ?>" required></div>
                <div><label>Site</label><select name="site_id">
                  <option value="0">— hakuna —</option>
                  <?php foreach ($sites as $s): ?>
                    <option value="<?= (int)$s['id'] ?>" <?= $e['site_id']==$s['id']?'selected':'' ?>><?= h($s['jina']) ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Anwani ya kusimamia</label><input name="mgmt_ip" value="<?= h($e['mgmt_ip']) ?>" class="mono" placeholder="10.64.0.2"></div>
                <div><label>API port</label><input name="api_port" value="<?= (int)$e['api_port'] ?>" class="mono"></div>
                <div><label>API user</label><input name="api_user" value="<?= h($e['api_user']) ?>"></div>
                <div><label>API password</label><input name="api_pass" type="password" placeholder="acha tupu = usibadilishe"></div>
              </div>
              <button class="btn btn-sm" type="submit">Hifadhi</button>
            </form>
            <form method="POST" style="margin-top:8px;text-align:left;"
                  onsubmit="return confirm('Futa endpoint hii?');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="ep_delete">
              <input type="hidden" name="ep_id" value="<?= (int)$e['id'] ?>">
              <button class="btn btn-sm btn-red" type="submit"><i class="fa-solid fa-trash"></i> Futa</button>
            </form>
          </details>
          <div class="probe" id="probe-<?= (int)$e['id'] ?>"></div>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <details>
      <summary>Ongeza endpoint</summary>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="ep_add">
        <div class="grid">
          <div><label>Jina *</label><input name="jina" required placeholder="Hub - RB5009"></div>
          <div><label>Site</label><select name="site_id">
            <option value="0">— hakuna —</option>
            <?php foreach ($sites as $s): ?>
              <option value="<?= (int)$s['id'] ?>"><?= h($s['jina']) ?></option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Anwani ya kusimamia</label><input name="mgmt_ip" class="mono" placeholder="10.60.0.2"></div>
          <div><label>API port</label><input name="api_port" value="8728" class="mono"></div>
          <div><label>API user</label><input name="api_user" placeholder="apiuser"></div>
          <div><label>API password</label><input name="api_pass" type="password"></div>
        </div>
        <button class="btn" type="submit"><i class="fa-solid fa-plus"></i> Ongeza endpoint</button>
        <div class="note">
          Nywila inahifadhiwa kwa AES-256-GCM, kama router za hotspot.
          Tumia akaunti ya RouterOS yenye ruhusa ya <em>kusoma</em> pekee - hatua hii
          haihitaji ruhusa ya kuandika, na kutoa kidogo ni salama zaidi.
        </div>
      </form>
    </details>
  </div>

  <!-- ══════════ NODES ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-circle-nodes"></i> Nodes za topology</h2>
    <p style="color:var(--text-muted);font-size:.84rem;margin-bottom:12px;">
      Node inaeleza nafasi ya site kwenye mtandao. <strong>Tunnel moja kwa hub:</strong>
      hub pekee inapata tunnel ya WireGuard; relay na edge zinafikiwa kwa
      <em>route</em> kupitia hub, hazipewi tunnel zao.
    </p>
    <?php if (!$nodes): ?>
      <p class="empty">Hakuna node bado. Unahitaji site kwanza, kisha hub moja yenye tunnel.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Site</th><th>Aina</th><th>Router</th><th>Tunnel</th><th>Inafikiwa kupitia</th><th></th></tr>
      <?php foreach ($nodes as $n): ?>
      <tr>
        <td><strong><?= h($n['site_jina']) ?></strong></td>
        <td><span class="pill p-<?= h($n['node_role']) ?>"><?= h($n['node_role']) ?></span></td>
        <td style="color:var(--text-dim)"><?= h($n['endpoint_jina'] ?: '—') ?></td>
        <td class="mono"><?= h($n['tunnel_ip'] ?: '—') ?></td>
        <td style="color:var(--text-dim)"><?= h($n['via_jina'] ?: '—') ?></td>
        <td style="text-align:right;">
          <details style="display:inline-block;margin:0;">
            <summary style="padding:0;">Hariri</summary>
            <form method="POST" style="margin-top:9px;text-align:left;min-width:280px;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="node_edit">
              <input type="hidden" name="node_id" value="<?= (int)$n['id'] ?>">
              <div class="grid">
                <div><label>Site</label><select name="site_id" required>
                  <?php foreach ($sites as $s): ?>
                    <option value="<?= (int)$s['id'] ?>" <?= $n['site_id']==$s['id']?'selected':'' ?>><?= h($s['jina']) ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Aina</label><select name="node_role">
                  <?php foreach (['hub','relay','edge'] as $r): ?>
                    <option value="<?= $r ?>" <?= $n['node_role']===$r?'selected':'' ?>><?= $r ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Router</label><select name="endpoint_id">
                  <option value="0">— hakuna —</option>
                  <?php foreach ($endpoints as $e): ?>
                    <option value="<?= (int)$e['id'] ?>" <?= $n['endpoint_id']==$e['id']?'selected':'' ?>><?= h($e['jina']) ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Tunnel (hub pekee)</label><select name="wg_peer_id">
                  <option value="0">— hakuna —</option>
                  <?php foreach (ptpGetAvailablePeers($user_id, (int)$n['id'], $conn) as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $n['wg_peer_id']==$p['id']?'selected':'' ?>><?= h($p['tunnel_ip']) ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Inafikiwa kupitia</label><select name="reached_via_node_id">
                  <option value="0">— hakuna —</option>
                  <?php foreach ($hubs as $hb): if ((int)$hb['id'] === (int)$n['id']) continue; ?>
                    <option value="<?= (int)$hb['id'] ?>" <?= $n['reached_via_node_id']==$hb['id']?'selected':'' ?>><?= h($hb['site_jina']) ?></option>
                  <?php endforeach; ?>
                </select></div>
              </div>
              <button class="btn btn-sm" type="submit">Hifadhi</button>
            </form>
            <form method="POST" style="margin-top:8px;text-align:left;"
                  onsubmit="return confirm('Kufuta node kutafuta pia link zake. Endelea?');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="node_delete">
              <input type="hidden" name="node_id" value="<?= (int)$n['id'] ?>">
              <button class="btn btn-sm btn-red" type="submit"><i class="fa-solid fa-trash"></i> Futa</button>
            </form>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <?php if (!$sites): ?>
      <div class="warn">Ongeza site kwanza - node inahitaji site.</div>
    <?php else: ?>
    <details>
      <summary>Ongeza node</summary>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="node_add">
        <div class="grid">
          <div><label>Site *</label><select name="site_id" required>
            <?php foreach ($sites as $s): ?>
              <option value="<?= (int)$s['id'] ?>"><?= h($s['jina']) ?></option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Aina</label><select name="node_role">
            <option value="hub">hub — ina tunnel</option>
            <option value="relay">relay — kupitia hub</option>
            <option value="edge" selected>edge — kupitia hub</option>
          </select></div>
          <div><label>Router</label><select name="endpoint_id">
            <option value="0">— hakuna —</option>
            <?php foreach ($endpoints as $e): ?>
              <option value="<?= (int)$e['id'] ?>"><?= h($e['jina']) ?></option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Tunnel (hub pekee)</label><select name="wg_peer_id">
            <option value="0">— hakuna —</option>
            <?php foreach ($peers as $p): ?>
              <option value="<?= (int)$p['id'] ?>"><?= h($p['tunnel_ip']) ?></option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Inafikiwa kupitia</label><select name="reached_via_node_id">
            <option value="0">— hakuna —</option>
            <?php foreach ($hubs as $hb): ?>
              <option value="<?= (int)$hb['id'] ?>"><?= h($hb['site_jina']) ?></option>
            <?php endforeach; ?>
          </select></div>
        </div>
        <button class="btn" type="submit"><i class="fa-solid fa-plus"></i> Ongeza node</button>
        <?php if (!$peers && !$hubs): ?>
        <div class="warn">
          Hakuna tunnel ya WireGuard inayopatikana. Hub inahitaji tunnel - ipate kwenye
          <a href="my_mikrotiks.php">My Mikrotiks</a>, kisha irudie hapa.
        </div>
        <?php endif; ?>
      </form>
    </details>
    <?php endif; ?>
  </div>

  <!-- ══════════ LINKS ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-link"></i> Link za PtP</h2>
    <?php if (!$links): ?>
      <p class="empty">Hakuna link bado. Link inaunganisha node mbili - kwa mfano hub na edge.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Jina</th><th>Kutoka → Kwenda</th><th>Aina</th><th>Frequency</th><th>Kasi</th><th>Umbali</th><th>Hali</th><th></th></tr>
      <?php foreach ($links as $l): ?>
      <tr>
        <td><strong><?= h($l['jina']) ?></strong></td>
        <td style="color:var(--text-dim)"><?= h($l['a_jina']) ?> → <?= h($l['b_jina']) ?></td>
        <td><?= h($l['link_type']) ?></td>
        <td class="mono"><?= $l['frequency_mhz'] ? h($l['frequency_mhz']).' MHz' : '—' ?></td>
        <td class="mono"><?= $l['expected_mbps'] ? h($l['expected_mbps']).' Mbps' : '—' ?></td>
        <td class="mono"><?= $l['distance_km'] !== null ? h($l['distance_km']).' km' : '—' ?></td>
        <td><span class="pill p-<?= in_array($l['status'],['up','down','degraded'],true)?h($l['status']):'planned' ?>"><?= h($l['status']) ?></span></td>
        <td style="text-align:right;">
          <details style="display:inline-block;margin:0;">
            <summary style="padding:0;">Hariri</summary>
            <form method="POST" style="margin-top:9px;text-align:left;min-width:280px;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="link_edit">
              <input type="hidden" name="link_id" value="<?= (int)$l['id'] ?>">
              <div class="grid">
                <div><label>Jina</label><input name="jina" value="<?= h($l['jina']) ?>" required></div>
                <div><label>Node A</label><select name="a_node_id">
                  <?php foreach ($nodes as $n): ?>
                    <option value="<?= (int)$n['id'] ?>" <?= $l['a_node_id']==$n['id']?'selected':'' ?>><?= h($n['site_jina']) ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Node B</label><select name="b_node_id">
                  <?php foreach ($nodes as $n): ?>
                    <option value="<?= (int)$n['id'] ?>" <?= $l['b_node_id']==$n['id']?'selected':'' ?>><?= h($n['site_jina']) ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Aina</label><select name="link_type">
                  <?php foreach (['wireless','ethernet','fiber'] as $t): ?>
                    <option value="<?= $t ?>" <?= $l['link_type']===$t?'selected':'' ?>><?= $t ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Frequency (MHz)</label><input name="frequency_mhz" value="<?= h($l['frequency_mhz']) ?>" class="mono"></div>
                <div><label>Channel width</label><input name="channel_width" value="<?= h($l['channel_width']) ?>" class="mono"></div>
                <div><label>Kasi (Mbps)</label><input name="expected_mbps" value="<?= h($l['expected_mbps']) ?>" class="mono"></div>
                <div><label>Umbali (km)</label><input name="distance_km" value="<?= h($l['distance_km']) ?>" class="mono"></div>
                <div><label>Hali</label><select name="status">
                  <?php foreach (['planned','up','down','degraded','unknown'] as $st): ?>
                    <option value="<?= $st ?>" <?= $l['status']===$st?'selected':'' ?>><?= $st ?></option>
                  <?php endforeach; ?>
                </select></div>
              </div>
              <button class="btn btn-sm" type="submit">Hifadhi</button>
            </form>
            <form method="POST" style="margin-top:8px;text-align:left;"
                  onsubmit="return confirm('Futa link hii?');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="link_delete">
              <input type="hidden" name="link_id" value="<?= (int)$l['id'] ?>">
              <button class="btn btn-sm btn-red" type="submit"><i class="fa-solid fa-trash"></i> Futa</button>
            </form>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <?php if (count($nodes) < 2): ?>
      <div class="warn">Unahitaji node <strong>mbili</strong> ili kutengeneza link. Sasa una <?= count($nodes) ?>.</div>
    <?php else: ?>
    <details>
      <summary>Ongeza link</summary>
      <form method="POST">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="link_add">
        <div class="grid">
          <div><label>Jina *</label><input name="jina" required placeholder="Hub → Mlima"></div>
          <div><label>Node A *</label><select name="a_node_id" required>
            <?php foreach ($nodes as $n): ?>
              <option value="<?= (int)$n['id'] ?>"><?= h($n['site_jina']) ?> (<?= h($n['node_role']) ?>)</option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Node B *</label><select name="b_node_id" required>
            <?php foreach (array_reverse($nodes) as $n): ?>
              <option value="<?= (int)$n['id'] ?>"><?= h($n['site_jina']) ?> (<?= h($n['node_role']) ?>)</option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Aina</label><select name="link_type">
            <option value="wireless">wireless</option><option value="ethernet">ethernet</option>
            <option value="fiber">fiber</option></select></div>
          <div><label>Frequency (MHz)</label><input name="frequency_mhz" class="mono" placeholder="5800"></div>
          <div><label>Channel width</label><input name="channel_width" class="mono" placeholder="40"></div>
          <div><label>Kasi (Mbps)</label><input name="expected_mbps" class="mono" placeholder="200"></div>
          <div><label>Umbali (km)</label><input name="distance_km" class="mono" placeholder="4.5"></div>
          <div><label>Hali</label><select name="status">
            <option value="planned">planned</option><option value="up">up</option>
            <option value="down">down</option><option value="degraded">degraded</option>
            <option value="unknown">unknown</option></select></div>
        </div>
        <button class="btn" type="submit"><i class="fa-solid fa-plus"></i> Ongeza link</button>
      </form>
    </details>
    <?php endif; ?>
  </div>

  <!-- ══════════ MATUKIO ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-clock-rotate-left"></i> Matukio ya karibuni</h2>
    <?php if (!$matukio): ?>
      <p class="empty">Hakuna tukio bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Muda</th><th>Aina</th><th>Uzito</th><th>Maelezo</th></tr>
      <?php foreach ($matukio as $m): ?>
      <tr>
        <td class="mono" style="color:var(--text-muted);white-space:nowrap;"><?= h($m['occurred_at']) ?></td>
        <td><?= h($m['kind']) ?></td>
        <td><span class="pill p-<?= $m['severity']==='critical'?'down':($m['severity']==='warning'?'degraded':'planned') ?>"><?= h($m['severity']) ?></span></td>
        <td style="color:var(--text-dim)"><?= h($m['detail']) ?></td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
  </div>

</div>

<script>
function soma(id){
    const box = document.getElementById('probe-' + id);
    box.style.display = 'block';
    box.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Inasoma router...';

    const fd = new FormData();
    fd.append('endpoint_id', id);

    fetch('ptp_probe.php', { method:'POST', body:fd })
      .then(r => r.json())
      .then(d => {
        if (d.status !== 'success') {
            box.innerHTML = '<span class="no"><i class="fa-solid fa-triangle-exclamation"></i> '
                          + (d.message || 'Imeshindikana.') + '</span>';
            return;
        }
        let html = '<div><strong>' + esc(d.identity || '?') + '</strong> · '
                 + esc(d.board || '') + ' · RouterOS ' + esc(d.version || '?')
                 + ' · uptime ' + esc(d.uptime || '?') + ' · CPU ' + esc(d.cpu_load || '0') + '%</div>';

        if (d.interfaces && d.interfaces.length) {
            html += '<h4>Interfaces (' + d.interfaces.length + ')</h4><table>';
            d.interfaces.forEach(i => {
                html += '<tr><td>' + esc(i.jina) + '</td><td style="color:var(--text-muted)">'
                      + esc(i.aina) + '</td><td>'
                      + (i.disabled ? '<span class="no">imezimwa</span>'
                                    : (i.running ? '<span class="ok">juu</span>'
                                                 : '<span class="no">chini</span>'))
                      + '</td></tr>';
            });
            html += '</table>';
        }
        if (d.anwani && d.anwani.length) {
            html += '<h4>Anwani</h4><table>';
            d.anwani.forEach(a => {
                html += '<tr><td class="mono">' + esc(a.anwani) + '</td><td style="color:var(--text-muted)">'
                      + esc(a.interface) + (a.dynamic ? ' (dynamic)' : '') + '</td></tr>';
            });
            html += '</table>';
        }
        if (d.wireless && d.wireless.length) {
            html += '<h4>Wireless (afya ya link)</h4><table>';
            d.wireless.forEach(w => {
                html += '<tr><td class="mono">' + esc(w.mac) + '</td><td>' + esc(w.interface)
                      + '</td><td>signal ' + esc(w.signal) + '</td><td>CCQ ' + esc(w.tx_ccq)
                      + '</td><td style="color:var(--text-muted)">' + esc(w.muda) + '</td></tr>';
            });
            html += '</table>';
        }
        if (d.routes && d.routes.length) {
            html += '<h4>Route za static</h4><table>';
            d.routes.forEach(r => {
                html += '<tr><td class="mono">' + esc(r.lengo) + '</td><td class="mono">'
                      + esc(r.gateway) + '</td><td>'
                      + (r.active ? '<span class="ok">hai</span>' : '<span class="no">si hai</span>')
                      + '</td></tr>';
            });
            html += '</table>';
        }
        html += '<div style="margin-top:10px;color:var(--text-muted);font-size:.78rem;">'
              + 'Kusoma pekee — hakuna kilichobadilishwa kwenye router hii.</div>';
        box.innerHTML = html;
      })
      .catch(() => {
        box.innerHTML = '<span class="no">Hitilafu ya mtandao. Jaribu tena.</span>';
      });
}
function esc(s){
    return String(s == null ? '' : s)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;')
        .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>
</body>
</html>
