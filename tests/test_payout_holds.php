<?php
/**
 * tests/test_payout_holds.php — kizuizi cha cash-out cha reseller mmoja
 * ------------------------------------------------------------------
 * Majaribio ya UNIT na STATIC (hayahitaji database). Yanathibitisha
 * mambo matatu ambayo ni rahisi kuvunja wakati wa kuhariri:
 *
 *   1. kizuizi kipo kwenye NJIA ZOTE MBILI za pesa (kuomba + kutuma);
 *   2. kizuizi HAKIGUSI kukokotoa salio;
 *   3. kizuizi HAKIGUSI mauzo ya vocha, malipo ya wateja, wala
 *      PAYOUTS_ENABLED ya dunia yote.
 *
 * Majaribio ya database (kuzuia kwa kweli, mbio, idempotency) yako
 * kwenye tests/test_payout_hold_db.php.
 * ------------------------------------------------------------------
 */

$ROOT = dirname(__DIR__);
require_once $ROOT . '/payout_hold_helper.php';

$HOLD   = file_get_contents($ROOT . '/payout_hold_helper.php');
$BAL    = file_get_contents($ROOT . '/balance_helper.php');
$PAYOUT = file_get_contents($ROOT . '/payout_helper.php');
$MIGH   = file_get_contents($ROOT . '/migrations/2026-10-30_payout_holds.sql');
$ADMINP = file_get_contents($ROOT . '/admin_payout_holds.php');

/**
 * Kanuni PEKEE: inaondoa comments NA maandishi ya HTML.
 *
 * Hii ni muhimu: faili hizi zinaELEZA kwa maneno kwamba hazigusi
 * PAYOUTS_ENABLED. Jaribio lingelinganisha maelezo yenyewe na
 * kupita/kufeli kwa sababu isiyo sahihi.
 */
if (!function_exists('kanuniPekeeH')) {
    function kanuniPekeeH(string $php): string
    {
        $out = '';
        foreach (token_get_all($php) as $t) {
            if (is_array($t)) {
                if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue;
                if ($t[0] === T_INLINE_HTML) continue;
                $out .= $t[1];
            } else {
                $out .= $t;
            }
        }
        return $out;
    }
}
/** Inaondoa comments za SQL NA maandishi yaliyo ndani ya quotes. */
if (!function_exists('sqlPekeeH')) {
    function sqlPekeeH(string $sql): string
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        return preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $sql);
    }
}

$HOLD_CODE   = kanuniPekeeH($HOLD);
$BAL_CODE    = kanuniPekeeH($BAL);
$PAYOUT_CODE = kanuniPekeeH($PAYOUT);
$ADMIN_CODE  = kanuniPekeeH($ADMINP);
$MIGH_CODE   = sqlPekeeH($MIGH);

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: idhini ya mtendaji');
// ══════════════════════════════════════════════════════════════════

thibitisha(payoutHoldActorAllowed(['id' => 2, 'role' => 'admin']),
    'admin anaruhusiwa kuweka/kuachia hold');
thibitisha(!payoutHoldActorAllowed(['id' => 13, 'role' => 'user']),
    'reseller HARUHUSIWI (hawezi kujiachia mwenyewe)');
thibitisha(!payoutHoldActorAllowed(['id' => 0, 'role' => 'admin']),
    'id=0 inakataliwa (hakuna mtendaji halisi)');
thibitisha(!payoutHoldActorAllowed(['role' => 'admin']),
    'bila id inakataliwa');
thibitisha(!payoutHoldActorAllowed([]),
    'array tupu inakataliwa');
thibitisha(payoutHoldActorAllowed(['id' => 2, 'role' => ' ADMIN ']),
    'jukumu linasafishwa (trim + lowercase)');
linganisha(['admin'], payoutHoldAuthorizedRoles(),
    'admin PEKEE anaruhusiwa - orodha ni wazi');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: kizuizi kiko kwenye NJIA ZOTE MBILI za pesa');
// ══════════════════════════════════════════════════════════════════

// Hii ndiyo kinga kuu. Kuzuia ukurasa mmoja hakutoshi.
thibitisha(str_contains($BAL_CODE, 'payoutActiveHold($conn, $user_id, $router_id)'),
    'requestRouterPayout() inakagua hold (njia ya KUOMBA)');
thibitisha(str_contains($PAYOUT_CODE, 'payoutActiveHold($conn, (int)$w[\'user_id\']'),
    'sendPayoutToGateway() inakagua hold (njia ya KUTUMA - pesa INATOKA hapo)');

// Ukaguzi LAZIMA uwe NDANI ya transaction, baada ya lock ya mtumiaji.
$pos_lock  = strpos($BAL_CODE, 'FROM users WHERE id = ? FOR UPDATE');
$pos_hold  = strpos($BAL_CODE, 'payoutActiveHold');
$pos_begin = strpos($BAL_CODE, '$conn->begin_transaction()');
thibitisha($pos_begin !== false && $pos_lock !== false && $pos_hold !== false,
    'vipengele vyote vitatu vipo kwenye requestRouterPayout()');
thibitisha($pos_begin < $pos_hold,
    'ukaguzi wa hold uko NDANI ya transaction');
thibitisha($pos_lock < $pos_hold,
    'ukaguzi wa hold uko BAADA ya lock ya mtumiaji (mbio haziwezi kupita)');

// Na LAZIMA uwe kabla ya INSERT ya ombi.
$pos_ins = strpos($BAL_CODE, 'INSERT INTO payout_requests');
thibitisha($pos_hold < $pos_ins,
    'hold inakaguliwa KABLA ya kuunda ombi, siyo baada');

// payoutHoldPlace() inashika lock ILE ILE - ndiyo inayofanya mbio zisipite.
thibitisha(str_contains($HOLD_CODE, 'FROM users WHERE id = ? FOR UPDATE'),
    'payoutHoldPlace() inashika lock ILE ILE ya mtumiaji');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: HAIGUSI kukokotoa salio');
// ══════════════════════════════════════════════════════════════════

// Kama hold ingepunguza salio, kuachia hold kungehitaji kurudisha
// salio - na hapo ndipo makosa ya hesabu huzaliwa.
$fn_bodies = [];
if (preg_match_all('/^function (\w+)\s*\(/m', $BAL_CODE, $mm, PREG_OFFSET_CAPTURE)) {
    $names = array_column($mm[1], 0);
    $offs  = array_column($mm[0], 1);
    $offs[] = strlen($BAL_CODE);
    foreach ($names as $i => $nm) {
        $fn_bodies[$nm] = substr($BAL_CODE, $offs[$i], $offs[$i + 1] - $offs[$i]);
    }
}
foreach (['getOwnerRouterBalances', 'getRouterBalance', 'getOwnerFinancialSummary',
          'calculateTransactionFee', 'calculateNetAmount', 'payoutTotalCost'] as $fn) {
    thibitisha(isset($fn_bodies[$fn]), "function {$fn} imepatikana kwa uchunguzi");
    thibitisha(isset($fn_bodies[$fn])
        && !preg_match('/payoutActiveHold|payout_hold/', $fn_bodies[$fn]),
        "{$fn}() HAIJUI hold - salio halibadiliki");
}
thibitisha(isset($fn_bodies['requestRouterPayout'])
    && str_contains($fn_bodies['requestRouterPayout'], 'payoutActiveHold'),
    'requestRouterPayout() NDIYO function PEKEE inayokagua hold');

// Jedwali za hold hazipaswi kutajwa kwenye query ya kukokotoa.
thibitisha(!preg_match('/SUM\([^)]*\)[^;]*payout_holds/i', $BAL_CODE),
    'hakuna SUM() inayogusa payout_holds');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: HAIZIMI mfumo, HAIZUII mauzo');
// ══════════════════════════════════════════════════════════════════

linganisha(0, substr_count($HOLD_CODE, 'PAYOUTS_ENABLED'),
    'payout_hold_helper.php HAIGUSI PAYOUTS_ENABLED (swichi ya dunia yote)');
linganisha(0, substr_count($ADMIN_CODE, 'PAYOUTS_ENABLED'),
    'admin_payout_holds.php HAIGUSI PAYOUTS_ENABLED');

// Hold HAIPASWI kugusa vocha, malipo ya wateja, wala router.
foreach (['vouchers', 'voucher_attempts', 'payment_transactions',
          'mikrotik_configs', 'access_points', 'active_users'] as $t) {
    thibitisha(!preg_match('/(INSERT INTO|UPDATE|DELETE FROM)\s+' . $t . '/i', $HOLD_CODE),
        "payout_hold_helper.php HAIANDIKI kwenye {$t}");
}
thibitisha(!preg_match('/UPDATE\s+users/i', $HOLD_CODE),
    'hold HAIBADILISHI users (hakuna status/balance/role inayoguswa)');
thibitisha(!preg_match('/(INSERT INTO|UPDATE|DELETE FROM)\s+payout_requests/i', $HOLD_CODE),
    'hold HAIGUSI payout_requests - inazuia, haiandiki upya historia');
thibitisha(!preg_match('/(UPDATE|DELETE FROM)\s+transaction_disputes/i', $HOLD_CODE),
    'hold HAIGUSI mabishano');

// Ujumbe kwa reseller LAZIMA umwambie kwamba biashara inaendelea.
$msg = payoutHoldBlockMessage(['found' => true, 'hold' =>
        ['hold_ref' => 'PHD-1', 'scope' => 'account', 'router_id' => null,
         'reason' => 'ukaguzi', 'authorization_ref' => 'MGMT-1']]);
thibitisha(str_contains($msg, 'SALAMA'), 'ujumbe unasema salio ni salama');
thibitisha(str_contains($msg, 'ZINAENDELEA'), 'ujumbe unasema huduma zinaendelea');
thibitisha(!str_contains($msg, 'MGMT-1'),
    'ujumbe kwa reseller HAUVUJI rejea ya idhini ya ndani');
thibitisha(!str_contains($msg, 'PHD-1'),
    'ujumbe kwa reseller HAUVUJI namba ya hold');

$smsg = payoutHoldBlockMessage(['found' => true, 'hold' =>
        ['hold_ref' => 'PHD-1', 'scope' => 'router', 'router_id' => 7,
         'reason' => 'ukaguzi', 'authorization_ref' => 'MGMT-1']], true);
thibitisha(str_contains($smsg, 'PHD-1'), 'ujumbe wa staff unataja hold');
thibitisha(str_contains($smsg, 'MGMT-1'), 'ujumbe wa staff unataja idhini');
thibitisha(str_contains($smsg, 'router 7'), 'ujumbe wa staff unataja router');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: inafeli kwa KUFUNGA');
// ══════════════════════════════════════════════════════════════════

// Jedwali likikosekana, hatuwezi kuthibitisha kwamba hakuna kizuizi -
// hivyo hatutoi pesa. Kinyume chake (kuruhusu) kingefanya kudondosha
// jedwali kuwa njia ya kuzunguka kizuizi.
thibitisha(str_contains($HOLD_CODE, "'migration_missing'"),
    'hali ya jedwali lililopotea ina code yake');
thibitisha(preg_match('/1146.*\n.*\n.*found.*=>\s*true/s', $HOLD_CODE)
        || str_contains($HOLD_CODE, "['found' => true, 'hold' => null"),
    'jedwali lililopotea linarudisha found=TRUE (inazuia, siyo kuruhusu)');

$fc = payoutHoldBlockMessage(['found' => true, 'hold' => null,
                              'error' => 'migration_missing'], true);
thibitisha(str_contains($fc, '2026-10-30_payout_holds.sql'),
    'ujumbe wa staff unataja migration inayohitajika');
$fcu = payoutHoldBlockMessage(['found' => true, 'hold' => null,
                               'error' => 'migration_missing']);
thibitisha(str_contains($fcu, 'salama'),
    'ujumbe kwa reseller unamhakikishia kwamba salio ni salama');
thibitisha(!str_contains($fcu, '.sql'),
    'ujumbe kwa reseller HAUVUJI maelezo ya kiufundi');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: sababu na idhini hazina default');
// ══════════════════════════════════════════════════════════════════

thibitisha(str_contains($HOLD_CODE, "'missing_reason'"),
    'sababu tupu ina code ya kosa');
thibitisha(str_contains($HOLD_CODE, "'missing_authorization'"),
    'idhini tupu ina code ya kosa');
thibitisha(str_contains($HOLD_CODE, "'not_reconciled'"),
    'kuachia bila upatanishi ina code ya kosa');
// Ukaguzi ni kwa JEDWALI MOJA MOJA, siyo faili yote. `payout_hold_events`
// ina haki ya kuwa na default kwenye `reason`: tukio la kuzuia linaweza
// kutokea bila sababu ya maandishi. Jedwali za UAMUZI (hold na kuachiwa)
// HAZINA haki hiyo - hapo sababu ndiyo ushahidi.
if (!function_exists('jedwaliH')) {
    function jedwaliH(string $sql, string $jina): string
    {
        if (preg_match('/CREATE TABLE IF NOT EXISTS\s+' . preg_quote($jina, '/')
                     . '\s*\((.*?)\n\)\s*ENGINE/s', $sql, $m)) {
            return $m[1];
        }
        return '';
    }
}
foreach (['payout_holds', 'payout_hold_releases'] as $tb) {
    $blk = jedwaliH($MIGH_CODE, $tb);
    thibitisha($blk !== '', "jedwali {$tb} limepatikana kwa uchunguzi");
    thibitisha($blk !== ''
        && !preg_match('/reason\s+VARCHAR\(\d+\)\s+NOT NULL\s+DEFAULT/i', $blk),
        "{$tb}.reason HAINA DEFAULT");
    thibitisha($blk !== ''
        && !preg_match('/authorization_ref\s+VARCHAR\(\d+\)\s+NOT NULL\s+DEFAULT/i', $blk),
        "{$tb}.authorization_ref HAINA DEFAULT");
    thibitisha($blk !== '' && preg_match('/reason\s+VARCHAR\(\d+\)\s+NOT NULL/i', $blk),
        "{$tb}.reason ni NOT NULL");
    thibitisha($blk !== '' && preg_match('/authorization_ref\s+VARCHAR\(\d+\)\s+NOT NULL/i', $blk),
        "{$tb}.authorization_ref ni NOT NULL");
}

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: migration ina kinga zinazohitajika');
// ══════════════════════════════════════════════════════════════════

thibitisha(str_contains($MIGH, 'uq_hold_authorization'),
    'IDHINI MOJA = HOLD MOJA imetekelezwa na database');
thibitisha(str_contains($MIGH, 'router_key'),
    'router_key ipo - NULL kwenye UNIQUE haifanyi kazi kwa MySQL');
thibitisha(str_contains($MIGH, 'IFNULL(router_id, 0)'),
    'router_key inabadilisha NULL kuwa 0 ili UNIQUE ifanye kazi');
thibitisha(str_contains($MIGH, 'uq_release_hold'),
    'hold MOJA inaachiwa MARA MOJA');
thibitisha(str_contains($MIGH, 'chk_hold_scope'),
    'CHECK inahakikisha scope na router_id zinalingana');
thibitisha(substr_count($MIGH, "SIGNAL SQLSTATE '45000'") === 6,
    'trigger SITA za ongeza-pekee (holds, releases, events x UPDATE/DELETE)');
thibitisha(str_contains($MIGH, 'ON DELETE RESTRICT'),
    'kuachiwa hakuwezi kuachwa bila hold yake');
thibitisha(str_contains($MIGH, 'ENGINE=InnoDB'),
    'InnoDB - inahitajika kwa transaction na FOR UPDATE');
thibitisha(!preg_match('/\bFLOAT\b|\bDOUBLE\b/i', $MIGH_CODE),
    'hakuna FLOAT/DOUBLE - kiasi ni DECIMAL');
thibitisha(str_contains($MIGH, 'CREATE TABLE IF NOT EXISTS')
        && str_contains($MIGH, 'DROP TRIGGER IF EXISTS'),
    'migration inaweza kukimbia mara mbili bila kosa');

// Hakuna UPDATE mahali popote: kuachia ni row MPYA.
thibitisha(!preg_match('/UPDATE\s+payout_holds/i', $HOLD_CODE),
    'safu ya huduma HAIFANYI UPDATE kwenye payout_holds');
thibitisha(!preg_match('/DELETE\s+FROM\s+payout_hold/i', $HOLD_CODE),
    'safu ya huduma HAIFUTI hold wala kuachiwa');

// ══════════════════════════════════════════════════════════════════
kikundi('HOLD: upeo (scope) ni finyu');
// ══════════════════════════════════════════════════════════════════

// scope='account' LAZIMA iwe na router_id NULL (CHECK inadai hivi);
// safu ya huduma inailazimisha badala ya kuacha database ikatae.
thibitisha(str_contains($HOLD_CODE, '$rid = null;'),
    'scope=account inalazimisha router_id kuwa NULL');
thibitisha(str_contains($HOLD_CODE, "'missing_router'"),
    'scope=router bila router_id inakataliwa');
thibitisha(str_contains($HOLD_CODE, "'bad_scope'"),
    'scope isiyojulikana inakataliwa');

// Query ya kutafuta hold inazingatia scope kwa usahihi.
thibitisha(str_contains($HOLD, "h.scope = 'account'")
        && str_contains($HOLD, "h.scope = 'router' AND h.router_id = ?"),
    'account inazuia routers zote; router inazuia MOJA pekee');
thibitisha(str_contains($HOLD, 'r.id IS NULL'),
    '"inafanya kazi" ni JOIN na kuachiwa - siyo column inayoandikwa upya');
thibitisha(str_contains($HOLD, 'h.user_id = ?'),
    'hold inatafutwa kwa MTUMIAJI - haigusi resellers wengine');
