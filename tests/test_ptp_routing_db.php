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
 "ptp_ospf (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, node_id INT NOT NULL,
            imewashwa TINYINT(1) NOT NULL DEFAULT 0, area VARCHAR(15) NOT NULL DEFAULT '0.0.0.0',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ospf_node (node_id))",
 "site_internet (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, node_id INT NOT NULL,
                 gateway VARCHAR(45) NOT NULL, interface VARCHAR(64) NULL,
                 distance TINYINT NOT NULL DEFAULT 20, uchunguzi VARCHAR(45) NULL,
                 imewashwa TINYINT(1) NOT NULL DEFAULT 1,
                 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                 UNIQUE KEY uq_internet_node (node_id))",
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
          'network_nodes','router_endpoints','wg_peers','sites','users','ip_pools',
          'ptp_ospf','site_internet'] as $t) {
    $conn->query("DELETE FROM `$t`");
}
/* Safu ya jaribio ilitengenezwa ikiwa TINYINT yenye alama. RouterOS
 * inakubali 1..255, hivyo lazima iwe unsigned - sawa na migration
 * 2026-12-09_ptp_phase6_distance_unsigned.sql. */
$r = $conn->query("SHOW COLUMNS FROM site_internet LIKE 'distance'");
if ($r && ($row = $r->fetch_assoc()) && !str_contains(strtolower($row['Type']), 'unsigned'))
    $conn->query("ALTER TABLE site_internet
                  MODIFY COLUMN distance TINYINT UNSIGNED NOT NULL DEFAULT 20");

$r = $conn->query("SHOW COLUMNS FROM router_endpoints LIKE 'routeros_version'");
if ($r->num_rows === 0)
    $conn->query("ALTER TABLE router_endpoints ADD COLUMN routeros_version VARCHAR(32) NULL");
$r = $conn->query("SHOW COLUMNS FROM ptp_links LIKE 'ospf_cost'");
if ($r->num_rows === 0) $conn->query("ALTER TABLE ptp_links ADD COLUMN ospf_cost INT NULL");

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



/* =====================================================================
 * HATUA YA 6: USTAHIMILIVU
 * ===================================================================*/

kikundi('Ustahimilivu DB: router-id kutoka mgmt /32');

$m1 = ptpAllocateNodeMgmt($conn, 3, 1);
thibitisha($m1['ok'] === true, 'mgmt /32 imetengwa kwa HUB');
thibitisha(str_ends_with($m1['cidr'], '/32'), 'ni /32, siyo subnet');
$m2 = ptpAllocateNodeMgmt($conn, 3, 2);
thibitisha($m2['cidr'] !== $m1['cidr'], 'node ya pili inapata anwani TOFAUTI');

// router-id mbili zinazofanana huvunja OSPF KIMYAKIMYA - majirani
// hawaunganiki na hakuna kosa linaloeleweka. uq_alloc_cidr ndiyo kinga.
$m1b = ptpAllocateNodeMgmt($conn, 3, 1);
thibitisha($m1b['cidr'] === $m1['cidr'], 'kutenga tena kunarudisha ileile (haivuji)');
$rid = ptpRouterId($conn, 3, 1);
thibitisha($rid === explode('/', $m1['cidr'])[0], 'router-id ni anwani bila /32');
thibitisha(ptpRouterId($conn, 3, 4) === null, 'node isiyo na mgmt haina router-id');

$zote = $conn->query("SELECT cidr FROM ip_allocations WHERE assigned_type='site_mgmt'
                        AND released_at IS NULL")->fetch_all(MYSQLI_ASSOC);
thibitisha(count($zote) === count(array_unique(array_column($zote, 'cidr'))),
    'router-id ZOTE ni za kipekee');

kikundi('Ustahimilivu DB: ptpSetOspf()');

thibitisha(ptpSetOspf($conn, 3, 3, true, '0.0.0.0')['ok'] === true,
    'OSPF imewashwa kwenye node isiyo na mgmt bado');
thibitisha(ptpRouterId($conn, 3, 3) !== null,
    'kuwasha OSPF kulitenga router-id kiotomatiki (OSPF haiwezi kuanza bila)');
thibitisha(ptpSetOspf($conn, 3, 1, true, 'siyo-ip')['ok'] === false,
    'area isiyo ya mtindo wa IP inakataliwa');
thibitisha(ptpSetOspf($conn, 999, 1, true, '0.0.0.0')['ok'] === false,
    'reseller mwingine hawezi kuwasha OSPF kwenye node yako');

$o = ptpGetOspf(3, $conn);
thibitisha(isset($o[3]) && (int)$o[3]['imewashwa'] === 1, 'hali imehifadhiwa');
thibitisha(ptpSetOspf($conn, 3, 3, false, '0.0.0.0')['ok'], 'inaweza kuzimwa');
$o = ptpGetOspf(3, $conn);
thibitisha((int)$o[3]['imewashwa'] === 0, 'kuzima kumehifadhiwa');

$g = ptpBuildGraph(3, $conn);
thibitisha($g['nodes'][1]['router_id'] !== null, 'grafu inabeba router-id');
thibitisha($g['nodes'][3]['ospf'] === false, 'grafu inabeba hali ya OSPF');

kikundi('Ustahimilivu DB: intaneti mbadala - distance');

// Distance ndogo au sawa na ya hub ingefanya site IACHE kutumia hub
// kabisa: trafiki ingetoka kwa ISP wa hapo kimyakimya na bili ya hub
// ingebaki ikilipwa bure.
thibitisha(ptpSetSiteInternet($conn, 3, 3, '192.168.50.1', 'ether1', 1, '8.8.8.8', true)['ok'] === false,
    'distance 1 (sawa na hub) inakataliwa');
thibitisha(ptpSetSiteInternet($conn, 3, 3, '192.168.50.1', 'ether1', 0, null, true)['ok'] === false,
    'distance 0 inakataliwa');
thibitisha(ptpSetSiteInternet($conn, 3, 3, '192.168.50.1', 'ether1', 256, null, true)['ok'] === false,
    'distance 256 inakataliwa');
/* 128..255 ni HALALI kwa RouterOS. Safu ilikuwa TINYINT yenye alama
 * (hadi 127), hivyo thamani hizi zilitupa mysqli_sql_exception badala
 * ya kuhifadhiwa. Majaribio ya awali yalitumia 20 na 256 pekee, hivyo
 * pengo la 128..255 halikujaribiwa KABISA. Migration
 * 2026-12-09_ptp_phase6_distance_unsigned.sql inarekebisha safu. */
foreach ([2, 127, 128, 200, 255] as $d) {
    $jar = ptpSetSiteInternet($conn, 3, 3, '192.168.50.1', null, $d, null, false);
    thibitisha($jar['ok'] === true, "distance $d (halali kwa RouterOS) inahifadhiwa");
}
$conn->query("DELETE FROM site_internet WHERE node_id=3");

thibitisha(ptpSetSiteInternet($conn, 3, 3, '192.168.50.1', 'ether1', 20, '8.8.8.8', true)['ok'] === true,
    'distance 20 inakubaliwa');

thibitisha(ptpSetSiteInternet($conn, 3, 3, 'siyo-ip', null, 20, null, true)['ok'] === false,
    'lango lisilo IP linakataliwa');
thibitisha(ptpSetSiteInternet($conn, 3, 3, '192.168.50.1', null, 20, 'siyo-ip', true)['ok'] === false,
    'IP ya uchunguzi isiyo halali inakataliwa');
thibitisha(ptpSetSiteInternet($conn, 3, 3, '192.168.50.1', 'eth;reset', 20, null, true)['ok'] === false,
    'interface yenye herufi hatari inakataliwa');
thibitisha(ptpSetSiteInternet($conn, 999, 3, '192.168.50.1', null, 20, null, true)['ok'] === false,
    'reseller mwingine hawezi kuweka ISP kwenye node yako');

$si = ptpGetSiteInternet(3, $conn);
thibitisha(isset($si[3]) && $si[3]['gateway'] === '192.168.50.1', 'imehifadhiwa');
thibitisha(count(ptpGetSiteInternet(999, $conn)) === 0, 'haionekani kwa mwingine');

kikundi('Ustahimilivu DB: mpango wa failover');

$f = ptpFailoverPlan(3, $conn);
thibitisha($f['ok'] === true, 'mpango wa failover umefanikiwa');
$kwa_node = [];
foreach ($f['safu'] as $x) $kwa_node[$x['node']['id']] = $x;

thibitisha($kwa_node[1]['hali'] === 'Hub - lango lenyewe', 'HUB imetambuliwa');
thibitisha($kwa_node[1]['hatari'] === false, 'HUB si hatari');

thibitisha($kwa_node[3]['mbadala'] === '192.168.50.1', 'B ina ISP mbadala');
thibitisha($kwa_node[3]['hali'] === 'Inahamia ISP wa hapo', 'B itahamia');
thibitisha($kwa_node[3]['hatari'] === false, 'B si hatari tena');
thibitisha($kwa_node[3]['hub_gw'] !== null, 'B bado ina njia ya hub');

// Hili ndilo jibu muhimu: site zisizo na mbadala wala OSPF ZINAKUFA
thibitisha($kwa_node[2]['hatari'] === true, 'A haina mbadala -> HATARI');
thibitisha($kwa_node[2]['hali'] === 'HAKUNA mbadala - site inakufa',
    'hali inaeleza kwa uwazi');
thibitisha($kwa_node[4]['hatari'] === true, 'C haina mbadala -> HATARI');

$hatarini = array_filter($f['safu'], fn($x) => $x['hatari']);
thibitisha(count($hatarini) === 2, 'site 2 ziko hatarini');

/* OSPF PEKEE HAITOSHI.
 *
 * Node 2 ina njia MOJA tu kwenda hub (link 1). Link ile ikifa, site
 * inakufa - OSPF haina njia nyingine ya kuchagua. Ripoti ya kwanza
 * ilisema "siyo hatari" hapa kwa sababu iliangalia tu kama OSPF
 * imewashwa, na hilo lilikuwa linamdanganya reseller: ungeona kijani
 * kwenye site ambayo kwa kweli inakufa link ikikatika. */
ptpSetOspf($conn, 3, 2, true, '0.0.0.0');
$f2 = ptpFailoverPlan(3, $conn);
$kwa2 = []; foreach ($f2['safu'] as $x) $kwa2[$x['node']['id']] = $x;
thibitisha($kwa2[2]['njia_ya_pili'] === false, 'hakuna njia ya pili kweli');
thibitisha($kwa2[2]['hatari'] === true, 'OSPF bila njia ya pili BADO ni hatari');
thibitisha(str_contains($kwa2[2]['hali'], 'hakuna njia ya pili'),
    'hali inasema wazi kwamba OSPF pekee haitoshi');

/* Sasa njia ya pili HALISI: hub <-> B, ikiunganishwa na B <-> A
 * iliyokuwepo. Link ya hub->A ikifa, A bado inafikika kupitia B. */
$conn->query("INSERT INTO ptp_links (id,user_id,jina,a_node_id,a_interface,b_node_id,b_interface)
              VALUES (5,3,'HUB-B',1,'wlan3',3,'wlan3')");
$conn->query("INSERT INTO transit_networks (user_id,link_id,cidr,a_address,b_address)
              VALUES (3,5,'10.64.1.12/30','10.64.1.13/30','10.64.1.14/30')");
ptpSetOspf($conn, 3, 1, true, '0.0.0.0');
ptpSetOspf($conn, 3, 3, true, '0.0.0.0');
$f3 = ptpFailoverPlan(3, $conn);
$kwa3 = []; foreach ($f3['safu'] as $x) $kwa3[$x['node']['id']] = $x;
thibitisha($f3['ok'] === true, 'mzunguko uliorutiwa HAUZUII mpango');
thibitisha($kwa3[2]['njia_ya_pili'] === true, 'sasa kuna njia ya pili halisi');
thibitisha($kwa3[2]['hatari'] === false, 'njia ya pili + OSPF = salama');
thibitisha($kwa3[2]['hali'] === 'OSPF itahamia njia ya pili',
    'hali haisemi tena "ikiwepo" - inajua');

/* Kuzima OSPF kwenye node ya katikati: njia ipo KIMWILI lakini hakuna
 * kinachoitumia, na mzunguko unarudi kuwa loop ya bridge - kosa kubwa.
 * Hivyo mpango wenyewe unakataa, hausemi "salama". */
ptpSetOspf($conn, 3, 3, false, '0.0.0.0');
$f4 = ptpFailoverPlan(3, $conn);
thibitisha($f4['ok'] === false,
    'mzunguko bila OSPF pande zote ni kosa kubwa, mpango unakataa');
thibitisha($f4['safu'] === [], 'na haurudishi safu za kudanganya');

// Rudisha topolojia kwa majaribio yanayofuata
$conn->query("DELETE FROM transit_networks WHERE link_id=5");
$conn->query("DELETE FROM ptp_links WHERE id=5");
ptpSetOspf($conn, 3, 3, true, '0.0.0.0');
thibitisha(str_contains($kwa2[2]['hali'], 'OSPF'), 'hali inataja OSPF');

$conn->close();
