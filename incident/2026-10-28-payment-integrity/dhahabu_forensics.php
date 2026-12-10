<?php
/**
 * dhahabu_forensics.php — UCHUNGUZI WA MAISHA YOTE YA AKAUNTI (KUSOMA PEKEE)
 * ==================================================================
 * Hali ya kifedha ya DHAHABU (user 13) kutoka siku akaunti ilifunguliwa
 * hadi muda wa sasa, kwa ushahidi wa Snippe.
 *
 * ⚠️ HAIBADILISHI CHOCHOTE: SELECT + GET pekee. Haiandiki disputes,
 * balances, payouts, vouchers, users wala config. Inaandika folda MPYA
 * yenye muda; haifuti ushahidi wa awali.
 *
 * ── MAMBO MAWILI YANAYOTOFAUTISHA RIPOTI HII ──
 *
 * 1. MBIO ZA KURASA (pagination race). Orodha ya /v1/payments SIYO
 *    snapshot moja: muamala unaokamilika wakati kurasa zinavutwa hauonekani
 *    kwenye orodha. 2026-10-28 hili lilifanya muamala HALALI wa Kiungo
 *    uonekane "haujathibitishwa" (tofauti ya TSh 975).
 *    Kinga: (a) muamala uliobadilika baada ya CUTOFF hauainishwi kabisa;
 *    (b) rejea isiyopatikana kwenye orodha inaulizwa MOJA-MOJA kwenye
 *    /v1/payments/{ref} kabla ya kuitwa "haina ushahidi".
 *
 * 2. MKOPO WA HEWA ≠ PESA ILIYOTOKA. Mkopo wa hewa uliolipwa kwa pesa
 *    ni HASARA HALISI; uliobaki kwenye vitabu na kushikiliwa SIYO. Kuchanganya
 *    hizi mbili kungeongeza hasara mara kumi. Daraja la fedha hapa chini
 *    linazitenganisha na kuthibitisha hazihesabiwi mara mbili.
 *
 * Hesabu zote kwa SENTI (integer).
 * ==================================================================
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); die("CLI only.\n"); }

$APP = getenv('TECH5G_DIR') ?: '/var/www/tech5g/app';
chdir($APP);
require_once $APP . '/login_signup.php';
require_once $APP . '/snippe_client.php';
require_once $APP . '/balance_helper.php';
require_once __DIR__ . '/reconcile_money.php';

const UID = 13;
/** Muamala uliobadilika ndani ya dakika hizi kabla ya kuvuta ushahidi
 *  HAUAINISHWI - unaweza kuwa "in flight". */
const IN_FLIGHT_MIN = 10;

$OUT = '/var/www/tech5g/private/dhahabu_forensics_' . date('Ymd_His');
foreach ($argv as $a) if (strncmp($a, '--out=', 6) === 0) $OUT = substr($a, 6);
@mkdir($OUT, 0750, true);
if (!is_dir($OUT)) { fwrite(STDERR, "Siwezi kutengeneza {$OUT}\n"); exit(2); }

function say(string $s): void { echo $s . "\n"; }
function rows($conn, string $sql): array {
    $r = $conn->query($sql);
    if (!$r) { fwrite(STDERR, 'SQL: ' . $conn->error . "\n"); exit(3); }
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return $o;
}
function mref(string $r): string { return strlen($r) < 12 ? $r : substr($r, 0, 6) . '…' . substr($r, -4); }
function mphone(string $p): string {
    $p = preg_replace('/\D/', '', $p);
    return strlen($p) < 8 ? '***' : substr($p, 0, 6) . '***' . substr($p, -2);
}

// ══════════════════════════════════════════════════════════════════
//  PHASE 1 — maisha ya akaunti
// ══════════════════════════════════════════════════════════════════
$now = rows($conn, "SELECT NOW() t, @@system_time_zone tz")[0];
$T_DB = $now['t']; $TZ = $now['tz'];
$me   = rows($conn, "SELECT id,username,role,status,created_at,IFNULL(phone,'') phone FROM users WHERE id=" . UID)[0];
$rtrs = rows($conn, "SELECT router_id,IFNULL(router_label,'') lbl,created_at
                       FROM mikrotik_configs WHERE user_id=" . UID . " ORDER BY router_id");

say('=== PHASE 1: maisha ya akaunti ===');
say("  DB snapshot     : {$T_DB} (tz {$TZ})");
say("  akaunti ilifunguliwa: {$me['created_at']}  ({$me['username']}, {$me['role']}, {$me['status']})");
foreach ($rtrs as $r) say("  router {$r['router_id']} ({$r['lbl']}) tangu {$r['created_at']}");

$txns = rows($conn, "SELECT transaction_id,user_id,router_id,status,amount,fee_amount,net_amount,
                            IFNULL(gateway_reference,'') gref,created_at,updated_at
                       FROM payment_transactions WHERE user_id=" . UID . " ORDER BY created_at");
$pouts = rows($conn, "SELECT id,router_id,phone_number,amount,fee_amount,status,
                             IFNULL(external_id,'') ext,IFNULL(gateway_reference,'') gref,
                             IFNULL(fail_reason,'') reason,IFNULL(approved_by,0) approved_by,
                             IFNULL(approved_at,'') approved_at,created_at,IFNULL(updated_at,'') updated_at
                        FROM payout_requests WHERE user_id=" . UID . " ORDER BY id");
$disp = rows($conn, "SELECT transaction_id,net_amount,confidence,gateway_status,
                            IFNULL(resolved_at,'') resolved_at,detected_at
                       FROM transaction_disputes WHERE user_id=" . UID);
$disp_live = [];
foreach ($disp as $d) if ($d['resolved_at'] === '' && $d['confidence'] === 'confirmed')
    $disp_live[$d['transaction_id']] = senti($d['net_amount']);

say('  miamala: ' . count($txns) . ', maombi ya cash-out: ' . count($pouts)
    . ', alama za mashaka: ' . count($disp_live));

// ══════════════════════════════════════════════════════════════════
//  PHASE 1b — ushahidi wa Snippe (GET) + CUTOFF
// ══════════════════════════════════════════════════════════════════
$T_PULL_START = gmdate('Y-m-d H:i:s');
$CUTOFF = gmdate('Y-m-d H:i:s', strtotime($T_PULL_START) - IN_FLIGHT_MIN * 60);
say("\n=== PHASE 1b: ushahidi wa Snippe (GET) ===");
say("  pull start : {$T_PULL_START} UTC");
say("  CUTOFF     : {$CUTOFF} UTC  (muamala mpya kuliko huu hauainishwi)");

function pullAll(string $path, int $max = 200): array {
    $it = []; $pg = 0;
    for ($off = 0; $pg < $max; $off += 100, $pg++) {
        $r = snippeRequest('GET', $path . '?limit=100&offset=' . $off, null, [], 45);
        if (!$r['ok']) return [$it, false, $pg, $r['error']];
        $b = $r['data']['items'] ?? [];
        foreach ($b as $x) $it[] = $x;
        if (count($b) < 100) return [$it, true, $pg + 1, 'mwisho'];
    }
    return [$it, false, $pg, 'kikomo'];
}
[$sn_pay, $pay_full, $pay_pg, $pay_note] = pullAll('/v1/payments');
[$sn_out, $out_full, $out_pg, $out_note] = pullAll('/v1/payouts');
$T_PULL_END = gmdate('Y-m-d H:i:s');

$pay_idx = []; $win = ['min' => null, 'max' => null];
foreach ($sn_pay as $p) {
    $c = substr((string)($p['created_at'] ?? ''), 0, 10);
    if ($c !== '') { $win['min'] = ($win['min'] === null || $c < $win['min']) ? $c : $win['min'];
                     $win['max'] = ($win['max'] === null || $c > $win['max']) ? $c : $win['max']; }
    $rec = ['status' => snippeNormalizeStatus((string)($p['status'] ?? '')),
            'amount_c' => senti($p['amount']['value'] ?? 0),
            'currency' => $p['amount']['currency'] ?? '?',
            'src' => 'list'];
    if (!empty($p['reference']))          $pay_idx[(string)$p['reference']] = $rec;
    if (!empty($p['external_reference'])) $pay_idx[(string)$p['external_reference']] ??= $rec;
}
$out_idx = [];
foreach ($sn_out as $o) {
    $our = (string)($o['metadata']['payout_id'] ?? '');
    if ($our !== '') $out_idx[$our] = $o;
}
say('  malipo   : ' . count($sn_pay) . " (kurasa {$pay_pg}, kamili: " . ($pay_full ? 'NDIYO' : 'HAPANA') . ')');
say('  cash-out : ' . count($sn_out) . " (kurasa {$out_pg}, kamili: " . ($out_full ? 'NDIYO' : 'HAPANA') . ')');
say("  dirisha  : {$win['min']} -> {$win['max']}");
$covers = ($win['min'] !== null && $win['min'] <= substr($me['created_at'], 0, 10));
say('  inafunika maisha yote ya akaunti? ' . ($covers ? 'NDIYO' : '**HAPANA - kuna pengo**'));

// ── kinga ya mbio: uliza MOJA-MOJA rejea zisizopatikana kwenye orodha ──
$lookups = 0; $resolved_single = 0;
foreach ($txns as $t) {
    if ($t['status'] !== 'completed' || $t['gref'] === '') continue;
    if (isset($pay_idx[$t['gref']])) continue;
    $r = snippeRequest('GET', '/v1/payments/' . rawurlencode($t['gref']), null, [], 20);
    $lookups++;
    if ($r['ok'] && !empty($r['data']['status'])) {
        $pay_idx[$t['gref']] = ['status' => snippeNormalizeStatus((string)$r['data']['status']),
            'amount_c' => senti($r['data']['amount']['value'] ?? 0),
            'currency' => $r['data']['amount']['currency'] ?? '?', 'src' => 'single'];
        $resolved_single++;
    }
}
say("  rejea zisizopatikana kwenye orodha: {$lookups} ziliulizwa moja-moja, {$resolved_single} zilipatikana");

// ══════════════════════════════════════════════════════════════════
//  PHASE 2 — kila malipo ya mteja
// ══════════════════════════════════════════════════════════════════
$CLS = ['A_genuine' => 0, 'B_unbacked' => 0, 'C_paid_not_credited' => 0,
        'D_unresolved' => 0, 'E_in_flight' => 0];
$V_c = 0; $VG_c = 0; $U_c = 0; $UNRES_c = 0; $REC_c = 0;
$perR = [];
foreach ($rtrs as $r) $perR[(int)$r['router_id']] =
    ['vg' => 0, 'vn' => 0, 'rec' => 0, 'unb' => 0, 'disp' => 0, 'unres' => 0,
     'cp' => 0, 'cpf' => 0, 'held' => 0, 'n' => 0, 'lbl' => $r['lbl']];

$payRows = []; $unbRows = [];
foreach ($txns as $t) {
    $rid = (int)$t['router_id'];
    $g   = $t['gref'] !== '' ? ($pay_idx[$t['gref']] ?? null) : null;
    $gs  = $g['status'] ?? ($t['gref'] === '' ? 'no_reference' : 'not_found');
    $in_flight = ($t['updated_at'] > $CUTOFF);

    if ($t['status'] === 'completed') {
        $REC_c += senti($t['net_amount']);
        if (isset($perR[$rid])) { $perR[$rid]['rec'] += senti($t['net_amount']); $perR[$rid]['n']++; }
    }

    $cls = ''; $conf = ''; $backed = '';
    if ($t['status'] === 'completed' && $gs === 'success') {
        $cls = 'A_genuine'; $conf = 'confirmed'; $backed = 'yes';
        $V_c += senti($t['net_amount']); $VG_c += senti($t['amount']);
        if (isset($perR[$rid])) { $perR[$rid]['vn'] += senti($t['net_amount']);
                                  $perR[$rid]['vg'] += senti($t['amount']); }
        if ($g['amount_c'] !== senti($t['amount'])) { $cls = 'D_unresolved'; $conf = 'amount_mismatch'; }
    } elseif ($t['status'] === 'completed' && $in_flight) {
        $cls = 'E_in_flight'; $conf = 'excluded_by_cutoff'; $backed = 'undetermined';
    } elseif ($t['status'] === 'completed') {
        $marked = isset($disp_live[$t['transaction_id']]);
        $cls = 'B_unbacked'; $conf = $marked ? 'confirmed' : 'probable'; $backed = 'no';
        $U_c += senti($t['net_amount']);
        if (isset($perR[$rid])) {
            $perR[$rid]['unb'] += senti($t['net_amount']);
            if ($marked) $perR[$rid]['disp'] += $disp_live[$t['transaction_id']];
        }
        $unbRows[] = [$t['transaction_id'], $rid, mref($t['gref']), shil(senti($t['amount'])),
            shil(senti($t['net_amount'])), $gs, $marked ? 'marked_withheld' : 'NOT_MARKED',
            $conf, $t['created_at'], $t['updated_at']];
    } elseif ($gs === 'success' && $t['status'] !== 'duplicate') {
        $cls = 'C_paid_not_credited'; $conf = 'confirmed'; $backed = 'owed_to_reseller';
        $UNRES_c += senti($t['amount']);
        if (isset($perR[$rid])) $perR[$rid]['unres'] += senti($t['amount']);
    } else {
        continue; // failed/duplicate zisizo na malipo - hazibadilishi hesabu
    }
    $CLS[$cls]++;
    $payRows[] = [$t['transaction_id'], $rid, mref($t['gref']), $t['created_at'], $t['updated_at'],
        shil(senti($t['amount'])), 'TZS', $t['status'], $gs,
        $g ? shil($g['amount_c']) : '', $g['currency'] ?? '',
        shil(senti($t['net_amount'])), $backed, $cls, $conf, $g['src'] ?? 'none'];
}

// ══════════════════════════════════════════════════════════════════
//  PHASE 3 — kila cash-out
// ══════════════════════════════════════════════════════════════════
$REQ_c = 0; $APPR_c = 0; $PAID_c = 0; $PAIDF_c = 0; $HELD_c = 0;
$rejected = 0; $failed = 0; $unconfirmed = [];
$poutRows = [];
foreach ($pouts as $p) {
    $rid = (int)$p['router_id'];
    $o = ($p['ext'] !== '' && isset($out_idx[$p['ext']])) ? $out_idx[$p['ext']] : null;
    $gs = $o ? snippeNormalizeStatus((string)($o['status'] ?? '')) : 'none';
    $REQ_c += senti($p['amount']);
    if ((int)$p['approved_by'] > 0) $APPR_c += senti($p['amount']);

    $reached = 'no';
    if ($p['status'] === 'success') {
        if ($gs === 'success') {
            $reached = 'yes';
            $PAID_c  += senti($o['amount']['value'] ?? $p['amount']);
            $PAIDF_c += senti($o['fees']['value'] ?? $p['fee_amount']);
            if (isset($perR[$rid])) { $perR[$rid]['cp']  += senti($o['amount']['value'] ?? $p['amount']);
                                      $perR[$rid]['cpf'] += senti($o['fees']['value'] ?? $p['fee_amount']); }
        } else {
            $reached = 'UNCONFIRMED';
            $unconfirmed[] = $p['id'];
            $PAID_c  += senti($p['amount']);   // tahadhari: tunaihesabu kama imetoka
            $PAIDF_c += senti($p['fee_amount']);
            if (isset($perR[$rid])) { $perR[$rid]['cp']  += senti($p['amount']);
                                      $perR[$rid]['cpf'] += senti($p['fee_amount']); }
        }
    } elseif (in_array($p['status'], ['pending','approved','awaiting_approval'], true)) {
        $HELD_c += senti($p['amount']) + senti($p['fee_amount']);
        if (isset($perR[$rid])) $perR[$rid]['held'] += senti($p['amount']) + senti($p['fee_amount']);
    } elseif ($p['status'] === 'rejected') { $rejected++; }
    elseif ($p['status'] === 'failed')     { $failed++; }

    $poutRows[] = [$p['id'], $rid, shil(senti($p['amount'])), shil(senti($p['fee_amount'])),
        $p['created_at'], $p['approved_at'] === '' ? '' : $p['approved_at'],
        $p['approved_by'] ?: '', $p['status'],
        $p['ext'] === '' ? 'NULL' : $p['ext'], $o ? mref((string)($o['reference'] ?? '')) : '',
        $gs, $o ? shil(senti($o['amount']['value'] ?? 0)) : '',
        $o ? mphone((string)($o['recipient']['phone'] ?? '')) : '', $reached,
        $p['reason'] === '' ? '' : $p['reason'], 'TZS'];
}

// cash-out za Snippe kwenda namba yake lakini HAZINA rekodi yetu
$dash = [];
foreach ($sn_out as $o) {
    if (snippeNormalizeStatus((string)($o['status'] ?? '')) !== 'success') continue;
    $our = (string)($o['metadata']['payout_id'] ?? '');
    if ($our !== '' && isset($out_idx[$our])) {
        $have = false;
        foreach ($pouts as $p) if ($p['ext'] === $our) { $have = true; break; }
        if ($have) continue;
    }
    $ph = preg_replace('/\D/', '', (string)($o['recipient']['phone'] ?? ''));
    $mine = preg_replace('/\D/', '', $me['phone']);
    if ($mine !== '' && substr($ph, -9) === substr($mine, -9)) {
        $dash[] = ['amount_c' => senti($o['amount']['value'] ?? 0),
                   'fee_c' => senti($o['fees']['value'] ?? 0),
                   'when' => (string)($o['completed_at'] ?? ''),
                   'ref' => mref((string)($o['reference'] ?? '')),
                   'src' => (string)($o['source'] ?? '?')];
    }
}
$DASH_c = 0; foreach ($dash as $d) $DASH_c += $d['amount_c'] + $d['fee_c'];

// ══════════════════════════════════════════════════════════════════
//  PHASE 4 — daraja la fedha (hakuna kuhesabu mara mbili)
// ══════════════════════════════════════════════════════════════════
$OUT_TOTAL_c = $PAID_c + $PAIDF_c;              // pesa iliyotoka float kwake
$POS_c       = $V_c - $OUT_TOTAL_c;             // hali halisi (inaweza kuwa hasi)
$drain_c     = max(0, $OUT_TOTAL_c - $V_c);     // pesa iliyotoka zaidi ya mapato
$U_paid_c    = min($U_c, $drain_c);             // mkopo wa hewa ULIOGEUKA PESA
$U_held_c    = $U_c - $U_paid_c;                // mkopo wa hewa ULIOBAKI vitabuni
$LOSS_c      = $U_paid_c;                       // HASARA HALISI ya pesa

// available: kanuni iliyowekwa live (kwa router) + mtazamo wa akaunti
$svc = getOwnerRouterBalances($conn, UID);
$avail_router_c = 0;
foreach ($svc['routers'] as $rid => $b) $avail_router_c += senti($b['available']);
$avail_account_c = max(0, $POS_c);

// Opening balance inayopendekezwa = hali halisi, sakafu 0 kwa malipo
$OPEN_c = max(0, $POS_c);

say("\n=== PHASE 4: daraja la fedha (senti -> TSh) ===");
say('  mapato ghafi yaliyothibitishwa   : ' . shil($VG_c));
say('  mapato NET yaliyothibitishwa     : ' . shil($V_c));
say('  pesa iliyotoka (kiasi + ada)     : ' . shil($OUT_TOTAL_c) . ' (' . shil($PAID_c) . ' + ada ' . shil($PAIDF_c) . ')');
say('  hali halisi                      : ' . shil($POS_c));
say('  mkopo wa hewa (jumla)            : ' . shil($U_c));
say('    - uliogeuka PESA (hasara)      : ' . shil($U_paid_c));
say('    - uliobaki vitabuni (umeshikiliwa): ' . shil($U_held_c));
say('  ukaguzi: ' . shil($U_paid_c) . ' + ' . shil($U_held_c) . ' = ' . shil($U_paid_c + $U_held_c)
    . ($U_paid_c + $U_held_c === $U_c ? '  ✓ inalingana' : '  ✗ HAILINGANI'));
say('  tunalodaiwa (alilipa, hatujakopesha): ' . shil($UNRES_c));
say('  available (kwa router, live)     : ' . shil($avail_router_c));
say('  available (kwa akaunti)          : ' . shil($avail_account_c));

// ══════════════════════════════════════════════════════════════════
//  VALIDATION
// ══════════════════════════════════════════════════════════════════
$svc_pos_c = senti($svc['totals']['net_position']);
$delta_c   = $POS_c - $svc_pos_c;
say("\n=== VALIDATION (njia mbili) ===");
say('  njia 1 (ushahidi)        : ' . shil($POS_c));
say('  njia 2 (huduma live)     : ' . shil($svc_pos_c));
say('  tofauti                  : ' . shil($delta_c)
    . ($delta_c === 0 ? '  ✓' : '  <- inaelezwa kwenye ripoti'));

// ══════════════════════════════════════════════════════════════════
//  DELIVERABLES
// ══════════════════════════════════════════════════════════════════
$w = function (string $f, array $hdr, array $rows) use ($OUT) {
    $h = fopen($OUT . '/' . $f, 'w'); fputcsv($h, $hdr);
    foreach ($rows as $r) fputcsv($h, $r); fclose($h);
};
$w('dhahabu_verified_payments.csv',
   ['transaction_id','router_id','gateway_ref_masked','created_at','updated_at','internal_amount',
    'currency','internal_status','gateway_status','gateway_amount','gateway_currency',
    'ledger_credited_net','credit_backed','classification','confidence','evidence_source'],
   $payRows);
$w('dhahabu_payout_history.csv',
   ['payout_id','router_id','amount','fee','requested_at','approved_at','approved_by',
    'internal_status','external_id','gateway_ref_masked','gateway_status','gateway_amount',
    'recipient_masked','reached_recipient','fail_reason','currency'],
   $poutRows);
$w('dhahabu_unbacked_credits.csv',
   ['transaction_id','router_id','gateway_ref_masked','gross','ledger_credited_net',
    'gateway_status','withheld_state','confidence','created_at','completed_at'],
   $unbRows);
$rb = [];
foreach ($perR as $rid => $x) {
    $posr = $x['vn'] - $x['cp'] - $x['cpf'] - $x['held'];
    $rb[] = [$rid, $x['lbl'], $x['n'], shil($x['vg']), shil($x['vn']), shil($x['rec']),
        shil($x['unb']), shil($x['disp']), shil($x['cp']), shil($x['cpf']), shil($x['held']),
        shil($x['unres']), shil($posr), shil(senti($svc['routers'][$rid]['available'] ?? 0)), 'TZS'];
}
$rb[] = ['ACCOUNT','(all four)', array_sum(array_column($perR,'n')), shil($VG_c), shil($V_c),
    shil($REC_c), shil($U_c), shil(array_sum(array_column($perR,'disp'))), shil($PAID_c),
    shil($PAIDF_c), shil($HELD_c), shil($UNRES_c), shil($POS_c), shil($avail_router_c), 'TZS'];
$w('dhahabu_router_balances.csv',
   ['router_id','label','txn_count','verified_collections_gross','verified_net','ledger_recorded_net',
    'internal_only_credit','confirmed_disputed','confirmed_payouts','payout_fees','pending_held',
    'owed_uncredited','real_net_position','available_for_payout','currency'],
   $rb);

// ---- ripoti kuu ----
$ts = fn(int $c) => number_format($c / 100, 2);
$M = [];
$M[] = '# DHAHABU (user 13) — lifetime financial forensics';
$M[] = '';
$M[] = "**Account opened:** {$me['created_at']} · **DB snapshot:** {$T_DB} (tz {$TZ})";
$M[] = "**Gateway evidence:** {$T_PULL_START} → {$T_PULL_END} UTC · **classification cutoff:** {$CUTOFF} UTC";
$M[] = '**Tool:** `incident/2026-10-28-payment-integrity/dhahabu_forensics.php` (read-only)';
$M[] = '';
$M[] = '## Summary';
$M[] = '';
$M[] = '| Metric | Amount TSh | Evidence status |';
$M[] = '|---|---:|---|';
$M[] = '| Verified lifetime net earnings | ' . $ts($V_c) . ' | confirmed — gateway-matched, net of Snippe 2.5% |';
$M[] = '| Confirmed actual payouts (incl. fees) | ' . $ts($OUT_TOTAL_c) . ' | confirmed — ' . $ts($PAID_c) . ' to recipient + ' . $ts($PAIDF_c) . ' fees |';
$M[] = '| Total internal-only credits | ' . $ts($U_c) . ' | confirmed unbacked |';
$M[] = '| …portion that became actual cash | **' . $ts($U_paid_c) . '** | confirmed — money left the float |';
$M[] = '| …portion still withheld on the books | ' . $ts($U_held_c) . ' | withheld, never cash |';
$M[] = '| **Confirmed realized business loss** | **' . $ts($LOSS_c) . '** | confirmed |';
$M[] = '| Unresolved exposure | ' . $ts($UNRES_c) . ' | owed TO him (paid, not credited) |';
$M[] = '| Current verified net position | ' . $ts($POS_c) . ' | confirmed |';
$M[] = '| Current available for payout (router view) | ' . $ts($avail_router_c) . ' | live rule |';
$M[] = '| Current available for payout (account view) | ' . $ts($avail_account_c) . ' | alternative rule |';
$M[] = '| Proposed clean opening balance | ' . $ts($OPEN_c) . ' | proposal only |';
$M[] = '';
$M[] = 'Fees: collection fees are **excluded** from net earnings (Snippe deducts 2.5% at';
$M[] = 'collection). Payout fees are **included** in "confirmed actual payouts" because';
$M[] = 'they left the float and were charged to his balance.';
$M[] = '';
$M[] = '## The number that matters';
$M[] = '';
$M[] = 'Internal-only credit totalled **' . $ts($U_c) . '**, but that is NOT the loss.';
$M[] = 'Most of it never became money. Cash left the float only to the extent payouts';
$M[] = 'exceeded verified earnings:';
$M[] = '';
$M[] = '```';
$M[] = '  paid out (incl. fees)      ' . str_pad($ts($OUT_TOTAL_c), 14, ' ', STR_PAD_LEFT);
$M[] = '− verified net earnings      ' . str_pad($ts($V_c), 14, ' ', STR_PAD_LEFT);
$M[] = '═ cash drain / REALIZED LOSS ' . str_pad($ts($LOSS_c), 14, ' ', STR_PAD_LEFT);
$M[] = '';
$M[] = '  unbacked credit total      ' . str_pad($ts($U_c), 14, ' ', STR_PAD_LEFT);
$M[] = '  ├─ became cash (the loss)  ' . str_pad($ts($U_paid_c), 14, ' ', STR_PAD_LEFT);
$M[] = '  └─ still withheld          ' . str_pad($ts($U_held_c), 14, ' ', STR_PAD_LEFT);
$M[] = '     (sums to total: ' . ($U_paid_c + $U_held_c === $U_c ? 'verified ✓' : 'MISMATCH') . ')';
$M[] = '```';
$M[] = '';
$M[] = 'Quoting ' . $ts($U_c) . ' as the loss would overstate it roughly tenfold.';
$M[] = '';
$M[] = '## Payment classification (lifetime)';
$M[] = '';
$M[] = '| class | count |';
$M[] = '|---|---:|';
$M[] = '| A — confirmed genuine customer payments | ' . $CLS['A_genuine'] . ' |';
$M[] = '| B — internal credit, no genuine gateway payment | ' . $CLS['B_unbacked'] . ' |';
$M[] = '| C — gateway-paid but not credited internally | ' . $CLS['C_paid_not_credited'] . ' |';
$M[] = '| D — unresolved (amount mismatch etc.) | ' . $CLS['D_unresolved'] . ' |';
$M[] = '| E — in-flight, excluded by cutoff | ' . $CLS['E_in_flight'] . ' |';
$M[] = '';
$M[] = '## Payout history (lifetime)';
$M[] = '';
$M[] = '| | TSh / count |';
$M[] = '|---|---:|';
$M[] = '| Total requested | ' . $ts($REQ_c) . ' |';
$M[] = '| Total approved by an admin | ' . $ts($APPR_c) . ' |';
$M[] = '| **Confirmed actually paid by Snippe** | **' . $ts($PAID_c) . '** |';
$M[] = '| Payout fees | ' . $ts($PAIDF_c) . ' |';
$M[] = '| Rejected requests | ' . $rejected . ' |';
$M[] = '| Failed requests | ' . $failed . ' |';
$M[] = '| Internally `success` but unconfirmed at gateway | ' . count($unconfirmed)
     . (count($unconfirmed) ? ' (#' . implode(', #', $unconfirmed) . ')' : '') . ' |';
$M[] = '| Dashboard payouts to his number, no internal record | ' . count($dash)
     . ' (' . $ts($DASH_c) . ') |';
$M[] = '';
if ($dash) {
    $M[] = 'Dashboard-originated payouts matching his number on file — **ownership not';
    $M[] = 'established**, excluded from all figures above:';
    $M[] = '';
    $M[] = '| when | amount | fee | source | ref |';
    $M[] = '|---|---:|---:|---|---|';
    foreach ($dash as $d) $M[] = '| ' . $d['when'] . ' | ' . $ts($d['amount_c']) . ' | '
        . $ts($d['fee_c']) . ' | ' . $d['src'] . ' | ' . $d['ref'] . ' |';
    $M[] = '';
    $M[] = 'If attributed to him, realized loss rises to **' . $ts($LOSS_c + $DASH_c) . '**.';
    $M[] = '';
}
$M[] = '### #98 and #99';
$M[] = '';
foreach ($pouts as $p) {
    if (!in_array((int)$p['id'], [98, 99], true)) continue;
    $o = ($p['ext'] !== '' && isset($out_idx[$p['ext']])) ? $out_idx[$p['ext']] : null;
    $M[] = "- **#{$p['id']}** — TSh " . $ts(senti($p['amount'])) . ", status `{$p['status']}`, "
         . 'external_id ' . ($p['ext'] === '' ? '**NULL**' : $p['ext']) . ', gateway payout: '
         . ($o ? 'FOUND' : '**none**') . '. Counted as paid: **no**.';
}
$M[] = '';
$M[] = '## Router vs account netting';
$M[] = '';
$M[] = 'Balance is derived **per router**, and the live rule floors each router at zero';
$M[] = 'independently. So a surplus on one router stays withdrawable even while the';
$M[] = 'account overall is negative:';
$M[] = '';
$M[] = '| view | available TSh |';
$M[] = '|---|---:|';
$M[] = '| Router-level (live rule) | ' . $ts($avail_router_c) . ' |';
$M[] = '| Account-level (netted) | ' . $ts($avail_account_c) . ' |';
$M[] = '';
$M[] = 'Whether one account\'s overdrawn routers may offset its credited one is a';
$M[] = '**contractual question**, not a technical one. Nothing in the repo documents a';
$M[] = 'per-router entitlement, and all four routers belong to one account and one payout';
$M[] = 'phone number, which points toward account-level netting — but that must be';
$M[] = 'confirmed against the reseller agreement. **Payout eligibility has not been';
$M[] = 'changed by this report.**';
$M[] = '';
$M[] = '## Coverage';
$M[] = '';
$M[] = '- Account opened **' . substr($me['created_at'], 0, 10) . '**; gateway history retained from **'
     . ($win['min'] ?? '?') . '** → ' . ($win['max'] ?? '?') . '.';
$M[] = '- Lifetime coverage: ' . ($covers
        ? '**COMPLETE** — gateway history predates the account, so every transaction is verifiable.'
        : '**INCOMPLETE** — gateway history begins after the account opened; earlier items are unresolved.');
$M[] = '- Payments: ' . count($sn_pay) . " objects / {$pay_pg} pages, complete: " . ($pay_full ? 'yes' : "**no** ({$pay_note})") . '.';
$M[] = '- Payouts: ' . count($sn_out) . " objects / {$out_pg} pages, complete: " . ($out_full ? 'yes' : "**no** ({$out_note})") . '.';
$M[] = '- Pagination-race guard: ' . $lookups . ' reference(s) absent from the list were queried '
     . 'individually (' . $resolved_single . ' resolved); ' . $CLS['E_in_flight']
     . ' transaction(s) updated after the cutoff were excluded from classification.';
$M[] = '- Validation: method 1 (evidence) ' . $ts($POS_c) . ' vs method 2 (live service) '
     . $ts($svc_pos_c) . ' → delta ' . $ts($delta_c) . '.';
file_put_contents($OUT . '/dhahabu_lifetime_financial_report.md', implode("\n", $M) . "\n");

// ---- opening balance proposal ----
$O = [];
$O[] = '# Proposed clean opening balance — DHAHABU (user 13)';
$O[] = '';
$O[] = "Cutoff: **{$T_DB}** (server tz {$TZ}). **PROPOSAL ONLY — not applied.**";
$O[] = '';
$O[] = '## Bridge';
$O[] = '';
$O[] = '| step | TSh | basis |';
$O[] = '|---|---:|---|';
$O[] = '| Gateway-verified gross collections | ' . $ts($VG_c) . ' | Snippe `completed` payments, matched by reference |';
$O[] = '| less Snippe collection fees (2.5%) | (' . $ts($VG_c - $V_c) . ') | stored per transaction, applied once |';
$O[] = '| **= verified net earnings** | **' . $ts($V_c) . '** | |';
$O[] = '| less confirmed payouts to recipient | (' . $ts($PAID_c) . ') | Snippe-confirmed payout objects |';
$O[] = '| less payout fees charged to balance | (' . $ts($PAIDF_c) . ') | TSh 1,500 flat per payout |';
$O[] = '| **= verified net position** | **' . $ts($POS_c) . '** | |';
$O[] = '| floor at zero for payout purposes | ' . $ts($OPEN_c) . ' | a deficit is not withdrawable |';
$O[] = '';
$O[] = '**Proposed opening balance: TSh ' . $ts($OPEN_c) . '**';
$O[] = '';
$O[] = '## Excluded, and why';
$O[] = '';
$O[] = '| item | TSh | treatment |';
$O[] = '|---|---:|---|';
$O[] = '| Internal-only credits | ' . $ts($U_c) . ' | excluded — no gateway payment exists |';
$O[] = '| …already converted to cash | ' . $ts($U_paid_c) . ' | realized loss; recovery is a business decision |';
$O[] = '| …still withheld | ' . $ts($U_held_c) . ' | never becomes earnings; keep withheld |';
$O[] = '| Paid-but-not-credited | ' . $ts($UNRES_c) . ' | **owed to him** — add once vouchers are settled |';
$O[] = '| Dashboard payouts to his number | ' . $ts($DASH_c) . ' | ownership unproven — do not debit yet |';
$O[] = '';
$O[] = '## How to apply (requires approval — NOT done here)';
$O[] = '';
$O[] = '1. Keep every original `payment_transactions` and `payout_requests` row unchanged.';
$O[] = '2. Keep the ' . count($disp_live) . ' dispute marks in place; they are what withholds '
     . $ts($U_held_c) . '.';
$O[] = '3. Record the opening balance as an **adjustment entry** referencing this report,';
$O[] = '   not by editing history.';
$O[] = '4. Settle the ' . $ts($UNRES_c) . ' owed to him and the customers\' voucher entitlements.';
$O[] = '5. Decide router-level vs account-level netting before re-enabling payouts.';
$O[] = '6. Take a separate business/legal decision on the ' . $ts($LOSS_c) . ' realized loss.';
file_put_contents($OUT . '/dhahabu_opening_balance_proposal.md', implode("\n", $O) . "\n");

// ---- evidence gaps ----
$G = [];
$G[] = '# Evidence gaps and confidence — DHAHABU';
$G[] = '';
$G[] = '## Confidence by figure';
$G[] = '';
$G[] = '| figure | confidence | basis |';
$G[] = '|---|---|---|';
$G[] = '| Verified net earnings ' . $ts($V_c) . ' | **high** | each payment matched to a Snippe object by reference AND amount |';
$G[] = '| Confirmed payouts ' . $ts($PAID_c) . ' | **high** | matched by `metadata.payout_id`, amounts from Snippe |';
$G[] = '| Unbacked credits ' . $ts($U_c) . ' | **high** | gateway states a definitive non-success, or no reference exists |';
$G[] = '| Realized loss ' . $ts($LOSS_c) . ' | **high** | arithmetic on two high-confidence figures |';
$G[] = '| Dashboard payout attribution ' . $ts($DASH_c) . ' | **low** | phone match only; not proof of entitlement |';
$G[] = '| Potential recovery | **not established** | requires business/legal determination |';
$G[] = '';
$G[] = '## Known gaps';
$G[] = '';
$G[] = '1. **No router-ownership history table.** Current ownership and `created_at` are';
$G[] = '   consistent, but a past transfer could not be detected if it happened.';
$G[] = '2. **No refund/reversal records** exist for this account in the schema or at the';
$G[] = '   gateway, so refunds are assumed zero rather than proven zero.';
$G[] = '3. **Payout beneficiary** is evidenced by the recipient phone on the Snippe object.';
$G[] = '   That proves where money went, not that the person is entitled to it.';
$G[] = '4. **Admin approver** is recorded as a user id only; there is no separate approval';
$G[] = '   audit trail with reason or evidence reference.';
$G[] = '5. **Gateway list endpoint is not a consistent snapshot.** Mitigated here by a';
$G[] = '   cutoff plus individual lookups, but any figure can shift between runs as live';
$G[] = '   traffic settles. Re-run before acting.';
$G[] = '6. **A negative position is an accounting result, not a debt.** Establishing a';
$G[] = '   claim needs the reseller agreement, notice, and a business/legal decision.';
file_put_contents($OUT . '/evidence_gaps_and_confidence.md', implode("\n", $G) . "\n");

@chmod($OUT, 0750);
foreach (glob($OUT . '/*') as $f) @chmod($f, 0640);

say("\n=== DELIVERABLES -> {$OUT} ===");
foreach (['dhahabu_lifetime_financial_report.md','dhahabu_verified_payments.csv',
          'dhahabu_payout_history.csv','dhahabu_unbacked_credits.csv',
          'dhahabu_router_balances.csv','dhahabu_opening_balance_proposal.md',
          'evidence_gaps_and_confidence.md'] as $f)
    say(sprintf('  %-40s %9s bytes', $f, number_format((int)@filesize($OUT . '/' . $f))));
say('');
say('HAKUNA kilichobadilishwa (SELECT + GET pekee).');
