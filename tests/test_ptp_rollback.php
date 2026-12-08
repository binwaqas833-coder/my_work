<?php
/**
 * test_ptp_rollback.php — Hatua ya 3 (c): kurudi nyuma
 * ---------------------------------------------------------------------
 * Hizi ndizo function zinazoamua kama andiko kwenye router ya site ya
 * mbali linaweza kuvumilika. Kosa hapa halionekani kwenye UI - linaonekana
 * kama "link imekufa na hakuna anayeweza kuifikia".
 *
 * Mambo matatu yanayojaribiwa:
 *   1. diff - LAZIMA ipuuze muda wa export, vinginevyo kila diff ni kelele
 *   2. lango - LAZIMA likatae backup iliyopitwa na wakati (drift)
 *   3. wavu wa usalama - amri LAZIMA ziwe sahihi kisintaksia
 *
 *   php tests/test_ptp_rollback.php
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

$CFG = "# dec/08/2026 10:40:02 by RouterOS 7.14.3\n"
     . "/interface wireless\n"
     . "set wlan1 band=5ghz-a/n/ac frequency=5500 ssid=ptp-link-1\n"
     . "/ip address\n"
     . "add address=10.64.1.1/30 interface=wlan1 network=10.64.1.0\n"
     . "/ip route\n"
     . "add dst-address=10.128.1.0/24 gateway=10.64.1.2\n";

kikundi('Rollback: diff inapuuza kelele ya export');

// HILI ndilo jaribio muhimu zaidi la diff. RouterOS inaandika muda
// kwenye kila export. Bila kuupuuza, KILA diff ingeonyesha mabadiliko
// na mtumiaji angeacha kuamini kabisa.
$muda2 = str_replace('dec/08/2026 10:40:02', 'dec/09/2026 23:11:48', $CFG);
$d = ptpConfigDiff($CFG, $muda2);
jaribu('muda wa export pekee -> HAKUNA mabadiliko', $d['imebadilika'] === false);
jaribu('hakuna mstari ulioondolewa', count($d['ondolewa']) === 0);
jaribu('hakuna mstari ulioongezwa',  count($d['ongezwa']) === 0);

$d = ptpConfigDiff($CFG, $CFG);
jaribu('config ileile -> hakuna mabadiliko', $d['imebadilika'] === false);

$nafasi = str_replace("/ip address\n", "/ip address   \n", $CFG);
jaribu('nafasi za mwisho wa mstari zinapuuzwa',
       ptpConfigDiff($CFG, $nafasi)['imebadilika'] === false);

$mistari_tupu = str_replace("/ip route\n", "\n\n/ip route\n", $CFG);
jaribu('mistari mitupu inapuuzwa',
       ptpConfigDiff($CFG, $mistari_tupu)['imebadilika'] === false);

$crlf = str_replace("\n", "\r\n", $CFG);
jaribu('CRLF na LF ni sawa', ptpConfigDiff($CFG, $crlf)['imebadilika'] === false);

kikundi('Rollback: diff inaona mabadiliko halisi');

$freq = str_replace('frequency=5500', 'frequency=5580', $CFG);
$d = ptpConfigDiff($CFG, $freq);
jaribu('frequency imebadilika -> imegunduliwa', $d['imebadilika'] === true);
jaribu('mstari mmoja umeondolewa', count($d['ondolewa']) === 1);
jaribu('mstari mmoja umeongezwa',  count($d['ongezwa']) === 1);
jaribu('ulioondolewa una thamani ya zamani',
       str_contains($d['ondolewa'][0]['txt'], 'frequency=5500'));
jaribu('ulioongezwa una thamani mpya',
       str_contains($d['ongezwa'][0]['txt'], 'frequency=5580'));

$ongeza = $CFG . "add dst-address=10.128.2.0/24 gateway=10.64.1.6\n";
$d = ptpConfigDiff($CFG, $ongeza);
jaribu('route mpya -> imeongezwa pekee',
       count($d['ongezwa']) === 1 && count($d['ondolewa']) === 0);

$d = ptpConfigDiff($ongeza, $CFG);
jaribu('route imefutwa -> imeondolewa pekee',
       count($d['ondolewa']) === 1 && count($d['ongezwa']) === 0);

// Mwelekeo ni muhimu: diff(a,b) siyo diff(b,a)
$d1 = ptpConfigDiff($CFG, $ongeza);
$d2 = ptpConfigDiff($ongeza, $CFG);
jaribu('mwelekeo unaheshimiwa (ongezwa/ondolewa hazibadilishwi)',
       count($d1['ongezwa']) === count($d2['ondolewa'])
       && $d1['ongezwa'][0]['txt'] === $d2['ondolewa'][0]['txt']);

$tupu = ptpConfigDiff('', $CFG);
jaribu('kutoka tupu -> kila kitu kimeongezwa',
       count($tupu['ongezwa']) === 6 && count($tupu['ondolewa']) === 0);
$tupu2 = ptpConfigDiff($CFG, '');
jaribu('kwenda tupu -> kila kitu kimeondolewa',
       count($tupu2['ondolewa']) === 6 && count($tupu2['ongezwa']) === 0);
jaribu('config mbili tupu -> hakuna mabadiliko',
       ptpConfigDiff('', '')['imebadilika'] === false);

kikundi('Rollback: diff kwenye config kubwa');

// Config ya router halisi inaweza kuwa mistari mia kadhaa. Diff
// LAZIMA ibaki sahihi na ya haraka, siyo kulipuka.
$kubwa_a = []; for ($i = 0; $i < 1200; $i++) $kubwa_a[] = "add comment=rule-$i chain=forward";
$kubwa_b = $kubwa_a;
$kubwa_b[600] = 'add comment=rule-600-IMEBADILIKA chain=forward';
$t0 = microtime(true);
$d = ptpConfigDiff(implode("\n", $kubwa_a), implode("\n", $kubwa_b));
$muda = microtime(true) - $t0;
jaribu('mistari 1200, mabadiliko 1 -> yamegunduliwa',
       count($d['ondolewa']) === 1 && count($d['ongezwa']) === 1);
jaribu('namba ya mstari ni sahihi (601)',
       $d['ondolewa'][0]['no'] === 601);
jaribu('inakamilika haraka (chini ya sekunde 2), ilichukua '
       . round($muda, 3) . 's', $muda < 2.0);
jaribu('haikuhitaji kinga ya ukubwa', $d['kubwa_mno'] === false);

// Config mbili zisizofanana KABISA na kubwa -> kinga inafanya kazi
$x = []; $y = [];
for ($i = 0; $i < 800; $i++) { $x[] = "aaa-$i"; $y[] = "bbb-$i"; }
$d = ptpConfigDiff(implode("\n", $x), implode("\n", $y));
jaribu('config kubwa zisizofanana -> kinga ya kumbukumbu imefyatuka',
       $d['kubwa_mno'] === true);
jaribu('kinga ikifyatuka bado inaripoti mabadiliko',
       $d['imebadilika'] === true && count($d['ongezwa']) === 800);

kikundi('Rollback: ptpRosEscape()');

jaribu('nukuu inakwepwa',        ptpRosEscape('a"b') === 'a\\"b');
jaribu('backslash inakwepwa',    ptpRosEscape('a\\b') === 'a\\\\b');
jaribu('dola inakwepwa ($ ni kibadala RouterOS)',
                                 ptpRosEscape('a$b') === 'a\\$b');
jaribu('mstari mpya unaondolewa', ptpRosEscape("a\nb") === 'ab');
jaribu('maandishi ya kawaida hayaguswi',
       ptpRosEscape('/ip address print') === '/ip address print');

kikundi('Rollback: ptpSafetyNetScript() - wavu wa usalama');

$amri = ['/interface wireless set wlan1 frequency=5500'];
$w = ptpSafetyNetScript($amri, 5);
jaribu('inarudisha wavu', $w !== null);
jaribu('jina lina kiambishi', str_starts_with($w['jina'], 'ptp-revert-'));
jaribu('interval ni dakika 5', str_contains($w['weka'], 'interval=5m'));
jaribu('HAITUMII start-time=startup (maana tata)',
       !str_contains($w['weka'], 'start-time'));
jaribu('scheduler inajifuta kwanza kabla ya kurudisha',
       strpos($w['weka'], 'scheduler remove') < strpos($w['weka'], 'frequency=5500'));
jaribu('amri ya kurudisha imo ndani', str_contains($w['weka'], 'frequency=5500'));
jaribu('amri ya kufuta inataja jina lilelile',
       str_contains($w['futa'], $w['jina']));
jaribu('nukuu za ndani zimekwepwa', str_contains($w['weka'], '\\"'));

$w2 = ptpSafetyNetScript($amri, 5);
jaribu('amri zilezile -> jina lilelile (inatabirika)', $w['jina'] === $w2['jina']);
$w3 = ptpSafetyNetScript(['/interface wireless set wlan1 frequency=5180'], 5);
jaribu('amri tofauti -> jina tofauti (haziingiliani)', $w['jina'] !== $w3['jina']);

$mbili = ptpSafetyNetScript(['/ip route remove [find comment="x"]',
                             '/ip address set [find] disabled=no'], 10);
jaribu('amri mbili zimeunganishwa kwa ";"',
       substr_count($mbili['weka'], ';') >= 2);
jaribu('dakika 10 zimeheshimiwa', str_contains($mbili['weka'], 'interval=10m'));

jaribu('dakika 0 inakataliwa',   ptpSafetyNetScript($amri, 0) === null);
jaribu('dakika hasi inakataliwa', ptpSafetyNetScript($amri, -5) === null);
jaribu('dakika 61 inakataliwa (wavu wa saa moja si wavu)',
                                  ptpSafetyNetScript($amri, 61) === null);
jaribu('dakika 60 inakubaliwa',   ptpSafetyNetScript($amri, 60) !== null);
jaribu('dakika 1 inakubaliwa',    ptpSafetyNetScript($amri, 1) !== null);
jaribu('amri tupu inakataliwa',   ptpSafetyNetScript([], 5) === null);
jaribu('amri za nafasi tupu zinakataliwa',
                                  ptpSafetyNetScript(['', '   '], 5) === null);

kikundi('Rollback: HAKUNA andiko bado');

$kodi = '';
foreach (token_get_all(file_get_contents(__DIR__ . '/../ptp_router_helper.php')) as $t) {
    if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $kodi .= is_array($t) ? $t[1] : $t;
}
// Wavu unatengeneza MAANDISHI ya amri; hakuna function inayoyatuma.
jaribu('hakuna ->comm( ya kuandika nje ya ptpRouterRead/ptpExportConfig',
       substr_count($kodi, '->comm(') === 2);
jaribu('whitelist bado ni /print pekee',
       count(array_filter(PTP_READ_ONLY_COMMANDS,
             fn($c) => substr($c, -6) !== '/print')) === 0);
jaribu('ptpSafetyNetScript inarudisha maandishi, haitumi',
       is_array(ptpSafetyNetScript($amri, 5)));
