<?php
/**
 * position_report.php — HALI YA KIFEDHA YA SASA (KUSOMA PEKEE)
 * ==================================================================
 * Inatengeneza ripoti ya hali HALISI ya kila reseller ikilinganishwa na
 * float ya Snippe ya SASA.
 *
 * ⚠️ HAIBADILISHI CHOCHOTE:
 *   • query zote ni SELECT;
 *   • endpoint za Snippe ni GET pekee (/v1/payments/balance, /v1/payments,
 *     /v1/payouts);
 *   • haiandiki transaction_disputes, payment_transactions, payout_requests,
 *     vouchers, wala users;
 *   • inaandika kwenye folda MPYA yenye muda - HAIFUTI ushahidi wa awali.
 *
 * HESABU ZOTE ZINAFANYIKA KWA SENTI (integer). Float hutumika pale tu
 * namba inapoandikwa kwa mtu.
 *
 * NJIA MBILI ZA KUJITEGEMEA (Phase 6):
 *   Njia 1 - kukokotoa upya kutoka ushahidi (Snippe + rekodi zetu);
 *   Njia 2 - huduma iliyowekwa live (getOwnerFinancialSummary()).
 * Tofauti yoyote inaonyeshwa, siyo kufichwa.
 *
 * Matumizi:
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php position_report.php
 * ==================================================================
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); die("CLI only.\n"); }

$APP = getenv('TECH5G_DIR') ?: '/var/www/tech5g/app';
chdir($APP);
require_once $APP . '/login_signup.php';     // $conn
require_once $APP . '/snippe_client.php';    // GET helpers
require_once $APP . '/balance_helper.php';   // huduma iliyowekwa live
require_once __DIR__ . '/reconcile_money.php'; // senti()/shil()

$PRIV = '/var/www/tech5g/private';
$STAMP = date('Ymd_His');
$OUT  = $PRIV . '/position_' . $STAMP;
foreach ($argv as $a) if (strncmp($a, '--out=', 6) === 0) $OUT = substr($a, 6);
@mkdir($OUT, 0750, true);
if (!is_dir($OUT)) { fwrite(STDERR, "Siwezi kutengeneza {$OUT}\n"); exit(2); }

function say(string $s): void { echo $s . "\n"; }
function rows($conn, string $sql): array {
    $r = $conn->query($sql);
    if (!$r) { fwrite(STDERR, "SQL: " . $conn->error . "\n"); exit(3); }
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return $o;
}
/** Ficha namba ya simu: 255772***27 */
function maskPhone(string $p): string {
    $p = preg_replace('/\D/', '', $p);
    return strlen($p) < 8 ? '***' : substr($p, 0, 6) . '***' . substr($p, -2);
}
/** Ficha rejea: SN1793…2506 */
function maskRef(string $r): string {
    return strlen($r) < 12 ? $r : substr($r, 0, 6) . '…' . substr($r, -4);
}

// ══════════════════════════════════════════════════════════════════
//  PHASE 1 — muda na hali ya chanzo
// ══════════════════════════════════════════════════════════════════
$db_time = rows($conn, "SELECT NOW() AS t, @@system_time_zone AS tz, VERSION() AS v")[0];
$T_DB    = $db_time['t'];
$TZ      = $db_time['tz'];
$T_START = gmdate('Y-m-d H:i:s');

say("=== PHASE 1: chanzo ===");
say("  DB snapshot : {$T_DB} (server tz {$TZ}), MySQL {$db_time['v']}");
say("  UTC now     : {$T_START}");

$users   = rows($conn, "SELECT id, username, IFNULL(email,'') email, IFNULL(phone,'') phone,
                               IFNULL(role,'') role, IFNULL(status,'') status FROM users ORDER BY id");
$routers = rows($conn, "SELECT router_id, user_id, IFNULL(router_label,'') lbl FROM mikrotik_configs ORDER BY router_id");
$txns    = rows($conn, "SELECT transaction_id, user_id, router_id, status, amount, fee_amount,
                               net_amount, IFNULL(gateway_reference,'') gref, created_at, updated_at
                          FROM payment_transactions");
$pouts   = rows($conn, "SELECT id, user_id, router_id, phone_number, amount, fee_amount, status,
                               IFNULL(external_id,'') ext, IFNULL(gateway_reference,'') gref,
                               IFNULL(fail_reason,'') reason, created_at, IFNULL(updated_at,'') updated_at
                          FROM payout_requests ORDER BY id");
$disputes = rows($conn, "SELECT transaction_id, user_id, router_id, net_amount, anomaly_class,
                                gateway_status, confidence, IFNULL(resolved_at,'') resolved_at,
                                IFNULL(resolution,'') resolution, detected_at
                           FROM transaction_disputes");
$vouchers = rows($conn, "SELECT status, COUNT(*) n FROM vouchers GROUP BY status");

say("  watumiaji {$db_time['v']}" === '' ? '' : sprintf(
    "  rekodi      : users %d, routers %d, txns %d, payouts %d, disputes %d",
    count($users), count($routers), count($txns), count($pouts), count($disputes)));

// ══════════════════════════════════════════════════════════════════
//  PHASE 2 — float ya Snippe (GET pekee)
// ══════════════════════════════════════════════════════════════════
say("\n=== PHASE 2: float ya Snippe (GET /v1/payments/balance) ===");
$T_BAL_REQ = gmdate('Y-m-d H:i:s');
$raw = snippeRequest('GET', '/v1/payments/balance', null, [], 20);
$T_BAL_GOT = gmdate('Y-m-d H:i:s');

$bal = ['ok' => false];
if ($raw['ok']) {
    $d = $raw['data'];
    $bal = [
        'ok'            => true,
        'available_c'   => isset($d['available']['value']) ? senti($d['available']['value']) : null,
        'balance_c'     => isset($d['balance']['value'])   ? senti($d['balance']['value'])   : null,
        'currency'      => $d['available']['currency'] ?? ($d['balance']['currency'] ?? '?'),
        'asset_scale'   => $d['available']['asset_scale'] ?? null,
        'api_version'   => $d['api_version'] ?? null,
        'object'        => $d['object'] ?? null,
        'extra_keys'    => array_values(array_diff(array_keys($d),
                              ['available','balance','api_version','object'])),
    ];
    say("  available   : " . $bal['currency'] . ' ' . shil($bal['available_c']));
    say("  balance     : " . $bal['currency'] . ' ' . shil($bal['balance_c']));
    say("  same pool?  : " . ($bal['available_c'] === $bal['balance_c']
                              ? 'ndiyo - hakuna pending/reserved iliyotengwa'
                              : 'HAPANA - zinatofautiana, angalia'));
    say("  api_version : " . ($bal['api_version'] ?? '-'));
    say("  extra keys  : " . ($bal['extra_keys'] ? implode(',', $bal['extra_keys']) : '(hakuna)'));
    say("  fetched     : {$T_BAL_REQ} -> {$T_BAL_GOT} UTC");
} else {
    say("  ⚠️  IMESHINDIKANA: " . $raw['error']);
    say("  float HAIJULIKANI - haitatumika kama ya sasa.");
}

// Snippe hawana wallet tofauti ya payout kwenye integration hii: payouts
// hutolewa kwenye float ile ile ya /v1/payments/balance (imethibitishwa
// 2026-09-22; snippe_client.php haina endpoint nyingine ya salio).
$pool_note = 'Snippe inaripoti pool MOJA kwenye integration hii: /v1/payments/balance. '
           . 'Hakuna endpoint tofauti ya "payout funding balance" kwenye snippe_client.php.';

// ══════════════════════════════════════════════════════════════════
//  PHASE 2b — ushahidi wa Snippe (GET, kurasa zote)
// ══════════════════════════════════════════════════════════════════
function pullAll(string $path, int $maxPages = 200): array {
    $items = []; $pages = 0;
    for ($off = 0; $pages < $maxPages; $off += 100, $pages++) {
        $r = snippeRequest('GET', $path . '?limit=100&offset=' . $off, null, [], 45);
        if (!$r['ok']) return [$items, false, $pages, $r['error']];
        $b = $r['data']['items'] ?? [];
        foreach ($b as $i) $items[] = $i;
        if (count($b) < 100) return [$items, true, $pages + 1, 'ukurasa wa mwisho'];
    }
    return [$items, false, $pages, 'kikomo cha kurasa'];
}
say("\n=== PHASE 2b: ushahidi wa Snippe ===");
$T_EV_START = gmdate('Y-m-d H:i:s');
[$sn_pay, $pay_full, $pay_pages, $pay_note] = pullAll('/v1/payments');
[$sn_out, $out_full, $out_pages, $out_note] = pullAll('/v1/payouts');
$T_EV_END = gmdate('Y-m-d H:i:s');
say("  malipo   : " . count($sn_pay) . " (kurasa {$pay_pages}, kamili: " . ($pay_full ? 'NDIYO' : 'HAPANA') . ")");
say("  cash-out : " . count($sn_out) . " (kurasa {$out_pages}, kamili: " . ($out_full ? 'NDIYO' : 'HAPANA') . ")");
say("  fetched  : {$T_EV_START} -> {$T_EV_END} UTC");

$paid_ok = [];   // reference -> ['amount_c'=>int,'currency'=>str]
$pay_win = ['min' => null, 'max' => null];
foreach ($sn_pay as $p) {
    $st = snippeNormalizeStatus((string)($p['status'] ?? ''));
    $c  = substr((string)($p['created_at'] ?? ''), 0, 10);
    if ($c !== '') {
        if ($pay_win['min'] === null || $c < $pay_win['min']) $pay_win['min'] = $c;
        if ($pay_win['max'] === null || $c > $pay_win['max']) $pay_win['max'] = $c;
    }
    if ($st !== 'success') continue;
    $rec = ['amount_c' => senti($p['amount']['value'] ?? 0),
            'currency' => $p['amount']['currency'] ?? '?'];
    if (!empty($p['reference']))          $paid_ok[(string)$p['reference']] = $rec;
    if (!empty($p['external_reference'])) $paid_ok[(string)$p['external_reference']] ??= $rec;
}
$out_done = [];  // our PO ref -> payout object
foreach ($sn_out as $o) {
    if (snippeNormalizeStatus((string)($o['status'] ?? '')) !== 'success') continue;
    $our = (string)($o['metadata']['payout_id'] ?? '');
    if ($our !== '') $out_done[$our] = $o;
}

// ══════════════════════════════════════════════════════════════════
//  PHASE 3 — kukokotoa upya kwa kila reseller (NJIA 1, senti)
// ══════════════════════════════════════════════════════════════════
say("\n=== PHASE 3: kukokotoa upya (njia 1 - ushahidi) ===");

$owner_of_router = [];
foreach ($routers as $r) $owner_of_router[(int)$r['router_id']] = (int)$r['user_id'];

$disp_live = [];  // transaction_id -> net cents (confirmed & unresolved mark)
foreach ($disputes as $d) {
    if ($d['resolved_at'] !== '' || $d['confidence'] !== 'confirmed') continue;
    $disp_live[$d['transaction_id']] = senti($d['net_amount']);
}

$P = [];  // user_id -> figures in CENTS
$ensure = function (int $uid) use (&$P) {
    $P[$uid] ??= ['vg' => 0, 'vn' => 0, 'cp' => 0, 'cpf' => 0, 'held' => 0,
                  'disp' => 0, 'unres' => 0, 'rec_net' => 0, 'adj' => 0,
                  'routers' => [], 'unmatched' => 0];
};
foreach ($users as $u) $ensure((int)$u['id']);

$R = [];  // "uid:rid" -> per-router cents
$rk = fn(int $u, $r) => $u . ':' . (($r === null || $r === '') ? 'none' : (int)$r);
$ensureR = function (int $u, $r) use (&$R, $rk) { $R[$rk($u, $r)] ??=
    ['vg' => 0, 'vn' => 0, 'rec_net' => 0, 'disp' => 0, 'cp' => 0, 'cpf' => 0, 'held' => 0, 'n' => 0]; };

$unmatched = [];
foreach ($txns as $t) {
    $uid = (int)$t['user_id']; $ensure($uid);
    $rid = $t['router_id']; $ensureR($uid, $rid); $k = $rk($uid, $rid);
    if ($t['status'] !== 'completed') {
        // malipo yaliyofanikiwa Snippe lakini hali yetu siyo 'completed'
        if ($t['gref'] !== '' && isset($paid_ok[$t['gref']]) && $t['status'] !== 'duplicate') {
            $unmatched[] = ['code' => 'GATEWAY_PAID_NOT_CREDITED', 'tid' => $t['transaction_id'],
                'uid' => $uid, 'rid' => $rid, 'ref' => maskRef($t['gref']),
                'amount_c' => senti($t['amount']), 'internal' => $t['status'],
                'gateway' => 'completed', 'when' => $t['created_at'],
                'note' => 'mteja alilipa; mkopo haukutolewa'];
            $P[$uid]['unres'] += senti($t['amount']);
        }
        continue;
    }
    // hali yetu = 'completed'
    $P[$uid]['rec_net'] += senti($t['net_amount']);
    $R[$k]['rec_net']   += senti($t['net_amount']);
    $R[$k]['n']++;

    $ok = ($t['gref'] !== '' && isset($paid_ok[$t['gref']]));
    if ($ok) {
        // thibitisha KIASI pia, siyo hali peke yake
        $g = $paid_ok[$t['gref']];
        if ($g['amount_c'] !== senti($t['amount'])) {
            $unmatched[] = ['code' => 'AMOUNT_MISMATCH', 'tid' => $t['transaction_id'],
                'uid' => $uid, 'rid' => $rid, 'ref' => maskRef($t['gref']),
                'amount_c' => senti($t['amount']), 'internal' => 'completed',
                'gateway' => 'completed(' . shil($g['amount_c']) . ')', 'when' => $t['created_at'],
                'note' => 'kiasi chetu na cha gateway hazilingani'];
        }
        $P[$uid]['vg'] += senti($t['amount']); $P[$uid]['vn'] += senti($t['net_amount']);
        $R[$k]['vg']   += senti($t['amount']); $R[$k]['vn']   += senti($t['net_amount']);
    } else {
        $code = $t['gref'] === '' ? 'NO_GATEWAY_REFERENCE' : 'NOT_SUCCESSFUL_AT_GATEWAY';
        $marked = isset($disp_live[$t['transaction_id']]);
        $unmatched[] = ['code' => $code, 'tid' => $t['transaction_id'],
            'uid' => $uid, 'rid' => $rid, 'ref' => $t['gref'] === '' ? '(none)' : maskRef($t['gref']),
            'amount_c' => senti($t['amount']), 'internal' => 'completed',
            'gateway' => $t['gref'] === '' ? 'n/a' : 'not successful', 'when' => $t['created_at'],
            'note' => $marked ? 'imewekwa alama (inashikiliwa)' : 'HAIJAWEKWA ALAMA'];
        $P[$uid]['unmatched'] += senti($t['net_amount']);
        if ($marked) { $P[$uid]['disp'] += $disp_live[$t['transaction_id']];
                       $R[$k]['disp']   += $disp_live[$t['transaction_id']]; }
        else         { $P[$uid]['unres'] += senti($t['net_amount']); }
    }
}

// cash-out: thibitisha kwa Snippe, siyo kwa hali yetu
foreach ($pouts as $p) {
    $uid = (int)$p['user_id']; $ensure($uid);
    $rid = $p['router_id']; $ensureR($uid, $rid); $k = $rk($uid, $rid);
    $at_gw = ($p['ext'] !== '' && isset($out_done[$p['ext']]));

    if ($p['status'] === 'success') {
        if ($at_gw) {
            $o = $out_done[$p['ext']];
            $P[$uid]['cp']  += senti($o['amount']['value'] ?? $p['amount']);
            $P[$uid]['cpf'] += senti($o['fees']['value'] ?? $p['fee_amount']);
            $R[$k]['cp']    += senti($o['amount']['value'] ?? $p['amount']);
            $R[$k]['cpf']   += senti($o['fees']['value'] ?? $p['fee_amount']);
        } else {
            $unmatched[] = ['code' => 'PAYOUT_NOT_CONFIRMED_AT_GATEWAY', 'tid' => 'PO#' . $p['id'],
                'uid' => $uid, 'rid' => $rid, 'ref' => $p['ext'] === '' ? '(none)' : maskRef($p['ext']),
                'amount_c' => senti($p['amount']), 'internal' => 'success',
                'gateway' => 'hakuna', 'when' => $p['created_at'],
                'note' => 'tumeandika success; Snippe hawana rekodi - HAIJATHIBITISHWA'];
            // bado tunaihesabu kama imetoka (tahadhari), na kuiripoti
            $P[$uid]['cp'] += senti($p['amount']); $P[$uid]['cpf'] += senti($p['fee_amount']);
            $R[$k]['cp']   += senti($p['amount']); $R[$k]['cpf']   += senti($p['fee_amount']);
        }
    } elseif (in_array($p['status'], ['pending', 'approved', 'awaiting_approval'], true)) {
        $P[$uid]['held'] += senti($p['amount']) + senti($p['fee_amount']);
        $R[$k]['held']   += senti($p['amount']) + senti($p['fee_amount']);
    }
    // failed/rejected: hazishikilii chochote (salio linarudi lenyewe)
}

// cash-out za Snippe ambazo HATUNA rekodi (dashboard)
$dash = [];
foreach ($sn_out as $o) {
    if (snippeNormalizeStatus((string)($o['status'] ?? '')) !== 'success') continue;
    $our = (string)($o['metadata']['payout_id'] ?? '');
    $have = false;
    foreach ($pouts as $p) if ($p['ext'] !== '' && $p['ext'] === $our) { $have = true; break; }
    if ($our !== '' && $have) continue;
    $dash[] = $o;
    $unmatched[] = ['code' => 'DASHBOARD_PAYOUT_NO_INTERNAL_RECORD', 'tid' => '(none)',
        'uid' => 0, 'rid' => null, 'ref' => maskRef((string)($o['reference'] ?? '')),
        'amount_c' => senti($o['amount']['value'] ?? 0), 'internal' => 'HAKUNA REKODI',
        'gateway' => 'completed', 'when' => (string)($o['completed_at'] ?? ''),
        'note' => 'source=' . ($o['source'] ?? '?') . '; mmiliki HAJAAMULIWA'];
}

// ══════════════════════════════════════════════════════════════════
//  PHASE 6 — njia 2: huduma iliyowekwa live, + kulinganisha
// ══════════════════════════════════════════════════════════════════
$svc = [];
foreach ($users as $u) {
    $uid = (int)$u['id'];
    $f = getOwnerFinancialSummary($conn, $uid);
    $svc[$uid] = $f;
}

// available: kanuni ILIYOWEKWA LIVE = max(0, net_position) KWA KILA ROUTER
$avail_c = []; $pos_c = [];
foreach ($users as $u) {
    $uid = (int)$u['id'];
    $avail_c[$uid] = senti($svc[$uid]['inayoweza_kutolewa']);
    $pos_c[$uid]   = senti($svc[$uid]['salio_halisi']);
}

// njia 1 real_net_position = verified_net - confirmed_payouts(+fees) - held
// (disputes HAZIONDOLEWI tena - verified_net haikuwahi kuzihesabu)
$diffs = [];
foreach ($users as $u) {
    $uid = (int)$u['id']; $p = $P[$uid];
    $m1 = $p['vn'] - $p['cp'] - $p['cpf'] - $p['held'];
    $m2 = $pos_c[$uid];
    if ($m1 !== $m2) $diffs[$uid] = ['m1' => $m1, 'm2' => $m2, 'delta' => $m1 - $m2];
    $P[$uid]['pos_m1'] = $m1;
}

say("  njia 1 vs njia 2: " . (count($diffs) === 0
    ? 'ZINALINGANA kwa senti kwa watumiaji wote'
    : count($diffs) . ' watumiaji wanatofautiana - angalia ripoti'));

// ── jumla za biashara ──
$liab_c = 0;            // inayolipika MARA MOJA = jumla ya available (chanya pekee)
$held_total_c = 0;
foreach ($users as $u) { $uid = (int)$u['id'];
    $liab_c += max(0, $avail_c[$uid]); $held_total_c += $P[$uid]['held']; }
$float_c = ($bal['ok'] && $bal['available_c'] !== null) ? $bal['available_c'] : null;
$gap_c   = $float_c === null ? null : $liab_c - $float_c;

// ══════════════════════════════════════════════════════════════════
//  DELIVERABLES
// ══════════════════════════════════════════════════════════════════
$uname = [];
foreach ($users as $u) $uname[(int)$u['id']] = $u['username'];

// 2. reseller_balances.csv
$fh = fopen($OUT . '/reseller_balances.csv', 'w');
fputcsv($fh, ['user_id','username','role','routers','verified_gross_earnings',
    'verified_net_earnings','ledger_recorded_net','confirmed_payouts','confirmed_payout_fees',
    'pending_or_held_payouts','confirmed_adjustments','confirmed_disputed_amount',
    'unresolved_or_probable_amount','real_net_position','available_for_payout',
    'calculation_status','currency','as_of_utc']);
foreach ($users as $u) {
    $uid = (int)$u['id']; $p = $P[$uid];
    $rl = [];
    foreach ($routers as $r) if ((int)$r['user_id'] === $uid) $rl[] = $r['router_id'];
    $status = 'verified';
    if ($p['unres'] > 0) $status = 'partially_verified';
    if (!$pay_full || !$out_full || !$bal['ok']) $status = 'partially_verified';
    fputcsv($fh, [$uid, $uname[$uid], $u['role'], implode('|', $rl),
        shil($p['vg']), shil($p['vn']), shil($p['rec_net']), shil($p['cp']), shil($p['cpf']),
        shil($p['held']), shil($p['adj']), shil($p['disp']), shil($p['unres']),
        shil($p['pos_m1']), shil(max(0, $avail_c[$uid])), $status, 'TZS', $T_START]);
}
fclose($fh);

// 3. dhahabu_router_breakdown.csv
$fh = fopen($OUT . '/dhahabu_router_breakdown.csv', 'w');
fputcsv($fh, ['router_id','router_label','txn_count','verified_collections_gross',
    'verified_net','ledger_recorded_net','internal_only_credit','confirmed_disputed',
    'confirmed_payouts','payout_fees','pending_or_held','verified_net_position',
    'available_for_payout','currency','as_of_utc']);
$svc13 = getOwnerRouterBalances($conn, 13);
foreach ($routers as $r) {
    if ((int)$r['user_id'] !== 13) continue;
    $rid = (int)$r['router_id']; $k = $rk(13, $rid); $x = $R[$k] ?? null;
    if ($x === null) continue;
    $internal_only = $x['rec_net'] - $x['vn'];
    $posr = $x['vn'] - $x['cp'] - $x['cpf'] - $x['held'];
    $availr = senti($svc13['routers'][$rid]['available'] ?? 0);
    fputcsv($fh, [$rid, $r['lbl'], $x['n'], shil($x['vg']), shil($x['vn']), shil($x['rec_net']),
        shil($internal_only), shil($x['disp']), shil($x['cp']), shil($x['cpf']),
        shil($x['held']), shil($posr), shil($availr), 'TZS', $T_START]);
}
fclose($fh);

// 4. unmatched_transactions.csv
usort($unmatched, fn($a, $b) => [$a['code'], (string)$a['when']] <=> [$b['code'], (string)$b['when']]);
$fh = fopen($OUT . '/unmatched_transactions.csv', 'w');
fputcsv($fh, ['reason_code','internal_id','user_id','router_id','gateway_ref_masked',
    'amount','internal_status','gateway_status','timestamp','note','currency']);
foreach ($unmatched as $m) fputcsv($fh, [$m['code'], $m['tid'], $m['uid'], $m['rid'],
    $m['ref'], shil($m['amount_c']), $m['internal'], $m['gateway'], $m['when'], $m['note'], 'TZS']);
fclose($fh);

// 5. snippe_balance_snapshot.json (sanitized)
file_put_contents($OUT . '/snippe_balance_snapshot.json', json_encode([
    'endpoint'            => 'GET /v1/payments/balance',
    'method'              => 'GET (read-only)',
    'retrieved_utc'       => ['request' => $T_BAL_REQ, 'response' => $T_BAL_GOT],
    'ok'                  => $bal['ok'],
    'currency'            => $bal['ok'] ? $bal['currency'] : null,
    'available'           => $bal['ok'] ? shil($bal['available_c']) : null,
    'balance'             => $bal['ok'] ? shil($bal['balance_c']) : null,
    'available_minor'     => $bal['ok'] ? $bal['available_c'] : null,
    'pending_or_reserved' => $bal['ok']
        ? (($bal['available_c'] === $bal['balance_c']) ? 'none reported separately' : 'DIFFERS - inspect')
        : null,
    'api_version'         => $bal['ok'] ? $bal['api_version'] : null,
    'extra_response_keys' => $bal['ok'] ? $bal['extra_keys'] : null,
    'merchant_identifier' => 'not returned by this endpoint; API key masked (len '
                             . strlen((string)getenv('SNIPPE_API_KEY')) . ')',
    'pool_note'           => $pool_note,
    'authoritative'       => $bal['ok'],
    'evidence_pull'       => ['payments' => count($sn_pay), 'payments_complete' => $pay_full,
                              'payouts' => count($sn_out), 'payouts_complete' => $out_full,
                              'window' => $pay_win, 'from_utc' => $T_EV_START, 'to_utc' => $T_EV_END],
], JSON_PRETTY_PRINT));

// 6. payout_98_99_status.md
$L = [];
$L[] = '# Payout requests #98 and #99 — current state';
$L[] = '';
$L[] = "DB snapshot: **{$T_DB}** (server tz {$TZ}) · gateway evidence pulled {$T_EV_START}–{$T_EV_END} UTC";
$L[] = '';
foreach ($pouts as $p) {
    if (!in_array((int)$p['id'], [98, 99], true)) continue;
    $at_gw = ($p['ext'] !== '' && isset($out_done[$p['ext']]));
    $amt_match = [];
    foreach ($sn_out as $o) if (senti($o['amount']['value'] ?? 0) === senti($p['amount'])) $amt_match[] = $o;
    $L[] = "## #{$p['id']}";
    $L[] = '';
    $L[] = '| field | value |';
    $L[] = '|---|---|';
    $L[] = "| status | `{$p['status']}` |";
    $L[] = "| amount + fee | TSh " . shil(senti($p['amount'])) . ' + ' . shil(senti($p['fee_amount'])) . ' |';
    $L[] = "| user / router | {$p['user_id']} / {$p['router_id']} |";
    $L[] = "| external_id | " . ($p['ext'] === '' ? '**NULL**' : $p['ext']) . ' |';
    $L[] = "| gateway_reference | " . ($p['gref'] === '' ? '**NULL**' : maskRef($p['gref'])) . ' |';
    $L[] = "| fail_reason | " . ($p['reason'] === '' ? '-' : $p['reason']) . ' |';
    $L[] = "| created / updated | {$p['created_at']} / " . ($p['updated_at'] === '' ? 'never' : $p['updated_at']) . ' |';
    $L[] = "| payout at Snippe for this ref | " . ($at_gw ? 'YES' : '**none**') . ' |';
    $L[] = "| Snippe payouts at this amount | " . count($amt_match) . ' |';
    $L[] = "| hold still reserved? | " . (in_array($p['status'], ['pending','approved','awaiting_approval'], true) ? 'YES' : '**no — released**') . ' |';
    $L[] = '';
}
$L[] = '## Interpretation';
$L[] = '';
$L[] = '`external_id` is generated inside `sendPayoutToGateway()` **before** the API call.';
$L[] = 'Both are NULL, so that function never ran for either request — no money was ever';
$L[] = 'sent to Snippe. Rejection released the reservation by status change only';
$L[] = '(`refundPayout()` holds a `FOR UPDATE` lock and refuses terminal rows, so the';
$L[] = 'release cannot happen twice). Balance is derived, so no column was credited back.';
file_put_contents($OUT . '/payout_98_99_status.md', implode("\n", $L) . "\n");

// 1. current_financial_position.md
$M = [];
$M[] = '# Tech5G — current financial position';
$M[] = '';
$M[] = "**DB snapshot:** {$T_DB} (server tz {$TZ}) · **UTC:** {$T_START}";
$M[] = "**Snippe balance fetched:** {$T_BAL_REQ} → {$T_BAL_GOT} UTC";
$M[] = "**Gateway evidence:** {$T_EV_START} → {$T_EV_END} UTC";
$M[] = "**Tool:** `incident/2026-10-28-payment-integrity/position_report.php` (read-only)";
$M[] = '';
$M[] = '## Snippe float';
$M[] = '';
if ($bal['ok']) {
    $M[] = "| | |";
    $M[] = "|---|---|";
    $M[] = "| available | **{$bal['currency']} " . shil($bal['available_c']) . "** |";
    $M[] = "| balance | {$bal['currency']} " . shil($bal['balance_c']) . " |";
    $M[] = "| pending/reserved reported separately | " . ($bal['available_c'] === $bal['balance_c'] ? 'none' : 'DIFFERS') . " |";
    $M[] = '';
    $M[] = $pool_note;
} else {
    $M[] = '**UNVERIFIED** — balance fetch failed: ' . $raw['error'];
}
$M[] = '';
$M[] = '## Business reconciliation';
$M[] = '';
$M[] = '| | TSh |';
$M[] = '|---|---|';
$M[] = '| Snippe available float | ' . ($float_c === null ? 'UNVERIFIED' : shil($float_c)) . ' |';
$M[] = '| Verified immediately-payable reseller liabilities | **' . shil($liab_c) . '** |';
$M[] = '| Pending payout reservations (already inside the above) | ' . shil($held_total_c) . ' |';
$M[] = '| **Float surplus / (shortfall)** | **' . ($gap_c === null ? 'UNVERIFIED' : shil(-$gap_c)) . '** |';
$M[] = '';
$M[] = 'Liabilities are the sum of **positive** `available_for_payout` only. Negative';
$M[] = 'positions are NOT netted against them: one reseller\'s deficit cannot fund';
$M[] = 'another\'s entitlement. Pending reservations are already reflected in each';
$M[] = 'reseller\'s available figure and are shown separately only for transparency —';
$M[] = 'they are **not** added again.';
$M[] = '';
$M[] = '## Per-reseller position';
$M[] = '';
$M[] = '| Reseller | Verified net earnings | Confirmed payouts | Pending/held | Confirmed disputed | Unresolved | Real net position | Available |';
$M[] = '|---|---:|---:|---:|---:|---:|---:|---:|';
foreach ($users as $u) {
    $uid = (int)$u['id']; $p = $P[$uid];
    if ($p['vn'] === 0 && $p['cp'] === 0 && $p['disp'] === 0 && $p['rec_net'] === 0) continue;
    $M[] = sprintf('| %s (%d) | %s | %s | %s | %s | %s | %s | **%s** |',
        $uname[$uid], $uid, shil($p['vn']), shil($p['cp'] + $p['cpf']), shil($p['held']),
        shil($p['disp']), shil($p['unres']), shil($p['pos_m1']), shil(max(0, $avail_c[$uid])));
}
$M[] = '';
$M[] = '## Validation (two independent methods)';
$M[] = '';
$M[] = '1. **Recalculation from evidence** — every internal `completed` transaction matched';
$M[] = '   to a Snippe payment object by stable reference, amount checked in minor units;';
$M[] = '   payouts matched by `metadata.payout_id`.';
$M[] = '2. **Deployed balance service** — `getOwnerFinancialSummary()` / ';
$M[] = '   `getOwnerRouterBalances()` as running in production.';
$M[] = '';
if (count($diffs) === 0) {
    $M[] = 'The two methods **agree to the cent for every reseller**.';
} else {
    $M[] = 'Differences found (method 1 − method 2), in TSh:';
    $M[] = '';
    $M[] = '| user | method 1 | method 2 | delta |';
    $M[] = '|---|---:|---:|---:|';
    foreach ($diffs as $uid => $d) {
        $M[] = sprintf('| %s (%d) | %s | %s | %s |', $uname[$uid], $uid,
            shil($d['m1']), shil($d['m2']), shil($d['delta']));
    }
}
$M[] = '';
$M[] = 'All arithmetic performed in integer minor units (cents); amounts formatted to two';
$M[] = 'decimals only on output.';
$M[] = '';
$M[] = '## Coverage and limitations';
$M[] = '';
$M[] = '- Snippe payments: ' . count($sn_pay) . " objects, {$pay_pages} pages, complete: "
     . ($pay_full ? 'YES' : "**NO** — {$pay_note}") . '. Window '
     . ($pay_win['min'] ?? '?') . ' → ' . ($pay_win['max'] ?? '?') . '.';
$M[] = '- Snippe payouts: ' . count($sn_out) . " objects, {$out_pages} pages, complete: "
     . ($out_full ? 'YES' : "**NO** — {$out_note}") . '.';
$M[] = '- Unmatched / unverified records: **' . count($unmatched) . '** (see `unmatched_transactions.csv`).';
$M[] = '- Dashboard-originated payouts with no internal record: **' . count($dash) . '** — owner NOT determined.';
$M[] = '- Voucher inventory: ' . implode(', ', array_map(fn($v) => $v['status'] . '=' . $v['n'], $vouchers)) . '.';
$M[] = '- No separate payout-funding balance exists in this integration (single pool).';
$M[] = '';
$M[] = '## Read-only assurance';
$M[] = '';
$M[] = 'Every database statement issued by this tool is `SELECT`. Every gateway call is';
$M[] = '`GET` (`/v1/payments/balance`, `/v1/payments`, `/v1/payouts`). No payment, payout,';
$M[] = 'dispute, voucher, balance or configuration record was created, altered or deleted.';
$M[] = 'Phone numbers and gateway references are masked. Secrets are never printed.';
file_put_contents($OUT . '/current_financial_position.md', implode("\n", $M) . "\n");

@chmod($OUT, 0750);
foreach (glob($OUT . '/*') as $f) @chmod($f, 0640);

say("\n=== DELIVERABLES -> {$OUT} ===");
foreach (['current_financial_position.md','reseller_balances.csv','dhahabu_router_breakdown.csv',
          'unmatched_transactions.csv','snippe_balance_snapshot.json','payout_98_99_status.md'] as $f) {
    say(sprintf('  %-34s %8s bytes', $f, number_format((int)@filesize($OUT . '/' . $f))));
}
say('');
say('  float            : ' . ($float_c === null ? 'UNVERIFIED' : 'TSh ' . shil($float_c)));
say('  payable liability: TSh ' . shil($liab_c));
say('  surplus/(short)  : ' . ($gap_c === null ? 'UNVERIFIED' : 'TSh ' . shil(-$gap_c)));
say('  unmatched records: ' . count($unmatched));
say('  method 1 vs 2    : ' . (count($diffs) ? count($diffs) . ' differ' : 'agree to the cent'));
say('');
say('HAKUNA kilichobadilishwa (SELECT + GET pekee).');
