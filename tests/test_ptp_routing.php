<?php
/**
 * test_ptp_routing.php — Hatua ya 4: routing
 * ------------------------------------------------------------------
 * Grafu inajengwa kwa mkono hapa (siyo kutoka database) ili mantiki
 * ya mti, mzunguko na route ijaribiwe peke yake.
 *
 * Jaribio muhimu kuliko yote: MZUNGUKO. Loop kwenye mtandao wa
 * wireless uliobridge ni broadcast storm - mtandao MZIMA unakufa.
 * Ukaguzi ukishindwa kuona mzunguko, mfumo utatengeneza config
 * inayouunda.
 *
 *   php tests/test_ptp_routing.php
 * ------------------------------------------------------------------
 */

require_once __DIR__ . '/../ptp_router_helper.php';

if (!function_exists('jaribu')) {
    function jaribu(string $jina, bool $hali): void {
        if (function_exists('thibitisha')) { thibitisha($hali, $jina); return; }
        if ($hali) { $GLOBALS['_pita']++; echo "  \033[32m✓\033[0m $jina\n"; }
        else       { $GLOBALS['_fail']++; echo "  \033[31m✗\033[0m $jina\n"; }
    }
}
if (!function_exists('kikundi')) {
    function kikundi(string $jina): void { echo "\n\033[1m" . $jina . "\033[0m\n"; }
}
if (!function_exists('thibitisha')) {
    $GLOBALS['_pita'] = 0; $GLOBALS['_fail'] = 0;
    register_shutdown_function(function () {
        echo "\nJumla: {$GLOBALS['_pita']} zimepita, {$GLOBALS['_fail']} zimefeli\n";
        if ($GLOBALS['_fail'] > 0) exit(1);
    });
}

/** Msaidizi: jenga grafu kwa mkono. */
function g_node(int $id, string $jina, string $role, ?string $lan): array {
    return ['id'=>$id,'jina'=>$jina,'role'=>$role,'endpoint_id'=>null,
            'mgmt_ip'=>null,'tunnel_ip'=>null,'lan'=>$lan,'vlan'=>ptpLanVlan($lan)];
}
function g_link(int $id, string $jina, int $a, int $b, ?string $cidr,
                ?string $aif = null, ?string $bif = null): array {
    $t = $cidr ? explode('.', explode('/', $cidr)[0]) : null;
    return ['id'=>$id,'jina'=>$jina,'a'=>$a,'b'=>$b,'a_if'=>$aif,'b_if'=>$bif,
            'status'=>'up','cidr'=>$cidr,
            'a_addr'=>$t ? sprintf('%d.%d.%d.%d/30',$t[0],$t[1],$t[2],$t[3]+1) : null,
            'b_addr'=>$t ? sprintf('%d.%d.%d.%d/30',$t[0],$t[1],$t[2],$t[3]+2) : null];
}
function g_build(array $nodes, array $links): array {
    $N = []; foreach ($nodes as $n) $N[$n['id']] = $n;
    $L = []; $adj = []; foreach ($N as $id => $_) $adj[$id] = [];
    foreach ($links as $l) {
        $L[$l['id']] = $l;
        if ($l['a'] !== $l['b'] && isset($adj[$l['a']]) && isset($adj[$l['b']])) {
            $adj[$l['a']][] = ['jirani'=>$l['b'],'link'=>$l['id']];
            $adj[$l['b']][] = ['jirani'=>$l['a'],'link'=>$l['id']];
        }
    }
    return ['nodes'=>$N,'links'=>$L,'adj'=>$adj];
}
function ana_aina(array $u, string $aina): bool {
    foreach ($u['matatizo'] as $m) if ($m['aina'] === $aina) return true;
    return false;
}

kikundi('Routing: ptpLanVlan()');

jaribu('10.128.192.0/24 -> VLAN 100', ptpLanVlan('10.128.192.0/24') === 100);
jaribu('10.128.193.0/24 -> VLAN 101', ptpLanVlan('10.128.193.0/24') === 101);
jaribu('10.129.0.0/24  -> VLAN 100',  ptpLanVlan('10.129.0.0/24')  === 100);
jaribu('slot 63 -> VLAN 163',         ptpLanVlan('10.128.63.0/24') === 163);
jaribu('VLAN haivuki 163 (nafasi 64)',
       ptpLanVlan('10.128.255.0/24') <= PTP_VLAN_BASE + PTP_SITE_SLOTS - 1);
jaribu('null -> null',                ptpLanVlan(null) === null);
jaribu('takataka -> null',            ptpLanVlan('siyo-cidr') === null);

kikundi('Routing: ukaguzi unaona MZUNGUKO');

// Mti sahihi: hub -> A -> B
$mti = g_build(
    [g_node(1,'HUB','hub','10.128.192.0/24'),
     g_node(2,'A','relay','10.128.193.0/24'),
     g_node(3,'B','edge','10.128.194.0/24')],
    [g_link(1,'HUB-A',1,2,'10.64.1.0/30'),
     g_link(2,'A-B',2,3,'10.64.1.4/30')]);
$u = ptpValidateTopology($mti);
jaribu('mti safi -> ukaguzi umepita', $u['ok'] === true);
jaribu('mti safi -> hakuna mzunguko', !ana_aina($u,'mzunguko'));

// Mzunguko: hub -> A -> B -> hub
$loop = g_build(
    [g_node(1,'HUB','hub','10.128.192.0/24'),
     g_node(2,'A','relay','10.128.193.0/24'),
     g_node(3,'B','edge','10.128.194.0/24')],
    [g_link(1,'HUB-A',1,2,'10.64.1.0/30'),
     g_link(2,'A-B',2,3,'10.64.1.4/30'),
     g_link(3,'B-HUB',3,1,'10.64.1.8/30')]);
$u = ptpValidateTopology($loop);
jaribu('MZUNGUKO umegunduliwa', ana_aina($u,'mzunguko'));
jaribu('mzunguko unazuia ukaguzi kupita', $u['ok'] === false);

// Mzunguko mrefu (node 5)
$loop5 = g_build(
    [g_node(1,'HUB','hub',null), g_node(2,'A','relay',null), g_node(3,'B','relay',null),
     g_node(4,'C','relay',null), g_node(5,'D','edge',null)],
    [g_link(1,'1-2',1,2,null), g_link(2,'2-3',2,3,null), g_link(3,'3-4',3,4,null),
     g_link(4,'4-5',4,5,null), g_link(5,'5-1',5,1,null)]);
jaribu('mzunguko wa node 5 umegunduliwa', ana_aina(ptpValidateTopology($loop5),'mzunguko'));

// Link mbili kati ya node zilezile = mzunguko wa hatua mbili
$mbili = g_build(
    [g_node(1,'HUB','hub',null), g_node(2,'A','edge',null)],
    [g_link(1,'HUB-A',1,2,null), g_link(2,'HUB-A nyingine',1,2,null)]);
$u = ptpValidateTopology($mbili);
jaribu('link mbili kati ya node moja -> onyo', ana_aina($u,'link_mara_mbili'));
jaribu('link mbili pia ni mzunguko',           ana_aina($u,'mzunguko'));

// Link ya node na yenyewe
$yenyewe = g_build([g_node(1,'HUB','hub',null)], [g_link(1,'mbovu',1,1,null)]);
jaribu('link ya node na yenyewe imegunduliwa',
       ana_aina(ptpValidateTopology($yenyewe),'link_yenyewe'));

kikundi('Routing: ukaguzi unaona node zisizofikika');

$kisiwa = g_build(
    [g_node(1,'HUB','hub',null), g_node(2,'A','edge',null), g_node(3,'KISIWA','edge',null)],
    [g_link(1,'HUB-A',1,2,null)]);
$u = ptpValidateTopology($kisiwa);
jaribu('node isiyo na link imegunduliwa', ana_aina($u,'haifikiki'));
jaribu('haifikiki ni tatizo kubwa', $u['ok'] === false);

$bila_hub = g_build(
    [g_node(1,'A','edge',null), g_node(2,'B','edge',null)],
    [g_link(1,'A-B',1,2,null)]);
$u = ptpValidateTopology($bila_hub);
jaribu('kukosa hub kumegunduliwa', ana_aina($u,'hakuna_hub'));

$hub2 = g_build(
    [g_node(1,'HUB1','hub',null), g_node(2,'A','relay',null), g_node(3,'HUB2','hub',null)],
    [g_link(1,'H1-A',1,2,null), g_link(2,'A-H2',2,3,null)]);
jaribu('hub mbili kwenye mtandao mmoja -> onyo',
       ana_aina(ptpValidateTopology($hub2),'hub_mbili'));

$tupu = ptpValidateTopology(['nodes'=>[],'links'=>[],'adj'=>[]]);
jaribu('grafu tupu inakataliwa vizuri', $tupu['ok'] === false);

kikundi('Routing: data inayokosekana ni "info", siyo kizuizi');

$bila_lan = g_build(
    [g_node(1,'HUB','hub',null), g_node(2,'A','edge',null)],
    [g_link(1,'HUB-A',1,2,null)]);
$u = ptpValidateTopology($bila_lan);
jaribu('LAN inayokosekana imeripotiwa',     ana_aina($u,'hakuna_lan'));
jaribu('transit inayokosekana imeripotiwa', ana_aina($u,'hakuna_transit'));
jaribu('lakini ukaguzi BADO unapita (siyo kizuizi)', $u['ok'] === true);

kikundi('Routing: mpango wa route kwenye mti');

/* Topology ya kweli:
 *        HUB(1) ── A(2) ── B(3)
 *          └───── C(4)
 * LAN: HUB .192, A .193, B .194, C .195
 */
$g = g_build(
    [g_node(1,'HUB','hub','10.128.192.0/24'),
     g_node(2,'A','relay','10.128.193.0/24'),
     g_node(3,'B','edge','10.128.194.0/24'),
     g_node(4,'C','edge','10.128.195.0/24')],
    [g_link(1,'HUB-A',1,2,'10.64.1.0/30','wlan1','wlan1'),
     g_link(2,'A-B',  2,3,'10.64.1.4/30','wlan2','wlan1'),
     g_link(3,'HUB-C',1,4,'10.64.1.8/30','wlan2','wlan1')]);

// Panga kwa mkono kwa kutumia mantiki ileile ya ptpRoutePlan
$mzazi = [2=>1, 3=>2, 4=>1];
$mzaziLink = [2=>1, 3=>2, 4=>3];
$watoto = [1=>[2,4], 2=>[3]];
$nyuma = [3=>['10.128.194.0/24'],
          2=>['10.128.193.0/24','10.128.194.0/24'],
          4=>['10.128.195.0/24'],
          1=>['10.128.192.0/24','10.128.193.0/24','10.128.194.0/24','10.128.195.0/24']];

$addr_hub_a = ptpLinkAddr($g['links'][1], 1);
$addr_a_hub = ptpLinkAddr($g['links'][1], 2);
jaribu('upande A wa link ni .1', $addr_hub_a === '10.64.1.1/30');
jaribu('upande B wa link ni .2', $addr_a_hub === '10.64.1.2/30');
jaribu('node isiyo kwenye link -> null', ptpLinkAddr($g['links'][1], 99) === null);
jaribu('interface ya upande A', ptpLinkIface($g['links'][2], 2) === 'wlan2');
jaribu('interface ya upande B', ptpLinkIface($g['links'][2], 3) === 'wlan1');

$anwani_a = ptpNodeAddresses($g, 2, $mzazi, $mzaziLink, $watoto);
jaribu('relay A ina anwani MBILI (juu na chini)', count($anwani_a) === 2);
$seti = array_column($anwani_a, 'addr');
jaribu('anwani za A ni .2/30 na .5/30',
       in_array('10.64.1.2/30', $seti, true) && in_array('10.64.1.5/30', $seti, true));

$anwani_b = ptpNodeAddresses($g, 3, $mzazi, $mzaziLink, $watoto);
jaribu('edge B ina anwani MOJA', count($anwani_b) === 1);

kikundi('Routing: ptpGenerateConfig()');

$mpango_b = ['node'=>$g['nodes'][3], 'anwani'=>$anwani_b, 'routes'=>[
    ['dst'=>'0.0.0.0/0','gw'=>'10.64.1.5','kwa_nini'=>'Default kupitia A']]];
$c = ptpGenerateConfig($mpango_b);
jaribu('amri mbili: anwani + route', count($c['amri']) === 2);
jaribu('hakuna onyo (interface ipo)', count($c['onyo']) === 0);
jaribu('anwani ina interface',
       str_contains($c['amri'][0], 'interface=wlan1'));
jaribu('route ina gateway', str_contains($c['amri'][1], 'gateway=10.64.1.5'));
jaribu('kila amri ina comment ya tech5g',
       substr_count(implode(' ', $c['amri']), 'comment="' . PTP_CONFIG_TAG . '"') === 2);

// ── HILI ndilo linalozuia revert kuharibu kazi ya mtu ──
jaribu('kurudisha kunatafuta KWA COMMENT, siyo kufuta yote',
       count(array_filter($c['rudisha'],
             fn($r) => str_contains($r, 'comment="' . PTP_CONFIG_TAG . '"'))) === 2);
jaribu('hakuna "remove [find]" isiyo na kichujio',
       count(array_filter($c['rudisha'], fn($r) => str_contains($r, '[find]'))) === 0);
jaribu('kurudisha ni kinyume: route kwanza, kisha anwani',
       str_contains($c['rudisha'][0], '/ip route') &&
       str_contains($c['rudisha'][1], '/ip address'));

$bila_if = ['node'=>$g['nodes'][3],
            'anwani'=>[['addr'=>'10.64.1.6/30','interface'=>null,'link'=>'A-B']],
            'routes'=>[]];
$c2 = ptpGenerateConfig($bila_if);
jaribu('interface inayokosekana -> onyo', count($c2['onyo']) === 1);
jaribu('interface inayokosekana -> HAKUNA amri ya anwani', count($c2['amri']) === 0);
jaribu('onyo linaeleza la kufanya', str_contains($c2['onyo'][0], 'interface'));

kikundi('Routing: config inaoana na wavu wa usalama (3c)');

$w = ptpSafetyNetScript($c['rudisha'], 5);
jaribu('amri za kurudisha zinaingia kwenye wavu', $w !== null);
jaribu('wavu una amri zote mbili za kurudisha',
       str_contains($w['weka'], '/ip route remove') &&
       str_contains($w['weka'], '/ip address remove'));
jaribu('nukuu za comment zimekwepwa ndani ya wavu',
       str_contains($w['weka'], '\\"' . PTP_CONFIG_TAG . '\\"'));

kikundi('Routing: HAKUNA andiko bado');

$kodi = '';
foreach (token_get_all(file_get_contents(__DIR__ . '/../ptp_router_helper.php')) as $t) {
    if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $kodi .= is_array($t) ? $t[1] : $t;
}
jaribu('->comm( bado ni mbili tu (kusoma pekee)',
       substr_count($kodi, '->comm(') === 2);
jaribu('whitelist bado ni /print pekee',
       count(array_filter(PTP_READ_ONLY_COMMANDS,
             fn($c) => substr($c, -6) !== '/print')) === 0);
