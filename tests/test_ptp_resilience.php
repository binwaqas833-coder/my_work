<?php
/**
 * test_ptp_resilience.php — Hatua ya 6: OSPF, failover, intaneti mbadala
 * ------------------------------------------------------------------
 * Hatua hii INALEGEZA sheria ya Hatua ya 4 (kila mzunguko ni janga).
 * Kulegeza sheria ya usalama ni hatari kuliko kuiongeza, kwa hiyo
 * jaribio muhimu kuliko yote hapa ni: mzunguko UNABAKI "critical"
 * mpaka SHARTI ZOTE MBILI zitimie - /30 kwenye link NA OSPF pande
 * zote mbili. Shart moja pekee HAITOSHI.
 *
 *   php tests/test_ptp_resilience.php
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

function r_node(int $id, string $jina, string $role, bool $ospf = false,
                ?string $rid = null): array {
    return ['id'=>$id,'jina'=>$jina,'role'=>$role,'endpoint_id'=>null,'mgmt_ip'=>null,
            'tunnel_ip'=>null,'lan'=>null,'vlan'=>null,
            'ospf'=>$ospf,'area'=>'0.0.0.0','router_id'=>$rid];
}
function r_link(int $id, string $jina, int $a, int $b, ?string $cidr): array {
    return ['id'=>$id,'jina'=>$jina,'a'=>$a,'b'=>$b,'a_if'=>'wlan1','b_if'=>'wlan1',
            'status'=>'up','expected_mbps'=>100,'ospf_cost'=>null,'cidr'=>$cidr,
            'a_addr'=>$cidr?'10.64.1.1/30':null,'b_addr'=>$cidr?'10.64.1.2/30':null];
}
function r_build(array $nodes, array $links): array {
    $N=[]; foreach($nodes as $n) $N[$n['id']]=$n;
    $L=[]; $adj=[]; foreach($N as $id=>$_) $adj[$id]=[];
    foreach($links as $l){ $L[$l['id']]=$l;
        if($l['a']!==$l['b']){ $adj[$l['a']][]=['jirani'=>$l['b'],'link'=>$l['id']];
                               $adj[$l['b']][]=['jirani'=>$l['a'],'link'=>$l['id']]; } }
    return ['nodes'=>$N,'links'=>$L,'adj'=>$adj];
}
function ana(array $u, string $aina): bool {
    foreach ($u['matatizo'] as $m) if ($m['aina'] === $aina) return true;
    return false;
}

kikundi('Ustahimilivu: mzunguko UNABAKI janga bila masharti yote');

// Mzunguko: HUB-A-B-HUB
$mk = fn(bool $ospf, ?string $cidr3) => r_build(
    [r_node(1,'HUB','hub',$ospf,'10.64.0.1'), r_node(2,'A','relay',$ospf,'10.64.0.2'),
     r_node(3,'B','edge',$ospf,'10.64.0.3')],
    [r_link(1,'HUB-A',1,2,'10.64.1.0/30'), r_link(2,'A-B',2,3,'10.64.1.4/30'),
     r_link(3,'B-HUB',3,1,$cidr3)]);

$u = ptpValidateTopology($mk(false, '10.64.1.8/30'));
jaribu('mzunguko + /30 LAKINI hakuna OSPF -> CRITICAL', ana($u,'mzunguko'));
jaribu('bila OSPF ukaguzi haupiti', $u['ok'] === false);

$u = ptpValidateTopology($mk(true, null));
jaribu('mzunguko + OSPF LAKINI hakuna /30 -> CRITICAL', ana($u,'mzunguko'));
jaribu('bila /30 ukaguzi haupiti', $u['ok'] === false);

$u = ptpValidateTopology($mk(true, '10.64.1.8/30'));
jaribu('mzunguko + /30 + OSPF pande zote -> INAKUBALIKA', !ana($u,'mzunguko'));
jaribu('inaripotiwa kama njia ya ziada', ana($u,'njia_ya_ziada'));
jaribu('ukaguzi unapita', $u['ok'] === true);

// OSPF upande MMOJA pekee haitoshi
$nusu = r_build(
    [r_node(1,'HUB','hub',true,'10.64.0.1'), r_node(2,'A','relay',true,'10.64.0.2'),
     r_node(3,'B','edge',false,null)],
    [r_link(1,'HUB-A',1,2,'10.64.1.0/30'), r_link(2,'A-B',2,3,'10.64.1.4/30'),
     r_link(3,'B-HUB',3,1,'10.64.1.8/30')]);
$u = ptpValidateTopology($nusu);
jaribu('OSPF upande mmoja pekee -> BADO CRITICAL', ana($u,'mzunguko'));

// Mti wa kawaida haupaswi kuguswa na mabadiliko haya
$mti = r_build([r_node(1,'HUB','hub'), r_node(2,'A','edge')],
               [r_link(1,'HUB-A',1,2,'10.64.1.0/30')]);
$u = ptpValidateTopology($mti);
jaribu('mti bado ni safi (sheria haijaharibika)', $u['ok'] === true);
jaribu('mti hauripotiwi kama njia ya ziada', !ana($u,'njia_ya_ziada'));

kikundi('Ustahimilivu: ptpOspfCost()');

jaribu('100 Mbps -> gharama 1',  ptpOspfCost(100) === 1);
jaribu('50 Mbps  -> gharama 2',  ptpOspfCost(50)  === 2);
jaribu('10 Mbps  -> gharama 10', ptpOspfCost(10)  === 10);
jaribu('1000 Mbps -> gharama 1 (siyo 0)', ptpOspfCost(1000) === 1);
jaribu('haijulikani -> wastani 10', ptpOspfCost(null) === 10);
jaribu('0 Mbps -> wastani 10',      ptpOspfCost(0) === 10);
jaribu('iliyowekwa kwa mkono inashinda', ptpOspfCost(100, 55) === 55);
jaribu('iliyowekwa batili inapuuzwa',    ptpOspfCost(50, 0) === 2);
// Link ya haraka LAZIMA iwe na gharama ndogo kuliko ya polepole
jaribu('haraka ina gharama ndogo kuliko polepole',
       ptpOspfCost(100) < ptpOspfCost(10));

kikundi('Ustahimilivu: OSPF - RouterOS 6 na 7 zinatofautiana');

$node = r_node(1,'HUB','hub',true,'10.64.0.1');
$lz = [['jina'=>'HUB-A','cidr'=>'10.64.1.0/30','cost'=>1,'interface'=>'wlan1']];

$v7 = ptpGenerateOspfConfig($node, $lz, '7.14.3');
jaribu('v7 inatumia /routing/ospf/instance/add',
       str_contains($v7['amri'][0], '/routing/ospf/instance/add'));
jaribu('v7 ina interface-template',
       (bool) array_filter($v7['amri'], fn($a) => str_contains($a, 'interface-template')));
jaribu('v7 ina router-id', str_contains($v7['amri'][0], 'router-id=10.64.0.1'));
jaribu('v7 haina onyo (toleo linajulikana)', count($v7['onyo']) === 0);

$v6 = ptpGenerateOspfConfig($node, $lz, '6.49.7');
jaribu('v6 inatumia "/routing ospf" (nafasi, siyo mikwaju)',
       str_contains($v6['amri'][0], '/routing ospf instance'));
jaribu('v6 ina ospf network',
       (bool) array_filter($v6['amri'], fn($a) => str_contains($a, 'ospf network add')));
jaribu('v6 HAINA interface-template (ni ya v7 pekee)',
       count(array_filter($v6['amri'], fn($a) => str_contains($a, 'interface-template'))) === 0);
jaribu('v7 na v6 zinatoa amri TOFAUTI', $v7['amri'] !== $v6['amri']);

$haijulikani = ptpGenerateOspfConfig($node, $lz, null);
jaribu('toleo lisilojulikana linatoa ONYO', count($haijulikani['onyo']) >= 1);
jaribu('onyo linataja RouterOS 6',
       str_contains(implode(' ', $haijulikani['onyo']), 'RouterOS 6'));
jaribu('bila toleo inarudi v7 (siyo kukisia kimya)', $haijulikani['toleo'] === 7);

$bila_ospf = ptpGenerateOspfConfig(r_node(1,'X','edge',false), $lz, '7.14');
jaribu('OSPF ikiwa imezimwa hakuna amri', count($bila_ospf['amri']) === 0);
$bila_rid = ptpGenerateOspfConfig(r_node(1,'X','edge',true,null), $lz, '7.14');
jaribu('bila router-id hakuna amri', count($bila_rid['amri']) === 0);
jaribu('bila router-id kuna onyo linaloeleza',
       str_contains(implode(' ', $bila_rid['onyo']), 'router-id'));

$lz_bila = [['jina'=>'X','cidr'=>null,'cost'=>1,'interface'=>'wlan1']];
$c = ptpGenerateOspfConfig($node, $lz_bila, '7.14');
jaribu('link bila /30 inaonywa, siyo kuingizwa kimya',
       count($c['onyo']) === 1 && str_contains($c['onyo'][0], 'transit'));

jaribu('kurudisha kwa OSPF kunatafuta kwa comment',
       count(array_filter($v7['rudisha'],
             fn($r) => str_contains($r, 'comment="' . PTP_CONFIG_TAG . '"')))
       === count($v7['rudisha']));

kikundi('Ustahimilivu: intaneti mbadala');

$mb = ['gateway'=>'192.168.100.1','interface'=>'ether1','distance'=>20,
       'uchunguzi'=>'8.8.8.8','imewashwa'=>1];
$c = ptpGenerateBackupInternet($mb, '10.64.1.1');
jaribu('route mbili za default zimetengenezwa',
       count(array_filter($c['amri'], fn($a) => str_contains($a, 'dst-address=0.0.0.0/0'))) === 2);
jaribu('ya hub ina distance 1', str_contains($c['amri'][0], 'distance=1'));
jaribu('ya mbadala ina distance 20', str_contains($c['amri'][1], 'distance=20'));
jaribu('zote zina check-gateway=ping (ndiyo inayofanya ihamie haraka)',
       substr_count(implode(' ', $c['amri']), 'check-gateway=ping') >= 2);
jaribu('IP ya uchunguzi ina route yake', str_contains($c['amri'][2], '8.8.8.8/32'));
jaribu('hakuna onyo wakati kila kitu kipo', count($c['onyo']) === 0);

$bila_uch = $mb; $bila_uch['uchunguzi'] = null;
$c2 = ptpGenerateBackupInternet($bila_uch, '10.64.1.1');
jaribu('bila IP ya uchunguzi kuna onyo', count($c2['onyo']) === 1);
jaribu('onyo linaeleza ISP hai lakini intaneti imekufa',
       str_contains($c2['onyo'][0], 'failover haitatokea'));

$c3 = ptpGenerateBackupInternet($mb, null);
jaribu('bila njia ya hub kuna onyo', count($c3['onyo']) === 1);
jaribu('onyo linasema ingekuwa njia PEKEE',
       str_contains($c3['onyo'][0], 'PEKEE'));

$zimwa = $mb; $zimwa['imewashwa'] = 0;
jaribu('iliyozimwa haitoi amri',
       count(ptpGenerateBackupInternet($zimwa, '10.64.1.1')['amri']) === 0);

jaribu('kurudisha kunatafuta kwa comment',
       count(array_filter($c['rudisha'],
             fn($r) => str_contains($r, 'comment="' . PTP_CONFIG_TAG . '"')))
       === count($c['rudisha']));
jaribu('hakuna [find] isiyo na kichujio',
       count(array_filter($c['rudisha'], fn($r) => str_contains($r, '[find]'))) === 0);

kikundi('Ustahimilivu: HAKUNA andiko bado');

$kodi = '';
foreach (token_get_all(file_get_contents(__DIR__ . '/../ptp_router_helper.php')) as $t) {
    if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $kodi .= is_array($t) ? $t[1] : $t;
}
jaribu('->comm( bado ni mbili tu (kusoma pekee)', substr_count($kodi, '->comm(') === 2);
jaribu('whitelist bado ni /print pekee',
       count(array_filter(PTP_READ_ONLY_COMMANDS,
             fn($c) => substr($c, -6) !== '/print')) === 0);

kikundi('Kuchuja majina ya interface');

/* Ukaguzi huu uliishi kwenye ptp_topology.php kama closure ya `?string`
 * na HAUKUFANYA KAZI: PHP kwenye hali dhaifu hubadilisha `false` kuwa
 * `""`, hivyo `=== false` haikuwa kweli hata mara moja na jina lenye
 * kosa lilihifadhiwa kama tungo tupu. Jaribio la kwanza hapa chini
 * ndilo linalolinda hilo - likishindwa, aina ya kurudisha imerudishwa
 * kuwa `?string` na ukaguzi umekufa tena. */
jaribu('jina lenye kosa hurudisha false, SIYO tungo tupu',
       ptpChujaIface('wlan1; /system reboot') === false);
jaribu('false siyo "" (mtego wa aina dhaifu)',
       ptpChujaIface('bad name!') !== '');
jaribu('jina halali hupita', ptpChujaIface('sfp-sfpplus1') === 'sfp-sfpplus1');
jaribu('nukta na kistari-chini vinakubalika',
       ptpChujaIface('ether2.100_x') === 'ether2.100_x');
jaribu('tupu ni null (si lazima)', ptpChujaIface('  ') === null);
jaribu('mapengo yanapunguzwa', ptpChujaIface(' ether3 ') === 'ether3');
jaribu('jina refu kuliko 64 linakataliwa',
       ptpChujaIface(str_repeat('a', 65)) === false);
jaribu('jina la herufi 64 linapita',
       ptpChujaIface(str_repeat('a', 64)) === str_repeat('a', 64));
jaribu('nafasi katikati inakataliwa', ptpChujaIface('ether 2') === false);
jaribu('alama za amri zinakataliwa',
       ptpChujaIface('a=b') === false && ptpChujaIface('a"b') === false
       && ptpChujaIface('a[b') === false);
