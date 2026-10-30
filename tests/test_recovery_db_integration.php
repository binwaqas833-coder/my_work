<?php
/**
 * tests/test_recovery_db_integration.php — majaribio YANAYOGUSA DATABASE
 * ------------------------------------------------------------------
 * Majaribio mengine yote kwenye tests/ ni unit/static. Haya ni TOFAUTI:
 * yanahitaji MySQL halisi, kwa sababu vitu vitatu HAVIWEZI kujaribiwa
 * kwa maandishi pekee:
 *
 *   • idempotency (UNIQUE ya database, siyo kanuni ya PHP);
 *   • rollback (hali ya nusu haitakiwi kubaki);
 *   • mabadiliko ya hali ya dai chini ya lock.
 *
 * ⚠️ HAYAKIMBII kwa default. Yanahitaji database ya MAJARIBIO:
 *
 *   mysql -u root -e "DROP DATABASE IF EXISTS tech5g_recov_test; \
 *                     CREATE DATABASE tech5g_recov_test;"
 *   RECOVERY_TEST_DB=tech5g_recov_test RECOVERY_TEST_USER=root \
 *     php tests/run.php
 *
 * KAMWE usiyaelekeze kwenye database ya PRODUCTION: yanatengeneza na
 * kufuta data. Yanakataa kukimbia kama jina la database halina "test".
 * ------------------------------------------------------------------
 */

$DB_NAME = getenv('RECOVERY_TEST_DB') ?: '';

if ($DB_NAME === '') {
    kikundi('DATABASE: majaribio ya muunganisho (yameachwa)');
    thibitisha(true, 'RECOVERY_TEST_DB haijawekwa - majaribio ya database yameachwa');
    return;
}

// ── KINGA: kamwe siyo production ──
if (!str_contains(strtolower($DB_NAME), 'test')) {
    kikundi('DATABASE: majaribio ya muunganisho');
    thibitisha(false, "KATAA: '{$DB_NAME}' haina neno 'test' - siyo database ya majaribio");
    return;
}

$DB_HOST = getenv('RECOVERY_TEST_HOST') ?: '127.0.0.1';
$DB_USER = getenv('RECOVERY_TEST_USER') ?: 'root';
$DB_PASS = getenv('RECOVERY_TEST_PASS') ?: '';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $conn = new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
} catch (Throwable $e) {
    kikundi('DATABASE: majaribio ya muunganisho');
    thibitisha(false, 'Siwezi kuunganisha: ' . $e->getMessage());
    return;
}

$ROOT = dirname(__DIR__);

// ── Jedwali tegemezi ndogo (helper inaandika error_logs ikiwa kuna kosa) ──
$conn->query("CREATE TABLE IF NOT EXISTS users (
    id INT PRIMARY KEY, username VARCHAR(60), role VARCHAR(24), status VARCHAR(24)
) ENGINE=InnoDB");
$conn->query("CREATE TABLE IF NOT EXISTS error_logs (
    id INT AUTO_INCREMENT PRIMARY KEY, source VARCHAR(60) NOT NULL,
    user_id INT NULL, router_id INT NULL, message TEXT NOT NULL,
    context TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB");

// Migration HALISI - siyo nakala. Zikivunjika, jaribio linafeli.
// Mpangilio ni muhimu: ya pili ina ALTER TABLE ya ya kwanza.
foreach (['/migrations/2026-10-29_reseller_recovery_claims.sql',
          '/migrations/2026-10-30_recovery_waivers.sql'] as $mig) {
    $sql = file_get_contents($ROOT . $mig);
    foreach (array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
        try { $conn->query($stmt); } catch (Throwable $e) { /* DROP TRIGGER IF EXISTS, ALTER iliyokwisha n.k. */ }
    }
}

// Thibitisha kwamba migration ZOTE zimefanikiwa kabla ya kuendelea -
// vinginevyo mamia ya majaribio yangefeli kwa sababu moja isiyoeleweka.
foreach (['recovery_claims', 'recovery_receipts',
          'recovery_audit_events', 'recovery_waivers'] as $tb) {
    if ($conn->query("SHOW TABLES LIKE '{$tb}'")->num_rows === 0) {
        kikundi('DATABASE: majaribio ya muunganisho');
        thibitisha(false, "migration imeshindikana: jedwali {$tb} halipo");
        return;
    }
}
if ($conn->query("SHOW COLUMNS FROM recovery_audit_events LIKE 'waiver_id'")->num_rows === 0) {
    kikundi('DATABASE: majaribio ya muunganisho');
    thibitisha(false, 'migration imeshindikana: recovery_audit_events.waiver_id haipo');
    return;
}

// Anza safi kila mkimbio.
$conn->query("SET FOREIGN_KEY_CHECKS=0");
foreach (['recovery_audit_events', 'recovery_waivers',
          'recovery_receipts', 'recovery_claims'] as $t) {
    $conn->query("TRUNCATE TABLE {$t}");
}
$conn->query("SET FOREIGN_KEY_CHECKS=1");
$conn->query("REPLACE INTO users (id,username,role,status) VALUES
              (2,'bin waqas','admin','approved'), (13,'DHAHABU','user','approved')");

// ── Stub ya gateway: jibu HALISI lililorekodiwa 2026-10-29 ──
// recovery_helper.php hutumia snippeRequest() ikiwa function_exists(), hivyo
// kuitangaza hapa kunazuia mwito wowote wa mtandao.
$GLOBALS['__gw_ref'] = 'SN17932736237535308195165';
function snippeRequest(string $method, string $path, ?array $payload = null,
                       array $extra = [], int $timeout = 30): array
{
    if (!str_contains($path, rawurlencode($GLOBALS['__gw_ref']))) {
        return ['ok' => false, 'error' => 'payment not found', 'http' => 404];
    }
    return ['ok' => true, 'http' => 200, 'data' => [
        'reference' => $GLOBALS['__gw_ref'],
        'external_reference' => 'ML399959',
        'status' => 'success',
        'amount' => ['value' => 211000, 'currency' => 'TZS', 'asset_scale' => 0],
        'settlement' => [
            'gross' => ['value' => 211000, 'currency' => 'TZS', 'asset_scale' => 0],
            'fees'  => ['value' => 5275,   'currency' => 'TZS', 'asset_scale' => 0],
            'net'   => ['value' => 205725, 'currency' => 'TZS', 'asset_scale' => 0],
        ],
        'channel' => ['provider' => 'mixx_by_yas', 'type' => 'mobile_money'],
        'customer' => ['first_name' => 'Khamis', 'last_name' => 'Dhahabu',
                       'phone' => '+255778681321'],
        'completed_at' => '2026-10-29T11:34:10.200738Z',
        'created_at'   => '2026-10-29T11:33:43.753867Z',
        'metadata' => ['psp_callback' => ['transactionId' => '26306570011083']],
    ]];
}

require_once $ROOT . '/recovery_helper.php';

$ADMIN = ['id' => 2,  'role' => 'admin'];
$USER  = ['id' => 13, 'role' => 'user'];
$REF   = $GLOBALS['__gw_ref'];

// ══════════════════════════════════════════════════════════════════
kikundi('DB: kufungua dai');
// ══════════════════════════════════════════════════════════════════

$r = recoveryOpenClaim($conn, [
    'user_id' => 13, 'claim_amount' => '211425.00', 'basis' => 'netted',
    'netting_assumed' => true, 'evidence_ref' => '/var/www/tech5g/private/dhahabu_claim_20261028_193824',
    'notes' => 'Upungufu uliothibitishwa kwa njia mbili.',
], $ADMIN);
thibitisha(!empty($r['ok']), 'dai limefunguliwa');
$CLAIM = $r['claim']['claim_ref'] ?? '';
linganisha('211425.00', $r['claim']['claim_amount'] ?? '', 'kiasi cha dai kimehifadhiwa kamili');
linganisha('211425.00', $r['claim']['outstanding_amount'] ?? '', 'deni lote bado linasubiri');
linganisha('open', $r['claim']['status'] ?? '', 'hali ya awali ni open');

$r = recoveryOpenClaim($conn, ['user_id' => 13, 'claim_amount' => '1.00',
    'basis' => 'netted'], $USER);
thibitisha(empty($r['ok']), 'reseller HAWEZI kufungua dai');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: ukaguzi wa pembejeo');
// ══════════════════════════════════════════════════════════════════

$msingi = ['claim_ref' => $CLAIM, 'method' => 'snippe',
           'external_reference' => $REF, 'fee_borne_by' => 'reseller'];

$r = recoveryRecordReceipt($conn, $msingi, $USER);
linganisha('unauthorized', $r['code'], 'reseller hawezi kurekodi risiti');

$r = recoveryRecordReceipt($conn, array_merge($msingi, ['external_reference' => '']), $ADMIN);
linganisha('missing_reference', $r['code'], 'rejea tupu inakataliwa');

$r = recoveryRecordReceipt($conn, array_merge($msingi, ['claim_ref' => '']), $ADMIN);
linganisha('missing_claim', $r['code'], 'dai lisiloelezwa linakataliwa');

$r = recoveryRecordReceipt($conn, array_merge($msingi, ['claim_ref' => 'RCL-HAIPO']), $ADMIN);
linganisha('claim_not_found', $r['code'], 'dai lisilokuwepo linatoa kosa wazi');

$r = recoveryRecordReceipt($conn, array_merge($msingi, ['fee_borne_by' => 'unset']), $ADMIN);
linganisha('fee_policy_unset', $r['code'], 'policy ya ada LAZIMA ielezwe');

$r = recoveryRecordReceipt($conn, array_merge($msingi,
        ['external_reference' => 'SN-HAIPO-KABISA']), $ADMIN);
linganisha('gateway_error', $r['code'], 'rejea ambayo gateway haijui inakataliwa');

// Hakuna kitu kilichorekodiwa na majaribio yote hapo juu.
$n = $conn->query("SELECT COUNT(*) c FROM recovery_receipts")->fetch_assoc()['c'];
linganisha('0', (string)$n, 'majaribio yaliyokataliwa HAYAKUREKODI kitu');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: kiasi hakilingani (hali halisi ya DHAHABU)');
// ══════════════════════════════════════════════════════════════════

$r = recoveryRecordReceipt($conn, $msingi, $ADMIN);
linganisha('amount_mismatch', $r['code'],
    'malipo halisi ya 211,000 HAYALIPI dai la 211,425 - yanakataliwa');
thibitisha(str_contains($r['msg'], '5700.00'), 'kosa linataja pungufu halisi TSh 5,700');
thibitisha(str_contains($r['msg'], '211000.00'), 'kosa linataja gross aliyolipa');
thibitisha(str_contains($r['msg'], '205725.00'), 'kosa linataja net tulichopokea');
thibitisha(str_contains($r['msg'], 'allow_partial'), 'kosa linaeleza njia ya kuendelea');

$n = $conn->query("SELECT COUNT(*) c FROM recovery_receipts")->fetch_assoc()['c'];
linganisha('0', (string)$n, 'kukataliwa kwa kiasi HAKUKUACHA risiti');
$st = $conn->query("SELECT status FROM recovery_claims")->fetch_assoc()['status'];
linganisha('open', $st, 'dai limebaki open');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: malipo ya sehemu yanayokubaliwa');
// ══════════════════════════════════════════════════════════════════

$r = recoveryRecordReceipt($conn, array_merge($msingi, ['allow_partial' => true]), $ADMIN);
thibitisha(!empty($r['ok']), 'kwa allow_partial risiti inarekodiwa');
linganisha('part_paid', $r['code'], 'dai linakuwa part_paid, SIYO paid');
linganisha('205725.00', $r['receipt']['applied_amount'], 'kilichopunguza deni ni NET');
linganisha('211000.00', $r['receipt']['gross_amount'], 'gross imehifadhiwa');
linganisha('5275.00',   $r['receipt']['fee_amount'],   'ada imehifadhiwa');
linganisha('5700.00',   $r['claim']['outstanding_amount'], 'deni lililobaki TSh 5,700');
linganisha('211425.00', $r['claim']['claim_amount'], 'dai la AWALI halijabadilika');
linganisha('1', (string)$r['receipt']['gateway_verified'], 'risiti imethibitishwa na gateway');
linganisha('26306570011083', $r['receipt']['instrument_reference'], 'rejea ya Tigo Pesa imehifadhiwa');
linganisha('2026-10-29', $r['receipt']['value_date'], 'value_date imetoka kwa gateway');
thibitisha(str_contains((string)$r['receipt']['payer_name'], 'Dhahabu'), 'jina la mlipaji limehifadhiwa');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: idempotency');
// ══════════════════════════════════════════════════════════════════

$r2 = recoveryRecordReceipt($conn, array_merge($msingi, ['allow_partial' => true]), $ADMIN);
thibitisha(!empty($r2['ok']), 'kutuma tena hakutoi kosa');
thibitisha(!empty($r2['already']), 'kutuma tena kunarudisha already=true');
linganisha('already_recorded', $r2['code'], 'code ni already_recorded');

$n = $conn->query("SELECT COUNT(*) c FROM recovery_receipts")->fetch_assoc()['c'];
linganisha('1', (string)$n, 'risiti MOJA pekee ipo - hakuna rekodi ya pili');
$sum = $conn->query("SELECT SUM(applied_amount) s FROM recovery_receipts")->fetch_assoc()['s'];
linganisha('205725.00', $sum, 'jumla haijaongezeka maradufu');

// Rejea ile ile kwa dai lile lile kwa mara ya tatu.
$r3 = recoveryRecordReceipt($conn, array_merge($msingi, ['allow_partial' => true]), $ADMIN);
thibitisha(!empty($r3['already']), 'mara ya tatu pia ni already');
$n = $conn->query("SELECT COUNT(*) c FROM recovery_receipts")->fetch_assoc()['c'];
linganisha('1', (string)$n, 'bado risiti MOJA');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: kukamilisha deni kwa PESA pekee -> paid');
// ══════════════════════════════════════════════════════════════════

// Dai lake mwenyewe, ili dai la Snippe libaki wazi kwa jaribio la
// msamaha chini (hiyo ndiyo mfuatano HALISI wa DHAHABU).
$r = recoveryOpenClaim($conn, ['user_id' => 13, 'claim_amount' => '10000.00',
    'basis' => 'netted'], $ADMIN);
$CCASH = $r['claim']['claim_ref'];

$r = recoveryRecordReceipt($conn, [
    'claim_ref' => $CCASH, 'method' => 'bank',
    'external_reference' => 'NMB-SLIP-77421', 'fee_borne_by' => 'platform',
    'gross_amount' => '4000.00', 'fee_amount' => '0.00', 'net_amount' => '4000.00',
    'value_date' => '2026-10-30', 'payer_name' => 'Khamis Dhahabu',
    'allow_partial' => true,
], $ADMIN);
linganisha('part_paid', $r['code'], 'risiti ya kwanza ya benki -> part_paid');
linganisha('0', (string)$r['receipt']['gateway_verified'],
    'risiti ya benki HAIJATHIBITISHWA na gateway (inaonekana wazi)');

$r = recoveryRecordReceipt($conn, [
    'claim_ref' => $CCASH, 'method' => 'bank',
    'external_reference' => 'NMB-SLIP-77422', 'fee_borne_by' => 'platform',
    'gross_amount' => '6000.00', 'fee_amount' => '0.00', 'net_amount' => '6000.00',
    'value_date' => '2026-10-30',
], $ADMIN);
thibitisha(!empty($r['ok']), 'risiti ya pili imerekodiwa');
linganisha('paid', $r['code'], 'pesa pekee -> PAID (siyo settled)');
linganisha('0.00', $r['claim']['outstanding_amount'], 'hakuna deni lililobaki');
linganisha('0.00', $r['claim']['waived_amount'], 'hakuna msamaha kwenye dai hili');
linganisha('10000.00', $r['claim']['claim_amount'], 'dai la awali LIKO SAWA baada ya kulipwa');
thibitisha(!empty($r['claim']['settled_at']), 'settled_at imewekwa');

// Dai lililolipwa halipokei risiti mpya.
$r = recoveryRecordReceipt($conn, [
    'claim_ref' => $CCASH, 'method' => 'bank', 'external_reference' => 'NMB-SLIP-99999',
    'fee_borne_by' => 'platform', 'gross_amount' => '100.00', 'net_amount' => '100.00',
    'value_date' => '2026-10-31',
], $ADMIN);
linganisha('claim_closed', $r['code'], 'dai lililolipwa linakataa risiti mpya');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: malipo ya ziada');
// ══════════════════════════════════════════════════════════════════

$r = recoveryOpenClaim($conn, ['user_id' => 13, 'claim_amount' => '1000.00',
    'basis' => 'per_router'], $ADMIN);
$C2 = $r['claim']['claim_ref'];
$r = recoveryRecordReceipt($conn, [
    'claim_ref' => $C2, 'method' => 'bank', 'external_reference' => 'NMB-OVER-1',
    'fee_borne_by' => 'platform', 'gross_amount' => '1500.00', 'net_amount' => '1500.00',
    'value_date' => '2026-10-30', 'allow_partial' => true,
], $ADMIN);
linganisha('amount_over', $r['code'], 'malipo ya ziada yanakataliwa hata kwa allow_partial');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: msamaha - ukaguzi wa pembejeo');
// ══════════════════════════════════════════════════════════════════

// $CLAIM (dai la Snippe) bado liko part_paid na deni la TSh 5,700.
$wmsingi = ['claim_ref' => $CLAIM, 'waived_amount' => '5700.00',
            'reason' => 'Ada ya ukusanyaji ya Snippe imeachiwa kwa idhini ya menejimenti',
            'approval_ref' => 'MGMT-2026-10-30-DHAHABU',
            'approved_at' => '2026-10-30 09:00:00'];

$r = recoveryRecordWaiver($conn, $wmsingi, $USER);
linganisha('unauthorized', $r['code'], 'reseller HAWEZI kuachia deni lake mwenyewe');

$r = recoveryRecordWaiver($conn, array_merge($wmsingi, ['reason' => '']), $ADMIN);
linganisha('missing_reason', $r['code'], 'sababu ni lazima - hakuna default');

$r = recoveryRecordWaiver($conn, array_merge($wmsingi, ['approval_ref' => '  ']), $ADMIN);
linganisha('missing_approval_ref', $r['code'], 'rejea ya idhini ni lazima');

$r = recoveryRecordWaiver($conn, array_merge($wmsingi, ['approved_at' => '']), $ADMIN);
linganisha('missing_approved_at', $r['code'], 'wakati wa idhini ni lazima');

$r = recoveryRecordWaiver($conn, array_merge($wmsingi, ['waived_amount' => '0']), $ADMIN);
linganisha('bad_amount', $r['code'], 'msamaha wa sifuri unakataliwa');

$r = recoveryRecordWaiver($conn, array_merge($wmsingi, ['waived_amount' => '-100']), $ADMIN);
linganisha('bad_amount', $r['code'], 'msamaha hasi unakataliwa');

$r = recoveryRecordWaiver($conn, array_merge($wmsingi, ['waived_amount' => '5700.01']), $ADMIN);
linganisha('amount_over', $r['code'], 'msamaha HAUWEZI kuzidi deni (senti MOJA zaidi)');

$r = recoveryRecordWaiver($conn, array_merge($wmsingi, ['claim_ref' => 'RCL-HAIPO']), $ADMIN);
linganisha('claim_not_found', $r['code'], 'dai lisilopo linakataliwa');

$n = $conn->query("SELECT COUNT(*) c FROM recovery_waivers")->fetch_assoc()['c'];
linganisha('0', (string)$n, 'HAKUNA msamaha uliorekodiwa kwenye makosa yote hayo');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: msamaha - mfuatano HALISI wa DHAHABU');
// ══════════════════════════════════════════════════════════════════

$r = recoveryRecordWaiver($conn, $wmsingi, $ADMIN);
thibitisha(!empty($r['ok']), 'msamaha umerekodiwa');
linganisha('settled', $r['code'],
    'pesa + msamaha -> SETTLED (siyo paid: senti 5,700 HAZIKUINGIA)');
linganisha('5700.00',   $r['waiver']['waived_amount'], 'kiasi kilichoachiwa 5,700');
linganisha('211425.00', $r['claim']['claim_amount'], 'dai la AWALI halijabadilika');
linganisha('205725.00', $r['claim']['paid_amount'], 'pesa iliyoingia inabaki 205,725');
linganisha('5700.00',   $r['claim']['waived_amount'], 'msamaha unaonyeshwa TOFAUTI na pesa');
linganisha('211425.00', $r['claim']['settled_amount'], 'pesa + msamaha = dai lote');
linganisha('0.00',      $r['claim']['outstanding_amount'], 'hakuna deni lililobaki');
thibitisha(!empty($r['claim']['settled_at']), 'settled_at imewekwa');
linganisha('MGMT-2026-10-30-DHAHABU', $r['waiver']['approval_ref'], 'rejea ya idhini imehifadhiwa');
linganisha('2026-10-30 09:00:00', $r['waiver']['approved_at'], 'wakati wa idhini umehifadhiwa');
linganisha('2', (string)$r['waiver']['approved_by'], 'mwidhinishaji amehifadhiwa');
thibitisha(str_contains((string)$r['waiver']['reason'], 'menejimenti'), 'sababu imehifadhiwa');

// Risiti ya pesa HAIKUBADILIKA kwa sababu ya msamaha.
$rc = $conn->query("SELECT applied_amount, gross_amount, fee_amount, net_amount
                      FROM recovery_receipts
                     WHERE external_reference = '{$REF}'")->fetch_assoc();
linganisha('205725.00', $rc['applied_amount'], 'risiti bado inasema NET halisi iliyoingia');
linganisha('211000.00', $rc['gross_amount'],   'gross ya risiti haijaguswa');
linganisha('5275.00',   $rc['fee_amount'],     'ada ya Snippe haijaguswa');

// Maandishi ya msamaha yanasema wazi kwamba hakuna pesa.
$txt = recoveryWaiverText($r['claim'], $r['waiver']);
thibitisha(str_contains($txt, 'SIYO RISITI'), 'hati ya msamaha inasema HII SIYO RISITI');
thibitisha(str_contains($txt, 'HAKIINGII kwenye salio'), 'hati inasema haiongezi salio');
thibitisha(str_contains($txt, 'HAUFUNGUI cash-out'), 'hati inasema haifungui cash-out');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: msamaha - idempotency na kufungwa');
// ══════════════════════════════════════════════════════════════════

$r2 = recoveryRecordWaiver($conn, $wmsingi, $ADMIN);
thibitisha(!empty($r2['ok']),      'kutuma idhini ile ile tena hakutoi kosa');
thibitisha(!empty($r2['already']), 'kunarudisha already=true');
linganisha('already_recorded', $r2['code'], 'code ni already_recorded');

$n = $conn->query("SELECT COUNT(*) c FROM recovery_waivers")->fetch_assoc()['c'];
linganisha('1', (string)$n, 'msamaha MMOJA pekee - idhini moja = msamaha mmoja');
$sum = $conn->query("SELECT SUM(waived_amount) s FROM recovery_waivers")->fetch_assoc()['s'];
linganisha('5700.00', $sum, 'jumla ya misamaha haijaongezeka maradufu');

// Dai lililofungwa halipokei risiti WALA msamaha mpya.
$r = recoveryRecordWaiver($conn, array_merge($wmsingi, [
    'approval_ref' => 'MGMT-2026-10-30-NYINGINE', 'waived_amount' => '1.00']), $ADMIN);
linganisha('claim_closed', $r['code'], 'dai lililofungwa linakataa msamaha mpya');

$r = recoveryRecordReceipt($conn, [
    'claim_ref' => $CLAIM, 'method' => 'bank', 'external_reference' => 'NMB-BAADA-YA-MSAMAHA',
    'fee_borne_by' => 'platform', 'gross_amount' => '100.00', 'net_amount' => '100.00',
    'value_date' => '2026-10-31',
], $ADMIN);
linganisha('claim_closed', $r['code'], 'dai lililofungwa kwa msamaha linakataa risiti mpya');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: msamaha - kinga za database');
// ══════════════════════════════════════════════════════════════════

$wid = (int)$conn->query("SELECT id FROM recovery_waivers LIMIT 1")->fetch_assoc()['id'];

try {
    $conn->query("UPDATE recovery_waivers SET waived_amount = 999999 WHERE id = {$wid}");
    thibitisha(false, 'UPDATE kwenye msamaha ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1644, (int)$e->getCode(), 'UPDATE kwenye msamaha -> ERROR 1644 (trigger)');
}
try {
    $conn->query("DELETE FROM recovery_waivers WHERE id = {$wid}");
    thibitisha(false, 'DELETE kwenye msamaha ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1644, (int)$e->getCode(), 'DELETE kwenye msamaha -> ERROR 1644 (trigger)');
}
$chk = $conn->query("SELECT waived_amount FROM recovery_waivers WHERE id = {$wid}")->fetch_assoc();
linganisha('5700.00', $chk['waived_amount'], 'kiasi cha msamaha kiko salama baada ya majaribio hayo');

// Idhini ile ile kwenye dai lile lile: database inakataa.
$cid = (int)$conn->query("SELECT claim_id FROM recovery_waivers WHERE id = {$wid}")->fetch_assoc()['claim_id'];
try {
    $conn->query("INSERT INTO recovery_waivers
                   (waiver_ref, claim_id, user_id, currency, waived_amount, reason,
                    approval_ref, approved_by, approved_role, approved_at,
                    recorded_by, idempotency_key)
                  VALUES ('WVR-DUP-1', {$cid}, 13, 'TZS', 1.00, 'x',
                          'MGMT-2026-10-30-DHAHABU', 2, 'admin', NOW(), 2, 'ufunguo-mwingine')");
    thibitisha(false, 'idhini iliyorudiwa ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1062, (int)$e->getCode(), 'idhini ile ile kwa dai lile lile -> ERROR 1062');
}

// Dai haliwezi kufutwa likiwa na msamaha.
try {
    $conn->query("DELETE FROM recovery_claims WHERE id = {$cid}");
    thibitisha(false, 'kufuta dai lenye msamaha ILIPASWA kukataliwa');
} catch (mysqli_sql_exception $e) {
    linganisha(1451, (int)$e->getCode(), 'FK RESTRICT inazuia kufuta dai lenye msamaha');
}

// ══════════════════════════════════════════════════════════════════
kikundi('DB: msamaha pekee -> written_off');
// ══════════════════════════════════════════════════════════════════

$r = recoveryOpenClaim($conn, ['user_id' => 13, 'claim_amount' => '2000.00',
    'basis' => 'netted'], $ADMIN);
$CW = $r['claim']['claim_ref'];
$r = recoveryRecordWaiver($conn, ['claim_ref' => $CW, 'waived_amount' => '2000.00',
    'reason' => 'Deni dogo lisilofaa kufuatilia', 'approval_ref' => 'MGMT-2026-10-30-SMALL',
    'approved_at' => '2026-10-30 10:00:00'], $ADMIN);
linganisha('written_off', $r['code'], 'msamaha PEKEE (hakuna pesa) -> WRITTEN_OFF');
linganisha('0.00', $r['claim']['paid_amount'], 'hakuna pesa iliyoingia kabisa');
linganisha('2000.00', $r['claim']['waived_amount'], 'yote imeachiwa');

// Msamaha wa SEHEMU unaacha dai wazi.
$r = recoveryOpenClaim($conn, ['user_id' => 13, 'claim_amount' => '3000.00',
    'basis' => 'netted'], $ADMIN);
$CP = $r['claim']['claim_ref'];
$r = recoveryRecordWaiver($conn, ['claim_ref' => $CP, 'waived_amount' => '1000.00',
    'reason' => 'Sehemu imeachiwa', 'approval_ref' => 'MGMT-2026-10-30-PART',
    'approved_at' => '2026-10-30 10:30:00'], $ADMIN);
linganisha('part_paid', $r['code'], 'msamaha wa sehemu -> part_paid (dai linabaki wazi)');
linganisha('2000.00', $r['claim']['outstanding_amount'], 'deni lililobaki 2,000');

// Na risiti inayofuata inajua kuhusu msamaha: 2,000 pekee inahitajika.
$r = recoveryRecordReceipt($conn, [
    'claim_ref' => $CP, 'method' => 'bank', 'external_reference' => 'NMB-BAADA-MSAMAHA-2',
    'fee_borne_by' => 'platform', 'gross_amount' => '2500.00', 'net_amount' => '2500.00',
    'value_date' => '2026-10-30', 'allow_partial' => true,
], $ADMIN);
linganisha('amount_over', $r['code'],
    'risiti INAJUA msamaha: 2,500 > deni la 2,000 linalobaki');

$r = recoveryRecordReceipt($conn, [
    'claim_ref' => $CP, 'method' => 'bank', 'external_reference' => 'NMB-BAADA-MSAMAHA-3',
    'fee_borne_by' => 'platform', 'gross_amount' => '2000.00', 'net_amount' => '2000.00',
    'value_date' => '2026-10-30',
], $ADMIN);
linganisha('settled', $r['code'], 'msamaha kwanza kisha pesa -> SETTLED pia');

// ══════════════════════════════════════════════════════════════════
// ══════════════════════════════════════════════════════════════════
kikundi('DB: ukaguzi ni ongeza-pekee na kamili');
// ══════════════════════════════════════════════════════════════════

$ev = [];
$q = $conn->query("SELECT * FROM recovery_audit_events ORDER BY id");
while ($x = $q->fetch_assoc()) $ev[] = $x;

thibitisha(count($ev) >= 4, 'matukio yote yamerekodiwa (dai 2 + risiti 2): ' . count($ev));
$acts = array_column($ev, 'action');
thibitisha(in_array('claim.opened', $acts, true),   'tukio la kufungua dai lipo');
thibitisha(in_array('receipt.recorded', $acts, true), 'tukio la risiti lipo');

$rc = array_values(array_filter($ev, fn($e) => $e['action'] === 'receipt.recorded'));
linganisha('2',        (string)$rc[0]['actor_user_id'], 'ukaguzi unarekodi NANI');
linganisha('admin',    $rc[0]['actor_role'],            'ukaguzi unarekodi jukumu');
linganisha('205725.00', $rc[0]['amount'],               'ukaguzi unarekodi KIASI');
linganisha($REF,       $rc[0]['external_reference'],    'ukaguzi unarekodi REJEA');
linganisha('open',     $rc[0]['from_state'],            'ukaguzi unarekodi hali ya awali');
linganisha('part_paid', $rc[0]['to_state'],             'ukaguzi unarekodi hali mpya');
thibitisha(!empty($rc[0]['created_at']),               'ukaguzi unarekodi WAKATI');
$d = json_decode((string)$rc[0]['detail'], true);
linganisha('211000.00', $d['gross'] ?? '',  'maelezo yana gross');
linganisha('5275.00',   $d['fee'] ?? '',    'maelezo yana ada');
linganisha('5700.00',   $d['outstanding_after'] ?? '', 'maelezo yana deni lililobaki');

// Tukio la msamaha lina kiungo chake na linasema wazi si pesa.
thibitisha(in_array('waiver.recorded', $acts, true), 'tukio la msamaha lipo');
$wv = array_values(array_filter($ev, fn($e) => $e['action'] === 'waiver.recorded'));
linganisha('5700.00', $wv[0]['amount'], 'ukaguzi wa msamaha unarekodi kiasi');
linganisha('MGMT-2026-10-30-DHAHABU', $wv[0]['external_reference'],
    'ukaguzi unarekodi rejea ya IDHINI kama external_reference');
linganisha('part_paid', $wv[0]['from_state'], 'msamaha ulitoka part_paid');
linganisha('settled',   $wv[0]['to_state'],   'msamaha ulifikisha settled');
thibitisha(!empty($wv[0]['waiver_id']), 'ukaguzi unaunganisha waiver_id');
$dw = json_decode((string)$wv[0]['detail'], true);
linganisha(false, $dw['is_cash'] ?? null, 'maelezo yanasema WAZI si pesa (is_cash=false)');
linganisha('205725.00', $dw['paid_so_far'] ?? '', 'maelezo yana pesa iliyoingia hadi hapo');
linganisha('5700.00',   $dw['outstanding_before'] ?? '', 'maelezo yana deni kabla');
linganisha('0.00',      $dw['outstanding_after'] ?? '',  'maelezo yana deni baada');
linganisha('MGMT-2026-10-30-DHAHABU', $dw['approval_ref'] ?? '', 'maelezo yana rejea ya idhini');

// Database YENYEWE inakataa kubadilisha ukaguzi.
$blocked_u = false;
try { $conn->query("UPDATE recovery_audit_events SET amount=0 WHERE id=1"); }
catch (Throwable $e) { $blocked_u = ((int)$e->getCode() === 1644); }
thibitisha($blocked_u, 'UPDATE kwenye ukaguzi inakataliwa na database (1644)');

$blocked_d = false;
try { $conn->query("DELETE FROM recovery_audit_events WHERE id=1"); }
catch (Throwable $e) { $blocked_d = ((int)$e->getCode() === 1644); }
thibitisha($blocked_d, 'DELETE kwenye ukaguzi inakataliwa na database (1644)');

// ══════════════════════════════════════════════════════════════════
kikundi('DB: hakuna kilichogusa historia ya kifedha');
// ══════════════════════════════════════════════════════════════════

// Jedwali za historia hazipo kwenye database hii ya majaribio KWA MAKUSUDI:
// kama helper ingejaribu kuziandika, ingetupa kosa na majaribio yangefeli.
foreach (['payment_transactions', 'payout_requests', 'transaction_disputes',
          'mikrotik_configs'] as $t) {
    $e = $conn->query("SELECT COUNT(*) c FROM information_schema.TABLES
                        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$t}'")
              ->fetch_assoc()['c'];
    linganisha('0', (string)$e,
        "{$t} HAIPO kwenye DB ya majaribio - helper ilifanikiwa bila kuihitaji");
}

$u = $conn->query("SELECT status, role FROM users WHERE id=13")->fetch_assoc();
linganisha('approved', $u['status'], 'status ya reseller haijabadilika');
linganisha('user',     $u['role'],   'role ya reseller haijabadilika');

$conn->close();
