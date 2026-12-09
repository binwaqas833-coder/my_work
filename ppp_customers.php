<?php
/**
 * ppp_customers.php
 * -------------------------------------------------------------
 * Wateja wa PPPoE: kuorodhesha, kuongeza, kusimamisha, kuwasha,
 * na kuona historia ya malipo.
 *
 * DHANA (ona migrations/2026-12-09_pppoe_foundation.sql):
 *   profile = kasi router inayotekeleza   (/ppp/profile)
 *   plan    = kifurushi mteja ananunua    (kibiashara pekee)
 *   mteja   = /ppp/secret kwenye router
 *
 * KUMBUKA MAMBO MATATU:
 *
 * 1. Mteja huandikwa kwenye DATABASE KWANZA, router baadaye. Kama
 *    router ikikataa, mteja HABAKI amepotea - anabaki na
 *    imesawazishwa=0 na kitufe cha "Sawazisha" kinaonekana.
 *
 * 2. Lango la kuandika (pppWriteAllowed) linahitaji backup
 *    iliyofanikiwa. Kama snapshot haitulii, HAKUNA andiko
 *    linalofanyika - hiyo ni kwa makusudi.
 *
 * 3. mysqli iko STRICT: execute() HUTUPA exception, HAIRUDISHI
 *    false. Kila andiko hapa limo kwenye try/catch, vinginevyo
 *    mtumiaji anaona ukurasa MTUPU.
 * -------------------------------------------------------------
 */
session_start();
include 'auth_check.php';
include 'login_signup.php';          // $conn, mt_encrypt(), mt_decrypt()
require_once 'routeros_api.class.php';
require_once 'error_logger.php';
require_once 'mikrotik_helper.php';
require_once 'router_safety.php';
require_once 'ppp_helper.php';
require_once 'ppp_ui.php';

$user_id  = (int) $_SESSION['user_id'];
$is_admin = (($_SESSION['role'] ?? '') === 'admin');
$toast    = null;
$toast_ni = 'ok';                     // ok | kosa | tahadhari

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── Router aliyechagua ──
$routers = getUserRouters($user_id, $conn);
$router_id = (int) ($_SESSION['active_router_id'] ?? 0);
if ($router_id > 0) {
    $ni_yake = false;
    foreach ($routers as $r) if ((int)$r['router_id'] === $router_id) $ni_yake = true;
    if (!$ni_yake) $router_id = 0;
}
if ($router_id === 0 && $routers) $router_id = (int) $routers[0]['router_id'];

/**
 * Hufungua muunganisho wa router MARA MOJA kwa ombi, na huukumbuka.
 * Kurudi null kunamaanisha router haipatikani - siyo kosa la mteja.
 */
function pppApi($conn, int $user_id, int $router_id)
{
    static $cache = [];
    if (array_key_exists($router_id, $cache)) return $cache[$router_id];
    $cache[$router_id] = null;

    $st = $conn->prepare("SELECT mikrotik_ip, api_port, api_user, api_pass
                            FROM mikrotik_configs
                           WHERE router_id = ? AND user_id = ?");
    $st->bind_param('ii', $router_id, $user_id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    if (!$r) return null;

    $API = new RouterosAPI();
    $API->port     = (int) ($r['api_port'] ?: 8728);
    $API->attempts = 1;
    $API->timeout  = 5;
    $API->delay    = 0;
    if (!$API->connect($r['mikrotik_ip'], $r['api_user'], mt_decrypt($r['api_pass']))) {
        return null;
    }
    $cache[$router_id] = $API;
    return $API;
}

// ─────────────────────────────────────────────────────────────
//  POST
// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $toast = 'Kipindi kimeisha. Jaribu tena.';
        $toast_ni = 'kosa';
    } elseif ($router_id === 0) {
        $toast = 'Hakuna router. Ongeza router kwanza.';
        $toast_ni = 'kosa';
    } else {
        $kitendo = $_POST['kitendo'] ?? '';
        try {
            // ── Ongeza mteja ──
            if ($kitendo === 'ongeza') {
                $username = pppChujaUsername($_POST['username'] ?? '');
                $nywila   = trim((string)($_POST['password'] ?? ''));
                $mac      = pppChujaMac($_POST['mac_address'] ?? '');
                $prof_id  = (int) ($_POST['profile_id'] ?? 0);
                $plan_id  = (int) ($_POST['plan_id'] ?? 0);

                if ($username === false) {
                    throw new RuntimeException('Jina la kuingia si sahihi: herufi, namba, . _ - @ pekee.');
                }
                if ($username === null || $nywila === '') {
                    throw new RuntimeException('Jina la kuingia na nywila ni lazima.');
                }
                if ($mac === false) {
                    throw new RuntimeException('MAC address si sahihi. Mfano: AA:BB:CC:DD:EE:FF');
                }
                if ($prof_id <= 0) {
                    throw new RuntimeException('Chagua profile (kasi).');
                }

                // profile ni yake, na ya router hii?
                $st = $conn->prepare("SELECT id FROM ppp_profiles
                                       WHERE id = ? AND user_id = ? AND router_id = ?");
                $st->bind_param('iii', $prof_id, $user_id, $router_id);
                $st->execute();
                if (!$st->get_result()->fetch_assoc()) {
                    throw new RuntimeException('Profile hiyo si yako.');
                }

                $st = $conn->prepare(
                    "INSERT INTO ppp_customers
                        (user_id, router_id, profile_id, plan_id, username, password_enc,
                         jina_kamili, simu, barua_pepe, anwani, static_ip, mac_address,
                         bei_maalum, hali, imesawazishwa)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, 'active', 0)");
                $plan_au_null = $plan_id > 0 ? $plan_id : null;
                $enc   = mt_encrypt($nywila);
                $jina  = trim((string)($_POST['jina_kamili'] ?? '')) ?: null;
                $simu  = trim((string)($_POST['simu'] ?? '')) ?: null;
                $bp    = trim((string)($_POST['barua_pepe'] ?? '')) ?: null;
                $anw   = trim((string)($_POST['anwani'] ?? '')) ?: null;
                $sip   = trim((string)($_POST['static_ip'] ?? '')) ?: null;
                $bei   = ($_POST['bei_maalum'] ?? '') === '' ? null : (float)$_POST['bei_maalum'];
                $st->bind_param('iiiissssssssd', $user_id, $router_id, $prof_id, $plan_au_null,
                    $username, $enc, $jina, $simu, $bp, $anw, $sip, $mac, $bei);
                $st->execute();
                $mteja_id = $conn->insert_id;

                $toast = "Mteja {$username} ameandikwa. ";
                $toast_ni = 'ok';

                // Sasa router - kama ikikataa, mteja HABAKI amepotea
                $API = pppApi($conn, $user_id, $router_id);
                if ($API === null) {
                    $toast .= 'Router haipatikani - bonyeza Sawazisha baadaye.';
                    $toast_ni = 'tahadhari';
                } else {
                    $st = $conn->prepare("SELECT c.*, p.jina AS profile_jina
                                            FROM ppp_customers c
                                            JOIN ppp_profiles p ON p.id = c.profile_id
                                           WHERE c.id = ?");
                    $st->bind_param('i', $mteja_id);
                    $st->execute();
                    $mteja = $st->get_result()->fetch_assoc();

                    $kosa = null;
                    if (pppSyncCustomer($conn, $user_id, $mteja, $nywila, $API, $kosa)) {
                        $toast .= 'Ameandikwa kwenye router pia.';
                    } else {
                        $toast .= 'Router: ' . $kosa;
                        $toast_ni = 'tahadhari';
                    }
                    $API->disconnect();
                }

            // ── Simamisha / washa ──
            } elseif ($kitendo === 'simamisha' || $kitendo === 'washa') {
                $mteja_id = (int) ($_POST['customer_id'] ?? 0);
                $st = $conn->prepare("SELECT c.*, p.jina AS profile_jina
                                        FROM ppp_customers c
                                        JOIN ppp_profiles p ON p.id = c.profile_id
                                       WHERE c.id = ? AND c.user_id = ?");
                $st->bind_param('ii', $mteja_id, $user_id);
                $st->execute();
                $mteja = $st->get_result()->fetch_assoc();
                if (!$mteja) throw new RuntimeException('Mteja hajapatikana.');

                $API = pppApi($conn, $user_id, (int)$mteja['router_id']);
                if ($API === null) throw new RuntimeException('Router haipatikani.');

                $kosa = null;
                $ok = ($kitendo === 'simamisha')
                    ? pppSuspendCustomer($conn, $user_id, $mteja, $API, $kosa)
                    : pppActivateCustomer($conn, $user_id, $mteja, $API, $kosa);
                $API->disconnect();

                if ($ok) {
                    $toast = $kitendo === 'simamisha'
                        ? "{$mteja['username']} amesimamishwa na kipindi chake kimekatwa."
                        : "{$mteja['username']} amewashwa.";
                    $toast_ni = 'ok';
                } else {
                    throw new RuntimeException($kosa ?? 'Haijafanikiwa.');
                }

            // ── Sawazisha tena ──
            } elseif ($kitendo === 'sawazisha') {
                $mteja_id = (int) ($_POST['customer_id'] ?? 0);
                $st = $conn->prepare("SELECT c.*, p.jina AS profile_jina
                                        FROM ppp_customers c
                                        JOIN ppp_profiles p ON p.id = c.profile_id
                                       WHERE c.id = ? AND c.user_id = ?");
                $st->bind_param('ii', $mteja_id, $user_id);
                $st->execute();
                $mteja = $st->get_result()->fetch_assoc();
                if (!$mteja) throw new RuntimeException('Mteja hajapatikana.');

                $API = pppApi($conn, $user_id, (int)$mteja['router_id']);
                if ($API === null) throw new RuntimeException('Router haipatikani.');

                $kosa = null;
                $nywila = mt_decrypt($mteja['password_enc']);
                $ok = pppSyncCustomer($conn, $user_id, $mteja, $nywila, $API, $kosa);
                $API->disconnect();

                if ($ok) { $toast = "{$mteja['username']} amesawazishwa."; $toast_ni = 'ok'; }
                else     { throw new RuntimeException($kosa ?? 'Haijafanikiwa.'); }
            }
        } catch (Throwable $e) {
            // mysqli STRICT hutupa; kadhalika RuntimeException zetu
            $toast_ni = 'kosa';
            if ($e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062) {
                $toast = 'Jina hilo la kuingia limetumika kwenye router hii.';
            } else {
                $toast = $e->getMessage();
            }
            logSystemError($conn, 'ppp_customers', $e->getMessage(), ['user_id' => $user_id, 'router_id' => $router_id, 'kitendo' => $kitendo]);
        }
    }
}

// ─────────────────────────────────────────────────────────────
//  Kusoma kwa ukurasa
// ─────────────────────────────────────────────────────────────
$wateja = $profiles = $plans = [];
$hesabu = ['jumla' => 0, 'active' => 0, 'suspended' => 0, 'imeisha' => 0, 'si_sync' => 0];

if ($router_id > 0) {
    $st = $conn->prepare(
        "SELECT c.*, p.jina AS profile_jina, p.rate_limit,
                pl.jina AS plan_jina, pl.bei AS plan_bei, pl.mzunguko, pl.siku AS plan_siku
           FROM ppp_customers c
           JOIN ppp_profiles p  ON p.id  = c.profile_id
      LEFT JOIN ppp_plans    pl ON pl.id = c.plan_id
          WHERE c.user_id = ? AND c.router_id = ?
       ORDER BY (c.paid_until IS NOT NULL AND c.paid_until < NOW()) DESC,
                c.paid_until ASC, c.username ASC");
    $st->bind_param('ii', $user_id, $router_id);
    $st->execute();
    $wateja = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    foreach ($wateja as $w) {
        $hesabu['jumla']++;
        if ($w['hali'] === 'active')         $hesabu['active']++;
        if ($w['hali'] === 'suspended')      $hesabu['suspended']++;
        if (pppAmeisha($w['paid_until']))    $hesabu['imeisha']++;
        if ((int)$w['imesawazishwa'] === 0)  $hesabu['si_sync']++;
    }

    $st = $conn->prepare("SELECT id, jina, rate_limit FROM ppp_profiles
                           WHERE user_id = ? AND router_id = ? AND imewashwa = 1
                        ORDER BY jina");
    $st->bind_param('ii', $user_id, $router_id);
    $st->execute();
    $profiles = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    $st = $conn->prepare("SELECT pl.id, pl.jina, pl.bei, pl.bei_ya_ofa, pl.mzunguko, pl.siku
                            FROM ppp_plans pl
                            JOIN ppp_profiles p ON p.id = pl.profile_id
                           WHERE pl.user_id = ? AND p.router_id = ? AND pl.imewashwa = 1
                        ORDER BY pl.mpangilio, pl.bei");
    $st->bind_param('ii', $user_id, $router_id);
    $st->execute();
    $plans = $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

?>
<?php pppHead('Wateja wa PPPoE'); ?>
<body>
<div class="wrap">

    <div class="card head">
        <div>
            <h1><i class="fas fa-users-gear"></i>Wateja wa PPPoE</h1>
            <div class="sub">
                <?php if ($router_id > 0): ?>
                    Router:
                    <?php foreach ($routers as $r):
                        if ((int)$r['router_id'] === $router_id): ?>
                        <strong><?= h($r['router_label'] ?? $r['mikrotik_ip']) ?></strong>
                    <?php endif; endforeach; ?>
                <?php else: ?>
                    Hakuna router bado
                <?php endif; ?>
            </div>
        </div>
        <div style="display:flex;gap:8px;">
            <a href="user_dashboard.php" class="btn"><i class="fas fa-arrow-left"></i> Dashboard</a>
            <?php if ($profiles): ?>
            <button class="btn btn-main" id="fungua"><i class="fas fa-plus"></i> Mteja mpya</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($toast): ?>
        <div class="toast t-<?= h($toast_ni) ?>">
            <i class="fas fa-<?= $toast_ni === 'ok' ? 'circle-check'
                : ($toast_ni === 'kosa' ? 'circle-exclamation' : 'triangle-exclamation') ?>"></i>
            <div><?= h($toast) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($router_id === 0): ?>
        <div class="card empty">
            <i class="fas fa-router"></i>
            <strong>Hakuna router</strong>
            PPPoE inahitaji router. Ongeza moja kwanza.
            <div style="margin-top:14px;">
                <a href="my_mikrotiks.php" class="btn btn-main">Ongeza router</a>
            </div>
        </div>
    <?php else: ?>

    <div class="card">
        <div class="stats">
            <div class="stat"><div class="n"><?= $hesabu['jumla'] ?></div><div class="l">Wateja</div></div>
            <div class="stat good"><div class="n"><?= $hesabu['active'] ?></div><div class="l">Hai</div></div>
            <div class="stat warn"><div class="n"><?= $hesabu['suspended'] ?></div><div class="l">Wamesimamishwa</div></div>
            <div class="stat bad"><div class="n"><?= $hesabu['imeisha'] ?></div><div class="l">Muda umeisha</div></div>
            <?php if ($hesabu['si_sync'] > 0): ?>
            <div class="stat warn"><div class="n"><?= $hesabu['si_sync'] ?></div><div class="l">Hawamo routerni</div></div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$profiles): ?>
        <div class="card empty">
            <i class="fas fa-gauge-high"></i>
            <strong>Hakuna profile ya kasi</strong>
            Profile ni kasi ambayo router inatekeleza (mfano 10M/10M). Mteja
            hawezi kuwekwa bila moja. Plan ni bei - hiyo inakuja baada ya profile.
            <div style="margin-top:14px;">
                <a href="ppp_profiles.php" class="btn btn-main">Tengeneza profile</a>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($profiles): ?>
    <form method="POST" class="add card<?= $toast_ni === 'kosa' ? ' open' : '' ?>" id="fomu">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="ongeza">
        <h1 style="font-size:1.05rem;margin-bottom:16px;">
            <i class="fas fa-user-plus"></i>Mteja mpya
        </h1>
        <div class="grid2">
            <div>
                <label>Jina la kuingia *</label>
                <input name="username" required autocomplete="off" placeholder="mfano juma01">
                <div class="hint">Herufi, namba, . _ - @ pekee</div>
            </div>
            <div>
                <label>Nywila *</label>
                <input name="password" required autocomplete="new-password"
                       value="<?= h(bin2hex(random_bytes(4))) ?>">
                <div class="hint">Mteja anaitumia kwenye router yake ya nyumbani</div>
            </div>
            <div>
                <label>Profile (kasi) *</label>
                <select name="profile_id" required>
                    <?php foreach ($profiles as $p): ?>
                        <option value="<?= (int)$p['id'] ?>">
                            <?= h($p['jina']) ?><?= $p['rate_limit'] ? ' — ' . h($p['rate_limit']) : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label>Plan (bei)</label>
                <select name="plan_id">
                    <option value="0">— bila plan —</option>
                    <?php foreach ($plans as $pl): ?>
                        <option value="<?= (int)$pl['id'] ?>">
                            <?= h($pl['jina']) ?> — <?= number_format((float)($pl['bei_ya_ofa'] ?? $pl['bei']), 0) ?>/=
                            <?= h(PPP_MZUNGUKO_SW[$pl['mzunguko']] ?? $pl['mzunguko']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div><label>Jina kamili</label><input name="jina_kamili" placeholder="Juma Hamisi"></div>
            <div><label>Simu</label><input name="simu" placeholder="0712345678"></div>
            <div><label>Barua pepe</label><input name="barua_pepe" type="email"></div>
            <div><label>Mahali</label><input name="anwani" placeholder="Mtaa, nyumba"></div>
            <div>
                <label>IP ya kudumu</label>
                <input name="static_ip" placeholder="hiari">
                <div class="hint">Wacha wazi kutumia pool ya profile</div>
            </div>
            <div>
                <label>MAC address</label>
                <input name="mac_address" placeholder="AA:BB:CC:DD:EE:FF">
                <div class="hint">Humfunga kwenye kifaa kimoja (caller-id)</div>
            </div>
            <div>
                <label>Bei maalum</label>
                <input name="bei_maalum" type="number" step="0.01" min="0" placeholder="hiari">
                <div class="hint">Ikiwekwa, inashinda bei ya plan</div>
            </div>
        </div>
        <div style="display:flex;gap:9px;margin-top:18px;justify-content:flex-end;">
            <button type="button" class="btn" id="funga">Acha</button>
            <button type="submit" class="btn btn-main"><i class="fas fa-check"></i> Hifadhi</button>
        </div>
    </form>
    <?php endif; ?>

    <div class="card">
        <?php if (!$wateja): ?>
            <div class="empty">
                <i class="fas fa-user-slash"></i>
                <strong>Hakuna mteja bado</strong>
                <?= $profiles
                    ? 'Bonyeza "Mteja mpya" juu kuanza.'
                    : 'Tengeneza profile ya kasi kwanza.' ?>
            </div>
        <?php else: ?>
        <div class="scroll">
        <table>
            <thead>
                <tr>
                    <th>Mteja</th>
                    <th class="hide-sm">Kasi</th>
                    <th class="hide-sm">Plan</th>
                    <th>Mwisho wa malipo</th>
                    <th>Hali</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($wateja as $w):
                $imeisha = pppAmeisha($w['paid_until']);
                $siku    = sikuZilizobaki($w['paid_until']);
            ?>
                <tr>
                    <td>
                        <div class="uname mono"><?= h($w['username']) ?></div>
                        <?php if ($w['jina_kamili'] || $w['simu']): ?>
                            <div class="dim">
                                <?= h($w['jina_kamili'] ?? '') ?>
                                <?php if ($w['simu']): ?>
                                    <span class="muted">· <?= h($w['simu']) ?></span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($w['mac_address']): ?>
                            <div class="dim mono muted" style="font-size:.7rem;">
                                <?= h($w['mac_address']) ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="hide-sm mono dim"><?= h($w['rate_limit'] ?: $w['profile_jina']) ?></td>
                    <td class="hide-sm">
                        <?php if ($w['plan_jina']): ?>
                            <div><?= h($w['plan_jina']) ?></div>
                            <div class="dim"><?= h(PPP_MZUNGUKO_SW[$w['mzunguko']] ?? '') ?></div>
                        <?php else: ?>
                            <span class="muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($w['paid_until'] === null): ?>
                            <span class="muted">bila mwisho</span>
                        <?php else: ?>
                            <div class="mono"><?= h(date('d/m/Y', strtotime($w['paid_until']))) ?></div>
                            <div class="dim" style="color:<?= $imeisha ? 'var(--red)'
                                : ($siku !== null && $siku <= 3 ? 'var(--accent3)' : 'inherit') ?>">
                                <?php if ($imeisha): ?>
                                    imeisha siku <?= abs((int)$siku) ?> zilizopita
                                <?php else: ?>
                                    siku <?= (int)$siku ?> zimebaki
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php [$cls, $ic, $lbl] = pppBejiYaHali($w['hali']); ?>
                        <span class="pill <?= $cls ?>"><i class="fas fa-<?= $ic ?>"></i><?= h($lbl) ?></span>
                        <?php if ((int)$w['imesawazishwa'] === 0): ?>
                            <div style="margin-top:5px;">
                                <span class="pill p-sync" title="Yupo kwenye database lakini hajaandikwa kwenye router">
                                    <i class="fas fa-rotate"></i>hamo routerni
                                </span>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="vitendo">
                            <a class="btn btn-sm" href="ppp_customer.php?id=<?= (int)$w['id'] ?>"
                               title="Historia ya malipo"><i class="fas fa-receipt"></i></a>
                            <?php if ((int)$w['imesawazishwa'] === 0): ?>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="kitendo" value="sawazisha">
                                <input type="hidden" name="customer_id" value="<?= (int)$w['id'] ?>">
                                <button class="btn btn-sm" title="Andika kwenye router">
                                    <i class="fas fa-rotate"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                            <form method="POST" style="display:inline;"
                                  onsubmit="return confirm('<?= $w['hali'] === 'active'
                                      ? 'Kumsimamisha kunakata kipindi chake sasa hivi. Endelea?'
                                      : 'Mwashe tena?' ?>');">
                                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="kitendo"
                                       value="<?= $w['hali'] === 'active' ? 'simamisha' : 'washa' ?>">
                                <input type="hidden" name="customer_id" value="<?= (int)$w['id'] ?>">
                                <button class="btn btn-sm <?= $w['hali'] === 'active' ? 'btn-red' : '' ?>"
                                        title="<?= $w['hali'] === 'active' ? 'Simamisha' : 'Washa' ?>">
                                    <i class="fas fa-<?= $w['hali'] === 'active' ? 'pause' : 'play' ?>"></i>
                                </button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <?php endif; ?>
</div>

<script>
(function () {
    var f = document.getElementById('fomu');
    var open = document.getElementById('fungua');
    var shut = document.getElementById('funga');
    if (open && f) open.addEventListener('click', function () {
        f.classList.add('open');
        f.scrollIntoView({ behavior: 'smooth', block: 'center' });
        var u = f.querySelector('[name=username]');
        if (u) u.focus();
    });
    if (shut && f) shut.addEventListener('click', function () { f.classList.remove('open'); });
})();
</script>
</body>
</html>
