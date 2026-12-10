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
require_once 'subscription_helper.php';

// ── LANGO LA PLAN: PPPoE ni kipengele cha Tech-Max ──
// Kuficha kiungo kwenye menyu HAKUTOSHI - mtu anaweza kuandika
// ukurasa huu kwenye URL bar. Ukaguzi halisi ni hapa, kabla ya
// output yoyote na kabla ya kugusa database au router.
hakikishaPppoe($conn, (int) $_SESSION['user_id'], (($_SESSION['role'] ?? '') === 'admin'));
require_once 'routeros_api.class.php';
require_once 'error_logger.php';
require_once 'mikrotik_helper.php';
require_once 'router_safety.php';
require_once 'ppp_helper.php';
require_once 'layout.php';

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
                $API = pppRouterApi($conn, $user_id, $router_id);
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

                $API = pppRouterApi($conn, $user_id, (int)$prof['router_id']);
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
<?php
$router_jina = '';
if ($router_id > 0) {
    foreach ($routers as $r) {
        if ((int) $r['router_id'] === $router_id) {
            $router_jina = $r['router_label'] ?? $r['mikrotik_ip'];
        }
    }
}

t5Head('Vifurushi vya PPPoE', 'ppp_profiles.php', $is_admin ?? false, [
    'sub' => $router_id > 0
        ? 'Router: <strong>' . h($router_jina) . '</strong>'
        : 'Hakuna router bado',
    'vitendo' => '<a class="t5-btn" href="ppp_customers.php">'
               . '<i class="fa-solid fa-users-rectangle"></i> Wateja</a>',
]);

t5Alert($toast, $toast_ni === 'ok' ? 'good' : ($toast_ni === 'kosa' ? 'danger' : 'warn'));
?>

<?php if ($router_id === 0): ?>
    <?php t5Empty('router', t('ppp_hakuna_router'), 'Ongeza router kwanza.',
        '<a class="t5-btn t5-btn-primary" href="my_mikrotiks.php">Ongeza router</a>'); ?>

<?php else: ?>

    <!-- ══ PROFILE (kasi) ═══════════════════════════════════════════ -->
    <div class="t5-card t5-mb-5">
        <div class="t5-card-head">
            <div>
                <h3><i class="fa-solid fa-gauge-high" aria-hidden="true"></i> <?= te('ppp_profile_kasi') ?></h3>
                <div class="t5-xs t5-dim" style="margin-top:4px">
                    Hiki ndicho router inachotekeleza. Hubadilisha kasi ya kila mteja aliyemo.
                </div>
            </div>
            <button class="t5-btn t5-btn-primary t5-btn-sm" data-t5-modal-open="m-profile">
                <i class="fa-solid fa-plus"></i> Profile mpya
            </button>
        </div>

        <?php if (!$profiles): ?>
            <div class="t5-card-body">
                <div class="t5-empty" style="padding:var(--s-5) 0">
                    <div class="t5-empty-icon"><i class="fa-solid fa-gauge-high" aria-hidden="true"></i></div>
                    <h3>Hakuna profile</h3>
                    <p>Anza na moja &mdash; mfano <span class="t5-mono">10M</span>
                       yenye rate-limit <span class="t5-mono">10M/10M</span>.</p>
                </div>
            </div>
        <?php else: ?>
        <div class="t5-table-scroll">
            <table class="t5-table t5-table-stack">
                <thead>
                    <tr><th>Jina</th><th>Rate-limit</th><th>Pool</th>
                        <th class="t5-num">Wateja</th><th>Routerni</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($profiles as $p): ?>
                    <tr>
                        <td data-label="Jina">
                            <span class="t5-mono t5-strong"><?= h($p['jina']) ?></span>
                            <?php if ((int) $p['idadi_plans'] > 0): ?>
                                <div class="t5-xs t5-dim">plan <?= (int) $p['idadi_plans'] ?></div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Rate-limit" class="t5-mono t5-sm"><?= h($p['rate_limit'] ?: '—') ?></td>
                        <td data-label="Pool" class="t5-sm t5-dim"><?= h($p['address_pool'] ?: '—') ?></td>
                        <td data-label="Wateja" class="t5-num t5-mono"><?= (int) $p['wateja'] ?></td>
                        <td data-label="Routerni">
                            <?= ((int) $p['imesawazishwa'] === 1)
                                ? t5Badge('good', 'circle-check', 'ndiyo')
                                : t5Badge('warn', 'rotate', 'hapana') ?>
                        </td>
                        <td data-label="">
                            <form method="POST" data-t5-lock style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="kitendo" value="sync_profile">
                                <input type="hidden" name="profile_id" value="<?= (int) $p['id'] ?>">
                                <button class="t5-btn t5-btn-sm" type="submit"
                                        title="Andika kwenye router" aria-label="Sawazisha">
                                    <span class="t5-btn-label"><i class="fa-solid fa-rotate"></i></span>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- ══ PLAN (bei) ═══════════════════════════════════════════════ -->
    <div class="t5-card">
        <div class="t5-card-head">
            <div>
                <h3><i class="fa-solid fa-tags" aria-hidden="true"></i> <?= te('ppp_plan_bei') ?></h3>
                <div class="t5-xs t5-dim" style="margin-top:4px">
                    Hiki ni cha kibiashara pekee. Router haikijui &mdash;
                    kubadilisha bei hakubadilishi kasi.
                </div>
            </div>
            <?php if ($profiles): ?>
                <button class="t5-btn t5-btn-primary t5-btn-sm" data-t5-modal-open="m-plan">
                    <i class="fa-solid fa-plus"></i> Plan mpya
                </button>
            <?php endif; ?>
        </div>

        <?php if (!$profiles): ?>
            <div class="t5-card-body">
                <div class="t5-empty" style="padding:var(--s-5) 0">
                    <div class="t5-empty-icon"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></div>
                    <h3>Profile kwanza</h3>
                    <p>Plan lazima iambatane na profile &mdash; tengeneza profile juu kwanza.</p>
                </div>
            </div>
        <?php elseif (!$plans): ?>
            <div class="t5-card-body">
                <div class="t5-empty" style="padding:var(--s-5) 0">
                    <div class="t5-empty-icon"><i class="fa-solid fa-tags" aria-hidden="true"></i></div>
                    <h3>Hakuna plan</h3>
                    <p>Plan ndiyo mteja ananunua: bei na muda.</p>
                </div>
            </div>
        <?php else: ?>
        <div class="t5-table-scroll">
            <table class="t5-table t5-table-stack">
                <thead>
                    <tr><th>Plan</th><th>Kasi</th><th class="t5-num">Bei</th><th>Muda</th>
                        <th>Kikomo</th><th class="t5-num">Wateja</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($plans as $pl):
                    $ofa      = $pl['bei_ya_ofa'] !== null;
                    $imewashwa = ((int) $pl['imewashwa'] === 1);
                ?>
                    <tr<?= $imewashwa ? '' : ' style="opacity:.5"' ?>>
                        <td data-label="Plan">
                            <span class="t5-strong"><?= h($pl['jina']) ?></span>
                            <?php if ((int) $pl['ni_maarufu'] === 1): ?>
                                <?= t5Badge('info', 'star', 'maarufu') ?>
                            <?php endif; ?>
                            <?php if (!$imewashwa): ?>
                                <?= t5Badge('muted', 'eye-slash', 'imezimwa') ?>
                            <?php endif; ?>
                            <?php if ($pl['maelezo']): ?>
                                <div class="t5-xs t5-dim"><?= h($pl['maelezo']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Kasi" class="t5-mono t5-sm t5-dim">
                            <?= h($pl['rate_limit'] ?: $pl['profile_jina']) ?>
                        </td>
                        <td data-label="Bei" class="t5-num">
                            <?php if ($ofa): ?>
                                <span class="t5-mono t5-strong" style="color:var(--good-ink)">
                                    <?= h(number_format((float) $pl['bei_ya_ofa'], 0)) ?>/=</span>
                                <div class="t5-xs t5-mono t5-dim" style="text-decoration:line-through">
                                    <?= h(number_format((float) $pl['bei'], 0)) ?>/=</div>
                                <?php if ($pl['lebo_ya_ofa']): ?>
                                    <div class="t5-xs" style="color:var(--warn-ink)">
                                        <?= h($pl['lebo_ya_ofa']) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="t5-mono"><?= h(number_format((float) $pl['bei'], 0)) ?>/=</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Muda" class="t5-sm">
                            <div><?= h(PPP_MZUNGUKO_SW[$pl['mzunguko']] ?? $pl['mzunguko']) ?></div>
                            <div class="t5-xs t5-mono t5-dim">siku <?= (int) $pl['siku'] ?></div>
                        </td>
                        <td data-label="Kikomo" class="t5-mono t5-sm t5-dim">
                            <?= $pl['kikomo_gb'] === null
                                ? 'bila kikomo'
                                : h(rtrim(rtrim(number_format((float) $pl['kikomo_gb'], 2), '0'), '.') . ' GB') ?>
                        </td>
                        <td data-label="Wateja" class="t5-num t5-mono"><?= (int) $pl['wateja'] ?></td>
                        <td data-label="">
                            <form method="POST" data-t5-lock style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                                <input type="hidden" name="kitendo" value="plan_toggle">
                                <input type="hidden" name="plan_id" value="<?= (int) $pl['id'] ?>">
                                <button class="t5-btn t5-btn-sm <?= $imewashwa ? 't5-btn-danger' : '' ?>"
                                        type="submit"
                                        title="<?= $imewashwa ? 'Zima' : 'Washa' ?>"
                                        aria-label="<?= $imewashwa ? 'Zima plan' : 'Washa plan' ?>">
                                    <span class="t5-btn-label">
                                        <i class="fa-solid fa-<?= $imewashwa ? 'eye-slash' : 'eye' ?>"></i>
                                    </span>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

<?php endif; ?>

<?php
// ══ MODALS ════════════════════════════════════════════════════════════
ob_start();
if ($router_id > 0):
?>

<!-- Profile mpya -->
<div class="t5-modal" id="m-profile" hidden role="dialog" aria-modal="true" aria-labelledby="m-profile-t">
  <div class="t5-modal-box" style="max-width:680px">
    <form method="POST" data-t5-lock>
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="kitendo" value="profile">
      <div class="t5-modal-head">
        <div>
          <h3 id="m-profile-t"><i class="fa-solid fa-gauge-high" aria-hidden="true"></i> Profile mpya</h3>
          <div class="t5-xs t5-dim" style="margin-top:4px">
            Jina linaingia routerni kama lilivyo &mdash; liwe rahisi:
            <span class="t5-mono">10M</span>, <span class="t5-mono">20M</span>.
          </div>
        </div>
        <button class="t5-btn t5-btn-ghost t5-btn-sm" type="button" data-t5-modal-close aria-label="Funga">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>
      <div class="t5-modal-body">
        <div class="t5-grid t5-grid-2">
          <div class="t5-field">
            <label class="t5-label" for="p-jina">Jina <span class="t5-req">*</span></label>
            <input class="t5-input t5-mono" id="p-jina" name="jina" required placeholder="10M" autofocus>
            <div class="t5-hint">Herufi, namba, . _ - pekee</div>
          </div>
          <div class="t5-field">
            <label class="t5-label" for="p-rate">Rate-limit</label>
            <input class="t5-input t5-mono" id="p-rate" name="rate_limit" placeholder="10M/10M">
            <div class="t5-hint">upload/download</div>
          </div>
          <div class="t5-field">
            <label class="t5-label" for="p-pool">Address pool</label>
            <input class="t5-input t5-mono" id="p-pool" name="address_pool" placeholder="jina la pool">
            <div class="t5-hint">Pool ipo tayari routerni</div>
          </div>
          <div class="t5-field">
            <label class="t5-label" for="p-local">Local address</label>
            <input class="t5-input t5-mono" id="p-local" name="local_address" placeholder="10.10.0.1">
          </div>
          <div class="t5-field">
            <label class="t5-label" for="p-remote">Remote address</label>
            <input class="t5-input t5-mono" id="p-remote" name="remote_address" placeholder="pool au IP">
          </div>
          <div class="t5-field">
            <label class="t5-label" for="p-dns">DNS</label>
            <input class="t5-input t5-mono" id="p-dns" name="dns_server" placeholder="8.8.8.8,1.1.1.1">
          </div>
          <div class="t5-field t5-mb-0">
            <label class="t5-label" for="p-bei">Bei ya mwezi (kumbukumbu)</label>
            <input class="t5-input" id="p-bei" name="bei_ya_mwezi" type="number" step="0.01" min="0" value="0">
            <div class="t5-hint">Bei halisi inatoka kwa plan</div>
          </div>
        </div>
      </div>
      <div class="t5-modal-foot">
        <button class="t5-btn" type="button" data-t5-modal-close><?= te('acha') ?></button>
        <button class="t5-btn t5-btn-primary" type="submit">
          <span class="t5-btn-label"><i class="fa-solid fa-check"></i> <?= te('hifadhi') ?></span>
        </button>
      </div>
    </form>
  </div>
</div>

<?php if ($profiles): ?>
<!-- Plan mpya -->
<div class="t5-modal" id="m-plan" hidden role="dialog" aria-modal="true" aria-labelledby="m-plan-t">
  <div class="t5-modal-box" style="max-width:720px">
    <form method="POST" data-t5-lock>
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="kitendo" value="plan">
      <div class="t5-modal-head">
        <h3 id="m-plan-t"><i class="fa-solid fa-tags" aria-hidden="true"></i> Plan mpya</h3>
        <button class="t5-btn t5-btn-ghost t5-btn-sm" type="button" data-t5-modal-close aria-label="Funga">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>
      <div class="t5-modal-body">
        <div class="t5-grid t5-grid-2">
          <div class="t5-field">
            <label class="t5-label" for="pl-jina">Jina <span class="t5-req">*</span></label>
            <input class="t5-input" id="pl-jina" name="jina" required placeholder="10 Mbps - Mwezi" autofocus>
          </div>
          <div class="t5-field">
            <label class="t5-label" for="pl-prof">Profile <span class="t5-req">*</span></label>
            <select class="t5-select" id="pl-prof" name="profile_id" required>
              <?php foreach ($profiles as $p): ?>
                <option value="<?= (int) $p['id'] ?>">
                  <?= h($p['jina']) ?><?= $p['rate_limit'] ? ' — ' . h($p['rate_limit']) : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
            <div class="t5-hint">Kasi ambayo router itatekeleza</div>
          </div>
          <div class="t5-field">
            <label class="t5-label" for="pl-bei">Bei <span class="t5-req">*</span></label>
            <input class="t5-input" id="pl-bei" name="bei" type="number" step="0.01" min="1" required placeholder="30000">
          </div>
          <div class="t5-field">
            <label class="t5-label" for="pl-ofa">Bei ya ofa</label>
            <input class="t5-input" id="pl-ofa" name="bei_ya_ofa" type="number" step="0.01" min="0" placeholder="hiari">
            <div class="t5-hint">Lazima iwe chini ya bei ya kawaida</div>
          </div>
          <div class="t5-field">
            <label class="t5-label" for="pl-lebo">Lebo ya ofa</label>
            <input class="t5-input" id="pl-lebo" name="lebo_ya_ofa" placeholder="Punguzo la Desemba">
          </div>
          <div class="t5-field">
            <label class="t5-label" for="mz">Mzunguko <span class="t5-req">*</span></label>
            <select class="t5-select" id="mz" name="mzunguko" required>
              <?php foreach (PPP_MZUNGUKO_SW as $k => $v): ?>
                <option value="<?= h($k) ?>"<?= $k === 'monthly' ? ' selected' : '' ?>>
                  <?= h($v) ?><?= $k === 'custom' ? '' : ' (siku ' . (int) pppSikuZaMzunguko($k) . ')' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="t5-field" id="siku-box" hidden>
            <label class="t5-label" for="pl-siku">Siku <span class="t5-req">*</span></label>
            <input class="t5-input" id="pl-siku" name="siku" type="number" min="1" max="3650" value="30">
            <div class="t5-hint">"Maalum" pekee ndiyo huru</div>
          </div>
          <div class="t5-field">
            <label class="t5-label" for="pl-gb">Kikomo cha data (GB)</label>
            <input class="t5-input" id="pl-gb" name="kikomo_gb" type="number" step="0.01" min="0" placeholder="bila kikomo">
          </div>
          <div class="t5-field">
            <label class="t5-label" for="pl-dl">Kasi ya download (maandishi)</label>
            <input class="t5-input" id="pl-dl" name="kasi_download" placeholder="10 Mbps">
          </div>
          <div class="t5-field">
            <label class="t5-label" for="pl-ul">Kasi ya upload (maandishi)</label>
            <input class="t5-input" id="pl-ul" name="kasi_upload" placeholder="10 Mbps">
          </div>
          <div class="t5-field" style="grid-column:1/-1">
            <label class="t5-label" for="pl-mae">Maelezo</label>
            <textarea class="t5-textarea" id="pl-mae" name="maelezo" rows="2"
                      placeholder="Kinachoonekana kwa mteja"></textarea>
          </div>
          <div class="t5-field t5-mb-0" style="grid-column:1/-1">
            <label class="t5-row" style="cursor:pointer;gap:var(--s-2)">
              <input type="checkbox" name="ni_maarufu" id="maarufu" style="width:auto;margin:0">
              <span class="t5-sm">Weka alama "maarufu"</span>
            </label>
          </div>
        </div>
      </div>
      <div class="t5-modal-foot">
        <button class="t5-btn" type="button" data-t5-modal-close><?= te('acha') ?></button>
        <button class="t5-btn t5-btn-primary" type="submit">
          <span class="t5-btn-label"><i class="fa-solid fa-check"></i> <?= te('hifadhi') ?></span>
        </button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
    // Siku huru ni za "maalum" pekee - mzunguko mwingine umefungwa.
    var mz = document.getElementById('mz'), box = document.getElementById('siku-box');
    function sasisha() { if (box) box.hidden = (mz.value !== 'custom'); }
    if (mz) { mz.addEventListener('change', sasisha); sasisha(); }

    // Fomu ilishindikana: fungua modal HUSIKA tena, ili mtumiaji
    // asipoteze muktadha. Hapo awali ilikuwa class "open".
    <?php if ($toast_ni === 'kosa' && in_array($kitendo ?? '', ['profile', 'plan'], true)): ?>
    document.addEventListener('DOMContentLoaded', function () {
        if (window.T5) T5.openModal('m-<?= $kitendo === 'plan' ? 'plan' : 'profile' ?>');
    });
    <?php endif; ?>
})();
</script>

<?php endif; ?>
<?php
t5Foot(ob_get_clean());
?>
