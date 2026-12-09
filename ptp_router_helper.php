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
    // Hatua ya 7: sehemu ambazo mfumo HUANDIKA. Snapshot lazima
    // izifunike, la sivyo lango la andiko lingekuwa linakagua kitu
    // kingine kisichohusiana na kile kinachobadilishwa.
    '/queue/simple/print',
    '/routing/ospf/instance/print',
    '/routing/ospf/area/print',
    '/routing/ospf/interface-template/print',
];

/**
 * Funguo zinazobadilika kila sekunde na HAZIHUSIANI na config.
 *
 * Hizi ni kaunta za trafiki na hali ya muda. Zikibaki kwenye snapshot,
 * snapshot mbili zilizochukuliwa sekunde mbili tofauti zinaonekana
 * TOFAUTI, na lango la andiko (ptpWriteAllowed) lingefungwa MILELE -
 * kosa lilelile nililokwisha rekebisha mara moja lilipokuwa sha256
 * ghafi. Imethibitishwa kwenye router halisi: tofauti pekee kati ya
 * usomaji mbili ilikuwa fp-rx-byte/fp-tx-byte na kaunta za paketi.
 */
const PTP_SNAPSHOT_IGNORE = [
    'rx-byte', 'tx-byte', 'rx-packet', 'tx-packet', 'rx-drop', 'tx-drop',
    'rx-error', 'tx-error', 'fp-rx-byte', 'fp-tx-byte', 'fp-rx-packet',
    'fp-tx-packet', 'fp-rps-drop', 'tx-queue-drop', 'last-link-up-time',
    'last-link-down-time', 'link-downs', 'uptime', 'free-memory',
    'free-hdd-space', 'cpu-load', 'bad-blocks', 'write-sect-total',
    'write-sect-since-reboot', 'bytes', 'packets', 'queued-bytes',
    'queued-packets', 'rate', 'packet-rate', 'total-bytes', 'total-packets',
];

/** Sehemu zinazounda snapshot ya config, kwa mpangilio thabiti. */
const PTP_SNAPSHOT_SECTIONS = [
    '/system/identity/print',
    '/ip/address/print',
    '/ip/route/print',
    '/interface/print',
    '/queue/simple/print',
    '/routing/ospf/instance/print',
    '/routing/ospf/area/print',
    '/routing/ospf/interface-template/print',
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
                e.routeros_version,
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

// =====================================================================
// HATUA YA 3 (a): IPAM - KUFUNGUA ROUTING YA SITE NYINGI
// ---------------------------------------------------------------------
// Tatizo lilikuwa: LAN za wateja zote `192.168.x`. Hub ikiwa lango,
// site mbili zenye `192.168.1.0/24` zinagongana.
//
// Uamuzi wa §6-B: **lango SIYO VPS**. Trafiki ya wateja inatoka
// kwenye intaneti ya hub. Kwa hiyo LAN za wateja:
//   • HAZIHITAJI kufikiwa na VPS,
//   • HAZIINGII kwenye WireGuard AllowedIPs,
//   • /22 iliyokwishawekwa kwenye wg1 INABAKI ILIVYO.
//
// Zinahitaji kuwa za kipekee ndani ya eneo la routing la hub pekee.
//
// Mpango (octet = octet ya mwisho ya tunnel_ip ya hub, i = octet - 2):
//   MIUNDOMBINU  10.64.0.0/12  ->  /22  (IPO kwenye AllowedIPs)
//                  .B.0/24  mgmt ya node (/32 kwa kila node)
//                  .B+1.0/24 transit (/30 kwa kila link)
//   WATEJA       10.128.0.0/9  ->  /18  (HAIKO kwenye AllowedIPs)
//                  /24 kwa kila site (64 kwa hub; lengo ni 50)
//
// Octet za wg1 ni za KIPEKEE KIDUNIA, hivyo block za hub haziwezi
// kugongana hata kati ya reseller tofauti.
// =====================================================================

const PTP_INFRA_BASE_SECOND    = 64;   // 10.64.0.0/12
const PTP_CUSTOMER_BASE_SECOND = 128;  // 10.128.0.0/9
const PTP_SITE_SLOTS           = 64;   // /24 ngapi kwenye /18
const PTP_TRANSIT_SLOTS        = 64;   // /30 ngapi kwenye /24
const PTP_HUB_WALK_MAX         = 16;   // kinga ya mzunguko wa reached_via

/**
 * Octet ya mwisho ya tunnel_ip. Inakubali "10.60.0.7" na "10.60.0.7/32".
 * Inarudisha null kwa kila kitu kisicho 2..254 (1 ni VPS yenyewe).
 */
function ptpTunnelOctet(?string $tunnel_ip): ?int
{
    if ($tunnel_ip === null || $tunnel_ip === '') return null;
    $ip = explode('/', trim($tunnel_ip))[0];
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return null;
    $octet = (int)substr($ip, strrpos($ip, '.') + 1);
    return ($octet >= 2 && $octet <= 254) ? $octet : null;
}

/**
 * /22 ya miundombinu. HII NI NAKALA YA HESABU YA `nafasi_ya_chini`
 * iliyo kwenye deploy/tech5g-provision-peer. Zikitofautiana, AllowedIPs
 * na database zitakosana - ndiyo maana test inakagua hesabu zote mbili.
 */
function ptpInfraBlock(int $octet): ?string
{
    if ($octet < 2 || $octet > 254) return null;
    $jumla  = ($octet - 2) * 4;
    $second = PTP_INFRA_BASE_SECOND + intdiv($jumla, 256);
    return sprintf('10.%d.%d.0/22', $second, $jumla % 256);
}

/** /18 ya LAN za wateja wa hub hii. */
function ptpCustomerBlock(int $octet): ?string
{
    if ($octet < 2 || $octet > 254) return null;
    $jumla  = ($octet - 2) * 64;
    $second = PTP_CUSTOMER_BASE_SECOND + intdiv($jumla, 256);
    return sprintf('10.%d.%d.0/18', $second, $jumla % 256);
}

/** /24 ya LAN ya site. $slot 0..63 ndani ya /18 ya hub. */
function ptpSiteLan(int $octet, int $slot): ?string
{
    if ($slot < 0 || $slot >= PTP_SITE_SLOTS) return null;
    $block = ptpCustomerBlock($octet);
    if ($block === null) return null;
    [$a, $b, $c] = array_map('intval', explode('.', explode('/', $block)[0]));
    return sprintf('%d.%d.%d.0/24', $a, $b, $c + $slot);
}

/** /32 ya kusimamia node, kutoka /24 ya kwanza ya /22. $slot 1..254. */
function ptpNodeMgmtIp(int $octet, int $slot): ?string
{
    if ($slot < 1 || $slot > 254) return null;
    $block = ptpInfraBlock($octet);
    if ($block === null) return null;
    [$a, $b, $c] = array_map('intval', explode('.', explode('/', $block)[0]));
    return sprintf('%d.%d.%d.%d/32', $a, $b, $c, $slot);
}

/** /30 ya transit ya link, kutoka /24 ya PILI ya /22. $slot 0..63. */
function ptpTransitNet(int $octet, int $slot): ?string
{
    if ($slot < 0 || $slot >= PTP_TRANSIT_SLOTS) return null;
    $block = ptpInfraBlock($octet);
    if ($block === null) return null;
    [$a, $b, $c] = array_map('intval', explode('.', explode('/', $block)[0]));
    return sprintf('%d.%d.%d.%d/30', $a, $b, $c + 1, $slot * 4);
}

/** Anwani mbili zinazotumika ndani ya /30: .1 na .2 */
function ptpTransitAddresses(string $cidr): array
{
    $net = explode('/', $cidr)[0];
    $p   = array_map('intval', explode('.', $net));
    return [
        sprintf('%d.%d.%d.%d/30', $p[0], $p[1], $p[2], $p[3] + 1),
        sprintf('%d.%d.%d.%d/30', $p[0], $p[1], $p[2], $p[3] + 2),
    ];
}

/**
 * Hupanda mnyororo wa reached_via_node_id mpaka node yenye wg_peer_id,
 * kisha hurudisha octet ya tunnel yake. Hii ndiyo inayoamua block ya
 * site: site zote za hub moja zinatoka kwenye /18 ileile.
 */
function ptpHubOctet($conn, int $node_id, int $user_id): ?int
{
    $sql = 'SELECT n.id, n.wg_peer_id, n.reached_via_node_id, w.tunnel_ip
              FROM network_nodes n
              LEFT JOIN wg_peers w ON w.id = n.wg_peer_id AND w.revoked_at IS NULL
             WHERE n.id = ? AND n.user_id = ?';
    $stmt = $conn->prepare($sql);
    $sasa = $node_id;
    $zilizoonwa = [];
    for ($hatua = 0; $hatua < PTP_HUB_WALK_MAX; $hatua++) {
        if ($sasa <= 0 || isset($zilizoonwa[$sasa])) break;   // mzunguko
        $zilizoonwa[$sasa] = true;
        $stmt->bind_param('ii', $sasa, $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) break;
        if ($row['tunnel_ip'] !== null) {
            $octet = ptpTunnelOctet($row['tunnel_ip']);
            if ($octet !== null) { $stmt->close(); return $octet; }
        }
        $sasa = (int)($row['reached_via_node_id'] ?? 0);
    }
    $stmt->close();
    return null;
}

/**
 * Hutenga cidr ya kwanza iliyo huru kati ya $watahiniwa.
 *
 * `uq_alloc_cidr` ni ya kipekee KIDUNIA - ndiyo hakikisho halisi la
 * kutokugongana, siyo hesabu hapa. Safu iliyoachwa (released_at IS NOT
 * NULL) inatumika TENA kwa UPDATE badala ya INSERT mpya, kwa sababu
 * unique key inajumuisha safu zilizoachwa pia.
 *
 * Inarudisha ['cidr'=>..., 'slot'=>..., 'id'=>...] au null ikiwa zote
 * zimetumika.
 */
function ptpTengaCidr($conn, array $watahiniwa, int $pool_id, int $user_id,
                      string $assigned_type, int $assigned_id): ?array
{
    $tafuta = $conn->prepare('SELECT id, released_at FROM ip_allocations WHERE cidr = ?');
    $weka   = $conn->prepare('INSERT INTO ip_allocations
                                (pool_id, user_id, cidr, assigned_type, assigned_id)
                              VALUES (?, ?, ?, ?, ?)');
    $rudisha = $conn->prepare('UPDATE ip_allocations
                                  SET released_at = NULL, pool_id = ?, user_id = ?,
                                      assigned_type = ?, assigned_id = ?
                                WHERE id = ? AND released_at IS NOT NULL');

    foreach ($watahiniwa as $slot => $cidr) {
        $tafuta->bind_param('s', $cidr);
        $tafuta->execute();
        $iliyopo = $tafuta->get_result()->fetch_assoc();

        if ($iliyopo === null) {
            try {
                $weka->bind_param('iissi', $pool_id, $user_id, $cidr, $assigned_type, $assigned_id);
                $weka->execute();
                $id = $conn->insert_id;
                $tafuta->close(); $weka->close(); $rudisha->close();
                return ['cidr' => $cidr, 'slot' => $slot, 'id' => $id];
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1062) throw $e;   // 1062 = mwingine ametangulia
                continue;
            }
        }

        if ($iliyopo['released_at'] !== null) {
            $aid = (int)$iliyopo['id'];
            $rudisha->bind_param('iisii', $pool_id, $user_id, $assigned_type, $assigned_id, $aid);
            $rudisha->execute();
            if ($rudisha->affected_rows === 1) {
                $tafuta->close(); $weka->close(); $rudisha->close();
                return ['cidr' => $cidr, 'slot' => $slot, 'id' => $aid];
            }
        }
        // inatumika - endelea kwa slot ifuatayo
    }

    $tafuta->close(); $weka->close(); $rudisha->close();
    return null;
}

/** id ya pool kwa purpose. */
function ptpPoolId($conn, string $purpose): ?int
{
    $stmt = $conn->prepare('SELECT id FROM ip_pools WHERE purpose = ? ORDER BY id LIMIT 1');
    $stmt->bind_param('s', $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (int)$row['id'] : null;
}

/**
 * Anwani INAYOTUMIKA SASA ya lengo fulani, kama ipo.
 *
 * Bila ukaguzi huu, kubonyeza "Tenga" mara mbili (au POST iliyorudiwa)
 * kunatenga /30 au /24 NYINGINE kwa lengo lilelile. Ya kwanza
 * inabaki imehifadhiwa milele bila kitu kinachoirejelea - uvujaji
 * ambao hauonekani mpaka nafasi 64 za hub zimeisha.
 */
function ptpAnwaniIliyopo($conn, int $user_id, string $aina, int $lengo_id): ?array
{
    $stmt = $conn->prepare('SELECT id, cidr FROM ip_allocations
                             WHERE user_id = ? AND assigned_type = ?
                               AND assigned_id = ? AND released_at IS NULL
                             ORDER BY id LIMIT 1');
    $stmt->bind_param('isi', $user_id, $aina, $lengo_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Hutenga /24 ya LAN kwa site, kutoka /18 ya hub inayoifikia.
 * Inarudisha ['ok'=>bool, 'cidr'=>?string, 'kosa'=>?string]
 */
function ptpAllocateSiteLan($conn, int $user_id, int $node_id): array
{
    if (!ptpOwns('network_nodes', $node_id, $user_id, $conn))
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Node hii si yako.'];

    // Tayari ina LAN? Rudisha ileile badala ya kutenga nyingine.
    $ipo = ptpAnwaniIliyopo($conn, $user_id, 'site_lan', $node_id);
    if ($ipo !== null)
        return ['ok' => true, 'cidr' => $ipo['cidr'], 'kosa' => null, 'ilikuwepo' => true];

    $octet = ptpHubOctet($conn, $node_id, $user_id);
    if ($octet === null)
        return ['ok' => false, 'cidr' => null,
                'kosa' => 'Hakuna hub yenye tunnel inayoifikia node hii. Weka hub na wg peer kwanza.'];

    $pool = ptpPoolId($conn, 'customer');
    if ($pool === null)
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Pool ya wateja haipo. Endesha migration ya IPAM.'];

    $watahiniwa = [];
    for ($s = 0; $s < PTP_SITE_SLOTS; $s++) $watahiniwa[$s] = ptpSiteLan($octet, $s);

    $r = ptpTengaCidr($conn, $watahiniwa, $pool, $user_id, 'site_lan', $node_id);
    if ($r === null)
        return ['ok' => false, 'cidr' => null,
                'kosa' => 'Nafasi za /24 za hub hii (64) zimeisha.'];

    ptpLogEvent($conn, $user_id, 'ipam_alloc',
        sprintf('LAN %s imetengwa kwa node #%d (slot %d, hub octet %d)',
                $r['cidr'], $node_id, $r['slot'], $octet),
        $node_id, null, 'info');
    return ['ok' => true, 'cidr' => $r['cidr'], 'kosa' => null];
}

/**
 * Hutenga /30 ya transit kwa link, na kuihifadhi kwenye transit_networks.
 */
function ptpAllocateTransit($conn, int $user_id, int $link_id): array
{
    if (!ptpOwns('ptp_links', $link_id, $user_id, $conn))
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Link hii si yako.'];

    // Tayari ina transit? Rudisha ileile - vinginevyo /30 ya kwanza
    // inavuja na transit_networks inaelekeza kwenye mpya.
    $ipo = ptpAnwaniIliyopo($conn, $user_id, 'link', $link_id);
    if ($ipo !== null)
        return ['ok' => true, 'cidr' => $ipo['cidr'], 'kosa' => null, 'ilikuwepo' => true];

    $stmt = $conn->prepare('SELECT a_node_id, b_node_id FROM ptp_links WHERE id = ?');
    $stmt->bind_param('i', $link_id);
    $stmt->execute();
    $link = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$link) return ['ok' => false, 'cidr' => null, 'kosa' => 'Link haipo.'];

    $octet = ptpHubOctet($conn, (int)$link['a_node_id'], $user_id)
          ?? ptpHubOctet($conn, (int)$link['b_node_id'], $user_id);
    if ($octet === null)
        return ['ok' => false, 'cidr' => null,
                'kosa' => 'Hakuna hub yenye tunnel kwenye pande zote mbili za link.'];

    $pool = ptpPoolId($conn, 'transit') ?? ptpPoolId($conn, 'node_mgmt');
    if ($pool === null)
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Pool ya transit haipo.'];

    $watahiniwa = [];
    for ($s = 0; $s < PTP_TRANSIT_SLOTS; $s++) $watahiniwa[$s] = ptpTransitNet($octet, $s);

    $r = ptpTengaCidr($conn, $watahiniwa, $pool, $user_id, 'link', $link_id);
    if ($r === null)
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Nafasi za /30 za transit (64) zimeisha.'];

    [$a_addr, $b_addr] = ptpTransitAddresses($r['cidr']);
    $t = $conn->prepare('INSERT INTO transit_networks (user_id, link_id, cidr, a_address, b_address)
                         VALUES (?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE cidr = VALUES(cidr),
                                                 a_address = VALUES(a_address),
                                                 b_address = VALUES(b_address)');
    $t->bind_param('iisss', $user_id, $link_id, $r['cidr'], $a_addr, $b_addr);
    $t->execute();
    $t->close();

    ptpLogEvent($conn, $user_id, 'ipam_alloc',
        sprintf('Transit %s (%s <-> %s) imetengwa kwa link #%d',
                $r['cidr'], $a_addr, $b_addr, $link_id),
        null, $link_id, 'info');
    return ['ok' => true, 'cidr' => $r['cidr'], 'kosa' => null];
}

/** Huachia cidr. Haifuti safu - inaiweka released_at ili itumike tena. */
function ptpReleaseAllocation($conn, int $user_id, int $alloc_id): bool
{
    $stmt = $conn->prepare('SELECT cidr, assigned_type, assigned_id FROM ip_allocations
                             WHERE id = ? AND user_id = ? AND released_at IS NULL');
    $stmt->bind_param('ii', $alloc_id, $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) return false;

    $upd = $conn->prepare('UPDATE ip_allocations SET released_at = NOW()
                            WHERE id = ? AND user_id = ? AND released_at IS NULL');
    $upd->bind_param('ii', $alloc_id, $user_id);
    $upd->execute();
    $imefanikiwa = $upd->affected_rows === 1;
    $upd->close();

    if ($imefanikiwa) {
        if ($row['assigned_type'] === 'link') {
            $d = $conn->prepare('DELETE FROM transit_networks WHERE link_id = ? AND user_id = ?');
            $aid = (int)$row['assigned_id'];
            $d->bind_param('ii', $aid, $user_id);
            $d->execute();
            $d->close();
        }
        $ni_link = $row['assigned_type'] === 'link';
        ptpLogEvent($conn, $user_id, 'ipam_release',
            sprintf('%s imeachiwa (%s #%d)', $row['cidr'],
                    $row['assigned_type'], (int)$row['assigned_id']),
            $ni_link ? null : (int)$row['assigned_id'],
            $ni_link ? (int)$row['assigned_id'] : null, 'info');
    }
    return $imefanikiwa;
}

/** Orodha ya anwani zilizotengwa, pamoja na jina la site/link. */
function ptpGetAllocations(int $user_id, $conn): array
{
    $sql = "SELECT a.id, a.cidr, a.assigned_type, a.assigned_id, a.created_at,
                   p.jina AS pool_jina, p.purpose,
                   CASE a.assigned_type
                       WHEN 'site_lan'  THEN s.jina
                       WHEN 'site_mgmt' THEN s.jina
                       WHEN 'link'      THEN l.jina
                       ELSE NULL
                   END AS lengo_jina,
                   t.a_address, t.b_address
              FROM ip_allocations a
              JOIN ip_pools p             ON p.id = a.pool_id
              LEFT JOIN network_nodes n   ON n.id = a.assigned_id
                                         AND a.assigned_type IN ('site_lan','site_mgmt')
              LEFT JOIN sites s           ON s.id = n.site_id
              LEFT JOIN ptp_links l       ON l.id = a.assigned_id AND a.assigned_type = 'link'
              LEFT JOIN transit_networks t ON t.link_id = a.assigned_id AND a.assigned_type = 'link'
             WHERE a.user_id = ? AND a.released_at IS NULL
             ORDER BY a.assigned_type, a.cidr";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $out = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $out;
}

// =====================================================================
// HATUA YA 3 (b): BACKUP YA CONFIG - LANGO LA KUANDIKA
// ---------------------------------------------------------------------
// Router za PtP ziko kwenye site za mbali NYUMA ya link ya wireless.
// Andiko baya linakata link, na kurejesha kunahitaji KWENDA KWA MIGUU.
// Kwa hiyo sheria: HAKUNA andiko lolote kwenye router bila backup ya
// sasa iliyohifadhiwa kwanza.
//
// Kwa nini `/export` na SIYO `/system/backup/save`:
//   • `/export`            inarudisha config kama MAANDISHI. HAITENGENEZI
//                          faili kwenye router - ni kusoma pekee.
//   • `/system/backup/save` INATENGENEZA faili kwenye disk ya router.
//                          Hilo ni ANDIKO, na linaweza kujaza disk ya
//                          hAP/RB ndogo. HAITUMIKI hapa.
//
// `/export` ya RouterOS HAIONYESHI siri (password, key) bila
// `show-sensitive`. HATUIPITISHI, na haipaswi kuongezwa - backup hizi
// zinakaa kwenye database ya tovuti.
//
// ⚠️ HAIJATHIBITISHWA KWENYE ROUTER HALISI: router zote hazifikiki
// kwa sasa (angalia kumbukumbu ya 2026-09). Muundo wa jibu la
// `/export` kupitia API unatofautiana kati ya RouterOS 6 na 7, hivyo
// ptpExportConfig() inashughulikia maumbo yote matatu - LAKINI hayatokei
// kwenye API. Ona onyo kwenye doc block yake.
// LAZIMA ijaribiwe kwenye router moja halisi kabla andiko lolote la
// Hatua ya 3 kuruhusiwa.
// =====================================================================

const PTP_BACKUP_MIN_MISTARI = 5;   // chini ya hii = jibu si config

/**
 * Huchukua config kama maandishi kwa `/export`.
 *
 * RouterOS inarudisha jibu kwa maumbo yanayotofautiana:
 *   1. safu moja yenye kipengele kimoja ('ret' au 'section')
 *   2. safu ya mistari, kila moja ni !re
 *   3. maandishi matupu
 * Zote tatu zinashughulikiwa; kisichoeleweka kinarudisha null badala
 * ya kuhifadhi takataka kama "backup".
 */
/**
 * Snapshot ya config kutoka amri za KUSOMA pekee.
 *
 * ⚠️ KWA NINI SIYO `/export`:
 * `/export` ni amri ya console. RouterOS HAIRUDISHI matokeo yake
 * kupitia API hata kidogo - imethibitishwa kwenye RouterOS 7.23.2
 * halisi (2026-12-09): `$API->comm('/export')` inarudisha SAFU TUPU,
 * bila kosa. Kwa hiyo ptpExportConfig() haikuwahi kufanya kazi tangu
 * ijengwe Hatua ya 3b; ilishughulikia maumbo matatu ya jibu ambayo
 * HAYATOKEI. Njia pekee ya /export halisi ni SSH (bandari 22 iko wazi
 * kwenye router, SSH-2.0-ROSSSH), lakini hiyo inahitaji akidi za SSH
 * ambazo hazipo kwenye database.
 *
 * Kwa hiyo snapshot hii inajengwa kutoka `/print` za whitelist -
 * kusoma tu, kwa akidi zilizopo. SIYO config NZIMA: inafunika sehemu
 * ambazo mfumo HUANDIKA (anwani, route, interface, queue, OSPF).
 * Hiyo ndiyo inayohitajika kwa lango la andiko - kujua kama kile
 * tunachokwenda kubadilisha bado ni kile tulichokiona.
 *
 * Umbo ni mistari iliyopangwa, hivyo inalinganishwa na ptpConfigDiff()
 * kama maandishi ya kawaida.
 */
function ptpConfigSnapshot($API): ?string
{
    if (!$API || !$API->connected) return null;

    $mistari = [];
    $sehemu_zilizopatikana = 0;

    foreach (PTP_SNAPSHOT_SECTIONS as $amri) {
        $out = ptpRouterRead($API, $amri);
        if ($out === null) continue;          // haipo kwenye whitelist
        $sehemu_zilizopatikana++;

        $za_sehemu = [];
        foreach ($out as $safu) {
            if (!is_array($safu)) continue;

            /* Safu za DYNAMIC haziwezi kuingia kwenye snapshot.
             *
             * Hizi hazikuwekwa na mtu - RouterOS inazitengeneza yenyewe:
             * route za DHCP, anwani za DHCP client, na - muhimu zaidi -
             * queue za hotspot zinazozaliwa kila mteja anapoingia na
             * kufa anapotoka. Kwenye router halisi (10.60.0.16) route
             * ZOTE 5 na queue ZOTE 4 zilikuwa dynamic.
             *
             * Zikiingia, snapshot inabadilika kila mteja anapoungana,
             * na lango la andiko lingefungwa kwa sababu isiyohusiana
             * KABISA na config. Hii ndiyo sababu ya tatu ya mtego
             * uleule - baada ya sha256 ghafi na kaunta za trafiki.
             *
             * `/export` ya RouterOS yenyewe huziacha nje kwa sababu
             * hiyohiyo: siyo config, ni hali ya sasa.
             */
            if (isset($safu['dynamic']) && $safu['dynamic'] === 'true') continue;

            $safi = [];
            foreach ($safu as $k => $v) {
                if (in_array($k, PTP_SNAPSHOT_IGNORE, true)) continue;
                if (!is_scalar($v)) continue;
                $safi[$k] = (string) $v;
            }
            if (!$safi) continue;
            ksort($safi);                      // mpangilio thabiti
            $vipande = [];
            foreach ($safi as $k => $v) $vipande[] = $k . '=' . $v;
            $za_sehemu[] = $amri . ' ' . implode(' ', $vipande);
        }
        sort($za_sehemu);                      // mpangilio wa RouterOS hautegemewi
        $mistari = array_merge($mistari, $za_sehemu);
    }

    // Router iliyojibu lakini haikutoa sehemu YOYOTE siyo snapshot -
    // ni hitilafu. Kuihifadhi kama "backup" kungedanganya zaidi ya
    // kutokuwa na backup kabisa.
    if ($sehemu_zilizopatikana === 0) return null;
    if (!$mistari) return null;
    if (count($mistari) < PTP_BACKUP_MIN_MISTARI) return null;

    return implode("\n", $mistari);
}

/**
 * ⚠️ HAITUMIKI TENA KWA API - IMETHIBITISHWA KUWA HAIWEZI KUFANYA KAZI.
 *
 * RouterOS HAIRUDISHI matokeo ya `/export` kupitia API: jaribio kwenye
 * RouterOS 7.23.2 halisi (2026-12-09) lilirudisha SAFU TUPU bila kosa.
 * Maumbo matatu yanayoshughulikiwa hapa chini HAYATOKEI kwenye API.
 *
 * Imebaki kwa sababu MOJA: ikiwa siku moja tutachukua `/export` kupitia
 * SSH (bandari 22 iko wazi: SSH-2.0-ROSSSH), parser hii ndiyo
 * itakayochambua maandishi hayo. Njia ya API sasa inatumia
 * ptpConfigSnapshot().
 */
function ptpExportConfig($API): ?string
{
    if (!$API || !$API->connected) return null;

    $jibu = $API->comm('/export');
    if (is_string($jibu)) {
        $txt = $jibu;
    } elseif (is_array($jibu)) {
        $vipande = [];
        foreach ($jibu as $sehemu) {
            if (is_string($sehemu)) { $vipande[] = $sehemu; continue; }
            if (!is_array($sehemu)) continue;
            // 'ret' na 'section' ni majina yanayotumika; chukua chochote
            // kinachoonekana kama maandishi ya config
            foreach (['ret', 'section', 'message'] as $k) {
                if (isset($sehemu[$k]) && is_string($sehemu[$k])) {
                    $vipande[] = $sehemu[$k];
                    continue 2;
                }
            }
            foreach ($sehemu as $v) if (is_string($v)) $vipande[] = $v;
        }
        $txt = implode("\n", $vipande);
    } else {
        return null;
    }

    $txt = trim($txt);
    if ($txt === '') return null;
    if (substr_count($txt, "\n") + 1 < PTP_BACKUP_MIN_MISTARI) return null;
    return $txt;
}

/**
 * Huchukua na kuhifadhi backup ya endpoint.
 *
 * Inarudisha ['ok'=>bool, 'id'=>?int, 'mistari'=>int, 'mpya'=>bool, 'kosa'=>?string]
 * 'mpya' = false ikiwa config haijabadilika kutoka backup ya mwisho
 * (sha256 ileile) - bado inahesabiwa kama mafanikio.
 */
function ptpTakeBackup($conn, int $user_id, int $endpoint_id,
                       string $chanzo = 'manual'): array
{
    if (!in_array($chanzo, ['manual', 'pre_change', 'scheduled'], true))
        return ['ok' => false, 'id' => null, 'mistari' => 0, 'mpya' => false,
                'kosa' => 'Chanzo cha backup si sahihi.'];

    $API = ptpEndpointConnection($endpoint_id, $user_id, $conn);
    if ($API === null)
        return ['ok' => false, 'id' => null, 'mistari' => 0, 'mpya' => false,
                'kosa' => 'Haiwezi kuunganisha na router. Angalia mgmt IP, port na credentials.'];

    $config = ptpConfigSnapshot($API);

    // Chukua identity na version kwa kutambua backup baadaye
    $identity = null; $toleo = null;
    $r = ptpRouterRead($API, '/system/identity/print');
    if (!empty($r[0]['name'])) $identity = substr((string)$r[0]['name'], 0, 120);
    $r = ptpRouterRead($API, '/system/resource/print');
    if (!empty($r[0]['version'])) $toleo = substr((string)$r[0]['version'], 0, 32);

    $API->disconnect();

    if ($config === null) {
        ptpLogEvent($conn, $user_id, 'backup_fail',
            sprintf('Backup ya endpoint #%d imeshindikana: /export hairudishi config',
                    $endpoint_id), null, null, 'warning');
        return ['ok' => false, 'id' => null, 'mistari' => 0, 'mpya' => false,
                'kosa' => '/export hairudishi config inayoeleweka. HAKUNA andiko '
                        . 'litakaloruhusiwa kwenye router hii mpaka hili lirekebishwe.'];
    }

    $sha     = hash('sha256', $config);
    $mistari = substr_count($config, "\n") + 1;

    // Je imebadilika? sha ileile = config haijabadilika
    $q = $conn->prepare('SELECT id FROM config_backups
                          WHERE endpoint_id = ? AND sha256 = ?
                          ORDER BY id DESC LIMIT 1');
    $q->bind_param('is', $endpoint_id, $sha);
    $q->execute();
    $ileile = $q->get_result()->fetch_assoc();
    $q->close();

    $ins = $conn->prepare('INSERT INTO config_backups
            (user_id, endpoint_id, taken_at, chanzo, ros_version, identity,
             mistari, sha256, config_text)
            VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?)');
    $ins->bind_param('iisssiss', $user_id, $endpoint_id, $chanzo, $toleo,
                     $identity, $mistari, $sha, $config);
    $ins->execute();
    $id = $conn->insert_id;
    $ins->close();

    ptpLogEvent($conn, $user_id, 'backup_ok',
        sprintf('Backup #%d ya endpoint #%d (%s, mistari %d, %s)',
                $id, $endpoint_id, $chanzo, $mistari,
                $ileile ? 'config HAIJABADILIKA' : 'config IMEBADILIKA'),
        null, null, 'info');

    return ['ok' => true, 'id' => $id, 'mistari' => $mistari,
            'mpya' => $ileile === null, 'kosa' => null];
}

/**
 * LANGO LA KUANDIKA. Kila njia ya kuandika kwenye router LAZIMA ipite
 * hapa kwanza na iache kazi kama inarudisha false.
 *
 * Hatua ya 3 bado HAIRUHUSU kuandika. Function hii ipo ili lango liwe
 * tayari na lijaribiwe kabla andiko la kwanza kuandikwa - siyo kuongezwa
 * haraka siku andiko linapohitajika.
 */
function ptpWriteAllowed($conn, int $user_id, int $endpoint_id,
                        ?string &$kosa = null, $API = null): bool
{
    $stmt = $conn->prepare('SELECT id, taken_at, sha256, config_text FROM config_backups
                             WHERE endpoint_id = ? AND user_id = ?
                             ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('ii', $endpoint_id, $user_id);
    $stmt->execute();
    $bk = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$bk) {
        $kosa = 'Hakuna backup ya router hii. Chukua backup kwanza.';
        return false;
    }

    // ── KUKAGUA KUTOFAUTIANA (drift) ──
    // "Backup ipo" PEKEE siyo usalama. Backup ya miezi mitatu iliyopita,
    // wakati mtu amebadilisha router kwa mkono tangu wakati huo, INADANGANYA:
    // kurudisha nyuma kungeweka config ambayo HAIJAWAHI kuwa sahihi.
    // Lango halisi ni: backup ya mwisho LAZIMA ilingane na kilichopo
    // kwenye router SASA HIVI.
    if ($API === null) {
        $kosa = 'Hakuna muunganisho wa router wa kukagua kama config imebadilika.';
        return false;
    }
    $sasa = ptpConfigSnapshot($API);
    if ($sasa === null) {
        $kosa = 'Haiwezekani kusoma config ya sasa, hivyo usalama hauwezi kuthibitishwa.';
        return false;
    }
    // Kulinganisha kwa sha256 ya maandishi GHAFI KUNGEKUWA KOSA KUBWA:
    // RouterOS inaandika muda mpya kwenye KILA `/export`, hivyo sha
    // inabadilika kila mara hata config isipobadilika hata kidogo.
    // Lango lingekuwa limefungwa MILELE na hakuna andiko lingewahi
    // kuruhusiwa. Kwa hiyo tunatumia ptpConfigDiff(), ambayo inapuuza
    // mstari wa muda na nafasi tupu, na kuuliza swali SAHIHI:
    // "je kuna kilichobadilika KWELI?"
    $tofauti = ptpConfigDiff((string) $bk['config_text'], $sasa);
    if ($tofauti['imebadilika']) {
        $kosa = sprintf(
            'Config ya router IMEBADILIKA tangu backup ya mwisho (%s): '
          . 'mistari %d imeondolewa, %d imeongezwa. '
          . 'Chukua backup mpya kabla ya kuandika.',
            $bk['taken_at'], count($tofauti['ondolewa']), count($tofauti['ongezwa']));
        return false;
    }

    $kosa = null;
    return true;
}

// =====================================================================
// HATUA YA 3 (c): KURUDI NYUMA (ROLLBACK)
// ---------------------------------------------------------------------
// ⚠️ UKWELI MUHIMU: `/export` HAIWEZI kurudishwa kiotomatiki.
// Export imejaa mistari ya `add`. Ukiiendesha tena kwenye router
// ambayo tayari ina vitu hivyo, unaPATA NAKALA MBILI, siyo config ya
// zamani. Njia pekee ya "kurudisha kila kitu" ni
// `/system/reset-configuration` kisha import - ambayo INAKATA link
// yenyewe. Kwenye router ya site ya mbali hiyo ni safari.
//
// Kwa hiyo kurudi nyuma hapa KUNA SEHEMU TATU, na hakuna
// inayojifanya kurudisha config nzima kwa kubonyeza kitufe kimoja:
//
//   1. ptpConfigDiff()  - KUONA kilichobadilika. Kusoma pekee.
//   2. ptpWriteAllowed() - lango: backup LAZIMA ilingane na router.
//   3. ptpSafetyNetScript() - wavu wa usalama: scheduler inayorudisha
//      mabadiliko YENYEWE baada ya dakika kadhaa ikiwa HUTAFUTA.
//      Hii ndiyo "commit confirmed" ya Junos / "reload in 5" ya Cisco.
//
// Namba 3 ndiyo inayofanya andiko lolote la baadaye liweze
// kuvumilika: ukikata link, scheduler inafyatuka na link inarudi.
// Ukibaki unaifikia router, unafuta scheduler na mabadiliko yanabaki.
// =====================================================================

/** Mistari inayofanana mwanzoni mwa safu mbili. */
function _ptpMwanzoSawa(array $a, array $b): int
{
    $n = min(count($a), count($b));
    for ($i = 0; $i < $n; $i++) if ($a[$i] !== $b[$i]) return $i;
    return $n;
}

/**
 * LCS ya safu mbili ndogo. Inarudisha jozi za index zinazolingana.
 * Ina kinga ya ukubwa: config kubwa mno inarudisha null, na mwitaji
 * anaonyesha "zote zimebadilika" badala ya kutumia GB ya kumbukumbu.
 */
function _ptpLcs(array $a, array $b): ?array
{
    $n = count($a); $m = count($b);
    if ($n * $m > 400000) return null;          // kinga ya kumbukumbu
    if ($n === 0 || $m === 0) return [];

    $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $dp[$i][$j] = ($a[$i] === $b[$j])
                ? $dp[$i + 1][$j + 1] + 1
                : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
        }
    }
    $jozi = []; $i = 0; $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j])            { $jozi[] = [$i, $j]; $i++; $j++; }
        elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) $i++;
        else                                        $j++;
    }
    return $jozi;
}

/**
 * Tofauti kati ya config mbili, mstari kwa mstari.
 *
 * Inarudisha:
 *   ['ondolewa' => [['no'=>int,'txt'=>string], ...],   // vilivyokuwepo
 *    'ongezwa'  => [['no'=>int,'txt'=>string], ...],   // vilivyoongezwa
 *    'sawa'     => int,
 *    'imebadilika' => bool,
 *    'kubwa_mno'   => bool]                            // LCS imerukwa
 *
 * Namba za mistari ni za binadamu (zinaanzia 1).
 */
function ptpConfigDiff(string $zamani, string $sasa): array
{
    // Mistari ya muda ya RouterOS (`# dec/08/2026 10:40:02 by RouterOS`)
    // inabadilika KILA export. Bila kuiondoa, kila diff ingeonyesha
    // mabadiliko wakati hakuna lolote lililobadilika.
    $safisha = function (string $txt): array {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $txt) as $mstari) {
            $t = rtrim($mstari);
            if ($t === '') continue;
            if (preg_match('/^#\s*\w{3}\/\d{2}\/\d{4}\s/', $t)) continue;
            $out[] = $t;
        }
        return $out;
    };

    $a = $safisha($zamani);
    $b = $safisha($sasa);

    $mwanzo = _ptpMwanzoSawa($a, $b);
    $a2 = array_slice($a, $mwanzo);
    $b2 = array_slice($b, $mwanzo);
    $mwisho = _ptpMwanzoSawa(array_reverse($a2), array_reverse($b2));
    $katiA  = array_slice($a2, 0, count($a2) - $mwisho);
    $katiB  = array_slice($b2, 0, count($b2) - $mwisho);

    $ondolewa = []; $ongezwa = []; $kubwa_mno = false;
    $jozi = _ptpLcs(array_values($katiA), array_values($katiB));

    if ($jozi === null) {
        $kubwa_mno = true;
        foreach ($katiA as $k => $t) $ondolewa[] = ['no' => $mwanzo + $k + 1, 'txt' => $t];
        foreach ($katiB as $k => $t) $ongezwa[]  = ['no' => $mwanzo + $k + 1, 'txt' => $t];
    } else {
        $sawaA = []; $sawaB = [];
        foreach ($jozi as [$i, $j]) { $sawaA[$i] = true; $sawaB[$j] = true; }
        foreach ($katiA as $k => $t)
            if (!isset($sawaA[$k])) $ondolewa[] = ['no' => $mwanzo + $k + 1, 'txt' => $t];
        foreach ($katiB as $k => $t)
            if (!isset($sawaB[$k])) $ongezwa[]  = ['no' => $mwanzo + $k + 1, 'txt' => $t];
    }

    return [
        'ondolewa'    => $ondolewa,
        'ongezwa'     => $ongezwa,
        'sawa'        => count($a) - count($ondolewa),
        'imebadilika' => (bool) ($ondolewa || $ongezwa),
        'kubwa_mno'   => $kubwa_mno,
    ];
}

/** Hukwepa herufi kwa ajili ya maandishi ya ndani ya " " ya RouterOS. */
function ptpRosEscape(string $txt): string
{
    return str_replace(['\\', '"', '$', "\n", "\r"],
                       ['\\\\', '\\"', '\\$', '', ''], $txt);
}

/**
 * WAVU WA USALAMA ("commit confirmed").
 *
 * Hutengeneza scheduler ya RouterOS inayoendesha amri za KURUDISHA
 * baada ya dakika $dakika, kisha kujifuta. Mtiririko:
 *
 *   1. weka scheduler (amri ya 'weka')
 *   2. fanya mabadiliko yako
 *   3. bado unaifikia router? futa scheduler (amri ya 'futa')
 *      link imekatika? scheduler inafyatuka, config inarudi,
 *      link inarudi - HAKUNA SAFARI.
 *
 * Hatua ya 1 ni ANDIKO. Ndiyo andiko la KWANZA litakaloruhusiwa
 * kwenye router ya PtP, na kwa makusudi: wavu unakuja kabla ya kitu
 * kinachohitaji wavu.
 *
 * @param string[] $amri_za_kurudisha amri za RouterOS za kurudisha hali
 * @return array|null ['jina','weka','futa','dakika'] au null kwa pingamizi
 */
function ptpSafetyNetScript(array $amri_za_kurudisha, int $dakika = 5,
                            string $kiambishi = 'ptp-revert'): ?array
{
    if ($dakika < 1 || $dakika > 60) return null;    // nje ya mantiki
    $amri = array_values(array_filter(array_map('trim', $amri_za_kurudisha),
                                      fn($x) => $x !== ''));
    if (!$amri) return null;

    // Jina fupi, salama, la kipekee - scheduler nyingi haziwezi kuchanganyika
    $jina = $kiambishi . '-' . substr(hash('sha256', implode("\n", $amri)), 0, 8);

    // on-event inajifuta YENYEWE kwanza, ndipo inarudisha. Ikiwa
    // kurudisha kutashindwa, scheduler haitajaribu tena milele.
    $tukio = sprintf('/system scheduler remove [find name="%s"]; %s',
                     $jina, implode('; ', $amri));

    // `interval=Nm` PEKEE, bila `start-time`. RouterOS inaanza kuhesabu
    // mara tu scheduler inapowekwa, hivyo kufyatuka kwa kwanza ni baada
    // ya dakika N - jambo lililo wazi na linalotabirika.
    // `start-time=startup` INGEKUWA na maana tata kwenye router
    // iliyowashwa siku nyingi zilizopita, hivyo haitumiki.
    $weka = sprintf(
        '/system scheduler add name="%s" interval=%dm on-event="%s" comment="%s"',
        $jina, $dakika, ptpRosEscape($tukio),
        'Tech5G: wavu wa usalama. Ikifyatuka, mabadiliko yamerudishwa.');

    $futa = sprintf('/system scheduler remove [find name="%s"]', $jina);

    return ['jina' => $jina, 'weka' => $weka, 'futa' => $futa, 'dakika' => $dakika];
}

/**
 * Huandaa kurudi nyuma: hulinganisha backup na config ya SASA, na
 * kurudisha maelezo ya kibinadamu ya kinachopaswa kufanywa.
 *
 * HAIANDIKI kitu. Kwa sasa matokeo yake ni ya kusomwa na mtu,
 * ayafanye kwa mkono kwenye Winbox - ndiyo njia pekee iliyo salama
 * mpaka andiko lithibitishwe kwenye router halisi.
 */
function ptpRollbackPreview($conn, int $user_id, int $backup_id): array
{
    $bk = ptpGetBackupText($user_id, $conn, $backup_id);
    if (!$bk) return ['ok' => false, 'kosa' => 'Backup haipo au si yako.'];

    $q = $conn->prepare('SELECT endpoint_id FROM config_backups WHERE id = ? AND user_id = ?');
    $q->bind_param('ii', $backup_id, $user_id);
    $q->execute();
    $row = $q->get_result()->fetch_assoc();
    $q->close();
    $ep = (int) ($row['endpoint_id'] ?? 0);

    $API = ptpEndpointConnection($ep, $user_id, $conn);
    if ($API === null)
        return ['ok' => false,
                'kosa' => 'Haiwezi kuunganisha na router, hivyo tofauti haiwezi kuonyeshwa.'];

    $sasa = ptpConfigSnapshot($API);
    $API->disconnect();
    if ($sasa === null)
        return ['ok' => false, 'kosa' => '/export hairudishi config inayoeleweka.'];

    $tofauti = ptpConfigDiff($bk['config_text'], $sasa);
    return ['ok' => true, 'kosa' => null, 'backup' => $bk, 'tofauti' => $tofauti];
}

/** Backup za endpoint, mpya kwanza. HAIRUDISHI config_text (ni kubwa). */
function ptpGetBackups(int $user_id, $conn, ?int $endpoint_id = null, int $kikomo = 20): array
{
    $sql = 'SELECT b.id, b.endpoint_id, b.taken_at, b.chanzo, b.ros_version,
                   b.identity, b.mistari, b.sha256, e.jina AS endpoint_jina
              FROM config_backups b
              JOIN router_endpoints e ON e.id = b.endpoint_id
             WHERE b.user_id = ?';
    if ($endpoint_id !== null) $sql .= ' AND b.endpoint_id = ?';
    $sql .= ' ORDER BY b.id DESC LIMIT ?';

    $stmt = $conn->prepare($sql);
    if ($endpoint_id !== null) $stmt->bind_param('iii', $user_id, $endpoint_id, $kikomo);
    else                       $stmt->bind_param('ii', $user_id, $kikomo);
    $stmt->execute();
    $out = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $out;
}

/** Maandishi ya backup moja, kwa kuonyesha au kupakua. */
function ptpGetBackupText(int $user_id, $conn, int $backup_id): ?array
{
    $stmt = $conn->prepare('SELECT b.id, b.taken_at, b.identity, b.ros_version,
                                   b.config_text, e.jina AS endpoint_jina
                              FROM config_backups b
                              JOIN router_endpoints e ON e.id = b.endpoint_id
                             WHERE b.id = ? AND b.user_id = ?');
    $stmt->bind_param('ii', $backup_id, $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

// =====================================================================
// HATUA YA 4: ROUTING (transit, static routes, VLAN, mzunguko)
// ---------------------------------------------------------------------
// Mtandao wa PtP ULIO SAHIHI ni MTI: kila site inafikiwa kwa njia MOJA
// kutoka hub. Mzunguko (loop) kwenye mtandao wa wireless uliobridge ni
// JANGA - broadcast storm inazima mtandao MZIMA, siyo link moja, na
// inajirudia yenyewe hadi mtu akate umeme.
//
// Kwa hiyo ukaguzi wa topology UNATANGULIA mpango wa route. Mpango
// hauhesabiwi kabisa kwenye topology yenye mzunguko: route za static
// kwenye grafu yenye mzunguko hazina jibu moja sahihi.
//
// HAKUNA ANDIKO KWENYE ROUTER. Function hizi zinatengeneza MAANDISHI
// ya amri ambayo mtu anayasoma na kuyaendesha mwenyewe kwenye Winbox.
// Lango la ptpWriteAllowed() bado halijafunguliwa.
// =====================================================================

const PTP_VLAN_BASE = 100;      // VLAN ya site = 100 + slot (100..163)

/**
 * Hujenga grafu ya topology: node, link, anwani za transit na LAN.
 * Query MOJA kwa kila jedwali - siyo query ndani ya kitanzi.
 */
function ptpBuildGraph(int $user_id, $conn): array
{
    $nodes = [];
    foreach (ptpGetNodes($user_id, $conn) as $n) {
        $nodes[(int) $n['id']] = [
            'id'          => (int) $n['id'],
            'jina'        => $n['site_jina'],
            'role'        => $n['node_role'],
            'endpoint_id' => $n['endpoint_id'] !== null ? (int) $n['endpoint_id'] : null,
            'mgmt_ip'     => $n['mgmt_ip'],
            'ros'         => $n['routeros_version'] ?? null,
            'tunnel_ip'   => $n['tunnel_ip'],
            'lan'         => null,
            'vlan'        => null,
            'ospf'        => false,      // Hatua ya 6
            'area'        => null,
            'router_id'   => null,
        ];
    }

    // OSPF kwa kila node (Hatua ya 6) - inahitajika na ukaguzi wa mzunguko
    $q = $conn->prepare('SELECT node_id, imewashwa, area FROM ptp_ospf WHERE user_id = ?');
    $q->bind_param('i', $user_id);
    $q->execute();
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $o) {
        $id = (int) $o['node_id'];
        if (!isset($nodes[$id])) continue;
        $nodes[$id]['ospf'] = ((int) $o['imewashwa']) === 1;
        $nodes[$id]['area'] = $o['area'];
    }
    $q->close();

    // router-id = anwani ya mgmt /32 iliyotengwa
    $q = $conn->prepare("SELECT assigned_id, cidr FROM ip_allocations
                          WHERE user_id = ? AND assigned_type = 'site_mgmt'
                            AND released_at IS NULL");
    $q->bind_param('i', $user_id);
    $q->execute();
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $a) {
        $id = (int) $a['assigned_id'];
        if (isset($nodes[$id])) $nodes[$id]['router_id'] = explode('/', $a['cidr'])[0];
    }
    $q->close();

    // LAN za site kutoka IPAM
    $q = $conn->prepare("SELECT assigned_id, cidr FROM ip_allocations
                          WHERE user_id = ? AND assigned_type = 'site_lan'
                            AND released_at IS NULL");
    $q->bind_param('i', $user_id);
    $q->execute();
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $a) {
        $id = (int) $a['assigned_id'];
        if (isset($nodes[$id])) {
            $nodes[$id]['lan']  = $a['cidr'];
            $nodes[$id]['vlan'] = ptpLanVlan($a['cidr']);
        }
    }
    $q->close();

    // Transit kwa kila link
    $transit = [];
    $q = $conn->prepare('SELECT link_id, cidr, a_address, b_address
                           FROM transit_networks WHERE user_id = ?');
    $q->bind_param('i', $user_id);
    $q->execute();
    foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $t) {
        $transit[(int) $t['link_id']] = $t;
    }
    $q->close();

    $links = []; $adj = [];
    foreach ($nodes as $id => $_) $adj[$id] = [];
    foreach (ptpGetLinks($user_id, $conn) as $l) {
        $id = (int) $l['id'];
        $a  = (int) $l['a_node_id'];
        $b  = (int) $l['b_node_id'];
        $t  = $transit[$id] ?? null;
        $links[$id] = [
            'id'      => $id,
            'jina'    => $l['jina'],
            'a'       => $a,
            'b'       => $b,
            'a_if'    => $l['a_interface'] ?? null,
            'b_if'    => $l['b_interface'] ?? null,
            'status'  => $l['status'],
            // Uwezo wa link - unahitajika na ukaguzi wa kuzidisha (Hatua ya 5).
            'expected_mbps' => $l['expected_mbps'] !== null ? (int) $l['expected_mbps'] : null,
            'ospf_cost'     => isset($l['ospf_cost']) && $l['ospf_cost'] !== null
                               ? (int) $l['ospf_cost'] : null,
            'cidr'    => $t['cidr']      ?? null,
            'a_addr'  => $t['a_address'] ?? null,
            'b_addr'  => $t['b_address'] ?? null,
        ];
        if (isset($adj[$a]) && isset($adj[$b]) && $a !== $b) {
            $adj[$a][] = ['jirani' => $b, 'link' => $id];
            $adj[$b][] = ['jirani' => $a, 'link' => $id];
        }
    }

    return ['nodes' => $nodes, 'links' => $links, 'adj' => $adj];
}

/** Anwani ya node fulani kwenye link fulani (upande wake). */
function ptpLinkAddr(array $link, int $node_id): ?string
{
    if ($link['a'] === $node_id) return $link['a_addr'];
    if ($link['b'] === $node_id) return $link['b_addr'];
    return null;
}

/** Interface ya node fulani kwenye link fulani. */
function ptpLinkIface(array $link, int $node_id): ?string
{
    if ($link['a'] === $node_id) return $link['a_if'];
    if ($link['b'] === $node_id) return $link['b_if'];
    return null;
}

/** VLAN ya site kutokana na LAN yake: 100 + slot ndani ya /18 ya hub. */
function ptpLanVlan(?string $lan_cidr): ?int
{
    if (!$lan_cidr) return null;
    $p = explode('.', explode('/', $lan_cidr)[0]);
    if (count($p) !== 4) return null;
    $slot = ((int) $p[2]) % PTP_SITE_SLOTS;      // nafasi ndani ya /18
    return PTP_VLAN_BASE + $slot;
}

/**
 * Hukagua topology KABLA ya kupanga route.
 *
 * Inarudisha ['ok'=>bool, 'matatizo'=>[['uzito','aina','maelezo']]]
 * uzito: 'critical' inazuia mpango; 'warning'/'info' hairuhusu tu.
 */
function ptpValidateTopology(array $g): array
{
    $matatizo = [];
    $ongeza = function (string $uzito, string $aina, string $maelezo) use (&$matatizo) {
        $matatizo[] = ['uzito' => $uzito, 'aina' => $aina, 'maelezo' => $maelezo];
    };

    if (!$g['nodes']) {
        return ['ok' => false, 'matatizo' => [[
            'uzito' => 'critical', 'aina' => 'hakuna_node',
            'maelezo' => 'Hakuna node yoyote. Ongeza site na node kwanza.']]];
    }

    // ── Link mbovu ──
    $jozi = [];
    foreach ($g['links'] as $l) {
        if ($l['a'] === $l['b']) {
            $ongeza('critical', 'link_yenyewe',
                sprintf('Link "%s" inaunganisha node na YENYEWE.', $l['jina']));
            continue;
        }
        $ufunguo = min($l['a'], $l['b']) . '-' . max($l['a'], $l['b']);
        if (isset($jozi[$ufunguo])) {
            $ongeza('warning', 'link_mara_mbili', sprintf(
                'Link "%s" na "%s" zinaunganisha node ZILEZILE. Moja inatosha, '
              . 'mbili zinaweza kutengeneza mzunguko.',
                $jozi[$ufunguo], $l['jina']));
        }
        $jozi[$ufunguo] = $l['jina'];
    }

    // ── Mzunguko: union-find kwenye grafu isiyo na mwelekeo ──
    $mzazi = [];
    foreach ($g['nodes'] as $id => $_) $mzazi[$id] = $id;
    $tafuta = function (int $x) use (&$mzazi, &$tafuta): int {
        while ($mzazi[$x] !== $x) { $mzazi[$x] = $mzazi[$mzazi[$x]]; $x = $mzazi[$x]; }
        return $x;
    };
    foreach ($g['links'] as $l) {
        if ($l['a'] === $l['b']) continue;
        if (!isset($mzazi[$l['a']]) || !isset($mzazi[$l['b']])) continue;
        $ra = $tafuta($l['a']); $rb = $tafuta($l['b']);
        if ($ra === $rb) {
            /* Njia ya ziada SIYO lazima iwe janga (Hatua ya 6).
             * Mzunguko wa L2 (bridge) ni broadcast storm. Lakini link
             * zenye /30 zao ni L3 - hakuna flooding - na OSPF ndiyo
             * inayochagua njia. Hiyo ndiyo failover. Kwa hiyo tunakagua
             * SHARTI MBILI kabla ya kupiga kelele. */
            $ina_transit = $l['cidr'] !== null;
            $ospf_a = !empty($g['nodes'][$l['a']]['ospf']);
            $ospf_b = !empty($g['nodes'][$l['b']]['ospf']);

            if ($ina_transit && $ospf_a && $ospf_b) {
                $ongeza('info', 'njia_ya_ziada', sprintf(
                    'Njia ya ziada: link "%s" inatengeneza njia nyingine kati ya "%s" '
                  . 'na "%s". Hii SIYO loop ya bridge - link ina /30 yake na pande '
                  . 'zote mbili zina OSPF, hivyo ni failover.',
                    $l['jina'], $g['nodes'][$l['a']]['jina'] ?? '?',
                    $g['nodes'][$l['b']]['jina'] ?? '?'));
            } else {
                $sababu = [];
                if (!$ina_transit) $sababu[] = 'haina transit /30';
                if (!$ospf_a || !$ospf_b) $sababu[] = 'OSPF haijawashwa pande zote';
                $ongeza('critical', 'mzunguko', sprintf(
                    'MZUNGUKO: link "%s" inafunga njia iliyokwishakuwepo kati ya "%s" na "%s" '
                  . '(%s). Kwenye mtandao wa wireless uliobridge huu ni broadcast storm - '
                  . 'mtandao MZIMA unakufa, siyo link hii pekee. Ili iwe failover badala ya '
                  . 'janga: tenga /30 na washa OSPF pande zote mbili.',
                    $l['jina'], $g['nodes'][$l['a']]['jina'] ?? '?',
                    $g['nodes'][$l['b']]['jina'] ?? '?', implode(', ', $sababu)));
            }
        } else {
            $mzazi[$ra] = $rb;
        }
    }

    // ── Hub ──
    $hubs = array_keys(array_filter($g['nodes'], fn($n) => $n['role'] === 'hub'));
    if (!$hubs) {
        $ongeza('critical', 'hakuna_hub',
            'Hakuna node ya aina "hub". Bila hub hakuna lango wala mahali pa kuanzia route.');
    }

    // ── Node zisizofikika kutoka hub yoyote ──
    $zimefikiwa = [];
    $foleni = $hubs;
    foreach ($hubs as $h) $zimefikiwa[$h] = true;
    while ($foleni) {
        $sasa = array_shift($foleni);
        foreach ($g['adj'][$sasa] ?? [] as $hatua) {
            if (!isset($zimefikiwa[$hatua['jirani']])) {
                $zimefikiwa[$hatua['jirani']] = true;
                $foleni[] = $hatua['jirani'];
            }
        }
    }
    foreach ($g['nodes'] as $id => $n) {
        if (!isset($zimefikiwa[$id])) {
            $ongeza('critical', 'haifikiki', sprintf(
                'Site "%s" HAIFIKIKI kutoka hub yoyote. Hakuna link inayoiunganisha.',
                $n['jina']));
        }
    }

    // ── Hub mbili kwenye kundi moja ──
    if (count($hubs) > 1) {
        $makundi = [];
        foreach ($hubs as $h) $makundi[$tafuta($h)][] = $g['nodes'][$h]['jina'];
        foreach ($makundi as $majina) {
            if (count($majina) > 1) {
                $ongeza('warning', 'hub_mbili', sprintf(
                    'Hub "%s" ziko kwenye mtandao MMOJA. Default route ya site '
                  . 'zilizo kati yao haitakuwa wazi inapitia hub ipi.',
                    implode('" na "', $majina)));
            }
        }
    }

    // ── Data inayokosekana kwa mpango wa route ──
    foreach ($g['nodes'] as $n) {
        if ($n['lan'] === null) {
            $ongeza('info', 'hakuna_lan', sprintf(
                'Site "%s" haina LAN iliyotengwa. Haitakuwa na route ya kuifikia.',
                $n['jina']));
        }
    }
    foreach ($g['links'] as $l) {
        if ($l['a'] === $l['b']) continue;
        if ($l['cidr'] === null) {
            $ongeza('info', 'hakuna_transit', sprintf(
                'Link "%s" haina transit /30. Tenga kwenye "Anwani za mtandao".',
                $l['jina']));
        }
    }

    $kali = array_filter($matatizo, fn($m) => $m['uzito'] === 'critical');
    return ['ok' => count($kali) === 0, 'matatizo' => $matatizo];
}

/**
 * Hupanga static routes kwa kila node.
 *
 * Mtindo ni mti wenye mzizi kwenye hub:
 *   • kila node isiyo hub inapata default route kuelekea kwa mzazi wake
 *   • kila node inapata route ya KILA LAN iliyo nyuma ya kila mtoto wake
 *
 * Inarudisha ['ok'=>bool, 'kosa'=>?string, 'mipango'=>[node_id => [...]]]
 */
function ptpRoutePlan(int $user_id, $conn): array
{
    $g = ptpBuildGraph($user_id, $conn);
    $ukaguzi = ptpValidateTopology($g);
    if (!$ukaguzi['ok']) {
        return ['ok' => false, 'graph' => $g, 'ukaguzi' => $ukaguzi, 'mipango' => [],
                'kosa' => 'Topology ina matatizo makubwa. Route haziwezi kupangwa '
                        . 'mpaka yarekebishwe.'];
    }

    // ── Jenga mti kutoka kila hub (BFS) ──
    $mzazi = []; $mzaziLink = []; $watoto = []; $mpangilio = [];
    $hubs = array_keys(array_filter($g['nodes'], fn($n) => $n['role'] === 'hub'));
    $zimeonwa = [];
    foreach ($hubs as $h) { $zimeonwa[$h] = true; $mpangilio[] = $h; }
    $foleni = $hubs;
    while ($foleni) {
        $sasa = array_shift($foleni);
        foreach ($g['adj'][$sasa] as $hatua) {
            $j = $hatua['jirani'];
            if (isset($zimeonwa[$j])) continue;
            $zimeonwa[$j]    = true;
            $mzazi[$j]       = $sasa;
            $mzaziLink[$j]   = $hatua['link'];
            $watoto[$sasa][] = $j;
            $mpangilio[]     = $j;
            $foleni[]        = $j;
        }
    }

    // ── LAN zilizo nyuma ya kila node (kutoka majani kwenda juu) ──
    $nyuma = [];
    foreach (array_reverse($mpangilio) as $id) {
        $zake = [];
        if ($g['nodes'][$id]['lan']) $zake[] = $g['nodes'][$id]['lan'];
        foreach ($watoto[$id] ?? [] as $m) $zake = array_merge($zake, $nyuma[$m]);
        $nyuma[$id] = $zake;
    }

    // ── Route kwa kila node ──
    $mipango = [];
    foreach ($mpangilio as $id) {
        $route = [];

        // Default route kuelekea hub
        if (isset($mzazi[$id])) {
            $l  = $g['links'][$mzaziLink[$id]];
            $gw = ptpLinkAddr($l, $mzazi[$id]);
            if ($gw !== null) {
                $route[] = [
                    'dst'     => '0.0.0.0/0',
                    'gw'      => explode('/', $gw)[0],
                    'kwa_nini' => 'Default: kila kitu kingine kinapitia '
                                . $g['nodes'][$mzazi[$id]]['jina'],
                ];
            }
        }

        // Route kuelekea kila mtoto
        foreach ($watoto[$id] ?? [] as $m) {
            $l  = $g['links'][$mzaziLink[$m]];
            $gw = ptpLinkAddr($l, $m);
            if ($gw === null) continue;
            foreach ($nyuma[$m] as $lan) {
                $route[] = [
                    'dst'     => $lan,
                    'gw'      => explode('/', $gw)[0],
                    'kwa_nini' => 'Kuelekea ' . $g['nodes'][$m]['jina'],
                ];
            }
        }

        $mipango[$id] = [
            'node'   => $g['nodes'][$id],
            'routes' => $route,
            'anwani' => ptpNodeAddresses($g, $id, $mzazi, $mzaziLink, $watoto),
            // Link inayoelekea hub. Hatua ya 6 inaiua kwenye jaribio ili
            // kujua kama kweli kuna njia ya pili, badala ya kudhani.
            'mzazi'      => $mzazi[$id]     ?? null,
            'mzazi_link' => $mzaziLink[$id] ?? null,
        ];
    }

    return ['ok' => true, 'kosa' => null, 'graph' => $g,
            'ukaguzi' => $ukaguzi, 'mipango' => $mipango];
}

/** Anwani za transit zinazopaswa kuwa kwenye node hii, na interface zake. */
function ptpNodeAddresses(array $g, int $id, array $mzazi, array $mzaziLink, array $watoto): array
{
    $out = [];
    $links = [];
    if (isset($mzaziLink[$id])) $links[] = $mzaziLink[$id];
    foreach ($watoto[$id] ?? [] as $m) if (isset($mzaziLink[$m])) $links[] = $mzaziLink[$m];

    foreach ($links as $lid) {
        $l = $g['links'][$lid];
        $addr = ptpLinkAddr($l, $id);
        if ($addr === null) continue;
        $out[] = [
            'addr'      => $addr,
            'interface' => ptpLinkIface($l, $id),
            'link'      => $l['jina'],
        ];
    }
    return $out;
}

/**
 * Hutengeneza amri za RouterOS kwa node MOJA, pamoja na amri za
 * KURUDISHA.
 *
 * Kila kitu kinachotengenezwa kinapata comment "tech5g-ptp". Hii siyo
 * mapambo: amri ya kurudisha inatafuta KWA COMMENT, hivyo haiwezi
 * KAMWE kufuta route au anwani ambayo mtu ameiweka kwa mkono. Revert
 * inayofuta kazi ya mtu mwingine ni mbaya kuliko kutorudisha kabisa.
 *
 * Inarudisha ['amri'=>[], 'rudisha'=>[], 'onyo'=>[]]
 */
const PTP_CONFIG_TAG = 'tech5g-ptp';

function ptpGenerateConfig(array $mpango): array
{
    $amri = []; $rudisha = []; $onyo = [];
    $tag  = PTP_CONFIG_TAG;

    foreach ($mpango['anwani'] as $a) {
        if (empty($a['interface'])) {
            $onyo[] = sprintf(
                'Anwani %s (link "%s") haiwezi kutengenezwa: interface haijawekwa. '
              . 'Iweke kwenye fomu ya link.', $a['addr'], $a['link']);
            continue;
        }
        $amri[] = sprintf('/ip address add address=%s interface=%s comment="%s"',
                          $a['addr'], $a['interface'], $tag);
        $rudisha[] = sprintf('/ip address remove [find comment="%s" and address=%s]',
                             $tag, $a['addr']);
    }

    foreach ($mpango['routes'] as $r) {
        $amri[] = sprintf('/ip route add dst-address=%s gateway=%s comment="%s"',
                          $r['dst'], $r['gw'], $tag);
        $rudisha[] = sprintf('/ip route remove [find comment="%s" and dst-address=%s]',
                             $tag, $r['dst']);
    }

    // Kurudisha kunafanyika kinyume cha mpangilio wa kuweka: route
    // zinaondolewa kabla ya anwani zinazozitegemea.
    $rudisha = array_reverse($rudisha);

    return ['amri' => $amri, 'rudisha' => $rudisha, 'onyo' => $onyo];
}

// =====================================================================
// HATUA YA 5: SERA (ruhusa za mtandao + bandwidth queues)
// ---------------------------------------------------------------------
// §13.4: mfumo wa role una thamani MBILI pekee (admin/user), hivyo
// "anaweza kusimamia PtP" hauwezi kuelezwa. Hii inazuia reseller
// kujihudumia mwenyewe.
//
// CHAGUO-MSINGI LINALINDA TABIA ILIYOPO. Leo kila mtumiaji aliyeingia
// ana uwezo kamili wa PtP kwenye data YAKE. Kubadilisha hilo kuwa
// "kataa kwa chaguo-msingi" kungefunga resellers 12 nje ya kazi yao
// bila onyo. Kwa hiyo chaguo-msingi hapa ni RUHUSU - isipokuwa moja.
//
// `ptp_write` INAKATALIWA kwa chaguo-msingi kwa KILA MTU, admin
// akiwemo. Ndiyo lango linalohitajika kabla ya kujihudumia, na ndiyo
// sababu halisi ya hatua hii.
// =====================================================================

const PTP_RUHUSA_CHAGUO = [
    'ptp_view'   => true,    // kuona topology
    'ptp_edit'   => true,    // kuhariri site, node, link
    'ptp_ipam'   => true,    // kutenga anwani
    'ptp_backup' => true,    // kuchukua backup (kusoma router)
    'ptp_write'  => false,   // KUANDIKA kwenye router - KAMWE kwa chaguo-msingi
];

/**
 * Je mtumiaji ana ruhusa hii?
 *
 * Safu ya wazi kwenye ptp_permissions inashinda chaguo-msingi.
 * Ruhusa isiyojulikana INAKATALIWA - kosa la kuandika jina la ruhusa
 * halipaswi kufungua mlango.
 */
function ptpAnaRuhusa($conn, int $user_id, string $ruhusa): bool
{
    if (!array_key_exists($ruhusa, PTP_RUHUSA_CHAGUO)) return false;

    $stmt = $conn->prepare('SELECT imeruhusiwa FROM ptp_permissions
                             WHERE user_id = ? AND ruhusa = ? LIMIT 1');
    $stmt->bind_param('is', $user_id, $ruhusa);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($row !== null) return ((int) $row['imeruhusiwa']) === 1;
    return PTP_RUHUSA_CHAGUO[$ruhusa];
}

/** Ruhusa zote za mtumiaji, pamoja na zinazotokana na chaguo-msingi. */
function ptpRuhusaZote($conn, int $user_id): array
{
    $out = [];
    foreach (PTP_RUHUSA_CHAGUO as $r => $chaguo)
        $out[$r] = ['hali' => $chaguo, 'chanzo' => 'chaguo-msingi', 'maelezo' => null];

    $stmt = $conn->prepare('SELECT ruhusa, imeruhusiwa, maelezo, imetolewa_lini
                              FROM ptp_permissions WHERE user_id = ?');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if (!isset($out[$r['ruhusa']])) continue;
        $out[$r['ruhusa']] = [
            'hali'    => ((int) $r['imeruhusiwa']) === 1,
            'chanzo'  => 'imewekwa ' . $r['imetolewa_lini'],
            'maelezo' => $r['maelezo'],
        ];
    }
    $stmt->close();
    return $out;
}

/**
 * Huweka ruhusa. ADMIN PEKEE - mwitaji LAZIMA athibitishe hilo kwanza;
 * function hii inachukua $admin_id kwa kumbukumbu, HAIKAGUI role.
 */
function ptpWekaRuhusa($conn, int $admin_id, int $user_id, string $ruhusa,
                       bool $ruhusu, ?string $maelezo = null): bool
{
    if (!array_key_exists($ruhusa, PTP_RUHUSA_CHAGUO)) return false;

    $thamani = $ruhusu ? 1 : 0;
    $stmt = $conn->prepare('INSERT INTO ptp_permissions
            (user_id, ruhusa, imeruhusiwa, imetolewa_na, imetolewa_lini, maelezo)
            VALUES (?, ?, ?, ?, NOW(), ?)
            ON DUPLICATE KEY UPDATE imeruhusiwa = VALUES(imeruhusiwa),
                                    imetolewa_na = VALUES(imetolewa_na),
                                    imetolewa_lini = NOW(),
                                    maelezo = VALUES(maelezo)');
    $stmt->bind_param('isiis', $user_id, $ruhusa, $thamani, $admin_id, $maelezo);
    $stmt->execute();
    $stmt->close();

    // Ruhusa ni uamuzi wa usalama - kumbukumbu si hiari.
    ptpLogEvent($conn, $user_id, 'ruhusa', sprintf(
        '%s %s kwa mtumiaji #%d na admin #%d%s',
        $ruhusa, $ruhusu ? 'IMETOLEWA' : 'IMEKATALIWA', $user_id, $admin_id,
        $maelezo ? ' (' . $maelezo . ')' : ''),
        null, null, $ruhusa === 'ptp_write' ? 'warning' : 'info');
    return true;
}

// ── Bandwidth queues ─────────────────────────────────────────────────

/** Queue za site zote za reseller. */
function ptpGetQueues(int $user_id, $conn): array
{
    $sql = 'SELECT q.*, s.jina AS site_jina, n.node_role
              FROM site_queues q
              JOIN network_nodes n ON n.id = q.node_id
              JOIN sites s         ON s.id = n.site_id
             WHERE q.user_id = ?
             ORDER BY s.jina';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $out = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $out;
}

/** Huhifadhi queue ya site. Inarudisha ['ok'=>bool,'kosa'=>?string] */
function ptpSetQueue($conn, int $user_id, int $node_id, int $down, int $up,
                     int $priority, bool $washwa): array
{
    if (!ptpOwns('network_nodes', $node_id, $user_id, $conn))
        return ['ok' => false, 'kosa' => 'Node hii si yako.'];
    if ($down < 1 || $down > 100000 || $up < 1 || $up > 100000)
        return ['ok' => false, 'kosa' => 'Kasi lazima iwe kati ya 1 na 100000 Mbps.'];
    if ($priority < 1 || $priority > 8)
        return ['ok' => false, 'kosa' => 'Priority ya RouterOS ni 1 (juu) hadi 8 (chini).'];

    $w = $washwa ? 1 : 0;
    $stmt = $conn->prepare('INSERT INTO site_queues
            (user_id, node_id, download_mbps, upload_mbps, priority, imewashwa)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE download_mbps = VALUES(download_mbps),
                                    upload_mbps   = VALUES(upload_mbps),
                                    priority      = VALUES(priority),
                                    imewashwa     = VALUES(imewashwa)');
    $stmt->bind_param('iiiiii', $user_id, $node_id, $down, $up, $priority, $w);
    $stmt->execute();
    $stmt->close();

    ptpLogEvent($conn, $user_id, 'queue_saved', sprintf(
        'Queue ya node #%d: %d/%d Mbps, priority %d, %s',
        $node_id, $down, $up, $priority, $washwa ? 'imewashwa' : 'imezimwa'),
        $node_id, null, 'info');
    return ['ok' => true, 'kosa' => null];
}

/** Hufuta queue ya site. */
function ptpDeleteQueue($conn, int $user_id, int $node_id): bool
{
    $stmt = $conn->prepare('DELETE FROM site_queues WHERE node_id = ? AND user_id = ?');
    $stmt->bind_param('ii', $node_id, $user_id);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    if ($n > 0) ptpLogEvent($conn, $user_id, 'queue_deleted',
        sprintf('Queue ya node #%d imefutwa.', $node_id), $node_id, null, 'info');
    return $n > 0;
}

/**
 * UKAGUZI WA KUZIDISHA (oversubscription).
 *
 * Hili ndilo swali ambalo queue peke yake HAIWEZI kujibu: ukiahidi
 * 50 Mbps kwa kila site 10 zilizo nyuma ya link ya 100 Mbps, umeuza
 * 500 Mbps kwenye bomba la 100. Queue zitatekeleza kikomo cha kila
 * site kikamilifu na link bado itajaa - na malalamiko yatakuwa
 * "intaneti ni polepole", siyo "queue imekosea".
 *
 * Kwa kila link, inajumlisha download ya site ZOTE zilizo nyuma yake
 * na kulinganisha na expected_mbps ya link.
 *
 * Inarudisha [['link','uwezo','imeuzwa','uwiano','site'] ...]
 */
function ptpOversubscription(int $user_id, $conn): array
{
    $p = ptpRoutePlan($user_id, $conn);
    if (!$p['ok']) return [];
    $g = $p['graph'];

    $queues = [];
    foreach (ptpGetQueues($user_id, $conn) as $q)
        if ((int) $q['imewashwa'] === 1) $queues[(int) $q['node_id']] = $q;

    // Jenga mti tena (BFS kutoka hub) ili tujue nani yuko nyuma ya nani
    $mzazi = []; $mzaziLink = []; $watoto = []; $mpangilio = [];
    $hubs = array_keys(array_filter($g['nodes'], fn($n) => $n['role'] === 'hub'));
    $zimeonwa = [];
    foreach ($hubs as $h) { $zimeonwa[$h] = true; $mpangilio[] = $h; }
    $foleni = $hubs;
    while ($foleni) {
        $sasa = array_shift($foleni);
        foreach ($g['adj'][$sasa] as $hatua) {
            $j = $hatua['jirani'];
            if (isset($zimeonwa[$j])) continue;
            $zimeonwa[$j] = true;
            $mzazi[$j] = $sasa; $mzaziLink[$j] = $hatua['link'];
            $watoto[$sasa][] = $j; $mpangilio[] = $j; $foleni[] = $j;
        }
    }

    // Jumla ya download nyuma ya kila node
    $jumla = []; $idadi = [];
    foreach (array_reverse($mpangilio) as $id) {
        $j = isset($queues[$id]) ? (int) $queues[$id]['download_mbps'] : 0;
        $k = isset($queues[$id]) ? 1 : 0;
        foreach ($watoto[$id] ?? [] as $m) { $j += $jumla[$m]; $k += $idadi[$m]; }
        $jumla[$id] = $j; $idadi[$id] = $k;
    }

    $ripoti = [];
    foreach ($mzaziLink as $node => $lid) {
        $l = $g['links'][$lid];
        $uwezo = (int) ($l['expected_mbps'] ?? 0);
        if ($uwezo <= 0) continue;              // hakuna uwezo uliojulikana
        if ($jumla[$node] <= 0) continue;        // hakuna queue nyuma yake
        $ripoti[] = [
            'link'    => $l['jina'],
            'uwezo'   => $uwezo,
            'imeuzwa' => $jumla[$node],
            'uwiano'  => round($jumla[$node] / $uwezo, 2),
            'site'    => $idadi[$node],
        ];
    }
    usort($ripoti, fn($a, $b) => $b['uwiano'] <=> $a['uwiano']);
    return $ripoti;
}

/**
 * Amri za RouterOS za queue ya site, pamoja na za kurudisha.
 * Kama Hatua ya 4: kila kitu kinapata comment ya tech5g, na kurudisha
 * kunatafuta KWA COMMENT ili kisifute queue ya mtu.
 */
function ptpGenerateQueueConfig(array $queue, ?string $lan_cidr): array
{
    if (!$lan_cidr)
        return ['amri' => [], 'rudisha' => [], 'onyo' => [
            'Site hii haina LAN iliyotengwa, hivyo queue haina target.']];
    if ((int) $queue['imewashwa'] !== 1)
        return ['amri' => [], 'rudisha' => [], 'onyo' => ['Queue imezimwa.']];

    // Jina LAZIMA liwe la kipekee. Kuliteremsha kutoka jina la site
    // PEKEE kungegongana: "Site A!" na "Site A?" zote zinakuwa
    // "site-a", na amri ya kurudisha ya moja ingefuta queue ya
    // NYINGINE - hitilafu ileile tuliyoizuia kwenye Hatua ya 4.
    // node_id mwishoni inahakikisha ukipekee.
    $slug = preg_replace('/[^A-Za-z0-9]+/', '-', strtolower($queue['site_jina'] ?? 'site'));
    $slug = trim(substr($slug, 0, 32), '-');
    $jina = 'tech5g-' . ($slug !== '' ? $slug . '-' : '') . (int) $queue['node_id'];

    // RouterOS: max-limit ni upload/download kwa mtazamo wa router
    $amri = [sprintf(
        '/queue simple add name="%s" target=%s max-limit=%dM/%dM priority=%d/%d comment="%s"',
        $jina, $lan_cidr, (int) $queue['upload_mbps'], (int) $queue['download_mbps'],
        (int) $queue['priority'], (int) $queue['priority'], PTP_CONFIG_TAG)];

    $rudisha = [sprintf('/queue simple remove [find comment="%s" and name="%s"]',
                        PTP_CONFIG_TAG, $jina)];

    return ['amri' => $amri, 'rudisha' => $rudisha, 'onyo' => []];
}

// =====================================================================
// HATUA YA 6: USTAHIMILIVU (OSPF, failover, intaneti mbadala)
// ---------------------------------------------------------------------
// §6-B: "local backup second, since it needs route preference and
// health-triggered failover; OSPF only if the topology stops being a
// tree."
//
// Kwa hiyo OSPF SIYO kitu cha kuwasha kila mahali. Kwenye MTI haina
// manufaa: hakuna njia mbadala ya kuhamia, na static routes za Hatua
// ya 4 zinatosha na ni rahisi kufuatilia. OSPF inakuwa na maana PALE
// TU kuna njia ya ziada.
//
// NJIA YA ZIADA ILIYO-ROUTED SIYO "LOOP".
// Hatua ya 4 inakataa kila mzunguko kwa sababu mzunguko wa L2
// (bridge) ni broadcast storm. Lakini link zenye /30 zao ni L3:
// hakuna flooding, na OSPF ndiyo inayochagua njia. Ndiyo failover
// yenyewe. Sheria sasa:
//   mzunguko + link zote zina /30 + pande zote zina OSPF  -> SAWA
//   vinginevyo                                            -> CRITICAL
// =====================================================================

const PTP_OSPF_REF_MBPS   = 100;   // RouterOS reference bandwidth
const PTP_HUB_DISTANCE    = 1;     // njia ya kawaida (kupitia hub)
const PTP_BACKUP_DISTANCE = 20;    // intaneti ya hapo - ya dharura pekee

/**
 * Hutenga /32 ya kusimamia node, kutoka /24 ya kwanza ya /22 ya hub.
 *
 * Hii ndiyo router-id ya OSPF. Router-id HAIHIFADHIWI kwenye jedwali
 * lake: inatoka hapa pekee. Kuihifadhi mara mbili kungeruhusu
 * zikatofautiana, na router-id mbili zinazofanana huvunja OSPF
 * kimyakimya - majirani hawaunganiki na hakuna kosa linaloeleweka.
 * uq_alloc_cidr ndiyo inayohakikisha ukipekee.
 */
function ptpAllocateNodeMgmt($conn, int $user_id, int $node_id): array
{
    if (!ptpOwns('network_nodes', $node_id, $user_id, $conn))
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Node hii si yako.'];

    $ipo = ptpAnwaniIliyopo($conn, $user_id, 'site_mgmt', $node_id);
    if ($ipo !== null)
        return ['ok' => true, 'cidr' => $ipo['cidr'], 'kosa' => null, 'ilikuwepo' => true];

    $octet = ptpHubOctet($conn, $node_id, $user_id);
    if ($octet === null)
        return ['ok' => false, 'cidr' => null,
                'kosa' => 'Hakuna hub yenye tunnel inayoifikia node hii.'];

    $pool = ptpPoolId($conn, 'node_mgmt');
    if ($pool === null)
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Pool ya mgmt haipo.'];

    $watahiniwa = [];
    for ($i = 1; $i <= 254; $i++) $watahiniwa[$i] = ptpNodeMgmtIp($octet, $i);

    $r = ptpTengaCidr($conn, $watahiniwa, $pool, $user_id, 'site_mgmt', $node_id);
    if ($r === null)
        return ['ok' => false, 'cidr' => null, 'kosa' => 'Nafasi za mgmt (254) zimeisha.'];

    ptpLogEvent($conn, $user_id, 'ipam_alloc', sprintf(
        'Mgmt %s imetengwa kwa node #%d (router-id ya OSPF)', $r['cidr'], $node_id),
        $node_id, null, 'info');
    return ['ok' => true, 'cidr' => $r['cidr'], 'kosa' => null];
}

/** router-id = anwani ya mgmt bila /32. null kama haijatengwa. */
function ptpRouterId($conn, int $user_id, int $node_id): ?string
{
    $a = ptpAnwaniIliyopo($conn, $user_id, 'site_mgmt', $node_id);
    return $a ? explode('/', $a['cidr'])[0] : null;
}

/**
 * Gharama ya OSPF kutoka kasi ya link, kama RouterOS: ref / bandwidth.
 * Link ya haraka inapata gharama NDOGO, hivyo OSPF inaichagua.
 */
/**
 * Huchuja jina la interface ya RouterOS.
 *
 * Majina haya huingia kwenye amri za RouterOS, hivyo hayawezi kuwa
 * kitu chochote. RouterOS yenyewe inakubali herufi, namba, nukta,
 * mstari na kistari-chini pekee.
 *
 * ⚠️ AINA YA KURUDISHA SI `?string` KWA MAKUSUDI. Ukaguzi huu uliishi
 * kwenye ptp_topology.php na ulikuwa `?string`, na hiyo ilifanya
 * usifanye kazi KABISA: PHP kwenye hali dhaifu hubadilisha `false`
 * kuwa `""` ikiwa aina ni `?string`, hivyo tawi la `=== false`
 * halikufikiwa hata mara moja na jina lenye kosa lilihifadhiwa kama
 * tungo tupu kimyakimya — kisha amri ya `interface=` ilitoka bila
 * thamani. Jaribio liko kwenye tests/test_ptp_resilience.php.
 *
 * null = hakuna jina (ni halali); false = jina lenye kosa.
 */
function ptpChujaIface($v): string|false|null
{
    $v = trim((string) $v);
    if ($v === '') return null;
    return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $v) ? $v : false;
}

function ptpOspfCost(?int $mbps, ?int $iliyowekwa = null): int
{
    if ($iliyowekwa !== null && $iliyowekwa >= 1) return $iliyowekwa;
    if ($mbps === null || $mbps < 1) return 10;        // haijulikani - wastani
    return max(1, (int) round(PTP_OSPF_REF_MBPS / $mbps));
}

/** Mipangilio ya OSPF ya node zote za reseller. */
function ptpGetOspf(int $user_id, $conn): array
{
    $stmt = $conn->prepare('SELECT node_id, imewashwa, area FROM ptp_ospf WHERE user_id = ?');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r)
        $out[(int) $r['node_id']] = $r;
    $stmt->close();
    return $out;
}

/** Huwasha au kuzima OSPF kwenye node. */
function ptpSetOspf($conn, int $user_id, int $node_id, bool $washa, string $area): array
{
    if (!ptpOwns('network_nodes', $node_id, $user_id, $conn))
        return ['ok' => false, 'kosa' => 'Node hii si yako.'];
    if (!filter_var($area, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
        return ['ok' => false, 'kosa' => 'Area ya OSPF ni namba ya mtindo wa IP, mfano 0.0.0.0.'];

    // OSPF bila router-id haiwezi kuanza - tenga mgmt /32 sasa.
    if ($washa && ptpRouterId($conn, $user_id, $node_id) === null) {
        $m = ptpAllocateNodeMgmt($conn, $user_id, $node_id);
        if (!$m['ok'])
            return ['ok' => false, 'kosa' => 'router-id haiwezi kutengwa: ' . $m['kosa']];
    }

    $w = $washa ? 1 : 0;
    $stmt = $conn->prepare('INSERT INTO ptp_ospf (user_id, node_id, imewashwa, area)
                            VALUES (?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE imewashwa = VALUES(imewashwa),
                                                    area = VALUES(area)');
    $stmt->bind_param('iiis', $user_id, $node_id, $w, $area);
    $stmt->execute();
    $stmt->close();

    ptpLogEvent($conn, $user_id, 'ospf', sprintf('OSPF %s kwenye node #%d (area %s)',
        $washa ? 'imewashwa' : 'imezimwa', $node_id, $area), $node_id, null, 'info');
    return ['ok' => true, 'kosa' => null];
}

/** Intaneti mbadala ya site zote. */
function ptpGetSiteInternet(int $user_id, $conn): array
{
    $stmt = $conn->prepare('SELECT * FROM site_internet WHERE user_id = ?');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r)
        $out[(int) $r['node_id']] = $r;
    $stmt->close();
    return $out;
}

/**
 * Huhifadhi intaneti mbadala ya site.
 *
 * distance LAZIMA iwe kubwa kuliko ya njia ya hub. Ikiwa ndogo au
 * sawa, site ingeacha kutumia hub KABISA - trafiki ya wateja
 * ingetoka kwenye ISP wa hapo kimyakimya, na bili ya hub ingebaki
 * ikilipwa bure.
 */
function ptpSetSiteInternet($conn, int $user_id, int $node_id, string $gw,
                            ?string $iface, int $distance, ?string $uchunguzi,
                            bool $washa): array
{
    if (!ptpOwns('network_nodes', $node_id, $user_id, $conn))
        return ['ok' => false, 'kosa' => 'Node hii si yako.'];
    if (!filter_var($gw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
        return ['ok' => false, 'kosa' => 'Lango la ISP si anwani halali ya IPv4.'];
    if ($uchunguzi !== null && $uchunguzi !== ''
        && !filter_var($uchunguzi, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
        return ['ok' => false, 'kosa' => 'IP ya uchunguzi si halali.'];
    if ($distance <= PTP_HUB_DISTANCE || $distance > 255)
        return ['ok' => false, 'kosa' => sprintf(
            'Distance lazima iwe kubwa kuliko %d (njia ya hub) na isizidi 255. '
          . 'Ikiwa ndogo, site ingeacha kutumia hub kabisa.', PTP_HUB_DISTANCE)];
    $iface = ptpChujaIface($iface);
    if ($iface === false)
        return ['ok' => false, 'kosa' => 'Jina la interface halikubaliki.'];

    $uchunguzi = ($uchunguzi === '') ? null : $uchunguzi;
    $w = $washa ? 1 : 0;
    $stmt = $conn->prepare('INSERT INTO site_internet
            (user_id, node_id, gateway, interface, distance, uchunguzi, imewashwa)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE gateway = VALUES(gateway), interface = VALUES(interface),
                                    distance = VALUES(distance), uchunguzi = VALUES(uchunguzi),
                                    imewashwa = VALUES(imewashwa)');
    $stmt->bind_param('iissisi', $user_id, $node_id, $gw, $iface, $distance, $uchunguzi, $w);
    $stmt->execute();
    $stmt->close();

    ptpLogEvent($conn, $user_id, 'intaneti_mbadala', sprintf(
        'Intaneti mbadala ya node #%d: %s distance %d, %s',
        $node_id, $gw, $distance, $washa ? 'imewashwa' : 'imezimwa'),
        $node_id, null, 'info');
    return ['ok' => true, 'kosa' => null];
}

/** Hufuta intaneti mbadala. */
function ptpDeleteSiteInternet($conn, int $user_id, int $node_id): bool
{
    $stmt = $conn->prepare('DELETE FROM site_internet WHERE node_id = ? AND user_id = ?');
    $stmt->bind_param('ii', $node_id, $user_id);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n > 0;
}

/**
 * Amri za OSPF kwa node moja.
 *
 * ⚠️ SINTAKSIA INATOFAUTIANA KATI YA RouterOS 6 NA 7, na siyo kidogo:
 * v7 iliandika upya `/routing ospf` nzima. Amri za v6 zinakataliwa na
 * v7 na kinyume chake. Hatari ya "RouterOS version drift" iko kwenye
 * jedwali la hatari la ripoti, na matoleo yaliyopo kwenye router 15 za
 * production HAYAJULIKANI (swali la wazi #3).
 *
 * Kwa hiyo: toleo likijulikana, tunatoa sintaksia yake. Lisipojulikana,
 * tunatoa ya v7 NA ONYO LA WAZI - siyo kukisia kimyakimya.
 *
 * $toleo: tungo ya `/system/resource` version, mf. "7.14.3" au "6.49.7"
 */
function ptpGenerateOspfConfig(array $node, array $link_zake, ?string $toleo): array
{
    $amri = []; $rudisha = []; $onyo = [];

    if (empty($node['ospf']))
        return ['amri' => [], 'rudisha' => [], 'onyo' => ['OSPF haijawashwa kwenye node hii.']];
    if (empty($node['router_id']))
        return ['amri' => [], 'rudisha' => [], 'onyo' => [
            'Hakuna router-id (mgmt /32 haijatengwa). OSPF haiwezi kuanza bila router-id.']];

    $kuu = null;
    if ($toleo !== null && preg_match('/^(\d+)\./', $toleo, $m)) $kuu = (int) $m[1];
    if ($kuu === null) {
        $onyo[] = 'Toleo la RouterOS halijulikani (router haijasomwa bado). '
                . 'Amri zilizo hapa chini ni za RouterOS 7. Kwenye RouterOS 6 '
                . 'ZITAKATALIWA - thibitisha toleo kabla ya kuziendesha.';
        $kuu = 7;
    } elseif ($kuu < 6) {
        $onyo[] = 'RouterOS ' . $toleo . ' ni ya zamani mno kuliko inavyoungwa mkono hapa.';
        $kuu = 6;
    }

    $rid  = $node['router_id'];
    $area = $node['area'] ?: '0.0.0.0';
    $tag  = PTP_CONFIG_TAG;

    if ($kuu >= 7) {
        // RouterOS 7: instance + area + interface-template
        $amri[] = sprintf('/routing/ospf/instance/add name=%s router-id=%s comment="%s"',
                          $tag, $rid, $tag);
        $amri[] = sprintf('/routing/ospf/area/add name=%s-area area-id=%s instance=%s comment="%s"',
                          $tag, $area, $tag, $tag);
        foreach ($link_zake as $lz) {
            if ($lz['cidr'] === null) {
                $onyo[] = sprintf('Link "%s" haina transit /30, hivyo haiwezi kuingia OSPF.',
                                  $lz['jina']);
                continue;
            }
            $amri[] = sprintf(
                '/routing/ospf/interface-template/add network=%s area=%s-area cost=%d comment="%s"',
                $lz['cidr'], $tag, $lz['cost'], $tag);
        }
        $rudisha[] = sprintf('/routing/ospf/interface-template/remove [find comment="%s"]', $tag);
        $rudisha[] = sprintf('/routing/ospf/area/remove [find comment="%s"]', $tag);
        $rudisha[] = sprintf('/routing/ospf/instance/remove [find comment="%s"]', $tag);
    } else {
        // RouterOS 6: instance + network + interface
        $amri[] = sprintf('/routing ospf instance set [find name=default] router-id=%s', $rid);
        $foreach_done = false;
        foreach ($link_zake as $lz) {
            if ($lz['cidr'] === null) {
                $onyo[] = sprintf('Link "%s" haina transit /30, hivyo haiwezi kuingia OSPF.',
                                  $lz['jina']);
                continue;
            }
            $amri[] = sprintf('/routing ospf network add network=%s area=backbone comment="%s"',
                              $lz['cidr'], $tag);
            if ($lz['interface'] !== null)
                $amri[] = sprintf('/routing ospf interface add interface=%s cost=%d comment="%s"',
                                  $lz['interface'], $lz['cost'], $tag);
            else
                $onyo[] = sprintf('Link "%s" haina interface, hivyo gharama ya OSPF '
                                . 'haiwezi kuwekwa kwenye RouterOS 6.', $lz['jina']);
            $foreach_done = true;
        }
        if (!$foreach_done) $onyo[] = 'Hakuna link iliyo tayari kwa OSPF kwenye node hii.';
        $rudisha[] = sprintf('/routing ospf interface remove [find comment="%s"]', $tag);
        $rudisha[] = sprintf('/routing ospf network remove [find comment="%s"]', $tag);
    }

    return ['amri' => $amri, 'rudisha' => $rudisha, 'onyo' => $onyo, 'toleo' => $kuu];
}

/**
 * Amri za intaneti mbadala ya site.
 *
 * Route mbili zenye distance tofauti ndizo failover yenyewe: RouterOS
 * inatumia distance ndogo, na ikishindikana inahamia kubwa. `check-gateway=ping`
 * ndiyo inayofanya ihamie HARAKA badala ya kusubiri route iondolewe.
 */
function ptpGenerateBackupInternet(array $mtandao, ?string $gw_ya_hub): array
{
    $amri = []; $rudisha = []; $onyo = [];
    $tag = PTP_CONFIG_TAG;

    if ((int) $mtandao['imewashwa'] !== 1)
        return ['amri' => [], 'rudisha' => [], 'onyo' => ['Intaneti mbadala imezimwa.']];

    $distance = (int) $mtandao['distance'];
    if ($gw_ya_hub !== null) {
        $amri[] = sprintf(
            '/ip route add dst-address=0.0.0.0/0 gateway=%s distance=%d check-gateway=ping comment="%s"',
            $gw_ya_hub, PTP_HUB_DISTANCE, $tag);
    } else {
        $onyo[] = 'Hakuna njia ya hub kwa site hii, hivyo route ya kawaida haikutengenezwa. '
                . 'Intaneti mbadala ingekuwa njia PEKEE - siyo mbadala.';
    }

    $amri[] = sprintf(
        '/ip route add dst-address=0.0.0.0/0 gateway=%s distance=%d check-gateway=ping comment="%s"',
        $mtandao['gateway'], $distance, $tag);

    if (!empty($mtandao['uchunguzi'])) {
        $amri[] = sprintf(
            '/ip route add dst-address=%s/32 gateway=%s scope=10 comment="%s"',
            $mtandao['uchunguzi'], $mtandao['gateway'], $tag);
        $rudisha[] = sprintf('/ip route remove [find comment="%s" and dst-address=%s/32]',
                             $tag, $mtandao['uchunguzi']);
    } else {
        $onyo[] = 'Hakuna IP ya uchunguzi. check-gateway=ping itapima lango la ISP pekee, '
                . 'hivyo ISP akiwa hai lakini intaneti imekufa, failover haitatokea.';
    }

    $rudisha[] = sprintf('/ip route remove [find comment="%s" and dst-address=0.0.0.0/0]', $tag);
    return ['amri' => $amri, 'rudisha' => array_reverse($rudisha), 'onyo' => $onyo];
}

/**
 * Je, node hii ingefikika kutoka hub ikiwa link yake ya juu imekufa?
 *
 * SIYO swali la "OSPF imewashwa?". OSPF iliyowashwa kwenye node
 * isiyo na njia ya pili haitoi chochote - site bado inakufa. Hapa
 * tunauondoa link wa juu kwenye grafu na kuangalia kama bado kuna
 * njia kutoka hub yoyote.
 *
 * Masharti ya link kutumika ni YALE YALE ya ptpValidateTopology():
 * transit /30 ipo NA OSPF pande zote mbili. Hivyo ripoti hii na
 * ukaguzi wa topology haviwezi kupingana.
 */
function ptpInaNjiaYaPili(array $g, int $node_id, ?int $link_uliokufa): bool
{
    if ($link_uliokufa === null) return false;

    $hubs = array_keys(array_filter($g['nodes'], fn($n) => $n['role'] === 'hub'));
    if (!$hubs) return false;

    $zimeonwa = []; $foleni = [];
    foreach ($hubs as $hb) { $zimeonwa[$hb] = true; $foleni[] = $hb; }

    while ($foleni) {
        $sasa = array_shift($foleni);
        if ($sasa === $node_id) return true;
        foreach ($g['adj'][$sasa] ?? [] as $hatua) {
            if ($hatua['link'] === $link_uliokufa) continue;   // imekufa
            $l = $g['links'][$hatua['link']] ?? null;
            if ($l === null || $l['cidr'] === null) continue;  // haina transit
            if (empty($g['nodes'][$l['a']]['ospf'])
                || empty($g['nodes'][$l['b']]['ospf'])) continue;
            $j = $hatua['jirani'];
            if (isset($zimeonwa[$j])) continue;
            $zimeonwa[$j] = true;
            $foleni[] = $j;
        }
    }
    return false;
}

/**
 * Mpango wa failover kwa kila node: njia ya kawaida, mbadala, na
 * kinachotokea link ya hub ikifa.
 */
function ptpFailoverPlan(int $user_id, $conn): array
{
    $p = ptpRoutePlan($user_id, $conn);
    if (!$p['ok']) return ['ok' => false, 'kosa' => $p['kosa'], 'safu' => []];

    $mtandao = ptpGetSiteInternet($user_id, $conn);
    $safu = [];

    foreach ($p['mipango'] as $nid => $mp) {
        $hub_gw = null;
        foreach ($mp['routes'] as $r)
            if ($r['dst'] === '0.0.0.0/0') { $hub_gw = $r['gw']; break; }

        $mb = $mtandao[$nid] ?? null;
        $ina_mbadala = $mb !== null && (int) $mb['imewashwa'] === 1;

        $njia_ya_pili = !empty($mp['node']['ospf'])
                     && ptpInaNjiaYaPili($p['graph'], (int) $nid, $mp['mzazi_link']);
        $hatari = false;

        if ($mp['node']['role'] === 'hub') {
            $hali = 'Hub - lango lenyewe';
        } elseif ($ina_mbadala) {
            $hali = 'Inahamia ISP wa hapo';
        } elseif ($njia_ya_pili) {
            $hali = 'OSPF itahamia njia ya pili';
        } elseif (!empty($mp['node']['ospf'])) {
            // Hapa ndipo ripoti ya zamani ilidanganya: OSPF imewashwa,
            // hivyo ilionekana salama, lakini hakuna njia ya pili KABISA.
            $hali   = 'OSPF imewashwa LAKINI hakuna njia ya pili - site inakufa';
            $hatari = true;
        } else {
            $hali   = 'HAKUNA mbadala - site inakufa';
            $hatari = true;
        }

        $safu[] = [
            'node'        => $mp['node'],
            'hub_gw'      => $hub_gw,
            'mbadala'     => $ina_mbadala ? $mb['gateway'] : null,
            'distance'    => $ina_mbadala ? (int) $mb['distance'] : null,
            'uchunguzi'   => $ina_mbadala ? ($mb['uchunguzi'] ?: null) : null,
            'hali'         => $hali,
            'njia_ya_pili' => $njia_ya_pili,
            'hatari'       => $hatari,
        ];
    }
    return ['ok' => true, 'kosa' => null, 'safu' => $safu];
}
