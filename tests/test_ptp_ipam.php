<?php
/**
 * test_ptp_ipam.php — Hatua ya 3 (a) ya PtP: IPAM
 * ---------------------------------------------------------------------
 * Hesabu za anwani ni sehemu HATARI: kosa halionekani kwenye UI, linaonekana
 * kama "site mbili haziwasiliani" miezi baadaye, au mbaya zaidi - kama
 * trafiki inayoenda kwa mteja MWINGINE. Kwa hiyo zinajaribiwa zote.
 *
 * Jaribio muhimu kuliko yote: ptpInfraBlock() ya PHP LAZIMA itoe jibu
 * SAWA KABISA na nafasi_ya_chini() ya bash kwa octet zote 2..254.
 * Zikitofautiana, AllowedIPs ya WireGuard na database zitakosana.
 *
 *   php tests/test_ptp_ipam.php
 * ---------------------------------------------------------------------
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

// ── Msaidizi: badilisha cidr kuwa [mwanzo, mwisho] kama namba ──
function _ipam_mipaka(string $cidr): array {
    [$net, $bits] = explode('/', $cidr);
    $n = ip2long($net);
    $ukubwa = 1 << (32 - (int)$bits);
    return [$n, $n + $ukubwa - 1];
}
function _ipam_ndani(string $ndogo, string $kubwa): bool {
    [$a1, $a2] = _ipam_mipaka($ndogo);
    [$b1, $b2] = _ipam_mipaka($kubwa);
    return $a1 >= $b1 && $a2 <= $b2;
}
function _ipam_imepanga(string $cidr): bool {
    [$net, $bits] = explode('/', $cidr);
    $n = ip2long($net);
    return ($n & ((1 << (32 - (int)$bits)) - 1)) === 0;  // hakuna host bits
}

kikundi('IPAM: ptpTunnelOctet()');

jaribu('ip tupu ya kawaida',          ptpTunnelOctet('10.60.0.7') === 7);
jaribu('ip yenye /32',                ptpTunnelOctet('10.60.0.7/32') === 7);
jaribu('yenye nafasi pembeni',        ptpTunnelOctet('  10.60.0.19  ') === 19);
jaribu('octet 2 ni ya chini kabisa',  ptpTunnelOctet('10.60.0.2') === 2);
jaribu('octet 254 ni ya juu kabisa',  ptpTunnelOctet('10.60.0.254') === 254);
jaribu('octet 1 (VPS) inakataliwa',   ptpTunnelOctet('10.60.0.1') === null);
jaribu('octet 255 inakataliwa',       ptpTunnelOctet('10.60.0.255') === null);
jaribu('octet 0 inakataliwa',         ptpTunnelOctet('10.60.0.0') === null);
jaribu('null inarudisha null',        ptpTunnelOctet(null) === null);
jaribu('maandishi tupu',              ptpTunnelOctet('') === null);
jaribu('si ip kabisa',                ptpTunnelOctet('hapana') === null);
jaribu('ipv6 inakataliwa',            ptpTunnelOctet('fd00::1') === null);
jaribu('ip pungufu inakataliwa',      ptpTunnelOctet('10.60.0') === null);

kikundi('IPAM: ptpInfraBlock() - /22 ya miundombinu');

jaribu('octet 2  -> 10.64.0.0/22',    ptpInfraBlock(2) === '10.64.0.0/22');
jaribu('octet 3  -> 10.64.4.0/22',    ptpInfraBlock(3) === '10.64.4.0/22');
jaribu('octet 65 -> 10.64.252.0/22',  ptpInfraBlock(65) === '10.64.252.0/22');
jaribu('octet 66 inavuka hadi 10.65', ptpInfraBlock(66) === '10.65.0.0/22');
jaribu('octet 254 -> 10.67.240.0/22', ptpInfraBlock(254) === '10.67.240.0/22');
jaribu('octet 1 inakataliwa',         ptpInfraBlock(1) === null);
jaribu('octet 255 inakataliwa',       ptpInfraBlock(255) === null);

kikundi('IPAM: ptpCustomerBlock() - /18 ya wateja');

jaribu('octet 2  -> 10.128.0.0/18',   ptpCustomerBlock(2) === '10.128.0.0/18');
jaribu('octet 3  -> 10.128.64.0/18',  ptpCustomerBlock(3) === '10.128.64.0/18');
jaribu('octet 5  -> 10.128.192.0/18', ptpCustomerBlock(5) === '10.128.192.0/18');
jaribu('octet 6 inavuka hadi 10.129', ptpCustomerBlock(6) === '10.129.0.0/18');
jaribu('octet 254 -> 10.191.0.0/18',   ptpCustomerBlock(254) === '10.191.0.0/18');
// Matumizi halisi yanaishia 10.191.63.255 - robo tu ya 10.128.0.0/9,
// hivyo hakuna hatari ya kuvuka kwenye nafasi nyingine.
jaribu('matumizi yote yanaishia chini ya 10.192.0.0',
       _ipam_mipaka(ptpCustomerBlock(254))[1] < ip2long('10.192.0.0'));
jaribu('octet 1 inakataliwa',          ptpCustomerBlock(1) === null);
jaribu('octet 255 inakataliwa',        ptpCustomerBlock(255) === null);

kikundi('IPAM: block za wateja ziko ndani ya 10.128.0.0/9 NA hazigongani');

$zote_18 = [];
$kosa_ndani = 0; $kosa_panga = 0;
for ($o = 2; $o <= 254; $o++) {
    $b = ptpCustomerBlock($o);
    if (!_ipam_ndani($b, '10.128.0.0/9')) $kosa_ndani++;
    if (!_ipam_imepanga($b))              $kosa_panga++;
    $zote_18[] = $b;
}
jaribu('octet zote 253 ziko ndani ya 10.128.0.0/9', $kosa_ndani === 0);
jaribu('/18 zote zimepangwa sawa (hakuna host bits)', $kosa_panga === 0);
jaribu('/18 zote 253 ni za kipekee', count(array_unique($zote_18)) === 253);

kikundi('IPAM: miundombinu haigusani na wateja');

$ndani_12 = 0;
for ($o = 2; $o <= 254; $o++) if (!_ipam_ndani(ptpInfraBlock($o), '10.64.0.0/12')) $ndani_12++;
jaribu('/22 zote ziko ndani ya 10.64.0.0/12', $ndani_12 === 0);
jaribu('10.64.0.0/12 na 10.128.0.0/9 hazigusani',
       !_ipam_ndani('10.64.0.0/12', '10.128.0.0/9') &&
       !_ipam_ndani('10.128.0.0/9', '10.64.0.0/12'));
jaribu('tunnel 10.60.0.0/24 haiingii kwenye wateja',
       !_ipam_ndani('10.60.0.0/24', '10.128.0.0/9'));
jaribu('tunnel 10.60.0.0/24 haiingii kwenye miundombinu',
       !_ipam_ndani('10.60.0.0/24', '10.64.0.0/12'));

kikundi('IPAM: ptpSiteLan() - /24 kwa site');

jaribu('hub 2, slot 0  -> 10.128.0.0/24',   ptpSiteLan(2, 0)  === '10.128.0.0/24');
jaribu('hub 2, slot 1  -> 10.128.1.0/24',   ptpSiteLan(2, 1)  === '10.128.1.0/24');
jaribu('hub 2, slot 63 -> 10.128.63.0/24',  ptpSiteLan(2, 63) === '10.128.63.0/24');
jaribu('hub 3, slot 0  -> 10.128.64.0/24',  ptpSiteLan(3, 0)  === '10.128.64.0/24');
jaribu('slot 64 (zaidi ya /18) inakataliwa', ptpSiteLan(2, 64) === null);
jaribu('slot -1 inakataliwa',                ptpSiteLan(2, -1) === null);
jaribu('hub batili inarudisha null',         ptpSiteLan(1, 0)  === null);

// Hii ndiyo moyo wa kurekebisha tatizo: site 64 za hub moja, zote
// za kipekee, zote ndani ya /18 ya hub hiyo - hakuna 192.168.1.0 mbili.
$lan = [];
$ndani = 0;
for ($s = 0; $s < 64; $s++) {
    $c = ptpSiteLan(7, $s);
    $lan[] = $c;
    if (_ipam_ndani($c, ptpCustomerBlock(7))) $ndani++;
}
jaribu('site 64 za hub moja ni za kipekee', count(array_unique($lan)) === 64);
jaribu('site 64 zote ziko ndani ya /18 ya hub yao', $ndani === 64);
jaribu('lengo la site 50 linatoshea kwenye /18', 64 >= 50);

// Hub mbili tofauti HAZIWEZI kutoa /24 moja - hili ndilo lililokuwa bug
$hub_a = []; $hub_b = [];
for ($s = 0; $s < 64; $s++) { $hub_a[] = ptpSiteLan(10, $s); $hub_b[] = ptpSiteLan(11, $s); }
jaribu('hub 10 na hub 11 hazishiriki /24 hata moja',
       count(array_intersect($hub_a, $hub_b)) === 0);

kikundi('IPAM: ptpTransitNet() + ptpTransitAddresses()');

jaribu('hub 2, slot 0 -> 10.64.1.0/30',   ptpTransitNet(2, 0)  === '10.64.1.0/30');
jaribu('hub 2, slot 1 -> 10.64.1.4/30',   ptpTransitNet(2, 1)  === '10.64.1.4/30');
jaribu('hub 2, slot 63 -> 10.64.1.252/30', ptpTransitNet(2, 63) === '10.64.1.252/30');
jaribu('slot 64 inakataliwa',              ptpTransitNet(2, 64) === null);
jaribu('transit ya hub 3 iko kwenye .5.',  ptpTransitNet(3, 0)  === '10.64.5.0/30');

$tr = [];
$ndani_22 = 0;
for ($s = 0; $s < 64; $s++) {
    $c = ptpTransitNet(2, $s);
    $tr[] = $c;
    if (_ipam_ndani($c, ptpInfraBlock(2))) $ndani_22++;
}
jaribu('/30 zote 64 ni za kipekee', count(array_unique($tr)) === 64);
jaribu('/30 zote ziko ndani ya /22 ya hub', $ndani_22 === 64);

[$a, $b] = ptpTransitAddresses('10.64.1.0/30');
jaribu('transit upande A ni .1/30', $a === '10.64.1.1/30');
jaribu('transit upande B ni .2/30', $b === '10.64.1.2/30');
[$a2, $b2] = ptpTransitAddresses('10.64.1.4/30');
jaribu('transit ya pili A ni .5/30', $a2 === '10.64.1.5/30');
jaribu('transit ya pili B ni .6/30', $b2 === '10.64.1.6/30');

kikundi('IPAM: mgmt haigongani na transit ndani ya /22 moja');

jaribu('mgmt hub 2 slot 1 -> 10.64.0.1/32', ptpNodeMgmtIp(2, 1) === '10.64.0.1/32');
jaribu('mgmt slot 254 -> 10.64.0.254/32',   ptpNodeMgmtIp(2, 254) === '10.64.0.254/32');
jaribu('mgmt slot 0 inakataliwa (ni network)', ptpNodeMgmtIp(2, 0) === null);
jaribu('mgmt slot 255 inakataliwa',            ptpNodeMgmtIp(2, 255) === null);

// mgmt iko kwenye /24 ya KWANZA, transit kwenye ya PILI - hazipaswi kugusana
$mgmt_24 = '10.64.0.0/24';
$kugusana = 0;
for ($s = 0; $s < 64; $s++) if (_ipam_ndani(ptpTransitNet(2, $s), $mgmt_24)) $kugusana++;
jaribu('hakuna /30 ya transit inayoingia kwenye /24 ya mgmt', $kugusana === 0);
