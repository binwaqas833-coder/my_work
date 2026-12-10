<?php
/**
 * tests/helpers/dispatch_probe.php — kuita sendPayoutToGateway() HALISI
 * ------------------------------------------------------------------
 * KWA NINI MCHAKATO WAKE PEKEE?
 *
 * sendPayoutToGateway() iko kwenye payout_helper.php, inayohitaji
 * snippe_client.php, inayotangaza snippeRequest() kwa kiwango cha juu.
 * Jaribio la recovery (test_recovery_db_integration.php) linatangaza
 * STUB ya snippeRequest() ili lisiguse mtandao. PHP huinua matangazo
 * ya function za kiwango cha juu wakati wa kukusanya faili, hivyo
 * majaribio mawili kwenye mchakato MMOJA hayawezi kuwa na
 * utekelezaji tofauti wa function ile ile - ni "Cannot redeclare".
 *
 * Badala ya kuharibu code ya production kwa ajili ya majaribio (mf.
 * kuongeza function_exists kwenye snippe_client.php), jaribio la
 * kutuma linakimbia HAPA, kwenye mchakato wake safi, likitumia code
 * HALISI bila stub yoyote.
 *
 * Ni salama: hold inakaguliwa KABLA ya mwito wowote wa mtandao, hivyo
 * jaribio linarudi bila kugusa Snippe. Ikiwa siku moja hold
 * itakaguliwa BAADA ya mwito, jaribio litachukua muda/kufeli - na
 * hilo lenyewe ni taarifa muhimu.
 *
 * Matumizi:
 *   php tests/helpers/dispatch_probe.php <payout_id> <admin_id>
 * Inachapisha JSON ya jibu la sendPayoutToGateway().
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only.'); }

$payout_id = (int)($argv[1] ?? 0);
$admin_id  = (int)($argv[2] ?? 0);

$DB_NAME = getenv('HOLD_TEST_DB') ?: '';
if ($DB_NAME === '' || !str_contains(strtolower($DB_NAME), 'test')) {
    echo json_encode(['probe_error' => 'HOLD_TEST_DB haijawekwa au haina "test"']);
    exit(2);
}

$conn = new mysqli(getenv('HOLD_TEST_HOST') ?: '127.0.0.1',
                   getenv('HOLD_TEST_USER') ?: 'root',
                   getenv('HOLD_TEST_PASS') ?: '',
                   $DB_NAME);
$conn->set_charset('utf8mb4');

require_once dirname(__DIR__, 2) . '/payout_helper.php';

$res = sendPayoutToGateway($conn, $payout_id, $admin_id);
echo json_encode($res, JSON_UNESCAPED_UNICODE);
