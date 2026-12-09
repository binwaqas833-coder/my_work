<?php
/**
 * ppp_profiles.php
 * -------------------------------------------------------------
 * Vifurushi vya PPPoE. Ukurasa mmoja, vitu VIWILI, kwa makusudi:
 *
 *   PROFILE = kasi ambayo ROUTER inatekeleza (/ppp/profile).
 *             rate-limit, pool, DNS. Router inaijua hii.
 *
 *   PLAN    = kifurushi ambacho MTEJA ananunua. Bei, mzunguko,
 *             kikomo cha data. Router HAIKIJUI kabisa.
 *
 * KWA NINI vimetenganishwa: plan NYINGI zinatumia profile MOJA.
 * Kasi ya 10M inaweza kuuzwa kwa mwezi, robo mwaka na mwaka kwa
 * bei tofauti - profile moja, plan tatu. Vikichanganywa,
 * kubadilisha BEI kungebadilisha KASI ya kila mteja.
 *
 * Profile pekee huandikwa kwenye router. Plan ni DB tu, kwa hiyo
 * kuongeza plan HAKUHITAJI router kuwa hai.
 * -------------------------------------------------------------
 */
session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'routeros_api.class.php';
require_once 'error_logger.php';
require_once 'mikrotik_helper.php';
require_once 'router_safety.php';
require_once 'ppp_helper.php';
require_once 'ppp_ui.php';

$user_id  = (int) $_SESSION['user_id'];
$toast    = null;
$toast_ni = 'ok';
$kitendo  = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$routers   = getUserRouters($user_id, $conn);
$router_id = (int) ($_SESSION['active_router_id'] ?? 0);
if ($router_id > 0) {
    $ni_yake = false;
    foreach ($routers as $r) if ((int)$r['router_id'] === $router_id) $ni_yake = true;
    if (!$ni_yake) $router_id = 0;
}
if ($router_id === 0 && $routers) $router_id = (int) $routers[0]['router_id'];

function pppApi2($conn, int $user_id, int $router_id)
{
    $st = $conn->prepare("SELECT mikrotik_ip, api_port, api_user, api_pass
                            FROM mikrotik_configs WHERE router_id = ? AND user_id = ?");
    $st->bind_param('ii', $router_id, $user_id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    if (!$r) return null;
    $API = new RouterosAPI();
    $API->port = (int)($r['api_port'] ?: 8728);
    $API->attempts = 1; $API->timeout = 5; $API->delay = 0;
    return $API->connect($r['mikrotik_ip'], $r['api_user'], mt_decrypt($r['api_pass'])) ? $API : null;
}

// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $toast = 'Kipindi kimeisha. Jaribu tena.';
        $toast_ni = 'kosa';
    } elseif ($router_id === 0) {
        $toast = 'Hakuna router.';
        $toast_ni = 'kosa';
    } else {
        $kitendo = $_POST['kitendo'] ?? '';
        try {
            // ── Profile mpya ──
            if ($kitendo === 'profile') {
                $jina = trim((string)($_POST['jina'] ?? ''));
                $rate = pppChujaRateLimit($_POST['rate_limit'] ?? '');

                if ($jina === '' || !preg_match('/^[A-Za-z0-9._\-]{1,100}$/', $jina)) {
                    throw new RuntimeException(
                        'Jina la profile: herufi, namba, . _ - pekee (hili linaingia routerni).');
                }
                if ($rate === false) {
                    throw new RuntimeException(
                        'Rate-limit si sahihi. Mfano: 5M/10M (upload/download).');
                }

                $st = $conn->prepare(
                    "INSERT INTO ppp_profiles
                        (user_id, router_id, jina, rate_limit, local_address,
                         remote_address, dns_server, address_pool, bei_ya_mwezi, imesawazishwa)
                     VALUES (?,?,?,?,?,?,?,?,?,0)");
                $la   = trim((string)($_POST['local_address'] ?? '')) ?: null;
                $ra   = trim((string)($_POST['remote_address'] ?? '')) ?: null;
                $dns  = trim((string)($_POST['dns_server'] ?? '')) ?: null;
                $pool = trim((string)($_POST['address_pool'] ?? '')) ?: null;
                $bei  = (float)($_POST['bei_ya_mwezi'] ?? 0);
                $st->bind_param('iissssssd', $user_id, $router_id, $jina, $rate,
                                $la, $ra, $dns, $pool, $bei);
                $st->execute();
                $pid = $conn->insert_id;

                $toast = "Profile {$jina} imeandikwa. ";
                $API = pppApi2($conn, $user_id, $router_id);
                if ($API === null) {
                    $toast .= 'Router haipatikani - bonyeza Sawazisha baadaye.';
                    $toast_ni = 'tahadhari';
                } else {
                    $st = $conn->prepare("SELECT * FROM ppp_profiles WHERE id = ?");
                    $st->bind_param('i', $pid);
                    $st->execute();
                    $prof = $st->get_result()->fetch_assoc();
                    $kosa = null;
                    if (pppSyncProfile($conn, $user_id, $prof, $API, $kosa)) {
                        $toast .= 'Imeandikwa routerni pia.';
                    } else {
                        $toast .= 'Router: ' . $kosa;
                        $toast_ni = 'tahadhari';
                    }
                    $API->disconnect();
                }

            // ── Sawazisha profile ──
            } elseif ($kitendo === 'sync_profile') {
                $pid = (int)($_POST['profile_id'] ?? 0);
                $st = $conn->prepare("SELECT * FROM ppp_profiles WHERE id = ? AND user_id = ?");
                $st->bind_param('ii', $pid, $user_id);
                $st->execute();
                $prof = $st->get_result()->fetch_assoc();
                if (!$prof) throw new RuntimeException('Profile haipatikani.');

                $API = pppApi2($conn, $user_id, (int)$prof['router_id']);
                if ($API === null) throw new RuntimeException('Router haipatikani.');
                $kosa = null;
                $ok = pppSyncProfile($conn, $user_id, $prof, $API, $kosa);
                $API->disconnect();
                if (!$ok) throw new RuntimeException($kosa ?? 'Haijafanikiwa.');
                $toast = "Profile {$prof['jina']} imesawazishwa.";

            // ── Plan mpya (DB pekee - router haihusiki) ──
            } elseif ($kitendo === 'plan') {
                $jina = trim((string)($_POST['jina'] ?? ''));
                $pid  = (int)($_POST['profile_id'] ?? 0);
                $bei  = (float)($_POST['bei'] ?? 0);
                $mz   = (string)($_POST['mzunguko'] ?? 'monthly');
                $ofa  = ($_POST['bei_ya_ofa'] ?? '') === '' ? null : (float)$_POST['bei_ya_ofa'];

                if ($jina === '')  throw new RuntimeException('Jina la plan ni lazima.');
                if ($pid <= 0)     throw new RuntimeException('Chagua profile.');
                if ($bei <= 0)     throw new RuntimeException('Bei lazima izidi sifuri.');
                if (!isset(PPP_MZUNGUKO_SW[$mz])) throw new RuntimeException('Mzunguko si sahihi.');
                if ($ofa !== null && $ofa >= $bei) {
                    throw new RuntimeException('Bei ya ofa lazima iwe CHINI ya bei ya kawaida.');
                }

                $st = $conn->prepare("SELECT id FROM ppp_profiles
                                       WHERE id = ? AND user_id = ? AND router_id = ?");
                $st->bind_param('iii', $pid, $user_id, $router_id);
                $st->execute();
                if (!$st->get_result()->fetch_assoc()) {
                    throw new RuntimeException('Profile hiyo si yako.');
                }

                // 'custom' pekee huruhusu siku huru; nyingine zimefungwa
                $siku = ($mz === 'custom')
                    ? max(1, (int)($_POST['siku'] ?? 30))
                    : pppSikuZaMzunguko($mz);

                $st = $conn->prepare(
                    "INSERT INTO ppp_plans
                        (user_id, profile_id, jina, maelezo, bei, bei_ya_ofa, lebo_ya_ofa,
                         mzunguko, siku, kikomo_gb, kasi_download, kasi_upload, ni_maarufu)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $mae  = trim((string)($_POST['maelezo'] ?? '')) ?: null;
                $lebo = trim((string)($_POST['lebo_ya_ofa'] ?? '')) ?: null;
                $gb   = ($_POST['kikomo_gb'] ?? '') === '' ? null : (float)$_POST['kikomo_gb'];
                $kd   = trim((string)($_POST['kasi_download'] ?? '')) ?: null;
                $ku   = trim((string)($_POST['kasi_upload'] ?? '')) ?: null;
                $maar = isset($_POST['ni_maarufu']) ? 1 : 0;
                $st->bind_param('iissddssidssi', $user_id, $pid, $jina, $mae, $bei, $ofa,
                                $lebo, $mz, $siku, $gb, $kd, $ku, $maar);
                $st->execute();
                $toast = "Plan {$jina} imeandikwa (siku {$siku}).";

            // ── Zima / washa plan ──
            } elseif ($kitendo === 'plan_toggle') {
                $pid = (int)($_POST['plan_id'] ?? 0);
                $st = $conn->prepare("UPDATE ppp_plans SET imewashwa = 1 - imewashwa
                                       WHERE id = ? AND user_id = ?");
                $st->bind_param('ii', $pid, $user_id);
                $st->execute();
                $toast = 'Plan imebadilishwa.';
            }
        } catch (Throwable $e) {
            $toast_ni = 'kosa';
            $toast = ($e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062)
                ? 'Jina hilo limetumika kwenye router hii.'
                : $e->getMessage();
            logSystemError($conn, 'ppp_profiles', $e->getMessage(),
                ['user_id' => $user_id, 'router_id' => $router_id, 'kitendo' => $kitendo]);
        }
    }
}

// ─────────────────────────────────────────────────────────────
$profiles = $plans = [];
if ($router_id > 0) {
    $st = $conn->prepare(
        "SELECT p.*, (SELECT COUNT(*) FROM ppp_customers c WHERE c.profile_id = p.id) AS wateja,
                     (SELECT COUNT(*) FROM ppp_plans pl WHERE pl.profile_id = p.id) AS idadi_plans
           FROM ppp_profiles p
          WHERE p.user_id = ? AND p.router_id = ?
       ORDER BY p.jina");
    $st->bind_param('ii', $user_id, $router_id);
    $st->execute();
    $profiles = $st->get_result()->fetch_all(MYSQLI_ASSOC);

    $st = $conn->prepare(
        "SELECT pl.*, p.jina AS profile_jina, p.rate_limit,
                (SELECT COUNT(*) FROM ppp_customers c WHERE c.plan_id = pl.id) AS wateja
           FROM ppp_plans pl
           JOIN ppp_profiles p ON p.id = pl.profile_id
          WHERE pl.user_id = ? AND p.router_id = ?
       ORDER BY pl.mpangilio, pl.bei");
    $st->bind_param('ii', $user_id, $router_id);
    $st->execute();
    $plans = $st->get_result()->fetch_all(MYSQLI_ASSOC);
}
?>
<?php pppHead('Vifurushi vya PPPoE'); ?>
<body>
<div class="wrap">

    <div class="card head">
        <div>
            <h1><i class="fas fa-layer-group"></i>Vifurushi vya PPPoE</h1>
            <div class="sub">
                <?php if ($router_id > 0):
                    foreach ($routers as $r): if ((int)$r['router_id'] === $router_id): ?>
                    Router: <strong><?= h($r['router_label'] ?? $r['mikrotik_ip']) ?></strong>
                <?php endif; endforeach; else: ?>
                    Hakuna router bado
                <?php endif; ?>
            </div>
        </div>
        <div style="display:flex;gap:8px;">
            <a href="ppp_customers.php" class="btn"><i class="fas fa-users"></i> Wateja</a>
            <a href="user_dashboard.php" class="btn"><i class="fas fa-arrow-left"></i> Dashboard</a>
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
            Ongeza router kwanza.
            <div style="margin-top:14px;">
                <a href="my_mikrotiks.php" class="btn btn-main">Ongeza router</a>
            </div>
        </div>
    <?php else: ?>

    <!-- ══ PROFILE ══ -->
    <div class="card">
        <div class="head" style="margin-bottom:16px;">
            <div>
                <h1 style="font-size:1.05rem;"><i class="fas fa-gauge-high"></i>Profile (kasi)</h1>
                <div class="sub">Hiki ndicho router inachotekeleza. Hubadilisha kasi ya kila mteja aliyemo.</div>
            </div>
            <button class="btn btn-main btn-sm" data-fungua="f-profile">
                <i class="fas fa-plus"></i> Profile mpya
            </button>
        </div>

        <?php if (!$profiles): ?>
            <div class="empty" style="padding:24px;">
                <i class="fas fa-gauge-high"></i>
                <strong>Hakuna profile</strong>
                Anza na moja - mfano <span class="mono">10M</span> yenye rate-limit
                <span class="mono">10M/10M</span>.
            </div>
        <?php else: ?>
        <div class="scroll">
        <table>
            <thead><tr>
                <th>Jina</th><th>Rate-limit</th><th class="hide-sm">Pool</th>
                <th>Wateja</th><th>Routerni</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($profiles as $p): ?>
                <tr>
                    <td><span class="uname mono"><?= h($p['jina']) ?></span>
                        <?php if ((int)$p['idadi_plans'] > 0): ?>
                            <div class="dim">plan <?= (int)$p['idadi_plans'] ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="mono"><?= h($p['rate_limit'] ?: '—') ?></td>
                    <td class="hide-sm dim"><?= h($p['address_pool'] ?: '—') ?></td>
                    <td class="mono"><?= (int)$p['wateja'] ?></td>
                    <td>
                        <?php if ((int)$p['imesawazishwa'] === 1): ?>
                            <span class="pill p-active"><i class="fas fa-circle-check"></i>ndiyo</span>
                        <?php else: ?>
                            <span class="pill p-sync"><i class="fas fa-rotate"></i>hapana</span>
                        <?php endif; ?>
                    </td>
                    <td><div class="vitendo">
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="kitendo" value="sync_profile">
                            <input type="hidden" name="profile_id" value="<?= (int)$p['id'] ?>">
                            <button class="btn btn-sm" title="Andika kwenye router">
                                <i class="fas fa-rotate"></i>
                            </button>
                        </form>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <form method="POST" class="add card<?= ($toast_ni === 'kosa' && $kitendo === 'profile') ? ' open' : '' ?>"
          id="f-profile">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="profile">
        <h1 style="font-size:1.05rem;margin-bottom:6px;"><i class="fas fa-plus"></i>Profile mpya</h1>
        <div class="sub" style="margin-bottom:16px;">
            Jina hili linaingia kwenye router kama lilivyo, kwa hiyo liwe rahisi:
            <span class="mono">10M</span>, <span class="mono">20M</span>.
        </div>
        <div class="grid2">
            <div>
                <label>Jina *</label>
                <input name="jina" required placeholder="10M">
                <div class="hint">Herufi, namba, . _ - pekee</div>
            </div>
            <div>
                <label>Rate-limit</label>
                <input name="rate_limit" placeholder="10M/10M">
                <div class="hint">upload/download</div>
            </div>
            <div>
                <label>Address pool</label>
                <input name="address_pool" placeholder="jina la pool">
                <div class="hint">Pool ipo tayari routerni</div>
            </div>
            <div><label>Local address</label><input name="local_address" placeholder="10.10.0.1"></div>
            <div><label>Remote address</label><input name="remote_address" placeholder="pool au IP"></div>
            <div><label>DNS</label><input name="dns_server" placeholder="8.8.8.8,1.1.1.1"></div>
            <div>
                <label>Bei ya mwezi (kumbukumbu)</label>
                <input name="bei_ya_mwezi" type="number" step="0.01" min="0" value="0">
                <div class="hint">Bei halisi inatoka kwa plan</div>
            </div>
        </div>
        <div style="display:flex;gap:9px;margin-top:18px;justify-content:flex-end;">
            <button type="button" class="btn" data-funga="f-profile">Acha</button>
            <button type="submit" class="btn btn-main"><i class="fas fa-check"></i> Hifadhi</button>
        </div>
    </form>

    <!-- ══ PLAN ══ -->
    <div class="card">
        <div class="head" style="margin-bottom:16px;">
            <div>
                <h1 style="font-size:1.05rem;"><i class="fas fa-tags"></i>Plan (bei)</h1>
                <div class="sub">Hiki ni cha kibiashara pekee. Router haikijui - kubadilisha bei hakubadilishi kasi.</div>
            </div>
            <?php if ($profiles): ?>
            <button class="btn btn-main btn-sm" data-fungua="f-plan">
                <i class="fas fa-plus"></i> Plan mpya
            </button>
            <?php endif; ?>
        </div>

        <?php if (!$profiles): ?>
            <div class="empty" style="padding:24px;">
                <i class="fas fa-arrow-up"></i>
                <strong>Profile kwanza</strong>
                Plan lazima iambatane na profile - tengeneza profile juu kwanza.
            </div>
        <?php elseif (!$plans): ?>
            <div class="empty" style="padding:24px;">
                <i class="fas fa-tags"></i>
                <strong>Hakuna plan</strong>
                Plan ndiyo mteja ananunua: bei na muda.
            </div>
        <?php else: ?>
        <div class="scroll">
        <table>
            <thead><tr>
                <th>Plan</th><th>Kasi</th><th>Bei</th><th>Muda</th>
                <th class="hide-sm">Kikomo</th><th>Wateja</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($plans as $pl):
                $ofa = $pl['bei_ya_ofa'] !== null;
            ?>
                <tr style="<?= (int)$pl['imewashwa'] === 0 ? 'opacity:.45;' : '' ?>">
                    <td>
                        <span class="uname"><?= h($pl['jina']) ?></span>
                        <?php if ((int)$pl['ni_maarufu'] === 1): ?>
                            <span class="pill p-active" style="margin-left:6px;">
                                <i class="fas fa-star"></i>maarufu</span>
                        <?php endif; ?>
                        <?php if ($pl['maelezo']): ?>
                            <div class="dim"><?= h($pl['maelezo']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="mono dim"><?= h($pl['rate_limit'] ?: $pl['profile_jina']) ?></td>
                    <td>
                        <?php if ($ofa): ?>
                            <span class="mono" style="color:var(--accent);">
                                <?= number_format((float)$pl['bei_ya_ofa'], 0) ?>/=</span>
                            <div class="dim mono" style="text-decoration:line-through;">
                                <?= number_format((float)$pl['bei'], 0) ?>/=</div>
                            <?php if ($pl['lebo_ya_ofa']): ?>
                                <div class="dim" style="color:var(--accent3);">
                                    <?= h($pl['lebo_ya_ofa']) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="mono"><?= number_format((float)$pl['bei'], 0) ?>/=</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div><?= h(PPP_MZUNGUKO_SW[$pl['mzunguko']] ?? $pl['mzunguko']) ?></div>
                        <div class="dim mono">siku <?= (int)$pl['siku'] ?></div>
                    </td>
                    <td class="hide-sm mono dim">
                        <?= $pl['kikomo_gb'] === null
                            ? 'bila kikomo'
                            : (rtrim(rtrim(number_format((float)$pl['kikomo_gb'], 2), '0'), '.') . ' GB') ?>
                    </td>
                    <td class="mono"><?= (int)$pl['wateja'] ?></td>
                    <td><div class="vitendo">
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                            <input type="hidden" name="kitendo" value="plan_toggle">
                            <input type="hidden" name="plan_id" value="<?= (int)$pl['id'] ?>">
                            <button class="btn btn-sm <?= (int)$pl['imewashwa'] === 1 ? 'btn-red' : '' ?>"
                                    title="<?= (int)$pl['imewashwa'] === 1 ? 'Zima' : 'Washa' ?>">
                                <i class="fas fa-<?= (int)$pl['imewashwa'] === 1 ? 'eye-slash' : 'eye' ?>"></i>
                            </button>
                        </form>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($profiles): ?>
    <form method="POST" class="add card<?= ($toast_ni === 'kosa' && $kitendo === 'plan') ? ' open' : '' ?>"
          id="f-plan">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="plan">
        <h1 style="font-size:1.05rem;margin-bottom:16px;"><i class="fas fa-plus"></i>Plan mpya</h1>
        <div class="grid2">
            <div><label>Jina *</label><input name="jina" required placeholder="10 Mbps - Mwezi"></div>
            <div>
                <label>Profile *</label>
                <select name="profile_id" required>
                    <?php foreach ($profiles as $p): ?>
                        <option value="<?= (int)$p['id'] ?>">
                            <?= h($p['jina']) ?><?= $p['rate_limit'] ? ' — ' . h($p['rate_limit']) : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">Kasi ambayo router itatekeleza</div>
            </div>
            <div><label>Bei *</label><input name="bei" type="number" step="0.01" min="1" required placeholder="30000"></div>
            <div>
                <label>Bei ya ofa</label>
                <input name="bei_ya_ofa" type="number" step="0.01" min="0" placeholder="hiari">
                <div class="hint">Lazima iwe chini ya bei ya kawaida</div>
            </div>
            <div><label>Lebo ya ofa</label><input name="lebo_ya_ofa" placeholder="Punguzo la Desemba"></div>
            <div>
                <label>Mzunguko *</label>
                <select name="mzunguko" id="mz" required>
                    <?php foreach (PPP_MZUNGUKO_SW as $k => $v): ?>
                        <option value="<?= h($k) ?>"<?= $k === 'monthly' ? ' selected' : '' ?>>
                            <?= h($v) ?><?= $k === 'custom' ? '' : ' (siku ' . pppSikuZaMzunguko($k) . ')' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div id="siku-box" style="display:none;">
                <label>Siku *</label>
                <input name="siku" type="number" min="1" max="3650" value="30">
                <div class="hint">"Maalum" pekee ndiyo huru</div>
            </div>
            <div>
                <label>Kikomo cha data (GB)</label>
                <input name="kikomo_gb" type="number" step="0.01" min="0" placeholder="bila kikomo">
            </div>
            <div><label>Kasi ya download (maandishi)</label><input name="kasi_download" placeholder="10 Mbps"></div>
            <div><label>Kasi ya upload (maandishi)</label><input name="kasi_upload" placeholder="10 Mbps"></div>
            <div style="grid-column:1/-1;">
                <label>Maelezo</label>
                <textarea name="maelezo" rows="2" placeholder="Kinachoonekana kwa mteja"></textarea>
            </div>
            <div style="display:flex;align-items:center;gap:9px;">
                <input type="checkbox" name="ni_maarufu" id="maarufu" style="width:auto;">
                <label for="maarufu" style="margin:0;cursor:pointer;">Weka alama "maarufu"</label>
            </div>
        </div>
        <div style="display:flex;gap:9px;margin-top:18px;justify-content:flex-end;">
            <button type="button" class="btn" data-funga="f-plan">Acha</button>
            <button type="submit" class="btn btn-main"><i class="fas fa-check"></i> Hifadhi</button>
        </div>
    </form>
    <?php endif; ?>

    <?php endif; ?>
</div>

<script>
(function () {
    document.querySelectorAll('[data-fungua]').forEach(function (b) {
        b.addEventListener('click', function () {
            var f = document.getElementById(b.dataset.fungua);
            if (!f) return;
            f.classList.add('open');
            f.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    });
    document.querySelectorAll('[data-funga]').forEach(function (b) {
        b.addEventListener('click', function () {
            var f = document.getElementById(b.dataset.funga);
            if (f) f.classList.remove('open');
        });
    });
    // Siku huru ni za "maalum" pekee - mzunguko mwingine umefungwa
    var mz = document.getElementById('mz'), box = document.getElementById('siku-box');
    function sasisha() { if (box) box.style.display = (mz.value === 'custom') ? '' : 'none'; }
    if (mz) { mz.addEventListener('change', sasisha); sasisha(); }
})();
</script>
</body>
</html>
