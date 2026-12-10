<?php
/**
 * tests/test_router_safety.php — ulinzi wa kuandika kwenye router
 * Majaribio haya yalirithiwa kutoka kazi ya PtP iliyoondolewa; kanuni
 * wanazolinda hazikuwa za PtP, ni za usalama wa router kwa ujumla.
 */
$ROOT = dirname(__DIR__);
require_once $ROOT . '/router_safety.php';

kikundi('Usalama: whitelist ya kusoma');

thibitisha(count(array_filter(RTR_READ_ONLY_COMMANDS,
    fn($c) => substr($c, -6) !== '/print')) === 0,
    'KILA amri ya kusoma inaishia /print');

class ApiSomaFeki {
    public $connected = true;
    public array $ziliomba = [];
    private $d;
    public function __construct($d = []) { $this->d = $d; }
    public function comm($amri, $args = []) { $this->ziliomba[] = $amri; return $this->d[$amri] ?? []; }
}
$api = new ApiSomaFeki();
thibitisha(rtrRead($api, '/system/reboot') === null, 'reboot imekataliwa');
thibitisha(rtrRead($api, '/ip/firewall/filter/print') === null, 'amri isiyo kwenye orodha imekataliwa');
thibitisha(rtrRead($api, '/ip/address/print') !== null, 'amri ya orodha inapita');
thibitisha(count($api->ziliomba) === 1, 'zilizokataliwa HAZIKUFIKA kwenye router');

kikundi('Usalama: snapshot - kila kinachobadilika chenyewe kimeondolewa');

class ApiSnapFeki {
    public $connected = true;
    private $d;
    public function __construct($d) { $this->d = $d; }
    public function comm($amri, $args = []) { return $this->d[$amri] ?? []; }
}
$msingi = [
    '/system/identity/print' => [['name' => 'R1']],
    '/ip/address/print' => [['.id'=>'*1','address'=>'10.64.1.1/30','dynamic'=>'false'],
                            ['.id'=>'*9','address'=>'192.168.1.5/24','dynamic'=>'true']],
    '/ip/route/print'   => [['.id'=>'*A','dst-address'=>'10.0.0.0/8','dynamic'=>'false'],
                            ['.id'=>'*B','dst-address'=>'0.0.0.0/0','dynamic'=>'true']],
    '/interface/print'  => [['.id'=>'*1','name'=>'ether1','dynamic'=>'false',
                             'rx-byte'=>'111','tx-byte'=>'222','fp-rx-byte'=>'333',
                             'running'=>'true'],
                            ['.id'=>'*2','name'=>'ether2','dynamic'=>'false'],
                            ['.id'=>'*3','name'=>'ether3','dynamic'=>'false'],
                            ['.id'=>'*4','name'=>'ether4','dynamic'=>'false']],
    '/queue/simple/print' => [['.id'=>'*Q','name'=>'yetu','dynamic'=>'false'],
                              ['.id'=>'*R','name'=>'hotspot-mteja','dynamic'=>'true']],
];
$s = rtrConfigSnapshot(new ApiSnapFeki($msingi));
thibitisha(is_string($s) && $s !== '', 'snapshot imetengenezwa');

/* Mtego huu umejirudia MARA TATU kwenye mradi huu. Kila kipimo hapa
 * chini kinalinda sura moja yake. */
thibitisha(!str_contains($s, 'rx-byte'),    'kaunta rx-byte imeondolewa');
thibitisha(!str_contains($s, 'fp-rx-byte'), 'kaunta fp-rx-byte imeondolewa');
thibitisha(!str_contains($s, 'running='),   'hali ya link (running) imeondolewa');
thibitisha(!str_contains($s, '192.168.1.5/24'), 'anwani ya DHCP (dynamic) imeondolewa');
thibitisha(!str_contains($s, 'dst-address=0.0.0.0/0'), 'route ya dynamic imeondolewa');
thibitisha(!str_contains($s, 'hotspot-mteja'), 'queue ya hotspot (dynamic) imeondolewa');
thibitisha(str_contains($s, '10.64.1.1/30'), 'anwani ya static IPO');
thibitisha(str_contains($s, 'yetu'),         'queue yetu IPO');

// Kaunta zikisonga, snapshot LAZIMA ibaki ileile.
$k = $msingi;
$k['/interface/print'][0]['rx-byte']    = '999999';
$k['/interface/print'][0]['fp-rx-byte'] = '888888';
$k['/interface/print'][0]['running']    = 'false';
thibitisha(rtrConfigSnapshot(new ApiSnapFeki($k)) === $s,
    'kaunta na hali zikibadilika snapshot HAIBADILIKI');

// Mteja wa hotspot akiingia au kutoka, snapshot HAIBADILIKI.
$h = $msingi;
$h['/queue/simple/print'][] = ['.id'=>'*T','name'=>'hotspot-mpya','dynamic'=>'true'];
thibitisha(rtrConfigSnapshot(new ApiSnapFeki($h)) === $s,
    'mteja wa hotspot akiingia snapshot HAIBADILIKI');

// Lakini config ya kweli ikibadilika, LAZIMA ionekane.
$c = $msingi;
$c['/ip/address/print'][0]['address'] = '10.99.9.9/30';
thibitisha(rtrConfigSnapshot(new ApiSnapFeki($c)) !== $s, 'mabadiliko ya kweli YANAONEKANA');

// Mpangilio kutoka router hautegemewi.
$p = $msingi;
$p['/ip/address/print'] = array_reverse($p['/ip/address/print']);
thibitisha(rtrConfigSnapshot(new ApiSnapFeki($p)) === $s, 'mpangilio tofauti si mabadiliko');

thibitisha(rtrConfigSnapshot(new ApiSnapFeki([])) === null, 'router tupu = null, siyo "backup tupu"');

kikundi('Usalama: diff');

thibitisha(rtrConfigDiff($s, $s)['imebadilika'] === false, 'sawa na yenyewe = hakuna mabadiliko');
$d = rtrConfigDiff("a\nb\nc", "a\nx\nc");
thibitisha($d['imebadilika'] === true, 'mabadiliko yanaonekana');
thibitisha(count($d['ondolewa']) === 1 && count($d['ongezwa']) === 1, 'mstari mmoja kila upande');

kikundi('Usalama: kuchuja jina la interface');

/* Aina ya kurudisha SIYO ?string kwa makusudi: PHP kwenye hali dhaifu
 * hubadilisha false kuwa "", jambo lililofanya ukaguzi huu usifanye
 * kazi kabisa kwa muda mrefu. */
thibitisha(rtrChujaIface('wlan1; /system reboot') === false, 'jina lenye amri linakataliwa');
thibitisha(rtrChujaIface('bad name!') !== '', 'false siyo tungo tupu');
linganisha('sfp-sfpplus1', rtrChujaIface('sfp-sfpplus1'), 'jina halali linapita');
thibitisha(rtrChujaIface('  ') === null, 'tupu ni null');
