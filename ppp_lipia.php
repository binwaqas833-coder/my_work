<?php
/**
 * ppp_lipia.php
 * -------------------------------------------------------------
 * Reseller anaanzisha malipo ya M-Pesa/Airtel kwa mteja wake wa
 * PPPoE. Ombi la USSD linafika kwenye simu ya MTEJA, mteja
 * anaingiza PIN, na webhook inaongeza siku.
 *
 * UKURASA HUU HAUONGEZI SIKU. Haujawahi na hautaweza - siku
 * zinaongezwa kwa webhook pekee (ona ppp_payment_helper.php).
 * Kitu chochote kinachoongeza siku bila uthibitisho wa lango
 * ndiyo kilichozalisha TSh 2.24M ya hewa kwenye retry_payment.php.
 *
 * Ukurasa huu unapoll hali kila sekunde 3. Poll HAIKAMILISHI
 * malipo - inauliza Snippe (pppAngaliaLango), na jibu la Snippe
 * ndilo uthibitisho. Hiyo ni kinga ya webhook ikipotea.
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
require_once 'ppp_payment_helper.php';
require_once 'layout.php';

$user_id = (int) $_SESSION['user_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$mteja_id = (int) ($_POST['customer_id'] ?? $_GET['id'] ?? 0);
$kosa = null; $ombi = null; $ni_nakala = false; $ujumbe = null;

// ── Mteja ──
$st = $conn->prepare(
    "SELECT c.*, p.jina AS profile_jina, p.rate_limit,
            pl.jina AS plan_jina, pl.bei, pl.bei_ya_ofa, pl.mzunguko, pl.siku AS plan_siku
       FROM ppp_customers c
       JOIN ppp_profiles p  ON p.id  = c.profile_id
  LEFT JOIN ppp_plans    pl ON pl.id = c.plan_id
      WHERE c.id = ? AND c.user_id = ? LIMIT 1");
$st->bind_param('ii', $mteja_id, $user_id);
$st->execute();
$mteja = $st->get_result()->fetch_assoc();
$st->close();

if ($mteja) {
    $st = $conn->prepare(
        "SELECT pl.id, pl.jina, pl.bei, pl.bei_ya_ofa, pl.mzunguko, pl.siku
           FROM ppp_plans pl
           JOIN ppp_profiles p ON p.id = pl.profile_id
          WHERE pl.user_id = ? AND p.router_id = ? AND pl.imewashwa = 1
       ORDER BY pl.mpangilio, pl.bei");
    $rid = (int) $mteja['router_id'];
    $st->bind_param('ii', $user_id, $rid);
    $st->execute();
    $plans = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
} else {
    $plans = [];
}

// ── POST: anzisha ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $mteja) {
    if (!isset($_POST['csrf_token'])
        || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        $kosa = 'Kipindi kimeisha. Jaribu tena.';
    } else {
        try {
            $r = pppAnzishaMalipo($conn, $user_id, $mteja_id,
                    (int) ($_POST['plan_id'] ?? 0),
                    (string) ($_POST['simu'] ?? ''));
            if ($r['ok']) {
                $ombi      = $r['ombi'];
                $ni_nakala = $r['nakala'];
                $ujumbe    = $r['kosa'];   // hapa ni taarifa, siyo kosa
            } else {
                $kosa = $r['kosa'];
            }
        } catch (Throwable $e) {
            $kosa = $e->getMessage();
            logSystemError($conn, 'ppp_lipia.php', $e->getMessage(),
                ['user_id' => $user_id, 'context' => ['customer_id' => $mteja_id]]);
        }
    }
}
?>
<?php
t5Head(
    $mteja ? ('Lipia: ' . $mteja['username']) : 'Mteja hajapatikana',
    'ppp_customers.php',
    $is_admin ?? false,
    $mteja ? [
        'sub' => '<span class="t5-mono">' . h($mteja['username']) . '</span>'
               . ($mteja['jina_kamili'] ? ' &middot; ' . h($mteja['jina_kamili']) : ''),
        'vitendo' => '<a class="t5-btn" href="ppp_customer.php?id=' . (int) $mteja_id . '">'
                   . '<i class="fa-solid fa-arrow-left"></i> Mteja</a>',
    ] : []
);
?>

<?php if (!$mteja): ?>
    <?php t5Empty('user-slash', 'Mteja hajapatikana',
        'Aidha hayupo, au si wako.',
        '<a class="t5-btn t5-btn-primary" href="ppp_customers.php">Rudi kwa wateja</a>',
        true); ?>

<?php elseif ($ombi !== null): ?>
    <!-- ══ INASUBIRI MALIPO ══════════════════════════════════════════ -->
    <?php if ($ni_nakala): ?>
        <?php t5Alert($ujumbe ?? 'Ombi lipo tayari.', 'warn'); ?>
    <?php elseif ($ujumbe): ?>
        <?php t5Alert($ujumbe, 'info'); ?>
    <?php endif; ?>

    <div class="t5-card" style="max-width:520px;margin:0 auto">
        <div class="t5-card-body" style="text-align:center;padding:var(--s-7) var(--s-5)">
            <div id="spinner" style="width:44px;height:44px;margin:0 auto var(--s-4);
                 border:3px solid var(--ink-200);border-top-color:var(--blue-600);
                 border-radius:50%;animation:t5-spin .9s linear infinite"></div>

            <h2 id="kichwa" style="margin-bottom:var(--s-3)">Ingiza PIN kwenye simu</h2>

            <p id="maelezo" class="t5-sm t5-dim" style="margin:0 auto;max-width:36ch">
                Tumetuma ombi la malipo kwenye simu
                <strong class="t5-mono"><?= h($ombi['simu']) ?></strong>.
                Mteja aingize PIN pale itakapoomba.
            </p>

            <div class="t5-xs t5-dim" style="margin-top:var(--s-5)">
                Usifunge ukurasa huu.<br>
                Rejea: <span class="t5-mono"><?= h($ombi['order_reference']) ?></span>
            </div>
        </div>
        <div class="t5-card-foot t5-xs t5-dim" style="text-align:center">
            TSh <?= h(number_format((float) $ombi['kiasi'], 0)) ?>
            &middot; siku <?= (int) $ombi['siku'] ?>
        </div>
    </div>

    <script>
    // MUDA WA KUSUBIRI: dakika 6 (120 x sekunde 3).
    //
    // Siyo namba ya kubahatisha. Tarehe 2026-09-04 webhook ya Snippe
    // ilifika DAKIKA 3:43 baada ya mteja kuanzisha malipo; ukurasa
    // ulikuwa umeshakata tamaa na kusema "muda umeisha" wakati pesa
    // ilikuwa imetoka. Mteja anayeingiza PIN polepole hapaswi
    // kuambiwa amekosa.
    const MALIPO_ID = <?= (int) $ombi['id'] ?>;
    const MAX_JARIBIO = 120;
    let jaribio = 0;

    const spinner = document.getElementById('spinner');
    const kichwa  = document.getElementById('kichwa');
    const maelezo = document.getElementById('maelezo');

    function imeisha(ni_ok, kichwa_txt, maelezo_txt) {
        spinner.style.display = 'none';
        kichwa.textContent = kichwa_txt;
        kichwa.style.color = ni_ok ? 'var(--good-ink)' : 'var(--danger-ink)';
        maelezo.innerHTML = maelezo_txt;
    }

    function angalia() {
        if (++jaribio > MAX_JARIBIO) {
            imeisha(false, 'Hatujapata jibu',
                'Malipo yanaweza kuwa bado yanakamilika. Angalia historia ya '
                + 'malipo ya mteja baada ya dakika chache - '
                + '<strong>usianzishe malipo mengine</strong>.');
            return;
        }
        fetch('ppp_malipo_status.php?id=' + MALIPO_ID, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.hali === 'completed') {
                    imeisha(true, 'Malipo yamekamilika',
                        'Siku zimeongezwa. Mwisho mpya: <strong>' + (d.paid_until || '-')
                        + '</strong>' + (d.onyo ? '<br><br>' + d.onyo : ''));
                    setTimeout(function () {
                        location.href = 'ppp_customer.php?id=<?= (int) $mteja_id ?>';
                    }, 2600);
                    return;
                }
                if (d.hali === 'failed') {
                    imeisha(false, 'Malipo hayakukamilika',
                        d.ujumbe || 'Mteja hakukamilisha malipo.');
                    return;
                }
                if (d.hali === 'duplicate') {
                    imeisha(true, 'Malipo yale yale',
                        'Siku ziliongezwa mara moja kwenye rekodi mwenzake. '
                        + 'Hakuna malipo ya pili.');
                    return;
                }
                setTimeout(angalia, 3000);
            })
            .catch(function () { setTimeout(angalia, 3000); });
    }
    setTimeout(angalia, 3000);
    </script>

<?php else: ?>
    <!-- ══ FOMU ══════════════════════════════════════════════════════ -->
    <?php t5Alert($kosa, 'danger'); ?>

    <?php if (!$plans && $mteja['plan_id'] === null): ?>
        <?php t5Empty('tags', 'Hakuna plan',
            'Bei na siku zinatoka kwenye plan - haziandikwi kwa mkono.',
            '<a class="t5-btn t5-btn-primary" href="ppp_profiles.php">Tengeneza plan</a>'); ?>
    <?php else: ?>

    <form method="POST" data-t5-lock>
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="customer_id" value="<?= (int) $mteja_id ?>">

        <div class="t5-card" style="max-width:640px">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-mobile-screen" aria-hidden="true"></i> <?= te('ppp_lipia_simu') ?></h3>
            </div>

            <div class="t5-card-body">
                <div class="t5-grid t5-grid-2">
                    <div class="t5-field t5-mb-0">
                        <label class="t5-label" for="l-plan">Plan anayolipia</label>
                        <select class="t5-select" id="l-plan" name="plan_id">
                            <?php if ($mteja['plan_id'] !== null): ?>
                                <option value="0"><?= h($mteja['plan_jina']) ?> &mdash; plan yake ya sasa</option>
                            <?php endif; ?>
                            <?php foreach ($plans as $pl):
                                if ((int) $pl['id'] === (int) $mteja['plan_id']) continue;
                                $b  = $pl['bei_ya_ofa'] ?? $pl['bei'];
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

                    <div class="t5-field t5-mb-0">
                        <label class="t5-label" for="l-simu">Namba ya kulipia</label>
                        <input class="t5-input" id="l-simu" name="simu"
                               value="<?= h($mteja['simu'] ?? '') ?>" placeholder="0712345678">
                        <div class="t5-hint">Vodacom, Tigo/Yas, Airtel au Halotel</div>
                    </div>
                </div>
            </div>

            <div class="t5-card-foot">
                <div class="t5-row-between t5-wrap">
                    <span class="t5-xs t5-dim" style="max-width:38ch">
                        <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
                        Siku zinaongezwa <strong>pale lango linapothibitisha malipo</strong>
                        &mdash; siyo hapa.
                    </span>
                    <span class="t5-row">
                        <a class="t5-btn" href="ppp_customer.php?id=<?= (int) $mteja_id ?>"><?= te('acha') ?></a>
                        <button class="t5-btn t5-btn-primary" type="submit">
                            <span class="t5-btn-label">
                                <i class="fa-solid fa-paper-plane"></i> Tuma ombi
                            </span>
                        </button>
                    </span>
                </div>
            </div>
        </div>
    </form>
    <?php endif; ?>
<?php endif; ?>

<?php t5Foot(); ?>
