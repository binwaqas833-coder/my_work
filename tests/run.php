<?php
/**
 * tests/run.php — mkimbiaji mdogo wa majaribio
 * ------------------------------------------------------------------
 * Mradi huu HAUNA composer wala PHPUnit (imethibitishwa 2026-10-28).
 * Badala ya kuongeza utegemezi mkubwa kwenye tukio la dharura, huu ni
 * mkimbiaji wa mistari michache unaotosha kwa lengo moja: kuzuia
 * exploit ya 2026-10-28 isirudie.
 *
 * Matumizi:
 *   php tests/run.php
 *
 * Inarudisha exit code 1 jaribio lolote likifeli (inafaa kwa CI).
 *
 * ⚠️ MIPAKA (iwe wazi):
 *   • Haya ni majaribio ya UNIT na STATIC pekee.
 *   • HAYAGUSI database, router, wala gateway halisi.
 *   • Hayathibitishi mtiririko wa webhook au cash-out mwisho-kwa-mwisho -
 *     hilo linahitaji staging na akaunti ya majaribio ya Snippe.
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

$GLOBALS['__t'] = ['pass' => 0, 'fail' => 0, 'fails' => []];

function thibitisha(bool $sharti, string $jina): void
{
    if ($sharti) {
        $GLOBALS['__t']['pass']++;
        echo "  \033[32m✓\033[0m {$jina}\n";
    } else {
        $GLOBALS['__t']['fail']++;
        $GLOBALS['__t']['fails'][] = $jina;
        echo "  \033[31m✗ {$jina}\033[0m\n";
    }
}

function linganisha($tarajiwa, $halisi, string $jina): void
{
    $sawa = ($tarajiwa === $halisi);
    thibitisha($sawa, $jina . ($sawa ? '' : sprintf(
        ' [tarajiwa: %s, nilipata: %s]',
        var_export($tarajiwa, true), var_export($halisi, true))));
}

function kikundi(string $jina): void
{
    echo "\n\033[1m{$jina}\033[0m\n";
}

$dir = __DIR__;
foreach (['test_payment_proof.php', 'test_no_unproofed_credit.php',
          'test_payout_authorization.php', 'test_recovery_settlement.php',
          'test_payout_holds.php', 'test_opening_baselines.php',
          'test_recovery_db_integration.php',
          'test_payout_hold_db.php', 'test_opening_baseline_db.php',
          'test_ptp_metrics.php', 'test_ptp_ipam.php',
          'test_ptp_backup.php', 'test_ptp_rollback.php',
          'test_ptp_routing.php', 'test_ptp_resilience.php',
          'test_ptp_ipam_db.php', 'test_ptp_routing_db.php',
          'test_ptp_policy.php'] as $f) {
    require $dir . '/' . $f;
}

$t = $GLOBALS['__t'];
echo "\n" . str_repeat('─', 60) . "\n";
echo "Jumla: {$t['pass']} zimepita, {$t['fail']} zimefeli\n";
if ($t['fail'] > 0) {
    echo "\nZilizofeli:\n";
    foreach ($t['fails'] as $f) echo "  • {$f}\n";
    exit(1);
}
echo "\033[32mZOTE ZIMEPITA\033[0m\n";

// Majaribio mawili HAYAENDESHWI hapa - yanahitaji mazingira mengine.
// Yanaorodheshwa ili yasisahaulike.
if (getenv('PTP_TEST_DB') === false) {
    echo "\033[33m↻ test_ptp_ipam_db.php imerukwa.\033[0m "
       . "Endesha: PTP_TEST_DB=ptp_ipam_test php tests/run.php\n";
}
echo "\033[33m↻ test_ipam_vs_provisioner.sh ni ya bash.\033[0m "
   . "Endesha: bash tests/test_ipam_vs_provisioner.sh\n";
exit(0);
