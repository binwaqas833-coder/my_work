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
require_once 'routeros_api.class.php';
require_once 'error_logger.php';
require_once 'mikrotik_helper.php';
require_once 'router_safety.php';
require_once 'ppp_helper.php';
require_once 'ppp_payment_helper.php';
require_once 'ppp_ui.php';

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
<?php pppHead($mteja ? ('Lipia: ' . $mteja['username']) : 'Mteja hajapatikana'); ?>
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

<?php elseif ($ombi !== null): ?>
    <!-- ══ INASUBIRI MALIPO ══ -->
    <div class="card head">
        <div>
            <h1><i class="fas fa-mobile-screen"></i>Inasubiri malipo</h1>
            <div class="sub">
                <span class="mono"><?= h($mteja['username']) ?></span> ·
                TSh <?= number_format((float) $ombi['kiasi'], 0) ?> ·
                siku <?= (int) $ombi['siku'] ?>
            </div>
        </div>
        <a href="ppp_customer.php?id=<?= (int) $mteja_id ?>" class="btn">
            <i class="fas fa-arrow-left"></i> Mteja
        </a>
    </div>

    <?php if ($ni_nakala): ?>
        <div class="toast t-tahadhari">
            <i class="fas fa-triangle-exclamation"></i>
            <div><?= h($ujumbe ?? 'Ombi lipo tayari.') ?></div>
        </div>
    <?php elseif ($ujumbe): ?>
        <div class="toast t-tahadhari">
            <i class="fas fa-circle-info"></i><div><?= h($ujumbe) ?></div>
        </div>
    <?php endif; ?>

    <div class="card" style="text-align:center;padding:34px 24px;" id="kadi">
        <div id="spinner" style="width:46px;height:46px;border:4px solid rgba(255,255,255,.18);
             border-top-color:var(--accent);border-radius:50%;margin:0 auto 18px;
             animation:zungusha .9s linear infinite;"></div>
        <h1 id="kichwa" style="font-size:1.15rem;margin-bottom:10px;">Ingiza PIN kwenye simu</h1>
        <p id="maelezo" style="color:var(--text-dim);font-size:.9rem;line-height:1.6;">
            Tumetuma ombi la malipo kwenye simu
            <strong class="mono"><?= h($ombi['simu']) ?></strong>.
            Mteja aingize PIN pale itakapoomba.
        </p>
        <p style="color:var(--text-muted);font-size:.78rem;margin-top:16px;">
            Usifunge ukurasa huu. Rejea:
            <span class="mono"><?= h($ombi['order_reference']) ?></span>
        </p>
    </div>

    <style>@keyframes zungusha{to{transform:rotate(360deg);}}</style>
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
        kichwa.style.color = ni_ok ? 'var(--accent)' : 'var(--red)';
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
    <!-- ══ FOMU ══ -->
    <div class="card head">
        <div>
            <h1><i class="fas fa-mobile-screen"></i>Lipia kwa simu</h1>
            <div class="sub">
                <span class="mono"><?= h($mteja['username']) ?></span>
                <?php if ($mteja['jina_kamili']): ?> · <?= h($mteja['jina_kamili']) ?><?php endif; ?>
            </div>
        </div>
        <a href="ppp_customer.php?id=<?= (int) $mteja_id ?>" class="btn">
            <i class="fas fa-arrow-left"></i> Mteja
        </a>
    </div>

    <?php if ($kosa): ?>
        <div class="toast t-kosa">
            <i class="fas fa-circle-exclamation"></i><div><?= h($kosa) ?></div>
        </div>
    <?php endif; ?>

    <?php if (!$plans && $mteja['plan_id'] === null): ?>
        <div class="card empty">
            <i class="fas fa-tags"></i>
            <strong>Hakuna plan</strong>
            Bei na siku zinatoka kwenye plan - haziandikwi kwa mkono.
            <div style="margin-top:14px;">
                <a href="ppp_profiles.php" class="btn btn-main">Tengeneza plan</a>
            </div>
        </div>
    <?php else: ?>
    <form method="POST" class="card">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="customer_id" value="<?= (int) $mteja_id ?>">
        <div class="grid2">
            <div>
                <label>Plan anayolipia</label>
                <select name="plan_id">
                    <?php if ($mteja['plan_id'] !== null): ?>
                        <option value="0"><?= h($mteja['plan_jina']) ?> — plan yake ya sasa</option>
                    <?php endif; ?>
                    <?php foreach ($plans as $pl):
                        if ((int) $pl['id'] === (int) $mteja['plan_id']) continue;
                        $b = $pl['bei_ya_ofa'] ?? $pl['bei'];
                        $sk = $pl['mzunguko'] === 'custom'
                            ? (int) $pl['siku'] : pppSikuZaMzunguko($pl['mzunguko']);
                    ?>
                        <option value="<?= (int) $pl['id'] ?>">
                            <?= h($pl['jina']) ?> — <?= number_format((float) $b, 0) ?>/= · siku <?= $sk ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="hint">Bei na siku zinatoka hapa</div>
            </div>
            <div>
                <label>Namba ya kulipia</label>
                <input name="simu" value="<?= h($mteja['simu'] ?? '') ?>" placeholder="0712345678">
                <div class="hint">Vodacom, Tigo/Yas, Airtel au Halotel</div>
            </div>
        </div>
        <div style="display:flex;gap:9px;margin-top:18px;justify-content:flex-end;">
            <a href="ppp_customer.php?id=<?= (int) $mteja_id ?>" class="btn">Acha</a>
            <button type="submit" class="btn btn-main">
                <i class="fas fa-paper-plane"></i> Tuma ombi la malipo
            </button>
        </div>
        <div class="hint" style="margin-top:14px;">
            <i class="fas fa-shield-halved"></i>
            Ombi linakwenda kwenye simu ya mteja. Siku zinaongezwa
            <strong>pale lango linapothibitisha malipo</strong> - siyo hapa.
        </div>
    </form>
    <?php endif; ?>
<?php endif; ?>

</div>
</body>
</html>
