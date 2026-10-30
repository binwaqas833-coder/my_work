<?php
/**
 * admin_recoveries.php — madai ya kurejesha pesa (STAFF PEKEE)
 * ------------------------------------------------------------------
 * Ukurasa huu unaonyesha madai, risiti na ukaguzi; na unaruhusu staff
 * KUREKODI pesa iliyoingia kurudisha deni.
 *
 * ⚠️ HAULIPI MTU, HAUTOI MKOPO, HAUFUNGUI CASH-OUT. Unarekodi tu pesa
 * ILIYOKWISHA INGIA, na kiasi kinatoka KWA GATEWAY - operator anaweka
 * REJEA pekee. Angalia recovery_helper.php kwa mipaka kamili.
 */

session_start();
include 'login_signup.php';
require_once 'snippe_client.php';     // snippeRequest() - kuthibitisha rejea
require_once 'recovery_helper.php';

// ── SESSION TIMEOUT (dakika 15) ──
$timeout = 900;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
    session_unset(); session_destroy();
    header("Location: index.php?msg=Session yako imeisha.");
    exit();
}
$_SESSION['last_activity'] = time();

// ── LINDA UKURASA ──
// Safu ya huduma inakagua tena (recoveryActorAllowed) - ukurasa siyo
// kizuizi cha pekee.
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$ACTOR = ['id' => (int)$_SESSION['user_id'], 'role' => (string)$_SESSION['role']];
$flash = null;
$receipt_text = null;

// ══════════════════════════════════════════════════════════════════
//  JEDWALI ZINAHITAJIKA
//
//  Migration mbili zinahitajika PAMOJA (claims+receipts+audit, kisha
//  waivers). Ikiwa moja imekimbia na nyingine haijakimbia, query za
//  chini zingetupa mysqli_sql_exception 1146 na ukurasa ungeonyesha 500
//  - hasa katikati ya kurekodi malipo. Bora kueleza wazi.
// ══════════════════════════════════════════════════════════════════
$missing = [];
foreach (['recovery_claims', 'recovery_receipts',
          'recovery_audit_events', 'recovery_waivers'] as $tb) {
    if ($conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($tb) . "'")->num_rows === 0) {
        $missing[] = $tb;
    }
}
if ($missing) {
    http_response_code(503);
    echo '<!DOCTYPE html><html lang="sw"><meta charset="utf-8">'
       . '<title>Recovery - migration inahitajika</title>'
       . '<body style="font-family:system-ui;max-width:680px;margin:60px auto;padding:0 20px;'
       . 'background:#0d1117;color:#c9d1d9;line-height:1.7">'
       . '<h1 style="font-size:20px">Migration bado haijakimbia</h1>'
       . '<p>Jedwali hizi hazipo: <code style="color:#d29922">'
       . htmlspecialchars(implode(', ', $missing)) . '</code></p>'
       . '<p>Tumia hizi kwa mpangilio huu:</p>'
       . '<pre style="background:#161b22;padding:14px;border-radius:8px;overflow:auto">'
       . "migrations/2026-10-29_reseller_recovery_claims.sql\n"
       . "migrations/2026-10-30_recovery_waivers.sql</pre>"
       . '<p style="color:#8b949e;font-size:13px">Hakuna rekodi yoyote ya kifedha '
       . 'iliyoguswa. Ukurasa huu hauwezi kufanya kazi bila jedwali zote nne.</p>'
       . '</body></html>';
    exit;
}

// ══════════════════════════════════════════════════════════════════
//  POST
// ══════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $flash = ['ok' => false, 'msg' => 'Ombi hili si salama (CSRF). Refresh ukurasa ujaribu tena.'];
    } elseif (($_POST['action'] ?? '') === 'open_claim') {
        $flash = recoveryOpenClaim($conn, [
            'user_id'         => (int)($_POST['user_id'] ?? 0),
            'claim_amount'    => (string)($_POST['claim_amount'] ?? '0'),
            'basis'           => (string)($_POST['basis'] ?? ''),
            'netting_assumed' => !empty($_POST['netting_assumed']),
            'evidence_ref'    => (string)($_POST['evidence_ref'] ?? ''),
            'notes'           => (string)($_POST['notes'] ?? ''),
        ], $ACTOR);
    } elseif (($_POST['action'] ?? '') === 'record_waiver') {
        $flash = recoveryRecordWaiver($conn, [
            'claim_ref'     => (string)($_POST['claim_ref'] ?? ''),
            'waived_amount' => (string)($_POST['waived_amount'] ?? '0'),
            'reason'        => (string)($_POST['reason'] ?? ''),
            'approval_ref'  => (string)($_POST['approval_ref'] ?? ''),
            'approved_at'   => (string)($_POST['approved_at'] ?? ''),
        ], ['id' => (int)$_SESSION['user_id'], 'role' => (string)$_SESSION['role']]);
    } elseif (($_POST['action'] ?? '') === 'record_receipt') {
        $res = recoveryRecordReceipt($conn, [
            'claim_ref'          => (string)($_POST['claim_ref'] ?? ''),
            'method'             => (string)($_POST['method'] ?? ''),
            'external_reference' => (string)($_POST['external_reference'] ?? ''),
            'fee_borne_by'       => (string)($_POST['fee_borne_by'] ?? 'unset'),
            'allow_partial'      => !empty($_POST['allow_partial']),
            'value_date'         => (string)($_POST['value_date'] ?? ''),
            // benki/cash pekee - kwa snippe hizi zinapuuzwa, gateway ndiyo chanzo
            'gross_amount'       => (string)($_POST['gross_amount'] ?? '0'),
            'fee_amount'         => (string)($_POST['fee_amount'] ?? '0'),
            'net_amount'         => (string)($_POST['net_amount'] ?? '0'),
            'payer_name'         => (string)($_POST['payer_name'] ?? ''),
            'payer_phone'        => (string)($_POST['payer_phone'] ?? ''),
        ], $ACTOR);
        $flash = $res;
        if (!empty($res['ok']) && !empty($res['receipt']) && !empty($res['claim'])) {
            $receipt_text = recoveryReceiptText($res['claim'], $res['receipt']);
        }
    }
}

// ══════════════════════════════════════════════════════════════════
//  SOMA
// ══════════════════════════════════════════════════════════════════
$claims = [];
$q = $conn->query(
    "SELECT c.*, u.username,
            (SELECT IFNULL(SUM(r.applied_amount),0) FROM recovery_receipts r
              WHERE r.claim_id = c.id) paid_amount,
            (SELECT COUNT(*) FROM recovery_receipts r WHERE r.claim_id = c.id) receipt_count,
            (SELECT IFNULL(SUM(w.waived_amount),0) FROM recovery_waivers w
              WHERE w.claim_id = c.id) waived_amount,
            (SELECT COUNT(*) FROM recovery_waivers w WHERE w.claim_id = c.id) waiver_count
       FROM recovery_claims c
       LEFT JOIN users u ON u.id = c.user_id
      ORDER BY c.status IN ('paid','settled','written_off'), c.opened_at DESC"
);
while ($r = $q->fetch_assoc()) {
    // Pesa na msamaha vinaonyeshwa TOFAUTI: mkaguzi anahitaji kuona
    // senti ngapi ziliingia na senti ngapi ziliachiwa.
    $r['settled_amount']     = shil(senti($r['paid_amount']) + senti($r['waived_amount']));
    $r['outstanding_amount'] = shil(senti($r['claim_amount']) - senti($r['settled_amount']));
    $claims[] = $r;
}

$receipts = [];
$q = $conn->query(
    "SELECT r.*, c.claim_ref, u.username, a.username confirmer
       FROM recovery_receipts r
       LEFT JOIN recovery_claims c ON c.id = r.claim_id
       LEFT JOIN users u ON u.id = r.user_id
       LEFT JOIN users a ON a.id = r.confirmed_by
      ORDER BY r.confirmed_at DESC LIMIT 100"
);
while ($r = $q->fetch_assoc()) $receipts[] = $r;

$waivers = [];
$q = $conn->query(
    "SELECT w.*, c.claim_ref, u.username, a.username approver
       FROM recovery_waivers w
       LEFT JOIN recovery_claims c ON c.id = w.claim_id
       LEFT JOIN users u ON u.id = w.user_id
       LEFT JOIN users a ON a.id = w.approved_by
      ORDER BY w.approved_at DESC LIMIT 100"
);
while ($r = $q->fetch_assoc()) $waivers[] = $r;

$audit = [];
$q = $conn->query(
    "SELECT e.*, u.username actor
       FROM recovery_audit_events e
       LEFT JOIN users u ON u.id = e.actor_user_id
      ORDER BY e.id DESC LIMIT 100"
);
while ($r = $q->fetch_assoc()) $audit[] = $r;

$resellers = [];
$q = $conn->query("SELECT id, username FROM users ORDER BY username");
while ($r = $q->fetch_assoc()) $resellers[] = $r;

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$m = fn($v) => number_format((float)$v, 2);
$badge = ['open' => 'b-open', 'part_paid' => 'b-part', 'paid' => 'b-paid',
          'settled' => 'b-paid',
          'written_off' => 'b-off', 'void' => 'b-off'];
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Madai ya Kurejesha Pesa · Tech 5G</title>
<link rel="icon" href="favicon-32.png">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
:root{--bg:#0d1117;--card:#161b22;--line:#30363d;--tx:#e6edf3;--dim:#8b949e;
      --blue:#58a6ff;--green:#3fb950;--amber:#d29922;--red:#f85149;--accent3:#ff6b35}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--tx);
     font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:15px}
.wrap{max-width:1200px;margin:0 auto;padding:18px}
h1{font-size:20px;margin:0 0 4px}
.sub{color:var(--dim);font-size:13px;margin-bottom:18px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;
      padding:16px;margin-bottom:16px}
.card h2{font-size:15px;margin:0 0 12px;display:flex;align-items:center;gap:8px}
table{width:100%;border-collapse:collapse;font-size:13px}
th,td{padding:8px 10px;text-align:left;border-bottom:1px solid var(--line);vertical-align:top}
th{color:var(--dim);font-weight:600;font-size:11px;text-transform:uppercase;letter-spacing:.4px}
td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}
.badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600}
.b-open{background:rgba(210,153,34,.15);color:var(--amber);border:1px solid rgba(210,153,34,.3)}
.b-part{background:rgba(255,107,53,.15);color:var(--accent3);border:1px solid rgba(255,107,53,.3)}
.b-paid{background:rgba(63,185,80,.15);color:var(--green);border:1px solid rgba(63,185,80,.3)}
.b-off{background:rgba(139,148,158,.15);color:var(--dim);border:1px solid rgba(139,148,158,.3)}
.flash{padding:12px 14px;border-radius:8px;margin-bottom:16px;font-size:14px;line-height:1.5}
.f-ok{background:rgba(63,185,80,.1);border:1px solid rgba(63,185,80,.4);color:#7ee787}
.f-no{background:rgba(248,81,73,.1);border:1px solid rgba(248,81,73,.4);color:#ffa198}
label{display:block;font-size:12px;color:var(--dim);margin:10px 0 4px}
input,select,textarea{width:100%;padding:8px 10px;background:#0d1117;color:var(--tx);
    border:1px solid var(--line);border-radius:6px;font-size:14px;font-family:inherit}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:0 14px}
.btn{margin-top:14px;padding:9px 18px;border:none;border-radius:6px;background:var(--blue);
     color:#04121f;font-weight:700;cursor:pointer;font-size:14px}
.btn.warn{background:var(--accent3);color:#1a0b04}
.chk{display:flex;align-items:center;gap:8px;margin-top:12px;font-size:13px;color:var(--tx)}
.chk input{width:auto}
pre{background:#0d1117;border:1px solid var(--line);border-radius:8px;padding:14px;
    overflow:auto;font-size:12.5px;line-height:1.55;white-space:pre-wrap}
.note{font-size:12px;color:var(--dim);line-height:1.6;margin-top:10px}
.warn-note{color:var(--amber);background:rgba(210,153,34,.08);border:1px solid rgba(210,153,34,.3);border-radius:8px;padding:10px 12px}
.mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
.nav{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}
.nav a{padding:7px 14px;border:1px solid var(--line);border-radius:6px;
       color:var(--blue);text-decoration:none;font-size:13px}
.warnbox{background:rgba(210,153,34,.08);border:1px solid rgba(210,153,34,.35);
         border-radius:8px;padding:12px 14px;font-size:12.5px;line-height:1.6;color:#e3c07b}
@media(max-width:700px){.wrap{padding:12px}table{font-size:12px}th,td{padding:6px}}
</style>
</head>
<body>
<div class="wrap">

<h1><i class="fa-solid fa-scale-balanced"></i> Madai ya Kurejesha Pesa</h1>
<div class="sub">Pesa INAYOINGIA kurudisha deni la reseller. Haitoi mkopo, haifungui cash-out.</div>

<div class="nav">
  <a href="admin.php"><i class="fa-solid fa-sliders"></i> Admin Dashboard</a>
  <a href="admin_error_logs.php"><i class="fa-solid fa-bug"></i> Error Logs</a>
</div>

<?php if ($flash): ?>
  <div class="flash <?= !empty($flash['ok']) ? 'f-ok' : 'f-no' ?>">
    <?php if (!empty($flash['already'])): ?><strong>Imekwisha rekodiwa:</strong> <?php endif; ?>
    <?= $h($flash['msg'] ?? '') ?>
  </div>
<?php endif; ?>

<?php if ($receipt_text): ?>
  <div class="card">
    <h2><i class="fa-solid fa-receipt"></i> Risiti</h2>
    <pre><?= $h($receipt_text) ?></pre>
  </div>
<?php endif; ?>

<!-- ═══ MADAI ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-file-invoice-dollar"></i> Madai (<?= count($claims) ?>)</h2>
  <?php if (!$claims): ?>
    <div class="note">Hakuna dai lililofunguliwa. Fungua dai chini kabla ya kurekodi risiti.</div>
  <?php else: ?>
  <table>
    <tr><th>Dai</th><th>Reseller</th><th class="num">Dai la awali</th>
        <th class="num">Pesa iliyoingia</th><th class="num">Iliyoachiwa</th>
        <th class="num">Imebaki</th>
        <th>Hali</th><th>Msingi</th><th>Imefunguliwa</th></tr>
    <?php foreach ($claims as $c): ?>
    <tr>
      <td class="mono"><?= $h($c['claim_ref']) ?></td>
      <td><?= $h($c['username']) ?> <span style="color:var(--dim)">#<?= (int)$c['user_id'] ?></span></td>
      <td class="num"><?= $m($c['claim_amount']) ?></td>
      <td class="num"><?= $m($c['paid_amount']) ?>
          <span style="color:var(--dim)">(<?= (int)$c['receipt_count'] ?>)</span></td>
      <td class="num"><?php if (senti($c['waived_amount']) > 0): ?>
            <span style="color:var(--amber)"><?= $m($c['waived_amount']) ?></span>
            <span style="color:var(--dim)">(<?= (int)$c['waiver_count'] ?>)</span>
          <?php else: ?><span style="color:var(--dim)">&mdash;</span><?php endif; ?></td>
      <td class="num"><strong><?= $m($c['outstanding_amount']) ?></strong></td>
      <td><span class="badge <?= $badge[$c['status']] ?? 'b-off' ?>"><?= $h($c['status']) ?></span></td>
      <td><?= $h($c['basis']) ?><?= $c['netting_assumed'] ? ' <span style="color:var(--amber)">· netting</span>' : '' ?></td>
      <td style="color:var(--dim)"><?= $h($c['opened_at']) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<!-- ═══ REKODI RISITI ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-hand-holding-dollar"></i> Rekodi pesa iliyoingia</h2>

  <div class="warnbox">
    <strong>Rejea LAZIMA iwe halisi.</strong> Mfumo haibuni rejea. Kwa
    <span class="mono">snippe</span>, kiasi kinasomwa KUTOKA kwa gateway - huwezi
    kuandika kiasi chochote; ukiandika, kitapuuzwa. Risiti haiwezi kurekodiwa
    ikiwa gateway haisemi malipo ni <span class="mono">success</span>.
  </div>

  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="record_receipt">
    <div class="grid">
      <div>
        <label>Dai (claim_ref)</label>
        <select name="claim_ref" required>
          <option value="">— chagua dai —</option>
          <?php foreach ($claims as $c): if (in_array($c['status'], ['open','part_paid'], true)): ?>
            <option value="<?= $h($c['claim_ref']) ?>">
              <?= $h($c['claim_ref']) ?> · <?= $h($c['username']) ?> ·
              imebaki <?= $m($c['outstanding_amount']) ?>
            </option>
          <?php endif; endforeach; ?>
        </select>
      </div>
      <div>
        <label>Njia</label>
        <select name="method" required>
          <option value="snippe">snippe (inathibitishwa na gateway)</option>
          <option value="bank">bank</option>
          <option value="cash">cash</option>
          <option value="other">other</option>
        </select>
      </div>
      <div>
        <label>Rejea halisi ya malipo</label>
        <input type="text" name="external_reference" required
               placeholder="mfano SN179327362375..." autocomplete="off">
      </div>
      <div>
        <label>Tarehe ya pesa (value date)</label>
        <input type="date" name="value_date">
      </div>
      <div>
        <label>Ada ya gateway inabebwa na</label>
        <select name="fee_borne_by" required>
          <option value="unset">— lazima uchague —</option>
          <option value="reseller">reseller (deni linapungua kwa NET)</option>
          <option value="platform">platform (deni linapungua kwa GROSS)</option>
        </select>
      </div>
    </div>

    <div class="note">
      Nguzo zifuatazo ni kwa <span class="mono">bank/cash/other</span> PEKEE.
      Kwa <span class="mono">snippe</span> zinapuuzwa.
    </div>
    <div class="grid">
      <div><label>Gross (alicholipa)</label><input type="text" name="gross_amount" placeholder="0.00"></div>
      <div><label>Ada</label><input type="text" name="fee_amount" placeholder="0.00"></div>
      <div><label>Net (tulichopokea)</label><input type="text" name="net_amount" placeholder="0.00"></div>
      <div><label>Jina la mlipaji</label><input type="text" name="payer_name"></div>
      <div><label>Simu ya mlipaji</label><input type="text" name="payer_phone"></div>
    </div>

    <label class="chk">
      <input type="checkbox" name="allow_partial" value="1">
      Ruhusu malipo ya SEHEMU (dai linabaki wazi kwa deni lililobaki)
    </label>
    <div class="note">
      Bila kuchagua hii, risiti isiyolipa deni LOTE itakataliwa na kosa
      linaloonyesha pungufu. Hiyo ni kinga - siyo hitilafu.
    </div>

    <button class="btn warn" type="submit">
      <i class="fa-solid fa-floppy-disk"></i> Rekodi risiti
    </button>
  </form>
</div>

<!-- ═══ RISITI ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-receipt"></i> Risiti zilizorekodiwa (<?= count($receipts) ?>)</h2>
  <?php if (!$receipts): ?>
    <div class="note">Hakuna risiti.</div>
  <?php else: ?>
  <table>
    <tr><th>Risiti</th><th>Dai</th><th>Reseller</th><th>Njia</th><th>Rejea</th>
        <th class="num">Gross</th><th class="num">Ada</th><th class="num">Net</th>
        <th class="num">Imetumika</th><th>Gateway</th><th>Aliyerekodi</th><th>Wakati</th></tr>
    <?php foreach ($receipts as $r): ?>
    <tr>
      <td class="mono"><?= $h($r['receipt_ref']) ?></td>
      <td class="mono"><?= $h($r['claim_ref']) ?></td>
      <td><?= $h($r['username']) ?></td>
      <td><?= $h($r['method']) ?></td>
      <td class="mono" title="<?= $h($r['external_reference']) ?>">
        <?= $h(substr((string)$r['external_reference'], 0, 10)) ?>…
      </td>
      <td class="num"><?= $m($r['gross_amount']) ?></td>
      <td class="num"><?= $m($r['fee_amount']) ?></td>
      <td class="num"><?= $m($r['net_amount']) ?></td>
      <td class="num"><strong><?= $m($r['applied_amount']) ?></strong><br>
          <span style="color:var(--dim);font-size:11px"><?= $h($r['fee_borne_by']) ?></span></td>
      <td><?= $r['gateway_verified']
              ? '<span class="badge b-paid">imethibitishwa</span>'
              : '<span class="badge b-off">haijathibitishwa</span>' ?></td>
      <td><?= $h($r['confirmer']) ?></td>
      <td style="color:var(--dim)"><?= $h($r['confirmed_at']) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<!-- ═══ UKAGUZI ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-clipboard-list"></i> Ukaguzi (ongeza-pekee)</h2>
  <div class="note" style="margin-top:0;margin-bottom:10px">
    Jedwali hili haliwezi kubadilishwa wala kufutwa - database yenyewe inakataa
    (<span class="mono">UPDATE</span>/<span class="mono">DELETE</span> → ERROR 1644).
  </div>
  <?php if (!$audit): ?>
    <div class="note">Hakuna tukio.</div>
  <?php else: ?>
  <table>
    <tr><th>#</th><th>Tukio</th><th>Mabadiliko</th><th class="num">Kiasi</th>
        <th>Rejea</th><th>Muigizaji</th><th>Wakati</th></tr>
    <?php foreach ($audit as $e): ?>
    <tr>
      <td style="color:var(--dim)"><?= (int)$e['id'] ?></td>
      <td class="mono"><?= $h($e['action']) ?></td>
      <td><?= $h($e['from_state'] ?: '—') ?> → <strong><?= $h($e['to_state']) ?></strong></td>
      <td class="num"><?= $e['amount'] === null ? '—' : $m($e['amount']) ?></td>
      <td class="mono"><?= $h($e['external_reference'] ? substr((string)$e['external_reference'], 0, 10) . '…' : '—') ?></td>
      <td><?= $h($e['actor'] ?: ('#' . (int)$e['actor_user_id'])) ?>
          <span style="color:var(--dim)">(<?= $h($e['actor_role']) ?>)</span></td>
      <td style="color:var(--dim)"><?= $h($e['created_at']) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<!-- ═══ FUNGUA DAI ═══ -->
<!-- ═══ MSAMAHA (WAIVER) ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-hand-holding-heart"></i> Achia sehemu ya deni (waiver)</h2>

  <div class="note warn-note">
    <strong>HII SIYO PESA.</strong> Msamaha hupunguza DAI pekee. Hauongezi
    salio la reseller, hautengenezi muamala, na haufungui cash-out.
    Rekodi hii ni ya <strong>ongeza-pekee</strong>: ikiwekwa vibaya
    <em>haiwezi kuhaririwa wala kufutwa</em> - itahitaji dai jipya la
    kurekebisha lenye idhini yake.
  </div>

  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="record_waiver">

    <div class="grid">
      <label>Dai
        <select name="claim_ref" required>
          <option value="">-- chagua dai --</option>
          <?php foreach ($claims as $c):
                  if (in_array($c['status'], ['paid','settled','written_off','void'], true)) continue; ?>
          <option value="<?= $h($c['claim_ref']) ?>">
            <?= $h($c['claim_ref']) ?> — <?= $h($c['username']) ?>
            (imebaki <?= $m($c['outstanding_amount']) ?>)
          </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label>Kiasi cha kuachia (TSh)
        <input type="text" name="waived_amount" inputmode="decimal"
               placeholder="5700.00" required>
      </label>

      <label>Wakati idhini ilitolewa
        <input type="datetime-local" name="approved_at" required>
      </label>

      <label>Rejea ya idhini
        <input type="text" name="approval_ref" maxlength="96" required
               placeholder="mf. MGMT-2026-10-30-DHAHABU">
      </label>
    </div>

    <label>Sababu
      <input type="text" name="reason" maxlength="255" required
             placeholder="mf. Ada ya ukusanyaji ya Snippe imeachiwa kwa idhini ya menejimenti">
    </label>

    <div class="note">
      <strong>Rejea ya idhini</strong> na <strong>sababu</strong> hazina
      default. Msamaha bila rejea inayoweza kufuatiliwa (kumbukumbu ya
      kikao, barua, tiketi) ni &ldquo;mtu fulani aliamua&rdquo; - hasa kile
      ambacho ukaguzi hauwezi kukifuatilia. Idhini ile ile haiwezi kutumika
      mara mbili kwenye dai lile lile.
    </div>

    <button class="btn warn" type="submit">
      <i class="fa-solid fa-floppy-disk"></i> Rekodi msamaha
    </button>
  </form>
</div>

<!-- ═══ MISAMAHA ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-hand-holding-heart"></i> Misamaha iliyorekodiwa (<?= count($waivers) ?>)</h2>
  <?php if (!$waivers): ?>
    <div class="note">Hakuna msamaha.</div>
  <?php else: ?>
  <table>
    <tr><th>Msamaha</th><th>Dai</th><th>Reseller</th><th class="num">Kiasi</th>
        <th>Sababu</th><th>Rejea ya idhini</th><th>Aliyeidhinisha</th>
        <th>Iliidhinishwa</th><th>Ilirekodiwa</th></tr>
    <?php foreach ($waivers as $w): ?>
    <tr>
      <td class="mono"><?= $h($w['waiver_ref']) ?></td>
      <td class="mono"><?= $h($w['claim_ref']) ?></td>
      <td><?= $h($w['username']) ?></td>
      <td class="num"><strong style="color:var(--amber)"><?= $m($w['waived_amount']) ?></strong></td>
      <td><?= $h($w['reason']) ?></td>
      <td class="mono"><?= $h($w['approval_ref']) ?></td>
      <td><?= $h($w['approver']) ?></td>
      <td style="color:var(--dim)"><?= $h($w['approved_at']) ?></td>
      <td style="color:var(--dim)"><?= $h($w['recorded_at']) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<div class="card">
  <h2><i class="fa-solid fa-folder-plus"></i> Fungua dai jipya</h2>
  <div class="warnbox">
    <strong>Msingi ni swali la mkataba.</strong> Upungufu wa reseller unaweza
    kuwa namba MBILI tofauti kutegemea ikiwa netting kati ya routers
    inaruhusiwa. Hakuna mkataba ulioandikwa uliopatikana, hivyo chagua
    <span class="mono">basis</span> kwa UAMUZI wa menejimenti na uandike
    sababu kwenye maelezo. Kiasi hiki HAKITABADILIKA baada ya kufungua.
  </div>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="open_claim">
    <div class="grid">
      <div>
        <label>Reseller</label>
        <select name="user_id" required>
          <option value="">— chagua —</option>
          <?php foreach ($resellers as $u): ?>
            <option value="<?= (int)$u['id'] ?>"><?= $h($u['username']) ?> (#<?= (int)$u['id'] ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div><label>Kiasi cha dai (TSh)</label>
           <input type="text" name="claim_amount" required placeholder="211425.00"></div>
      <div>
        <label>Msingi</label>
        <select name="basis" required>
          <option value="netted">netted (routers zimejumlishwa)</option>
          <option value="per_router">per_router (hakuna netting)</option>
        </select>
      </div>
      <div><label>Folda ya ushahidi</label>
           <input type="text" name="evidence_ref"
                  placeholder="/var/www/tech5g/private/dhahabu_claim_..."></div>
    </div>
    <label class="chk">
      <input type="checkbox" name="netting_assumed" value="1">
      Kiasi hiki kinadhania netting kati ya routers INARUHUSIWA
    </label>
    <label>Maelezo / sababu ya uamuzi</label>
    <textarea name="notes" rows="3"
      placeholder="Nani aliamua msingi huu, lini, na kwa sababu gani."></textarea>
    <button class="btn" type="submit"><i class="fa-solid fa-plus"></i> Fungua dai</button>
  </form>
</div>

</div>
</body>
</html>
