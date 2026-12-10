<?php
/**
 * tests/test_ppp.php — PPPoE: hesabu na uthibitisho (bila database)
 */
$ROOT = dirname(__DIR__);
require_once $ROOT . '/ppp_helper.php';

kikundi('PPPoE: mzunguko na siku');

linganisha(1,   pppSikuZaMzunguko('daily'),     'daily = siku 1');
linganisha(7,   pppSikuZaMzunguko('weekly'),    'weekly = siku 7');
linganisha(30,  pppSikuZaMzunguko('monthly'),   'monthly = siku 30');
linganisha(90,  pppSikuZaMzunguko('quarterly'), 'quarterly = siku 90');
linganisha(365, pppSikuZaMzunguko('annual'),    'annual = siku 365');
linganisha(45,  pppSikuZaMzunguko('custom', 45),'custom hutumia siku zilizowekwa');
linganisha(1,   pppSikuZaMzunguko('custom', 0), 'custom 0 haiwezi kuwa chini ya 1');

kikundi('PPPoE: bei');

linganisha(15000.0, pppBeiYaMteja(null, null, 15000.0), 'bei ya plan inapotumika');
linganisha(12000.0, pppBeiYaMteja(null, 12000.0, 15000.0), 'ofa inashinda bei ya kawaida');
linganisha(5000.0,  pppBeiYaMteja(5000.0, 12000.0, 15000.0), 'bei maalum inashinda zote');
linganisha(0.0,     pppBeiYaMteja(null, null, null), 'bila bei yoyote ni 0');
// Bei maalum ya 0 ni halali: mteja wa bure (ndugu, ofa).
linganisha(0.0, pppBeiYaMteja(0.0, 12000.0, 15000.0), 'bei maalum 0 ni halali, siyo "hakuna"');

kikundi('PPPoE: kiasi kwa siku zinazonunuliwa');

linganisha(30000, pppKiasiKwaSiku(30000, 30, 30), 'siku kamili = bei kamili');
linganisha(15000, pppKiasiKwaSiku(30000, 30, 15), 'nusu mwezi = nusu bei');
linganisha(1000,  pppKiasiKwaSiku(30000, 30, 1),  'siku moja');
linganisha(90000, pppKiasiKwaSiku(90000, 90, 90), 'robo mwaka kamili');
// Kupandisha juu: senti zilizopotea ni hasara ya reseller, siyo faida ya mteja.
linganisha(3334,  pppKiasiKwaSiku(10000, 30, 10), 'inapandishwa juu, siyo chini');

kikundi('PPPoE: paid_until - KANUNI MUHIMU KULIKO ZOTE');

/* Mteja aliyeisha muda huanzia SASA. */
$sasa = '2026-12-09 12:00:00';
linganisha('2027-01-08 12:00:00',
    pppPaidUntilMpya('2026-12-01 12:00:00', 30, $sasa),
    'aliyeisha muda huanzia leo');

/* Mteja ALIYE BADO NA SIKU huongezewa JUU ya mwisho wake uliopo.
 * Hili ndilo jambo ambalo mifumo mingi hukosea: kuanzia leo
 * kungemnyang'anya siku alizolipia, na anayelipa MAPEMA ndiye
 * angeadhibiwa zaidi. */
linganisha('2027-01-19 12:00:00',
    pppPaidUntilMpya('2026-12-20 12:00:00', 30, $sasa),
    'ALIYE NA SIKU huongezewa juu ya zilizopo, siyo kuanzia leo');

linganisha('2027-01-08 12:00:00',
    pppPaidUntilMpya(null, 30, $sasa), 'mteja mpya huanzia leo');
linganisha('2027-01-08 12:00:00',
    pppPaidUntilMpya('', 30, $sasa), 'tungo tupu ni sawa na mpya');

/* Mteja anayelipa mapema HAPASWI kupoteza hata siku moja. */
$mapema = pppPaidUntilMpya('2026-12-25 12:00:00', 30, $sasa);
$kuchelewa = pppPaidUntilMpya('2026-12-09 12:00:00', 30, $sasa);
thibitisha(strtotime($mapema) > strtotime($kuchelewa),
    'anayelipa MAPEMA anapata muda ZAIDI, siyo kuadhibiwa');

kikundi('PPPoE: kuisha muda');

thibitisha(pppAmeisha('2026-12-01 00:00:00', $sasa) === true,  'tarehe iliyopita = ameisha');
thibitisha(pppAmeisha('2026-12-20 00:00:00', $sasa) === false, 'tarehe ijayo = bado yupo');
thibitisha(pppAmeisha(null, $sasa) === false, 'NULL = bila kikomo, hajaisha');
thibitisha(pppAmeisha('', $sasa) === false,   'tupu = bila kikomo');
thibitisha(pppAmeisha($sasa, $sasa) === true, 'sawasawa na sasa = ameisha');

kikundi('PPPoE: kuchuja MAC');

linganisha('AA:BB:CC:DD:EE:FF', pppChujaMac('aa:bb:cc:dd:ee:ff'), 'herufi ndogo zinapandishwa');
linganisha('AA:BB:CC:DD:EE:FF', pppChujaMac('AA-BB-CC-DD-EE-FF'), 'mstari unakubalika');
linganisha('AA:BB:CC:DD:EE:FF', pppChujaMac('AABB.CCDD.EEFF'),    'nukta inakubalika');
linganisha('AA:BB:CC:DD:EE:FF', pppChujaMac('AABBCCDDEEFF'),      'bila kitenganishi');
thibitisha(pppChujaMac('') === null,   'tupu ni null (hakuna MAC)');
thibitisha(pppChujaMac('  ') === null, 'nafasi tu ni null');

/* Anwani ya mtaani kwenye uwanja wa MAC ingeenda kwenye router kama
 * caller-id na kuzuia KILA jaribio la mteja kuingia, kimyakimya. */
thibitisha(pppChujaMac('Kinyasini, Zanzibar') === false, 'anwani ya mtaani INAKATALIWA');
thibitisha(pppChujaMac('AA:BB:CC:DD:EE') === false,      'MAC fupi inakataliwa');
thibitisha(pppChujaMac('ZZ:BB:CC:DD:EE:FF') === false,   'herufi zisizo hex zinakataliwa');
thibitisha(pppChujaMac('AA:BB:CC:DD:EE:FF:00') === false,'MAC ndefu inakataliwa');

kikundi('PPPoE: kuchuja jina la kuingia');

linganisha('mteja_01', pppChujaUsername('mteja_01'), 'jina la kawaida linapita');
linganisha('a.b@c-d', pppChujaUsername('a.b@c-d'),   'nukta, @ na mstari vinakubalika');
thibitisha(pppChujaUsername('') === null,            'tupu ni null');
thibitisha(pppChujaUsername('ab') === false,         'fupi mno inakataliwa');
thibitisha(pppChujaUsername('mteja 01') === false,   'nafasi inakataliwa');
thibitisha(pppChujaUsername('mteja";/system reboot') === false, 'jaribio la amri linakataliwa');
thibitisha(pppChujaUsername(str_repeat('a', 65)) === false, 'ndefu mno inakataliwa');

kikundi('PPPoE: kuchuja rate-limit');

linganisha('5M/10M', pppChujaRateLimit('5M/10M'), 'mfumo wa kawaida');
linganisha('512k/1M', pppChujaRateLimit('512k/1M'), 'k na M vinachanganyika');
thibitisha(pppChujaRateLimit('') === null,        'tupu ni null');
thibitisha(pppChujaRateLimit('haraka') === false, 'maneno yanakataliwa');
thibitisha(pppChujaRateLimit('5M') === false,     'bila mgawanyiko inakataliwa');

kikundi('PPPoE: lango la kuandika');

/* Orodha ya amri za kuandika ni FUPI na ya mkono. Jaribio hili
 * linagundua mtu akiongeza amri hatari bila kufikiri. */
linganisha(7, count(PPP_WRITE_COMMANDS), 'amri za kuandika ni 7 tu');
thibitisha(count(array_filter(PPP_WRITE_COMMANDS,
    fn($c) => !str_starts_with($c, '/ppp/'))) === 0,
    'kila amri ya kuandika ni ya /ppp/ pekee');
thibitisha(!in_array('/system/reboot', PPP_WRITE_COMMANDS, true), 'reboot haipo');
thibitisha(!in_array('/system/reset-configuration', PPP_WRITE_COMMANDS, true), 'reset haipo');

class ApiPppFeki {
    public $connected = true;
    public array $ziliomba = [];
    public function comm($amri, $args = []) { $this->ziliomba[] = $amri; return []; }
}
$api = new ApiPppFeki();
thibitisha(pppRouterWrite($api, '/system/reboot') === null, 'reboot imekataliwa');
thibitisha(pppRouterWrite($api, '/ip/address/add') === null, '/ip/ imekataliwa');
thibitisha(pppRouterWrite($api, '/ppp/secret/add', ['name' => 'x']) !== null, '/ppp/secret/add inapita');
thibitisha(count($api->ziliomba) === 1, 'amri zilizokataliwa HAZIKUFIKA kwenye router');

kikundi('PPPoE: nenosiri HALIINGII kwenye backup');

thibitisha(in_array('password', PPP_SNAPSHOT_SIRI, true),
    'password iko kwenye orodha ya siri');

class ApiPppSnap {
    public $connected = true;
    private $d;
    public function __construct($d) { $this->d = $d; }
    public function comm($amri, $args = []) { return $this->d[$amri] ?? []; }
}
$data = [
    '/system/identity/print' => [['name' => 'R1']],
    '/interface/print'       => [['.id' => '*1', 'name' => 'ether1'],
                                 ['.id' => '*2', 'name' => 'ether2'],
                                 ['.id' => '*3', 'name' => 'ether3'],
                                 ['.id' => '*4', 'name' => 'ether4']],
    '/ppp/secret/print'      => [['.id' => '*S', 'name' => 'mteja1',
                                  'password' => 'SIRI-YA-MTEJA', 'profile' => 'home10']],
    '/ppp/profile/print'     => [['.id' => '*P', 'name' => 'home10', 'rate-limit' => '5M/10M']],
];
$snap = pppConfigSnapshot(new ApiPppSnap($data));
thibitisha(is_string($snap) && $snap !== '', 'snapshot imetengenezwa');
thibitisha(str_contains($snap, 'mteja1'),  'jina la mteja lipo (tunahitaji kujua secret ipo)');
thibitisha(str_contains($snap, 'home10'),  'profile ipo');
thibitisha(!str_contains($snap, 'SIRI-YA-MTEJA'), 'NENOSIRI HALIPO kwenye backup');
thibitisha(!str_contains($snap, 'password='),     'hata ufunguo wa password haupo');

// Nenosiri likibadilika pekee, snapshot haipaswi kuona mabadiliko -
// na hilo ni sawa: backup si pa kuhifadhi siri za wateja.
$data2 = $data;
$data2['/ppp/secret/print'][0]['password'] = 'NENOSIRI-JINGINE';
thibitisha(pppConfigSnapshot(new ApiPppSnap($data2)) === $snap,
    'kubadilisha nenosiri hakubadilishi backup');

// Lakini profile ya mteja ikibadilika, LAZIMA ionekane.
$data3 = $data;
$data3['/ppp/secret/print'][0]['profile'] = 'home20';
thibitisha(pppConfigSnapshot(new ApiPppSnap($data3)) !== $snap,
    'kubadilisha profile ya mteja KUNAONEKANA');
