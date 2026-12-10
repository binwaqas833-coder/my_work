<?php
/**
 * ppp_customer.php?id=N
 * -------------------------------------------------------------
 * Mteja mmoja: maelezo yake, historia ya malipo, na kurekodi
 * malipo mapya.
 *
 * MALIPO YA FEDHA TASLIMU NA YA LANGO SIYO KITU KIMOJA.
 *
 * Hapa reseller anarekodi fedha aliyoshika MKONONI. Hiyo ni halali,
 * lakini HAINA uthibitisho wa lango la malipo, kwa hiyo:
 *
 *   - njia inawekwa 'fedha_taslimu' na HAIWEZI kuwa 'snippe'
 *   - payment_reference inabaki NULL (hakuna reference ya kughushi)
 *   - order_reference inaanza na CASH- ili ukaguzi uione mara moja
 *
 * Somo la retry_payment.php: pale reseller aliweza kukamilisha
 * malipo ya LANGO ambayo hayakulipwa, na hiyo ikazalisha TSh 2.24M
 * ya hewa. Malipo ya lango HAYAKAMILISHWI hapa kabisa - yanakamilika
 * kwa webhook pekee.
 *
 * Kuongeza siku kunapitia pppCompletePayment(), ambayo huongeza JUU
 * ya mwisho uliopo. Mteja aliyebakiza siku 10 akilipa mwezi, anapata
 * siku 40 - siyo 30. Hii ni tofauti kuu na vocha.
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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$mteja_id = (int) ($_GET['id'] ?? $_POST['customer_id'] ?? 0);

/** Humpata mteja PAMOJA na jina la profile, na kwa reseller huyu pekee. */
function pppPataMteja($conn, int $user_id, int $id): ?array
{
    $st = $conn->prepare(
        "SELECT c.*, p.jina AS profile_jina, p.rate_limit, p.address_pool,
                pl.jina AS plan_jina, pl.bei AS plan_bei, pl.bei_ya_ofa,
                pl.mzunguko, pl.siku AS plan_siku, pl.kikomo_gb,
                mc.router_label, mc.mikrotik_ip
           FROM ppp_customers c
           JOIN ppp_profiles p  ON p.id  = c.profile_id
      LEFT JOIN ppp_plans    pl ON pl.id = c.plan_id
      LEFT JOIN mikrotik_configs mc ON mc.router_id = c.router_id
          WHERE c.id = ? AND c.user_id = ? LIMIT 1");
    $st->bind_param('ii', $id, $user_id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    return $r ?: null;
}

// ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $toast = 'Kipindi kimeisha. Jaribu tena.';
        $toast_ni = 'kosa';
    } else {
        try {
            $mteja = pppPataMteja($conn, $user_id, $mteja_id);
            if (!$mteja) throw new RuntimeException('Mteja hajapatikana.');

            if (($_POST['kitendo'] ?? '') === 'malipo_taslimu') {
                $plan_id = (int)($_POST['plan_id'] ?? 0);

                // Siku na bei zinatoka kwenye PLAN, siyo kwenye fomu.
                // Mtumiaji akiwa anaweza kuandika siku mwenyewe, mwezi
                // mmoja ungeweza kuwa siku 3650.
                if ($plan_id > 0) {
                    $st = $conn->prepare(
                        "SELECT pl.* FROM ppp_plans pl
                           JOIN ppp_profiles p ON p.id = pl.profile_id
                          WHERE pl.id = ? AND pl.user_id = ? AND p.router_id = ?");
                    $rid = (int)$mteja['router_id'];
                    $st->bind_param('iii', $plan_id, $user_id, $rid);
                    $st->execute();
                    $plan = $st->get_result()->fetch_assoc();
                    if (!$plan) throw new RuntimeException('Plan hiyo si yako.');
                    $siku  = ($plan['mzunguko'] === 'custom')
                        ? (int)$plan['siku'] : pppSikuZaMzunguko($plan['mzunguko'], (int)$plan['siku']);
                    $kiasi = pppBeiYaMteja(
                        $mteja['bei_maalum'] === null ? null : (float)$mteja['bei_maalum'],
                        $plan['bei_ya_ofa'] === null ? null : (float)$plan['bei_ya_ofa'],
                        (float)$plan['bei']);
                } elseif ($mteja['plan_id'] !== null) {
                    $siku  = ($mteja['mzunguko'] === 'custom')
                        ? (int)$mteja['plan_siku']
                        : pppSikuZaMzunguko($mteja['mzunguko'], (int)$mteja['plan_siku']);
                    $kiasi = pppBeiYaMteja(
                        $mteja['bei_maalum'] === null ? null : (float)$mteja['bei_maalum'],
                        $mteja['bei_ya_ofa'] === null ? null : (float)$mteja['bei_ya_ofa'],
                        (float)$mteja['plan_bei']);
                } else {
                    throw new RuntimeException(
                        'Mteja huyu hana plan. Chagua plan kwenye fomu, au mpe plan kwanza.');
                }

                if ($siku < 1)   throw new RuntimeException('Siku za plan si sahihi.');
                if ($kiasi <= 0) throw new RuntimeException('Bei ya plan ni sifuri - irekebishe kwanza.');

                $simu = trim((string)($mteja['simu'] ?? '')) ?: '0';
                $ref  = 'CASH-' . $mteja_id . '-' . time() . '-' . bin2hex(random_bytes(3));

                $conn->begin_transaction();
                try {
                    $st = $conn->prepare(
                        "INSERT INTO ppp_payments
                            (user_id, customer_id, kiasi, simu, order_reference,
                             njia, hali, siku)
                         VALUES (?,?,?,?,?, 'fedha_taslimu', 'pending', ?)");
                    $st->bind_param('iidssi', $user_id, $mteja_id, $kiasi, $simu, $ref, $siku);
                    $st->execute();
                    $pay_id = $conn->insert_id;
                    $conn->commit();
                } catch (Throwable $e) {
                    $conn->rollback();
                    throw $e;
                }

                // Router ni hiari: malipo yanakamilika hata router ikiwa chini.
                $API = pppRouterApi($conn, $user_id, (int)$mteja['router_id']);
                $r = pppCompletePayment($conn, $user_id, $pay_id, '', $API);
                if ($API !== null) $API->disconnect();

                if (!$r['ok']) throw new RuntimeException($r['kosa'] ?? 'Haijafanikiwa.');

                $toast = 'Malipo ya TSh ' . number_format($kiasi, 0)
                       . " yamerekodiwa. Siku {$siku} zimeongezwa — mwisho mpya: "
                       . date('d/m/Y', strtotime($r['paid_until']));
                if (!empty($r['onyo'])) { $toast .= ' ' . $r['onyo']; $toast_ni = 'tahadhari'; }
            }
        } catch (Throwable $e) {
            $toast_ni = 'kosa';
            $toast = ($e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062)
                ? 'Malipo hayo yamekwisha rekodiwa.'
                : $e->getMessage();
            logSystemError($conn, 'ppp_customer', $e->getMessage(),
                ['user_id' => $user_id, 'customer_id' => $mteja_id]);
        }
    }
}

// ─────────────────────────────────────────────────────────────
$mteja = pppPataMteja($conn, $user_id, $mteja_id);
if (!$mteja) {
    http_response_code(404);
    $historia = $plans = [];
} else {
    $historia = pppHistoriaYaMalipo($conn, $user_id, $mteja_id, 50);

    $st = $conn->prepare(
        "SELECT pl.id, pl.jina, pl.bei, pl.bei_ya_ofa, pl.mzunguko, pl.siku
           FROM ppp_plans pl
           JOIN ppp_profiles p ON p.id = pl.profile_id
          WHERE pl.user_id = ? AND p.router_id = ? AND pl.imewashwa = 1
       ORDER BY pl.mpangilio, pl.bei");
    $rid = (int)$mteja['router_id'];
    $st->bind_param('ii', $user_id, $rid);
    $st->execute();
    $plans = $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

$jumla_kulipwa = 0.0;
$idadi_malipo  = 0;
foreach ($historia as $hh) {
    if ($hh['hali'] === 'completed') { $jumla_kulipwa += (float)$hh['kiasi']; $idadi_malipo++; }
}
?>
<?php
t5Head(
    $mteja ? ('Mteja: ' . $mteja['username']) : 'Mteja hajapatikana',
    'ppp_customers.php',
    $is_admin ?? false,
    $mteja ? [
        'sub' => h($mteja['jina_kamili'] ?: 'bila jina kamili')
               . ($mteja['simu'] ? ' &middot; ' . h($mteja['simu']) : '')
               . ' &middot; ' . h($mteja['router_label'] ?: $mteja['mikrotik_ip']),
        'vitendo' =>
              '<a class="t5-btn t5-btn-primary" href="ppp_lipia.php?id=' . (int) $mteja_id . '">'
            . '<i class="fa-solid fa-mobile-screen"></i> Lipia kwa simu</a>'
            . '<a class="t5-btn" href="ppp_customers.php">'
            . '<i class="fa-solid fa-arrow-left"></i> Wateja</a>',
    ] : []
);
?>

<?php if (!$mteja): ?>
    <?php t5Empty('user-slash', 'Mteja hajapatikana', 'Aidha hayupo, au si wako.',
        '<a class="t5-btn t5-btn-primary" href="ppp_customers.php">Rudi kwa wateja</a>', true); ?>

<?php else:
    $imeisha = pppAmeisha($mteja['paid_until']);
    $siku_b  = sikuZilizobaki($mteja['paid_until']);
?>
    <?php t5Alert($toast, $toast_ni === 'ok' ? 'good' : ($toast_ni === 'kosa' ? 'danger' : 'warn')); ?>

    <!-- ══ MUHTASARI ════════════════════════════════════════════════ -->
    <div class="t5-grid t5-grid-4 t5-mb-5">
        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-clock" aria-hidden="true"></i></span>
                <?= $imeisha ? 'Siku zilizopita' : 'Siku zilizobaki' ?>
            </div>
            <div class="t5-stat-value" style="<?= $imeisha ? 'color:var(--danger-ink)'
                : ($siku_b !== null && $siku_b <= 3 ? 'color:var(--warn-ink)' : '') ?>">
                <?= $mteja['paid_until'] === null ? '&infin;' : (int) abs((int) $siku_b) ?>
            </div>
            <div class="t5-stat-meta"><?= t5BadgeHaliPpp($mteja['hali']) ?></div>
        </div>

        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i></span> <?= te('ppp_mwisho_malipo') ?></div>
            <div class="t5-stat-value" style="font-size:var(--fs-xl)">
                <?= $mteja['paid_until'] === null ? '&mdash;'
                    : h(date('d/m/Y', strtotime($mteja['paid_until']))) ?>
            </div>
        </div>

        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
                Jumla aliyolipa
            </div>
            <div class="t5-stat-value" style="font-size:var(--fs-xl)">
                <?= h(number_format($jumla_kulipwa, 0)) ?>
            </div>
            <div class="t5-stat-meta">TSh</div>
        </div>

        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-receipt" aria-hidden="true"></i></span>
                Malipo
            </div>
            <div class="t5-stat-value"><?= (int) $idadi_malipo ?></div>
        </div>
    </div>

    <div class="t5-grid t5-grid-2 t5-mb-5">
        <!-- ══ MAELEZO ══════════════════════════════════════════════ -->
        <div class="t5-card">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Maelezo</h3>
            </div>
            <div class="t5-table-scroll">
                <table class="t5-table">
                    <tbody>
                    <?php
                    $kasi = $mteja['rate_limit'] ?: $mteja['profile_jina'];
                    $bei_sasa = pppBeiYaMteja(
                        $mteja['bei_maalum'] === null ? null : (float) $mteja['bei_maalum'],
                        $mteja['bei_ya_ofa'] === null ? null : (float) $mteja['bei_ya_ofa'],
                        $mteja['plan_bei'] === null ? null : (float) $mteja['plan_bei']);
                    $imesawazishwa = ((int) $mteja['imesawazishwa'] === 1);
                    $safu = [
                        'Profile (kasi)'  => $mteja['profile_jina'] . ' — ' . $kasi,
                        'Plan'            => $mteja['plan_jina'] ?: 'hana plan',
                        'Bei inayotumika' => $bei_sasa > 0
                            ? number_format($bei_sasa, 0) . '/= '
                              . ($mteja['bei_maalum'] !== null ? '(bei maalum)' : '')
                            : '—',
                        'Mzunguko'        => $mteja['mzunguko']
                            ? (PPP_MZUNGUKO_SW[$mteja['mzunguko']] ?? $mteja['mzunguko']) : '—',
                        'IP ya kudumu'    => $mteja['static_ip'] ?: 'pool: ' . ($mteja['address_pool'] ?: '—'),
                        'MAC (caller-id)' => $mteja['mac_address'] ?: 'hana - kifaa chochote',
                        'Mahali'          => $mteja['anwani'] ?: '—',
                        'Barua pepe'      => $mteja['barua_pepe'] ?: '—',
                        'Aliandikishwa'   => date('d/m/Y', strtotime($mteja['created_at'])),
                    ];
                    foreach ($safu as $k => $v): ?>
                        <tr>
                            <td class="t5-sm t5-dim t5-nowrap"><?= h($k) ?></td>
                            <td class="t5-sm t5-strong"><?= h($v) ?></td>
                        </tr>
                    <?php endforeach; ?>
                        <tr>
                            <td class="t5-sm t5-dim t5-nowrap">Ameandikwa routerni</td>
                            <td>
                                <?= $imesawazishwa
                                    ? t5Badge('good', 'circle-check', 'Ndiyo')
                                    : t5Badge('danger', 'triangle-exclamation', 'HAPANA') ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- ══ MALIPO YA TASLIMU ════════════════════════════════════ -->
        <div class="t5-card">
            <div class="t5-card-head">
                <div>
                    <h3><i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i> Rekodi malipo ya taslimu</h3>
                    <div class="t5-xs t5-dim" style="margin-top:4px">
                        Siku zinaongezwa <strong>juu ya</strong> mwisho uliopo, siyo kuanzia leo.
                    </div>
                </div>
            </div>

            <?php if (!$plans && $mteja['plan_id'] === null): ?>
                <div class="t5-card-body">
                    <div class="t5-empty" style="padding:var(--s-5) 0">
                        <div class="t5-empty-icon"><i class="fa-solid fa-tags" aria-hidden="true"></i></div>
                        <h3>Hakuna plan</h3>
                        <p>Bei na siku zinatoka kwenye plan. Tengeneza moja kwanza.</p>
                        <a class="t5-btn t5-btn-primary t5-btn-sm" href="ppp_profiles.php">Vifurushi</a>
                    </div>
                </div>
            <?php else: ?>
                <div class="t5-card-body">
                    <div class="t5-field t5-mb-0">
                        <label class="t5-label" for="c-plan">Plan anayolipia</label>
                        <select class="t5-select" id="c-plan" form="f-taslimu" name="plan_id">
                            <?php if ($mteja['plan_id'] !== null): ?>
                                <option value="0"><?= h($mteja['plan_jina']) ?> &mdash; plan yake ya sasa</option>
                            <?php endif; ?>
                            <?php foreach ($plans as $pl):
                                if ((int) $pl['id'] === (int) $mteja['plan_id']) continue;
                                $b = $pl['bei_ya_ofa'] ?? $pl['bei'];
                                $sk = $pl['mzunguko'] === 'custom'
                                    ? (int) $pl['siku'] : pppSikuZaMzunguko($pl['mzunguko']);
                            ?>
                                <option value="<?= (int) $pl['id'] ?>">
                                    <?= h($pl['jina']) ?> &mdash; <?= h(number_format((float) $b, 0)) ?>/= &middot; siku <?= (int) $sk ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="t5-hint">Bei na siku zinatoka hapa &mdash; haziandikwi kwa mkono.</div>
                    </div>
                </div>
                <div class="t5-card-foot">
                    <div class="t5-row-between t5-wrap">
                        <span class="t5-xs t5-dim" style="max-width:34ch">
                            <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
                            Kwa fedha uliyoshika mkononi. Malipo ya M-Pesa/Airtel
                            yanakamilika yenyewe yakithibitishwa na lango.
                        </span>
                        <button class="t5-btn t5-btn-primary" type="button"
                                data-t5-modal-open="m-taslimu">
                            <i class="fa-solid fa-check"></i> Rekodi malipo
                        </button>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ══ HISTORIA ═════════════════════════════════════════════════ -->
    <div class="t5-card">
        <div class="t5-card-head">
            <h3><i class="fa-solid fa-receipt" aria-hidden="true"></i> Historia ya malipo</h3>
        </div>

        <?php if (!$historia): ?>
            <div class="t5-card-body">
                <div class="t5-empty" style="padding:var(--s-5) 0">
                    <div class="t5-empty-icon"><i class="fa-solid fa-receipt" aria-hidden="true"></i></div>
                    <h3>Hakuna malipo bado</h3>
                    <p>Malipo ya kwanza yatakapoingia yataonekana hapa.</p>
                </div>
            </div>
        <?php else: ?>
        <div class="t5-table-scroll">
            <table class="t5-table t5-table-stack">
                <thead>
                    <tr>
                        <th><?= te('tarehe') ?></th><th class="t5-num">Kiasi</th><th class="t5-num">Siku</th>
                        <th>Njia</th><th>Hali</th><th>Mwisho ulifikia</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($historia as $hh):
                    $hb = [
                        'completed' => ['good',   'circle-check', 'imekamilika'],
                        'pending'   => ['warn',   'clock',        'inasubiri'],
                        'failed'    => ['danger', 'circle-xmark', 'hakulipa'],
                        'expired'   => ['muted',  'minus',        'imepitwa'],
                    ][$hh['hali']] ?? ['muted', 'question', $hh['hali']];
                    $ni_cash = str_starts_with((string) $hh['order_reference'], 'CASH-');
                ?>
                    <tr>
                        <td data-label="Tarehe" class="t5-mono t5-sm t5-dim">
                            <?= h(date('d/m/Y H:i', strtotime($hh['created_at']))) ?>
                        </td>
                        <td data-label="Kiasi" class="t5-num t5-mono">
                            <?= h(number_format((float) $hh['kiasi'], 0)) ?>/=
                        </td>
                        <td data-label="Siku" class="t5-num t5-mono t5-dim"><?= (int) $hh['siku'] ?></td>
                        <td data-label="Njia" class="t5-sm t5-dim">
                            <?= $ni_cash ? 'taslimu' : h($hh['njia']) ?>
                            <?php if (!empty($hh['payment_reference'])): ?>
                                <div class="t5-mono t5-xs"><?= h($hh['payment_reference']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Hali"><?= t5Badge($hb[0], $hb[1], $hb[2]) ?></td>
                        <td data-label="Mwisho ulifikia" class="t5-mono t5-sm t5-dim">
                            <?= $hh['paid_until_baada']
                                ? h(date('d/m/Y', strtotime($hh['paid_until_baada']))) : '&mdash;' ?>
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
// ══ MODAL: uthibitisho wa malipo ya taslimu ═══════════════════════════
// Modal, siyo confirm(). JS ikishindikana, confirm() HUTUMA bila
// kuuliza (fail-open); modal HAIFUNGUKI (fail-closed). Kitendo hiki
// kinaongeza SIKU na hakiwezi kurudishwa nyuma - fail-closed ndiyo
// sahihi.
$extra = '';
if ($mteja && ($plans || $mteja['plan_id'] !== null)) {
    ob_start(); ?>
    <div class="t5-modal" id="m-taslimu" hidden role="dialog" aria-modal="true"
         aria-labelledby="m-taslimu-t">
      <div class="t5-modal-box" style="max-width:420px">
        <div class="t5-modal-body">
          <div class="t5-row" style="align-items:flex-start;gap:var(--s-4)">
            <div class="t5-confirm-icon" style="background:var(--warn-soft);color:var(--warn)">
              <i class="fa-solid fa-money-bill-wave"></i>
            </div>
            <div>
              <h3 id="m-taslimu-t" class="t5-mb-3">Rekodi malipo haya?</h3>
              <p class="t5-sm t5-mb-0">
                Hii inaongeza siku <strong>mara moja</strong> na haiwezi
                kurudishwa nyuma hapa.
              </p>
            </div>
          </div>
        </div>
        <div class="t5-modal-foot">
          <button class="t5-btn" type="button" data-t5-modal-close><?= te('ghairi') ?></button>
          <form method="POST" id="f-taslimu" data-t5-lock style="display:inline">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="kitendo" value="malipo_taslimu">
            <input type="hidden" name="customer_id" value="<?= (int) $mteja_id ?>">
            <button class="t5-btn t5-btn-primary" type="submit">
              <span class="t5-btn-label">Rekodi</span>
            </button>
          </form>
        </div>
      </div>
    </div>
    <?php
    $extra = ob_get_clean();
}
t5Foot($extra);
?>
