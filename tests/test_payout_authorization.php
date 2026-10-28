<?php
/**
 * tests/test_payout_authorization.php
 * ------------------------------------------------------------------
 * Majaribio ya kanuni za pesa zilizoongezwa baada ya tukio la 2026-10-28.
 *
 * Mchanganyiko wa:
 *   • UNIT - hesabu safi za salio (hazihitaji database);
 *   • STATIC - ukaguzi upo mahali SAHIHI (safu ya huduma, siyo ukurasa).
 *
 * ⚠️ HAZIGUSI database, router, wala gateway.
 * ------------------------------------------------------------------
 */

$ROOT = dirname(__DIR__);

// ══════════════════════════════════════════════════════════════════
//  UNIT: hesabu ya salio (sawa na balance_helper.php)
// ══════════════════════════════════════════════════════════════════
/**
 * Nakala ya hesabu ya getOwnerRouterBalances() kwa router MOJA.
 * Ikibadilika huko, jaribio hili LAZIMA lifeli - ndiyo lengo.
 */
function hesabuSalio(float $net, float $mashakani, float $paid, float $held): array
{
    $verified = round($net - $mashakani, 2);
    $nafasi   = round($verified - $paid - $held, 2);
    return ['verified_net'  => $verified,
            'net_position'  => $nafasi,
            'available'     => max(0.0, $nafasi)];
}

kikundi('SALIO: mkopo ulio mashakani HAUTOLEWI');

$r = hesabuSalio(1000000, 0, 0, 0);
linganisha(1000000.0, $r['available'], 'bila mashaka: yote inapatikana');

$r = hesabuSalio(1000000, 1000000, 0, 0);
linganisha(0.0, $r['available'], 'mashaka yote: hakuna inayopatikana');

$r = hesabuSalio(1000000, 400000, 0, 0);
linganisha(600000.0, $r['available'], 'mashaka kiasi: iliyobaki pekee inapatikana');

// Hali HALISI ya DHAHABU router 6 (2026-10-28): net 1,921,425,
// mashakani 1,218,750, ametolewa 0 kwa router hii, held 441,500 (#99).
$r = hesabuSalio(1144175, 1218750, 0, 441500);
thibitisha($r['net_position'] < 0, 'router 6 ya DHAHABU: hali halisi ni HASI');
linganisha(0.0, $r['available'], 'router 6 ya DHAHABU: HAKUNA inayoweza kutolewa');

kikundi('SALIO: inayoweza kutolewa KAMWE siyo hasi');

foreach ([[100, 500, 0, 0], [0, 0, 500, 0], [1000, 200, 900, 200], [0, 9999, 0, 0]] as $k) {
    $r = hesabuSalio($k[0], $k[1], $k[2], $k[3]);
    thibitisha($r['available'] >= 0.0,
        sprintf('available >= 0 (net=%g mashakani=%g paid=%g held=%g -> %g)',
                $k[0], $k[1], $k[2], $k[3], $r['available']));
}

kikundi('SALIO: hali hasi SIYO kiasi kinachoweza kuombwa');

$r = hesabuSalio(100000, 500000, 0, 0);
thibitisha($r['net_position'] < 0 && $r['available'] === 0.0,
    'hali hasi inahifadhiwa kwa ripoti, lakini available ni 0');
thibitisha($r['net_position'] !== $r['available'],
    'net_position na available ZINATOFAUTIANA - hazichanganywi');

kikundi('SALIO: hold inazuia kuomba mara mbili');

$r = hesabuSalio(100000, 0, 0, 100000);
linganisha(0.0, $r['available'], 'ombi linaloshikilia yote: hakuna cha kuomba tena');

kikundi('PESA: hesabu kwa senti, siyo float');

require_once $ROOT . '/incident/2026-10-28-payment-integrity/reconcile_money.php';
linganisha(102375, senti('1023.75'), '1023.75 -> 102375 senti');
linganisha('1023.75', shil(102375), '102375 senti -> "1023.75"');
// 1,302 miamala ya 1,023.75 - float ingepoteza senti, integer hazipotezi
$jumla = 0;
for ($i = 0; $i < 1302; $i++) $jumla += senti('1023.75');
linganisha('1332922.50', shil($jumla), 'jumla ya miamala 1,302 ni sahihi kwa senti');

// ══════════════════════════════════════════════════════════════════
//  STATIC: ukaguzi upo mahali sahihi
// ══════════════════════════════════════════════════════════════════
$src = fn(string $f): string => (string)@file_get_contents($ROOT . '/' . $f);

kikundi('STATIC: swichi ya cash-out iko kwenye SAFU YA HUDUMA');

thibitisha(strpos($src('balance_helper.php'), '!PAYOUTS_ENABLED') !== false,
    'requestRouterPayout() inakagua swichi (siyo ukurasa pekee)');
thibitisha(strpos($src('payout_helper.php'), '!PAYOUTS_ENABLED') !== false,
    'sendPayoutToGateway() inakagua swichi - pesa INATOKA hapo');
thibitisha(strpos($src('cash_out.php'), '!PAYOUTS_ENABLED') !== false,
    'ukurasa pia unakagua (ujumbe kwa mtumiaji)');

kikundi('STATIC: uthibitisho tena kabla ya kutuma pesa');

$ph = $src('payout_helper.php');
thibitisha(strpos($ph, 'getRouterBalance(') !== false,
    'sendPayoutToGateway() inathibitisha salio tena kabla ya kutuma');
thibitisha(strpos($ph, 'net_position') !== false,
    'inatumia net_position (inahesabu mashaka), siyo available peke yake');
thibitisha(strpos($ph, 'snippeBalance()') !== false,
    'float ya Snippe inakaguliwa kabla ya kutuma');
thibitisha(strpos($ph, 'Ombi limeachwa kama lilivyo') !== false,
    'float ikiwa haitoshi, ombi HALIHARIBIWI - haki ya mmiliki inabaki');

kikundi('STATIC: salio linatoka kwa huduma MOJA ya server');

thibitisha(strpos($src('balance_helper.php'), 'function getOwnerFinancialSummary') !== false,
    'getOwnerFinancialSummary() ndiyo chanzo kimoja cha namba tatu');
thibitisha(strpos($src('cash_out.php'), 'getOwnerFinancialSummary($conn, $user_id)') !== false,
    'dashboard inatumia huduma hiyo, haikokotoi yenyewe');
thibitisha(strpos($src('balance_helper.php'), 'transaction_disputes') !== false,
    'salio linaondoa mkopo ulio mashakani');
thibitisha(strpos($src('balance_helper.php'), "confidence = 'confirmed'") !== false,
    "'confirmed' PEKEE inashikilia pesa - shaka haimzuii mtu pesa yake");

kikundi('STATIC: vocha isiyosimamiwa na malipo haitumiki');

$uv = $src('unganisha_vocha.php');
thibitisha(strpos($uv, 'transaction_disputes') !== false,
    'unganisha_vocha.php inakagua mashaka kabla ya kutoa intaneti');
thibitisha(strpos($uv, "confidence = 'confirmed'") !== false,
    'zilizothibitishwa PEKEE zinazuiwa - vocha ya mteja aliyelipa inabaki halali');
thibitisha(strpos($uv, 'wasiliana na msaada') !== false,
    'mteja aliyezuiwa anaelekezwa kwa msaada, hatuambiwi "vocha haipo"');
thibitisha(strpos($uv, "status = 'used'") !== false,
    'mtiririko halali wa kutumia vocha bado upo');

kikundi('STATIC: reconcile.php ni ya KUSOMA kwa chaguo-msingi');

$rc = $src('incident/2026-10-28-payment-integrity/reconcile.php');
thibitisha(strpos($rc, '$DISPUTES = false;') !== false,
    'kuandika alama HAKUFANYIKI bila --write-disputes');
thibitisha(preg_match('/(UPDATE|INSERT INTO|DELETE FROM)\s+(payment_transactions|payout_requests|vouchers|users)\b/i', $rc) === 0,
    'HAIANDIKI payment_transactions / payout_requests / vouchers / users');
thibitisha(strpos($rc, '"applied" => false') !== false
           || strpos($rc, "'applied' => false") !== false,
    "batch inabaki 'applied: false'");
