<?php
/**
 * incident/2026-10-28-payment-integrity/reconcile.php
 * ==================================================================
 * UPATANISHI WA MALIPO NA CASH-OUT DHIDI YA SNIPPE — KUSOMA PEKEE
 * ==================================================================
 *
 * ⚠️ HAIBADILISHI CHOCHOTE. Query zote ni SELECT. Haitumi malipo,
 * haitumi cash-out, haiandiki kwenye database, haiwasiliani na router.
 * Endpoint zinazotumika ni GET pekee: /v1/payments, /v1/payouts,
 * /v1/payments/balance.
 *
 * Matumizi:
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php reconcile.php --out=/var/www/tech5g/private/incident_20261028
 *
 * Chaguo:
 *   --out=DIR     mahali pa kuandika ripoti (LAZIMA iwe nje ya web root)
 *   --mask=0      usifiche namba za simu (kwa faili za siri pekee)
 *
 * KANUNI ZA UPATANISHI
 * --------------------
 * 1. Chanzo cha ukweli ni SNIPPE, siyo database yetu, siyo ripoti ya
 *    uchunguzi wa awali. Kila namba hapa inakokotolewa upya.
 * 2. Kulinganisha hufanywa kwa VITAMBULISHO IMARA pekee: reference ya
 *    Snippe, external_reference, na metadata.payout_id. KAMWE kwa kiasi
 *    peke yake - miamala mingi ina kiasi kile kile (TSh 1,000).
 * 3. "Haipo kwenye Snippe" HAIMAANISHI "haikuwahi kuwepo" endapo muamala
 *    ni wa zamani kuliko historia tuliyoiweza kupata. Hali hiyo
 *    inaitwa 'unresolved_outside_coverage', SIYO 'phantom'.
 * 4. Ukurasa wa mwisho wa orodha ni ule ulio na items < 100. Tusipofika
 *    hapo, tunaandika kuwa historia HAIJAKAMILIKA badala ya kudhani.
 * ==================================================================
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); die("CLI only.\n"); }

$APP = getenv('TECH5G_DIR') ?: '/var/www/tech5g/app';
if (!is_file($APP . '/snippe_client.php')) {
    fwrite(STDERR, "Siwezi kupata app kwenye {$APP}. Weka TECH5G_DIR.\n");
    exit(2);
}
chdir($APP);
require_once $APP . '/login_signup.php';   // $conn
require_once $APP . '/snippe_client.php';  // snippeRequest(), snippeNormalizeStatus()
require_once $APP . '/balance_helper.php'; // GATEWAY_FEE_PERCENT, GATEWAY_PAYOUT_FEE

// ── chaguo ──
$OUT      = '/var/www/tech5g/private/incident_20261028';
$MASK     = true;
$DISPUTES = false;   // --write-disputes: weka alama (HAIBADILISHI salio wala historia)
foreach ($argv as $a) {
    if (strncmp($a, '--out=', 6) === 0)  $OUT  = substr($a, 6);
    if ($a === '--mask=0')               $MASK = false;
    if ($a === '--write-disputes')       $DISPUTES = true;
}

// Hesabu ya pesa kwa senti (integer), siyo float - angalia faili hiyo.
require_once __DIR__ . '/reconcile_money.php';
@mkdir($OUT, 0750, true);
if (!is_dir($OUT)) { fwrite(STDERR, "Siwezi kutengeneza {$OUT}\n"); exit(2); }

$CUTOFF = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
$HOLD   = "'pending','approved','awaiting_approval','success'";

function say(string $s): void { echo $s . "\n"; }
function mask(string $phone, bool $on): string
{
    if (!$on || strlen($phone) < 7) return $phone;
    return substr($phone, 0, 6) . str_repeat('*', strlen($phone) - 8) . substr($phone, -2);
}
function q($conn, string $sql): array
{
    $r = $conn->query($sql);
    if (!$r) { fwrite(STDERR, "SQL imeshindikana: " . $conn->error . "\n"); exit(3); }
    $out = [];
    while ($row = $r->fetch_assoc()) $out[] = $row;
    return $out;
}

// ══════════════════════════════════════════════════════════════════
//  1. VUTA HISTORIA YOTE YA SNIPPE (GET pekee, offset pagination)
// ══════════════════════════════════════════════════════════════════
/**
 * @return array [items, kamili(bool), kurasa, maelezo]
 */
function vutaOrodha(string $njia, int $kikomo_kurasa = 200): array
{
    $items = []; $kurasa = 0;
    for ($off = 0; $kurasa < $kikomo_kurasa; $off += 100, $kurasa++) {
        $res = snippeRequest('GET', $njia . '?limit=100&offset=' . $off, null, [], 45);
        if (!$res['ok']) {
            return [$items, false, $kurasa,
                    "orodha imekatika kwenye offset {$off}: " . $res['error']];
        }
        $batch = $res['data']['items'] ?? [];
        if (!is_array($batch)) $batch = [];
        foreach ($batch as $it) $items[] = $it;
        if (count($batch) < 100) {
            return [$items, true, $kurasa + 1, 'ukurasa wa mwisho umefikiwa'];
        }
    }
    return [$items, false, $kurasa, "kikomo cha kurasa {$kikomo_kurasa} kimefikiwa kabla ya mwisho"];
}

say("[1/6] Navuta malipo yote ya Snippe...");
[$sn_pay, $pay_kamili, $pay_kurasa, $pay_note] = vutaOrodha('/v1/payments');
say("      malipo: " . count($sn_pay) . " (kurasa {$pay_kurasa}, kamili: "
    . ($pay_kamili ? 'NDIYO' : 'HAPANA - ' . $pay_note) . ")");

say("[2/6] Navuta cash-out zote za Snippe...");
[$sn_out, $out_kamili, $out_kurasa, $out_note] = vutaOrodha('/v1/payouts');
say("      cash-out: " . count($sn_out) . " (kurasa {$out_kurasa}, kamili: "
    . ($out_kamili ? 'NDIYO' : 'HAPANA - ' . $out_note) . ")");

if (!$pay_kamili || !$out_kamili) {
    say("");
    say("⚠️  HISTORIA HAIJAKAMILIKA. Ripoti itaendelea, lakini miamala");
    say("    isiyopatikana itaitwa 'unresolved', SIYO 'phantom'.");
}

// index kwa vitambulisho imara
$pay_by_ref = [];     // reference -> item
$pay_window = ['min' => null, 'max' => null];
foreach ($sn_pay as $p) {
    $ref = (string)($p['reference'] ?? '');
    if ($ref !== '') $pay_by_ref[$ref] = $p;
    $ext = (string)($p['external_reference'] ?? '');
    if ($ext !== '' && !isset($pay_by_ref[$ext])) $pay_by_ref[$ext] = $p;
    $c = substr((string)($p['created_at'] ?? ''), 0, 10);
    if ($c !== '') {
        if ($pay_window['min'] === null || $c < $pay_window['min']) $pay_window['min'] = $c;
        if ($pay_window['max'] === null || $c > $pay_window['max']) $pay_window['max'] = $c;
    }
}
$out_by_ourref = [];  // metadata.payout_id -> item
$out_by_ref    = [];
foreach ($sn_out as $o) {
    $our = (string)($o['metadata']['payout_id'] ?? '');
    if ($our !== '') $out_by_ourref[$our] = $o;
    $ref = (string)($o['reference'] ?? '');
    if ($ref !== '') $out_by_ref[$ref] = $o;
}

// ══════════════════════════════════════════════════════════════════
//  2. SOMA REKODI ZETU
// ══════════════════════════════════════════════════════════════════
say("[3/6] Nasoma rekodi zetu...");
$txns = q($conn, "SELECT transaction_id, user_id, router_id, status, amount,
                         fee_amount, net_amount, gateway_reference, voucher_code,
                         created_at, updated_at
                    FROM payment_transactions");
$pouts = q($conn, "SELECT id, user_id, router_id, phone_number, amount, fee_amount,
                          external_id, gateway_reference, status, fail_reason,
                          created_at, updated_at
                     FROM payout_requests");
$routers = [];
foreach (q($conn, "SELECT m.router_id, m.user_id, IFNULL(u.username,'?') un,
                          IFNULL(u.phone,'') ph, IFNULL(u.role,'') role
                     FROM mikrotik_configs m LEFT JOIN users u ON u.id=m.user_id") as $r) {
    $routers[(int)$r['router_id']] = $r;
}
$users = [];
foreach (q($conn, "SELECT id, username, IFNULL(phone,'') phone, IFNULL(role,'') role FROM users") as $u) {
    $users[(int)$u['id']] = $u;
}
say("      miamala: " . count($txns) . ", maombi ya cash-out: " . count($pouts)
    . ", routers: " . count($routers) . ", watumiaji: " . count($users));

// ══════════════════════════════════════════════════════════════════
//  3. AINISHA HITILAFU
// ══════════════════════════════════════════════════════════════════
say("[4/6] Nalinganisha...");
$anomalies = [];
$add = function (array $a) use (&$anomalies) { $anomalies[] = $a; };

// --- marudio ya reference kwenye rekodi ZETU ---
$by_ref_ours = [];
foreach ($txns as $t) {
    $ref = (string)$t['gateway_reference'];
    if ($ref !== '') $by_ref_ours[$ref][] = $t;
}

// 1-3, 6, 12: miamala yetu 'completed'
$phantom_per_router = [];
foreach ($txns as $t) {
    $ref  = (string)$t['gateway_reference'];
    $st   = (string)$t['status'];
    $net  = (float)$t['net_amount'];
    $rid  = (int)$t['router_id'];
    $sp   = $ref !== '' ? ($pay_by_ref[$ref] ?? null) : null;
    $gst  = $sp ? snippeNormalizeStatus((string)($sp['status'] ?? '')) : null;
    $graw = $sp ? (string)($sp['status'] ?? '') : '';

    if ($st === 'completed') {
        if ($ref === '') {
            $add(['class' => 'completed_no_reference', 'confidence' => 'confirmed',
                  'txn' => $t, 'gateway_status' => 'hakuna reference', 'net' => $net,
                  'cause' => 'imekamilishwa bila reference ya gateway - hakuna ushahidi wa malipo',
                  'treat' => 'ondoa mkopo', 'review' => 1]);
            $phantom_per_router[$rid] = ($phantom_per_router[$rid] ?? 0) + $net;

        } elseif ($sp === null) {
            // Haipo kwenye Snippe. Ni 'phantom' TU ikiwa iko ndani ya
            // dirisha la historia tuliyoipata.
            $created = substr((string)$t['created_at'], 0, 10);
            $ndani = $pay_kamili && $pay_window['min'] !== null && $created >= $pay_window['min'];
            $add(['class' => $ndani ? 'completed_no_gateway_record' : 'unresolved_outside_coverage',
                  'confidence' => $ndani ? 'probable' : 'unresolved',
                  'txn' => $t, 'gateway_status' => 'haipo kwenye orodha', 'net' => $net,
                  'cause' => $ndani
                      ? 'reference haipo kwenye historia kamili ya Snippe'
                      : 'muamala ni wa zamani kuliko historia tuliyoipata - HATUJUI',
                  'treat' => $ndani ? 'ondoa mkopo' : 'ukaguzi wa mkono', 'review' => 1]);
            if ($ndani) $phantom_per_router[$rid] = ($phantom_per_router[$rid] ?? 0) + $net;

        } elseif ($gst !== 'success') {
            $add(['class' => 'completed_but_gateway_failed', 'confidence' => 'confirmed',
                  'txn' => $t, 'gateway_status' => $graw, 'net' => $net,
                  'cause' => "Snippe inathibitisha '{$graw}' - pesa haikuwahi kuingia",
                  'treat' => 'ondoa mkopo', 'review' => 0]);
            $phantom_per_router[$rid] = ($phantom_per_router[$rid] ?? 0) + $net;

        } else {
            // imelingana - kagua KIASI
            $g_amt = isset($sp['amount']['value']) ? (float)$sp['amount']['value'] : null;
            if ($g_amt !== null && abs($g_amt - (float)$t['amount']) > 0.01) {
                $add(['class' => 'amount_mismatch', 'confidence' => 'confirmed',
                      'txn' => $t, 'gateway_status' => $graw, 'net' => $net,
                      'cause' => "tumekopesha kwa " . (float)$t['amount']
                               . " lakini Snippe wamepokea {$g_amt}",
                      'treat' => 'rekebisha mkopo kwa kiasi halisi', 'review' => 1]);
            }
        }

        // 5/12: reference moja, miamala mingi 'completed'
        if ($ref !== '' && count($by_ref_ours[$ref] ?? []) > 1) {
            $kamili = 0;
            foreach ($by_ref_ours[$ref] as $x) if ($x['status'] === 'completed') $kamili++;
            if ($kamili > 1) {
                $add(['class' => 'duplicate_credit', 'confidence' => 'confirmed',
                      'txn' => $t, 'gateway_status' => $graw, 'net' => $net,
                      'cause' => "reference {$ref} ina {$kamili} miamala 'completed'",
                      'treat' => 'acha mmoja, ondoa wengine', 'review' => 1]);
            }
        }

    } else {
        // 4: Snippe wamepokea pesa lakini sisi hatujampa mteja vocha
        if ($sp !== null && $gst === 'success' && $st !== 'duplicate') {
            // net_amount HAIJAWEKWA bado (inawekwa pale muamala unapokamilika),
            // hivyo tunakokotoa deni kutoka kiasi ghafi - vinginevyo kesi hizi
            // zingeonekana kama TSh 0 na kupotea kwenye jumla.
            $add(['class' => 'gateway_paid_not_credited', 'confidence' => 'confirmed',
                  'txn' => $t, 'gateway_status' => $graw,
                  'net' => calculateNetAmount((float)$t['amount']),
                  'cause' => "mteja ALILIPA (Snippe: success) lakini hali yetu ni '{$st}'"
                           . " - mteja hana vocha na mmiliki hajakopeshwa",
                  'treat' => 'ongeza mkopo + toa vocha', 'review' => 1]);
        }
    }
}

// 7-11: cash-out
$pout_by_ourref = [];
foreach ($pouts as $p) {
    $eid = (string)$p['external_id'];
    if ($eid !== '') $pout_by_ourref[$eid] = $p;
}
foreach ($pouts as $p) {
    $eid = (string)$p['external_id'];
    $st  = (string)$p['status'];
    $so  = $eid !== '' ? ($out_by_ourref[$eid] ?? null) : null;
    if ($so === null && !empty($p['gateway_reference'])) {
        $so = $out_by_ref[(string)$p['gateway_reference']] ?? null;
    }
    $gst = $so ? snippeNormalizeStatus((string)($so['status'] ?? '')) : null;

    if ($st === 'success' && $gst !== 'success') {
        $add(['class' => 'payout_internal_not_executed',
              'confidence' => $out_kamili ? 'probable' : 'unresolved',
              'payout' => $p, 'gateway_status' => $gst ?? 'haipo',
              'cause' => 'tumeandika success lakini Snippe hawana cash-out iliyokamilika',
              'treat' => 'ukaguzi wa mkono - pesa inaweza kuwa haikutoka', 'review' => 1]);
    }
    if (in_array($st, ['awaiting_approval', 'pending', 'approved'], true) && $gst === 'success') {
        $add(['class' => 'payout_stale_pending', 'confidence' => 'confirmed',
              'payout' => $p, 'gateway_status' => 'completed',
              'cause' => 'Snippe walituma pesa; rekodi yetu imekwama "' . $st . '"',
              'treat' => "weka 'success' - salio HALIBADILIKI (zote mbili zinashikilia)",
              'review' => 0]);
    }
    if (in_array($st, ['failed', 'rejected'], true) && $gst === 'success') {
        $add(['class' => 'payout_failed_but_executed', 'confidence' => 'confirmed',
              'payout' => $p, 'gateway_status' => 'completed',
              'cause' => 'HASARA MARA MBILI: salio limerudishwa LAKINI pesa ilitoka kweli',
              'treat' => "weka 'success' - inarudisha hold iliyopotea", 'review' => 1]);
    }
    if ($so !== null) {
        $g_amt = isset($so['amount']['value']) ? (float)$so['amount']['value'] : null;
        if ($g_amt !== null && abs($g_amt - (float)$p['amount']) > 0.01) {
            $add(['class' => 'payout_amount_mismatch', 'confidence' => 'confirmed',
                  'payout' => $p, 'gateway_status' => (string)($so['status'] ?? ''),
                  'cause' => "tumeandika " . (float)$p['amount'] . " lakini Snippe wametuma {$g_amt}",
                  'treat' => 'rekebisha kiasi', 'review' => 1]);
        }
    }
}
// 7: cash-out za Snippe ambazo HATUNA rekodi yake
foreach ($sn_out as $o) {
    $our = (string)($o['metadata']['payout_id'] ?? '');
    if ($our !== '' && isset($pout_by_ourref[$our])) continue;
    if (snippeNormalizeStatus((string)($o['status'] ?? '')) !== 'success') continue;
    $add(['class' => 'payout_dashboard_unrecorded', 'confidence' => 'confirmed',
          'snippe_payout' => $o, 'gateway_status' => 'completed',
          'cause' => 'cash-out ya Snippe (source: ' . ($o['source'] ?? '?')
                   . ') haina rekodi yetu - float imepungua bila ledger kupungua',
          'treat' => 'tambua mmiliki KWA USHAHIDI kisha andika rekodi', 'review' => 1]);
}

say("      hitilafu zilizopatikana: " . count($anomalies));

// ══════════════════════════════════════════════════════════════════
//  4. HALI YA KIFEDHA YA KILA RESELLER
// ══════════════════════════════════════════════════════════════════
say("[5/6] Nakokotoa hali ya kila reseller...");

$pos = [];  // user_id -> hesabu
$ensure = function (int $uid) use (&$pos, $users) {
    if (!isset($pos[$uid])) {
        $pos[$uid] = ['uid' => $uid,
            'un' => $users[$uid]['username'] ?? '?', 'role' => $users[$uid]['role'] ?? '',
            'routers' => [], 'gross_verified' => 0.0, 'net_verified' => 0.0,
            'net_recorded' => 0.0, 'phantom' => 0.0, 'unresolved' => 0.0,
            'uncredited' => 0.0, 'paid_out' => 0.0, 'payout_fees' => 0.0,
            'held' => 0.0, 'unrecorded_out' => 0.0];
    }
};
foreach ($routers as $rid => $r) { $ensure((int)$r['user_id']); $pos[(int)$r['user_id']]['routers'][] = $rid; }

foreach ($txns as $t) {
    $uid = (int)$t['user_id']; $ensure($uid);
    if ($t['status'] !== 'completed') continue;
    $pos[$uid]['net_recorded'] += (float)$t['net_amount'];
    $ref = (string)$t['gateway_reference'];
    $sp  = $ref !== '' ? ($pay_by_ref[$ref] ?? null) : null;
    if ($sp && snippeNormalizeStatus((string)($sp['status'] ?? '')) === 'success') {
        $pos[$uid]['gross_verified'] += (float)$t['amount'];
        $pos[$uid]['net_verified']   += (float)$t['net_amount'];
    }
}
foreach ($anomalies as $a) {
    if (isset($a['txn'])) {
        $uid = (int)$a['txn']['user_id']; $ensure($uid);
        if (in_array($a['class'], ['completed_but_gateway_failed',
                'completed_no_gateway_record', 'completed_no_reference'], true)) {
            $pos[$uid]['phantom'] += (float)$a['net'];
        } elseif ($a['class'] === 'unresolved_outside_coverage') {
            $pos[$uid]['unresolved'] += (float)$a['net'];
        } elseif ($a['class'] === 'gateway_paid_not_credited') {
            $pos[$uid]['uncredited'] += (float)$a['net'];
        }
    }
}
foreach ($pouts as $p) {
    $uid = (int)$p['user_id']; $ensure($uid);
    if ($p['status'] === 'success') {
        $pos[$uid]['paid_out']    += (float)$p['amount'];
        $pos[$uid]['payout_fees'] += (float)$p['fee_amount'];
    } elseif (in_array($p['status'], ['pending', 'approved', 'awaiting_approval'], true)) {
        $pos[$uid]['held'] += (float)$p['amount'] + (float)$p['fee_amount'];
    }
}
// cash-out za dashboard: tunaziripoti kwa namba ya mpokeaji, HATUZIMPANGII
// mtu kiotomatiki - jina kwenye noti SIYO ushahidi wa umiliki.
$dashboard = [];
foreach ($anomalies as $a) {
    if ($a['class'] !== 'payout_dashboard_unrecorded') continue;
    $o = $a['snippe_payout'];
    $phone = (string)($o['recipient']['phone'] ?? '');
    $dashboard[] = ['phone' => $phone,
        'name'   => (string)($o['recipient']['name'] ?? ''),
        'amount' => (float)($o['amount']['value'] ?? 0),
        'fee'    => (float)($o['fees']['value'] ?? 0),
        'when'   => (string)($o['completed_at'] ?? ''),
        'ref'    => (string)($o['reference'] ?? ''),
        'source' => (string)($o['source'] ?? ''),
        'narration' => (string)($o['narration'] ?? '')];
}

// ══════════════════════════════════════════════════════════════════
//  5. BATCH YA MAREKEBISHO (DRY RUN - HAITEKELEZWI)
// ══════════════════════════════════════════════════════════════════
say("[6/6] Naandika ripoti na batch ya marekebisho (DRY RUN)...");

$cases = [];
foreach ($anomalies as $a) {
    // Kesi zinazohitaji hukumu ya mtu HAZIINGII kwenye batch ya kiotomatiki.
    if (!in_array($a['class'], ['completed_but_gateway_failed',
            'completed_no_reference', 'payout_stale_pending'], true)) continue;
    if (($a['confidence'] ?? '') !== 'confirmed') continue;

    if (isset($a['txn'])) {
        $t = $a['txn'];
        $cases[] = ['class' => $a['class'], 'user_id' => (int)$t['user_id'],
            'router_id' => (int)$t['router_id'], 'transaction_id' => $t['transaction_id'],
            'payout_id' => null, 'gateway_reference' => (string)$t['gateway_reference'],
            'debit' => round((float)$t['net_amount'], 2), 'credit' => 0.0,
            'internal' => 'completed', 'gateway' => (string)$a['gateway_status'],
            'cause' => $a['cause'], 'review' => (int)$a['review']];
    } else {
        $p = $a['payout'];
        $cases[] = ['class' => $a['class'], 'user_id' => (int)$p['user_id'],
            'router_id' => (int)$p['router_id'], 'transaction_id' => null,
            'payout_id' => (int)$p['id'], 'gateway_reference' => (string)$p['gateway_reference'],
            'debit' => 0.0, 'credit' => 0.0,
            'internal' => (string)$p['status'], 'gateway' => 'completed',
            'cause' => $a['cause'], 'review' => (int)$a['review']];
    }
}
// Mpangilio IMARA -> hash inayojirudia (deterministic)
usort($cases, fn($x, $y) => [$x['class'], (string)$x['transaction_id'], (string)$x['payout_id']]
                        <=> [$y['class'], (string)$y['transaction_id'], (string)$y['payout_id']]);

$batch_ref = 'REM-' . date('Ymd') . '-0001';
$lines = [];
foreach ($cases as $i => &$c) {
    $c['case_ref'] = $batch_ref . '-' . str_pad((string)($i + 1), 4, '0', STR_PAD_LEFT);
    $c['idempotency_key'] = hash('sha256', $c['class'] . '|' . (string)$c['transaction_id']
        . '|' . (string)$c['payout_id'] . '|' . number_format($c['debit'], 2, '.', ''));
    $lines[] = $c['idempotency_key'];
}
unset($c);
$evidence_hash = hash('sha256', implode("\n", $lines));
$total_debit = array_sum(array_column($cases, 'debit'));

// ── faili za matokeo ──
$bal = snippeBalance();
$float = $bal['ok'] ? (int)$bal['available'] : null;

$json = ['batch_ref' => $batch_ref, 'data_cutoff_utc' => $CUTOFF,
    'evidence_hash' => $evidence_hash, 'status' => 'dry_run',
    'applied' => false,
    'coverage' => ['payments_complete' => $pay_kamili, 'payments_note' => $pay_note,
                   'payments_window' => $pay_window, 'payments_rows' => count($sn_pay),
                   'payouts_complete' => $out_kamili, 'payouts_note' => $out_note,
                   'payouts_rows' => count($sn_out)],
    'totals' => ['case_count' => count($cases), 'total_debit' => round($total_debit, 2),
                 'total_credit' => 0.0, 'snippe_float' => $float],
    'cases' => $cases];
file_put_contents($OUT . '/batch.json', json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

$fh = fopen($OUT . '/anomalies.csv', 'w');
fputcsv($fh, ['class', 'confidence', 'user_id', 'router_id', 'transaction_id', 'payout_id',
              'gateway_reference', 'amount', 'net_amount', 'internal_status', 'gateway_status',
              'created_at', 'root_cause', 'expected_treatment', 'needs_review']);
foreach ($anomalies as $a) {
    $t = $a['txn'] ?? null; $p = $a['payout'] ?? null; $s = $a['snippe_payout'] ?? null;
    fputcsv($fh, [$a['class'], $a['confidence'] ?? '',
        $t['user_id'] ?? ($p['user_id'] ?? ''), $t['router_id'] ?? ($p['router_id'] ?? ''),
        $t['transaction_id'] ?? '', $p['id'] ?? '',
        $t['gateway_reference'] ?? ($p['gateway_reference'] ?? ($s['reference'] ?? '')),
        $t['amount'] ?? ($p['amount'] ?? ($s['amount']['value'] ?? '')),
        $a['net'] ?? '', $t['status'] ?? ($p['status'] ?? 'HAKUNA REKODI'),
        $a['gateway_status'] ?? '',
        $t['created_at'] ?? ($p['created_at'] ?? ($s['completed_at'] ?? '')),
        $a['cause'], $a['treat'], $a['review'] ?? 1]);
}
fclose($fh);

$fh = fopen($OUT . '/reseller_positions.csv', 'w');
fputcsv($fh, ['user_id', 'username', 'role', 'routers', 'gross_collected_verified',
              'net_earned_verified', 'net_credited_recorded', 'phantom_credit',
              'unresolved_credit', 'owed_but_uncredited', 'already_paid_out',
              'payout_fees_paid', 'currently_held', 'balance_shown_now',
              'balance_corrected', 'over_withdrawn', 'confidence']);
ksort($pos);
$tot = ['phantom' => 0.0, 'shown' => 0.0, 'corrected' => 0.0, 'over' => 0.0,
        'uncredited' => 0.0, 'unresolved' => 0.0, 'paid' => 0.0];
foreach ($pos as $uid => $r) {
    $shown     = $r['net_recorded'] - $r['paid_out'] - $r['payout_fees'] - $r['held'];
    $corrected = $shown - $r['phantom'];
    $over      = $corrected < 0 ? -$corrected : 0.0;
    $conf = ($r['unresolved'] > 0 || !$pay_kamili || !$out_kamili) ? 'probable' : 'confirmed';
    fputcsv($fh, [$uid, $r['un'], $r['role'], implode('|', $r['routers']),
        round($r['gross_verified'], 2), round($r['net_verified'], 2),
        round($r['net_recorded'], 2), round($r['phantom'], 2), round($r['unresolved'], 2),
        round($r['uncredited'], 2), round($r['paid_out'], 2), round($r['payout_fees'], 2),
        round($r['held'], 2), round($shown, 2), round($corrected, 2), round($over, 2), $conf]);
    $tot['phantom'] += $r['phantom']; $tot['shown'] += $shown;
    $tot['corrected'] += $corrected;  $tot['over'] += $over;
    $tot['uncredited'] += $r['uncredited']; $tot['unresolved'] += $r['unresolved'];
    $tot['paid'] += $r['paid_out'];
}
fclose($fh);

$fh = fopen($OUT . '/unrecorded_payouts.csv', 'w');
fputcsv($fh, ['completed_at', 'amount', 'fee', 'recipient_name', 'recipient_phone_masked',
              'snippe_reference', 'source', 'narration', 'owner_determination']);
foreach ($dashboard as $d) {
    fputcsv($fh, [$d['when'], $d['amount'], $d['fee'], $d['name'],
        mask($d['phone'], $MASK), $d['ref'], $d['source'], $d['narration'],
        'HAIJAAMULIWA - jina kwenye noti SIYO ushahidi wa umiliki']);
}
fclose($fh);

// muhtasari kwa aina
$byclass = [];
foreach ($anomalies as $a) {
    $k = $a['class'];
    $byclass[$k]['n'] = ($byclass[$k]['n'] ?? 0) + 1;
    $byclass[$k]['net'] = ($byclass[$k]['net'] ?? 0)
        + (float)($a['net'] ?? ($a['payout']['amount'] ?? ($a['snippe_payout']['amount']['value'] ?? 0)));
}
ksort($byclass);

$R = [];
$R[] = '# Upatanishi wa malipo na cash-out — ' . $CUTOFF . ' UTC';
$R[] = '';
$R[] = '**Batch:** `' . $batch_ref . '`  ·  **evidence_hash:** `' . $evidence_hash . '`';
$R[] = '**Hali:** `dry_run` — HAKUNA kilichotekelezwa.';
$R[] = '';
$R[] = '## Ukamilifu wa historia ya Snippe';
$R[] = '';
$R[] = '| | rows | kurasa | kamili | maelezo |';
$R[] = '|---|---|---|---|---|';
$R[] = '| malipo | ' . count($sn_pay) . ' | ' . $pay_kurasa . ' | '
     . ($pay_kamili ? 'NDIYO' : '**HAPANA**') . ' | ' . $pay_note . ' |';
$R[] = '| cash-out | ' . count($sn_out) . ' | ' . $out_kurasa . ' | '
     . ($out_kamili ? 'NDIYO' : '**HAPANA**') . ' | ' . $out_note . ' |';
$R[] = '';
$R[] = 'Dirisha la malipo ya Snippe: **' . ($pay_window['min'] ?? '?') . ' → '
     . ($pay_window['max'] ?? '?') . '**.';
$R[] = '';
$R[] = '## Hitilafu kwa aina';
$R[] = '';
$R[] = '| aina | idadi | TSh |';
$R[] = '|---|---|---|';
foreach ($byclass as $k => $v) {
    $R[] = '| `' . $k . '` | ' . $v['n'] . ' | ' . number_format($v['net'], 0) . ' |';
}
$R[] = '';
$R[] = '## Jumla';
$R[] = '';
$R[] = '| | TSh |';
$R[] = '|---|---|';
$R[] = '| Float halisi ya Snippe | ' . ($float === null ? '?' : number_format($float)) . ' |';
$R[] = '| Salio linaloonyeshwa resellers (jumla) | ' . number_format($tot['shown'], 0) . ' |';
$R[] = '| Mkopo wa hewa (phantom) | **' . number_format($tot['phantom'], 0) . '** |';
$R[] = '| Salio baada ya marekebisho | ' . number_format($tot['corrected'], 0) . ' |';
$R[] = '| Pesa ya hewa ILIYOSHATOLEWA (haiwezi kurudishwa) | **'
     . number_format($tot['over'], 0) . '** |';
$R[] = '| Tunalodaiwa (mteja alilipa, hatujakopesha) | ' . number_format($tot['uncredited'], 0) . ' |';
$R[] = '| Haijulikani (nje ya historia) | ' . number_format($tot['unresolved'], 0) . ' |';
$R[] = '| Jumla iliyotolewa kihalali + hewa | ' . number_format($tot['paid'], 0) . ' |';
$R[] = '';
$R[] = '## Batch ya marekebisho (HAIJATEKELEZWA)';
$R[] = '';
$R[] = '- kesi: **' . count($cases) . '**';
$R[] = '- debit inayopendekezwa: **TSh ' . number_format($total_debit, 2) . '**';
$R[] = '- credit inayopendekezwa: TSh 0.00';
$R[] = '';
$R[] = 'Kesi zinazohitaji hukumu ya mtu (`amount_mismatch`, `duplicate_credit`,';
$R[] = '`gateway_paid_not_credited`, `payout_dashboard_unrecorded`,';
$R[] = '`payout_internal_not_executed`, `unresolved_outside_coverage`)';
$R[] = '**HAZIMO** kwenye batch hii. Zinaripotiwa tu.';
$R[] = '';
$R[] = '## Faili';
$R[] = '';
$R[] = '- `anomalies.csv` — hitilafu zote, moja kwa mstari, na ushahidi';
$R[] = '- `reseller_positions.csv` — hali ya KILA reseller';
$R[] = '- `unrecorded_payouts.csv` — cash-out za dashboard (namba zimefichwa)';
$R[] = '- `batch.json` — batch ya marekebisho + evidence_hash';
$R[] = '';
$R[] = '> Namba za simu zimefichwa. Endesha na `--mask=0` kwa faili za siri pekee.';
file_put_contents($OUT . '/report.md', implode("\n", $R) . "\n");

// ══════════════════════════════════════════════════════════════════
//  6. ALAMA ZA MASHAKA (--write-disputes)
// ══════════════════════════════════════════════════════════════════
// HII SIYO MAREKEBISHO YA SALIO. payment_transactions HAIGUSWI.
// Inaweka alama tu, na balance_helper.php inaondoa alama hizo kwenye
// salio linaloweza kutolewa - hivyo mkopo wa hewa hauwezi kutolewa
// wakati marekebisho halisi yanasubiri idhini ya maker-checker.
if ($DISPUTES) {
    say('');
    say('Naandika alama za mashaka (transaction_disputes)...');

    $aina_za_mashaka = ['completed_but_gateway_failed', 'completed_no_reference',
                        'completed_no_gateway_record'];
    $n_ins = 0; $n_senti = 0; $imeshindikana = 0;

    $up = $conn->prepare(
        "INSERT INTO transaction_disputes
            (transaction_id, user_id, router_id, net_amount, anomaly_class,
             internal_status, gateway_status, confidence, evidence, batch_ref, updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,NOW())
         ON DUPLICATE KEY UPDATE
            net_amount     = VALUES(net_amount),
            anomaly_class  = VALUES(anomaly_class),
            gateway_status = VALUES(gateway_status),
            confidence     = VALUES(confidence),
            evidence       = VALUES(evidence),
            batch_ref      = VALUES(batch_ref),
            updated_at     = NOW()"
    );

    foreach ($anomalies as $a) {
        if (!isset($a['txn']) || !in_array($a['class'], $aina_za_mashaka, true)) continue;
        if (($a['confidence'] ?? '') !== 'confirmed') continue;  // shaka HAIZUII pesa

        $t   = $a['txn'];
        $tid = (string)$t['transaction_id'];
        $uid = (int)$t['user_id'];
        $rid = $t['router_id'] !== null ? (int)$t['router_id'] : null;
        $net = shil(senti($a['net']));
        $cls = $a['class'];
        $ist = (string)$t['status'];
        $gst = mb_substr((string)$a['gateway_status'], 0, 32);
        $cnf = 'confirmed';
        $ev  = mb_substr((string)$a['cause'], 0, 255);

        $up->bind_param("siisssssss", $tid, $uid, $rid, $net, $cls, $ist, $gst, $cnf, $ev, $batch_ref);
        if ($up->execute()) { $n_ins++; $n_senti += senti($a['net']); }
        else { $imeshindikana++; }
    }
    $up->close();

    say("  alama zilizoandikwa/zilizosasishwa: {$n_ins}  (TSh " . number_format($n_senti / 100, 2) . ')');
    if ($imeshindikana) say("  ⚠️  zilizoshindikana: {$imeshindikana}");

    $r = $conn->query("SELECT COUNT(*) n, COALESCE(SUM(net_amount),0) s
                         FROM transaction_disputes
                        WHERE resolved_at IS NULL AND confidence='confirmed'");
    $live = $r->fetch_assoc();
    say("  zinazoshikilia pesa SASA: {$live['n']} (TSh " . number_format((float)$live['s'], 2) . ')');
    say('  payment_transactions HAIJAGUSWA - hii ni hold yenye ushahidi, siyo marekebisho.');
}

say('');
say('Imeandikwa kwenye ' . $OUT . ':');
foreach (['report.md', 'anomalies.csv', 'reseller_positions.csv',
          'unrecorded_payouts.csv', 'batch.json'] as $f) {
    say(sprintf('  %-26s %s bytes', $f, number_format((int)@filesize($OUT . '/' . $f))));
}
say('');
say('evidence_hash: ' . $evidence_hash);
say('HAKUNA kilichobadilishwa. Batch iko "dry_run".');
