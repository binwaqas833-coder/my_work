<?php
/**
 * tests/test_opening_baseline_db.php — MSINGI: majaribio ya DATABASE
 * ------------------------------------------------------------------
 * Fixtures zinarudia hali HALISI ya DHAHABU (iliyopimwa kwenye
 * production 2026-10-30), ikiwa ni pamoja na sababu ya kwamba
 * MOMBASA 174,350 HAILINGANI na ledger ya 29 Okt (168,500): mauzo ya
 * 30 Okt yaliingia kati.
 *
 * Matumizi:
 *   OBL_TEST_DB=tech5g_obl_test OBL_TEST_USER=root php tests/run.php
 * ------------------------------------------------------------------
 */

$DB_NAME = getenv('OBL_TEST_DB') ?: '';
if ($DB_NAME === '') {
    kikundi('MSINGI DB: majaribio ya muunganisho (yameachwa)');
    thibitisha(true, 'OBL_TEST_DB haijawekwa - majaribio ya database yameachwa');
    return;
}
if (!str_contains(strtolower($DB_NAME), 'test')) {
    kikundi('MSINGI DB: majaribio ya muunganisho');
    thibitisha(false, "KATAA: jina la DB \"{$DB_NAME}\" halina \"test\"");
    return;
}

$ROOT = dirname(__DIR__);
$conn = new mysqli(getenv('OBL_TEST_HOST') ?: '127.0.0.1',
                   getenv('OBL_TEST_USER') ?: 'root',
                   getenv('OBL_TEST_PASS') ?: '', $DB_NAME);
$conn->set_charset('utf8mb4');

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
    status VARCHAR(24) NOT NULL DEFAULT 'completed',
    gateway_reference VARCHAR(64) NULL,
    created_at DATETIME NOT NULL) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS payout_requests (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NULL,
    phone_number VARCHAR(20) NOT NULL DEFAULT '', amount DECIMAL(10,2) NOT NULL,
    fee_amount DECIMAL(10,2) NOT NULL DEFAULT 0, external_id VARCHAR(30) NULL UNIQUE,
    gateway_uuid VARCHAR(64) NULL, gateway_reference VARCHAR(64) NULL,
    status ENUM('pending','approved','awaiting_approval','success','failed','rejected')
      NOT NULL DEFAULT 'pending',
    fail_reason VARCHAR(255) NULL, approved_by INT NULL, approved_at DATETIME NULL,
    created_at DATETIME NOT NULL, updated_at DATETIME NULL) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS transaction_disputes (
    transaction_id VARCHAR(50) PRIMARY KEY, user_id INT NULL, router_id INT NULL,
    net_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    anomaly_class VARCHAR(48) NOT NULL DEFAULT '',
    internal_status VARCHAR(32) NOT NULL DEFAULT '',
    gateway_status VARCHAR(32) NOT NULL DEFAULT '',
    confidence ENUM('confirmed','probable','unresolved') NOT NULL DEFAULT 'unresolved',
    evidence VARCHAR(255) NOT NULL DEFAULT '', batch_ref VARCHAR(40) NOT NULL DEFAULT '',
    detected_at DATETIME NOT NULL, updated_at DATETIME NULL,
    resolved_at DATETIME NULL, resolution VARCHAR(32) NULL,
    resolved_by INT NULL) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS error_logs (
    id INT AUTO_INCREMENT PRIMARY KEY, source VARCHAR(60) NOT NULL,
    user_id INT NULL, router_id INT NULL, message TEXT NOT NULL,
    context TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");

foreach (['/migrations/2026-10-31_opening_baselines.sql',
          '/migrations/2026-10-30_payout_holds.sql'] as $mig) {
    $sql = file_get_contents($ROOT . $mig);
    foreach (array_filter(array_map('trim', explode(';', preg_replace('/^\s*--.*$/m','',$sql)))) as $st) {
        try { $conn->query($st); } catch (Throwable $e) {}
    }
}
foreach (['reseller_opening_baselines','payout_holds'] as $tb) {
    if ($conn->query("SHOW TABLES LIKE '{$tb}'")->num_rows === 0) {
        kikundi('MSINGI DB: majaribio ya muunganisho');
        thibitisha(false, "migration imeshindikana: {$tb} halipo");
        return;
    }
}

$conn->query("SET FOREIGN_KEY_CHECKS=0");
foreach (['reseller_opening_baselines','payout_hold_events','payout_hold_releases',
          'payout_holds','payout_requests','payment_transactions',
          'transaction_disputes','error_logs'] as $t) $conn->query("TRUNCATE TABLE {$t}");
$conn->query("SET FOREIGN_KEY_CHECKS=1");

$conn->query("REPLACE INTO users (id,username,role) VALUES
  (2,'bin waqas','admin'),(13,'DHAHABU','user'),(14,'MWINGINE','user')");
$conn->query("REPLACE INTO mikrotik_configs (router_id,user_id,router_label) VALUES
  (5,13,'MAISHA SIRI'),(6,13,'KWEREKWE'),(7,13,'MOMBASA'),(8,13,'JUMBI'),(9,14,'MWINGINE WIFI')");

// ── Dirisha la 29 Okt EAT = 2026-10-28 21:00:00 .. 2026-10-29 21:00:00 UTC ──
$T0 = '2026-10-28 21:00:00';
$T1 = '2026-10-29 20:59:59';

// KWEREKWE: miamala 23 x net 975 = 22,425 ndani ya dirisha
for ($i = 0; $i < 23; $i++) {
    $ts = date('Y-m-d H:i:s', strtotime('2026-10-28 22:00:00') + $i * 1800);
    $conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
                  VALUES (13,6,1000.00,25.00,975.00,'completed','{$ts}')");
}
// KWEREKWE: historia inayoifanya HASI
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (13,6,2298000.00,57450.00,2236650.00,'completed','2026-10-01 10:00:00')");
$conn->query("INSERT INTO transaction_disputes (transaction_id,user_id,router_id,net_amount,confidence,detected_at)
              VALUES ('D6',13,6,1218750.00,'confirmed','2026-10-28 15:18:00')");
$conn->query("INSERT INTO payout_requests (user_id,router_id,amount,fee_amount,status,created_at,external_id)
              VALUES (13,6,1090000.00,1500.00,'success','2026-10-20 10:00:00','PO-6')");

// JUMBI: miamala 12 x net 975 = 11,700
for ($i = 0; $i < 12; $i++) {
    $ts = date('Y-m-d H:i:s', strtotime('2026-10-28 23:00:00') + $i * 1800);
    $conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
                  VALUES (13,8,1000.00,25.00,975.00,'completed','{$ts}')");
}
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (13,8,553000.00,13825.00,538200.00,'completed','2026-10-02 10:00:00')");
$conn->query("INSERT INTO transaction_disputes (transaction_id,user_id,router_id,net_amount,confidence,detected_at)
              VALUES ('D8',13,8,289575.00,'confirmed','2026-10-28 15:18:00')");
$conn->query("INSERT INTO payout_requests (user_id,router_id,amount,fee_amount,status,created_at,external_id)
              VALUES (13,8,531500.00,1500.00,'success','2026-10-21 10:00:00','PO-8')");

// MOMBASA: position katika cutoff = 700,000 - 431,500 - 100,000 = 168,500
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (13,7,717949.00,17949.00,700000.00,'completed','2026-10-03 10:00:00')");
$conn->query("INSERT INTO transaction_disputes (transaction_id,user_id,router_id,net_amount,confidence,detected_at)
              VALUES ('D7',13,7,431500.00,'confirmed','2026-10-28 15:18:00')");
$conn->query("INSERT INTO payout_requests (user_id,router_id,amount,fee_amount,status,created_at,external_id)
              VALUES (13,7,98500.00,1500.00,'success','2026-10-22 10:00:00','PO-7')");
// ⚠️ Mauzo ya 30 Okt (BAADA ya cutoff) = 5,850. HII ndiyo sababu
// salio la "sasa" (174,350) si lile la 29 Okt (168,500).
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (13,7,6000.00,150.00,5850.00,'completed','2026-10-30 06:00:00')");

// MAISHA SIRI: position ndogo chanya
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (13,5,109000.00,2725.00,106275.00,'completed','2026-10-04 10:00:00')");
$conn->query("INSERT INTO transaction_disputes (transaction_id,user_id,router_id,net_amount,confidence,detected_at)
              VALUES ('D5',13,5,46800.00,'confirmed','2026-10-28 15:18:00')");
$conn->query("INSERT INTO payout_requests (user_id,router_id,amount,fee_amount,status,created_at,external_id)
              VALUES (13,5,57500.00,1500.00,'success','2026-10-23 10:00:00','PO-5')");

// Reseller MWINGINE
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (14,9,61538.00,1538.00,60000.00,'completed','2026-10-05 10:00:00')");

require_once $ROOT . '/opening_baseline_helper.php';
require_once $ROOT . '/balance_helper.php';   // KWA JARIBIO PEKEE: kuthibitisha kutengwa

$ADMIN = ['id' => 2, 'role' => 'admin'];
$USER  = ['id' => 13, 'role' => 'user'];
$TZ    = 'Africa/Dar_es_Salaam';

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: ujenzi wa ledger katika 29 Okt 23:59:59 EAT');
// ══════════════════════════════════════════════════════════════════

$l6 = baselineLedgerAt($conn, 13, 6, $T1, $T0);
linganisha('22425.00', $l6['net'], 'KWEREKWE mauzo ya dirisha = 22,425.00');
linganisha(23, $l6['txn_count'], 'miamala 23');

$l8 = baselineLedgerAt($conn, 13, 8, $T1, $T0);
linganisha('11700.00', $l8['net'], 'JUMBI mauzo ya dirisha = 11,700.00');
linganisha(12, $l8['txn_count'], 'miamala 12');

$l7 = baselineLedgerAt($conn, 13, 7, $T1);
linganisha('168500.00', $l7['position'], 'MOMBASA position katika cutoff = 168,500.00');

$l7now = baselineLedgerAt($conn, 13, 7, '2026-10-31 00:00:00');
linganisha('174350.00', $l7now['position'],
    'MOMBASA position SASA = 174,350.00 (mauzo ya 30 Okt yaliingia)');
thibitisha($l7['position'] !== $l7now['position'],
    'ndiyo sababu 174,350 HAIWEZI kuwa msingi wa 29 Okt');

$l6full = baselineLedgerAt($conn, 13, 6, $T1);
linganisha('-51175.00', $l6full['position'], 'KWEREKWE position katika cutoff = HASI 51,175');
$l8full = baselineLedgerAt($conn, 13, 8, $T1);
linganisha('-272675.00', $l8full['position'], 'JUMBI position katika cutoff = HASI 272,675');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: ukaguzi wa pembejeo');
// ══════════════════════════════════════════════════════════════════

$base = ['user_id'=>13,'router_id'=>6,'opening_amount'=>'22425.00',
         'basis'=>'verified_net_sales_for_period','period_start'=>$T0,
         'effective_at'=>$T1,'effective_tz'=>$TZ,
         'reason'=>'Upatanishi wa msingi','evidence_ref'=>'29-Oct query'];

linganisha('unauthorized', baselineEstablish($conn,$base,$USER)['code'], 'reseller HAWEZI');
linganisha('missing_reason', baselineEstablish($conn,array_merge($base,['reason'=>'']),$ADMIN)['code'], 'sababu lazima');
linganisha('missing_evidence', baselineEstablish($conn,array_merge($base,['evidence_ref'=>' ']),$ADMIN)['code'], 'chanzo lazima');
linganisha('missing_tz', baselineEstablish($conn,array_merge($base,['effective_tz'=>'']),$ADMIN)['code'], 'ukanda lazima');
linganisha('bad_basis', baselineEstablish($conn,array_merge($base,['basis'=>'x']),$ADMIN)['code'], 'basis isiyojulikana');
linganisha('missing_period_start', baselineEstablish($conn,array_merge($base,['period_start'=>'']),$ADMIN)['code'],
    'mtiririko bila kipindi');
linganisha('bad_period', baselineEstablish($conn,array_merge($base,
    ['basis'=>'available_balance_at','period_start'=>$T0]),$ADMIN)['code'], 'akiba yenye kipindi');
linganisha('bad_amount', baselineEstablish($conn,array_merge($base,['opening_amount'=>'-1']),$ADMIN)['code'], 'kiasi hasi');
linganisha('not_owner', baselineEstablish($conn,array_merge($base,['router_id'=>9]),$ADMIN)['code'],
    'router ya mtu mwingine');
linganisha('0', (string)$conn->query("SELECT COUNT(*) c FROM reseller_opening_baselines")->fetch_assoc()['c'],
    'makosa yote HAYAKUREKODI kitu');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: misingi ya DHAHABU kwa uamuzi wa menejimenti');
// ══════════════════════════════════════════════════════════════════

$r = baselineEstablish($conn, $base, $ADMIN);
thibitisha(!empty($r['ok']), 'KWEREKWE msingi umeanzishwa');
linganisha('verified', $r['code'], 'KWEREKWE UMETHIBITISHWA dhidi ya ledger');
linganisha('22425.00', $r['baseline']['opening_amount'], 'kiasi 22,425.00');
linganisha('0.00', $r['baseline']['variance'], 'hakuna tofauti');
linganisha('6', (string)$r['baseline']['router_id'], 'router 6 pekee');
linganisha('2', (string)$r['baseline']['established_by'], 'admin amehifadhiwa kama NAMBA');
linganisha('admin', $r['baseline']['established_role'], 'jukumu limehifadhiwa kama MANENO');
linganisha($TZ, $r['baseline']['effective_tz'], 'ukanda umehifadhiwa');
linganisha('22425.00', $r['baseline']['led_net_collected'], 'kipengele cha ledger kimehifadhiwa');
thibitisha(str_contains($r['msg'], 'HAKUNA salio'), 'ujumbe unasema hakuna salio lililobadilika');

$r = baselineEstablish($conn, array_merge($base,
    ['router_id'=>8,'opening_amount'=>'11700.00']), $ADMIN);
linganisha('verified', $r['code'], 'JUMBI UMETHIBITISHWA');
linganisha('11700.00', $r['baseline']['opening_amount'], 'kiasi 11,700.00');

// MOMBASA: 174,350 HAILINGANI -> unverified + variance
$r = baselineEstablish($conn, ['user_id'=>13,'router_id'=>7,'opening_amount'=>'174350.00',
    'basis'=>'available_balance_at','effective_at'=>$T1,'effective_tz'=>$TZ,
    'reason'=>'Salio lililopendekezwa','evidence_ref'=>'management figure'], $ADMIN);
thibitisha(!empty($r['ok']), 'MOMBASA msingi umerekodiwa');
linganisha('unverified', $r['code'], 'MOMBASA HAUJATHIBITISHWA (ledger = 168,500)');
linganisha('5850.00', $r['baseline']['variance'], 'tofauti 5,850.00 imehifadhiwa WAZI');
linganisha('168500.00', $r['baseline']['led_position'], 'ledger halisi imehifadhiwa kando');
linganisha('0', (string)$r['baseline']['verified'], 'verified=0');
thibitisha(str_contains($r['msg'], '168500.00'), 'ujumbe unataja kiasi halisi cha ledger');

// MAISHA SIRI: HAKUNA msingi (uamuzi 6)
linganisha('0', (string)$conn->query("SELECT COUNT(*) c FROM reseller_opening_baselines WHERE router_id=5")->fetch_assoc()['c'],
    'MAISHA SIRI HAINA msingi - inasubiri uthibitisho');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: idempotency');
// ══════════════════════════════════════════════════════════════════

$r = baselineEstablish($conn, $base, $ADMIN);
linganisha('already_established', $r['code'], 'slot ile ile inakataliwa');
linganisha('3', (string)$conn->query("SELECT COUNT(*) c FROM reseller_opening_baselines")->fetch_assoc()['c'],
    'misingi MITATU pekee (r6, r8, r7)');
$r = baselineEstablish($conn, array_merge($base,['opening_amount'=>'99999.00']), $ADMIN);
linganisha('already_established', $r['code'], 'kiasi tofauti kwenye slot ile ile pia kinakataliwa');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: KUTENGWA - salio HALIBADILIKI (kinga kuu)');
// ══════════════════════════════════════════════════════════════════

$b = getOwnerRouterBalances($conn, 13);
linganisha('0.00',      number_format($b['routers'][6]['available'],2,'.',''), 'r6 available = 0.00 (msingi HAUKUIONGEZA)');
linganisha('0.00',      number_format($b['routers'][8]['available'],2,'.',''), 'r8 available = 0.00');
linganisha('174350.00', number_format($b['routers'][7]['available'],2,'.',''), 'r7 available = 174,350.00 (ledger, siyo msingi)');
linganisha('475.00',    number_format($b['routers'][5]['available'],2,'.',''), 'r5 available = 475.00');
linganisha('174825.00', number_format($b['totals']['available'],2,'.',''),
    'jumla available = 174,825.00 - HAIJUMUISHI misingi (34,125 + 174,350)');

// Jumla ya misingi HAIWEZI kuchanganywa na salio
$bl = baselineList($conn, 13);
linganisha('34125.00', baselineTotalByBasis($bl,'verified_net_sales_for_period'),
    'jumla ya MTIRIRIKO = 34,125.00 (aina moja pekee)');
linganisha('174350.00', baselineTotalByBasis($bl,'available_balance_at'),
    'jumla ya AKIBA = 174,350.00 (aina nyingine)');
thibitisha(number_format($b['totals']['available'],2,'.','') !== '208475.00',
    'salio SIYO jumla ya misingi (208,475) - hakuna kujumlisha');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: mauzo/cash-out/mashaka yanaathiri router YAKE pekee');
// ══════════════════════════════════════════════════════════════════

$kabla = getOwnerRouterBalances($conn, 13)['routers'];
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (13,7,10256.00,256.00,10000.00,'completed','2026-10-31 08:00:00')");
$baada = getOwnerRouterBalances($conn, 13)['routers'];
linganisha('10000.00', number_format($baada[7]['available']-$kabla[7]['available'],2,'.',''),
    'mauzo mapya ya r7 yameongeza r7 PEKEE kwa 10,000');
foreach ([5,6,8] as $rid) {
    linganisha('0.00', number_format($baada[$rid]['available']-$kabla[$rid]['available'],2,'.',''),
        "r{$rid} HAIKUBADILIKA");
}

$kabla = $baada;
$conn->query("INSERT INTO payout_requests (user_id,router_id,amount,fee_amount,status,created_at,external_id)
              VALUES (13,7,5000.00,1500.00,'pending','2026-10-31 09:00:00','PO-NEW')");
$baada = getOwnerRouterBalances($conn, 13)['routers'];
linganisha('-6500.00', number_format($baada[7]['available']-$kabla[7]['available'],2,'.',''),
    'cash-out imepunguza r7 PEKEE kwa 6,500 (kiasi + ada)');
foreach ([5,6,8] as $rid) {
    linganisha('0.00', number_format($baada[$rid]['available']-$kabla[$rid]['available'],2,'.',''),
        "r{$rid} HAIKUBADILIKA na cash-out ya r7");
}

$kabla = $baada;
$conn->query("INSERT INTO payment_transactions (user_id,router_id,amount,fee_amount,net_amount,status,created_at)
              VALUES (13,5,20512.00,512.00,20000.00,'completed','2026-10-31 10:00:00')");
$conn->query("INSERT INTO transaction_disputes (transaction_id,user_id,router_id,net_amount,confidence,detected_at)
              VALUES ('D5-NEW',13,5,20000.00,'confirmed','2026-10-31 10:05:00')");
$baada = getOwnerRouterBalances($conn, 13)['routers'];
linganisha('0.00', number_format($baada[5]['available']-$kabla[5]['available'],2,'.',''),
    'mauzo YENYE MASHAKA HAYAONGEZI available');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: kinga za database');
// ══════════════════════════════════════════════════════════════════

$id = (int)$conn->query("SELECT id FROM reseller_opening_baselines ORDER BY id LIMIT 1")->fetch_assoc()['id'];
try { $conn->query("UPDATE reseller_opening_baselines SET opening_amount=1 WHERE id={$id}");
      thibitisha(false,'UPDATE ILIPASWA kukataliwa'); }
catch (mysqli_sql_exception $e) { linganisha(1644,(int)$e->getCode(),'UPDATE -> 1644'); }
try { $conn->query("DELETE FROM reseller_opening_baselines WHERE id={$id}");
      thibitisha(false,'DELETE ILIPASWA kukataliwa'); }
catch (mysqli_sql_exception $e) { linganisha(1644,(int)$e->getCode(),'DELETE -> 1644'); }
try { $conn->query("INSERT INTO reseller_opening_baselines
        (baseline_ref,user_id,router_id,opening_amount,basis,period_start,effective_at,
         effective_tz,reason,evidence_ref,established_by)
        VALUES ('OBL-BAD',13,6,1.00,'available_balance_at','2026-10-01 00:00:00',
                '2026-10-02 00:00:00','UTC','x','y',2)");
      thibitisha(false,'akiba yenye kipindi ILIPASWA kukataliwa'); }
catch (mysqli_sql_exception $e) { linganisha(3819,(int)$e->getCode(),'CHECK basis/period -> 3819'); }

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI DB: reseller MWINGINE haathiriki');
// ══════════════════════════════════════════════════════════════════

linganisha('0', (string)$conn->query("SELECT COUNT(*) c FROM reseller_opening_baselines WHERE user_id<>13")->fetch_assoc()['c'],
    'hakuna msingi kwa reseller mwingine');
$b14 = getOwnerRouterBalances($conn, 14);
linganisha('60000.00', number_format($b14['routers'][9]['available'],2,'.',''),
    'salio la #14 ni lake mwenyewe, halijaguswa');
linganisha(0, count(baselineList($conn, 14)), 'baselineList(#14) ni tupu');

// Historia haikuguswa
linganisha('1', (string)$conn->query("SELECT COUNT(*) c FROM transaction_disputes WHERE transaction_id='D6'")->fetch_assoc()['c'],
    'mabishano ya awali yapo');
linganisha('0.00', $conn->query("SELECT balance FROM users WHERE id=13")->fetch_assoc()['balance'],
    'users.balance HAIKUGUSWA');

$conn->close();
