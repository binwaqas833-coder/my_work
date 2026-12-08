<?php
/**
 * test_ptp_metrics.php — Hatua ya 2 ya PtP
 * ---------------------------------------------------------------------
 * Inajaribu hesabu za vipimo. Hizi ni sehemu inayoweza kutoa namba
 * ZISIZO SAHIHI KIMYAKIMYA - chati itaonekana nzuri wakati maudhui
 * yake ni uongo. Kwa hiyo zinajaribiwa, hazikubaliwi kwa kuangalia.
 *
 * Inaendeshwa na tests/run.php, na pia moja kwa moja:
 *   php tests/test_ptp_metrics.php
 * ---------------------------------------------------------------------
 */

require_once __DIR__ . '/../ptp_router_helper.php';

// Inapoendeshwa kupitia tests/run.php, tally ni YA RUN.PHP - siyo yetu.
// jaribu() ni kifuniko chembamba kinachopeleka kwa thibitisha() ya
// mkimbiaji, ili majaribio haya yahesabiwe kwenye jumla moja. Yakiendeshwa
// moja kwa moja, kuna mbadala hapa chini.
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

kikundi('PtP: ptpParseSignal()');

jaribu('signal ya kawaida "-62"',            ptpParseSignal('-62') === -62);
jaribu('signal na MCS "-62@MCS-7"',          ptpParseSignal('-62@MCS-7') === -62);
jaribu('signal "-78@HT20-6"',                ptpParseSignal('-78@HT20-6') === -78);
jaribu('tupu -> null',                       ptpParseSignal('') === null);
jaribu('maandishi -> null',                  ptpParseSignal('n/a') === null);
// Mipaka: dBm halali ni -120..0. Kitu kingine ni kosa la kusoma, siyo data.
jaribu('0 dBm inakubaliwa (mpaka)',          ptpParseSignal('0') === 0);
jaribu('-120 inakubaliwa (mpaka)',           ptpParseSignal('-120') === -120);
jaribu('-121 inakataliwa',                   ptpParseSignal('-121') === null);
jaribu('+5 inakataliwa',                     ptpParseSignal('5') === null);
// MUHIMU: "-62" ikija kama sehemu ya kitu kingine, namba ya KWANZA ndiyo signal
jaribu('inachukua namba ya kwanza',          ptpParseSignal('-62@MCS-7, -70') === -62);

kikundi('PtP: ptpPingHost()');

jaribu('IP batili -> [null,null]',           ptpPingHost('siyo-ip') === [null, null]);
jaribu('injection inakataliwa',              ptpPingHost('127.0.0.1; rm -rf /') === [null, null]);
[$lat, $loss] = ptpPingHost('127.0.0.1');
jaribu('localhost: latency ni namba',        is_float($lat) && $lat >= 0);
jaribu('localhost: upotevu ni 0%',           $loss === 0.0);
// 192.0.2.0/24 ni TEST-NET-1 (RFC 5737) - haipatikani kwa makusudi
[$lat2, $loss2] = ptpPingHost('192.0.2.1');
jaribu('anwani isiyofikika: upotevu 100%',   $loss2 === 100.0 || $loss2 === null);

kikundi('PtP: ptpThroughput() — hesabu ya kasi');

/**
 * Mfano wa connection: inarudisha bucket ya "zamani" tuliyoiweka.
 * Hatuhitaji database halisi kujaribu hesabu.
 */
function fakeConn(?array $prev) {
    return new class($prev) {
        private $prev;
        public function __construct($p) { $this->prev = $p; }
        public function prepare($sql) {
            return new class($this->prev) {
                private $prev;
                public function __construct($p) { $this->prev = $p; }
                public function bind_param(...$a) { return true; }
                public function execute() { return true; }
                public function close() { return true; }
                public function get_result() {
                    return new class($this->prev) {
                        private $prev;
                        public function __construct($p) { $this->prev = $p; }
                        public function fetch_assoc() { return $this->prev; }
                    };
                }
            };
        }
    };
}

$sasa = '2026-12-08 10:05:00';

// Hakuna bucket iliyopita -> hakuna kasi. Mzunguko wa kwanza.
jaribu('mzunguko wa kwanza -> [null,null]',
    ptpThroughput(fakeConn(null), 1, $sasa, 1000, 2000) === [null, null]);

// Counters tupu -> hakuna kasi
jaribu('counters tupu -> [null,null]',
    ptpThroughput(fakeConn(['bucket_start' => '2026-12-08 10:00:00',
                            'tx_bytes' => 0, 'rx_bytes' => 0]), 1, $sasa, null, null) === [null, null]);

// Hesabu halisi: bytes milioni 75 kwa sekunde 300 = 2 Mbps
//   75,000,000 bytes * 8 = 600,000,000 bits / 300s = 2,000,000 bps = 2 Mbps
[$tx, $rx] = ptpThroughput(
    fakeConn(['bucket_start' => '2026-12-08 10:00:00', 'tx_bytes' => 0, 'rx_bytes' => 0]),
    1, $sasa, 75000000, 37500000);
jaribu('75 MB / 300s = 2.00 Mbps',           $tx === 2.0);
jaribu('37.5 MB / 300s = 1.00 Mbps',         $rx === 1.0);

// Counter imerudi nyuma (router imewashwa upya) -> NULL, SIYO namba hasi.
// MUHIMU: upande mmoja ukirudi nyuma, upande MWINGINE bado unahesabiwa -
// kupoteza vipimo vyote viwili kwa sababu kimoja kimeharibika ni kupoteza
// data bure.
[$tx2, $rx2] = ptpThroughput(
    fakeConn(['bucket_start' => '2026-12-08 10:00:00', 'tx_bytes' => 999999999, 'rx_bytes' => 0]),
    1, $sasa, 1000, 75000000);
jaribu('counter imerudi nyuma -> null',      $tx2 === null);
jaribu('upande mwingine bado unahesabiwa',   $rx2 === 2.0);

// Trafiki NDOGO SANA inakuwa 0.00 Mbps, siyo null. Hii ni sahihi:
// kwa kipimo cha Mbps, kbps 2.7 NI sifuri - lakini "0.00" ina maana
// "tulipima, ni kidogo", tofauti na null ambayo ina maana "hatujapima".
// Chati inatofautisha hizo mbili: 0.00 ni nukta, null ni pengo.
[$tx3, ] = ptpThroughput(
    fakeConn(['bucket_start' => '2026-12-08 10:00:00', 'tx_bytes' => 0, 'rx_bytes' => 0]),
    1, $sasa, 100000, 0);
jaribu('trafiki ndogo -> 0.00, SIYO null',   $tx3 === 0.0 && $tx3 !== null);

// Pengo kubwa mno (poller ilikuwa imezimwa saa 2) -> hakuna wastani wa kupotosha
jaribu('pengo > mara 4 ya bucket -> null',
    ptpThroughput(fakeConn(['bucket_start' => '2026-12-08 08:00:00',
                            'tx_bytes' => 0, 'rx_bytes' => 0]), 1, $sasa, 10000000, 10000000)
    === [null, null]);

// Muda wa nyuma / sawa -> hakuna kugawanya kwa sifuri
jaribu('bucket ile ile -> null (hakuna /0)',
    ptpThroughput(fakeConn(['bucket_start' => $sasa, 'tx_bytes' => 0, 'rx_bytes' => 0]),
                  1, $sasa, 1000, 1000) === [null, null]);

kikundi('PtP: kinga ya kusoma pekee');

class JaribioAPI {
    public $connected = true;
    public $zilizotumwa = [];
    public function comm($c, $a = []) { $this->zilizotumwa[] = $c; return [['x' => 1]]; }
}
$api = new JaribioAPI();

foreach (['/interface/print', '/ip/address/print', '/ip/route/print',
          '/interface/wireless/registration-table/print'] as $ok) {
    jaribu("inaruhusu $ok", ptpRouterRead($api, $ok) !== null);
}
foreach (['/ip/address/add', '/ip/address/remove', '/ip/address/set',
          '/system/reboot', '/system/reset-configuration',
          '/interface/wireless/set', '/ip/firewall/nat/add',
          '/ip/route/add', '/user/add', '/file/remove'] as $mbaya) {
    jaribu("inakataa $mbaya", ptpRouterRead($api, $mbaya) === null);
}
jaribu('amri 4 PEKEE zilifika router', count($api->zilizotumwa) === 4);

kikundi('PtP: kanuni ya tunnel moja kwa hub');

jaribu('hub bila tunnel inakataliwa',        ptpValidateNodeRole('hub', null, null) !== null);
jaribu('hub na tunnel inakubaliwa',          ptpValidateNodeRole('hub', 5, null) === null);
jaribu('hub inayofikiwa kupitia node nyingine inakataliwa',
                                             ptpValidateNodeRole('hub', 5, 9) !== null);
jaribu('edge na tunnel inakataliwa',         ptpValidateNodeRole('edge', 5, 1) !== null);
jaribu('edge bila hub inakataliwa',          ptpValidateNodeRole('edge', null, null) !== null);
jaribu('edge kupitia hub inakubaliwa',       ptpValidateNodeRole('edge', null, 1) === null);
jaribu('relay na tunnel inakataliwa',        ptpValidateNodeRole('relay', 5, 1) !== null);
jaribu('relay kupitia hub inakubaliwa',      ptpValidateNodeRole('relay', null, 1) === null);
