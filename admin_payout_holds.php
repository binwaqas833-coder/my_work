<?php
/**
 * admin_payout_holds.php — kuzuia cash-out ya reseller MMOJA (ADMIN PEKEE)
 * ------------------------------------------------------------------
 * Ukurasa huu unaweka na kuachia hold ya cash-out kwa reseller mmoja,
 * bila kugusa biashara yake ya kila siku.
 *
 * ⚠️ HAUZIMI MFUMO. PAYOUTS_ENABLED HAIGUSWI hapa kabisa - kuitafuta
 * kwenye faili hii itarudisha sifuri. Kizuizi ni cha mtu mmoja.
 *
 * ⚠️ HAUZUII KUUZA VOCHA. Kinachozuiwa ni KUTOA PESA pekee: kuomba
 * cash-out na admin kuidhinisha. Wateja wa reseller, malipo yao, na
 * router zake zinaendelea kama kawaida.
 *
 * Angalia payout_hold_helper.php kwa mipaka kamili na sababu.
 */

session_start();
include 'login_signup.php';
require_once 'payout_hold_helper.php';
require_once 'balance_helper.php';

// ── SESSION TIMEOUT (dakika 15) ──
$timeout = 900;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
    session_unset(); session_destroy();
    header("Location: index.php?msg=Session yako imeisha.");
    exit();
}
$_SESSION['last_activity'] = time();

// ── LINDA UKURASA ──
// Safu ya huduma inakagua tena (payoutHoldActorAllowed) - ukurasa siyo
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

// ══════════════════════════════════════════════════════════════════
//  JEDWALI ZINAHITAJIKA
//
//  payoutActiveHold() INAFELI KWA KUFUNGA: jedwali likikosekana,
//  cash-out YOTE inazuiwa. Hiyo ni salama kwa pesa lakini ni mbaya
//  kwa biashara, hivyo ukurasa huu unaeleza wazi badala ya kuonyesha
//  500 au orodha tupu inayopotosha.
// ══════════════════════════════════════════════════════════════════
$missing = [];
foreach (['payout_holds', 'payout_hold_releases', 'payout_hold_events'] as $tb) {
    if ($conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($tb) . "'")->num_rows === 0) {
        $missing[] = $tb;
    }
}
if ($missing) {
    http_response_code(503);
    echo '<!DOCTYPE html><html lang="sw"><meta charset="utf-8">'
       . '<title>Payout holds - migration inahitajika</title>'
       . '<body style="font-family:system-ui;max-width:700px;margin:60px auto;padding:0 20px;'
       . 'background:#0d1117;color:#c9d1d9;line-height:1.7">'
       . '<h1 style="font-size:20px">Migration bado haijakimbia</h1>'
       . '<p>Jedwali hizi hazipo: <code style="color:#d29922">'
       . htmlspecialchars(implode(', ', $missing)) . '</code></p>'
       . '<pre style="background:#161b22;padding:14px;border-radius:8px;overflow:auto">'
       . 'migrations/2026-10-30_payout_holds.sql</pre>'
       . '<p style="color:#f85149;font-size:13px"><strong>MUHIMU:</strong> hadi migration '
       . 'ikimbie, cash-out ya KILA reseller imezuiwa (kizuizi kinafeli kwa kufunga). '
       . 'Hii ni kwa makusudi - angalia payout_hold_helper.php.</p>'
       . '</body></html>';
    exit;
}

// ══════════════════════════════════════════════════════════════════
//  POST
// ══════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $flash = ['ok' => false, 'msg' => 'Ombi hili si salama (Invalid CSRF Token).'];
    } elseif (($_POST['action'] ?? '') === 'place_hold') {
        $flash = payoutHoldPlace($conn, [
            'user_id'           => (int)($_POST['user_id'] ?? 0),
            'scope'             => (string)($_POST['scope'] ?? 'account'),
            'router_id'         => $_POST['router_id'] ?? '',
            'reason'            => (string)($_POST['reason'] ?? ''),
            'authorization_ref' => (string)($_POST['authorization_ref'] ?? ''),
        ], $ACTOR);
    } elseif (($_POST['action'] ?? '') === 'release_hold') {
        $flash = payoutHoldRelease($conn, [
            'hold_ref'          => (string)($_POST['hold_ref'] ?? ''),
            'reason'            => (string)($_POST['reason'] ?? ''),
            'authorization_ref' => (string)($_POST['authorization_ref'] ?? ''),
            'reconciled'        => !empty($_POST['reconciled']),
        ], $ACTOR);
    }
}

// ══════════════════════════════════════════════════════════════════
//  SOMA
// ══════════════════════════════════════════════════════════════════
$holds = [];
$q = $conn->query(
    "SELECT h.*, u.username, p.username placer,
            r.released_at, r.released_by, r.reason release_reason,
            r.authorization_ref release_auth, r.reconciled,
            rb.username releaser
       FROM payout_holds h
       LEFT JOIN payout_hold_releases r ON r.hold_id = h.id
       LEFT JOIN users u  ON u.id  = h.user_id
       LEFT JOIN users p  ON p.id  = h.placed_by
       LEFT JOIN users rb ON rb.id = r.released_by
      ORDER BY (r.id IS NULL) DESC, h.id DESC LIMIT 100"
);
while ($x = $q->fetch_assoc()) $holds[] = $x;

$events = [];
$q = $conn->query(
    "SELECT e.*, u.username actor
       FROM payout_hold_events e
       LEFT JOIN users u ON u.id = e.actor_user_id
      ORDER BY e.id DESC LIMIT 100"
);
while ($x = $q->fetch_assoc()) $events[] = $x;

// Resellers wenye router (wanaoweza kuomba cash-out)
$resellers = [];
$q = $conn->query(
    "SELECT u.id, u.username, COUNT(m.router_id) routers
       FROM users u
       JOIN mikrotik_configs m ON m.user_id = u.id
      WHERE u.role = 'user'
      GROUP BY u.id, u.username
      ORDER BY u.username"
);
while ($x = $q->fetch_assoc()) $resellers[] = $x;

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$m = fn($v) => number_format((float)$v, 2);
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Vizuizi vya Cash-out · Tech 5G</title>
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
.b-held{background:rgba(248,81,73,.15);color:var(--red);border:1px solid rgba(248,81,73,.3)}
.b-rel{background:rgba(63,185,80,.15);color:var(--green);border:1px solid rgba(63,185,80,.3)}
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
.btn.ok{background:var(--green);color:#04210b}
.chk{display:flex;align-items:center;gap:8px;margin-top:12px;font-size:13px;color:var(--tx)}
.chk input{width:auto}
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

<h1><i class="fa-solid fa-hand"></i> Vizuizi vya Cash-out</h1>
<div class="sub">Kuzuia KUTOA PESA kwa reseller mmoja — bila kuzima mfumo, bila kuzuia mauzo.</div>

<div class="nav">
  <a href="admin.php"><i class="fa-solid fa-arrow-left"></i> Admin</a>
  <a href="admin_recoveries.php"><i class="fa-solid fa-file-invoice-dollar"></i> Madai ya kurejesha</a>
</div>

<?php if ($flash): ?>
  <div class="flash <?= !empty($flash['ok']) ? 'f-ok' : 'f-no' ?>">
    <?= $h($flash['msg'] ?? '') ?>
    <?php if (!empty($flash['code'])): ?>
      <span class="mono" style="opacity:.7"> [<?= $h($flash['code']) ?>]</span>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="card">
  <div class="note warn-note">
    <strong>Kizuizi hiki kinazuia KUTOA PESA pekee.</strong> Kinaendelea:
    kuuza vocha, malipo ya wateja, wateja kuingia WiFi, router kuwa online,
    na reseller kuona salio lake. Salio <strong>HALIBADILIKI</strong> —
    linaendelea kuhesabiwa kama kawaida, na litakuwa linapatikana hold
    itakapoachiwa. <strong>PAYOUTS_ENABLED haiguswi</strong>, hivyo
    resellers wengine hawaathiriki.
  </div>
</div>

<!-- ═══ WEKA HOLD ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-lock"></i> Weka hold</h2>
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="place_hold">

    <div class="grid">
      <label>Reseller
        <select name="user_id" required>
          <option value="">-- chagua --</option>
          <?php foreach ($resellers as $r): ?>
          <option value="<?= (int)$r['id'] ?>">
            <?= $h($r['username']) ?> (#<?= (int)$r['id'] ?>, routers <?= (int)$r['routers'] ?>)
          </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label>Upeo (scope)
        <select name="scope" required>
          <option value="account">account — cash-out yote ya mtumiaji</option>
          <option value="router">router — router moja pekee</option>
        </select>
      </label>

      <label>Router ID <span style="opacity:.6">(kwa scope=router pekee)</span>
        <input type="number" name="router_id" min="1" placeholder="mf. 7">
      </label>

      <label>Rejea ya idhini
        <input type="text" name="authorization_ref" maxlength="96" required
               placeholder="mf. MGMT-2026-10-30-HOLD-DHAHABU">
      </label>
    </div>

    <label>Sababu
      <input type="text" name="reason" maxlength="255" required
             placeholder="mf. Upatanishi wa mahesabu unaendelea; haki ya pesa haijathibitishwa">
    </label>

    <div class="note">
      <strong>Sababu</strong> na <strong>rejea ya idhini</strong> hazina default.
      Idhini ile ile haiwezi kuzalisha holds mbili (database inakataa), hivyo
      kubofya mara mbili hakuna madhara.
    </div>

    <button class="btn warn" type="submit"><i class="fa-solid fa-lock"></i> Weka hold</button>
  </form>
</div>

<!-- ═══ ACHIA HOLD ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-lock-open"></i> Achia hold</h2>

  <div class="note warn-note">
    Kuachia ni <strong>rekodi mpya</strong>, siyo kufuta hold ya zamani —
    historia inabaki. Inahitaji <strong>idhini mpya</strong> (tofauti na ile
    ya kuweka) na uthibitisho kwamba <strong>upatanishi ulikamilika</strong>.
    Bila hilo, kuachia kungeondoa sababu iliyoweka hold.
  </div>

  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= $h($_SESSION['csrf_token']) ?>">
    <input type="hidden" name="action" value="release_hold">

    <div class="grid">
      <label>Hold
        <select name="hold_ref" required>
          <option value="">-- chagua hold inayofanya kazi --</option>
          <?php foreach ($holds as $x): if ($x['released_at'] !== null) continue; ?>
          <option value="<?= $h($x['hold_ref']) ?>">
            <?= $h($x['hold_ref']) ?> — <?= $h($x['username']) ?>
            (<?= $h($x['scope']) ?><?= $x['router_id'] !== null ? ' r' . (int)$x['router_id'] : '' ?>)
          </option>
          <?php endforeach; ?>
        </select>
      </label>

      <label>Rejea ya idhini ya KUACHIA
        <input type="text" name="authorization_ref" maxlength="96" required
               placeholder="mf. MGMT-2026-11-05-RELEASE-DHAHABU">
      </label>
    </div>

    <label>Sababu ya kuachia
      <input type="text" name="reason" maxlength="255" required
             placeholder="mf. Upatanishi wa routers 5-8 umekamilika na kuidhinishwa">
    </label>

    <div class="chk">
      <input type="checkbox" name="reconciled" id="rec" value="1">
      <label for="rec" style="margin:0;color:var(--tx)">
        Nathibitisha kwamba <strong>upatanishi wa mahesabu umekamilika</strong>
        na haki ya pesa imethibitishwa
      </label>
    </div>

    <button class="btn ok" type="submit"><i class="fa-solid fa-lock-open"></i> Achia hold</button>
  </form>
</div>

<!-- ═══ HOLDS ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-list"></i> Vizuizi (<?= count($holds) ?>)</h2>
  <?php if (!$holds): ?>
    <div class="note">Hakuna kizuizi kilichowekwa.</div>
  <?php else: ?>
  <table>
    <tr><th>Hold</th><th>Reseller</th><th>Upeo</th><th>Sababu</th>
        <th>Idhini</th><th>Aliyeweka</th><th>Hali</th><th>Kuachiwa</th></tr>
    <?php foreach ($holds as $x): $live = $x['released_at'] === null; ?>
    <tr>
      <td class="mono"><?= $h($x['hold_ref']) ?></td>
      <td><?= $h($x['username']) ?> <span style="color:var(--dim)">#<?= (int)$x['user_id'] ?></span></td>
      <td><?= $h($x['scope']) ?><?= $x['router_id'] !== null
            ? ' <span class="mono">r' . (int)$x['router_id'] . '</span>' : '' ?></td>
      <td><?= $h($x['reason']) ?></td>
      <td class="mono"><?= $h($x['authorization_ref']) ?></td>
      <td><?= $h($x['placer']) ?><br>
          <span style="color:var(--dim);font-size:11px"><?= $h($x['placed_at']) ?></span></td>
      <td><span class="badge <?= $live ? 'b-held' : 'b-rel' ?>">
            <?= $live ? 'INAZUIA' : 'imeachiwa' ?></span></td>
      <td>
        <?php if ($live): ?><span style="color:var(--dim)">&mdash;</span>
        <?php else: ?>
          <?= $h($x['releaser']) ?><br>
          <span style="color:var(--dim);font-size:11px"><?= $h($x['released_at']) ?></span><br>
          <span class="mono" style="font-size:11px"><?= $h($x['release_auth']) ?></span><br>
          <span style="color:var(--dim);font-size:11px"><?= $h($x['release_reason']) ?></span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

<!-- ═══ MATUKIO ═══ -->
<div class="card">
  <h2><i class="fa-solid fa-clipboard-list"></i> Matukio (ongeza-pekee)</h2>
  <div class="note" style="margin-top:0;margin-bottom:10px">
    Pamoja na kuweka/kuachia, hapa kunarekodiwa <strong>kila jaribio
    lililozuiwa</strong> — ushahidi kwamba kizuizi kinafanya kazi.
  </div>
  <?php if (!$events): ?>
    <div class="note">Hakuna tukio.</div>
  <?php else: ?>
  <table>
    <tr><th>#</th><th>Kitendo</th><th>Reseller</th><th>Router</th>
        <th class="num">Kiasi</th><th>Mtendaji</th><th>Sababu</th><th>Wakati</th></tr>
    <?php foreach ($events as $e): ?>
    <tr>
      <td class="mono"><?= (int)$e['id'] ?></td>
      <td class="mono"><?= $h($e['action']) ?></td>
      <td><span style="color:var(--dim)">#<?= (int)$e['user_id'] ?></span></td>
      <td class="mono"><?= $e['router_id'] !== null ? 'r' . (int)$e['router_id'] : '—' ?></td>
      <td class="num"><?= $e['amount'] !== null ? $m($e['amount']) : '—' ?></td>
      <td><?= $h($e['actor'] ?? ('#' . (int)$e['actor_user_id'])) ?>
          <span style="color:var(--dim);font-size:11px"><?= $h($e['actor_role']) ?></span></td>
      <td style="font-size:12px"><?= $h($e['reason']) ?></td>
      <td style="color:var(--dim)"><?= $h($e['created_at']) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php endif; ?>
</div>

</div>
</body>
</html>
