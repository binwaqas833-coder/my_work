<?php
/**
 * tests/test_ptp_routing_db.php — Hatua ya 4 kwenye DATABASE
 * ------------------------------------------------------------------
 * test_ptp_routing.php inajaribu vipande kwa grafu ya mkono. Hili
 * linaendesha ptpRoutePlan() NZIMA kwenye database: BFS, mti, LAN
 * zilizo nyuma ya kila node, na route zinazotokana.
 *
 * Topology inayojaribiwa:
 *
 *        HUB(1) ──── A(2) ──── B(3)
 *          └──────── C(4)
 *
 * Jaribio muhimu: HUB LAZIMA iwe na route ya LAN ya B ikipitia A -
 * siyo kupitia C, na siyo kukosekana. Hapo ndipo mantiki ya "LAN
 * zilizo nyuma" inaweza kukosea kimyakimya.
 *
 *   PTP_TEST_DB=ptp_ipam_test php tests/test_ptp_routing_db.php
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
    kikundi('Routing DB: majaribio ya database (yameachwa)');
    thibitisha(true, 'PTP_TEST_DB haijawekwa - yameachwa');
    return;
}
if (!str_contains(strtolower($DB_NAME), 'test')) {
    kikundi('Routing DB');
    thibitisha(false, "KATAA: jina la DB \"{$DB_NAME}\" halina \"test\"");
    return;
}

$conn = new mysqli(getenv('PTP_TEST_HOST') ?: '127.0.0.1',
                   getenv('PTP_TEST_USER') ?: 'root',
                   getenv('PTP_TEST_PASS') ?: '', $DB_NAME);
$conn->set_charset('utf8mb4');

// Jedwali (yanaweza kuwa yameundwa na test_ptp_ipam_db.php tayari)
foreach ([
 "users (id INT PRIMARY KEY, username VARCHAR(100) NOT NULL)",
 "sites (id INT PRIMARY KEY, user_id INT NOT NULL, jina VARCHAR(160) NOT NULL,
         eneo VARCHAR(255) NULL, latitudo DECIMAL(10,7) NULL, longitudo DECIMAL(10,7) NULL,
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
             status VARCHAR(12) NOT NULL DEFAULT 'up')",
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
] as $ddl) { $conn->query("CREATE TABLE IF NOT EXISTS $ddl ENGINE=InnoDB"); }

// `a_interface` inaweza kukosekana kama jedwali liliundwa na faili nyingine
foreach (['a_interface' => 'a_node_id', 'b_interface' => 'b_node_id'] as $col => $baada) {
    $r = $conn->query("SHOW COLUMNS FROM ptp_links LIKE '$col'");
    if ($r->num_rows === 0)
        $conn->query("ALTER TABLE ptp_links ADD COLUMN $col VARCHAR(64) NULL AFTER $baada");
}

foreach (['ip_allocations','transit_networks','network_events','ptp_links',
          'network_nodes','router_endpoints','wg_peers','sites','users','ip_pools'] as $t) {
    $conn->query("DELETE FROM `$t`");
}

$conn->query("INSERT INTO users (id,username) VALUES (3,'mtandao')");
$conn->query("INSERT INTO wg_peers (id,user_id,tunnel_ip) VALUES (1,3,'10.60.0.5')");
$conn->query("INSERT INTO sites (id,user_id,jina) VALUES
    (1,3,'HUB'), (2,3,'A'), (3,3,'B'), (4,3,'C')");
$conn->query("INSERT INTO network_nodes (id,user_id,site_id,node_role,wg_peer_id,reached_via_node_id) VALUES
    (1,3,1,'hub',1,NULL), (2,3,2,'relay',NULL,1), (3,3,3,'edge',NULL,2), (4,3,4,'edge',NULL,1)");
$conn->query("INSERT INTO ptp_links (id,user_id,jina,a_node_id,a_interface,b_node_id,b_interface) VALUES
    (1,3,'HUB-A',1,'wlan1',2,'wlan1'),
    (2,3,'A-B',  2,'wlan2',3,'wlan1'),
    (3,3,'HUB-C',1,'wlan2',4,'wlan1')");
$conn->query("INSERT INTO ip_pools (id,user_id,jina,cidr,purpose) VALUES
    (1,NULL,'Customer','10.128.0.0/9','customer'), (2,NULL,'Downstream','10.64.0.0/12','node_mgmt')");
$conn->query("INSERT INTO ip_allocations (pool_id,user_id,cidr,assigned_type,assigned_id) VALUES
    (1,3,'10.128.192.0/24','site_lan',1), (1,3,'10.128.193.0/24','site_lan',2),
    (1,3,'10.128.194.0/24','site_lan',3), (1,3,'10.128.195.0/24','site_lan',4)");
$conn->query("INSERT INTO transit_networks (user_id,link_id,cidr,a_address,b_address) VALUES
    (3,1,'10.64.1.0/30','10.64.1.1/30','10.64.1.2/30'),
    (3,2,'10.64.1.4/30','10.64.1.5/30','10.64.1.6/30'),
    (3,3,'10.64.1.8/30','10.64.1.9/30','10.64.1.10/30')");

kikundi('Routing DB: ptpBuildGraph()');

$g = ptpBuildGraph(3, $conn);
thibitisha(count($g['nodes']) === 4, 'node 4 zimepakiwa');
thibitisha(count($g['links']) === 3, 'link 3 zimepakiwa');
thibitisha($g['nodes'][1]['lan'] === '10.128.192.0/24', 'LAN ya HUB imeunganishwa');
thibitisha($g['nodes'][3]['vlan'] === 102, 'VLAN ya B imehesabiwa (102)');
thibitisha($g['links'][1]['a_addr'] === '10.64.1.1/30', 'transit imeunganishwa na link');
thibitisha($g['links'][2]['a_if'] === 'wlan2', 'interface imepakiwa');
thibitisha(count($g['adj'][1]) === 2, 'HUB ina majirani 2 (A na C)');
thibitisha(count($g['adj'][3]) === 1, 'B ina jirani 1 (A)');

$g_mgeni = ptpBuildGraph(999, $conn);
thibitisha(count($g_mgeni['nodes']) === 0, 'reseller mwingine haoni topology hii');

kikundi('Routing DB: ptpRoutePlan() kwenye mti halisi');

$p = ptpRoutePlan(3, $conn);
thibitisha($p['ok'] === true, 'mpango umefanikiwa');
thibitisha($p['ukaguzi']['ok'] === true, 'ukaguzi umepita');
thibitisha(count($p['mipango']) === 4, 'mipango 4 (node zote)');

/** Tafuta route ya dst fulani kwenye node fulani. */
$route = function (int $node, string $dst) use ($p): ?array {
    foreach ($p['mipango'][$node]['routes'] as $r) if ($r['dst'] === $dst) return $r;
    return null;
};

// ── KIINI: HUB lazima ifikie B kupitia A ──
$r = $route(1, '10.128.194.0/24');
thibitisha($r !== null, 'HUB ina route ya LAN ya B (iliyo nyuma ya A)');
thibitisha($r && $r['gw'] === '10.64.1.2',
    'route ya HUB kwenda B inapitia A (10.64.1.2), ikapata '
    . var_export($r['gw'] ?? null, true));

$r = $route(1, '10.128.195.0/24');
thibitisha($r && $r['gw'] === '10.64.1.10',
    'route ya HUB kwenda C inapitia link ya C (10.64.1.10)');

$r = $route(1, '10.128.193.0/24');
thibitisha($r && $r['gw'] === '10.64.1.2', 'route ya HUB kwenda A ni ya moja kwa moja');

thibitisha($route(1, '0.0.0.0/0') === null,
    'HUB HAINA default route kuelekea chini (ingekuwa mzunguko wa trafiki)');
thibitisha($route(1, '10.128.192.0/24') === null,
    'HUB haina route ya LAN YAKE MWENYEWE');

// ── Relay A ──
$r = $route(2, '0.0.0.0/0');
thibitisha($r && $r['gw'] === '10.64.1.1', 'A ina default kuelekea HUB (10.64.1.1)');
$r = $route(2, '10.128.194.0/24');
thibitisha($r && $r['gw'] === '10.64.1.6', 'A ina route ya B kupitia 10.64.1.6');
thibitisha($route(2, '10.128.195.0/24') === null,
    'A HAINA route ya C - C si nyuma yake (default inatosha)');

// ── Majani ──
$r = $route(3, '0.0.0.0/0');
thibitisha($r && $r['gw'] === '10.64.1.5', 'B ina default kuelekea A');
thibitisha(count($p['mipango'][3]['routes']) === 1, 'B ina route MOJA tu (default)');
$r = $route(4, '0.0.0.0/0');
thibitisha($r && $r['gw'] === '10.64.1.9', 'C ina default kuelekea HUB');

// ── Anwani ──
thibitisha(count($p['mipango'][1]['anwani']) === 2, 'HUB ina anwani 2 (link mbili)');
thibitisha(count($p['mipango'][2]['anwani']) === 2, 'A ina anwani 2 (juu na chini)');
thibitisha(count($p['mipango'][3]['anwani']) === 1, 'B ina anwani 1');

kikundi('Routing DB: config iliyotengenezwa');

$c = ptpGenerateConfig($p['mipango'][2]);
thibitisha(count($c['onyo']) === 0, 'A: hakuna onyo (interface zote zipo)');
thibitisha(count($c['amri']) === 4, 'A: amri 4 (anwani 2 + route 2), ikapata ' . count($c['amri']));
thibitisha(count($c['rudisha']) === 4, 'A: amri 4 za kurudisha');
$zote = implode("\n", $c['amri']);
thibitisha(str_contains($zote, 'address=10.64.1.2/30 interface=wlan1'),
    'anwani ya juu ya A ina interface sahihi');
thibitisha(str_contains($zote, 'address=10.64.1.5/30 interface=wlan2'),
    'anwani ya chini ya A ina interface sahihi');
thibitisha(substr_count($zote, 'comment="' . PTP_CONFIG_TAG . '"') === 4,
    'kila kitu kimewekewa alama ya tech5g');

kikundi('Routing DB: mzunguko unazuia mpango');

$conn->query("INSERT INTO ptp_links (id,user_id,jina,a_node_id,b_node_id) VALUES
    (4,3,'B-C (mzunguko)',3,4)");
$p2 = ptpRoutePlan(3, $conn);
thibitisha($p2['ok'] === false, 'mzunguko umezuia mpango wa route');
thibitisha(count($p2['mipango']) === 0, 'hakuna route iliyotengenezwa kwenye mzunguko');
thibitisha(str_contains($p2['kosa'] ?? '', 'Topology'), 'kosa linaeleza ni topology');
$ana = false;
foreach ($p2['ukaguzi']['matatizo'] as $m) if ($m['aina'] === 'mzunguko') $ana = true;
thibitisha($ana, 'mzunguko umeripotiwa kwa jina');
$conn->query("DELETE FROM ptp_links WHERE id=4");

kikundi('Routing DB: node bila LAN haivunji mpango');

$conn->query("DELETE FROM ip_allocations WHERE assigned_id=3 AND assigned_type='site_lan'");
$p3 = ptpRoutePlan(3, $conn);
thibitisha($p3['ok'] === true, 'LAN inayokosekana hairuhusu mpango kufeli');
thibitisha(count($p3['mipango']) === 4, 'node zote 4 bado zina mpango');
$ina_b = false;
foreach ($p3['mipango'][1]['routes'] as $r) if ($r['dst'] === '10.128.194.0/24') $ina_b = true;
thibitisha(!$ina_b, 'HUB haina tena route ya LAN ya B (imeondolewa)');
$bado = false;
foreach ($p3['mipango'][3]['routes'] as $r) if ($r['dst'] === '0.0.0.0/0') $bado = true;
thibitisha($bado, 'B bado ina default route (bado inafikika)');

$conn->close();
