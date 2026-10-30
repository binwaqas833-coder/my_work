<?php
/**
 * admin_opening_baselines.php — MSINGI WA KUANZIA (ADMIN PEKEE)
 * ------------------------------------------------------------------
 * ⚠️ HAUTOI PESA, HAUONGEZI SALIO, HAUFUNGUI CASH-OUT.
 *
 * Ukurasa huu unarekodi NAMBA ZA KUMBUKUMBU zinazoonyesha mahali
 * upatanishi ulipoanzia. Kabla ya kuhifadhi, unaonyesha LEDGER HALISI
 * katika wakati uliochaguliwa, ili admin aone kama kiasi anacholeta
 * kinalingana - na kama hakilingani, rekodi inaonyesha hilo WAZI
 * badala ya kuificha.
 *
 * Angalia opening_baseline_helper.php kwa mipaka kamili.
 */

session_start();
include 'login_signup.php';
require_once 'opening_baseline_helper.php';

$timeout = 900;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
    session_unset(); session_destroy();
    header("Location: index.php?msg=Session yako imeisha.");
    exit();
}
$_SESSION['last_activity'] = time();

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$ACTOR = ['id' => (int)$_SESSION['user_id'], 'role' => (string)$_SESSION['role']];
$flash = null;
$preview = null;

if ($conn->query("SHOW TABLES LIKE 'reseller_opening_baselines'")->num_rows === 0) {
    http_response_code(503);
    echo '<!DOCTYPE html><html lang="sw"><meta charset="utf-8"><title>Migration inahitajika</title>'
       . '<body style="font-family:system-ui;max-width:680px;margin:60px auto;padding:0 20px;'
       . 'background:#0d1117;color:#c9d1d9;line-height:1.7">'
       . '<h1 style="font-size:20px">Migration bado haijakimbia</h1>'
       . '<pre style="background:#161b22;padding:14px;border-radius:8px">'
       . 'migrations/2026-10-31_opening_baselines.sql</pre>'
       . '<p style="color:#8b949e;font-size:13px">Hakuna rekodi ya kifedha iliyoguswa. '
       . 'Jedwali hili HALIATHIRI salio la mtu yeyote.</p></body></html>';
    exit;
}

$uid    = (int)($_POST['user_id']   ?? $_GET['user_id']   ?? 0);
$rid    = (int)($_POST['router_id'] ?? $_GET['router_id'] ?? 0);
$basis  = (string)($_POST['basis']  ?? $_GET['basis']  ?? 'verified_net_sales_for_period');
$eff    = (string)($_POST['effective_at'] ?? $_GET['effective_at'] ?? '');
$pstart = (string)($_POST['period_start'] ?? $_GET['period_start'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $flash = ['ok' => false, 'msg' => 'Ombi hili si salama (Invalid CSRF Token).'];
    } elseif (($_POST['action'] ?? '') === 'preview') {
        if ($uid > 0 && $rid > 0 && $eff !== '') {
            $preview = baselineLedgerAt($conn, $uid, $rid, $eff,
                        ($basis === 'verified_net_sales_for_period' && $pstart !== '') ? $pstart : null);
        } else {
            $flash = ['ok' => false, 'msg' => 'Chagua reseller, router na wakati kwanza.'];
        }
    } elseif (($_POST['action'] ?? '') === 'establish') {
        $flash = baselineEstablish($conn, [
            'user_id'        => $uid,
            'router_id'      => $rid,
            'opening_amount' => (string)($_POST['opening_amount'] ?? ''),
            'basis'          => $basis,
            'period_start'   => $pstart,
            'effective_at'   => $eff,
            'effective_tz'   => (string)($_POST['effective_tz'] ?? ''),
            'reason'         => (string)($_POST['reason'] ?? ''),
            'evidence_ref'   => (string)($_POST['evidence_ref'] ?? ''),
            'notes'          => (string)($_POST['notes'] ?? ''),
        ], $ACTOR);
    }
}

$resellers = [];
$q = $conn->query("SELECT u.id, u.username FROM users u
                    JOIN mikrotik_configs m ON m.user_id = u.id
                   WHERE u.role='user' GROUP BY u.id, u.username ORDER BY u.username");
while ($x = $q->fetch_assoc()) $resellers[] = $x;

$routers = [];
if ($uid > 0) {
    $st = $conn->prepare("SELECT router_id, router_label FROM mikrotik_configs WHERE user_id=? ORDER BY router_id");
    $st->bind_param('i', $uid); $st->execute();
    $rs = $st->get_result();
    while ($x = $rs->fetch_assoc()) $routers[] = $x;
    $st->close();
}

$rows = [];
$q = $conn->query("SELECT b.*, u.username, m.router_label, a.username AS actor
                     FROM reseller_opening_baselines b
                     LEFT JOIN users u ON u.id = b.user_id
                     LEFT JOIN mikrotik_configs m ON m.router_id = b.router_id
                     LEFT JOIN users a ON a.id = b.established_by
                    ORDER BY b.id DESC LIMIT 100");
while ($x = $q->fetch_assoc()) $rows[] = $x;

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$m = fn($v) => number_format((float)$v, 2);
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Msingi wa Kuanzia · Tech 5G</title>
<link rel="icon" href="favicon-32.png">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<style>
:root{--bg:#0d1117;--card:#161b22;--line:#30363d;--tx:#e6edf3;--dim:#8b949e;
      --blue:#58a6ff;--green:#3fb950;--amber:#d29922;--red:#f85149}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--tx);
     font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;font-size:15px}
.wrap{max-width:1200px;margin:0 auto;padding:18px}
h1{font-size:20px;margin:0 0 4px}
.sub{color:var(--dim);font-size:13px;margin-bottom:18px}
.card{background:var(--card);border:1px solid var(--line);border-radius:10px;padding:16px;margin-bottom:16px}
.card h2{font-size:15px;margin:0 0 12px;display:flex;align-items:center;gap:8px}
table{width:100%;border-collapse:collapse;font-size:13px}
th,td{padding:8px 10px;text-align:left;border-bottom:1px solid var(--line);vertical-align:top}
th{color:var(--dim);font-weight:600;font-size:11px;text-transform:uppercase;letter-spacing:.4px}
td.num,th.num{text-align:right;font-variant-numeric:tabular-nums}
.badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600}
.b-ok{background:rgba(63,185,80,.15);color:var(--green);border:1px solid rgba(63,185,80,.3)}
.b-no{background:rgba(210,153,34,.15);color:var(--amber);border:1px solid rgba(210,153,34,.3)}
.flash{padding:12px 14px;border-radius:8px;margin-bottom:16px;font-size:14px;line-height:1.5}
.f-ok{background:rgba(63,185,80,.1);border:1px solid rgba(63,185,80,.4);color:#7ee787}
.f-no{background:rgba(248,81,73,.1);border:1px solid rgba(248,81,73,.4);color:#ffa198}
label{display:block;font-size:12px;color:var(--dim);margin:10px 0 4px}
input,select,textarea{width:100%;padding:8px 10px;background:#0d1117;color:var(--tx);
    border:1px solid var(--line);border-radius:6px;font-size:14px;font-family:inherit}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:0 14px}
.btn{margin-top:14px;padding:9px 18px;border:none;border-radius:6px;background:var(--blue);
     color:#04121f;font-weight:700;cursor:pointer;font-size:14px}
.btn.ghost{background:transparent;border:1px solid var(--line);color:var(--blue)}
.note{font-size:12px;color:var(--dim);line-height:1.6;margin-top:10px}
.warn-note{color:var(--amber);background:rgba(210,153,34,.08);
           border:1px solid rgba(210,153,34,.3);border-radius:8px;padding:10px 12px}
.mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
.nav{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px}
.nav a{padding:7px 14px;border:1px solid var(--line);border-radius:6px;
       color:var(--blue);text-decoration:none;font-size:13px}
@media(max-width:700px){.wrap{padding:12px}table{font-size:12px}th,td{padding:6px}}
</style>
</head>
<body>
<div class="wrap">

<h1><i class="fa-solid fa-flag-checkered"></i> Msingi wa Kuanzia</h1>
<div class="sub">Namba za kumbukumbu za upatanishi — <strong>siyo pesa</strong>.</div>

<div class="nav">
  <a href="admin.php"><i class="fa-solid fa-arrow-left"></i> Admin</a>
  <a href="admin_payout_holds.php"><i class="fa-solid fa-hand"></i> Vizuizi vya cash-out</a>
  <a href="admin_recoveries.php"><i class="fa-solid fa-file-invoice-dollar"></i> Madai ya kurejesha</a>
</div>

<?php if ($flash): ?>
  <div class="flash <?= !empty($flash['ok']) ? 'f-ok' : 'f-no' ?>">
    <?= $h($flash['msg'] ?? '') ?>
    <?php if (!empty($flash['code'])): ?><span class="mono" style="opacity:.7"> [<?= $h($flash['code']) ?>]</span><?php endif; ?>
  </div>
<?php endif; ?>

<div class="card">
  <div class="note warn-note">
    <strong>Jedwali hili HALIONEKANI kwenye hesabu ya salio.</strong>
    balance_helper.php, payout_helper.php na cash_out.php HAZIJUI lipo.
    Kuhifadhi msingi <strong>HAKUONGEZI salio</strong>, hakupunguzi deni,
    na hakufungui cash-out. Ni kumbukumbu pekee.
  </div>
</div>

<!-- ═══ ONA LEDGER KWANZA ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-magnifying-glass-chart"></i> 1. Ona ledger halisi kwanza</h2>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="preview">
    <div class="grid">
      <label>Reseller
        <select name="user_id" required onchange="this.form.submit()">
          <option value="">-- chagua --</option>
          <?php foreach ($resellers as $r): ?>
            <option value="<?= (int)$r['id'] ?>" <?= $uid === (int)$r['id'] ? 'selected' : '' ?>>
              <?= $h($r['username']) ?> (#<?= (int)$r['id'] ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Router
        <select name="router_id" required>
          <option value="">-- chagua --</option>
          <?php foreach ($routers as $r): ?>
            <option value="<?= (int)$r['router_id'] ?>" <?= $rid === (int)$r['router_id'] ? 'selected' : '' ?>>
              <?= $h($r['router_label']) ?> (r<?= (int)$r['router_id'] ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Aina (basis)
        <select name="basis">
          <option value="verified_net_sales_for_period" <?= $basis==='verified_net_sales_for_period'?'selected':'' ?>>
            Mauzo ya kipindi (mtiririko)
          </option>
          <option value="available_balance_at" <?= $basis==='available_balance_at'?'selected':'' ?>>
            Salio la wakati mmoja (akiba)
          </option>
        </select>
      </label>
      <label>effective_at (UTC)
        <input type="text" name="effective_at" value="<?= $h($eff) ?>" placeholder="2026-10-29 20:59:59" required>
      </label>
      <label>period_start (UTC) <span style="opacity:.6">— mtiririko pekee</span>
        <input type="text" name="period_start" value="<?= $h($pstart) ?>" placeholder="2026-10-28 21:00:00">
      </label>
    </div>
    <div class="note">
      Saa za Dar es Salaam ni <strong>UTC+3</strong>. Siku ya 29 Okt 2026 (EAT) =
      <span class="mono">2026-10-28 21:00:00</span> hadi <span class="mono">2026-10-29 20:59:59</span> UTC.
    </div>
    <button class="btn ghost" type="submit"><i class="fa-solid fa-eye"></i> Ona ledger</button>
  </form>

  <?php if ($preview !== null): ?>
    <?php if (empty($preview['owned'])): ?>
      <div class="flash f-no" style="margin-top:14px">Router hii si ya reseller aliyechaguliwa.</div>
    <?php else: ?>
    <table style="margin-top:14px">
      <tr><th>Kipengele</th><th class="num">TSh</th></tr>
      <tr><td>Mapato halisi (completed)<span style="color:var(--dim)"> · miamala <?= (int)$preview['txn_count'] ?></span></td>
          <td class="num"><?= $m($preview['net']) ?></td></tr>
      <tr><td>Yenye mashaka (confirmed, haijatatuliwa)</td><td class="num">− <?= $m($preview['disputed']) ?></td></tr>
      <tr><td>Cash-out iliyotoka / inayoshikilia</td><td class="num">− <?= $m($preview['paid_held']) ?></td></tr>
      <tr><td><strong>Nafasi ya router (position)</strong></td>
          <td class="num"><strong><?= $m($preview['position']) ?></strong></td></tr>
    </table>
    <div class="note">
      Kwa <strong>mtiririko</strong> kiasi kinalinganishwa na <em>mapato halisi</em>;
      kwa <strong>akiba</strong> kinalinganishwa na <em>nafasi ya router</em>.
      Kisipolingana, msingi unarekodiwa kama <strong>haujathibitishwa</strong> pamoja na tofauti yake.
    </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<!-- ═══ HIFADHI ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-floppy-disk"></i> 2. Hifadhi msingi</h2>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="establish">
    <input type="hidden" name="user_id" value="<?= (int)$uid ?>">
    <input type="hidden" name="router_id" value="<?= (int)$rid ?>">
    <input type="hidden" name="basis" value="<?= $h($basis) ?>">
    <input type="hidden" name="effective_at" value="<?= $h($eff) ?>">
    <input type="hidden" name="period_start" value="<?= $h($pstart) ?>">
    <div class="grid">
      <label>Kiasi cha msingi (TSh)
        <input type="text" name="opening_amount" inputmode="decimal" placeholder="22425.00" required>
      </label>
      <label>Ukanda wa saa uliotumika
        <input type="text" name="effective_tz" value="Africa/Dar_es_Salaam" required>
      </label>
      <label>Chanzo cha kiasi (evidence_ref)
        <input type="text" name="evidence_ref" maxlength="255" required
               placeholder="mf. 29-Oct read-only query 2026-10-30">
      </label>
    </div>
    <label>Sababu
      <input type="text" name="reason" maxlength="255" required
             placeholder="mf. Msingi wa upatanishi wa router baada ya ukaguzi wa mahesabu">
    </label>
    <label>Maelezo ya ziada (hiari)
      <textarea name="notes" rows="2"></textarea>
    </label>
    <div class="note">
      <strong>Sababu</strong> na <strong>chanzo</strong> hazina default. Msingi mmoja pekee
      kwa (reseller, router, wakati, aina) — kubofya mara mbili hakuzalishi rekodi mbili.
      Rekodi ni <strong>ongeza-pekee</strong>: haiwezi kuhaririwa wala kufutwa.
    </div>
    <button class="btn" type="submit" <?= ($uid>0 && $rid>0 && $eff!=='') ? '' : 'disabled style="opacity:.45;cursor:not-allowed"' ?>>
      <i class="fa-solid fa-floppy-disk"></i> Hifadhi msingi
    </button>
  </form>
</div>

<!-- ═══ MISINGI ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-list"></i> Misingi iliyohifadhiwa (<?= count($rows) ?>)</h2>
  <?php if (!$rows): ?>
    <div class="note">Hakuna msingi uliohifadhiwa.</div>
  <?php else: ?>
  <table>
    <tr><th>Msingi</th><th>Reseller</th><th>Router</th><th>Aina</th>
        <th class="num">Kiasi</th><th class="num">Ledger</th><th class="num">Tofauti</th>
        <th>Hali</th><th>Inahusu</th><th>Nani</th></tr>
    <?php foreach ($rows as $x): ?>
    <tr>
      <td class="mono"><?= $h($x['baseline_ref']) ?></td>
      <td><?= $h($x['username']) ?></td>
      <td><?= $h($x['router_label']) ?> <span style="color:var(--dim)">r<?= (int)$x['router_id'] ?></span></td>
      <td style="font-size:12px"><?= $x['basis']==='verified_net_sales_for_period' ? 'mauzo ya kipindi' : 'salio la wakati mmoja' ?></td>
      <td class="num"><strong><?= $m($x['opening_amount']) ?></strong></td>
      <td class="num"><?= $x['basis']==='verified_net_sales_for_period' ? $m($x['led_net_collected']) : $m($x['led_position']) ?></td>
      <td class="num"><?= (float)$x['variance'] == 0.0 ? '—' : $m($x['variance']) ?></td>
      <td><span class="badge <?= (int)$x['verified']===1 ? 'b-ok' : 'b-no' ?>">
            <?= (int)$x['verified']===1 ? 'imethibitishwa' : 'haijathibitishwa' ?></span></td>
      <td style="color:var(--dim);font-size:12px"><?= $h(substr((string)$x['effective_at'],0,16)) ?><br>
          <span class="mono"><?= $h($x['effective_tz']) ?></span></td>
      <td><?= $h($x['actor']) ?><br><span style="color:var(--dim);font-size:11px"><?= $h($x['created_at']) ?></span></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

</div>
</body>
</html>
