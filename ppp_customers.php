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
                $API = pppRouterApi($conn, $user_id, $router_id);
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

                $API = pppRouterApi($conn, $user_id, (int)$mteja['router_id']);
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

                $API = pppRouterApi($conn, $user_id, (int)$mteja['router_id']);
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
<?php
$router_jina = '';
if ($router_id > 0) {
    foreach ($routers as $r) {
        if ((int) $r['router_id'] === $router_id) {
            $router_jina = $r['router_label'] ?? $r['mikrotik_ip'];
        }
    }
}

t5Head(t('ppp_wateja'), 'ppp_customers.php', $is_admin ?? false, [
    'sub' => $router_id > 0
        ? 'Router: <strong>' . h($router_jina) . '</strong>'
        : 'Hakuna router bado',
    'vitendo' =>
        '<a class="t5-btn" href="ppp_profiles.php"><i class="fa-solid fa-sliders"></i> Profiles</a>'
      . ($profiles
            ? '<button class="t5-btn t5-btn-primary" data-t5-modal-open="m-mteja">'
              . '<i class="fa-solid fa-plus"></i> Mteja mpya</button>'
            : ''),
]);

t5Alert($toast, $toast_ni === 'ok' ? 'good' : ($toast_ni === 'kosa' ? 'danger' : 'warn'));
?>

<?php if ($router_id === 0): ?>
    <?php t5Empty('router', t('ppp_hakuna_router'),
        'PPPoE inahitaji router. Ongeza moja kwanza.',
        '<a class="t5-btn t5-btn-primary" href="my_mikrotiks.php">Ongeza router</a>'); ?>

<?php else: ?>

    <!-- ══ MUHTASARI ════════════════════════════════════════════════ -->
    <div class="t5-grid t5-grid-4 t5-mb-5">
        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-users-rectangle" aria-hidden="true"></i></span>
                Wateja
            </div>
            <div class="t5-stat-value"><?= (int) $hesabu['jumla'] ?></div>
        </div>
        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span>
                Hai
            </div>
            <div class="t5-stat-value" style="color:var(--good-ink)"><?= (int) $hesabu['active'] ?></div>
        </div>
        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-pause" aria-hidden="true"></i></span>
                Wamesimamishwa
            </div>
            <div class="t5-stat-value" style="color:var(--warn-ink)"><?= (int) $hesabu['suspended'] ?></div>
        </div>
        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-clock" aria-hidden="true"></i></span>
                Muda umeisha
            </div>
            <div class="t5-stat-value" style="color:var(--danger-ink)"><?= (int) $hesabu['imeisha'] ?></div>
        </div>
    </div>

    <?php if ((int) $hesabu['si_sync'] > 0): ?>
        <div class="t5-alert t5-alert-warn">
            <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
            <div>
                <strong>Wateja <?= (int) $hesabu['si_sync'] ?> hawamo routerni</strong>
                Wapo kwenye database lakini hawajaandikwa kwenye router &mdash;
                hawataweza kuingia. Bonyeza <i class="fa-solid fa-rotate"></i> kwa kila mmoja.
            </div>
        </div>
    <?php endif; ?>

    <?php if (!$profiles): ?>
        <?php t5Empty('gauge-high', 'Hakuna profile ya kasi',
            'Profile ni kasi ambayo router inatekeleza (mfano 10M/10M). Mteja hawezi '
          . 'kuwekwa bila moja. Plan ni bei - hiyo inakuja baada ya profile.',
            '<a class="t5-btn t5-btn-primary" href="ppp_profiles.php">Tengeneza profile</a>'); ?>
    <?php endif; ?>

    <!-- ══ ORODHA ═══════════════════════════════════════════════════ -->
    <div class="t5-card">
        <div class="t5-card-head">
            <h3><i class="fa-solid fa-users-rectangle" aria-hidden="true"></i> Wateja</h3>
            <?php if ($wateja): ?>
                <span class="t5-xs t5-dim"><?= count($wateja) ?> wameonyeshwa</span>
            <?php endif; ?>
        </div>

        <?php if (!$wateja): ?>
            <div class="t5-card-body">
                <div class="t5-empty" style="padding:var(--s-5) 0">
                    <div class="t5-empty-icon"><i class="fa-solid fa-user-slash" aria-hidden="true"></i></div>
                    <h3><?= te('ppp_hakuna_mteja') ?></h3>
                    <p><?= $profiles
                        ? 'Bonyeza "Mteja mpya" juu kuanza.'
                        : 'Tengeneza profile ya kasi kwanza.' ?></p>
                </div>
            </div>
        <?php else: ?>
        <div class="t5-table-scroll">
            <table class="t5-table t5-table-stack">
                <thead>
                    <tr>
                        <th>Mteja</th><th>Kasi</th><th>Plan</th>
                        <th><?= te('ppp_mwisho_malipo') ?></th><th>Hali</th><th></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($wateja as $w):
                    $imeisha  = pppAmeisha($w['paid_until']);
                    $siku     = sikuZilizobaki($w['paid_until']);
                    $ni_hai   = ($w['hali'] === 'active');
                    $si_sync  = ((int) $w['imesawazishwa'] === 0);
                ?>
                    <tr>
                        <td data-label="Mteja">
                            <div class="t5-mono t5-strong"><?= h($w['username']) ?></div>
                            <?php if ($w['jina_kamili'] || $w['simu']): ?>
                                <div class="t5-xs t5-dim">
                                    <?= h($w['jina_kamili'] ?? '') ?><?php if ($w['simu']): ?>
                                        &middot; <?= h($w['simu']) ?><?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($w['mac_address']): ?>
                                <div class="t5-xs t5-mono t5-dim"><?= h($w['mac_address']) ?></div>
                            <?php endif; ?>
                        </td>

                        <td data-label="Kasi" class="t5-mono t5-sm t5-dim">
                            <?= h($w['rate_limit'] ?: $w['profile_jina']) ?>
                        </td>

                        <td data-label="Plan" class="t5-sm">
                            <?php if ($w['plan_jina']): ?>
                                <div><?= h($w['plan_jina']) ?></div>
                                <div class="t5-xs t5-dim"><?= h(PPP_MZUNGUKO_SW[$w['mzunguko']] ?? '') ?></div>
                            <?php else: ?>
                                <span class="t5-dim">&mdash;</span>
                            <?php endif; ?>
                        </td>

                        <td data-label="Mwisho wa malipo">
                            <?php if ($w['paid_until'] === null): ?>
                                <span class="t5-dim t5-sm"><?= te('ppp_bila_mwisho') ?></span>
                            <?php else: ?>
                                <div class="t5-mono t5-sm"><?= h(date('d/m/Y', strtotime($w['paid_until']))) ?></div>
                                <div class="t5-xs" style="color:<?= $imeisha ? 'var(--danger-ink)'
                                    : ($siku !== null && $siku <= 3 ? 'var(--warn-ink)' : 'var(--ink-500)') ?>">
                                    <?php if ($imeisha): ?>
                                        imeisha siku <?= abs((int) $siku) ?> zilizopita
                                    <?php else: ?>
                                        siku <?= (int) $siku ?> zimebaki
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <td data-label="Hali">
                            <?= t5BadgeHaliPpp($w['hali']) ?>
                            <?php if ($si_sync): ?>
                                <div style="margin-top:5px">
                                    <?= t5Badge('warn', 'rotate', t('ppp_hamo_routerni')) ?>
                                </div>
                            <?php endif; ?>
                        </td>

                        <td data-label="">
                            <div class="t5-row">
                                <a class="t5-btn t5-btn-ghost t5-btn-sm"
                                   href="ppp_customer.php?id=<?= (int) $w['id'] ?>"
                                   title="Historia ya malipo" aria-label="Historia ya malipo">
                                    <i class="fa-solid fa-receipt"></i>
                                </a>

                                <?php if ($si_sync): ?>
                                <form method="POST" data-t5-lock style="display:inline">
                                    <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
                                    <input type="hidden" name="kitendo" value="sawazisha">
                                    <input type="hidden" name="customer_id" value="<?= (int) $w['id'] ?>">
                                    <button class="t5-btn t5-btn-sm" type="submit"
                                            title="Andika kwenye router" aria-label="Sawazisha">
                                        <span class="t5-btn-label"><i class="fa-solid fa-rotate"></i></span>
                                    </button>
                                </form>
                                <?php endif; ?>

                                <button class="t5-btn t5-btn-sm <?= $ni_hai ? 't5-btn-danger' : '' ?>"
                                        type="button"
                                        data-t5-modal-open="m-hali-<?= (int) $w['id'] ?>"
                                        title="<?= $ni_hai ? 'Simamisha' : 'Washa' ?>"
                                        aria-label="<?= $ni_hai ? 'Simamisha' : 'Washa' ?>">
                                    <i class="fa-solid fa-<?= $ni_hai ? 'pause' : 'play' ?>"></i>
                                </button>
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

<?php
// ══ MODALS ════════════════════════════════════════════════════════════
ob_start();
?>

<?php if ($profiles): ?>
<!-- Mteja mpya -->
<div class="t5-modal" id="m-mteja" hidden role="dialog" aria-modal="true" aria-labelledby="m-mteja-t">
  <div class="t5-modal-box" style="max-width:720px">
    <form method="POST" data-t5-lock>
      <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
      <input type="hidden" name="kitendo" value="ongeza">

      <div class="t5-modal-head">
        <h3 id="m-mteja-t"><i class="fa-solid fa-user-plus" aria-hidden="true"></i> <?= te('ppp_mteja_mpya') ?></h3>
        <button class="t5-btn t5-btn-ghost t5-btn-sm" type="button" data-t5-modal-close aria-label="Funga">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>

      <div class="t5-modal-body">
        <div class="t5-grid t5-grid-2">
          <div class="t5-field">
            <label class="t5-label" for="u-user">Jina la kuingia <span class="t5-req">*</span></label>
            <input class="t5-input" id="u-user" name="username" required autocomplete="off"
                   placeholder="mfano juma01" autofocus>
            <div class="t5-hint">Herufi, namba, . _ - @ pekee</div>
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-pass">Nywila <span class="t5-req">*</span></label>
            <input class="t5-input t5-mono" id="u-pass" name="password" required
                   autocomplete="new-password" value="<?= h(bin2hex(random_bytes(4))) ?>">
            <div class="t5-hint">Mteja anaitumia kwenye router yake ya nyumbani</div>
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-prof"><?= te('ppp_profile_kasi') ?><span class="t5-req">*</span></label>
            <select class="t5-select" id="u-prof" name="profile_id" required>
              <?php foreach ($profiles as $p): ?>
                <option value="<?= (int) $p['id'] ?>">
                  <?= h($p['jina']) ?><?= $p['rate_limit'] ? ' — ' . h($p['rate_limit']) : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
            <div class="t5-hint">Kasi ambayo router inatekeleza</div>
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-plan"><?= te('ppp_plan_bei') ?></label>
            <select class="t5-select" id="u-plan" name="plan_id">
              <option value="0">&mdash; bila plan &mdash;</option>
              <?php foreach ($plans as $pl): ?>
                <option value="<?= (int) $pl['id'] ?>">
                  <?= h($pl['jina']) ?> &mdash; <?= h(number_format((float) ($pl['bei_ya_ofa'] ?? $pl['bei']), 0)) ?>/=
                  <?= h(PPP_MZUNGUKO_SW[$pl['mzunguko']] ?? $pl['mzunguko']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-jina"><?= te('jina_kamili') ?></label>
            <input class="t5-input" id="u-jina" name="jina_kamili" placeholder="Juma Hamisi">
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-simu">Simu</label>
            <input class="t5-input" id="u-simu" name="simu" placeholder="0712345678">
            <div class="t5-hint">Anapata SMS za onyo na uthibitisho wa malipo</div>
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-mail"><?= te('barua_pepe') ?></label>
            <input class="t5-input" id="u-mail" name="barua_pepe" type="email">
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-anwani"><?= te('mahali') ?></label>
            <input class="t5-input" id="u-anwani" name="anwani" placeholder="Mtaa, nyumba">
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-ip">IP ya kudumu</label>
            <input class="t5-input t5-mono" id="u-ip" name="static_ip" placeholder="hiari">
            <div class="t5-hint">Wacha wazi kutumia pool ya profile</div>
          </div>

          <div class="t5-field">
            <label class="t5-label" for="u-mac">MAC address</label>
            <input class="t5-input t5-mono" id="u-mac" name="mac_address" placeholder="AA:BB:CC:DD:EE:FF">
            <div class="t5-hint">Humfunga kwenye kifaa kimoja (caller-id)</div>
          </div>

          <div class="t5-field t5-mb-0">
            <label class="t5-label" for="u-bei"><?= te('ppp_bei_maalum') ?></label>
            <input class="t5-input" id="u-bei" name="bei_maalum" type="number"
                   step="0.01" min="0" placeholder="hiari">
            <div class="t5-hint">Ikiwekwa, inashinda bei ya plan</div>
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

<?php foreach (($wateja ?? []) as $w):
    $ni_hai = ($w['hali'] === 'active');
?>
<div class="t5-modal" id="m-hali-<?= (int) $w['id'] ?>" hidden role="dialog"
     aria-modal="true" aria-labelledby="m-hali-t-<?= (int) $w['id'] ?>">
  <div class="t5-modal-box" style="max-width:420px">
    <div class="t5-modal-body">
      <div class="t5-row" style="align-items:flex-start;gap:var(--s-4)">
        <div class="t5-confirm-icon"
             style="<?= $ni_hai ? '' : 'background:var(--good-soft);color:var(--good)' ?>">
          <i class="fa-solid fa-<?= $ni_hai ? 'pause' : 'play' ?>"></i>
        </div>
        <div>
          <h3 id="m-hali-t-<?= (int) $w['id'] ?>" class="t5-mb-3">
            <?= $ni_hai ? 'Simamisha' : 'Washa' ?>
            <span class="t5-mono"><?= h($w['username']) ?></span>?
          </h3>
          <p class="t5-sm t5-mb-0">
            <?= $ni_hai
              ? 'Kumsimamisha <strong>kunakata kipindi chake sasa hivi</strong> - '
                . 'ataondoka mtandaoni mara moja.'
              : 'Ataweza kuingia tena mara moja.' ?>
          </p>
        </div>
      </div>
    </div>
    <div class="t5-modal-foot">
      <button class="t5-btn" type="button" data-t5-modal-close><?= te('ghairi') ?></button>
      <form method="POST" data-t5-lock style="display:inline">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="kitendo" value="<?= $ni_hai ? 'simamisha' : 'washa' ?>">
        <input type="hidden" name="customer_id" value="<?= (int) $w['id'] ?>">
        <button class="t5-btn <?= $ni_hai ? 't5-btn-danger' : 't5-btn-primary' ?>" type="submit">
          <span class="t5-btn-label"><?= $ni_hai ? 'Simamisha' : 'Washa' ?></span>
        </button>
      </form>
    </div>
  </div>
</div>
<?php endforeach; ?>

<?php if ($toast_ni === 'kosa' && $profiles): ?>
<script>
/* Fomu ilishindikana: fungua modal tena ili mtumiaji asipoteze
   muktadha. Hapo awali ilikuwa class "open" kwenye fomu ya ndani ya
   ukurasa; sasa ni modal, hivyo inahitaji kufunguliwa kwa JS. */
document.addEventListener('DOMContentLoaded', function () {
    if (window.T5) T5.openModal('m-mteja');
});
</script>
<?php endif; ?>

<?php
t5Foot(ob_get_clean());
?>
