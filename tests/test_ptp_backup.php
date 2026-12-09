<?php
/**
 * test_ptp_backup.php — Hatua ya 3 (b): backup ya config
 * ---------------------------------------------------------------------
 * Backup ni LANGO la kuandika kwenye router. Ikihifadhi takataka na
 * kuiita "backup", lango linafunguka kwa uongo na andiko baya linaenda
 * kwenye router ya site ya mbali - ambayo inahitaji SAFARI kurejeshwa.
 *
 * Kwa hiyo jaribio muhimu hapa siyo "inahifadhi", ni **inakataa jibu
 * lisiloeleweka**. Muundo wa jibu la /export unatofautiana kati ya
 * RouterOS 6 na 7, hivyo maumbo yote yanajaribiwa.
 *
 *   php tests/test_ptp_backup.php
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

/** Router ya kuigiza. HAIGUSI mtandao. */
class ApiYaKuigiza {
    public bool $connected;
    private $jibu;
    public array $amri = [];
    public function __construct($jibu, bool $connected = true) {
        $this->jibu = $jibu; $this->connected = $connected;
    }
    public function comm(string $amri, array $args = []) {
        $this->amri[] = $amri;
        return $this->jibu;
    }
    public function disconnect(): void { $this->connected = false; }
}

$config_halisi = "# dec/08/2026 10:40:02 by RouterOS 7.14.3\n"
    . "/interface wireless\n"
    . "set [ find default-name=wlan1 ] band=5ghz-a/n/ac frequency=5500 ssid=ptp-link-1\n"
    . "/ip address\n"
    . "add address=10.64.1.1/30 interface=wlan1\n"
    . "/ip route\n"
    . "add dst-address=10.128.1.0/24 gateway=10.64.1.2\n";

kikundi('Backup: ptpExportConfig() inakubali maumbo halali');

$api = new ApiYaKuigiza([['ret' => $config_halisi]]);
jaribu('umbo 1: safu moja yenye "ret"',
       ptpExportConfig($api) === trim($config_halisi));
jaribu('amri iliyotumwa ni /export (siyo backup/save)',
       $api->amri === ['/export']);

$api = new ApiYaKuigiza([['section' => $config_halisi]]);
jaribu('umbo 1b: "section" badala ya "ret"',
       ptpExportConfig($api) === trim($config_halisi));

$mistari = explode("\n", trim($config_halisi));
$api = new ApiYaKuigiza(array_map(fn($m) => ['ret' => $m], $mistari));
jaribu('umbo 2: !re kwa kila mstari',
       ptpExportConfig($api) === trim($config_halisi));

$api = new ApiYaKuigiza($config_halisi);
jaribu('umbo 3: maandishi matupu (string)',
       ptpExportConfig($api) === trim($config_halisi));

$api = new ApiYaKuigiza($mistari);   // safu ya string, siyo safu ya safu
jaribu('umbo 4: safu ya maandishi',
       ptpExportConfig($api) === trim($config_halisi));

kikundi('Backup: ptpExportConfig() INAKATAA jibu lisiloeleweka');

jaribu('null inakataliwa',            ptpExportConfig(new ApiYaKuigiza(null)) === null);
jaribu('safu tupu inakataliwa',       ptpExportConfig(new ApiYaKuigiza([])) === null);
jaribu('maandishi tupu yanakataliwa', ptpExportConfig(new ApiYaKuigiza('')) === null);
jaribu('nafasi pekee inakataliwa',    ptpExportConfig(new ApiYaKuigiza("   \n  ")) === null);
jaribu('false inakataliwa',           ptpExportConfig(new ApiYaKuigiza(false)) === null);
jaribu('namba inakataliwa',           ptpExportConfig(new ApiYaKuigiza(42)) === null);

// HILI ni jaribio linalozuia ajali: jibu fupi (mf. kosa la API, au
// "!done" tupu) HALIPASWI kuhifadhiwa kama backup halali.
jaribu('mstari mmoja tu unakataliwa (fupi mno kuwa config)',
       ptpExportConfig(new ApiYaKuigiza([['ret' => 'bad command name']])) === null);
jaribu('mistari 4 inakataliwa (chini ya kikomo)',
       ptpExportConfig(new ApiYaKuigiza([['ret' => "a\nb\nc\nd"]])) === null);
jaribu('mistari 5 inakubaliwa (kikomo sawasawa)',
       ptpExportConfig(new ApiYaKuigiza([['ret' => "a\nb\nc\nd\ne"]])) === "a\nb\nc\nd\ne");

jaribu('router isiyounganishwa inarudisha null',
       ptpExportConfig(new ApiYaKuigiza([['ret' => $config_halisi]], false)) === null);
jaribu('API null inarudisha null',    ptpExportConfig(null) === null);

kikundi('Backup: sha256 inatambua mabadiliko');

$c1 = trim($config_halisi);
$c2 = str_replace('frequency=5500', 'frequency=5580', $c1);
jaribu('config ileile -> sha ileile', hash('sha256', $c1) === hash('sha256', $c1));
jaribu('frequency imebadilika -> sha nyingine',
       hash('sha256', $c1) !== hash('sha256', $c2));
jaribu('sha ni herufi 64 (inatoshea CHAR(64))', strlen(hash('sha256', $c1)) === 64);

kikundi('Backup: /export HAIOMBI show-sensitive');

// Siri za router HAZIPASWI kuingia kwenye database ya tovuti.
//
// Inakagua KODI PEKEE, siyo maoni: maoni ya helper YANAELEZA kwa nini
// show-sensitive na /system/backup/save hazitumiki, hivyo maandishi hayo
// yapo kwenye faili kwa makusudi. Kuchunguza faili yote kungekuwa
// jaribio linaloshtuka kwa maelezo sahihi.
function _kodi_pekee(string $faili): string {
    $kodi = '';
    foreach (token_get_all(file_get_contents($faili)) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $kodi .= is_array($t) ? $t[1] : $t;
    }
    return $kodi;
}
$chanzo = _kodi_pekee(__DIR__ . '/../ptp_router_helper.php');
jaribu('hakuna "show-sensitive" kwenye KODI ya helper',
       stripos($chanzo, 'show-sensitive') === false);
jaribu('hakuna "/system/backup" kwenye KODI (ingeandika faili kwenye router)',
       strpos($chanzo, '/system/backup') === false);
// Hakikisha kipimo chenyewe kinafanya kazi: maoni yameondolewa kweli
jaribu('kipimo kinaondoa maoni kweli (kinga ya jaribio lenyewe)',
       strpos($chanzo, 'HATUIPITISHI') === false
       && strpos($chanzo, 'function ptpExportConfig') !== false);

kikundi('Backup: lango la kuandika');

jaribu('ptpWriteAllowed() ipo',  function_exists('ptpWriteAllowed'));
jaribu('ptpTakeBackup() ipo',    function_exists('ptpTakeBackup'));
// Hakuna njia ya kuandika kwenye router bado - hili ni kwa makusudi.
jaribu('whitelist ina /print PEKEE',
       count(array_filter(PTP_READ_ONLY_COMMANDS,
             fn($c) => substr($c, -6) !== '/print')) === 0);

kikundi('Backup: ptpConfigSnapshot() - njia halisi ya API');

/* RouterOS HAIRUDISHI /export kupitia API (imethibitishwa kwenye
 * 7.23.2 halisi: safu tupu, bila kosa). Snapshot inajengwa kutoka
 * /print badala yake. */
class ApiYaSnapshot {
    public $connected = true;
    private $data;
    public $zilizoombwa = [];
    public function __construct(array $data) { $this->data = $data; }
    public function comm($amri, $args = []) {
        $this->zilizoombwa[] = $amri;
        return $this->data[$amri] ?? [];
    }
}

$msingi = [
    '/system/identity/print' => [['name' => 'HUB-1']],
    '/ip/address/print'      => [['.id' => '*1', 'address' => '10.64.1.1/30', 'interface' => 'wlan1'],
                                 ['.id' => '*2', 'address' => '10.128.1.1/24', 'interface' => 'bridge']],
    '/ip/route/print'        => [['.id' => '*A', 'dst-address' => '0.0.0.0/0', 'gateway' => '10.64.1.2']],
    '/interface/print'       => [['.id' => '*1', 'name' => 'wlan1', 'type' => 'wlan',
                                  'rx-byte' => '1000', 'tx-byte' => '2000', 'fp-rx-byte' => '9']],
    '/queue/simple/print'    => [['.id' => '*Q', 'name' => 'site-a-3', 'max-limit' => '25M/50M',
                                  'bytes' => '55555', 'rate' => '1200']],
];

$api  = new ApiYaSnapshot($msingi);
$snap = ptpConfigSnapshot($api);
jaribu('snapshot inatengenezwa', is_string($snap) && $snap !== '');
jaribu('ina anwani', str_contains($snap, '10.64.1.1/30'));
jaribu('ina route', str_contains($snap, 'dst-address=0.0.0.0/0'));
jaribu('ina queue', str_contains($snap, 'site-a-3'));

/* HILI ndilo jaribio muhimu: kaunta za trafiki zinabadilika kila
 * sekunde. Zikiingia kwenye snapshot, snapshot mbili za router
 * ILEILE isiyobadilika zingeonekana tofauti, na lango la andiko
 * lingefungwa MILELE. */
jaribu('rx-byte imeondolewa',    !str_contains($snap, 'rx-byte'));
jaribu('tx-byte imeondolewa',    !str_contains($snap, 'tx-byte'));
jaribu('fp-rx-byte imeondolewa', !str_contains($snap, 'fp-rx-byte'));
jaribu('bytes ya queue imeondolewa', !str_contains($snap, 'bytes=55555'));
jaribu('rate imeondolewa',       !str_contains($snap, 'rate=1200'));

// Kaunta zikibadilika, snapshot LAZIMA ibaki ileile.
$badili = $msingi;
$badili['/interface/print'][0]['rx-byte']    = '999999999';
$badili['/interface/print'][0]['fp-rx-byte'] = '888888888';
$badili['/queue/simple/print'][0]['bytes']   = '777777777';
$snap2 = ptpConfigSnapshot(new ApiYaSnapshot($badili));
jaribu('kaunta zikibadilika snapshot HAIBADILIKI', $snap === $snap2);
jaribu('na diff inakubali',
       ptpConfigDiff($snap, $snap2)['imebadilika'] === false);

// Mabadiliko YA KWELI lazima yaonekane.
$kweli = $msingi;
$kweli['/ip/address/print'][0]['address'] = '10.64.9.9/30';
$snap3 = ptpConfigSnapshot(new ApiYaSnapshot($kweli));
jaribu('mabadiliko halisi YANAONEKANA', $snap !== $snap3);
jaribu('na diff inayaona', ptpConfigDiff($snap, $snap3)['imebadilika'] === true);

// Mpangilio wa RouterOS hautegemewi - snapshot lazima ipange yenyewe.
$pangwa = $msingi;
$pangwa['/ip/address/print'] = array_reverse($pangwa['/ip/address/print']);
jaribu('mpangilio tofauti kutoka router hautoi snapshot tofauti',
       ptpConfigSnapshot(new ApiYaSnapshot($pangwa)) === $snap);

// Router isiyotoa kitu siyo "backup tupu" - ni hitilafu.
jaribu('router tupu inarudisha null', ptpConfigSnapshot(new ApiYaSnapshot([])) === null);
jaribu('API isiyounganishwa inarudisha null',
       ptpConfigSnapshot(new ApiYaKuigiza(null)) === null);

// Snapshot haipaswi kuomba amri yoyote isiyo kwenye whitelist.
$api2 = new ApiYaSnapshot($msingi);
ptpConfigSnapshot($api2);
jaribu('amri zote zilizoombwa ziko kwenye whitelist',
       count(array_diff($api2->zilizoombwa, PTP_READ_ONLY_COMMANDS)) === 0);
jaribu('na zote zinaishia /print',
       count(array_filter($api2->zilizoombwa, fn($a) => substr($a, -6) !== '/print')) === 0);

kikundi('Backup: safu za dynamic haziingii kwenye snapshot');

/* Kwenye router halisi (10.60.0.16) route ZOTE na queue ZOTE zilikuwa
 * dynamic - queue za hotspot huzaliwa kila mteja anapoingia. Zikiingia
 * kwenye snapshot, lango la andiko lingefunguka na kufungwa kila mteja
 * anapoungana au kutoka. */
$na_dynamic = [
    '/system/identity/print' => [['name' => 'HUB-1']],
    '/ip/address/print'      => [['.id' => '*1', 'address' => '10.64.1.1/30', 'dynamic' => 'false'],
                                 ['.id' => '*9', 'address' => '192.168.1.50/24', 'dynamic' => 'true']],
    '/ip/route/print'        => [['.id' => '*A', 'dst-address' => '10.0.0.0/8', 'dynamic' => 'false'],
                                 ['.id' => '*B', 'dst-address' => '0.0.0.0/0', 'dynamic' => 'true']],
    '/interface/print'       => [['.id' => '*1', 'name' => 'wlan1', 'dynamic' => 'false'],
                                 ['.id' => '*2', 'name' => 'ether1', 'dynamic' => 'false'],
                                 ['.id' => '*3', 'name' => 'ether2', 'dynamic' => 'false']],
    '/queue/simple/print'    => [['.id' => '*Q', 'name' => 'site-a-3', 'dynamic' => 'false'],
                                 ['.id' => '*R', 'name' => 'hotspot-mteja-1', 'dynamic' => 'true']],
];
$sn = ptpConfigSnapshot(new ApiYaSnapshot($na_dynamic));
jaribu('snapshot imetengenezwa', is_string($sn));
jaribu('anwani ya static ipo',   str_contains($sn, '10.64.1.1/30'));
jaribu('anwani ya DHCP HAIPO',   !str_contains($sn, '192.168.1.50/24'));
jaribu('route ya static ipo',    str_contains($sn, '10.0.0.0/8'));
jaribu('route ya dynamic HAIPO', !str_contains($sn, 'dst-address=0.0.0.0/0'));
jaribu('queue yetu ipo',         str_contains($sn, 'site-a-3'));
jaribu('queue ya hotspot HAIPO', !str_contains($sn, 'hotspot-mteja-1'));

/* Mteja akiingia au kutoka, snapshot HAIPASWI kubadilika. */
$mteja_ameingia = $na_dynamic;
$mteja_ameingia['/queue/simple/print'][] =
    ['.id' => '*S', 'name' => 'hotspot-mteja-2', 'dynamic' => 'true'];
$mteja_ameingia['/ip/route/print'][] =
    ['.id' => '*C', 'dst-address' => '10.5.5.0/24', 'dynamic' => 'true'];
jaribu('mteja akiingia snapshot HAIBADILIKI',
       ptpConfigSnapshot(new ApiYaSnapshot($mteja_ameingia)) === $sn);

$mteja_ametoka = $na_dynamic;
array_pop($mteja_ametoka['/queue/simple/print']);
array_pop($mteja_ametoka['/ip/route/print']);
jaribu('mteja akitoka snapshot HAIBADILIKI',
       ptpConfigSnapshot(new ApiYaSnapshot($mteja_ametoka)) === $sn);

// Lakini queue YETU ikibadilika, LAZIMA ionekane
$yetu_imebadilika = $na_dynamic;
$yetu_imebadilika['/queue/simple/print'][0]['max-limit'] = '10M/20M';
jaribu('mabadiliko ya queue YETU yanaonekana',
       ptpConfigSnapshot(new ApiYaSnapshot($yetu_imebadilika)) !== $sn);
