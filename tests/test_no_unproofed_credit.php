<?php
/**
 * tests/test_no_unproofed_credit.php
 * ------------------------------------------------------------------
 * Majaribio ya STATIC: yanachunguza source code, siyo tabia ya runtime.
 *
 * KWA NINI: exploit ya 2026-10-28 haikuwa hesabu mbaya - ilikuwa
 * MWITAJI MPYA aliyeitwa completeVoucherPayment() bila kuthibitisha.
 * Jaribio la runtime haliwezi kukamata mwitaji ambaye hajaandikwa bado.
 * Haya yanakamata.
 *
 * Yanafeli endapo mtu:
 *   • anaita completeVoucherPayment() bila hoja ya uthibitisho;
 *   • anaandika status='completed' nje ya payment_helper.php;
 *   • anaondoa ukaguzi wa admin kwenye retry_payment.php;
 *   • anarudisha MAX_PAYOUT kwenye namba iliyobuniwa.
 * ------------------------------------------------------------------
 */

$ROOT = dirname(__DIR__);

/** Faili zote za PHP za app (siyo tests, siyo vendor). */
function failiZaApp(string $root): array
{
    $out = [];
    foreach (scandir($root) as $f) {
        if (substr($f, -4) === '.php' && $f !== 'secrets.local.php') {
            $out[$f] = file_get_contents($root . '/' . $f);
        }
    }
    return $out;
}

$files = failiZaApp($ROOT);

kikundi('STATIC: kila mwitaji wa completeVoucherPayment() anatoa uthibitisho');

$wabaya = [];
foreach ($files as $jina => $src) {
    if ($jina === 'payment_helper.php') continue;      // ndani yake mwenyewe
    foreach (explode("\n", $src) as $n => $line) {
        if (strpos($line, 'completeVoucherPayment(') === false) continue;
        if (preg_match('/^\s*(\*|\/\/)/', $line)) continue;   // maoni
        // Mwitaji halali ANA hoja ya tatu: UTHIBITISHO_*
        if (!preg_match('/completeVoucherPayment\s*\([^)]*UTHIBITISHO_[A-Z]+/', $line)) {
            $wabaya[] = "{$jina}:" . ($n + 1);
        }
    }
}
thibitisha(count($wabaya) === 0,
    'hakuna mwitaji bila uthibitisho' . ($wabaya ? ' [' . implode(', ', $wabaya) . ']' : ''));

kikundi("STATIC: status='completed' inaandikwa mahali MMOJA pekee");

$waandishi = [];
foreach ($files as $jina => $src) {
    if (preg_match("/SET\s+status\s*=\s*'completed'/i", $src)) {
        $waandishi[] = $jina;
    }
}
linganisha(['payment_helper.php'], $waandishi,
    "payment_helper.php pekee inaandika status='completed'");

kikundi('STATIC: retry_payment.php bado ni ADMIN PEKEE');

$retry = $files['retry_payment.php'] ?? '';
thibitisha(strpos($retry, 'if (!$ni_admin)') !== false,
    'ukaguzi wa admin (!$ni_admin) bado upo');
thibitisha(preg_match('/if\s*\(\s*!\$ni_admin\s*\)\s*\{[^}]*403/s', $retry) === 1,
    'wasio-admin wanapata 403');
thibitisha(strpos($retry, 'retryPaymentTransaction($conn, $transaction_id, $my_id)') !== false,
    'mtendaji (operator) anapitishwa kwa ukaguzi wa audit');

kikundi('STATIC: uthibitisho wa gateway uko kwenye safu ya huduma');

$helper = $files['payment_helper.php'] ?? '';
thibitisha(strpos($helper, 'snippePaymentStatus(') !== false,
    'retryPaymentTransaction() inauliza gateway yenyewe (siyo endpoint pekee)');
thibitisha(strpos($helper, 'kwaniniHatuwezikukopesha(') !== false,
    'completeVoucherPayment() inapitia lango la uthibitisho');
thibitisha(strpos($helper, 'andikaJaribioLaKurejesha(') !== false,
    'kila jaribio la kurejesha linaandikwa kwenye audit');

kikundi('STATIC: vikomo vya cash-out vinatoka kwa gateway, siyo namba bandia');

$cash = $files['cash_out.php'] ?? '';
thibitisha(strpos($cash, "define('MAX_PAYOUT', SNIPPE_PAYOUT_MAX)") !== false,
    'MAX_PAYOUT inatoka SNIPPE_PAYOUT_MAX (ilikuwa 5,000,000 iliyobuniwa)');
thibitisha(strpos($cash, "define('MIN_PAYOUT', SNIPPE_PAYOUT_MIN)") !== false,
    'MIN_PAYOUT inatoka SNIPPE_PAYOUT_MIN');
thibitisha(strpos($cash, '!PAYOUTS_ENABLED') !== false,
    'swichi ya dharura inakaguliwa upande wa server');

$conf = $files['config.php'] ?? '';
thibitisha(preg_match("/SNIPPE_PAYOUT_MAX.*?:\s*1000000/s", $conf) === 1,
    'SNIPPE_PAYOUT_MAX default = 1,000,000 (ushahidi: kukataliwa kwa ombi #95)');

kikundi('STATIC: webhook inakagua KIASI, siyo saini pekee');

$wh = $files['snippe_webhook.php'] ?? '';
thibitisha(strpos($wh, 'KIASI HAKILINGANI') !== false,
    'webhook inakataa kiasi kisicholingana');
thibitisha(strpos($wh, 'UTHIBITISHO_WEBHOOK') !== false,
    'webhook inatoa uthibitisho wake');

kikundi('STATIC: cash-out iliyokwama inaweza kutafutwa kwa rejea YETU');

$client = $files['snippe_client.php'] ?? '';
thibitisha(strpos($client, 'function snippeFindPayoutByOurRef') !== false,
    'snippeFindPayoutByOurRef() ipo (ombi #12 lilikwama mwezi bila hii)');
$poll = $files['poll_payouts.php'] ?? '';
thibitisha(strpos($poll, 'continue;') === false
           || strpos($poll, 'HALIRUKWI tena') !== false,
    'poll_payouts.php hairuki tena ombi lisilo na reference');
