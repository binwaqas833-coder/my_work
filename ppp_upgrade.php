<?php
/**
 * ppp_upgrade.php
 * -------------------------------------------------------------
 * Ukurasa anaofika reseller asiye na plan inayofungua PPPoE.
 *
 * KWA NINI SIYO 403 TUPU: mtu aliyefika hapa hakuiba kitu - alibofya
 * kiungo cha zamani, au alihifadhi bookmark, au kasikia kuhusu PPPoE
 * na akajaribu. Ukurasa wa "umekataliwa" unamfukuza. Huu unamweleza
 * kipengele ni nini na unampa njia ya kukifungua.
 *
 * Ukurasa huu HAUNA lango - ndiyo mahali lango linapompeleka mtu.
 * Lakini bado unahitaji kuingia (auth_check.php), na endapo reseller
 * ANASTAHILI PPPoE tunamrudisha kwenye kipengele chenyewe badala ya
 * kumwonyesha tangazo la kununua kitu alichonacho tayari.
 */
session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'subscription_helper.php';
require_once 'layout.php';

$user_id  = (int) $_SESSION['user_id'];
$is_admin = (($_SESSION['role'] ?? '') === 'admin');

// Tayari anastahili? Basi hakuna la kumuuzia.
if (pppoeInaruhusiwa($conn, $user_id, $is_admin)) {
    header('Location: ppp_customers.php');
    exit();
}

$hali = getSubscriptionStatus($conn, $user_id);

// Plan zinazofungua PPPoE, moja kwa moja kutoka database - ili bei
// ionekane sahihi bila kubadilisha kodi hii kila bei inapopanda.
$zinazofungua = [];
try {
    if (_pppoeSafuIpo($conn)) {
        $r = $conn->query(
            "SELECT plan_name, price, max_routers
               FROM subscription_plans
              WHERE has_pppoe = 1 AND is_active = 1
              ORDER BY price ASC"
        );
        if ($r) $zinazofungua = $r->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    $zinazofungua = [];
}

t5Head(t('ppp_upg_kichwa'), 'ppp_upgrade.php', $is_admin, [
    'sub' => t('ppp_upg_sub'),
]);
?>

<div class="t5-card t5-upsell">
    <div class="t5-upsell-head">
        <div class="t5-upsell-icon" aria-hidden="true">
            <i class="fa-solid fa-users-rectangle"></i>
        </div>
        <h2 class="t5-upsell-title"><?= te('ppp_upg_kichwa') ?></h2>
        <p class="t5-upsell-sub"><?= te('ppp_upg_maelezo') ?></p>
    </div>

    <ul class="t5-upsell-list">
        <li><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= te('ppp_upg_f1') ?></li>
        <li><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= te('ppp_upg_f2') ?></li>
        <li><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= te('ppp_upg_f3') ?></li>
        <li><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?= te('ppp_upg_f4') ?></li>
    </ul>

    <?php if ($zinazofungua): ?>
        <div class="t5-upsell-plans">
            <?php foreach ($zinazofungua as $p): ?>
                <div class="t5-upsell-plan">
                    <div class="t5-upsell-plan-name"><?= h($p['plan_name']) ?></div>
                    <div class="t5-upsell-plan-price">
                        TSh <?= number_format((float) $p['price']) ?><span>/<?= te('ppp_upg_mwaka') ?></span>
                    </div>
                    <div class="t5-upsell-plan-meta">
                        <?= (int) $p['max_routers'] ?> <?= te('ppp_upg_routers') ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="t5-upsell-now">
        <?= te('ppp_upg_sasa') ?>
        <b><?= h($hali['plan_name'] ?? t('ppp_upg_hakuna_plan')) ?></b>
    </div>

    <div class="t5-upsell-actions">
        <a class="t5-btn t5-btn-primary" href="subscribe.php">
            <i class="fa-solid fa-arrow-up-right-dots" aria-hidden="true"></i>
            <?= te('ppp_upg_boresha') ?>
        </a>
        <a class="t5-btn" href="user_dashboard.php"><?= te('ppp_upg_rudi') ?></a>
    </div>
</div>

<?php t5Foot(); ?>
