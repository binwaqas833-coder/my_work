<?php
/**
 * subscribe.php
 * -------------------------------------------------------------
 * Reseller anaona hali yake ya sasa (trial/active/grace/expired) na
 * anachagua/analipia plan (Tech Solo/Pro/Max). Kubofya "Lipia Sasa"
 * kunapeleka kwenye start_subscription_payment.php (STK Push - MOCK).
 * -------------------------------------------------------------
 */
session_start();
include 'login_signup.php';
require_once 'subscription_helper.php';
require_once 'layout.php';   // mpangilio wa pamoja

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$my_id = (int)$_SESSION['user_id'];
$sub   = getSubscriptionStatus($conn, $my_id);

$plans = $conn->query("SELECT * FROM subscription_plans WHERE is_active=1 ORDER BY price ASC")->fetch_all(MYSQLI_ASSOC);
?>
<?php
// Mwonekano: mpangilio wa pamoja (assets/tech5g.css).
// Markup ya ndani imebaki ILE ILE - assets/tech5g-bridge.css
// inaipaka kwa muundo mpya. Ona kichwa cha faili hiyo.
t5Head(t('nav_usajili'), 'subscribe.php', $is_admin ?? false, [
    'css' => ['assets/tech5g-bridge.css'],
]);
?>
<div class="wrap">

<div class="topnav">
    <h1>💳 Lipia Plan Yako</h1>
    <a class="back-btn" href="user_dashboard.php">← Rudi Dashboard</a>
</div>

<?php if ($sub['status'] === 'trial'): ?>
    <div class="status-banner trial">
        🎁 Uko kwenye <b>Trial ya Bure</b> — inaisha <?php echo date('d M Y', strtotime($sub['expires_at'])); ?>.
        Chagua plan hapa chini kuendelea baada ya hapo.
    </div>
<?php elseif ($sub['status'] === 'active'): ?>
    <div class="status-banner active">
        ✅ Una plan <b><?php echo htmlspecialchars($sub['plan_name']); ?></b> inayotumika hadi <?php echo date('d M Y', strtotime($sub['expires_at'])); ?>.
    </div>
<?php elseif ($sub['status'] === 'grace'): ?>
    <div class="status-banner grace">
        ⚠️ Plan yako imeisha muda — uko kwenye siku za onyo hadi <?php echo date('d M Y', strtotime($sub['grace_until'])); ?>.
        Lipia sasa ili usipoteze access ya dashboard yako.
    </div>
<?php elseif ($sub['status'] === 'expired'): ?>
    <div class="status-banner expired">
        🚫 Plan yako imeisha. Lipia hapa chini ili kupata access ya dashboard yako tena.
        (Routers zako zinaendelea kufanya kazi kwa wateja wako wakati huu.)
    </div>
<?php endif; ?>

<div class="plans-grid">
<?php foreach ($plans as $p): ?>
    <div class="plan-card">
        <div class="plan-name"><?php echo htmlspecialchars($p['plan_name']); ?></div>
        <div class="plan-price">Tsh <?php echo number_format($p['price']); ?><span>/mwaka</span></div>
        <div class="plan-routers"><?php echo (int)$p['max_routers']; ?> router(s)</div>
        <form method="POST" action="start_subscription_payment.php">
            <input type="hidden" name="plan_id" value="<?php echo (int)$p['id']; ?>">
            <input type="tel" name="phone" placeholder="07XXXXXXXX" required>
            <button type="submit" class="btn">Lipia Sasa</button>
        </form>
    </div>
<?php endforeach; ?>
</div>

</div>
<?php t5Foot(); ?>
