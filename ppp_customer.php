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
require_once 'routeros_api.class.php';
require_once 'error_logger.php';
require_once 'mikrotik_helper.php';
require_once 'router_safety.php';
require_once 'ppp_helper.php';
require_once 'ppp_ui.php';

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

function pppApi3($conn, int $user_id, int $router_id)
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
                $API = pppApi3($conn, $user_id, (int)$mteja['router_id']);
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
<?php pppHead($mteja ? ('Mteja: ' . $mteja['username']) : 'Mteja hajapatikana'); ?>
<body>
<div class="wrap">

<?php if (!$mteja): ?>
    <div class="card empty">
        <i class="fas fa-user-slash"></i>
        <strong>Mteja hajapatikana</strong>
        Aidha hayupo, au si wako.
        <div style="margin-top:14px;">
            <a href="ppp_customers.php" class="btn btn-main">Rudi kwa wateja</a>
        </div>
    </div>
<?php else:
    $imeisha = pppAmeisha($mteja['paid_until']);
    $siku_b  = sikuZilizobaki($mteja['paid_until']);
    [$cls, $ic, $lbl] = pppBejiYaHali($mteja['hali']);
?>
    <div class="card head">
        <div>
            <h1><i class="fas fa-user"></i><span class="mono"><?= h($mteja['username']) ?></span></h1>
            <div class="sub">
                <?= h($mteja['jina_kamili'] ?: 'bila jina kamili') ?>
                <?php if ($mteja['simu']): ?> · <?= h($mteja['simu']) ?><?php endif; ?>
                · <?= h($mteja['router_label'] ?: $mteja['mikrotik_ip']) ?>
            </div>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
            <span class="pill <?= $cls ?>"><i class="fas fa-<?= $ic ?>"></i><?= h($lbl) ?></span>
            <a href="ppp_customers.php" class="btn"><i class="fas fa-arrow-left"></i> Wateja</a>
        </div>
    </div>

    <?php if ($toast): ?>
        <div class="toast t-<?= h($toast_ni) ?>">
            <i class="fas fa-<?= $toast_ni === 'ok' ? 'circle-check'
                : ($toast_ni === 'kosa' ? 'circle-exclamation' : 'triangle-exclamation') ?>"></i>
            <div><?= h($toast) ?></div>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="stats">
            <div class="stat <?= $imeisha ? 'bad' : ($siku_b !== null && $siku_b <= 3 ? 'warn' : 'good') ?>">
                <div class="n"><?= $mteja['paid_until'] === null ? '∞' : (int)$siku_b ?></div>
                <div class="l"><?= $imeisha ? 'Siku zilizopita' : 'Siku zilizobaki' ?></div>
            </div>
            <div class="stat">
                <div class="n" style="font-size:1.1rem;">
                    <?= $mteja['paid_until'] === null ? '—'
                        : h(date('d/m/Y', strtotime($mteja['paid_until']))) ?>
                </div>
                <div class="l">Mwisho wa malipo</div>
            </div>
            <div class="stat">
                <div class="n" style="font-size:1.1rem;"><?= number_format($jumla_kulipwa, 0) ?></div>
                <div class="l">Jumla aliyolipa</div>
            </div>
            <div class="stat"><div class="n"><?= $idadi_malipo ?></div><div class="l">Malipo</div></div>
        </div>
    </div>

    <div class="card">
        <h1 style="font-size:1.05rem;margin-bottom:14px;"><i class="fas fa-circle-info"></i>Maelezo</h1>
        <div class="grid2">
            <?php
            $kasi = $mteja['rate_limit'] ?: $mteja['profile_jina'];
            $bei_sasa = pppBeiYaMteja(
                $mteja['bei_maalum'] === null ? null : (float)$mteja['bei_maalum'],
                $mteja['bei_ya_ofa'] === null ? null : (float)$mteja['bei_ya_ofa'],
                $mteja['plan_bei'] === null ? null : (float)$mteja['plan_bei']);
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
                'MAC (caller-id)' => $mteja['mac_address'] ?: 'hana - anaweza kutumia kifaa chochote',
                'Mahali'          => $mteja['anwani'] ?: '—',
                'Barua pepe'      => $mteja['barua_pepe'] ?: '—',
                'Ameandikwa routerni' => ((int)$mteja['imesawazishwa'] === 1) ? 'ndiyo' : 'HAPANA',
                'Aliandikishwa'   => date('d/m/Y', strtotime($mteja['created_at'])),
            ];
            foreach ($safu as $k => $v): ?>
                <div>
                    <label><?= h($k) ?></label>
                    <div style="font-size:.9rem;"><?= h($v) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ══ MALIPO MAPYA ══ -->
    <div class="card">
        <div class="head" style="margin-bottom:14px;">
            <div>
                <h1 style="font-size:1.05rem;"><i class="fas fa-money-bill-wave"></i>Rekodi malipo ya taslimu</h1>
                <div class="sub">
                    Siku zinaongezwa <strong>juu ya</strong> mwisho uliopo, siyo kuanzia leo.
                </div>
            </div>
        </div>

        <?php if (!$plans && $mteja['plan_id'] === null): ?>
            <div class="empty" style="padding:22px;">
                <i class="fas fa-tags"></i>
                <strong>Hakuna plan</strong>
                Bei na siku zinatoka kwenye plan. Tengeneza moja kwanza.
                <div style="margin-top:12px;">
                    <a href="ppp_profiles.php" class="btn btn-main btn-sm">Vifurushi</a>
                </div>
            </div>
        <?php else: ?>
        <form method="POST" onsubmit="return confirm('Rekodi malipo haya? Hii inaongeza siku mara moja na haiwezi kurudishwa nyuma hapa.');">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="kitendo" value="malipo_taslimu">
            <input type="hidden" name="customer_id" value="<?= (int)$mteja_id ?>">
            <div class="grid2">
                <div>
                    <label>Plan anayolipia</label>
                    <select name="plan_id">
                        <?php if ($mteja['plan_id'] !== null): ?>
                            <option value="0">
                                <?= h($mteja['plan_jina']) ?> — plan yake ya sasa
                            </option>
                        <?php endif; ?>
                        <?php foreach ($plans as $pl):
                            if ((int)$pl['id'] === (int)$mteja['plan_id']) continue;
                            $b = $pl['bei_ya_ofa'] ?? $pl['bei'];
                            $s = $pl['mzunguko'] === 'custom'
                                ? (int)$pl['siku'] : pppSikuZaMzunguko($pl['mzunguko']);
                        ?>
                            <option value="<?= (int)$pl['id'] ?>">
                                <?= h($pl['jina']) ?> — <?= number_format((float)$b, 0) ?>/= · siku <?= $s ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="hint">Bei na siku zinatoka hapa - haziandikwi kwa mkono</div>
                </div>
                <div style="display:flex;align-items:flex-end;">
                    <button type="submit" class="btn btn-main" style="width:100%;justify-content:center;">
                        <i class="fas fa-check"></i> Rekodi malipo
                    </button>
                </div>
            </div>
            <div class="hint" style="margin-top:12px;">
                <i class="fas fa-shield-halved"></i>
                Hii ni kwa fedha uliyoshika mkononi. Malipo ya M-Pesa/Airtel
                yanakamilika yenyewe yakithibitishwa na lango - hayarekodiwi hapa.
            </div>
        </form>
        <?php endif; ?>
    </div>

    <!-- ══ HISTORIA ══ -->
    <div class="card">
        <h1 style="font-size:1.05rem;margin-bottom:14px;">
            <i class="fas fa-receipt"></i>Historia ya malipo
        </h1>
        <?php if (!$historia): ?>
            <div class="empty" style="padding:22px;">
                <i class="fas fa-receipt"></i>
                <strong>Hakuna malipo bado</strong>
            </div>
        <?php else: ?>
        <div class="scroll">
        <table>
            <thead><tr>
                <th>Tarehe</th><th>Kiasi</th><th>Siku</th>
                <th class="hide-sm">Njia</th><th>Hali</th><th class="hide-sm">Mwisho ulifikia</th>
            </tr></thead>
            <tbody>
            <?php foreach ($historia as $hh):
                $hali_cls = [
                    'completed' => 'p-active', 'pending' => 'p-sync',
                    'failed'    => 'p-exp',    'expired' => 'p-dis',
                ][$hh['hali']] ?? 'p-dis';
                $hali_sw = [
                    'completed' => 'imekamilika', 'pending' => 'inasubiri',
                    'failed'    => 'hakulipa',    'expired' => 'imepitwa',
                ][$hh['hali']] ?? $hh['hali'];
                $ni_cash = str_starts_with((string)$hh['order_reference'], 'CASH-');
            ?>
                <tr>
                    <td class="mono dim"><?= h(date('d/m/Y H:i', strtotime($hh['created_at']))) ?></td>
                    <td class="mono"><?= number_format((float)$hh['kiasi'], 0) ?>/=</td>
                    <td class="mono dim"><?= (int)$hh['siku'] ?></td>
                    <td class="hide-sm dim">
                        <?= $ni_cash ? 'taslimu' : h($hh['njia']) ?>
                        <?php if (!empty($hh['payment_reference'])): ?>
                            <div class="mono muted" style="font-size:.68rem;">
                                <?= h($hh['payment_reference']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td><span class="pill <?= $hali_cls ?>"><?= h($hali_sw) ?></span></td>
                    <td class="hide-sm mono dim">
                        <?= $hh['paid_until_baada']
                            ? h(date('d/m/Y', strtotime($hh['paid_until_baada']))) : '—' ?>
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
</body>
</html>
