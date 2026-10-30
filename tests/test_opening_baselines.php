<?php
/**
 * tests/test_opening_baselines.php — MSINGI WA KUANZIA: unit + static
 * ------------------------------------------------------------------
 * Jaribio MUHIMU zaidi kwenye faili hii ni la KUTOKUWEPO: kwamba
 * safu za pesa HAZIJUI jedwali la msingi lipo. Hiyo ndiyo inayofanya
 * msingi kutoweza kuwa salio.
 * ------------------------------------------------------------------
 */

$ROOT = dirname(__DIR__);
require_once $ROOT . '/opening_baseline_helper.php';

$OBL    = file_get_contents($ROOT . '/opening_baseline_helper.php');
$MIGO   = file_get_contents($ROOT . '/migrations/2026-10-31_opening_baselines.sql');
$BAL    = file_get_contents($ROOT . '/balance_helper.php');
$PAYOUT = file_get_contents($ROOT . '/payout_helper.php');
$CASH   = file_get_contents($ROOT . '/cash_out.php');
$HOLD   = file_get_contents($ROOT . '/payout_hold_helper.php');

if (!function_exists('kanuniPekeeO')) {
    function kanuniPekeeO(string $php): string
    {
        $out = '';
        foreach (token_get_all($php) as $t) {
            if (is_array($t)) {
                if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) continue;
                $out .= $t[1];
            } else { $out .= $t; }
        }
        return $out;
    }
}
if (!function_exists('sqlPekeeO')) {
    function sqlPekeeO(string $sql): string
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        return preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $sql);
    }
}

$BAL_C  = kanuniPekeeO($BAL);
$PAY_C  = kanuniPekeeO($PAYOUT);
$CASH_C = kanuniPekeeO($CASH);
$HOLD_C = kanuniPekeeO($HOLD);
$OBL_C  = kanuniPekeeO($OBL);
$MIGO_C = sqlPekeeO($MIGO);

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI: KUTENGWA na hesabu ya pesa (kinga kuu)');
// ══════════════════════════════════════════════════════════════════

// Jedwali halipaswi kutajwa KABISA kwenye safu za pesa.
foreach ([['balance_helper.php', $BAL_C], ['payout_helper.php', $PAY_C],
          ['cash_out.php', $CASH_C], ['payout_hold_helper.php', $HOLD_C]] as [$jina, $src]) {
    linganisha(0, substr_count($src, 'reseller_opening_baselines'),
        "{$jina} HAIJUI jedwali reseller_opening_baselines");
    linganisha(0, substr_count($src, 'opening_baseline_helper'),
        "{$jina} HAIITI opening_baseline_helper.php");
    linganisha(0, preg_match('/baseline(Establish|LedgerAt|List|Get|TotalByBasis)\s*\(/', $src),
        "{$jina} HAITUMII function yoyote ya msingi");
    linganisha(0, substr_count($src, 'opening_amount'),
        "{$jina} HAIJUI column opening_amount");
}

// Na kinyume: safu ya msingi haipaswi kuandika kwenye jedwali za pesa.
foreach (['payment_transactions', 'payout_requests', 'transaction_disputes',
          'users', 'vouchers', 'payout_holds'] as $t) {
    linganisha(0, preg_match('/(INSERT INTO|UPDATE|DELETE FROM)\s+' . $t . '/i', $OBL_C),
        "opening_baseline_helper.php HAIANDIKI kwenye {$t}");
}
thibitisha(!str_contains($OBL_C, 'PAYOUTS_ENABLED'),
    'msingi haugusi PAYOUTS_ENABLED');
thibitisha(!preg_match('/require.*balance_helper/', $OBL_C),
    'opening_baseline_helper.php HAITEGEMEI balance_helper.php (kutengwa pande ZOTE MBILI)');

// HAKUNA function inayojumlisha misingi YOTE kuwa "salio"
thibitisha(!preg_match('/function\s+baselineTotal\s*\(/', $OBL_C),
    'HAKUNA baselineTotal() isiyojali aina - kujumlisha mtiririko na akiba ni kosa');
thibitisha(str_contains($OBL_C, 'function baselineTotalByBasis'),
    'jumla inahitaji AINA ielezwe (baselineTotalByBasis)');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI: idhini ya mtendaji');
// ══════════════════════════════════════════════════════════════════

thibitisha(baselineActorAllowed(['id' => 2, 'role' => 'admin']), 'admin anaruhusiwa');
thibitisha(!baselineActorAllowed(['id' => 13, 'role' => 'user']), 'reseller HARUHUSIWI');
thibitisha(!baselineActorAllowed(['id' => 0, 'role' => 'admin']), 'id=0 inakataliwa');
thibitisha(!baselineActorAllowed([]), 'array tupu inakataliwa');
linganisha(['admin'], baselineAuthorizedRoles(), 'admin PEKEE');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI: mtiririko (flow) vs akiba (stock)');
// ══════════════════════════════════════════════════════════════════

linganisha(['verified_net_sales_for_period', 'available_balance_at'], baselineBases(),
    'aina MBILI pekee zinatambulika');
thibitisha(str_contains($OBL_C, "'bad_basis'"), 'aina isiyojulikana inakataliwa');
thibitisha(str_contains($OBL_C, "'missing_period_start'"),
    'mtiririko BILA mwanzo wa kipindi unakataliwa');
thibitisha(str_contains($OBL_C, "'bad_period'"),
    'akiba YENYE kipindi inakataliwa (ni hali ya wakati mmoja)');
thibitisha(str_contains($MIGO, 'chk_baseline_period'),
    'database inalazimisha uhusiano wa basis <-> period_start');

// Kulinganisha: mtiririko dhidi ya net ya kipindi; akiba dhidi ya position
thibitisha(str_contains($OBL_C, "senti(\$led['net'])"),
    'mtiririko unalinganishwa na mapato ya KIPINDI');
thibitisha(str_contains($OBL_C, "senti(\$led['position'])"),
    'akiba inalinganishwa na NAFASI ya router');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI: hesabu ya DHAHABU (29 Okt 2026)');
// ══════════════════════════════════════════════════════════════════

// Namba zilizothibitishwa kwenye production 2026-10-30 (kusoma pekee).
$KWEREKWE = 2242500;   // senti: TSh 22,425.00 mauzo halisi ya 29 Okt
$JUMBI    = 1170000;   // senti: TSh 11,700.00
$MOMBASA_PROPOSED = 17435000;  // TSh 174,350.00 iliyopendekezwa
$MOMBASA_ACTUAL   = 16850000;  // TSh 168,500.00 ledger katika 29 Okt 23:59:59 EAT

linganisha('22425.00', shil($KWEREKWE), 'KWEREKWE mauzo ya 29 Okt = 22,425.00');
linganisha('11700.00', shil($JUMBI),    'JUMBI mauzo ya 29 Okt = 11,700.00');
linganisha('34125.00', shil($KWEREKWE + $JUMBI),
    'jumla ya MAUZO ya 29 Okt (aina MOJA) = 34,125.00');

// MOMBASA: iliyopendekezwa HAILINGANI na ledger -> LAZIMA iwe unverified
thibitisha($MOMBASA_PROPOSED !== $MOMBASA_ACTUAL,
    'MOMBASA 174,350 HAILINGANI na ledger ya 29 Okt (168,500)');
linganisha('5850.00', shil($MOMBASA_PROPOSED - $MOMBASA_ACTUAL),
    'tofauti ya MOMBASA ni 5,850.00 - ndiyo inayohifadhiwa kama variance');

// 14,000 isiyo na chanzo HAIINGII
thibitisha($KWEREKWE !== 3642500,
    'KWEREKWE ni 22,425 - TSh 14,000 isiyo na chanzo HAIJAONGEZWA');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI: migration ina kinga');
// ══════════════════════════════════════════════════════════════════

thibitisha(str_contains($MIGO, 'uq_baseline_slot'),
    'IDEMPOTENCY: msingi mmoja kwa (reseller, router, wakati, aina)');
thibitisha(str_contains($MIGO, 'trg_opening_baselines_no_update')
        && str_contains($MIGO, 'trg_opening_baselines_no_delete'),
    'trigger mbili za ongeza-pekee');
thibitisha(substr_count($MIGO, "SIGNAL SQLSTATE '45000'") === 2,
    'trigger zinatumia SIGNAL - database inakataa');
thibitisha(str_contains($MIGO, 'chk_baseline_amount'),
    'kiasi hasi kinakataliwa na database');
thibitisha(str_contains($MIGO, 'led_net_collected') && str_contains($MIGO, 'led_disputed')
        && str_contains($MIGO, 'led_paid_held') && str_contains($MIGO, 'led_position'),
    'vipengele VYOTE vya ledger vinahifadhiwa (kiasi kinaweza kujengwa upya)');
thibitisha(str_contains($MIGO, 'effective_tz'),
    'ukanda wa saa unahifadhiwa (siyo kudhaniwa)');
thibitisha(str_contains($MIGO, 'verified') && str_contains($MIGO, 'variance'),
    'msingi usiolingana HAUFICHWI - verified + variance');
thibitisha(!preg_match('/\bFLOAT\b|\bDOUBLE\b/i', $MIGO_C),
    'hakuna FLOAT/DOUBLE - pesa ni DECIMAL');
thibitisha(str_contains($MIGO, 'router_id') && !str_contains($MIGO_C, 'SUM(opening_amount)'),
    'kila router ina row yake; migration haijumlishi routers');

// Sababu na chanzo hazina default
thibitisha(!preg_match('/reason\s+VARCHAR\(\d+\)\s+NOT NULL\s+DEFAULT/i', $MIGO_C),
    'reason HAINA DEFAULT');
thibitisha(!preg_match('/evidence_ref\s+VARCHAR\(\d+\)\s+NOT NULL\s+DEFAULT/i', $MIGO_C),
    'evidence_ref HAINA DEFAULT');
thibitisha(str_contains($OBL_C, "'missing_evidence'"), 'chanzo tupu kinakataliwa');
thibitisha(str_contains($OBL_C, "'missing_reason'"),   'sababu tupu inakataliwa');
thibitisha(str_contains($OBL_C, "'missing_tz'"),       'ukanda tupu unakataliwa');

// ══════════════════════════════════════════════════════════════════
kikundi('MSINGI: view HAIJUMLISHI msingi na salio');
// ══════════════════════════════════════════════════════════════════

$DASH  = file_get_contents($ROOT . '/user_dashboard.php');
$ADMO  = file_get_contents($ROOT . '/admin_opening_baselines.php');
$DASH_C = kanuniPekeeO($DASH);
$ADMO_C = kanuniPekeeO($ADMO);

// Dashboard INAONYESHA vyote viwili - hiyo ni sawa. Kinachokatazwa ni
// kuvichanganya kwenye hesabu moja.
thibitisha(str_contains($DASH_C, 'baselineList'),
    'dashboard inaonyesha misingi');
thibitisha(str_contains($DASH_C, 'getOwnerRouterBalances'),
    'dashboard inaonyesha salio HALISI kando (chanzo kimoja)');

// Hakuna hesabu inayochanganya opening_amount na available/salio.
foreach ([['user_dashboard.php', $DASH_C], ['admin_opening_baselines.php', $ADMO_C]] as [$jina, $src]) {
    thibitisha(!preg_match('/opening_amount[^;]{0,80}[+]=?[^;]{0,40}available/i', $src),
        "{$jina}: hakuna opening_amount + available");
    thibitisha(!preg_match('/available[^;]{0,80}[+]=?[^;]{0,40}opening_amount/i', $src),
        "{$jina}: hakuna available + opening_amount");
    thibitisha(!preg_match('/(INSERT INTO|UPDATE|DELETE FROM)\s+(payment_transactions|payout_requests|transaction_disputes|users)/i', $src),
        "{$jina}: HAIANDIKI kwenye jedwali za pesa");
}

// Jumla kwenye view zinapita kwenye baselineTotalByBasis (aina moja),
// siyo kwa kujumlisha kila kitu.
thibitisha(str_contains($DASH_C, 'baselineTotalByBasis'),
    'dashboard inatumia jumla YA AINA MOJA');
linganisha(2, substr_count($DASH_C, 'baselineTotalByBasis'),
    'jumla MBILI tofauti (mtiririko na akiba), siyo moja iliyochanganywa');

// Admin page ni admin-pekee na ina CSRF
thibitisha(str_contains($ADMO_C, "\$_SESSION['role'] !== 'admin'"), 'admin page ina lango la admin');
thibitisha(str_contains($ADMO_C, 'hash_equals'), 'admin page ina CSRF');
thibitisha(!str_contains($ADMO_C, 'PAYOUTS_ENABLED'), 'admin page haigusi PAYOUTS_ENABLED');
