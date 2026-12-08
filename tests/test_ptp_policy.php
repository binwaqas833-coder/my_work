<?php
/**
 * test_ptp_policy.php — Hatua ya 5: sera
 * ------------------------------------------------------------------
 * Ruhusa ni msimbo wa USALAMA. Kosa hapa halionekani kama bug -
 * linaonekana kama mtu aliyefanya kitu asichopaswa kufanya, miezi
 * baadaye, kwenye router ya mtu mwingine.
 *
 * Mambo mawili yanayojaribiwa kwa ukali:
 *   1. chaguo-msingi HALIBADILISHI tabia iliyopo (resellers 12 hai)
 *   2. ptp_write INAKATALIWA kwa kila mtu mpaka itolewe kwa uwazi
 *
 *   PTP_TEST_DB=ptp_ipam_test php tests/test_ptp_policy.php
 * ------------------------------------------------------------------
 */

if (!function_exists('thibitisha')) {
    require_once __DIR__ . '/../ptp_router_helper.php';
    $GLOBALS['_pita'] = 0; $GLOBALS['_fail'] = 0;
    function thibitisha(bool $h, string $j): void {
        if ($h) { $GLOBALS['_pita']++; echo "  \033[32m✓\033[0m $j\n"; }
        else    { $GLOBALS['_fail']++; echo "  \033[31m✗\033[0m $j\n"; }
    }
    function kikundi(string $j): void { echo "\n\033[1m$j\033[0m\n"; }
    register_shutdown_function(function () {
        echo "\nJumla: {$GLOBALS['_pita']} zimepita, {$GLOBALS['_fail']} zimefeli\n";
        if ($GLOBALS['_fail'] > 0) exit(1);
    });
}

$DB_NAME = getenv('PTP_TEST_DB') ?: '';
if ($DB_NAME === '') {
    kikundi('Sera DB: yameachwa');
    thibitisha(true, 'PTP_TEST_DB haijawekwa - yameachwa');
    return;
}
if (!str_contains(strtolower($DB_NAME), 'test')) {
    kikundi('Sera DB');
    thibitisha(false, "KATAA: jina la DB \"{$DB_NAME}\" halina \"test\"");
    return;
}

$conn = new mysqli(getenv('PTP_TEST_HOST') ?: '127.0.0.1',
                   getenv('PTP_TEST_USER') ?: 'root',
                   getenv('PTP_TEST_PASS') ?: '', $DB_NAME);
$conn->set_charset('utf8mb4');

foreach ([
 "users (id INT PRIMARY KEY, username VARCHAR(100) NOT NULL)",
 "sites (id INT PRIMARY KEY, user_id INT NOT NULL, jina VARCHAR(160) NOT NULL,
         status VARCHAR(20) NOT NULL DEFAULT 'active',
         created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)",
 "wg_peers (id INT PRIMARY KEY, user_id INT NOT NULL, tunnel_ip VARCHAR(45) NOT NULL,
            public_key VARCHAR(64) NOT NULL DEFAULT '', revoked_at DATETIME NULL)",
 "router_endpoints (id INT PRIMARY KEY, user_id INT NOT NULL, site_id INT NULL,
                    jina VARCHAR(120) NOT NULL, mgmt_ip VARCHAR(45) NULL)",
 "network_nodes (id INT PRIMARY KEY, user_id INT NOT NULL, site_id INT NOT NULL,
                 endpoint_id INT NULL, node_role VARCHAR(10) NOT NULL DEFAULT 'edge',
                 wg_peer_id INT NULL, reached_via_node_id INT NULL,
                 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)",
 "ptp_links (id INT PRIMARY KEY, user_id INT NOT NULL, jina VARCHAR(160) NOT NULL,
             a_node_id INT NOT NULL, a_interface VARCHAR(64) NULL,
             b_node_id INT NOT NULL, b_interface VARCHAR(64) NULL,
             link_type VARCHAR(12) NOT NULL DEFAULT 'wireless',
             expected_mbps INT NULL, status VARCHAR(12) NOT NULL DEFAULT 'up')",
 "ip_pools (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL,
            jina VARCHAR(120) NOT NULL, cidr VARCHAR(45) NOT NULL,
            purpose VARCHAR(20) NOT NULL, UNIQUE KEY uq_pool_cidr (cidr))",
 "ip_allocations (id INT AUTO_INCREMENT PRIMARY KEY, pool_id INT NOT NULL,
                  user_id INT NOT NULL, cidr VARCHAR(45) NOT NULL,
                  assigned_type VARCHAR(12) NOT NULL, assigned_id INT NOT NULL,
                  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  released_at DATETIME NULL, UNIQUE KEY uq_alloc_cidr (cidr))",
 "transit_networks (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
                    link_id INT NOT NULL, cidr VARCHAR(45) NOT NULL,
                    a_address VARCHAR(45) NOT NULL, b_address VARCHAR(45) NOT NULL,
                    UNIQUE KEY uq_transit_link (link_id), UNIQUE KEY uq_transit_cidr (cidr))",
 "network_events (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
                  link_id INT NULL, node_id INT NULL, severity VARCHAR(10) NOT NULL,
                  kind VARCHAR(40) NOT NULL, detail TEXT NOT NULL,
                  occurred_at DATETIME NOT NULL)",
 "ptp_permissions (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
                   ruhusa VARCHAR(24) NOT NULL, imeruhusiwa TINYINT(1) NOT NULL,
                   imetolewa_na INT NULL, imetolewa_lini DATETIME NOT NULL,
                   maelezo VARCHAR(255) NULL, UNIQUE KEY uq_perm (user_id, ruhusa))",
 "site_queues (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
               node_id INT NOT NULL, download_mbps INT NOT NULL, upload_mbps INT NOT NULL,
               priority TINYINT NOT NULL DEFAULT 8, imewashwa TINYINT(1) NOT NULL DEFAULT 1,
               created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
               UNIQUE KEY uq_queue_node (node_id))",
] as $ddl) { $conn->query("CREATE TABLE IF NOT EXISTS $ddl ENGINE=InnoDB"); }

$r = $conn->query("SHOW COLUMNS FROM router_endpoints LIKE 'routeros_version'");
if ($r->num_rows === 0)
    $conn->query("ALTER TABLE router_endpoints ADD COLUMN routeros_version VARCHAR(32) NULL");
$r = $conn->query("SHOW COLUMNS FROM ptp_links LIKE 'expected_mbps'");
if ($r->num_rows === 0) $conn->query("ALTER TABLE ptp_links ADD COLUMN expected_mbps INT NULL");

foreach (['ip_allocations','transit_networks','network_events','site_queues',
          'ptp_permissions','ptp_links','network_nodes','router_endpoints',
          'wg_peers','sites','users','ip_pools'] as $t) $conn->query("DELETE FROM `$t`");

$conn->query("INSERT INTO users (id,username) VALUES (5,'reseller'), (6,'mwingine'), (9,'admin')");

kikundi('Sera: chaguo-msingi HALIBADILISHI tabia iliyopo');

/* Resellers 12 wanatumia PtP leo bila ukaguzi wa role wowote.
 * Hatua hii isiwafunge nje. */
thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_view')   === true, 'kuona kunaruhusiwa kwa chaguo-msingi');
thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_edit')   === true, 'kuhariri kunaruhusiwa kwa chaguo-msingi');
thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_ipam')   === true, 'IPAM inaruhusiwa kwa chaguo-msingi');
thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_backup') === true, 'backup inaruhusiwa kwa chaguo-msingi');

kikundi('Sera: ptp_write INAKATALIWA kwa kila mtu');

thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_write') === false,
    'kuandika KUMEKATALIWA kwa reseller kwa chaguo-msingi');
thibitisha(ptpAnaRuhusa($conn, 9, 'ptp_write') === false,
    'kuandika kumekataliwa hata kwa admin kwa chaguo-msingi');
thibitisha(ptpAnaRuhusa($conn, 123456, 'ptp_write') === false,
    'mtumiaji asiyejulikana hawezi kuandika');

kikundi('Sera: ruhusa isiyojulikana INAKATALIWA');

thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_chochote') === false,
    'ruhusa isiyojulikana inakataliwa (kosa la kuandika halifungui mlango)');
thibitisha(ptpAnaRuhusa($conn, 5, '') === false, 'ruhusa tupu inakataliwa');
thibitisha(ptpAnaRuhusa($conn, 5, 'PTP_WRITE') === false,
    'herufi kubwa si ruhusa ileile (hakuna ulinganishi legelege)');
thibitisha(ptpWekaRuhusa($conn, 9, 5, 'ptp_bandia', true) === false,
    'haiwezekani kuweka ruhusa isiyojulikana');

kikundi('Sera: kutoa na kuondoa');

thibitisha(ptpWekaRuhusa($conn, 9, 5, 'ptp_write', true, 'pilot ya Kinyasini') === true,
    'admin anaweza kutoa ptp_write');
thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_write') === true, 'sasa reseller anaweza kuandika');
thibitisha(ptpAnaRuhusa($conn, 6, 'ptp_write') === false,
    'reseller MWINGINE bado amekataliwa (ruhusa si ya jumla)');

thibitisha(ptpWekaRuhusa($conn, 9, 5, 'ptp_write', false, 'pilot imeisha') === true,
    'admin anaweza kuondoa');
thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_write') === false, 'imeondolewa kweli');

$idadi = (int)$conn->query("SELECT COUNT(*) c FROM ptp_permissions
                             WHERE user_id=5 AND ruhusa='ptp_write'")->fetch_assoc()['c'];
thibitisha($idadi === 1, 'kutoa na kuondoa kunatumia safu MOJA (hakuna nakala)');

// Kukataa kwa uwazi kunashinda chaguo-msingi cha "ruhusu"
thibitisha(ptpWekaRuhusa($conn, 9, 6, 'ptp_edit', false, 'amesimamishwa') === true,
    'admin anaweza kukataa kuhariri');
thibitisha(ptpAnaRuhusa($conn, 6, 'ptp_edit') === false,
    'kukataa kwa uwazi kunashinda chaguo-msingi');
thibitisha(ptpAnaRuhusa($conn, 5, 'ptp_edit') === true,
    'kukataliwa kwa mmoja hakumgusi mwingine');

kikundi('Sera: kumbukumbu ya ruhusa');

$ev = $conn->query("SELECT kind, severity, detail FROM network_events
                     WHERE kind='ruhusa' ORDER BY id")->fetch_all(MYSQLI_ASSOC);
// Matatu pekee: jaribio la 'ptp_bandia' lilikataliwa kabla ya kuandika,
// na ruhusa iliyokataliwa HAIPASWI kuacha alama kama imetokea.
thibitisha(count($ev) === 3, 'maamuzi 3 yaliyofanikiwa yameandikwa, yakapatikana ' . count($ev));
$bandia = $conn->query("SELECT COUNT(*) c FROM network_events
                         WHERE detail LIKE '%bandia%'")->fetch_assoc()['c'];
thibitisha((int)$bandia === 0, 'ruhusa isiyojulikana haiachi kumbukumbu ya uongo');
$kali = array_filter($ev, fn($e) => $e['severity'] === 'warning');
thibitisha(count($kali) === 2, 'maamuzi ya ptp_write yameandikwa kama "warning"');
thibitisha(str_contains($ev[0]['detail'], 'pilot ya Kinyasini'),
    'sababu imehifadhiwa kwa ukaguzi wa baadaye');

$zote = ptpRuhusaZote($conn, 5);
thibitisha(count($zote) === 5, 'ruhusa zote 5 zimeorodheshwa');
thibitisha($zote['ptp_view']['chanzo'] === 'chaguo-msingi', 'kuona kunatoka chaguo-msingi');
thibitisha($zote['ptp_write']['chanzo'] !== 'chaguo-msingi', 'kuandika kumewekwa kwa uwazi');

kikundi('Sera: queue za bandwidth');

$conn->query("INSERT INTO sites (id,user_id,jina) VALUES
    (1,5,'HUB'), (2,5,'A'), (3,5,'B'), (4,5,'C')");
$conn->query("INSERT INTO wg_peers (id,user_id,tunnel_ip) VALUES (1,5,'10.60.0.5')");
$conn->query("INSERT INTO network_nodes (id,user_id,site_id,node_role,wg_peer_id,reached_via_node_id) VALUES
    (1,5,1,'hub',1,NULL), (2,5,2,'relay',NULL,1), (3,5,3,'edge',NULL,2), (4,5,4,'edge',NULL,2)");
$conn->query("INSERT INTO ptp_links (id,user_id,jina,a_node_id,b_node_id,expected_mbps) VALUES
    (1,5,'HUB-A',1,2,100), (2,5,'A-B',2,3,50), (3,5,'A-C',2,4,50)");
$conn->query("INSERT INTO ip_pools (id,user_id,jina,cidr,purpose) VALUES
    (1,NULL,'Customer','10.128.0.0/9','customer'), (2,NULL,'Down','10.64.0.0/12','node_mgmt')");
$conn->query("INSERT INTO ip_allocations (pool_id,user_id,cidr,assigned_type,assigned_id) VALUES
    (1,5,'10.128.192.0/24','site_lan',1), (1,5,'10.128.193.0/24','site_lan',2),
    (1,5,'10.128.194.0/24','site_lan',3), (1,5,'10.128.195.0/24','site_lan',4)");
$conn->query("INSERT INTO transit_networks (user_id,link_id,cidr,a_address,b_address) VALUES
    (5,1,'10.64.1.0/30','10.64.1.1/30','10.64.1.2/30'),
    (5,2,'10.64.1.4/30','10.64.1.5/30','10.64.1.6/30'),
    (5,3,'10.64.1.8/30','10.64.1.9/30','10.64.1.10/30')");

$r = ptpSetQueue($conn, 5, 2, 40, 20, 8, true);
thibitisha($r['ok'] === true, 'queue ya A imehifadhiwa');
thibitisha(ptpSetQueue($conn, 5, 3, 40, 20, 8, true)['ok'], 'queue ya B imehifadhiwa');
thibitisha(ptpSetQueue($conn, 5, 4, 40, 20, 8, true)['ok'], 'queue ya C imehifadhiwa');

thibitisha(ptpSetQueue($conn, 5, 2, 0, 20, 8, true)['ok'] === false, 'kasi 0 inakataliwa');
thibitisha(ptpSetQueue($conn, 5, 2, 10, 20, 9, true)['ok'] === false, 'priority 9 inakataliwa');
thibitisha(ptpSetQueue($conn, 5, 2, 10, 20, 0, true)['ok'] === false, 'priority 0 inakataliwa');
thibitisha(ptpSetQueue($conn, 6, 2, 10, 20, 8, true)['ok'] === false,
    'reseller mwingine hawezi kuweka queue kwenye node yako');

$q = ptpGetQueues(5, $conn);
thibitisha(count($q) === 3, 'queue 3 zimehifadhiwa');
thibitisha(count(ptpGetQueues(6, $conn)) === 0, 'reseller mwingine haoni queue zako');

thibitisha(ptpSetQueue($conn, 5, 2, 60, 30, 4, true)['ok'], 'queue inaweza kubadilishwa');
thibitisha(count(ptpGetQueues(5, $conn)) === 3, 'kubadilisha hakuongezi safu mpya');

kikundi('Sera: ukaguzi wa KUZIDISHA');

/* HUB ──100── A ──50── B
 *              └──50── C
 * A=60, B=40, C=40  ->  nyuma ya HUB-A: 140 kwenye 100 = 1.4x
 *                       nyuma ya A-B:    40 kwenye  50 = 0.8x
 */
$ov = ptpOversubscription(5, $conn);
thibitisha(count($ov) === 3, 'link 3 zimeripotiwa, zikapatikana ' . count($ov));

$kwa_link = [];
foreach ($ov as $o) $kwa_link[$o['link']] = $o;

thibitisha(isset($kwa_link['HUB-A']), 'HUB-A imo kwenye ripoti');
thibitisha(($kwa_link['HUB-A']['imeuzwa'] ?? 0) === 140,
    'HUB-A: 140 Mbps zimeuzwa nyuma yake (60+40+40), ikapata '
    . ($kwa_link['HUB-A']['imeuzwa'] ?? 'hakuna'));
thibitisha(($kwa_link['HUB-A']['uwiano'] ?? 0) === 1.4, 'HUB-A: uwiano 1.4x');
thibitisha(($kwa_link['HUB-A']['site'] ?? 0) === 3, 'HUB-A: site 3 nyuma yake');
thibitisha(($kwa_link['A-B']['uwiano'] ?? 0) === 0.8, 'A-B: uwiano 0.8x (haijazidi)');
thibitisha($ov[0]['link'] === 'HUB-A', 'mbaya zaidi iko juu ya orodha');

// Queue iliyozimwa haipaswi kuhesabiwa
ptpSetQueue($conn, 5, 3, 40, 20, 8, false);
$ov2 = ptpOversubscription(5, $conn);
$kwa_link2 = []; foreach ($ov2 as $o) $kwa_link2[$o['link']] = $o;
thibitisha(($kwa_link2['HUB-A']['imeuzwa'] ?? 0) === 100,
    'queue iliyozimwa haihesabiwi (140 -> 100)');
thibitisha(!isset($kwa_link2['A-B']),
    'link isiyo na queue hai nyuma yake haiorodheshwi');
ptpSetQueue($conn, 5, 3, 40, 20, 8, true);

// Link bila uwezo uliojulikana
$conn->query("UPDATE ptp_links SET expected_mbps=NULL WHERE id=1");
$ov3 = ptpOversubscription(5, $conn);
$majina = array_column($ov3, 'link');
thibitisha(!in_array('HUB-A', $majina, true),
    'link isiyo na expected_mbps inarukwa (haikisii uwezo)');
$conn->query("UPDATE ptp_links SET expected_mbps=100 WHERE id=1");

kikundi('Sera: amri za queue');

$qa = null; foreach (ptpGetQueues(5, $conn) as $x) if ((int)$x['node_id'] === 2) $qa = $x;
$c = ptpGenerateQueueConfig($qa, '10.128.193.0/24');
thibitisha(count($c['amri']) === 1, 'amri moja ya queue');
thibitisha(str_contains($c['amri'][0], 'target=10.128.193.0/24'), 'target ni LAN ya site');
thibitisha(str_contains($c['amri'][0], 'max-limit=30M/60M'),
    'max-limit ni upload/download (30M/60M)');
thibitisha(str_contains($c['amri'][0], 'comment="' . PTP_CONFIG_TAG . '"'),
    'queue ina alama ya tech5g');
thibitisha(str_contains($c['rudisha'][0], 'comment="' . PTP_CONFIG_TAG . '"'),
    'kurudisha kunatafuta kwa comment (hakufuti queue ya mtu)');
thibitisha(!str_contains($c['rudisha'][0], '[find]'), 'hakuna [find] isiyo na kichujio');

// Majina ya queue LAZIMA yawe ya kipekee hata site zikiwa na majina
// yanayoteremka kuwa slug ileile - vinginevyo kurudisha kwa moja
// kungefuta queue ya nyingine.
$x1 = ['site_jina'=>'Site A!', 'node_id'=>2, 'download_mbps'=>10,
       'upload_mbps'=>5, 'priority'=>8, 'imewashwa'=>1];
$x2 = ['site_jina'=>'Site A?', 'node_id'=>3, 'download_mbps'=>10,
       'upload_mbps'=>5, 'priority'=>8, 'imewashwa'=>1];
$n1 = ptpGenerateQueueConfig($x1, '10.128.1.0/24')['amri'][0];
$n2 = ptpGenerateQueueConfig($x2, '10.128.2.0/24')['amri'][0];
preg_match('/name="([^"]+)"/', $n1, $m1);
preg_match('/name="([^"]+)"/', $n2, $m2);
thibitisha($m1[1] !== $m2[1],
    'site zenye slug ileile zinapata majina TOFAUTI (' . $m1[1] . ' vs ' . $m2[1] . ')');
thibitisha(str_ends_with($m1[1], '-2') && str_ends_with($m2[1], '-3'),
    'node_id inaongezwa mwishoni kuhakikisha ukipekee');
$tupu = ptpGenerateQueueConfig(['site_jina'=>'!!!', 'node_id'=>7, 'download_mbps'=>10,
    'upload_mbps'=>5, 'priority'=>8, 'imewashwa'=>1], '10.128.3.0/24')['amri'][0];
thibitisha(str_contains($tupu, 'name="tech5g-7"'),
    'jina lenye alama pekee bado linatoa jina halali');

$c2 = ptpGenerateQueueConfig($qa, null);
thibitisha(count($c2['amri']) === 0 && count($c2['onyo']) === 1,
    'bila LAN hakuna amri, kuna onyo');

$qz = $qa; $qz['imewashwa'] = 0;
thibitisha(count(ptpGenerateQueueConfig($qz, '10.128.193.0/24')['amri']) === 0,
    'queue iliyozimwa haitoi amri');

kikundi('Sera: kufuta queue');

thibitisha(ptpDeleteQueue($conn, 5, 4) === true, 'queue imefutwa');
thibitisha(ptpDeleteQueue($conn, 5, 4) === false, 'kufuta mara ya pili kunarudisha false');
thibitisha(ptpDeleteQueue($conn, 6, 2) === false, 'reseller mwingine hawezi kufuta queue yako');
thibitisha(count(ptpGetQueues(5, $conn)) === 2, 'queue 2 zimebaki');

kikundi('Sera: HAKUNA andiko bado');

$kodi = '';
foreach (token_get_all(file_get_contents(__DIR__ . '/../ptp_router_helper.php')) as $t) {
    if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $kodi .= is_array($t) ? $t[1] : $t;
}
thibitisha(substr_count($kodi, '->comm(') === 2, '->comm( bado ni mbili tu (kusoma pekee)');
thibitisha(count(array_filter(PTP_READ_ONLY_COMMANDS,
           fn($c) => substr($c, -6) !== '/print')) === 0, 'whitelist bado ni /print pekee');

$conn->close();
