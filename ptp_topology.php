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
$rollback = null;      // matokeo ya ptpRollbackPreview(), yakiombwa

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

        /* ── RUHUSA (Hatua ya 5) ──
         * Kila kitendo kinahitaji ruhusa. Chaguo-msingi ni RUHUSU kwa
         * zote isipokuwa kuandika kwenye router, hivyo tabia ya leo
         * haibadiliki - lakini sasa admin ANAWEZA kukataa kwa mtu
         * mmoja, jambo ambalo mfumo wa role wa thamani mbili hauwezi
         * kueleza (§13.4). */
        $ruhusa_ya_kitendo = static function (string $k): ?string {
            if (str_starts_with($k, 'ipam_'))   return 'ptp_ipam';
            if (str_starts_with($k, 'backup_')) return 'ptp_backup';
            if (str_starts_with($k, 'ruhusa_')) return null;   // admin pekee
            return 'ptp_edit';
        };
        /* Majina ya interface huingia kwenye amri za RouterOS, hivyo
         * yanachujwa HAPA kwa kila kitendo kinachoyatumia. RouterOS
         * yenyewe inakubali herufi, namba, nukta, mstari na kistari-chini
         * pekee.
         *
         * ⚠️ AINA YA KURUDISHA SI `?string`. Ilikuwa, na hilo lilifanya
         * ukaguzi usifanye kazi KABISA: PHP kwenye hali dhaifu hubadilisha
         * `false` kuwa `""` ikiwa aina ni `?string`, hivyo `=== false`
         * haikuwa kweli hata mara moja na jina lenye kosa lilihifadhiwa
         * kama tungo tupu kimyakimya - amri ya `interface=` bila thamani.
         */
        $chuja_if = static fn ($v) => ptpChujaIface($v);

        $inahitaji = $ruhusa_ya_kitendo($kitendo);

        if ($kitendo !== '' && $inahitaji !== null
            && !ptpAnaRuhusa($conn, $user_id, $inahitaji)) {
            ptpLogEvent($conn, $user_id, 'ruhusa_imekataa', sprintf(
                'Kitendo "%s" kimezuiwa: hakuna ruhusa %s.', $kitendo, $inahitaji),
                null, null, 'warning');
            $toast = ['type' => 'error', 'msg' =>
                'Huna ruhusa ya kufanya hili. Wasiliana na msimamizi. 🚫'];
            $kitendo = '';          // hakuna kitakachoendeshwa chini
        }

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

            /* Majina ya interface yanaingia NDANI ya amri za RouterOS
             * zinazotengenezwa. Yakikubaliwa kiholela, mtu angeweza
             * kuandika `wlan1" ; /system reset-configuration ; "` na
             * kuingiza amri yake kwenye config inayotengenezwa.
             * Kwa hiyo yanachujwa HAPA, siyo kukwepwa baadaye:
             * RouterOS yenyewe inakubali herufi, namba, nukta, mstari
             * na kistari-chini pekee. */
            $a_if = $chuja_if($_POST['a_interface'] ?? '');
            $b_if = $chuja_if($_POST['b_interface'] ?? '');

            if ($jina === '') {
                $toast = ['type' => 'error', 'msg' => 'Jina la link linahitajika. ⚠️'];
            } elseif ($a_if === false || $b_if === false) {
                $toast = ['type' => 'error', 'msg' =>
                    'Jina la interface linakubali herufi, namba, . _ na - pekee '
                  . '(mfano wlan1, ether2, sfp-sfpplus1). ⚠️'];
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
                            (user_id, jina, a_node_id, a_interface, b_node_id, b_interface,
                             link_type, frequency_mhz, channel_width, expected_mbps,
                             distance_km, status)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
                    $s->bind_param("isisissiiids", $user_id, $jina, $a, $a_if, $b, $b_if,
                                   $aina, $freq, $width, $mbps, $km, $status);
                } else {
                    $s = $conn->prepare(
                        "UPDATE ptp_links
                            SET jina=?, a_node_id=?, a_interface=?, b_node_id=?,
                                b_interface=?, link_type=?,
                                frequency_mhz=?, channel_width=?, expected_mbps=?,
                                distance_km=?, status=?
                          WHERE id=? AND user_id=?");
                    $s->bind_param("sisissiiidsii", $jina, $a, $a_if, $b, $b_if, $aina,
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

        /* ── IPAM: kutenga na kuachia anwani ──
         * Hakuna anwani inayowekwa kwa mkono. Mtumiaji anabonyeza
         * "tenga", hesabu inachagua /24 ya kwanza iliyo huru kwenye
         * /18 ya hub yake. Hivyo site mbili HAZIWEZI kupata subnet moja -
         * ndilo tatizo lililokuwa linazuia routing ya site nyingi.
         */
        elseif ($kitendo === 'ipam_lan') {
            $node_id = (int) ($_POST['node_id'] ?? 0);
            $r = ptpAllocateSiteLan($conn, $user_id, $node_id);
            $toast = $r['ok']
                ? ['type' => 'success', 'msg' => 'LAN ' . $r['cidr'] . ' imetengwa. 🌐']
                : ['type' => 'error',   'msg' => $r['kosa']];
        }

        elseif ($kitendo === 'ipam_transit') {
            $link_id = (int) ($_POST['link_id'] ?? 0);
            $r = ptpAllocateTransit($conn, $user_id, $link_id);
            $toast = $r['ok']
                ? ['type' => 'success', 'msg' => 'Transit ' . $r['cidr'] . ' imetengwa. 🔗']
                : ['type' => 'error',   'msg' => $r['kosa']];
        }

        elseif ($kitendo === 'ipam_release') {
            $alloc_id = (int) ($_POST['alloc_id'] ?? 0);
            $toast = ptpReleaseAllocation($conn, $user_id, $alloc_id)
                ? ['type' => 'success', 'msg' => 'Anwani imeachiwa. Inaweza kutumika tena. ♻️']
                : ['type' => 'error',   'msg' => 'Anwani hiyo haipo, si yako, au imekwisha achiwa. 🚫'];
        }

        /* ── Backup ya config: LANGO la kuandika kwenye router ──
         * Hii ni KUSOMA (`/export`), haitengenezi faili kwenye router.
         * Hatua ya 3 bado hairuhusu andiko lolote - backup inachukuliwa
         * sasa ili lango liwe limejaribiwa kabla andiko la kwanza.
         */
        elseif ($kitendo === 'backup_take') {
            $ep_id = (int) ($_POST['endpoint_id'] ?? 0);
            $r = ptpTakeBackup($conn, $user_id, $ep_id, 'manual');
            if ($r['ok']) {
                $toast = ['type' => 'success', 'msg' => sprintf(
                    'Backup imechukuliwa: mistari %d%s. 💾', $r['mistari'],
                    $r['mpya'] ? '' : ' (config haijabadilika)')];
            } else {
                $toast = ['type' => 'error', 'msg' => $r['kosa']];
            }
        }

        /* ── Kurudi nyuma: KUONA tofauti, siyo kurudisha ──
         * Hakuna kitufe cha "rudisha config yote" kwa makusudi.
         * `/export` haiwezi kuendeshwa tena juu ya config iliyopo
         * (ingetoa nakala mbili), na njia pekee ya kurudisha kila kitu
         * ni reset - ambayo inakata link ya site ya mbali.
         */
        elseif ($kitendo === 'backup_diff') {
            $bid = (int) ($_POST['backup_id'] ?? 0);
            $rollback = ptpRollbackPreview($conn, $user_id, $bid);
            if (!$rollback['ok']) {
                $toast = ['type' => 'error', 'msg' => $rollback['kosa']];
                $rollback = null;
            } elseif (!$rollback['tofauti']['imebadilika']) {
                $toast = ['type' => 'success',
                          'msg' => 'Config ya router INALINGANA na backup hii. ✅'];
            } else {
                $t = $rollback['tofauti'];
                $toast = ['type' => 'error', 'msg' => sprintf(
                    'Config IMEBADILIKA: mistari %d imeondolewa, %d imeongezwa. ⚠️',
                    count($t['ondolewa']), count($t['ongezwa']))];
            }
        }

        /* ── Queue za bandwidth (Hatua ya 5) ── */
        elseif ($kitendo === 'queue_set') {
            $nid   = (int) ($_POST['node_id'] ?? 0);
            $down  = (int) ($_POST['download_mbps'] ?? 0);
            $up    = (int) ($_POST['upload_mbps'] ?? 0);
            $prio  = (int) ($_POST['priority'] ?? 8);
            $washa = isset($_POST['imewashwa']);
            $r = ptpSetQueue($conn, $user_id, $nid, $down, $up, $prio, $washa);
            $toast = $r['ok']
                ? ['type' => 'success', 'msg' => 'Queue imehifadhiwa. 🚦']
                : ['type' => 'error',   'msg' => $r['kosa']];
        }

        elseif ($kitendo === 'queue_delete') {
            $nid = (int) ($_POST['node_id'] ?? 0);
            $toast = ptpDeleteQueue($conn, $user_id, $nid)
                ? ['type' => 'success', 'msg' => 'Queue imefutwa. 🗑️']
                : ['type' => 'error',   'msg' => 'Hakuna queue iliyofutwa. ❌'];
        }

        /* ── OSPF (Hatua ya 6) ── */
        elseif ($kitendo === 'ospf_set') {
            $nid   = (int) ($_POST['node_id'] ?? 0);
            $washa = isset($_POST['imewashwa']);
            $area  = trim((string) ($_POST['area'] ?? '')) ?: '0.0.0.0';
            $r = ptpSetOspf($conn, $user_id, $nid, $washa, $area);
            $toast = $r['ok']
                ? ['type' => 'success', 'msg' => $washa
                    ? 'OSPF imewashwa kwenye node hii. 🔀'
                    : 'OSPF imezimwa kwenye node hii. ⏹️']
                : ['type' => 'error', 'msg' => $r['kosa']];
        }

        /* ── Intaneti mbadala ya site (Hatua ya 6) ── */
        elseif ($kitendo === 'internet_set') {
            $nid   = (int) ($_POST['node_id'] ?? 0);
            $gw    = trim((string) ($_POST['gateway'] ?? ''));
            $ifc   = $chuja_if($_POST['interface'] ?? '');
            $dist  = (int) ($_POST['distance'] ?? PTP_BACKUP_DISTANCE);
            $uch   = trim((string) ($_POST['uchunguzi'] ?? ''));
            $washa = isset($_POST['imewashwa']);
            if ($ifc === false) {
                $toast = ['type' => 'error', 'msg' =>
                    'Jina la interface linakubali herufi, namba, . _ na - pekee. ⚠️'];
            } else {
                $r = ptpSetSiteInternet($conn, $user_id, $nid, $gw, $ifc,
                                        $dist, $uch, $washa);
                $toast = $r['ok']
                    ? ['type' => 'success', 'msg' => 'Intaneti mbadala imehifadhiwa. 🛟']
                    : ['type' => 'error',   'msg' => $r['kosa']];
            }
        }

        elseif ($kitendo === 'internet_delete') {
            $nid = (int) ($_POST['node_id'] ?? 0);
            $toast = ptpDeleteSiteInternet($conn, $user_id, $nid)
                ? ['type' => 'success', 'msg' => 'Intaneti mbadala imefutwa. 🗑️']
                : ['type' => 'error',   'msg' => 'Hakuna kilichofutwa. ❌'];
        }

        /* ── Ruhusa: ADMIN PEKEE ──
         * ptpWekaRuhusa() HAIKAGUI role kwa makusudi - ukaguzi uko
         * hapa, mahali pamoja, ili usipotee kwenye helper.
         */
        elseif ($kitendo === 'ruhusa_set') {
            if (!$is_admin) {
                ptpLogEvent($conn, $user_id, 'ruhusa_imekataa',
                    'Jaribio la kubadilisha ruhusa bila kuwa admin.', null, null, 'critical');
                $toast = ['type' => 'error', 'msg' => 'Msimamizi pekee. 🚫'];
            } else {
                $lengo  = (int) ($_POST['lengo_user_id'] ?? 0);
                $ruhusa = (string) ($_POST['ruhusa'] ?? '');
                $hali   = ($_POST['hali'] ?? '') === 'ruhusu';
                $sababu = trim((string) ($_POST['maelezo'] ?? '')) ?: null;
                if ($lengo <= 0) {
                    $toast = ['type' => 'error', 'msg' => 'Chagua mtumiaji. ⚠️'];
                } elseif (!ptpWekaRuhusa($conn, $user_id, $lengo, $ruhusa, $hali, $sababu)) {
                    $toast = ['type' => 'error', 'msg' => 'Ruhusa hiyo haijulikani. ⚠️'];
                } else {
                    $toast = ['type' => 'success', 'msg' =>
                        'Ruhusa imehifadhiwa: ' . h($ruhusa) . ' = '
                        . ($hali ? 'ruhusu' : 'kataa') . '. 🔐'];
                }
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
$anwani    = ptpGetAllocations($user_id, $conn);
$mpango_rt = ptpRoutePlan($user_id, $conn);
$queues    = ptpGetQueues($user_id, $conn);
$kuzidisha = ptpOversubscription($user_id, $conn);
$ruhusa_za_user = ptpRuhusaZote($conn, $user_id);
$ospf      = ptpGetOspf($user_id, $conn);          // Hatua ya 6
$mbadala   = ptpGetSiteInternet($user_id, $conn);
$failover  = ptpFailoverPlan($user_id, $conn);
$graph6    = $mpango_rt['graph'];   // ptpRoutePlan() imeijenga - tusiijenge mara mbili
$queue_kwa_node = [];
foreach ($queues as $q) $queue_kwa_node[(int) $q['node_id']] = $q;

/* Orodha ya watumiaji - kwa paneli ya ruhusa ya admin pekee. */
$watumiaji = [];
if ($is_admin) {
    $rs = $conn->query("SELECT id, username, role FROM users
                         WHERE status='approved' ORDER BY username LIMIT 200");
    if ($rs) $watumiaji = $rs->fetch_all(MYSQLI_ASSOC);
}
$backups   = ptpGetBackups($user_id, $conn, null, 10);

/* Ramani ya anwani kwa lengo, ili jedwali lijue kipi kimetengwa.
 * Ufunguo ni "aina:id" kwa sababu id za node na link zinajirudia. */
$anwani_kwa_lengo = [];
foreach ($anwani as $a) {
    $anwani_kwa_lengo[$a['assigned_type'] . ':' . $a['assigned_id']] = $a;
}

/* Block za kila hub - huonyeshwa ili reseller aone nafasi yake halisi,
 * siyo kubahatisha. ptpHubOctet() inapanda mnyororo wa reached_via. */
$block_za_hub = [];
foreach ($nodes as $n) {
    $o = ptpHubOctet($conn, (int)$n['id'], $user_id);
    if ($o === null) continue;
    if (!isset($block_za_hub[$o])) {
        $block_za_hub[$o] = [
            'octet'    => $o,
            'infra'    => ptpInfraBlock($o),
            'wateja'   => ptpCustomerBlock($o),
            'majina'   => [],
        ];
    }
    if (($n['node_role'] ?? '') === 'hub') $block_za_hub[$o]['majina'][] = $n['site_jina'];
}
ksort($block_za_hub);

/* Nafasi zilizotumika kwa kila hub. Lengo la mradi ni site 50 kwa hub,
 * na /18 inatoa 64 - hivyo reseller anahitaji KUONA amefikia wapi,
 * siyo kugundua nafasi zimeisha siku ya kufunga site. */
foreach ($block_za_hub as $o => $b) {
    $mwanzo = ip2long(explode('/', $b['wateja'])[0]);
    $mwisho = $mwanzo + (1 << (32 - 18));
    $idadi  = 0;
    foreach ($anwani as $a) {
        if ($a['assigned_type'] !== 'site_lan') continue;
        $n = ip2long(explode('/', $a['cidr'])[0]);
        if ($n >= $mwanzo && $n < $mwisho) $idadi++;
    }
    $block_za_hub[$o]['zimetumika'] = $idadi;
}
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
         font-weight:600;font-size:.86rem;cursor:pointer;font-family:inherit;
         text-decoration:none;}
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
    /* ── Chati (Hatua ya 2) ── */
    /* Rangi za mfululizo: slot 1-3 za palette iliyothibitishwa, zilizopimwa
       dhidi ya surface halisi ya ukurasa huu (#0d1b17), --pairs all:
       vipimo vyote vimepita. Maandishi HAYAVAI rangi ya data. */
    .chati-box{display:none;padding:14px 4px 6px;}
    .chati-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(252px,1fr));gap:14px;}
    .chati{background:rgba(0,0,0,.26);border:1px solid var(--border2);border-radius:10px;padding:11px 12px 6px;}
    .chati h5{font-family:'Syne',sans-serif;font-size:.78rem;font-weight:700;color:var(--text-dim);
              margin-bottom:2px;display:flex;justify-content:space-between;align-items:baseline;gap:8px;
              min-height:2.4em;}   /* urefu sawa: kichwa kikijivunja kadi zisikosane */
    .chati h5 span{font-family:'Space Mono',monospace;font-size:.74rem;color:var(--text-muted);font-weight:400;}
    .chati svg{width:100%;height:76px;display:block;overflow:visible;}
    .chati .hakuna{color:var(--text-muted);font-size:.78rem;font-style:italic;padding:22px 0 24px;text-align:center;}
    .ctip{position:fixed;z-index:120;pointer-events:none;background:rgba(10,20,17,.96);
          border:1px solid var(--border2);border-radius:8px;padding:7px 10px;font-size:.76rem;
          color:var(--text);display:none;max-width:220px;box-shadow:0 6px 20px rgba(0,0,0,.5);}
    .ctip b{font-family:'Space Mono',monospace;font-weight:700;}
    .ctip i{font-style:normal;color:var(--text-muted);}
    .cswatch{display:inline-block;width:9px;height:9px;border-radius:2px;margin-right:5px;vertical-align:baseline;}
    .chati-vichwa{display:flex;gap:14px;flex-wrap:wrap;align-items:center;
                  margin-bottom:10px;font-size:.8rem;color:var(--text-dim);}
    .chati-vichwa .muda{margin-left:auto;display:flex;gap:6px;}
    .chati-vichwa button{background:rgba(255,255,255,.07);border:1px solid var(--border2);
        color:var(--text-dim);border-radius:7px;padding:4px 9px;font-size:.76rem;cursor:pointer;font-family:inherit;}
    .chati-vichwa button.active{border-color:var(--accent);color:var(--accent);background:rgba(7,247,147,.13);}
    .jedwali-data{display:none;margin-top:12px;}
    .jedwali-data table{font-size:.78rem;}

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
                <div><label>Interface ya A</label>
                  <input name="a_interface" value="<?= h($l['a_interface'] ?? '') ?>"
                         class="mono" placeholder="wlan1" maxlength="64"
                         pattern="[A-Za-z0-9._-]{1,64}"></div>
                <div><label>Node B</label><select name="b_node_id">
                  <?php foreach ($nodes as $n): ?>
                    <option value="<?= (int)$n['id'] ?>" <?= $l['b_node_id']==$n['id']?'selected':'' ?>><?= h($n['site_jina']) ?></option>
                  <?php endforeach; ?>
                </select></div>
                <div><label>Interface ya B</label>
                  <input name="b_interface" value="<?= h($l['b_interface'] ?? '') ?>"
                         class="mono" placeholder="wlan1" maxlength="64"
                         pattern="[A-Za-z0-9._-]{1,64}"></div>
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
          <div><label>Interface ya A</label>
            <input name="a_interface" class="mono" placeholder="wlan1" maxlength="64"
                   pattern="[A-Za-z0-9._-]{1,64}"></div>
          <div><label>Node B *</label><select name="b_node_id" required>
            <?php foreach (array_reverse($nodes) as $n): ?>
              <option value="<?= (int)$n['id'] ?>"><?= h($n['site_jina']) ?> (<?= h($n['node_role']) ?>)</option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Interface ya B</label>
            <input name="b_interface" class="mono" placeholder="wlan1" maxlength="64"
                   pattern="[A-Za-z0-9._-]{1,64}"></div>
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

  <!-- ══════════ AFYA YA LINK (Hatua ya 2) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-wave-square"></i> Afya ya link</h2>
    <p style="color:var(--text-muted);font-size:.84rem;margin-bottom:12px;">
      Kumbukumbu zinakusanywa kila dakika 5 na <code>ptp_link_poller.php</code> (kusoma pekee).
      Link ya <em>planned</em> haipimwi. Kipimo hakionyeshwi kama hakipo - mstari
      unakatika badala ya kukisiwa.
    </p>
    <?php if (!$links): ?>
      <p class="empty">Hakuna link ya kufuatilia bado.</p>
    <?php else: ?>
      <div class="tscroll"><table>
        <tr><th>Link</th><th>Hali</th><th>Ilibadilika</th><th></th></tr>
        <?php foreach ($links as $l): ?>
        <tr>
          <td><strong><?= h($l['jina']) ?></strong>
              <span style="color:var(--text-muted);font-size:.78rem;"> · <?= h($l['link_type']) ?></span></td>
          <td><span class="pill p-<?= in_array($l['status'],['up','down','degraded'],true)?h($l['status']):'planned' ?>"><?= h($l['status']) ?></span></td>
          <td class="mono" style="color:var(--text-muted);white-space:nowrap;"><?= h($l['last_state_at'] ?: '—') ?></td>
          <td style="text-align:right;">
            <?php if ($l['status'] !== 'planned'): ?>
            <button class="btn btn-sm btn-ghost" onclick="chatiLink(<?= (int)$l['id'] ?>, this)">
              <i class="fa-solid fa-chart-line"></i> Chati
            </button>
            <?php else: ?>
            <span style="color:var(--text-muted);font-size:.78rem;">haipimwi</span>
            <?php endif; ?>
          </td>
        </tr>
        <tr><td colspan="4" style="padding:0;border:none;">
          <div class="chati-box" id="chati-<?= (int)$l['id'] ?>"></div>
        </td></tr>
        <?php endforeach; ?>
      </table></div>
    <?php endif; ?>
  </div>

  <!-- ══════════ ANWANI / IPAM (Hatua ya 3) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-sitemap"></i> Anwani za mtandao</h2>

    <p class="empty" style="margin-bottom:14px;">
      Hapa ndipo tatizo la <strong>site mbili zenye <span class="mono">192.168.1.0/24</span></strong>
      linaishia. Hesabu inachagua subnet - haiwekwi kwa mkono, hivyo haiwezi kujirudia.
      LAN za wateja <strong>hazipitii VPS</strong> (lango ni intaneti ya hub yako),
      kwa hiyo hazihitaji WireGuard na WireGuard haibadilishwi.
    </p>

    <?php if ($block_za_hub): ?>
    <div class="tscroll"><table>
      <tr><th>Hub</th><th>Miundombinu (mgmt + transit)</th><th>LAN za wateja</th><th>Site zilizotumika</th></tr>
      <?php foreach ($block_za_hub as $b): ?>
      <tr>
        <td><strong><?= h($b['majina'] ? implode(', ', $b['majina']) : 'tunnel .' . $b['octet']) ?></strong></td>
        <td class="mono"><?= h($b['infra']) ?></td>
        <td class="mono"><?= h($b['wateja']) ?></td>
        <td class="mono">
          <?= (int)$b['zimetumika'] ?> / <?= PTP_SITE_SLOTS ?>
          <?php if ($b['zimetumika'] >= PTP_SITE_SLOTS): ?>
            <span class="pill p-down">imejaa</span>
          <?php elseif ($b['zimetumika'] >= PTP_SITE_SLOTS - 8): ?>
            <span class="pill p-degraded">karibu kujaa</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php else: ?>
      <p class="empty">Hakuna hub yenye tunnel bado. Nafasi ya anwani inatokana na tunnel ya hub.</p>
    <?php endif; ?>

    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">LAN za site</h3>
    <?php if (!$nodes): ?>
      <p class="empty">Hakuna node bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Site</th><th>Nafasi</th><th>LAN iliyotengwa</th><th></th></tr>
      <?php foreach ($nodes as $n):
            $a = $anwani_kwa_lengo['site_lan:' . $n['id']] ?? null; ?>
      <tr>
        <td><strong><?= h($n['site_jina']) ?></strong></td>
        <td><span class="pill p-<?= $n['node_role']==='hub'?'up':'planned' ?>"><?= h($n['node_role']) ?></span></td>
        <td class="mono"><?= $a ? h($a['cidr']) : '—' ?></td>
        <td style="text-align:right;">
          <?php if ($a): ?>
            <form method="POST" style="display:inline;"
                  onsubmit="return confirm('Achia <?= h($a['cidr']) ?>? Site hii itabaki bila LAN mpaka utenge nyingine.');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="ipam_release">
              <input type="hidden" name="alloc_id" value="<?= (int)$a['id'] ?>">
              <button class="btn btn-sm btn-ghost" type="submit">Achia</button>
            </form>
          <?php else: ?>
            <form method="POST" style="display:inline;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="ipam_lan">
              <input type="hidden" name="node_id" value="<?= (int)$n['id'] ?>">
              <button class="btn btn-sm" type="submit">Tenga /24</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">Transit ya link</h3>
    <?php if (!$links): ?>
      <p class="empty">Hakuna link bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Link</th><th>/30</th><th>Upande A</th><th>Upande B</th><th></th></tr>
      <?php foreach ($links as $l):
            $a = $anwani_kwa_lengo['link:' . $l['id']] ?? null; ?>
      <tr>
        <td><strong><?= h($l['jina']) ?></strong></td>
        <td class="mono"><?= $a ? h($a['cidr']) : '—' ?></td>
        <td class="mono"><?= $a && $a['a_address'] ? h($a['a_address']) : '—' ?></td>
        <td class="mono"><?= $a && $a['b_address'] ? h($a['b_address']) : '—' ?></td>
        <td style="text-align:right;">
          <?php if ($a): ?>
            <form method="POST" style="display:inline;"
                  onsubmit="return confirm('Achia <?= h($a['cidr']) ?>?');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="ipam_release">
              <input type="hidden" name="alloc_id" value="<?= (int)$a['id'] ?>">
              <button class="btn btn-sm btn-ghost" type="submit">Achia</button>
            </form>
          <?php else: ?>
            <form method="POST" style="display:inline;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="ipam_transit">
              <input type="hidden" name="link_id" value="<?= (int)$l['id'] ?>">
              <button class="btn btn-sm" type="submit">Tenga /30</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <div class="warn" style="margin-top:14px;">
      Anwani hizi zimehifadhiwa kwenye database PEKEE. <strong>Hazijawekwa kwenye
      router yoyote</strong> - hilo ni andiko, na andiko bado halijaruhusiwa.
      Zitumie kama mpango wako wakati wa kuweka kwa mkono kwenye Winbox.
    </div>
  </div>

  <!-- ══════════ BACKUP ZA CONFIG (lango la Hatua ya 3) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-floppy-disk"></i> Backup za config</h2>

    <p class="empty" style="margin-bottom:14px;">
      Router za PtP ziko kwenye site za mbali nyuma ya link ya wireless. Andiko baya
      linakata link, na kurejesha kunahitaji <strong>safari ya kwenda huko</strong>.
      Kwa hiyo backup inakuja KWANZA, kabla andiko lolote kuruhusiwa.
      Backup inachukuliwa kwa <span class="mono">/export</span>, ambayo ni
      <strong>kusoma</strong> - hairuhusu faili kutengenezwa kwenye router.
    </p>

    <?php if (!$endpoints): ?>
      <p class="empty">Hakuna router endpoint bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Endpoint</th><th>Mgmt IP</th><th>Backup ya mwisho</th><th></th></tr>
      <?php foreach ($endpoints as $e):
            $ya_mwisho = null;
            foreach ($backups as $b) {
                if ((int)$b['endpoint_id'] === (int)$e['id']) { $ya_mwisho = $b; break; }
            } ?>
      <tr>
        <td><strong><?= h($e['jina']) ?></strong></td>
        <td class="mono"><?= h($e['mgmt_ip'] ?: '—') ?></td>
        <td>
          <?php if ($ya_mwisho): ?>
            <span class="mono"><?= h($ya_mwisho['taken_at']) ?></span>
            <span style="color:var(--text-dim);">· mistari <?= (int)$ya_mwisho['mistari'] ?></span>
          <?php else: ?>
            <span class="pill p-down">hakuna</span>
          <?php endif; ?>
        </td>
        <td style="text-align:right;">
          <form method="POST" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="kitendo" value="backup_take">
            <input type="hidden" name="endpoint_id" value="<?= (int)$e['id'] ?>">
            <button class="btn btn-sm" type="submit">Chukua backup</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <?php if ($backups): ?>
    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">Backup 10 za karibuni</h3>
    <div class="tscroll"><table>
      <tr><th>Muda</th><th>Endpoint</th><th>Identity</th><th>RouterOS</th><th>Mistari</th><th>Alama</th><th></th></tr>
      <?php foreach ($backups as $b): ?>
      <tr>
        <td class="mono"><?= h($b['taken_at']) ?></td>
        <td><?= h($b['endpoint_jina']) ?></td>
        <td><?= h($b['identity'] ?: '—') ?></td>
        <td class="mono"><?= h($b['ros_version'] ?: '—') ?></td>
        <td class="mono"><?= (int)$b['mistari'] ?></td>
        <td class="mono" style="color:var(--text-dim);"><?= h(substr($b['sha256'], 0, 12)) ?></td>
        <td style="text-align:right;white-space:nowrap;">
          <form method="POST" style="display:inline;">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="kitendo" value="backup_diff">
            <input type="hidden" name="backup_id" value="<?= (int)$b['id'] ?>">
            <button class="btn btn-sm btn-ghost" type="submit">Linganisha</button>
          </form>
          <a class="btn btn-sm btn-ghost"
             href="ptp_backup_download.php?id=<?= (int)$b['id'] ?>">Pakua</a>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>
  </div>

  <?php if ($rollback && $rollback['ok']):
        $tf = $rollback['tofauti']; ?>
  <!-- ══════════ TOFAUTI YA CONFIG (Hatua ya 3c) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-code-compare"></i> Tofauti na backup ya
        <?= h($rollback['backup']['taken_at']) ?></h2>

    <?php if (!$tf['imebadilika']): ?>
      <p class="empty">
        Config ya router <strong>inalingana kabisa</strong> na backup hii.
        Hakuna cha kurudisha.
      </p>
    <?php else: ?>
      <p class="empty" style="margin-bottom:12px;">
        Mistari <strong><?= count($tf['ondolewa']) ?></strong> imeondolewa,
        <strong><?= count($tf['ongezwa']) ?></strong> imeongezwa tangu backup hii.
        Mstari wa muda wa <span class="mono">/export</span> umepuuzwa.
        <?php if ($tf['kubwa_mno']): ?>
          <br><em>Config ni kubwa mno kulinganisha mstari kwa mstari -
          imeonyeshwa kwa ujumla.</em>
        <?php endif; ?>
      </p>

      <?php
      /* Mistari inachanganywa na kupangwa kwa namba ili mabadiliko ya
       * mstari MMOJA (mf. frequency 5500 -> 5580) yaonekane pamoja.
       * Kuorodhesha "zilizoondolewa zote" kisha "zilizoongezwa zote"
       * kunatenganisha jozi na kufanya diff iwe ngumu kusoma. */
      $mistari_diff = [];
      foreach ($tf['ondolewa'] as $x) $mistari_diff[] = $x + ['aina' => '-'];
      foreach ($tf['ongezwa']  as $x) $mistari_diff[] = $x + ['aina' => '+'];
      usort($mistari_diff, function ($a, $b) {
          return [$a['no'], $a['aina'] === '-' ? 0 : 1]
             <=> [$b['no'], $b['aina'] === '-' ? 0 : 1];
      });
      ?>
      <div class="tscroll" style="max-height:420px;overflow:auto;">
        <table style="font-size:.82rem;">
          <?php foreach ($mistari_diff as $x):
                $ni_ondoa = $x['aina'] === '-'; ?>
          <tr>
            <td class="mono" style="width:56px;color:var(--text-dim);text-align:right;">
              <?= (int)$x['no'] ?></td>
            <td class="mono" style="<?= $ni_ondoa
                   ? 'color:#ff8a8a;background:rgba(255,80,80,.07);'
                   : 'color:#7ee3a8;background:rgba(60,220,130,.07);' ?>">
              <?= $ni_ondoa ? '−' : '+' ?> <?= h($x['txt']) ?></td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>

      <div class="warn" style="margin-top:14px;">
        <strong>Hakuna kitufe cha "rudisha yote", na ni kwa makusudi.</strong>
        <span class="mono">/export</span> imejaa mistari ya <span class="mono">add</span> -
        ukiiendesha juu ya config iliyopo unapata nakala mbili za kila kitu,
        siyo config ya zamani. Njia pekee ya kurudisha kila kitu ni reset,
        ambayo inakata link ya site ya mbali. Tumia orodha hii kurudisha
        <strong>kipengele unachohitaji</strong> kwa mkono kwenye Winbox,
        au bonyeza <strong>Pakua</strong> upate faili nzima.
      </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <!-- ══════════ ROUTING (Hatua ya 4) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-route"></i> Routing</h2>

    <?php $mat = $mpango_rt['ukaguzi']['matatizo'] ?? [];
          $kali  = array_filter($mat, fn($m) => $m['uzito'] === 'critical');
          $onyo  = array_filter($mat, fn($m) => $m['uzito'] === 'warning');
          $habari= array_filter($mat, fn($m) => $m['uzito'] === 'info'); ?>

    <p class="empty" style="margin-bottom:14px;">
      Mtandao wa PtP ulio sahihi ni <strong>mti</strong>: kila site inafikiwa kwa
      njia MOJA kutoka hub. Mzunguko kwenye mtandao wa wireless ni
      <strong>broadcast storm</strong> - mtandao mzima unakufa, siyo link moja.
      Kwa hiyo ukaguzi unatangulia, na route hazihesabiwi kabisa kwenye
      topology yenye mzunguko.
    </p>

    <?php if (!$mat): ?>
      <p class="empty">✅ Topology ni safi. Hakuna tatizo lililoonekana.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th style="width:92px;">Uzito</th><th>Tatizo</th></tr>
      <?php foreach (array_merge($kali, $onyo, $habari) as $m): ?>
      <tr>
        <td><span class="pill p-<?= $m['uzito']==='critical' ? 'down'
                                  : ($m['uzito']==='warning' ? 'degraded' : 'planned') ?>">
          <?= $m['uzito']==='critical' ? 'kubwa' : ($m['uzito']==='warning' ? 'onyo' : 'habari') ?>
        </span></td>
        <td><?= h($m['maelezo']) ?></td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <?php if (!$nodes): ?>
      <?php /* Grafu tupu haina hub, na ukaguzi huita hilo "critical".
               Kwa reseller ambaye hajaanza, "topolojia ina matatizo
               makubwa" ni ujumbe wa kutisha bure - hajavunja kitu. */ ?>
      <p class="empty" style="margin-top:14px;">Hakuna node ya kupangia route bado.</p>
    <?php elseif (!$mpango_rt['ok']): ?>
      <div class="warn" style="margin-top:14px;">
        <strong>Route hazijapangwa.</strong> <?= h($mpango_rt['kosa']) ?>
      </div>
    <?php elseif (!$mpango_rt['mipango']): ?>
      <p class="empty" style="margin-top:14px;">Hakuna node ya kupangia route bado.</p>
    <?php else: ?>

    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">
      Mpango kwa kila node</h3>

    <?php foreach ($mpango_rt['mipango'] as $nid => $mp):
          $cfg = ptpGenerateConfig($mp); ?>
    <details>
      <summary>
        <?= h($mp['node']['jina']) ?>
        <span style="color:var(--text-dim);font-weight:400;">
          · <?= h($mp['node']['role']) ?>
          · route <?= count($mp['routes']) ?>
          · anwani <?= count($mp['anwani']) ?>
          <?php if ($mp['node']['vlan']): ?>· VLAN <?= (int)$mp['node']['vlan'] ?><?php endif; ?>
          <?php if ($cfg['onyo']): ?>
            <span class="pill p-degraded">haijakamilika</span>
          <?php endif; ?>
        </span>
      </summary>

      <?php if ($mp['routes']): ?>
      <div class="tscroll" style="margin-top:10px;"><table>
        <tr><th>Lengo</th><th>Gateway</th><th>Kwa nini</th></tr>
        <?php foreach ($mp['routes'] as $r): ?>
        <tr>
          <td class="mono"><?= h($r['dst']) ?></td>
          <td class="mono"><?= h($r['gw']) ?></td>
          <td style="color:var(--text-dim);"><?= h($r['kwa_nini']) ?></td>
        </tr>
        <?php endforeach; ?>
      </table></div>
      <?php else: ?>
        <p class="empty" style="margin-top:10px;">Node hii haihitaji route yoyote.</p>
      <?php endif; ?>

      <?php foreach ($cfg['onyo'] as $o): ?>
        <div class="warn" style="margin-top:10px;"><?= h($o) ?></div>
      <?php endforeach; ?>

      <?php if ($cfg['amri']): ?>
      <p style="margin:14px 0 6px;font-size:.85rem;color:var(--text-dim);">
        Amri za RouterOS (ziendeshe kwa mkono kwenye Winbox - mfumo
        <strong>hauziandiki</strong>):
      </p>
      <textarea readonly class="mono" rows="<?= min(12, count($cfg['amri'])) ?>"
        style="width:100%;background:rgba(0,0,0,.35);color:var(--text);
               border:1px solid var(--border2);border-radius:8px;padding:10px;
               font-size:.8rem;resize:vertical;"
        onclick="this.select()"><?= h(implode("\n", $cfg['amri'])) ?></textarea>

      <p style="margin:12px 0 6px;font-size:.85rem;color:var(--text-dim);">
        Amri za <strong>kurudisha</strong> (zinatafuta kwa comment
        <span class="mono"><?= h(PTP_CONFIG_TAG) ?></span>, hivyo haziwezi kufuta
        kazi uliyoiweka kwa mkono):
      </p>
      <textarea readonly class="mono" rows="<?= min(12, count($cfg['rudisha'])) ?>"
        style="width:100%;background:rgba(0,0,0,.35);color:var(--text-dim);
               border:1px solid var(--border2);border-radius:8px;padding:10px;
               font-size:.8rem;resize:vertical;"
        onclick="this.select()"><?= h(implode("\n", $cfg['rudisha'])) ?></textarea>
      <?php endif; ?>
    </details>
    <?php endforeach; ?>

    <div class="warn" style="margin-top:16px;">
      <strong>Mfumo HAUANDIKI chochote kwenye router.</strong> Amri hizi ni za
      kusoma na kuendesha mwenyewe. Kabla ya kuendesha zozote kwenye site ya
      mbali, chukua backup (juu), kisha weka
      <strong>wavu wa usalama</strong>: scheduler inayoendesha amri za kurudisha
      baada ya dakika chache ikiwa hutaifuta. Ukikata link, inafyatuka na link
      inarudi; ukibaki unaifikia router, unaifuta na mabadiliko yanabaki.
    </div>
    <?php endif; ?>
  </div>

  <!-- ══════════ QUEUE ZA BANDWIDTH (Hatua ya 5) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-gauge-high"></i> Bandwidth kwa kila site</h2>

    <p class="empty" style="margin-bottom:14px;">
      Hiki ni kikomo cha <strong>site NZIMA</strong>, siyo cha mteja mmoja.
      Queue za wateja binafsi ziko kwenye hotspot ya router.
    </p>

    <?php if ($kuzidisha): ?>
    <h3 style="margin:0 0 8px;font-size:.95rem;color:var(--text-dim);">
      Ukaguzi wa kuzidisha</h3>
    <p class="empty" style="margin-bottom:10px;">
      Ukiahidi 50 Mbps kwa kila site 10 zilizo nyuma ya link ya 100 Mbps, umeuza
      500 kwenye bomba la 100. Queue zitatekeleza kikomo cha kila site
      <em>kikamilifu</em> na link bado itajaa - na malalamiko yatakuwa
      "intaneti ni polepole", siyo "queue imekosea".
    </p>
    <div class="tscroll"><table>
      <tr><th>Link</th><th>Uwezo</th><th>Imeuzwa</th><th>Site</th><th>Uwiano</th></tr>
      <?php foreach ($kuzidisha as $k): ?>
      <tr>
        <td><strong><?= h($k['link']) ?></strong></td>
        <td class="mono"><?= (int)$k['uwezo'] ?> Mbps</td>
        <td class="mono"><?= (int)$k['imeuzwa'] ?> Mbps</td>
        <td class="mono"><?= (int)$k['site'] ?></td>
        <td>
          <span class="pill p-<?= $k['uwiano'] > 2 ? 'down'
                                : ($k['uwiano'] > 1 ? 'degraded' : 'up') ?>">
            <?= h(number_format($k['uwiano'], 2)) ?>×
          </span>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">
      Queue kwa kila site</h3>
    <?php if (!$nodes): ?>
      <p class="empty">Hakuna node bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Site</th><th>Download</th><th>Upload</th><th>Priority</th><th>Hali</th><th></th></tr>
      <?php foreach ($nodes as $n):
            $nid = (int)$n['id']; $q = $queue_kwa_node[$nid] ?? null; ?>
      <tr>
        <td><strong><?= h($n['site_jina']) ?></strong></td>
        <td class="mono"><?= $q ? (int)$q['download_mbps'].' Mbps' : '—' ?></td>
        <td class="mono"><?= $q ? (int)$q['upload_mbps'].' Mbps' : '—' ?></td>
        <td class="mono"><?= $q ? (int)$q['priority'] : '—' ?></td>
        <td><?php if (!$q): ?><span class="pill p-planned">hakuna</span>
            <?php elseif ((int)$q['imewashwa'] === 1): ?><span class="pill p-up">hai</span>
            <?php else: ?><span class="pill p-degraded">imezimwa</span><?php endif; ?></td>
        <td style="text-align:right;">
          <details style="display:inline-block;margin:0;">
            <summary style="padding:0;"><?= $q ? 'Hariri' : 'Weka' ?></summary>
            <form method="POST" style="margin-top:9px;text-align:left;min-width:300px;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="queue_set">
              <input type="hidden" name="node_id" value="<?= $nid ?>">
              <div class="grid">
                <div><label>Download (Mbps)</label>
                  <input name="download_mbps" type="number" min="1" max="100000" required
                         class="mono" value="<?= $q ? (int)$q['download_mbps'] : '' ?>"></div>
                <div><label>Upload (Mbps)</label>
                  <input name="upload_mbps" type="number" min="1" max="100000" required
                         class="mono" value="<?= $q ? (int)$q['upload_mbps'] : '' ?>"></div>
                <div><label>Priority (1 juu – 8 chini)</label>
                  <input name="priority" type="number" min="1" max="8" class="mono"
                         value="<?= $q ? (int)$q['priority'] : 8 ?>"></div>
                <div><label style="display:flex;align-items:center;gap:8px;margin-top:22px;">
                  <input type="checkbox" name="imewashwa" style="width:auto;"
                         <?= (!$q || (int)$q['imewashwa'] === 1) ? 'checked' : '' ?>>
                  Imewashwa</label></div>
              </div>
              <button class="btn btn-sm" type="submit">Hifadhi</button>
            </form>
            <?php if ($q): ?>
            <form method="POST" style="margin-top:7px;text-align:left;"
                  onsubmit="return confirm('Futa queue ya <?= h($n['site_jina']) ?>?');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="queue_delete">
              <input type="hidden" name="node_id" value="<?= $nid ?>">
              <button class="btn btn-sm btn-red" type="submit">Futa</button>
            </form>
            <?php endif; ?>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <?php
    $amri_q = []; $rudisha_q = [];
    foreach ($queues as $q) {
        $lan = null;
        foreach ($anwani as $a)
            if ($a['assigned_type'] === 'site_lan'
                && (int)$a['assigned_id'] === (int)$q['node_id']) $lan = $a['cidr'];
        $cq = ptpGenerateQueueConfig($q, $lan);
        $amri_q    = array_merge($amri_q, $cq['amri']);
        $rudisha_q = array_merge($rudisha_q, $cq['rudisha']);
    }
    if ($amri_q): ?>
    <p style="margin:16px 0 6px;font-size:.85rem;color:var(--text-dim);">
      Amri za RouterOS kwa queue (mfumo <strong>hauziandiki</strong>):
    </p>
    <textarea readonly class="mono" rows="<?= min(10, count($amri_q)) ?>"
      style="width:100%;background:rgba(0,0,0,.35);color:var(--text);
             border:1px solid var(--border2);border-radius:8px;padding:10px;
             font-size:.8rem;resize:vertical;"
      onclick="this.select()"><?= h(implode("\n", $amri_q)) ?></textarea>
    <p style="margin:12px 0 6px;font-size:.85rem;color:var(--text-dim);">
      Za kurudisha:
    </p>
    <textarea readonly class="mono" rows="<?= min(10, count($rudisha_q)) ?>"
      style="width:100%;background:rgba(0,0,0,.35);color:var(--text-dim);
             border:1px solid var(--border2);border-radius:8px;padding:10px;
             font-size:.8rem;resize:vertical;"
      onclick="this.select()"><?= h(implode("\n", $rudisha_q)) ?></textarea>
    <?php endif; ?>
  </div>

  <!-- ══════════ NJIA ZA ZIADA NA INTANETI MBADALA (Hatua ya 6) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-shuffle"></i> Njia za ziada na intaneti mbadala</h2>

    <p class="empty" style="margin-bottom:14px;">
      Hatua hii inajibu swali moja: <strong>link ya hub ikifa, site inakufa
      au inaendelea?</strong> Majibu ni mawili — njia ya pili ya redio
      (OSPF inaichagua yenyewe) au ISP wa hapo kama mbadala. Bila mojawapo,
      site inakufa, na jedwali hili linasema hivyo wazi.
    </p>

    <div class="note" style="margin-bottom:16px;">
      <strong>Mzunguko wa redio uliobridge ni hatari; uliorouted ni failover.</strong>
      Hatua ya 4 ilikataa mzunguko <em>wowote</em> kwa sababu bridge mbili
      zinazozunguka hutengeneza broadcast storm inayoua mtandao. Lakini link
      zenye transit /30 na OSPF pande ZOTE MBILI hazibridge — zinarouted, na
      hapo mzunguko ni njia ya pili halali. Kwa hiyo ukaguzi wa juu sasa
      unauita <em>habari</em>, siyo kosa — <strong>lakini</strong> masharti
      yote mawili yanahitajika: transit pekee, au OSPF upande mmoja pekee,
      bado ni kosa kubwa.
    </div>

    <!-- ── Mpango wa failover ── -->
    <h3 style="margin:0 0 8px;font-size:.95rem;color:var(--text-dim);">
      Nini kinatokea link ya hub ikifa</h3>
    <?php if (!$nodes): ?>
      <?php /* Reseller asiye na node BADO hajavunja chochote. Kumwambia
               "topolojia ina matatizo makubwa" - ndivyo ukaguzi unavyosema
               kwa grafu tupu - kungemtisha bure. */ ?>
      <p class="empty">Hakuna node bado. Ongeza site na link kwanza, kisha
        ukurasa huu utakuonyesha kinachotokea link ya hub ikifa.</p>
    <?php elseif (!$failover['ok']): ?>
      <p class="empty"><?= h($failover['kosa']) ?></p>
    <?php elseif (!$failover['safu']): ?>
      <p class="empty">Hakuna node yenye njia bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Site</th><th>Jukumu</th><th>Lango la kawaida</th>
          <th>Mbadala</th><th>Distance</th><th>Uchunguzi</th><th>Hali</th></tr>
      <?php foreach ($failover['safu'] as $f): ?>
      <tr>
        <td><strong><?= h($f['node']['jina']) ?></strong></td>
        <td><span class="pill p-<?= $f['node']['role'] === 'hub' ? 'up' : 'planned' ?>">
          <?= h($f['node']['role']) ?></span></td>
        <td class="mono"><?= h($f['hub_gw'] ?? '—') ?></td>
        <td class="mono"><?= h($f['mbadala'] ?? '—') ?></td>
        <td class="mono"><?= $f['distance'] !== null ? (int)$f['distance'] : '—' ?></td>
        <td class="mono"><?= h($f['uchunguzi'] ?? '—') ?></td>
        <td><span class="pill p-<?= $f['hatari'] ? 'down' : 'up' ?>">
          <?= h($f['hali']) ?></span></td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <!-- ── OSPF kwa kila node ── -->
    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">
      OSPF kwa kila node</h3>
    <p class="empty" style="margin-bottom:10px;">
      Mtandao wenye mti mmoja <strong>hauhitaji OSPF</strong> — route tulivu
      za Hatua ya 4 zinatosha na ni rahisi kuzifuatilia. Washa OSPF pale tu
      kuna njia ya pili ya kweli. Kuiwasha hutenga mgmt /32 kama
      <span class="mono">router-id</span>, kwa sababu OSPF haianzi bila hiyo.
    </p>
    <?php if (!$nodes): ?>
      <p class="empty">Hakuna node bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Site</th><th>OSPF</th><th>Area</th><th>router-id</th>
          <th>RouterOS</th><th></th></tr>
      <?php foreach ($nodes as $n):
            $nid = (int)$n['id'];
            $o   = $ospf[$nid]   ?? null;
            $gn  = $graph6['nodes'][$nid] ?? null; ?>
      <tr>
        <td><strong><?= h($n['site_jina']) ?></strong></td>
        <td><?php if (!$o): ?><span class="pill p-planned">hakuna</span>
            <?php elseif ((int)$o['imewashwa'] === 1): ?><span class="pill p-up">hai</span>
            <?php else: ?><span class="pill p-degraded">imezimwa</span><?php endif; ?></td>
        <td class="mono"><?= h($o['area'] ?? '—') ?></td>
        <td class="mono"><?= h($gn['router_id'] ?? '—') ?></td>
        <td class="mono"><?= h($gn['ros'] ?? 'haijulikani') ?></td>
        <td style="text-align:right;">
          <details style="display:inline-block;margin:0;">
            <summary style="padding:0;"><?= $o ? 'Hariri' : 'Weka' ?></summary>
            <form method="POST" style="margin-top:9px;text-align:left;min-width:260px;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="ospf_set">
              <input type="hidden" name="node_id" value="<?= $nid ?>">
              <div class="grid">
                <div><label>Area (mtindo wa IP)</label>
                  <input name="area" class="mono" maxlength="15" required
                         value="<?= h($o['area'] ?? '0.0.0.0') ?>"></div>
                <div><label style="display:flex;align-items:center;gap:8px;margin-top:22px;">
                  <input type="checkbox" name="imewashwa" style="width:auto;"
                         <?= ($o && (int)$o['imewashwa'] === 1) ? 'checked' : '' ?>>
                  Imewashwa</label></div>
              </div>
              <button class="btn btn-sm" type="submit">Hifadhi</button>
            </form>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <!-- ── Intaneti mbadala ── -->
    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">
      Intaneti mbadala ya kila site</h3>
    <p class="empty" style="margin-bottom:10px;">
      <strong>Distance LAZIMA iwe kubwa kuliko <?= PTP_HUB_DISTANCE ?></strong>
      (ya njia ya hub). Ikiwa ndogo au sawa, site ingeacha kutumia hub
      <em>kabisa</em> — trafiki ya wateja ingetoka kwa ISP wa hapo kimyakimya
      na bili ya hub ingebaki ikilipwa bure.
      IP ya uchunguzi ni muhimu: bila yake <span class="mono">check-gateway=ping</span>
      inapima lango la ISP pekee, hivyo ISP akiwa hai lakini intaneti imekufa,
      failover <em>haitatokea</em>.
    </p>
    <?php if (!$nodes): ?>
      <p class="empty">Hakuna node bado.</p>
    <?php else: ?>
    <div class="tscroll"><table>
      <tr><th>Site</th><th>Lango la ISP</th><th>Interface</th>
          <th>Distance</th><th>Uchunguzi</th><th>Hali</th><th></th></tr>
      <?php foreach ($nodes as $n):
            $nid = (int)$n['id']; $mb = $mbadala[$nid] ?? null; ?>
      <tr>
        <td><strong><?= h($n['site_jina']) ?></strong></td>
        <td class="mono"><?= h($mb['gateway'] ?? '—') ?></td>
        <td class="mono"><?= h($mb['interface'] ?? '—') ?></td>
        <td class="mono"><?= $mb ? (int)$mb['distance'] : '—' ?></td>
        <td class="mono"><?= h($mb['uchunguzi'] ?? '—') ?></td>
        <td><?php if (!$mb): ?><span class="pill p-planned">hakuna</span>
            <?php elseif ((int)$mb['imewashwa'] === 1): ?><span class="pill p-up">hai</span>
            <?php else: ?><span class="pill p-degraded">imezimwa</span><?php endif; ?></td>
        <td style="text-align:right;">
          <details style="display:inline-block;margin:0;">
            <summary style="padding:0;"><?= $mb ? 'Hariri' : 'Weka' ?></summary>
            <form method="POST" style="margin-top:9px;text-align:left;min-width:300px;">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="internet_set">
              <input type="hidden" name="node_id" value="<?= $nid ?>">
              <div class="grid">
                <div><label>Lango la ISP (IPv4)</label>
                  <input name="gateway" class="mono" required maxlength="45"
                         placeholder="192.168.88.1"
                         value="<?= h($mb['gateway'] ?? '') ?>"></div>
                <div><label>Interface (si lazima)</label>
                  <input name="interface" class="mono" maxlength="64"
                         placeholder="ether2"
                         value="<?= h($mb['interface'] ?? '') ?>"></div>
                <div><label>Distance (&gt; <?= PTP_HUB_DISTANCE ?>)</label>
                  <input name="distance" type="number" class="mono"
                         min="<?= PTP_HUB_DISTANCE + 1 ?>" max="255" required
                         value="<?= $mb ? (int)$mb['distance'] : PTP_BACKUP_DISTANCE ?>"></div>
                <div><label>IP ya uchunguzi</label>
                  <input name="uchunguzi" class="mono" maxlength="45"
                         placeholder="8.8.8.8"
                         value="<?= h($mb['uchunguzi'] ?? '') ?>"></div>
                <div><label style="display:flex;align-items:center;gap:8px;margin-top:22px;">
                  <input type="checkbox" name="imewashwa" style="width:auto;"
                         <?= (!$mb || (int)$mb['imewashwa'] === 1) ? 'checked' : '' ?>>
                  Imewashwa</label></div>
              </div>
              <button class="btn btn-sm" type="submit">Hifadhi</button>
            </form>
            <?php if ($mb): ?>
            <form method="POST" style="margin-top:7px;text-align:left;"
                  onsubmit="return confirm('Futa intaneti mbadala ya <?= h($n['site_jina']) ?>?');">
              <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
              <input type="hidden" name="kitendo" value="internet_delete">
              <input type="hidden" name="node_id" value="<?= $nid ?>">
              <button class="btn btn-sm btn-red" type="submit">Futa</button>
            </form>
            <?php endif; ?>
          </details>
        </td>
      </tr>
      <?php endforeach; ?>
    </table></div>
    <?php endif; ?>

    <!-- ── Amri zilizotengenezwa, KWA KILA NODE ── -->
    <?php
    /* ⚠️ KWA KILA NODE PEKEE, siyo zote kwenye kisanduku kimoja.
     * Amri za OSPF zina `router-id` ya node ile PEKEE. Zikiwa pamoja,
     * mtu akikopi kisanduku kizima na kukipeleka kwenye router MOJA
     * angeweka router-id tatu tofauti kwenye router hiyo moja, na OSPF
     * ingechafuka. Hatua ya 4 ilifanya hivi vizuri; hapa tunafuata.
     *
     * Gharama = bandwidth ya marejeo / Mbps ya link, hivyo link ya 100
     * ni 1 na ya 20 ni 5 - OSPF inachagua redio pana yenyewe. */
    $sehemu_6 = [];      // node_id => ['jina','amri','rudisha','onyo']

    foreach ($graph6['nodes'] as $nid6 => $gn) {
        if (empty($gn['ospf'])) continue;
        $link_zake = [];
        foreach ($graph6['adj'][$nid6] ?? [] as $hatua) {
            $l = $graph6['links'][$hatua['link']] ?? null;
            if ($l === null) continue;
            $link_zake[] = [
                'jina'      => $l['jina'],
                'cidr'      => $l['cidr'],
                'interface' => ptpLinkIface($l, $nid6),
                'cost'      => ptpOspfCost($l['expected_mbps'], $l['ospf_cost']),
            ];
        }
        $c = ptpGenerateOspfConfig($gn, $link_zake, $gn['ros']);
        $sehemu_6[$nid6] = ['jina' => $gn['jina'], 'amri' => $c['amri'],
                            'rudisha' => $c['rudisha'], 'onyo' => $c['onyo']];
    }

    /* Intaneti mbadala: lango la hub linatoka kwenye mpango wa route,
     * siyo kubahatisha - bila hilo route ya kawaida haitengenezwi na
     * "mbadala" ingekuwa njia PEKEE. */
    foreach ($mbadala as $nid6 => $mb) {
        $hub_gw = null;
        foreach ($mpango_rt['mipango'][$nid6]['routes'] ?? [] as $r)
            if ($r['dst'] === '0.0.0.0/0') { $hub_gw = $r['gw']; break; }
        $c = ptpGenerateBackupInternet($mb, $hub_gw);
        if (!isset($sehemu_6[$nid6]))
            $sehemu_6[$nid6] = ['jina' => $graph6['nodes'][$nid6]['jina']
                                          ?? ('node #' . (int)$nid6),
                                'amri' => [], 'rudisha' => [], 'onyo' => []];
        $sehemu_6[$nid6]['amri']    = array_merge($sehemu_6[$nid6]['amri'], $c['amri']);
        $sehemu_6[$nid6]['rudisha'] = array_merge($sehemu_6[$nid6]['rudisha'], $c['rudisha']);
        $sehemu_6[$nid6]['onyo']    = array_merge($sehemu_6[$nid6]['onyo'], $c['onyo']);
    }
    ?>

    <?php if ($sehemu_6): ?>
    <h3 style="margin:18px 0 8px;font-size:.95rem;color:var(--text-dim);">
      Amri za RouterOS kwa kila node</h3>
    <div class="note" style="margin-bottom:12px;">
      Kisanduku kimoja = <strong>router MMOJA</strong>. Amri za OSPF zina
      <span class="mono">router-id</span> ya node ile pekee, hivyo kukopi
      sehemu mbili kwenye router moja kunaweka router-id mbili na kuchafua
      OSPF. Mfumo <strong>hauziandiki</strong> - zinakopiwa kwa mkono kwenye
      Winbox.
    </div>
    <?php foreach ($sehemu_6 as $nid6 => $sh): ?>
    <details>
      <summary>
        <?= h($sh['jina']) ?>
        <span style="color:var(--text-dim);font-weight:400;">
          · amri <?= count($sh['amri']) ?>
          <?php if ($sh['onyo']): ?>
            <span class="pill p-degraded">onyo <?= count($sh['onyo']) ?></span>
          <?php endif; ?>
        </span>
      </summary>

      <?php foreach ($sh['onyo'] as $o): ?>
        <div class="warn" style="margin-top:10px;"><?= h($o) ?></div>
      <?php endforeach; ?>

      <?php if ($sh['amri']): ?>
      <p style="margin:14px 0 6px;font-size:.85rem;color:var(--text-dim);">
        Amri za router hii:
      </p>
      <textarea readonly class="mono" rows="<?= min(12, count($sh['amri'])) ?>"
        style="width:100%;background:rgba(0,0,0,.35);color:var(--text);
               border:1px solid var(--border2);border-radius:8px;padding:10px;
               font-size:.8rem;resize:vertical;"
        onclick="this.select()"><?= h(implode("\n", $sh['amri'])) ?></textarea>

      <p style="margin:12px 0 6px;font-size:.85rem;color:var(--text-dim);">
        Amri za <strong>kurudisha</strong> (zinatafuta kwa comment
        <span class="mono"><?= h(PTP_CONFIG_TAG) ?></span>, hivyo haziwezi kufuta
        kazi uliyoiweka kwa mkono):
      </p>
      <textarea readonly class="mono" rows="<?= min(12, count($sh['rudisha'])) ?>"
        style="width:100%;background:rgba(0,0,0,.35);color:var(--text-dim);
               border:1px solid var(--border2);border-radius:8px;padding:10px;
               font-size:.8rem;resize:vertical;"
        onclick="this.select()"><?= h(implode("\n", $sh['rudisha'])) ?></textarea>
      <?php else: ?>
        <p class="empty" style="margin-top:10px;">Hakuna amri kwa node hii.</p>
      <?php endif; ?>
    </details>
    <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- ══════════ RUHUSA (Hatua ya 5) ══════════ -->
  <div class="card">
    <h2><i class="fa-solid fa-user-shield"></i> Ruhusa zako za PtP</h2>

    <div class="tscroll"><table>
      <tr><th>Ruhusa</th><th>Hali</th><th>Chanzo</th><th>Maelezo</th></tr>
      <?php foreach ($ruhusa_za_user as $jina_r => $r): ?>
      <tr>
        <td class="mono"><?= h($jina_r) ?></td>
        <td><span class="pill p-<?= $r['hali'] ? 'up' : 'down' ?>">
          <?= $r['hali'] ? 'ruhusa' : 'imekataliwa' ?></span></td>
        <td style="color:var(--text-dim);"><?= h($r['chanzo']) ?></td>
        <td style="color:var(--text-dim);"><?= h($r['maelezo'] ?: '—') ?></td>
      </tr>
      <?php endforeach; ?>
    </table></div>

    <div class="note" style="margin-top:14px;">
      <strong>ptp_write imekataliwa kwa kila mtu kwa chaguo-msingi</strong>, admin
      akiwemo. Hilo ni kusudi: ndilo lango linalohitajika kabla reseller
      kujihudumia mwenyewe (§13.4). Hata ikitolewa, andiko bado linapita kwenye
      ukaguzi wa backup - ni malango MAWILI tofauti, siyo moja.
    </div>

    <?php if ($is_admin): ?>
    <details>
      <summary>Badilisha ruhusa ya mtumiaji (msimamizi)</summary>
      <form method="POST" style="margin-top:10px;">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="ruhusa_set">
        <div class="grid">
          <div><label>Mtumiaji</label><select name="lengo_user_id" required>
            <option value="">— chagua —</option>
            <?php foreach ($watumiaji as $w): ?>
              <option value="<?= (int)$w['id'] ?>"><?= h($w['username']) ?>
                (<?= h($w['role']) ?>)</option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Ruhusa</label><select name="ruhusa">
            <?php foreach (array_keys(PTP_RUHUSA_CHAGUO) as $r): ?>
              <option value="<?= h($r) ?>"><?= h($r) ?></option>
            <?php endforeach; ?>
          </select></div>
          <div><label>Hali</label><select name="hali">
            <option value="ruhusu">ruhusu</option>
            <option value="kataa">kataa</option>
          </select></div>
          <div><label>Sababu (inahifadhiwa)</label>
            <input name="maelezo" maxlength="255" placeholder="mfano: pilot ya Kinyasini"></div>
        </div>
        <button class="btn btn-sm" type="submit">Hifadhi ruhusa</button>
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
/* ═══════════════════════════════════════════════════════════════
   CHATI ZA AFYA YA LINK  (Hatua ya 2)

   Vipimo vina MIZANI TOFAUTI (dBm, %, Mbps, ms), hivyo kila kimoja
   kinapata chati yake - "small multiples". HAKUNA chati ya axis MBILI:
   mizani miwili kwenye chati moja ndiyo kosa la kwanza la chati, na
   inafanya mtu aone uhusiano usiokuwepo.

   Kutuma/kupokea VINASHIRIKI chati moja kwa sababu vina kipimo KILE
   KILE (Mbps) - hiyo ni axis moja, siyo mbili.

   Nukta tupu HAIKISIWI - mstari unakatika. Poller inaweza kukosa
   kipimo (mzunguko wa kwanza hauna kasi), na kuunganisha pengo
   kungedai tulipima kitu tusichopima.
   ═══════════════════════════════════════════════════════════════ */
const C_RANGI = { signal:'#338ced', ccq:'#00a888', tx:'#e76624', rx:'#338ced', latency:'#00a888' };
const C_SURFACE = '#0d1b17';   // surface ya ukurasa - ring ya nukta ya mwisho
const C_GRID    = 'rgba(255,255,255,0.13)';
const C_SAA     = {};          // link_id -> saa zilizochaguliwa

let ctipEl = null;
function ctip(){
    if (!ctipEl){ ctipEl = document.createElement('div'); ctipEl.className='ctip';
                  document.body.appendChild(ctipEl); }
    return ctipEl;
}

function chatiLink(id, btn){
    const box = document.getElementById('chati-' + id);
    if (box.style.display === 'block'){ box.style.display='none'; return; }
    box.style.display = 'block';
    pakuaChati(id);
}

function pakuaChati(id){
    const box = document.getElementById('chati-' + id);
    const saa = C_SAA[id] || 24;
    box.innerHTML = '<div class="hakuna"><i class="fa-solid fa-spinner fa-spin"></i> inapakua...</div>';

    fetch('ptp_metrics.php?link_id=' + encodeURIComponent(id) + '&saa=' + encodeURIComponent(saa))
      .then(r => r.json())
      .then(d => {
        if (d.status !== 'success'){
            box.innerHTML = '<div class="hakuna">' + esc(d.message || 'Imeshindikana.') + '</div>';
            return;
        }
        box.innerHTML = '';

        // ── vichwa: muhtasari + vitufe vya kipindi + jedwali ──
        const vich = document.createElement('div');
        vich.className = 'chati-vichwa';
        const hali = document.createElement('span');
        hali.innerHTML = '<span class="pill p-' +
            (['up','down','degraded'].includes(d.link.hali) ? d.link.hali : 'planned') + '">' +
            esc(d.link.hali) + '</span>';
        vich.appendChild(hali);
        const idadi = document.createElement('span');
        idadi.textContent = d.idadi + ' vipimo · saa ' + d.saa;
        idadi.style.color = 'var(--text-muted)';
        vich.appendChild(idadi);

        const muda = document.createElement('div');
        muda.className = 'muda';
        [[6,'6s'],[24,'24s'],[168,'7 siku']].forEach(([h,lbl]) => {
            const b = document.createElement('button');
            b.textContent = lbl;
            if ((C_SAA[id]||24) === h) b.className = 'active';
            b.onclick = () => { C_SAA[id] = h; pakuaChati(id); };
            muda.appendChild(b);
        });
        const bj = document.createElement('button');
        bj.textContent = 'Jedwali';
        bj.onclick = () => {
            const t = box.querySelector('.jedwali-data');
            const ime = t.style.display === 'block';
            t.style.display = ime ? 'none' : 'block';
            bj.className = ime ? '' : 'active';
        };
        muda.appendChild(bj);
        vich.appendChild(muda);
        box.appendChild(vich);

        if (!d.idadi){
            const p = document.createElement('div');
            p.className = 'hakuna';
            p.textContent = 'Hakuna kipimo katika kipindi hiki. Poller inaendesha kila dakika 5 - '
                          + 'kama link ni mpya, subiri mzunguko mmoja.';
            box.appendChild(p);
            return;
        }

        const grid = document.createElement('div');
        grid.className = 'chati-grid';
        box.appendChild(grid);

        const m = d.mfululizo;
        // Chati nne. Kutuma+kupokea pamoja (kipimo kimoja: Mbps).
        chora(grid, d.muda, [sm(m.signal,'signal')],              'Signal', 'dBm');
        chora(grid, d.muda, [sm(m.ccq,'ccq')],                    'CCQ', '%');
        chora(grid, d.muda, [sm(m.tx,'tx'), sm(m.rx,'rx')],       'Kasi', 'Mbps');
        chora(grid, d.muda, [sm(m.latency,'latency')],            'Latency', 'ms');

        // Upotevu wa packet: thamani MOJA, siyo chati - stat tile.
        const up = m.loss;
        const kiasi = document.createElement('div');
        kiasi.className = 'chati';
        const mwisho = [...up.data].reverse().find(v => v !== null);
        kiasi.innerHTML = '<h5>Upotevu wa packet <span>wastani ' +
            (up.wastani === null ? '—' : up.wastani + '%') + '</span></h5>';
        const big = document.createElement('div');
        big.style.cssText = "font-family:'Syne',sans-serif;font-size:1.9rem;font-weight:800;"
                          + 'padding:12px 0 18px;';
        big.textContent = (mwisho === null || mwisho === undefined) ? '—' : mwisho + '%';
        if (mwisho !== null && mwisho !== undefined && mwisho > 0){
            big.style.color = mwisho >= 20 ? '#dc3c3d' : '#fbb315';   // status, siyo mfululizo
        }
        kiasi.appendChild(big);
        grid.appendChild(kiasi);

        // ── jedwali (ufikiaji: data bila kuhover) ──
        const jd = document.createElement('div');
        jd.className = 'jedwali-data';
        const tbl = document.createElement('table');
        const vichwa = ['Muda','Signal dBm','CCQ %','Tx Mbps','Rx Mbps','Latency ms','Upotevu %'];
        const tr0 = document.createElement('tr');
        vichwa.forEach(v => { const th=document.createElement('th'); th.textContent=v; tr0.appendChild(th); });
        tbl.appendChild(tr0);
        for (let i = d.muda.length - 1; i >= 0; i--){
            const tr = document.createElement('tr');
            [d.muda[i], m.signal.data[i], m.ccq.data[i], m.tx.data[i],
             m.rx.data[i], m.latency.data[i], m.loss.data[i]].forEach(v => {
                const td = document.createElement('td');
                td.className = 'mono';
                td.textContent = (v === null || v === undefined) ? '—' : v;
                tr.appendChild(td);
            });
            tbl.appendChild(tr);
        }
        jd.appendChild(tbl);
        box.appendChild(jd);
      })
      .catch(() => { box.innerHTML = '<div class="hakuna">Hitilafu ya mtandao.</div>'; });
}

const C_FUPI = { tx:'Tx', rx:'Rx', signal:'Signal', ccq:'CCQ', latency:'Latency' };
// `fupi` ni kwa kichwa cha chati PEKEE - nafasi hapo ni finyu na
// jina refu hujivunja mstari, likifanya kadi moja iwe ndefu kuliko
// zingine. Legend na tooltip zinabeba jina KAMILI, hivyo hakuna
// maana inayopotea.
function sm(x, ufunguo){ return { jina:x.jina, fupi:(C_FUPI[ufunguo]||x.jina),
                                  data:x.data, wastani:x.wastani, rangi:C_RANGI[ufunguo] }; }

/**
 * Chati moja ndogo. Mfululizo mmoja au zaidi, KIPIMO KIMOJA, axis MOJA.
 */
function chora(mzazi, muda, mfululizo, kichwa, kipimo){
    const kadi = document.createElement('div');
    kadi.className = 'chati';

    const zote = [];
    mfululizo.forEach(s => s.data.forEach(v => { if (v !== null && v !== undefined) zote.push(v); }));

    const h5 = document.createElement('h5');
    const mwishoYa = sr => { const v = [...sr.data].reverse().find(x => x !== null && x !== undefined);
                             return (v === undefined) ? '—' : v; };
    const kn = document.createElement('span');          // maandishi: text ink, SIYO rangi ya data
    // Kipimo kinakaa kwenye KICHWA kwa mfululizo miwili - kikiwa mwishoni
    // mwa thamani mbili mstari hujivunja na kadi hii huwa ndefu kuliko
    // zingine kwenye grid.
    kn.textContent = mfululizo.length > 1
        ? mfululizo.map(s => s.fupi + ' ' + mwishoYa(s)).join(' · ')
        : mwishoYa(mfululizo[0]) + ' ' + kipimo
          + (mfululizo[0].wastani === null ? '' : ' · wastani ' + mfululizo[0].wastani);
    h5.appendChild(document.createTextNode(mfululizo.length > 1 ? kichwa + ' (' + kipimo + ')' : kichwa));
    h5.appendChild(kn);
    kadi.appendChild(h5);

    if (!zote.length){
        const p = document.createElement('div');
        p.className = 'hakuna';
        p.textContent = 'hakuna kipimo';
        kadi.appendChild(p);
        mzazi.appendChild(kadi);
        return;
    }

    // Mizani: tunaacha nafasi kidogo juu/chini ili mstari usigande ukingoni.
    let lo = Math.min(...zote), hi = Math.max(...zote);
    if (lo === hi){ lo -= 1; hi += 1; }
    const nafasi = (hi - lo) * 0.14;
    lo -= nafasi; hi += nafasi;

    const W = 300, H = 76, PL = 4, PR = 34, PT = 8, PB = 14;
    const NS = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H);
    svg.setAttribute('preserveAspectRatio', 'none');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', kichwa + ' (' + kipimo + '), vipimo ' + muda.length);

    const n = muda.length;
    const X = i => PL + (n <= 1 ? 0 : (i / (n - 1)) * (W - PL - PR));
    const Y = v => PT + (1 - (v - lo) / (hi - lo)) * (H - PT - PB);

    // ── gridlines: hairline 1px, solid, recessive (juu/kati/chini) ──
    [lo + nafasi, (lo + hi) / 2, hi - nafasi].forEach((gv, k) => {
        const ln = document.createElementNS(NS, 'line');
        ln.setAttribute('x1', PL); ln.setAttribute('x2', W - PR);
        ln.setAttribute('y1', Y(gv)); ln.setAttribute('y2', Y(gv));
        ln.setAttribute('stroke', C_GRID);
        ln.setAttribute('stroke-width', '1');
        svg.appendChild(ln);
        if (k !== 1){
            const tx = document.createElementNS(NS, 'text');
            tx.setAttribute('x', W - PR + 4);
            tx.setAttribute('y', Y(gv) + 3);
            tx.setAttribute('fill', 'rgba(255,255,255,0.40)');
            tx.setAttribute('font-size', '8');
            tx.setAttribute('font-family', "'Space Mono', monospace");
            tx.textContent = Math.round(gv * 10) / 10;
            svg.appendChild(tx);
        }
    });

    // ── mistari: 2px, round join/cap, pengo HALIUNGANISHWI ──
    mfululizo.forEach(sr => {
        let d = '', ndani = false, mwishoI = -1;
        sr.data.forEach((v, i) => {
            if (v === null || v === undefined){ ndani = false; return; }
            d += (ndani ? ' L' : ' M') + X(i).toFixed(1) + ' ' + Y(v).toFixed(1);
            ndani = true; mwishoI = i;
        });
        if (!d) return;
        const path = document.createElementNS(NS, 'path');
        path.setAttribute('d', d.trim());
        path.setAttribute('fill', 'none');
        path.setAttribute('stroke', sr.rangi);
        path.setAttribute('stroke-width', '2');
        path.setAttribute('stroke-linejoin', 'round');
        path.setAttribute('stroke-linecap', 'round');
        svg.appendChild(path);

        // nukta ya mwisho: r=4 (8px) + ring 2px ya rangi ya surface
        if (mwishoI >= 0){
            const c = document.createElementNS(NS, 'circle');
            c.setAttribute('cx', X(mwishoI)); c.setAttribute('cy', Y(sr.data[mwishoI]));
            c.setAttribute('r', '4');
            c.setAttribute('fill', sr.rangi);
            c.setAttribute('stroke', C_SURFACE);
            c.setAttribute('stroke-width', '2');
            svg.appendChild(c);
            // Thamani ya mwisho HAIANDIKWI ndani ya SVG. Kwa mfululizo
            // miwili lebo mbili hugongana kwenye ukingo wa kulia, na pia
            // hugongana na namba za axis. Badala yake inaonyeshwa kwenye
            // kichwa cha chati, ambapo haiwezi kugongana na kitu chochote.
        }
    });

    // ── crosshair: inashika X iliyo KARIBU, siyo mstari wa 2px ──
    const hair = document.createElementNS(NS, 'line');
    hair.setAttribute('y1', PT); hair.setAttribute('y2', H - PB);
    hair.setAttribute('stroke', 'rgba(255,255,255,0.45)');
    hair.setAttribute('stroke-width', '1');
    hair.style.display = 'none';
    svg.appendChild(hair);

    const hit = document.createElementNS(NS, 'rect');
    hit.setAttribute('x', 0); hit.setAttribute('y', 0);
    hit.setAttribute('width', W); hit.setAttribute('height', H);
    hit.setAttribute('fill', 'transparent');
    hit.style.cursor = 'crosshair';
    svg.appendChild(hit);

    function onMove(ev){
        const r = svg.getBoundingClientRect();
        const px = ((ev.clientX - r.left) / r.width) * W;
        let bora = 0, umbali = Infinity;
        for (let i = 0; i < n; i++){
            const dd = Math.abs(X(i) - px);
            if (dd < umbali){ umbali = dd; bora = i; }
        }
        hair.setAttribute('x1', X(bora)); hair.setAttribute('x2', X(bora));
        hair.style.display = '';
        const t = ctip();
        t.innerHTML = '';
        const hd = document.createElement('div');
        hd.innerHTML = '<i></i>';
        hd.querySelector('i').textContent = muda[bora];
        t.appendChild(hd);
        // tooltip MOJA, mfululizo WOTE kwenye X hiyo
        mfululizo.forEach(sr => {
            const row = document.createElement('div');
            const sw = document.createElement('span');
            sw.className = 'cswatch';
            sw.style.background = sr.rangi;
            row.appendChild(sw);
            const nm = document.createElement('span');
            nm.textContent = sr.jina + ': ';
            row.appendChild(nm);
            const b = document.createElement('b');
            const v = sr.data[bora];
            b.textContent = (v === null || v === undefined) ? '—' : v + ' ' + kipimo;
            row.appendChild(b);
            t.appendChild(row);
        });
        t.style.display = 'block';
        const tw = t.offsetWidth, th = t.offsetHeight;
        let lx = ev.clientX + 14, ly = ev.clientY - th / 2;
        if (lx + tw > window.innerWidth - 8) lx = ev.clientX - tw - 14;
        if (ly < 8) ly = 8;
        if (ly + th > window.innerHeight - 8) ly = window.innerHeight - th - 8;
        t.style.left = lx + 'px';
        t.style.top  = ly + 'px';
    }
    function onLeave(){ hair.style.display='none'; if (ctipEl) ctipEl.style.display='none'; }
    svg.addEventListener('pointermove', onMove);
    svg.addEventListener('pointerleave', onLeave);

    kadi.appendChild(svg);

    // Legend: INAHITAJIKA kwa mfululizo 2+; mfululizo mmoja kichwa
    // kinautaja, hivyo hakuna box ya legend.
    if (mfululizo.length > 1){
        const lg = document.createElement('div');
        lg.style.cssText = 'display:flex;gap:12px;font-size:.74rem;color:var(--text-dim);padding:2px 0 4px;';
        mfululizo.forEach(sr => {
            const it = document.createElement('span');
            const sw = document.createElement('span');
            sw.className = 'cswatch'; sw.style.background = sr.rangi;
            it.appendChild(sw);
            const nm = document.createElement('span');
            nm.textContent = sr.jina;
            it.appendChild(nm);
            lg.appendChild(it);
        });
        kadi.appendChild(lg);
    }
    mzazi.appendChild(kadi);
}

function esc(s){
    return String(s == null ? '' : s)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;')
        .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
</script>
</body>
</html>
