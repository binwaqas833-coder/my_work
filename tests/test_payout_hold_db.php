<?php
/**
 * tests/test_payout_hold_db.php — kizuizi cha cash-out: majaribio ya DATABASE
 * ------------------------------------------------------------------
 * Haya yanathibitisha TABIA, siyo muundo wa code: yanaendesha
 * requestRouterPayout() na sendPayoutToGateway() HALISI dhidi ya
 * MySQL halisi, na jedwali halisi za fedha.
 *
 * Matumizi (hayakimbii bila hii):
 *   HOLD_TEST_DB=tech5g_hold_test HOLD_TEST_USER=root \
 *     php tests/run.php
 *
 * ⚠️ Jina la database LAZIMA liwe na "test". Kinga hii ipo ili
 * jaribio lisiweze kufutа data ya production kwa bahati mbaya.
 * ------------------------------------------------------------------
 */

$DB_NAME = getenv('HOLD_TEST_DB') ?: '';

if ($DB_NAME === '') {
    kikundi('HOLD DB: majaribio ya muunganisho (yameachwa)');
    thibitisha(true, 'HOLD_TEST_DB haijawekwa - majaribio ya database yameachwa');
    return;
}
if (!str_contains(strtolower($DB_NAME), 'test')) {
    kikundi('HOLD DB: majaribio ya muunganisho');
    thibitisha(false, "KATAA: jina la DB \"{$DB_NAME}\" halina \"test\"");
    return;
}

$ROOT = dirname(__DIR__);
$conn = new mysqli(getenv('HOLD_TEST_HOST') ?: '127.0.0.1',
                   getenv('HOLD_TEST_USER') ?: 'root',
                   getenv('HOLD_TEST_PASS') ?: '',
                   $DB_NAME);
$conn->set_charset('utf8mb4');

// ── Jedwali za fedha (muundo unaolingana na production) ──
$conn->query("CREATE TABLE IF NOT EXISTS users (
    id INT PRIMARY KEY, username VARCHAR(100) NOT NULL,
    role ENUM('user','admin') NOT NULL DEFAULT 'user',
    status VARCHAR(20) NOT NULL DEFAULT 'approved',
    balance DECIMAL(10,2) NOT NULL DEFAULT 0.00) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS mikrotik_configs (
    router_id INT PRIMARY KEY, user_id INT NOT NULL,
    router_label VARCHAR(100) NOT NULL, mikrotik_ip VARCHAR(50) NOT NULL DEFAULT '',
    trial_enabled TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS payment_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NULL,
    amount DECIMAL(10,2) NOT NULL, fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    net_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'completed',
    gateway_reference VARCHAR(64) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS payout_requests (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NULL,
    phone_number VARCHAR(20) NOT NULL, amount DECIMAL(10,2) NOT NULL,
    fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    external_id VARCHAR(30) NULL UNIQUE, gateway_uuid VARCHAR(64) NULL,
    gateway_reference VARCHAR(64) NULL,
    status ENUM('pending','approved','awaiting_approval','success','failed','rejected')
      NOT NULL DEFAULT 'pending',
    fail_reason VARCHAR(255) NULL, approved_by INT NULL, approved_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS transaction_disputes (
    transaction_id VARCHAR(50) PRIMARY KEY, user_id INT NULL, router_id INT NULL,
    net_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    anomaly_class VARCHAR(48) NOT NULL DEFAULT '',
    internal_status VARCHAR(32) NOT NULL DEFAULT '',
    gateway_status VARCHAR(32) NOT NULL DEFAULT '',
    confidence ENUM('confirmed','probable','unresolved') NOT NULL DEFAULT 'unresolved',
    evidence VARCHAR(255) NOT NULL DEFAULT '', batch_ref VARCHAR(40) NOT NULL DEFAULT '',
    detected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL,
    resolved_at DATETIME NULL, resolution VARCHAR(32) NULL,
    resolved_by INT NULL) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS error_logs (
    id INT AUTO_INCREMENT PRIMARY KEY, source VARCHAR(60) NOT NULL,
    user_id INT NULL, router_id INT NULL, message TEXT NOT NULL,
    context TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");

// Migration HALISI ya hold.
$sql = file_get_contents($ROOT . '/migrations/2026-10-30_payout_holds.sql');
foreach (array_filter(array_map('trim', explode(';', preg_replace('/^\s*--.*$/m', '', $sql)))) as $st) {
    try { $conn->query($st); } catch (Throwable $e) { /* DROP TRIGGER IF EXISTS n.k. */ }
}
foreach (['payout_holds', 'payout_hold_releases', 'payout_hold_events'] as $tb) {
    if ($conn->query("SHOW TABLES LIKE '{$tb}'")->num_rows === 0) {
        kikundi('HOLD DB: majaribio ya muunganisho');
        thibitisha(false, "migration imeshindikana: jedwali {$tb} halipo");
        return;
    }
}

// Anza safi.
$conn->query("SET FOREIGN_KEY_CHECKS=0");
foreach (['payout_hold_events', 'payout_hold_releases', 'payout_holds',
          'payout_requests', 'payment_transactions', 'transaction_disputes',
          'error_logs'] as $t) {
    $conn->query("TRUNCATE TABLE {$t}");
}
$conn->query("SET FOREIGN_KEY_CHECKS=1");

$conn->query("REPLACE INTO users (id,username,role,status) VALUES
    (2,'bin waqas','admin','approved'),
    (13,'DHAHABU','user','approved'),
    (14,'MWINGINE','user','approved')");
$conn->query("REPLACE INTO mikrotik_configs (router_id,user_id,router_label,mikrotik_ip) VALUES
    (5,13,'MAISHA SIRI','10.60.0.5'), (6,13,'KWEREKWE','10.60.0.6'),
    (7,13,'MOMBASA','10.60.0.7'),    (8,13,'JUMBI','10.60.0.8'),
    (9,14,'MWINGINE WIFI','10.60.0.9')");

// Mapato: namba zimechaguliwa ili kila jibu liwe la kuhesabika kwa mkono.
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status) VALUES
    (13,5,100000.00,2500.00, 97500.00,'completed'),
    (13,6, 10000.00, 250.00,  9750.00,'completed'),
    (13,7,205128.00,5128.00,200000.00,'completed'),
    (13,8, 51282.00,1282.00, 50000.00,'completed'),
    (13,5,  5000.00, 125.00,  4875.00,'failed'),
    (14,9, 61538.00,1538.00, 60000.00,'completed')");

// Mashakani: router 5 kidogo, router 8 YOTE.
$conn->query("INSERT INTO transaction_disputes
    (transaction_id,user_id,router_id,net_amount,confidence) VALUES
    ('D-5-1',13,5, 7500.00,'confirmed'),
    ('D-8-1',13,8,50000.00,'confirmed'),
    ('D-5-2',13,5, 9999.00,'probable')");

// Cash-out iliyokwisha tolewa kwenye router 6 (inaifanya hasi).
$conn->query("INSERT INTO payout_requests (user_id,router_id,phone_number,amount,fee_amount,status,external_id)
    VALUES (13,6,'0778681321',10000.00,1500.00,'success','PO-OLD-6')");

// balance_helper.php inaleta payout_hold_helper.php yenyewe.
// payout_helper.php HAIPAKIWI hapa kwa makusudi: inahitaji
// snippe_client.php, na jaribio la recovery lina stub ya
// snippeRequest() - function moja haiwezi kuwa na matangazo mawili
// kwenye mchakato mmoja. Njia ya kutuma inajaribiwa kwa
// tests/helpers/dispatch_probe.php kwenye mchakato wake safi.
require_once $ROOT . '/config.php';
require_once $ROOT . '/balance_helper.php';

/** Kimbia sendPayoutToGateway() HALISI kwenye mchakato safi. */
function tumaOmbiKwaMchakatoSafi(int $payout_id, int $admin_id): array
{
    $probe = __DIR__ . '/helpers/dispatch_probe.php';
    $cmd = escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' '
         . escapeshellarg((string)$payout_id) . ' ' . escapeshellarg((string)$admin_id)
         . ' 2>/dev/null';
    $out = shell_exec($cmd);
    $j = json_decode((string)$out, true);
    return is_array($j) ? $j : ['probe_raw' => $out];
}

$ADMIN = ['id' => 2,  'role' => 'admin'];
$USER  = ['id' => 13, 'role' => 'user'];
$MIN   = 5000.0;
$MAX   = 1000000.0;

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: hesabu ya salio kwa kila router');
// ══════════════════════════════════════════════════════════════════

$b = getOwnerRouterBalances($conn, 13);
$r = $b['routers'];

// router 5: net 97,500 - mashakani 7,500 = 90,000 (yaliyo 'probable' HAYAHESABIWI)
linganisha('97500.00',  number_format($r[5]['net'], 2, '.', ''),        'r5 net = 97,500');
linganisha('7500.00',   number_format($r[5]['under_review'], 2, '.', ''), 'r5 mashakani = 7,500 (probable haihesabiwi)');
linganisha('90000.00',  number_format($r[5]['verified_net'], 2, '.', ''), 'r5 verified = 90,000');
linganisha('90000.00',  number_format($r[5]['available'], 2, '.', ''),    'r5 available = 90,000');

// router 6: net 9,750 - paid 11,500 = -1,750 -> available imefungiwa 0
linganisha('11500.00',  number_format($r[6]['paid_out'], 2, '.', ''),     'r6 paid_out = 11,500 (kiasi + ada)');
linganisha('-1750.00',  number_format($r[6]['net_position'], 2, '.', ''), 'r6 net_position = -1,750 (HASI)');
linganisha('0.00',      number_format($r[6]['available'], 2, '.', ''),    'r6 available = 0 (imefungiwa, HAIENDI HASI)');

// router 7: safi
linganisha('200000.00', number_format($r[7]['available'], 2, '.', ''),    'r7 available = 200,000');

// router 8: mashakani YOTE -> entitlement 0
linganisha('50000.00',  number_format($r[8]['net'], 2, '.', ''),          'r8 net = 50,000');
linganisha('50000.00',  number_format($r[8]['under_review'], 2, '.', ''), 'r8 mashakani = 50,000');
linganisha('0.00',      number_format($r[8]['verified_net'], 2, '.', ''), 'r8 verified = 0 - pesa yote ina mashaka');
linganisha('0.00',      number_format($r[8]['available'], 2, '.', ''),    'r8 available = 0');

// Jumla: available ni jumla ya routers, HAIJUMLISHI hasi
linganisha('290000.00', number_format($b['totals']['available'], 2, '.', ''),
    'jumla available = 90,000 + 0 + 200,000 + 0 = 290,000');
linganisha('288250.00', number_format($b['totals']['net_position'], 2, '.', ''),
    'net_position ya akaunti = 290,000 - 1,750 = 288,250 (hasi INAHESABIWA hapa)');

// Malipo yaliyoshindikana HAYAHESABIWI kabisa.
thibitisha(abs($r[5]['gross'] - 100000.00) < 0.001,
    "malipo ya 'failed' HAYAINGII kwenye gross ya r5");

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: hakuna uhamisho kati ya routers');
// ══════════════════════════════════════════════════════════════════

// r6 ina hasi na r7 ina 200,000. Kuomba kwenye r6 HAKUPASWI kukopa r7.
$res = requestRouterPayout($conn, 13, 6, '0778681321', 5000.0, $MIN, $MAX);
thibitisha(empty($res['ok']), 'r6 (hasi) inakataliwa hata wakati r7 ina pesa');
thibitisha(str_contains($res['msg'], 'Salio halitoshi'), 'kosa linasema salio halitoshi');
linganisha('0.00', number_format($res['available'], 2, '.', ''), 'available ya r6 inabaki 0');

// Na r5 haiwezi kuomba zaidi ya yake mwenyewe.
$res = requestRouterPayout($conn, 13, 5, '0778681321', 95000.0, $MIN, $MAX);
thibitisha(empty($res['ok']), 'r5 haiwezi kuomba 95,000 (available 90,000)');

// Router ya mtu mwingine inakataliwa.
$res = requestRouterPayout($conn, 13, 9, '0778681321', 5000.0, $MIN, $MAX);
thibitisha(empty($res['ok']), 'router ya reseller mwingine inakataliwa');
thibitisha(str_contains($res['msg'], 'si yako'), 'kosa linasema router si yake');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: bila hold, cash-out inafanya kazi');
// ══════════════════════════════════════════════════════════════════

$res = requestRouterPayout($conn, 13, 7, '0778681321', 100000.0, $MIN, $MAX);
thibitisha(!empty($res['ok']), 'bila hold, ombi la r7 linapita');
thibitisha(empty($res['held']), "jibu HALINA alama ya 'held'");
$POID = (int)$conn->query("SELECT MAX(id) m FROM payout_requests WHERE router_id=7")->fetch_assoc()['m'];
thibitisha($POID > 0, 'ombi limeundwa kwenye payout_requests');
linganisha('98500.00',
    number_format(getRouterBalance($conn, 13, 7)['available'], 2, '.', ''),
    'r7 available imepungua 101,500 (kiasi + ada) -> 98,500');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: kuweka hold');
// ══════════════════════════════════════════════════════════════════

$res = payoutHoldPlace($conn, ['user_id' => 13, 'reason' => 'x',
    'authorization_ref' => 'MGMT-1'], $USER);
linganisha('unauthorized', $res['code'], 'reseller HAWEZI kuweka hold');

$res = payoutHoldPlace($conn, ['user_id' => 13, 'reason' => '',
    'authorization_ref' => 'MGMT-1'], $ADMIN);
linganisha('missing_reason', $res['code'], 'sababu tupu inakataliwa');

$res = payoutHoldPlace($conn, ['user_id' => 13, 'reason' => 'x',
    'authorization_ref' => '  '], $ADMIN);
linganisha('missing_authorization', $res['code'], 'idhini tupu inakataliwa');

$res = payoutHoldPlace($conn, ['user_id' => 13, 'scope' => 'router',
    'reason' => 'x', 'authorization_ref' => 'MGMT-X'], $ADMIN);
linganisha('missing_router', $res['code'], 'scope=router bila router_id inakataliwa');

$res = payoutHoldPlace($conn, ['user_id' => 999, 'reason' => 'x',
    'authorization_ref' => 'MGMT-Y'], $ADMIN);
linganisha('user_not_found', $res['code'], 'mtumiaji asiyekuwepo inakataliwa');

linganisha('0', (string)$conn->query("SELECT COUNT(*) c FROM payout_holds")->fetch_assoc()['c'],
    'makosa yote hayo HAYAKUWEKA hold');

$res = payoutHoldPlace($conn, [
    'user_id' => 13, 'scope' => 'account',
    'reason' => 'Upatanishi wa mahesabu unaendelea; haki ya pesa haijathibitishwa',
    'authorization_ref' => 'MGMT-2026-10-30-HOLD-DHAHABU',
], $ADMIN);
thibitisha(!empty($res['ok']), 'hold imewekwa');
linganisha('held', $res['code'], 'code ni held');
$HREF = $res['hold']['hold_ref'];
linganisha('account', $res['hold']['scope'], 'scope ni account');
thibitisha($res['hold']['router_id'] === null, 'router_id ni NULL kwa scope=account');
linganisha('2', (string)$res['hold']['placed_by'], 'aliyeweka amehifadhiwa');
thibitisha(str_contains($res['msg'], 'ZINAENDELEA'),
    'ujumbe unasema huduma za wateja zinaendelea');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: hold inazuia KUOMBA');
// ══════════════════════════════════════════════════════════════════

$res = requestRouterPayout($conn, 13, 7, '0778681321', 10000.0, $MIN, $MAX);
thibitisha(empty($res['ok']), 'ombi jipya la r7 limezuiwa');
thibitisha(!empty($res['held']), "jibu lina alama 'held'");
thibitisha(str_contains($res['msg'], 'SALAMA'), 'reseller anaambiwa salio ni salama');
thibitisha(!str_contains($res['msg'], 'MGMT-2026-10-30'), 'idhini ya ndani HAIVUJI kwa reseller');

// scope=account inazuia routers ZOTE, siyo moja.
$res = requestRouterPayout($conn, 13, 5, '0778681321', 10000.0, $MIN, $MAX);
thibitisha(!empty($res['held']), 'r5 pia imezuiwa (scope=account)');

$n = (int)$conn->query("SELECT COUNT(*) c FROM payout_requests WHERE user_id=13")->fetch_assoc()['c'];
linganisha('2', (string)$n, 'HAKUNA ombi jipya lililoundwa (la zamani 1 + r7 1)');

// Jaribio lililozuiwa linarekodiwa - ushahidi kwamba kizuizi kinafanya kazi.
$ev = $conn->query("SELECT * FROM payout_hold_events WHERE action='request.blocked' ORDER BY id")->fetch_all(MYSQLI_ASSOC);
linganisha(2, count($ev), 'majaribio MAWILI yaliyozuiwa yamerekodiwa');
linganisha('10000.00', $ev[0]['amount'], 'kiasi kilichozuiwa kimerekodiwa');
linganisha('7', (string)$ev[0]['router_id'], 'router iliyozuiwa imerekodiwa');
linganisha('13', (string)$ev[0]['user_id'], 'reseller amerekodiwa');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: hold inazuia KUTUMA (pesa INATOKA hapo)');
// ══════════════════════════════════════════════════════════════════

// Ombi #POID liliundwa KABLA ya hold. Bila ukaguzi wa pili, mbofyo
// mmoja wa admin ungetoa pesa.
$res = tumaOmbiKwaMchakatoSafi($POID, 2);
thibitisha(!isset($res['probe_raw']),
    'mchakato wa kujaribu kutuma umekimbia (probe imejibu JSON)');
thibitisha(empty($res['ok']), 'kutuma ombi la zamani kumezuiwa');
thibitisha(!empty($res['held']), "jibu lina alama 'held'");
thibitisha(isset($res['message']) && str_contains($res['message'], $HREF),
    'ujumbe wa staff unataja hold');
linganisha('unchanged', $res['status'] ?? '', 'hali ya ombi HAIKUBADILIKA');

$po = $conn->query("SELECT status, external_id, gateway_uuid FROM payout_requests WHERE id={$POID}")->fetch_assoc();
linganisha('pending', $po['status'], 'ombi limebaki pending - hakuna kitu kilichotumwa');
thibitisha($po['external_id'] === null, 'hakuna external_id iliyotengenezwa (hakuna mwito wa Snippe)');
thibitisha($po['gateway_uuid'] === null, 'hakuna gateway_uuid');

$ev = $conn->query("SELECT COUNT(*) c FROM payout_hold_events WHERE action='dispatch.blocked'")->fetch_assoc()['c'];
linganisha('1', (string)$ev, 'kuzuiwa kwa kutuma kumerekodiwa');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: mauzo na wateja YANAENDELEA wakati hold ipo');
// ══════════════════════════════════════════════════════════════════

// Hii ndiyo hoja kuu ya muundo: kuzuia pesa HAKUZUII biashara.
$kabla = getRouterBalance($conn, 13, 7)['net'];
$ok = $conn->query("INSERT INTO payment_transactions
        (user_id,router_id,amount,fee_amount,net_amount,status,gateway_reference)
        VALUES (13,7,10256.00,256.00,10000.00,'completed','SN-MPYA-1')");
thibitisha($ok, 'malipo mapya ya mteja yameingia wakati hold ipo');
$baada = getRouterBalance($conn, 13, 7)['net'];
linganisha('10000.00', number_format($baada - $kabla, 2, '.', ''),
    'salio la r7 limeongezeka 10,000 - hold HAIZUII mapato');

// Na salio linaonekana kwa reseller kama kawaida.
$sum = getOwnerFinancialSummary($conn, 13);
thibitisha($sum['mapato_ghafi'] > 0, 'reseller anaendelea kuona mapato yake');
thibitisha(!array_key_exists('held_payouts', $sum),
    'muhtasari wa salio HAUJUI hold - hesabu haibadiliki');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: reseller MWINGINE haathiriki');
// ══════════════════════════════════════════════════════════════════

$res = requestRouterPayout($conn, 14, 9, '0712000000', 10000.0, $MIN, $MAX);
thibitisha(!empty($res['ok']), 'reseller #14 anaweza kuomba cash-out kama kawaida');
thibitisha(empty($res['held']), 'ombi lake HALINA alama ya held');
$n14 = (int)$conn->query("SELECT COUNT(*) c FROM payout_requests WHERE user_id=14")->fetch_assoc()['c'];
linganisha('1', (string)$n14, 'ombi la #14 limeundwa');

$hold14 = payoutActiveHold($conn, 14, 9);
thibitisha(empty($hold14['found']), 'hakuna hold kwa #14');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: idempotency');
// ══════════════════════════════════════════════════════════════════

$res = payoutHoldPlace($conn, [
    'user_id' => 13, 'scope' => 'account', 'reason' => 'nyingine kabisa',
    'authorization_ref' => 'MGMT-2026-10-30-HOLD-DHAHABU',
], $ADMIN);
thibitisha(!empty($res['ok']),      'kuweka tena hakutoi kosa');
thibitisha(!empty($res['already']), 'kunarudisha already=true');
linganisha('already_held', $res['code'], 'code ni already_held');
linganisha('1', (string)$conn->query("SELECT COUNT(*) c FROM payout_holds")->fetch_assoc()['c'],
    'hold MOJA pekee ipo');

// Idhini TOFAUTI, hold inayofanya kazi ipo - bado hairuhusu ya pili.
$res = payoutHoldPlace($conn, ['user_id' => 13, 'scope' => 'account',
    'reason' => 'x', 'authorization_ref' => 'MGMT-NYINGINE'], $ADMIN);
thibitisha(!empty($res['already']), 'hold inayofanya kazi ikiwa ipo, haiwekwi ya pili');
linganisha('1', (string)$conn->query("SELECT COUNT(*) c FROM payout_holds")->fetch_assoc()['c'],
    'bado hold MOJA');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: kuachia kunahitaji idhini NA upatanishi');
// ══════════════════════════════════════════════════════════════════

$msingi = ['hold_ref' => $HREF, 'reason' => 'Upatanishi umekamilika',
           'authorization_ref' => 'MGMT-2026-11-05-RELEASE', 'reconciled' => true];

$res = payoutHoldRelease($conn, $msingi, $USER);
linganisha('unauthorized', $res['code'], 'reseller HAWEZI kujiachia mwenyewe');

$res = payoutHoldRelease($conn, array_merge($msingi, ['reconciled' => false]), $ADMIN);
linganisha('not_reconciled', $res['code'],
    'kuachia bila uthibitisho wa upatanishi inakataliwa');

$res = payoutHoldRelease($conn, array_merge($msingi, ['authorization_ref' => '']), $ADMIN);
linganisha('missing_authorization', $res['code'], 'idhini ya kuachia ni lazima');

$res = payoutHoldRelease($conn, array_merge($msingi, ['reason' => '']), $ADMIN);
linganisha('missing_reason', $res['code'], 'sababu ya kuachia ni lazima');

$res = payoutHoldRelease($conn, array_merge($msingi, ['hold_ref' => 'PHD-HAIPO']), $ADMIN);
linganisha('hold_not_found', $res['code'], 'hold isiyokuwepo inakataliwa');

linganisha('0', (string)$conn->query("SELECT COUNT(*) c FROM payout_hold_releases")->fetch_assoc()['c'],
    'makosa yote hayo HAYAKUACHIA');

// Hold bado inazuia.
$res = requestRouterPayout($conn, 13, 7, '0778681321', 10000.0, $MIN, $MAX);
thibitisha(!empty($res['held']), 'hold bado inazuia baada ya majaribio ya kuachia yaliyofeli');

$res = payoutHoldRelease($conn, $msingi, $ADMIN);
thibitisha(!empty($res['ok']), 'kuachia kumefanikiwa');
linganisha('released', $res['code'], 'code ni released');

$rel = $conn->query("SELECT * FROM payout_hold_releases")->fetch_assoc();
linganisha('1', (string)$rel['reconciled'], 'upatanishi umerekodiwa kama umekamilika');
linganisha('MGMT-2026-11-05-RELEASE', $rel['authorization_ref'], 'idhini ya kuachia imehifadhiwa');
linganisha('2', (string)$rel['released_by'], 'aliyeachia amehifadhiwa');

// Idhini ya kuweka HAIKUBADILIKA - ni ushahidi.
$h0 = $conn->query("SELECT reason, authorization_ref FROM payout_holds WHERE hold_ref='{$HREF}'")->fetch_assoc();
linganisha('MGMT-2026-10-30-HOLD-DHAHABU', $h0['authorization_ref'],
    'idhini ya KUWEKA imebaki kama ilivyo');
thibitisha(str_contains($h0['reason'], 'Upatanishi wa mahesabu unaendelea'),
    'sababu ya KUWEKA imebaki kama ilivyo');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: baada ya kuachia, cash-out inafanya kazi tena');
// ══════════════════════════════════════════════════════════════════

$res = requestRouterPayout($conn, 13, 7, '0778681321', 10000.0, $MIN, $MAX);
thibitisha(!empty($res['ok']), 'baada ya kuachia, ombi linapita');
thibitisha(empty($res['held']), 'hakuna alama ya held');

// Na kutuma kunafanya kazi (kinachozuia sasa ni ukaguzi wa salio, siyo hold).
$hold_now = payoutActiveHold($conn, 13, 7);
thibitisha(empty($hold_now['found']), 'hakuna hold inayofanya kazi tena');

$res = payoutHoldRelease($conn, array_merge($msingi,
    ['authorization_ref' => 'MGMT-TENA']), $ADMIN);
thibitisha(!empty($res['already']), 'kuachia mara ya pili kunarudisha already');
linganisha('1', (string)$conn->query("SELECT COUNT(*) c FROM payout_hold_releases")->fetch_assoc()['c'],
    'kuachiwa MOJA pekee - hakuna rekodi ya pili');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: hold ya ROUTER MOJA');
// ══════════════════════════════════════════════════════════════════

$res = payoutHoldPlace($conn, [
    'user_id' => 13, 'scope' => 'router', 'router_id' => 7,
    'reason' => 'Haki ya ziada ya router 7 haijathibitishwa',
    'authorization_ref' => 'MGMT-2026-11-06-HOLD-R7',
], $ADMIN);
thibitisha(!empty($res['ok']), 'hold ya router moja imewekwa');
linganisha('router', $res['hold']['scope'], 'scope ni router');
linganisha('7', (string)$res['hold']['router_id'], 'router_id ni 7');

$res = requestRouterPayout($conn, 13, 7, '0778681321', 10000.0, $MIN, $MAX);
thibitisha(!empty($res['held']), 'r7 imezuiwa');

// r5 HAIJAZUIWA - ndiyo tofauti kati ya scope mbili.
$res = requestRouterPayout($conn, 13, 5, '0778681321', 10000.0, $MIN, $MAX);
thibitisha(!empty($res['ok']), 'r5 HAIJAZUIWA na hold ya router 7');
thibitisha(empty($res['held']), 'r5 haina alama ya held');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: kinga za database');
// ══════════════════════════════════════════════════════════════════

$hid = (int)$conn->query("SELECT id FROM payout_holds ORDER BY id LIMIT 1")->fetch_assoc()['id'];

try {
    $conn->query("UPDATE payout_holds SET reason='imebadilishwa' WHERE id={$hid}");
    thibitisha(false, 'UPDATE kwenye hold ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1644, (int)$e->getCode(), 'UPDATE kwenye hold -> ERROR 1644');
}
try {
    $conn->query("DELETE FROM payout_holds WHERE id={$hid}");
    thibitisha(false, 'DELETE kwenye hold ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1644, (int)$e->getCode(), 'DELETE kwenye hold -> ERROR 1644');
}
try {
    $conn->query("UPDATE payout_hold_releases SET reason='x' WHERE hold_id={$hid}");
    thibitisha(false, 'UPDATE kwenye kuachiwa ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1644, (int)$e->getCode(), 'UPDATE kwenye kuachiwa -> ERROR 1644');
}
try {
    $conn->query("UPDATE payout_hold_events SET reason='x' WHERE id=1");
    thibitisha(false, 'UPDATE kwenye matukio ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1644, (int)$e->getCode(), 'UPDATE kwenye matukio -> ERROR 1644');
}

// Kuachia mara mbili kwa SQL moja kwa moja.
try {
    $conn->query("INSERT INTO payout_hold_releases
        (hold_id,user_id,reason,authorization_ref,released_by)
        VALUES ({$hid},13,'x','y',2)");
    thibitisha(false, 'kuachia mara mbili ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1062, (int)$e->getCode(), 'kuachia mara mbili -> ERROR 1062');
}

// scope na router_id zisizolingana.
try {
    $conn->query("INSERT INTO payout_holds
        (hold_ref,user_id,scope,router_id,reason,authorization_ref,placed_by)
        VALUES ('PHD-BAD-1',13,'account',7,'x','MGMT-BAD',2)");
    thibitisha(false, 'scope=account + router_id ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(3819, (int)$e->getCode(), 'scope=account na router_id -> CHECK 3819');
}

// Hold haiwezi kufutwa ikiwa na kuachiwa (RESTRICT) - imethibitishwa
// juu kwa 1644, lakini FK pia ipo kwa ulinzi wa safu mbili.
$fk = $conn->query("SELECT COUNT(*) c FROM information_schema.REFERENTIAL_CONSTRAINTS
                     WHERE CONSTRAINT_SCHEMA=DATABASE()
                       AND CONSTRAINT_NAME='fk_release_hold'
                       AND DELETE_RULE='RESTRICT'")->fetch_assoc()['c'];
linganisha('1', (string)$fk, 'FK ya kuachiwa ni ON DELETE RESTRICT');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD DB: historia ya fedha HAIKUGUSWA');
// ══════════════════════════════════════════════════════════════════

$n = $conn->query("SELECT COUNT(*) c FROM payment_transactions")->fetch_assoc()['c'];
linganisha('7', (string)$n, 'malipo 7 (6 ya awali + 1 jipya) - hakuna lililofutwa');

$d = $conn->query("SELECT COUNT(*) c FROM transaction_disputes WHERE resolved_at IS NULL")->fetch_assoc()['c'];
linganisha('3', (string)$d, 'mabishano YOTE 3 bado hayajatatuliwa - hold haiyagusi');

$u = $conn->query("SELECT status, balance FROM users WHERE id=13")->fetch_assoc();
linganisha('approved', $u['status'], 'status ya reseller HAIKUBADILIKA');
linganisha('0.00',     $u['balance'], 'users.balance HAIKUGUSWA');

$rt = $conn->query("SELECT COUNT(*) c FROM mikrotik_configs WHERE user_id=13")->fetch_assoc()['c'];
linganisha('4', (string)$rt, 'routers zote 4 bado zipo - hakuna iliyozimwa');

$conn->close();
