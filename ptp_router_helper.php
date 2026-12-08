<?php
/**
 * ptp_router_helper.php  —  PtP Phase 1 (KUSOMA PEKEE)
 * =====================================================================
 * Msaidizi wa miundombinu ya Point-to-Point. Phase 1 ina KANUNI MOJA
 * KUBWA: **hakuna andiko lolote kwenye router.** Kila amri inayotumwa
 * kwa RouterOS LAZIMA iwe ya `/print`.
 *
 * Hii siyo ahadi ya maneno - inasimamishwa kwa msimbo. Kila amri
 * inapita kwenye ptpRouterRead(), ambayo inakataa chochote ambacho
 * hakipo kwenye PTP_READ_ONLY_COMMANDS. Hata mtu akiandika
 * `$API->comm('/ip/address/add', ...)` kimakosa, haipiti hapa.
 *
 * SABABU: router za PtP ziko kwenye site za mbali nyuma ya link ya
 * wireless. Andiko baya linaweza kukata link - na hakuna njia ya
 * kurejesha bila kwenda kwa MIGUU kwenye mlima. Kwa hiyo backup na
 * rollback (Phase 3) LAZIMA ziwepo kabla ya andiko la kwanza.
 *
 * HAIRUDUFISHI mikrotik_helper.php:
 *   - mikrotik_helper.php  -> routers za HOTSPOT (mikrotik_configs),
 *                             zinazolipiwa, zina tunnel yao.
 *   - ptp_router_helper.php-> routers za MIUNDOMBINU (router_endpoints),
 *                             HAZILIPIWI, hazina tunnel yao.
 * getMikrotikConnection() inatumika pale inapohusika; haijaandikwa upya.
 *
 * MULTI-RESELLER: kila query ina `user_id = ?`. Hakuna function
 * inayokubali id pekee bila mmiliki.
 *
 * Matumizi:
 *   require_once 'login_signup.php';       // $conn
 *   require_once 'config.php';             // mt_decrypt()
 *   require_once 'routeros_api.class.php';
 *   require_once 'error_logger.php';       // logSystemError()
 *   require_once 'ptp_router_helper.php';
 * =====================================================================
 */

// ── Amri zinazoruhusiwa. ZOTE ni `/print`. Kuongeza amri yoyote
// isiyo ya `/print` hapa ni kuvunja ahadi ya Phase 1. ──
const PTP_READ_ONLY_COMMANDS = [
    '/system/identity/print',
    '/system/resource/print',
    '/system/routerboard/print',
    '/interface/print',
    '/interface/ethernet/print',
    '/interface/wireless/print',
    '/interface/wireless/registration-table/print',
    '/ip/address/print',
    '/ip/route/print',
    '/ip/neighbor/print',
];

/**
 * Lango LA PEKEE la kuzungumza na router ya PtP.
 *
 * Inakataa amri yoyote isiyo kwenye whitelist, na pia amri yoyote
 * isiyoishia na `/print` (ulinzi wa pili, ikiwa mtu ataongeza amri
 * mbaya kwenye whitelist bila kufikiri).
 *
 * @return array|null  safu ya matokeo, au null ikiwa amri imekataliwa
 */
function ptpRouterRead($API, string $command, array $args = []): ?array
{
    if (!in_array($command, PTP_READ_ONLY_COMMANDS, true)) {
        return null;                       // haipo kwenye whitelist
    }
    if (substr($command, -6) !== '/print') {
        return null;                       // ulinzi wa pili
    }
    if (!$API || !$API->connected) {
        return null;
    }
    $out = $API->comm($command, $args);
    return is_array($out) ? $out : [];
}

/**
 * Unganisha na endpoint ya miundombinu YA RESELLER HUYU.
 *
 * Inathibitisha umiliki kwenye query ile ile inayochukua credentials,
 * hivyo haiwezekani kuunganisha na endpoint ya reseller mwingine kwa
 * kubadilisha id kwenye fomu.
 *
 * @return RouterosAPI|null
 */
function ptpEndpointConnection(int $endpoint_id, int $user_id, $conn)
{
    $stmt = $conn->prepare(
        "SELECT mgmt_ip, api_port, api_user, api_pass
           FROM router_endpoints
          WHERE id = ? AND user_id = ? LIMIT 1"
    );
    if (!$stmt) return null;
    $stmt->bind_param("ii", $endpoint_id, $user_id);
    $stmt->execute();
    $ep = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$ep || empty($ep['mgmt_ip']) || empty($ep['api_user'])) {
        return null;
    }

    $API = new RouterosAPI();
    // Muda mfupi KWA MAKUSUDI: site za mbali ziko nyuma ya link ya
    // wireless. Router iliyo hai hujibu ndani ya milisekunde; kusubiri
    // sekunde 15 kwa router iliyokufa kunafungia ukurasa wote.
    $API->port     = (int) ($ep['api_port'] ?: 8728);
    $API->attempts = 1;
    $API->timeout  = 4;
    $API->delay    = 0;

    $ok = $API->connect($ep['mgmt_ip'], $ep['api_user'], mt_decrypt($ep['api_pass']));

    if (!$ok && function_exists('logSystemError')) {
        logSystemError($conn, 'ptp_router_helper.php',
            "Muunganisho wa endpoint ya PtP umeshindikana (IP: {$ep['mgmt_ip']}).",
            ['user_id' => $user_id, 'endpoint_id' => $endpoint_id]
        );
    }
    return $ok ? $API : null;
}

/* =====================================================================
 * UTHIBITISHO WA UMILIKI
 * ===================================================================*/

function ptpOwns(string $table, int $id, int $user_id, $conn): bool
{
    // Jedwali linatoka kwa msimbo, SIYO kwa mtumiaji - whitelist
    // inazuia kuingiza jina lolote hapa.
    $allowed = ['sites', 'router_endpoints', 'network_nodes', 'ptp_links'];
    if (!in_array($table, $allowed, true)) return false;

    $stmt = $conn->prepare("SELECT 1 FROM `$table` WHERE id = ? AND user_id = ? LIMIT 1");
    if (!$stmt) return false;
    $stmt->bind_param("ii", $id, $user_id);
    $stmt->execute();
    $found = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $found;
}

/* =====================================================================
 * KUSOMA TOPOLOGY (zote zimefungwa kwa user_id)
 * ===================================================================*/

function ptpGetSites(int $user_id, $conn): array
{
    $stmt = $conn->prepare(
        "SELECT s.*,
                (SELECT COUNT(*) FROM network_nodes n WHERE n.site_id = s.id) AS ina_node
           FROM sites s
          WHERE s.user_id = ?
          ORDER BY s.jina"
    );
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function ptpGetEndpoints(int $user_id, $conn): array
{
    $stmt = $conn->prepare(
        "SELECT e.*, s.jina AS site_jina
           FROM router_endpoints e
           LEFT JOIN sites s ON s.id = e.site_id
          WHERE e.user_id = ?
          ORDER BY e.jina"
    );
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function ptpGetNodes(int $user_id, $conn): array
{
    $stmt = $conn->prepare(
        "SELECT n.*,
                s.jina  AS site_jina,
                e.jina  AS endpoint_jina,
                e.mgmt_ip,
                w.tunnel_ip,
                via_s.jina AS via_jina
           FROM network_nodes n
           JOIN sites s             ON s.id = n.site_id
           LEFT JOIN router_endpoints e ON e.id = n.endpoint_id
           LEFT JOIN wg_peers w         ON w.id = n.wg_peer_id
           LEFT JOIN network_nodes via  ON via.id = n.reached_via_node_id
           LEFT JOIN sites via_s        ON via_s.id = via.site_id
          WHERE n.user_id = ?
          ORDER BY FIELD(n.node_role,'hub','relay','edge'), s.jina"
    );
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function ptpGetLinks(int $user_id, $conn): array
{
    $stmt = $conn->prepare(
        "SELECT l.*,
                sa.jina AS a_jina, sb.jina AS b_jina,
                na.node_role AS a_role, nb.node_role AS b_role
           FROM ptp_links l
           JOIN network_nodes na ON na.id = l.a_node_id
           JOIN network_nodes nb ON nb.id = l.b_node_id
           JOIN sites sa ON sa.id = na.site_id
           JOIN sites sb ON sb.id = nb.site_id
          WHERE l.user_id = ?
          ORDER BY l.jina"
    );
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Tunnel za wg zinazopatikana kwa reseller huyu, kwa kuchagua hub.
 * TUNNEL MOJA KWA HUB: tunnel iliyotumika na node nyingine
 * haionyeshwi tena.
 */
function ptpGetAvailablePeers(int $user_id, int $isipokuwa_node = 0, $conn = null): array
{
    $stmt = $conn->prepare(
        "SELECT w.id, w.tunnel_ip
           FROM wg_peers w
          WHERE w.user_id = ?
            AND w.revoked_at IS NULL
            AND (w.id NOT IN (SELECT wg_peer_id FROM network_nodes
                               WHERE wg_peer_id IS NOT NULL AND id <> ?))
          ORDER BY INET_ATON(w.tunnel_ip)"
    );
    $stmt->bind_param("ii", $user_id, $isipokuwa_node);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/* =====================================================================
 * KANUNI ZA TOPOLOGY
 * ===================================================================*/

/**
 * Kanuni ya "tunnel moja kwa hub" (uamuzi wa 2026-12-08).
 *
 *   hub   -> ANA tunnel (wg_peer_id), HAFIKIWI kupitia node nyingine
 *   relay -> HANA tunnel, anafikiwa kupitia hub
 *   edge  -> HANA tunnel, anafikiwa kupitia hub
 *
 * Inarudisha ujumbe wa kosa, au null ikiwa ni sahihi.
 */
function ptpValidateNodeRole(string $role, ?int $wg_peer_id, ?int $via_node_id): ?string
{
    if ($role === 'hub') {
        if (!$wg_peer_id) {
            return 'Hub LAZIMA iwe na tunnel ya WireGuard. Ndiyo inayoifanya kuwa hub.';
        }
        if ($via_node_id) {
            return 'Hub haifikiwi kupitia node nyingine - ndiyo mlango wenyewe.';
        }
        return null;
    }
    // relay / edge
    if ($wg_peer_id) {
        return 'Node ya ' . $role . ' HAIPEWI tunnel yake. Inafikiwa kwa route kupitia hub '
             . '(hii ndiyo maana ya "tunnel moja kwa hub").';
    }
    if (!$via_node_id) {
        return 'Chagua hub inayotumika kuifikia node hii, vinginevyo haitafikiwa kabisa.';
    }
    return null;
}

/* =====================================================================
 * KUMBUKUMBU ZA MATUKIO
 * ===================================================================*/

function ptpLogEvent($conn, int $user_id, string $kind, string $detail,
                     ?int $node_id = null, ?int $link_id = null,
                     string $severity = 'info'): bool
{
    if (!in_array($severity, ['info', 'warning', 'critical'], true)) {
        $severity = 'info';
    }
    // `occurred_at` ni NOT NULL bila default kwenye schema - LAZIMA tuijaze.
    $stmt = $conn->prepare(
        "INSERT INTO network_events (user_id, link_id, node_id, severity, kind, detail, occurred_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW())"
    );
    if (!$stmt) return false;
    $stmt->bind_param("iiisss", $user_id, $link_id, $node_id, $severity, $kind, $detail);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/**
 * Geuza mysqli_sql_exception kuwa ujumbe ambao mtumiaji anaweza kuufanyia
 * kitu.
 *
 * Mradi huu unaendesha MYSQLI_REPORT_STRICT, hivyo kuvunja constraint
 * HUTUPA exception badala ya kurudisha false. Bila tafsiri hii mtumiaji
 * ataona ujumbe wa database (au ukurasa mtupu) badala ya kujua kuwa,
 * kwa mfano, site hiyo tayari ina node.
 */
function ptpDbErrorMsg(mysqli_sql_exception $e): string
{
    $code = $e->getCode();
    $msg  = $e->getMessage();

    if ($code == 1062) {                       // duplicate key
        if (strpos($msg, 'uq_node_site') !== false) {
            return 'Site hiyo tayari ina node. Site moja = node moja - hariri '
                 . 'node iliyopo badala ya kuongeza nyingine. 🚫';
        }
        if (strpos($msg, 'uq_pool_cidr') !== false) {
            return 'Anwani hiyo (CIDR) tayari imetengwa. 🚫';
        }
        return 'Kumbukumbu hiyo tayari ipo. 🚫';
    }
    if ($code == 1452) {                       // FK: parent haipo
        return 'Kitu ulichochagua hakipo (kinaweza kuwa kimefutwa). Pakia ukurasa upya. 🔄';
    }
    if ($code == 1451) {                       // FK: child bado inategemea
        return 'Haiwezi kufutwa kwa sababu vitu vingine vinaitegemea. Futa hivyo kwanza. 🚫';
    }
    return 'Imeshindikana kuhifadhi. Jaribu tena, na kama itaendelea wasiliana na msimamizi. ❌';
}

function ptpRecentEvents(int $user_id, $conn, int $kikomo = 15): array
{
    $kikomo = max(1, min(100, $kikomo));
    $stmt = $conn->prepare(
        "SELECT kind, detail, severity, occurred_at
           FROM network_events
          WHERE user_id = ?
          ORDER BY id DESC
          LIMIT $kikomo"           // integer iliyothibitishwa, siyo input ya mtumiaji
    );
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/* =====================================================================
 * MALIPO: miundombinu HAIHESABIWI
 * ===================================================================*/

/**
 * Uthibitisho kwamba PtP haigusi malipo. countUserRouters() ya
 * mikrotik_helper.php inahesabu `mikrotik_configs` PEKEE; endpoints
 * za miundombinu zinakaa kwenye jedwali LINGINE kabisa, hivyo
 * haziwezi kuingia kwenye max_routers.
 */
function ptpCountInfrastructure(int $user_id, $conn): int
{
    $stmt = $conn->prepare(
        "SELECT COUNT(*) FROM router_endpoints
          WHERE user_id = ? AND is_infrastructure = 1"
    );
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $n = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $n;
}


/* =====================================================================
 * HATUA YA 2: vipimo
 * ---------------------------------------------------------------------
 * Hizi ziko hapa, siyo kwenye ptp_link_poller.php, kwa sababu mbili:
 * zinaweza kujaribiwa (poller ni script ya CLI inayoendesha mara
 * inapopakiwa), na Hatua ya 3 itazihitaji pia.
 * ===================================================================*/

// Ukubwa wa bucket kwa sekunde. Pengo kubwa kuliko mara 4 ya hii
// linamaanisha poller ilikuwa imezimwa - wastani wake hauna maana.
const PTP_BUCKET_SEKUNDE = 300;
const PTP_PING_IDADI     = 3;

/**
 * Kasi kutoka tofauti ya counters. Inarudisha [tx_mbps, rx_mbps].
 *
 * Counter ikirudi nyuma (router imewashwa upya) tunarudisha NULL -
 * namba ya uongo ni mbaya kuliko kukosa namba.
 */
function ptpThroughput($conn, int $link_id, string $bucket, ?int $tx, ?int $rx): array
{
    if ($tx === null && $rx === null) return [null, null];

    $q = $conn->prepare(
        "SELECT bucket_start, tx_bytes, rx_bytes
           FROM link_metrics
          WHERE link_id = ? AND bucket_start < ?
            AND (tx_bytes IS NOT NULL OR rx_bytes IS NOT NULL)
          ORDER BY bucket_start DESC LIMIT 1"
    );
    if (!$q) return [null, null];
    $q->bind_param("is", $link_id, $bucket);
    $q->execute();
    $prev = $q->get_result()->fetch_assoc();
    $q->close();
    if (!$prev) return [null, null];          // mzunguko wa kwanza

    $sekunde = strtotime($bucket) - strtotime($prev['bucket_start']);
    if ($sekunde <= 0) return [null, null];
    // Pengo kubwa mno (poller ilikuwa imezimwa) - wastani usio na maana.
    if ($sekunde > PTP_BUCKET_SEKUNDE * 4) return [null, null];

    $hesabu = function (?int $sasa, $zamani) use ($sekunde) {
        if ($sasa === null || $zamani === null) return null;
        $d = $sasa - (int) $zamani;
        if ($d < 0) return null;              // counter imerudi nyuma
        return round(($d * 8) / ($sekunde * 1000000), 2);
    };
    return [$hesabu($tx, $prev['tx_bytes']), $hesabu($rx, $prev['rx_bytes'])];
}

/**
 * Signal ya RouterOS huja kama "-62" au "-62@MCS-7" - chukua namba.
 */
function ptpParseSignal(string $raw): ?int
{
    if ($raw === '') return null;
    if (!preg_match('/-?\d+/', $raw, $mm)) return null;
    $v = (int) $mm[0];
    // Thamani halali za dBm. Kitu kingine ni kosa la kusoma.
    return ($v >= -120 && $v <= 0) ? $v : null;
}

/**
 * ICMP kwa upande wa mbali. Inarudisha [latency_ms, loss_pct].
 * Inatumia `ping` ya mfumo - hakuna kuandika, hakuna root.
 */
function ptpPingHost(string $ip): array
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return [null, null];
    // escapeshellarg pamoja na ukaguzi wa IP juu - anwani inatoka
    // database, hivyo haiaminiwi.
    $cmd = 'ping -c ' . PTP_PING_IDADI . ' -W 2 ' . escapeshellarg($ip) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    if (!$out) return [null, 100.00];

    $loss = null; $lat = null;
    if (preg_match('/(\d+(?:\.\d+)?)%\s*packet loss/', $out, $m1)) {
        $loss = round((float) $m1[1], 2);
    }
    // Linux: "rtt min/avg/max/mdev = 1.2/3.4/5.6/0.7 ms"
    // macOS: "round-trip min/avg/max/stddev = ..."
    if (preg_match('#=\s*[\d.]+/([\d.]+)/#', $out, $m2)) {
        $lat = round((float) $m2[1], 2);
    }
    return [$lat, $loss];
}
