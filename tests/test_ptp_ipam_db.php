<?php
/**
 * tests/test_ptp_ipam_db.php — IPAM: majaribio ya DATABASE
 * ------------------------------------------------------------------
 * Majaribio ya hesabu (test_ptp_ipam.php) HAYAKUGUNDUA bug halisi
 * iliyokuwepo: ptpLogEvent() ilipitishwa 'info' kwenye nafasi ya
 * $node_id, na PHP ilitupa TypeError. Hesabu zilikuwa sahihi; njia
 * nzima ndiyo iliyokuwa imevunjika. Ilionekana tu baada ya kurender
 * ukurasa halisi.
 *
 * Jaribio hili linaendesha NJIA NZIMA kwenye database ya kweli, ndiyo
 * hakikisho dhidi ya kosa la aina hiyo kurudi.
 *
 * Matumizi:
 *   PTP_TEST_DB=ptp_ipam_test php tests/run.php
 *   (au moja kwa moja: PTP_TEST_DB=ptp_ipam_test php tests/test_ptp_ipam_db.php)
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
    kikundi('IPAM DB: majaribio ya database (yameachwa)');
    thibitisha(true, 'PTP_TEST_DB haijawekwa - majaribio ya database yameachwa');
    return;
}
if (!str_contains(strtolower($DB_NAME), 'test')) {
    kikundi('IPAM DB: majaribio ya database');
    thibitisha(false, "KATAA: jina la DB \"{$DB_NAME}\" halina \"test\"");
    return;
}

$conn = new mysqli(getenv('PTP_TEST_HOST') ?: '127.0.0.1',
                   getenv('PTP_TEST_USER') ?: 'root',
                   getenv('PTP_TEST_PASS') ?: '', $DB_NAME);
$conn->set_charset('utf8mb4');

// ── Jedwali dogo kabisa linalotosha kwa njia hii ──
// FK zimeachwa kwa makusudi: lengo ni njia ya IPAM, siyo uadilifu wa
// schema (huo unajaribiwa na migration yenyewe kwenye MySQL halisi).
foreach ([
 "users (id INT PRIMARY KEY, username VARCHAR(100) NOT NULL)",
 "sites (id INT PRIMARY KEY, user_id INT NOT NULL, jina VARCHAR(160) NOT NULL,
         eneo VARCHAR(255) NULL, latitudo DECIMAL(10,7) NULL, longitudo DECIMAL(10,7) NULL,
         status VARCHAR(20) NOT NULL DEFAULT 'active',
         created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)",
 "wg_peers (id INT PRIMARY KEY, user_id INT NOT NULL, tunnel_ip VARCHAR(45) NOT NULL,
            public_key VARCHAR(64) NOT NULL DEFAULT '', revoked_at DATETIME NULL)",
 "network_nodes (id INT PRIMARY KEY, user_id INT NOT NULL, site_id INT NOT NULL,
                 endpoint_id INT NULL, node_role VARCHAR(10) NOT NULL DEFAULT 'edge',
                 wg_peer_id INT NULL, reached_via_node_id INT NULL,
                 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)",
 "ptp_links (id INT PRIMARY KEY, user_id INT NOT NULL, jina VARCHAR(160) NOT NULL,
             a_node_id INT NOT NULL, b_node_id INT NOT NULL,
             link_type VARCHAR(12) NOT NULL DEFAULT 'wireless',
             status VARCHAR(12) NOT NULL DEFAULT 'planned')",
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
 "config_backups (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
                  endpoint_id INT NOT NULL, taken_at DATETIME NOT NULL,
                  chanzo VARCHAR(12) NOT NULL DEFAULT 'manual',
                  ros_version VARCHAR(32) NULL, identity VARCHAR(120) NULL,
                  mistari INT NOT NULL DEFAULT 0, sha256 CHAR(64) NOT NULL,
                  config_text MEDIUMTEXT NOT NULL)",
 "network_events (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
                  link_id INT NULL, node_id INT NULL, severity VARCHAR(10) NOT NULL,
                  kind VARCHAR(40) NOT NULL, detail TEXT NOT NULL,
                  occurred_at DATETIME NOT NULL)",
] as $ddl) {
    $conn->query("CREATE TABLE IF NOT EXISTS $ddl ENGINE=InnoDB");
}
foreach (['ip_allocations','transit_networks','network_events','ptp_links',
          'network_nodes','wg_peers','sites','users','ip_pools','config_backups'] as $t) {
    $conn->query("DELETE FROM `$t`");
}

// ── Fixtures: hub MBILI za reseller mmoja, kila moja na site zake ──
// Hii ndiyo hali iliyokuwa inashindikana: site za hub tofauti
// zilipewa 192.168.1.0/24 ileile.
$conn->query("INSERT INTO users (id,username) VALUES (7,'reseller')");
$conn->query("INSERT INTO wg_peers (id,user_id,tunnel_ip) VALUES
    (1,7,'10.60.0.5'), (2,7,'10.60.0.9'), (3,7,'10.60.0.40')");
$conn->query("INSERT INTO sites (id,user_id,jina) VALUES
    (1,7,'HUB KASKAZINI'), (2,7,'Kijiji A'), (3,7,'Kijiji B'),
    (4,7,'HUB KUSINI'),    (5,7,'Kijiji C'), (6,7,'Mbali kabisa')");
// Hub 1 (tunnel .5): site 2,3 zinaifikia. Node 3 inapita kwa node 2 (relay).
// Hub 4 (tunnel .9): site 5 inaifikia.
// Node 6: HAKUNA hub yenye tunnel - lazima ikataliwe.
$conn->query("INSERT INTO network_nodes (id,user_id,site_id,node_role,wg_peer_id,reached_via_node_id) VALUES
    (1,7,1,'hub',1,NULL),
    (2,7,2,'relay',NULL,1),
    (3,7,3,'edge',NULL,2),
    (4,7,4,'hub',2,NULL),
    (5,7,5,'edge',NULL,4),
    (6,7,6,'edge',NULL,NULL)");
$conn->query("INSERT INTO ptp_links (id,user_id,jina,a_node_id,b_node_id) VALUES
    (1,7,'HUB->Kijiji A',1,2), (2,7,'Kijiji A->Kijiji B',2,3), (3,7,'HUB KUSINI->Kijiji C',4,5)");
$conn->query("INSERT INTO ip_pools (user_id,jina,cidr,purpose) VALUES
    (NULL,'Customer LANs','10.128.0.0/9','customer'),
    (NULL,'Downstream','10.64.0.0/12','node_mgmt')");

kikundi('IPAM DB: ptpHubOctet() inapanda mnyororo');

thibitisha(ptpHubOctet($conn, 1, 7) === 5,  'hub mwenyewe -> octet yake (5)');
thibitisha(ptpHubOctet($conn, 2, 7) === 5,  'node inayofikiwa moja kwa moja -> 5');
thibitisha(ptpHubOctet($conn, 3, 7) === 5,  'node nyuma ya relay (hatua 2) -> 5');
thibitisha(ptpHubOctet($conn, 4, 7) === 9,  'hub ya pili -> octet yake (9)');
thibitisha(ptpHubOctet($conn, 5, 7) === 9,  'node ya hub ya pili -> 9');
thibitisha(ptpHubOctet($conn, 6, 7) === null, 'node bila hub -> null');
thibitisha(ptpHubOctet($conn, 1, 999) === null, 'user mwingine haoni node hii');

// Mzunguko HAUPASWI kuzungusha milele
$conn->query("UPDATE network_nodes SET reached_via_node_id=3 WHERE id=2");
$t0 = microtime(true);
$mzunguko = ptpHubOctet($conn, 3, 7);
$muda = microtime(true) - $t0;
thibitisha($mzunguko === null && $muda < 2.0,
    'mnyororo wa mzunguko unakatwa (hakuna loop isiyoisha)');
$conn->query("UPDATE network_nodes SET reached_via_node_id=1 WHERE id=2");

kikundi('IPAM DB: kutenga LAN - NJIA NZIMA (hapa bug ilikuwa)');

// Hili ndilo jaribio lililopaswa kuwepo: linaita function nzima, ikiwa
// ni pamoja na ptpLogEvent(). TypeError ingeonekana HAPA.
$r1 = ptpAllocateSiteLan($conn, 7, 1);
thibitisha($r1['ok'] === true, 'kutenga LAN ya node 1 inafanikiwa');
thibitisha($r1['cidr'] === '10.128.192.0/24',
    'node 1 (hub octet 5) -> 10.128.192.0/24, ikapata ' . var_export($r1['cidr'], true));

$r2 = ptpAllocateSiteLan($conn, 7, 2);
$r3 = ptpAllocateSiteLan($conn, 7, 3);
thibitisha($r2['ok'] && $r3['ok'], 'kutenga LAN za node 2 na 3 zinafanikiwa');
thibitisha($r2['cidr'] === '10.128.193.0/24' && $r3['cidr'] === '10.128.194.0/24',
    'slot zinapanda moja baada ya nyingine (.193, .194)');

// ── KIINI CHA TATIZO LILIYOKUWA ──
$r5 = ptpAllocateSiteLan($conn, 7, 5);
thibitisha($r5['ok'] === true, 'kutenga LAN ya hub ya PILI inafanikiwa');
$zote = [$r1['cidr'], $r2['cidr'], $r3['cidr'], $r5['cidr']];
thibitisha(count(array_unique($zote)) === 4,
    'site NNE za hub MBILI zina subnet NNE tofauti (tatizo la 192.168.1.0 limekwisha)');
thibitisha($r5['cidr'] === '10.129.192.0/24',
    'site ya hub ya pili -> 10.129.192.0/24, ikapata ' . var_export($r5['cidr'], true));
// Hili ni sharti HALISI: /18 za hub mbili hazipaswi kuingiliana hata
// kidogo. Kuandika cidr kwa mkono hapa kungeficha kosa la hesabu.
$b5 = ip2long(explode('/', ptpCustomerBlock(5))[0]);
$b9 = ip2long(explode('/', ptpCustomerBlock(9))[0]);
$ukubwa_18 = 1 << (32 - 18);
thibitisha($b9 >= $b5 + $ukubwa_18 || $b5 >= $b9 + $ukubwa_18,
    '/18 za hub 5 na hub 9 HAZIINGILIANI hata anwani moja');
$n5 = ip2long(explode('/', $r5['cidr'])[0]);
thibitisha($n5 >= $b9 && $n5 < $b9 + $ukubwa_18,
    'LAN ya site ya hub 9 iko ndani ya /18 ya hub 9, siyo ya hub 5');

$r6 = ptpAllocateSiteLan($conn, 7, 6);
thibitisha($r6['ok'] === false && $r6['cidr'] === null,
    'node bila hub inakataliwa (haipewi anwani ya bahati nasibu)');
thibitisha(str_contains($r6['kosa'] ?? '', 'hub'),
    'kosa linaeleza ni hub inayokosekana');

$r_mgeni = ptpAllocateSiteLan($conn, 999, 1);
thibitisha($r_mgeni['ok'] === false, 'reseller mwingine hawezi kutenga kwa node hii');

kikundi('IPAM DB: matukio yameandikwa (ndiyo bug ilivyojificha)');

$ev = $conn->query("SELECT kind, node_id, link_id, severity FROM network_events
                     WHERE kind='ipam_alloc' ORDER BY id")->fetch_all(MYSQLI_ASSOC);
thibitisha(count($ev) === 4, 'matukio 4 ya ipam_alloc yameandikwa, yakapatikana ' . count($ev));
thibitisha(!empty($ev) && (int)$ev[0]['node_id'] === 1,
    'node_id imeandikwa kwenye nafasi SAHIHI (siyo severity)');
thibitisha(!empty($ev) && $ev[0]['severity'] === 'info', 'severity ni "info"');
thibitisha(!empty($ev) && $ev[0]['link_id'] === null, 'link_id ni null kwa LAN ya site');

kikundi('IPAM DB: transit /30');

$t1 = ptpAllocateTransit($conn, 7, 1);
thibitisha($t1['ok'] === true, 'kutenga transit ya link 1 inafanikiwa');
thibitisha($t1['cidr'] === '10.64.13.0/30',
    'link 1 (hub octet 5) -> 10.64.13.0/30, ikapata ' . var_export($t1['cidr'], true));

$t2 = ptpAllocateTransit($conn, 7, 2);
thibitisha($t2['ok'] && $t2['cidr'] === '10.64.13.4/30', 'link 2 -> /30 inayofuata');

$tn = $conn->query("SELECT link_id,cidr,a_address,b_address FROM transit_networks ORDER BY link_id")
           ->fetch_all(MYSQLI_ASSOC);
thibitisha(count($tn) === 2, 'transit_networks ina safu 2');
thibitisha($tn[0]['a_address'] === '10.64.13.1/30' && $tn[0]['b_address'] === '10.64.13.2/30',
    'anwani za pande mbili ni .1 na .2');

$ev2 = $conn->query("SELECT node_id, link_id FROM network_events
                      WHERE kind='ipam_alloc' AND link_id IS NOT NULL")->fetch_all(MYSQLI_ASSOC);
thibitisha(count($ev2) === 2 && (int)$ev2[0]['link_id'] === 1,
    'tukio la transit linaandika link_id, siyo node_id');

kikundi('IPAM DB: kutenga mara mbili HAKUVUJISHI anwani');

/* Bug halisi iliyogunduliwa 2026-12-08: kubonyeza "Tenga" mara mbili
 * kulitenga /30 NYINGINE kwa link ileile. transit_networks (yenye
 * UNIQUE link_id) iliyoelekeza kwenye mpya, na ya kwanza ikabaki
 * imehifadhiwa MILELE bila kitu kinachoirejelea. Kwa /30 64 pekee kwa
 * hub, mibonyezo michache ingemaliza nafasi. */
$kabla = (int)$conn->query("SELECT COUNT(*) c FROM ip_allocations
                             WHERE released_at IS NULL")->fetch_assoc()['c'];

$tena_lan = ptpAllocateSiteLan($conn, 7, 1);
thibitisha($tena_lan['ok'] === true, 'kutenga LAN mara ya pili kunafanikiwa');
thibitisha($tena_lan['cidr'] === $r1['cidr'],
    'kunarudisha LAN ILEILE (' . $r1['cidr'] . '), siyo mpya');
thibitisha(($tena_lan['ilikuwepo'] ?? false) === true, 'inaeleza kuwa ilikuwepo');

$tena_tr = ptpAllocateTransit($conn, 7, 1);
thibitisha($tena_tr['ok'] === true, 'kutenga transit mara ya pili kunafanikiwa');
thibitisha($tena_tr['cidr'] === $t1['cidr'],
    'kunarudisha /30 ILEILE (' . $t1['cidr'] . '), siyo mpya');

$baada = (int)$conn->query("SELECT COUNT(*) c FROM ip_allocations
                             WHERE released_at IS NULL")->fetch_assoc()['c'];
thibitisha($kabla === $baada,
    "idadi ya anwani HAIJABADILIKA ($kabla -> $baada) - hakuna uvujaji");

$mara2 = $conn->query("SELECT assigned_type, assigned_id, COUNT(*) c
                         FROM ip_allocations WHERE released_at IS NULL
                        GROUP BY assigned_type, assigned_id HAVING c > 1")
              ->fetch_all(MYSQLI_ASSOC);
thibitisha(count($mara2) === 0,
    'hakuna lengo lenye anwani MBILI zinazotumika kwa wakati mmoja');

$tn_idadi = (int)$conn->query("SELECT COUNT(*) c FROM transit_networks")->fetch_assoc()['c'];
thibitisha($tn_idadi === 2, 'transit_networks bado ina safu 2');

kikundi('IPAM DB: kuachia na kutumia tena');

$aid = (int)$conn->query("SELECT id FROM ip_allocations WHERE cidr='10.128.193.0/24'")
                 ->fetch_assoc()['id'];
thibitisha(ptpReleaseAllocation($conn, 7, $aid) === true, 'kuachia LAN inafanikiwa');
thibitisha(ptpReleaseAllocation($conn, 7, $aid) === false,
    'kuachia mara ya pili inakataliwa (haijirudii)');
thibitisha(ptpReleaseAllocation($conn, 999, 1) === false,
    'reseller mwingine hawezi kuachia anwani yako');

// Iliyoachiwa LAZIMA itumike tena - unique key inajumuisha safu zilizoachwa,
// hivyo INSERT mpya ingefeli kwa 1062. ptpTengaCidr() inaitumia kwa UPDATE.
$tena = ptpAllocateSiteLan($conn, 7, 2);
thibitisha($tena['ok'] === true && $tena['cidr'] === '10.128.193.0/24',
    'anwani iliyoachiwa inatumika TENA (siyo kuruka hadi .195)');
$idadi = (int)$conn->query("SELECT COUNT(*) c FROM ip_allocations WHERE cidr='10.128.193.0/24'")
                   ->fetch_assoc()['c'];
thibitisha($idadi === 1, 'hakuna safu mbili za cidr ileile (unique key inashikilia)');

kikundi('IPAM DB: hakuna anwani inayojirudia KAMWE');

$dup = $conn->query("SELECT cidr, COUNT(*) c FROM ip_allocations
                      WHERE released_at IS NULL GROUP BY cidr HAVING c > 1")
            ->fetch_all(MYSQLI_ASSOC);
thibitisha(count($dup) === 0, 'hakuna cidr inayotumika mara mbili kwa wakati mmoja');

$zilizotengwa = $conn->query("SELECT cidr FROM ip_allocations WHERE released_at IS NULL
                               AND assigned_type='site_lan'")->fetch_all(MYSQLI_ASSOC);
$nje = 0;
foreach ($zilizotengwa as $z) {
    $n = ip2long(explode('/', $z['cidr'])[0]);
    if ($n < ip2long('10.128.0.0') || $n > ip2long('10.255.255.255')) $nje++;
}
thibitisha($nje === 0, 'LAN zote ziko ndani ya 10.128.0.0/9 (hazigusi WireGuard)');

$transit = $conn->query("SELECT cidr FROM ip_allocations WHERE released_at IS NULL
                          AND assigned_type='link'")->fetch_all(MYSQLI_ASSOC);
$nje2 = 0;
foreach ($transit as $z) {
    $n = ip2long(explode('/', $z['cidr'])[0]);
    if ($n < ip2long('10.64.0.0') || $n > ip2long('10.79.255.255')) $nje2++;
}
thibitisha($nje2 === 0, 'transit zote ziko ndani ya 10.64.0.0/12 (ziko kwenye AllowedIPs)');


/* =====================================================================
 * HATUA YA 3 (c): LANGO LA KUANDIKA
 * ===================================================================*/

kikundi('Lango: ptpWriteAllowed() inakataa backup iliyopitwa na wakati');

/* Stub inayojibu KWA SEHEMU, kama router halisi. Stub ya zamani
 * ilirudisha jibu moja kwa kila amri, ambayo ilikuwa sawa wakati
 * lango lilipotumia /export - lakini /export HAIFANYI KAZI kupitia
 * API (imethibitishwa kwenye RouterOS 7.23.2), hivyo lango sasa
 * linalinganisha snapshot za /print. */
class ApiYaKuigizaDb {
    public bool $connected = true;
    private $sehemu;
    public function __construct($sehemu) { $this->sehemu = $sehemu; }
    public function comm(string $amri, array $args = []) {
        if (!is_array($this->sehemu)) return $this->sehemu;
        return $this->sehemu[$amri] ?? [];
    }
    public function disconnect(): void { $this->connected = false; }
}

$sehemu_asili = [
    '/system/identity/print' => [['name' => 'HUB-1']],
    '/ip/address/print'      => [['.id' => '*1', 'address' => '10.64.1.1/30', 'interface' => 'wlan1'],
                                 ['.id' => '*2', 'address' => '10.128.1.1/24', 'interface' => 'bridge']],
    '/ip/route/print'        => [['.id' => '*A', 'dst-address' => '0.0.0.0/0', 'gateway' => '10.64.1.2']],
    '/interface/print'       => [['.id' => '*1', 'name' => 'wlan1', 'type' => 'wlan',
                                  'rx-byte' => '12345', 'fp-tx-byte' => '99']],
];
// Mabadiliko HALISI ya config: anwani imebadilika.
$sehemu_mpya = $sehemu_asili;
$sehemu_mpya['/ip/address/print'][0]['address'] = '10.64.9.9/30';
// Kaunta PEKEE zimebadilika - hii SIYO mabadiliko ya config.
$sehemu_kaunta = $sehemu_asili;
$sehemu_kaunta['/interface/print'][0]['rx-byte']    = '99999999';
$sehemu_kaunta['/interface/print'][0]['fp-tx-byte'] = '88888888';

$api_asili  = new ApiYaKuigizaDb($sehemu_asili);
$api_mpya   = new ApiYaKuigizaDb($sehemu_mpya);
$api_kaunta = new ApiYaKuigizaDb($sehemu_kaunta);

// Bado hakuna backup kabisa
$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, $api_asili) === false,
    'bila backup yoyote -> andiko limekataliwa');
thibitisha(str_contains($kosa ?? '', 'backup'), 'kosa linataja backup');

// Weka backup inayolingana na snapshot ya sasa
$txt     = ptpConfigSnapshot($api_asili);
thibitisha(is_string($txt) && $txt !== '', 'snapshot imetengenezwa kutoka stub');
$sha     = hash('sha256', $txt);
$mistari = substr_count($txt, "\n") + 1;
$st = $conn->prepare("INSERT INTO config_backups
    (user_id, endpoint_id, taken_at, chanzo, mistari, sha256, config_text)
    VALUES (7, 1, NOW(), 'manual', ?, ?, ?)");
$st->bind_param('iss', $mistari, $sha, $txt);
$st->execute(); $st->close();

$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, $api_asili) === true,
    'backup inayolingana na router -> andiko limeruhusiwa');
thibitisha($kosa === null, 'hakuna kosa linapokuwa sawa');

/* KIINI CHA HATUA YA 7: kaunta za trafiki zinabadilika kila sekunde.
 * Zikihesabiwa kama mabadiliko ya config, lango lingefungwa MILELE
 * kwenye router yoyote inayopitisha trafiki - yaani kila router. */
$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, $api_kaunta) === true,
    'kaunta za trafiki pekee zikibadilika -> lango BADO LIKO WAZI');
thibitisha($kosa === null, 'na hakuna kosa');

// ── Config imebadilika KWELI tangu backup ──
$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, $api_mpya) === false,
    'router imebadilika tangu backup -> andiko LIMEKATALIWA');
thibitisha(str_contains($kosa ?? '', 'IMEBADILIKA'),
    'kosa linaeleza config imebadilika, siyo "hakuna backup"');
thibitisha(str_contains($kosa ?? '', 'backup mpya'),
    'kosa linamwambia mtumiaji afanye nini');

// Bila muunganisho hakuna njia ya kujua - lazima ikatae
$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, null) === false,
    'bila muunganisho wa router -> andiko limekataliwa (haikisii)');

$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, new ApiYaKuigizaDb(null)) === false,
    'router isiyotoa snapshot -> andiko limekataliwa');

$kosa = null;
thibitisha(ptpWriteAllowed($conn, 999, 1, $kosa, $api_asili) === false,
    'reseller mwingine hawezi kupita kwenye lango la router hii');

/* ── KINGA DHIDI YA LANGO LILILOFUNGWA MILELE ──
 * RouterOS inaandika muda mpya kwenye KILA /export. Lango likilinganisha
 * sha256 ya maandishi ghafi, halitawahi kufunguka - hata sekunde moja
 * baada ya backup. Jaribio hili ndilo lililogundua hilo.
 */
kikundi('Lango: muda wa export HAUPASWI kufunga lango');

$cfg_muda = str_replace('10:40:02', '22:15:01', $cfg_asili);
thibitisha(hash('sha256', trim($cfg_muda)) !== $sha,
    'sha ghafi INABADILIKA na muda (ndiyo mtego)');
thibitisha(ptpConfigDiff(trim($cfg_asili), trim($cfg_muda))['imebadilika'] === false,
    'ptpConfigDiff() inaona hakuna mabadiliko ya kweli');

/* Mtego uleule, umbo jipya. Lango halitumii tena /export (RouterOS
 * hairudishi kupitia API), hivyo "muda unaobadilika" sasa ni "kaunta
 * zinazobadilika". Mtihani ni ULEULE: kitu kinachobadilika chenyewe
 * hakipaswi kufunga lango, lakini mabadiliko ya kweli yaliyofichwa
 * nyuma yake lazima bado yakamatwe. */
kikundi('Lango: kaunta HAZIPASWI kufunga lango, lakini config ipo');

$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, $api_kaunta) === true,
    'kaunta pekee -> lango BADO LIKO WAZI (siyo kufungwa milele)');

// Mabadiliko ya kweli YALIYOFICHWA nyuma ya kaunta zinazobadilika
$sehemu_ficha = $sehemu_kaunta;
$sehemu_ficha['/ip/address/print'][0]['address'] = '10.64.9.9/30';
$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, new ApiYaKuigizaDb($sehemu_ficha)) === false,
    'mabadiliko ya kweli pamoja na kaunta mpya -> bado limekataliwa');
thibitisha(str_contains($kosa ?? '', 'imeondolewa'),
    'kosa linahesabu mistari iliyobadilika');

// Mpangilio tofauti kutoka router siyo mabadiliko
$sehemu_pangwa = $sehemu_asili;
$sehemu_pangwa['/ip/address/print'] = array_reverse($sehemu_pangwa['/ip/address/print']);
$kosa = null;
thibitisha(ptpWriteAllowed($conn, 7, 1, $kosa, new ApiYaKuigizaDb($sehemu_pangwa)) === true,
    'mpangilio tofauti hauufungi lango');

$conn->close();
