<?php
session_start();
include 'login_signup.php';
require_once 'routeros_api.class.php';
require_once 'layout.php';   // mpangilio wa pamoja
require_once 'mikrotik_helper.php';     // helper mpya (mysqli version)
require_once 'subscription_helper.php'; // startTrialSubscription(), n.k.
require_once 'payout_helper.php';       // sendPayoutToGateway() - kutoa pesa Snippe

// ── SESSION TIMEOUT (dakika 15) ──
$timeout = 900;
if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
    session_unset(); session_destroy();
    header("Location: index.php?msg=Session yako imeisha.");
    exit();
}
$_SESSION['last_activity'] = time();

// ── LINDA UKURASA ──
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit();
}

// ── CSRF TOKEN ──
// Ukurasa huu unaidhinisha malipo, unafuta watumiaji na unapandisha watu kuwa
// admin - vitendo vyenye madhara makubwa kuliko ukurasa mwingine wowote, lakini
// haukuwa na ulinzi wa CSRF hata kidogo. Tovuti nyingine yoyote ambayo admin
// ameifungua ingeweza kutuma POST hapa kwa cookie yake na kuidhinisha payout.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── AJAX ACTIONS (POST) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');

    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        echo json_encode(['status' => 'error', 'msg' => 'Ombi hili si salama (CSRF). Refresh ukurasa ujaribu tena.']);
        exit();
    }

    $action = $_POST['ajax_action'];
    $id     = intval($_POST['id'] ?? 0);

    if ($action === 'approve') {
        $check = mysqli_query($conn, "SELECT status FROM users WHERE id=$id");
        $row   = mysqli_fetch_assoc($check);
        if ($row['status'] === 'pending_reset') {
            mysqli_query($conn, "UPDATE users SET password=pending_password, pending_password=NULL, status='approved' WHERE id=$id");
            echo json_encode(['status'=>'success', 'msg'=>'Password Reset imeidhinishwa! ✅']);
        } else {
            mysqli_query($conn, "UPDATE users SET status='approved' WHERE id=$id");
            // ── Anzisha trial ya siku 7 (MARA MOJA TU - haitokei tena kama tayari ana subscription) ──
            startTrialSubscription($conn, $id);
            echo json_encode(['status'=>'success', 'msg'=>'Mtumiaji amekubaliwa na trial ya siku 7 imeanzishwa! ✅']);
        }
    } elseif ($action === 'make_admin') {
        mysqli_query($conn, "UPDATE users SET role='admin' WHERE id=$id");
        echo json_encode(['status'=>'success', 'msg'=>'Mtumiaji amekuwa Admin! 🎉']);
    } elseif ($action === 'delete') {
        mysqli_query($conn, "DELETE FROM users WHERE id=$id");
        echo json_encode(['status'=>'success', 'msg'=>'Mtumiaji amefutwa.']);
    
    // ── SUBSCRIPTION PLAN: TENGENEZA MPYA ──
    // Awali admin angeweza KUHARIRI plans zilizopo tu, hakukuwa na njia yoyote
    // ya kuunda plan mpya. Kwenye usakinishaji mpya jedwali la subscription_plans
    // huwa TUPU, hivyo kila reseller alibaki kwenye trial (router 1 tu) na
    // hakukuwa na plan yoyote ya ku-upgrade - ndiyo sababu hakuna aliyeweza
    // kuongeza router ya pili au ya tatu.
    } elseif ($action === 'add_plan') {
        $plan_name   = trim($_POST['plan_name'] ?? '');
        $price       = (float)($_POST['price'] ?? 0);
        $max_routers = (int)($_POST['max_routers'] ?? 0);
        $is_active   = isset($_POST['is_active']) && $_POST['is_active'] == '1' ? 1 : 0;

        if ($plan_name === '' || $price <= 0 || $max_routers <= 0) {
            echo json_encode(['status' => 'error', 'msg' => 'Jaza jina, bei (>0) na idadi ya routers (>0).']);
            exit();
        }
        if (mb_strlen($plan_name) > 50) {
            echo json_encode(['status' => 'error', 'msg' => 'Jina la plan ni refu kupita kiasi (herufi 50).']);
            exit();
        }

        $dup = $conn->prepare("SELECT id FROM subscription_plans WHERE plan_name = ? LIMIT 1");
        $dup->bind_param("s", $plan_name);
        $dup->execute();
        $exists = $dup->get_result()->num_rows > 0;
        $dup->close();
        if ($exists) {
            echo json_encode(['status' => 'error', 'msg' => 'Plan yenye jina hilo tayari ipo.']);
            exit();
        }

        $ins = $conn->prepare("INSERT INTO subscription_plans (plan_name, max_routers, price, is_active) VALUES (?, ?, ?, ?)");
        $ins->bind_param("sidi", $plan_name, $max_routers, $price, $is_active);
        if ($ins->execute()) {
            echo json_encode(['status' => 'success', 'msg' => 'Plan mpya imetengenezwa! 🎉', 'id' => $ins->insert_id]);
        } else {
            echo json_encode(['status' => 'error', 'msg' => 'Imeshindikana kuhifadhi plan.']);
        }
        $ins->close();

    // ── SUBSCRIPTION PLAN UPDATE ──
    } elseif ($action === 'update_plan') {
        $plan_name   = trim($_POST['plan_name'] ?? '');
        $price       = (float)($_POST['price'] ?? 0);
        $max_routers = (int)($_POST['max_routers'] ?? 0);
        $is_active   = isset($_POST['is_active']) && $_POST['is_active'] == '1' ? 1 : 0;

        if ($plan_name === '' || $price <= 0 || $max_routers <= 0) {
            echo json_encode(['status' => 'error', 'msg' => 'Jaza jina, bei (>0) na idadi ya routers (>0).']);
            exit();
        }
        if (mb_strlen($plan_name) > 50) {
            echo json_encode(['status' => 'error', 'msg' => 'Jina la plan ni refu kupita kiasi (herufi 50).']);
            exit();
        }

        $dup = $conn->prepare("SELECT id FROM subscription_plans WHERE plan_name = ? AND id != ? LIMIT 1");
        $dup->bind_param("si", $plan_name, $id);
        $dup->execute();
        $exists = $dup->get_result()->num_rows > 0;
        $dup->close();
        if ($exists) {
            echo json_encode(['status' => 'error', 'msg' => 'Plan yenye jina hilo tayari ipo.']);
            exit();
        }

        $up = $conn->prepare("UPDATE subscription_plans SET plan_name=?, price=?, max_routers=?, is_active=? WHERE id=?");
        $up->bind_param("sdiii", $plan_name, $price, $max_routers, $is_active, $id);
        if ($up->execute()) {
            echo json_encode(['status' => 'success', 'msg' => 'Plan imesasishwa! 🎉', 'plan_name' => $plan_name, 'price' => number_format($price), 'max_routers' => $max_routers]);
        } else {
            echo json_encode(['status' => 'error', 'msg' => 'Imeshindikana kuhifadhi.']);
        }
        $up->close();

    // ── PAYOUT ACTIONS ──
    } elseif ($action === 'payout_approve') {
        $stmt_user = mysqli_prepare($conn, "
            SELECT u.email, u.username, p.amount
            FROM payout_requests p
            JOIN users u ON p.user_id = u.id
            WHERE p.id = ? AND p.status = 'pending'
        ");
        mysqli_stmt_bind_param($stmt_user, "i", $id);
        mysqli_stmt_execute($stmt_user);
        $reseller = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt_user));
        mysqli_stmt_close($stmt_user);

        if ($reseller) {
            // Ituma KWELI kwenye Snippe. sendPayoutToGateway() ndiyo inayodai
            // ombi kwa njia ya atomic, hivyo bofya-mara-mbili hakuwezi kutuma
            // malipo mawili. Salio lilishakatwa wakati reseller aliomba.
            $po = sendPayoutToGateway($conn, (int)$id, (int)$_SESSION['user_id']);

            if ($po['ok']) {
                // Barua pepe YA UKWELI: pesa BADO haijathibitishwa kufika.
                // Snippe wanachakata kwanza; snippe_webhook.php / poll_payouts.php
                // ndizo zinazothibitisha. Awali ujumbe ulisema "malipo yamekamilika"
                // jambo ambalo halikuwa kweli hata kabla ya API kuunganishwa.
                $email_sent = false;
                if (!empty($reseller['email'])) {
                    require_once __DIR__ . '/email_helper.php';

                    $subject = "Ombi Lako la Cash Out Limeidhinishwa ✅";
                    $msg = "Habari <strong>" . htmlspecialchars($reseller['username'], ENT_QUOTES) . "</strong>,<br><br>" .
                           "Ombi lako la Cash Out la <strong>TSh " . number_format($reseller['amount'], 2) . "</strong> " .
                           "limeidhinishwa na limepelekwa kwenye mfumo wa malipo.<br><br>" .
                           "Pesa itaingia kwenye namba yako ya simu muda mfupi ujao. " .
                           "Utapokea taarifa nyingine pindi itakapokamilika.<br><br>" .
                           "Asante kwa kuendelea kufanya kazi na Tech 5G!";

                    $email_sent = sendStatusEmail($reseller['email'], $reseller['username'], $subject, $msg);
                }

                echo json_encode([
                    'status' => 'success',
                    'msg'    => $po['message']
                              . ($email_sent ? ' Barua pepe imetumwa.' : ' (barua pepe haikutumwa)'),
                    'email_sent' => $email_sent,
                ]);
            } else {
                echo json_encode(['status' => 'error', 'msg' => $po['message']]);
            }
        } else {
            echo json_encode(['status'=>'error', 'msg'=>'Ombi halijapatikana au tayari lilishachakatwa.']);
        }

    } elseif ($action === 'payout_reject') {
        $stmt_get = mysqli_prepare($conn, "
            SELECT p.user_id, p.amount, u.email, u.username
            FROM payout_requests p
            JOIN users u ON p.user_id = u.id
            WHERE p.id = ? AND p.status = 'pending'
        ");
        mysqli_stmt_bind_param($stmt_get, "i", $id);
        mysqli_stmt_execute($stmt_get);
        $res = mysqli_stmt_get_result($stmt_get);
        $p_data = mysqli_fetch_assoc($res);
        mysqli_stmt_close($stmt_get);

        if ($p_data) {
            $p_user_id = (int)$p_data['user_id'];
            $p_amount  = (float)$p_data['amount'];

            try {
                // Tumia refundPayout() ya payout_helper.php badala ya kurudisha
                // salio kwa mkono hapa. Toleo la awali lilifanya
                // "UPDATE ... SET status='rejected'" bila kuangalia tena hali
                // wala kushika row (FOR UPDATE), hivyo mibofyo miwili ya haraka
                // ilipitisha SELECT mara mbili na salio likaongezwa MARA MBILI.
                // refundPayout() inashika row na kukataa ombi lililokwisha fika mwisho.
                $refunded = refundPayout($conn, (int)$id, 'rejected', 'Imekataliwa na Admin.');

                if (!$refunded) {
                    echo json_encode(['status' => 'error', 'msg' => 'Ombi lilishachakatwa tayari.']);
                    exit();
                }

                $email_sent = false;
                if (!empty($p_data['email'])) {
                    require_once __DIR__ . '/email_helper.php';

                    $subject = "Taarifa ya Ombi la Cash Out 🔄";
                    $msg = "Habari <strong>" . htmlspecialchars($p_data['username'], ENT_QUOTES) . "</strong>,<br><br>" .
                           "Ombi lako la Cash Out la <strong>TSh " . number_format($p_amount, 2) . "</strong> limekataliwa.<br>" .
                           "Kiasi hiki cha TSh " . number_format($p_amount, 2) . " kimerudishwa kwenye salio lako la reseller.<br><br>" .
                           "Tafadhali mawasiliana na Admin kwa maelezo zaidi.";

                    $email_sent = sendStatusEmail($p_data['email'], $p_data['username'], $subject, $msg);
                }

                $final_msg = $email_sent
                    ? ('Ombi limekataliwa, TSh ' . number_format($p_amount, 2) . ' imerejeshwa na Email imetumwa! 🔄')
                    : ('Ombi limekataliwa, TSh ' . number_format($p_amount, 2) . ' imerejeshwa, LAKINI barua pepe haikutumwa. ⚠️');

                echo json_encode(['status' => 'success', 'msg' => $final_msg, 'email_sent' => $email_sent]);
            } catch (\Throwable $e) {
                // Hakuna rollback hapa: refundPayout() inasimamia transaction yake
                // yenyewe (ikiwemo rollback). Barua pepe pekee ndiyo inayoweza
                // kufeli baada ya salio kurudishwa - hiyo si sababu ya kurudisha nyuma.
                error_log("payout_reject error kwa payout_id={$id}: " . $e->getMessage());
                echo json_encode(['status'=>'error', 'msg'=>'Ombi limekataliwa lakini taarifa haikutumwa.']);
            }
        } else {
            echo json_encode(['status'=>'error', 'msg'=>'Ombi halijapatikana au lilishachakatwa.']);
        }
    } else {
        echo json_encode(['status'=>'error', 'msg'=>'Kitendo hakijulikani.']);
    }
    exit();
}

// ── AJAX: HALI YA MIKROTIK KWA MTUMIAJI MMOJA (GET) ──
if (isset($_GET['ajax_mikrotik_status']) && isset($_GET['uid'])) {
    header('Content-Type: application/json');
    $uid_check = (int)$_GET['uid'];
    $ids_param = trim($_GET['router_ids'] ?? '');
    $router_ids = array_filter(array_map('intval', explode(',', $ids_param)));

    $online_count = 0;
    foreach ($router_ids as $rid) {
        $MK_CHECK = getMikrotikConnection($rid, $uid_check, $conn);
        if ($MK_CHECK) {
            $online_count++;
            $MK_CHECK->disconnect();
        }
    }
    echo json_encode(['status' => 'success', 'online' => $online_count, 'total' => count($router_ids)]);
    exit();
}

// ── HESABU ──
$total_pending  = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM users WHERE status='pending'"))['c'] ?? 0;
$total_resets   = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM users WHERE status='pending_reset'"))['c'] ?? 0;
$total_users    = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM users"))['c'] ?? 0;
$total_admins   = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM users WHERE role='admin'"))['c'] ?? 0;
$total_payouts  = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM payout_requests WHERE status='pending'"))['c'] ?? 0;

// ── VUTA WATUMIAJI WOTE ──
$result = mysqli_query($conn, "
    SELECT u.id, u.username, u.email, u.phone, u.role, u.status, u.created_at,
           (SELECT GROUP_CONCAT(mc.router_id ORDER BY mc.router_id)
              FROM mikrotik_configs mc WHERE mc.user_id = u.id)  AS router_ids,
           (SELECT COUNT(*) FROM mikrotik_configs mc WHERE mc.user_id = u.id) AS router_count,
           (SELECT COALESCE(SUM(v.price), 0) FROM vouchers v
              WHERE v.user_id = u.id AND v.type = 'paid'
                AND v.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')) AS mapato_mwezi,
           (SELECT s.status FROM subscriptions s WHERE s.user_id = u.id
              ORDER BY s.created_at DESC LIMIT 1) AS sub_status,
           (SELECT s.expires_at FROM subscriptions s WHERE s.user_id = u.id
              ORDER BY s.created_at DESC LIMIT 1) AS sub_expires,
           (SELECT p.plan_name FROM subscriptions s LEFT JOIN subscription_plans p ON p.id = s.plan_id
              WHERE s.user_id = u.id ORDER BY s.created_at DESC LIMIT 1) AS sub_plan_name,
           (SELECT s.grace_until FROM subscriptions s WHERE s.user_id = u.id
              ORDER BY s.created_at DESC LIMIT 1) AS sub_grace_until
    FROM users u
    ORDER BY u.created_at DESC
");

// Mapato ya resellers wote
$mapato_wote_mwezi = mysqli_fetch_assoc(mysqli_query($conn, "
    SELECT COALESCE(SUM(price), 0) AS total FROM vouchers
    WHERE type = 'paid' AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')
"))['total'] ?? 0;

// ── VUTA MAOMBI YA PAYOUT (PENDING) ──
// router_label inaonyeshwa ili admin ajue ombi ni la router ipi - kila
// ombi sasa ni la router MOJA (angalia balance_helper.php).
$payout_result = mysqli_query($conn, "
    SELECT p.*, u.username, m.router_label
    FROM payout_requests p
    JOIN users u ON p.user_id = u.id
    LEFT JOIN mikrotik_configs m ON m.router_id = p.router_id
    WHERE p.status = 'pending'
    ORDER BY p.id DESC
");

// ── VUTA SUBSCRIPTION PLANS ──
$plans_result = mysqli_query($conn, "SELECT * FROM subscription_plans ORDER BY price ASC");
?>
<?php
// Mwonekano: mpangilio wa pamoja (assets/tech5g.css).
// Markup ya ndani imebaki ILE ILE - assets/tech5g-bridge.css
// inaipaka kwa muundo mpya. Ona kichwa cha faili hiyo.
t5Head(t('nav_resellers'), 'admin.php', true, [
    'css' => ['assets/tech5g-bridge.css'],
]);
?>

<div id="toastContainer"></div>

<div class="wrapper">

    <!-- ── HEADER ── -->
    <div class="page-header">
        <div class="header-left">
            <h2><i class="fa-solid fa-user-shield"></i> Admin Panel</h2>
            <p>Usimamizi wa Watumiaji — Karibu, <strong><?php echo htmlspecialchars($_SESSION['username']); ?></strong></p>
        </div>
        <div class="header-right">
            <a href="admin.php" class="btn-nav blue"><i class="fa-solid fa-sliders"></i> Admin Dashboard</a>
            <a href="user_dashboard.php" class="btn-nav gray"><i class="fa-solid fa-chart-pie"></i> Billing</a>
            <a href="admin_error_logs.php" class="btn-nav gray"><i class="fa-solid fa-triangle-exclamation"></i> Error Logs</a>
            <a href="logout.php" class="btn-nav red"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
        </div>
    </div>

    <!-- ── SUBSCRIPTION PLANS SECTION ── -->
    <div class="panel">
        <div class="panel-title">
            <h3><i class="fa-solid fa-tags"></i> Bei za Subscription Plans</h3>
            <button class="btn-nav" style="font-size:12px;padding:8px 14px;" onclick="funguaPlanMpya()">
                <i class="fa-solid fa-plus"></i> Plan Mpya
            </button>
        </div>
        <?php if (mysqli_num_rows($plans_result) === 0): ?>
            <p style="color:var(--ink-500);font-size:13px;padding:14px 0;">
                <i class="fa-solid fa-circle-info"></i>
                Hakuna plan yoyote bado. Bila plan, kila reseller anabaki kwenye trial
                (router <b>1</b> tu) na hawezi kuongeza router ya pili. Bonyeza
                <b>Plan Mpya</b> hapo juu kuanza.
            </p>
        <?php endif; ?>
        <div class="plans-cards-grid">
            <?php while ($plan = mysqli_fetch_assoc($plans_result)): ?>
            <div class="plan-mini-card" id="plan-card-<?php echo (int)$plan['id']; ?>">
                <div class="plan-mini-name">
                    <?php echo htmlspecialchars($plan['plan_name']); ?>
                    <?php if (!$plan['is_active']): ?><span class="plan-inactive-tag">IMEZIMWA</span><?php endif; ?>
                </div>
                <div class="plan-mini-price">Tsh <span class="plan-price-val"><?php echo number_format($plan['price']); ?></span>/mwaka</div>
                <div class="plan-mini-routers"><span class="plan-routers-val"><?php echo (int)$plan['max_routers']; ?></span> router(s)</div>
                <button class="btn-nav gray" style="width:100%;margin-top:10px;font-size:12px;padding:8px;"
                    onclick="funguaHaririPlan(<?php echo (int)$plan['id']; ?>, '<?php echo htmlspecialchars($plan['plan_name'], ENT_QUOTES); ?>', <?php echo (float)$plan['price']; ?>, <?php echo (int)$plan['max_routers']; ?>, <?php echo (int)$plan['is_active']; ?>)">
                    <i class="fa-solid fa-pen"></i> Hariri Bei
                </button>
            </div>
            <?php endwhile; ?>
        </div>
    </div>

    <!-- ── ALERT: Maombi Yanayosubiri ── -->
    <?php if($total_pending > 0 || $total_resets > 0 || $total_payouts > 0): ?>
    <div class="alert-pending">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <div>
            <strong>Maombi yanayosubiri idhini yako:</strong> &nbsp;&nbsp;
            <?php if($total_pending > 0): ?>
                <span style="color:var(--good);"><i class="fa-solid fa-user-plus" style="font-size:11px;"></i> Usajili mpya: <strong><?php echo $total_pending; ?></strong></span>
            <?php endif; ?>
            <?php if($total_resets > 0): ?>
                &nbsp;·&nbsp;
                <span style="color:var(--blue-600);"><i class="fa-solid fa-key" style="font-size:11px;"></i> Password Reset: <strong><?php echo $total_resets; ?></strong></span>
            <?php endif; ?>
            <?php if($total_payouts > 0): ?>
                &nbsp;·&nbsp;
                <span style="color:var(--warn);"><i class="fa-solid fa-hand-holding-dollar" style="font-size:11px;"></i> Cash Out: <strong><?php echo $total_payouts; ?></strong></span>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── STAT CARDS ── -->
    <div class="stats-row">
        <div class="stat-card c1">
            <div class="stat-label">Watumiaji Wote</div>
            <div class="stat-value"><?php echo $total_users; ?></div>
            <div class="stat-sub">Waliojisajili</div>
            <i class="fa-solid fa-users stat-icon"></i>
        </div>
        <div class="stat-card c2">
            <div class="stat-label">Admins</div>
            <div class="stat-value"><?php echo $total_admins; ?></div>
            <div class="stat-sub">Wasimamizi</div>
            <i class="fa-solid fa-user-shield stat-icon"></i>
        </div>
        <div class="stat-card c3">
            <div class="stat-label">Wanasubiri</div>
            <div class="stat-value"><?php echo $total_pending; ?></div>
            <div class="stat-sub">Usajili mpya</div>
            <i class="fa-solid fa-clock stat-icon"></i>
        </div>
        <div class="stat-card c5">
            <div class="stat-label">Cash Out Requests</div>
            <div class="stat-value"><?php echo $total_payouts; ?></div>
            <div class="stat-sub">Yanayosubiri Malipo</div>
            <i class="fa-solid fa-money-bill-transfer stat-icon"></i>
        </div>
        <div class="stat-card c1">
            <div class="stat-label">Mapato Mwezi Huu</div>
            <div class="stat-value" style="font-size:18px;">Tsh <?php echo number_format($mapato_wote_mwezi); ?></div>
            <div class="stat-sub">Vocha za 'paid'</div>
            <i class="fa-solid fa-sack-dollar stat-icon"></i>
        </div>
    </div>

    <!-- ── PAYOUT REQUESTS PANEL ── -->
    <div class="panel" style="border-color: rgba(255,107,53,0.30);">
        <div class="panel-title">
            <h3><i class="fa-solid fa-money-bill-transfer" style="color:var(--warn);"></i> Maombi ya Cash Out (Payout Requests)</h3>
            <span style="font-family:var(--mono);font-size:11px;color:var(--ink-500);"><?php echo $total_payouts; ?> yanayosubiri</span>
        </div>

        <div class="table-wrap">
            <?php if (mysqli_num_rows($payout_result) == 0): ?>
                <p style="text-align:center; color:var(--ink-500); padding:20px; font-size:13px;">
                    <i class="fa-solid fa-circle-check" style="color:var(--good);"></i> Hakuna maombi mapya ya Cash Out kwa sasa.
                </p>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Reseller</th>
                            <th>Router</th>
                            <th>Namba ya Simu</th>
                            <th>Kiwango (TSh)</th>
                            <th>Tarehe ya Ombi</th>
                            <th>Status</th>
                            <th>Vitendo</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $p_no = 1; while($p = mysqli_fetch_assoc($payout_result)): ?>
                    <tr id="payout-row-<?php echo $p['id']; ?>">
                        <td style="color:var(--ink-500);font-family:var(--mono);font-size:11px;"><?php echo $p_no++; ?></td>
                        <td><strong><?php echo htmlspecialchars($p['username']); ?></strong></td>
                        <td style="font-size:12px;color:var(--ink-500);"><?php echo htmlspecialchars($p['router_label'] ?? '—'); ?></td>
                        <td style="font-family:var(--mono);font-size:12px;color:var(--blue-600);"><?php echo htmlspecialchars($p['phone_number']); ?></td>
                        <td style="font-family:var(--mono);font-size:13px;color:var(--good);font-weight:700;">TSh <?php echo number_format($p['amount'], 2); ?></td>
                        <td style="font-size:11px;color:var(--ink-500);"><?php echo date('d M Y, H:i', strtotime($p['created_at'])); ?></td>
                        <td><span class="badge badge-pending">PENDING</span></td>
                        <td>
                            <div class="actions-wrap">
                                <button class="btn btn-approve" onclick="funguaConfirm('payout_approve', <?php echo $p['id']; ?>, '<?php echo htmlspecialchars($p['username'], ENT_QUOTES); ?>', '<?php echo number_format($p['amount'], 2); ?>')">
                                    <i class="fa-solid fa-check"></i> Approve
                                </button>
                                <button class="btn btn-delete" onclick="funguaConfirm('payout_reject', <?php echo $p['id']; ?>, '<?php echo htmlspecialchars($p['username'], ENT_QUOTES); ?>', '<?php echo number_format($p['amount'], 2); ?>')">
                                    <i class="fa-solid fa-xmark"></i> Reject
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── MAIN USERS TABLE ── -->
    <div class="panel">
        <div class="panel-title">
            <h3><i class="fa-solid fa-users-gear"></i> Orodha ya Watumiaji</h3>
            <span style="font-family:var(--mono);font-size:11px;color:var(--ink-500);"><?php echo $total_users; ?> watumiaji wote</span>
        </div>

        <div class="search-wrap">
            <input type="text" class="search-input" id="liveSearch" placeholder="Tafuta kwa jina, email au namba ya simu..." onkeyup="searchTable()">
        </div>

        <div class="table-wrap">
            <table id="userTable">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Simu</th>
                        <th>Tarehe</th>
                        <th>Status</th>
                        <th>Role</th>
                        <th>Routers</th>
                        <th>MikroTik</th>
                        <th>Mapato Mwezi</th>
                        <th>Subscription</th>
                        <th>Vitendo</th>
                    </tr>
                </thead>
                <tbody>
                <?php
                $no = 1;
                while($row = mysqli_fetch_assoc($result)):
                    $is_me  = ($row['username'] === $_SESSION['username']);
                    $role   = $row['role']   ?? 'user';
                    $status = $row['status'] ?? 'approved';

                    if ($status === 'pending')
                        $status_badge = '<span class="badge badge-pending">PENDING</span>';
                    elseif ($status === 'pending_reset')
                        $status_badge = '<span class="badge badge-reset">RESET</span>';
                    else
                        $status_badge = '<span class="badge badge-approved">APPROVED</span>';

                    $role_badge = ($role === 'admin')
                        ? '<span class="badge badge-admin">ADMIN</span>'
                        : '<span class="badge badge-user">USER</span>';

                    $created = $row['created_at'] ? date('d M Y', strtotime($row['created_at'])) : '—';
                ?>
                <tr id="user-row-<?php echo $row['id']; ?>">
                    <td style="color:var(--ink-500);font-family:var(--mono);font-size:11px;"><?php echo $no++; ?></td>
                    <td><strong><?php echo htmlspecialchars($row['username']); ?></strong> <?php if($is_me): ?><span class="badge-me">Wewe</span><?php endif; ?></td>
                    <td style="color:var(--ink-500);font-size:12px;"><?php echo htmlspecialchars($row['email'] ?? '—'); ?></td>
                    <td style="font-family:var(--mono);font-size:11px;color:var(--blue-600);"><?php echo htmlspecialchars($row['phone'] ?? '—'); ?></td>
                    <td style="font-size:11px;color:var(--ink-500);white-space:nowrap;"><?php echo $created; ?></td>
                    <td><?php echo $status_badge; ?></td>
                    <td><?php echo $role_badge; ?></td>
                    <td style="font-family:var(--mono);font-size:12px;">
                        <?php if (!empty($row['router_ids'])): $rid_list = explode(',', $row['router_ids']); ?>
                            <?php foreach ($rid_list as $rid): ?>
                                <span style="color:var(--good);font-weight:700;cursor:pointer;display:inline-block;margin:1px 3px 1px 0;"
                                      onclick="navigator.clipboard.writeText('<?php echo (int)$rid; ?>');showToast('Router ID imenakiliwa: <?php echo (int)$rid; ?>','info');">
                                    #<?php echo (int)$rid; ?>
                                </span>
                            <?php endforeach; ?>
                            <div style="color:var(--ink-500);font-size:10px;"><?php echo (int)$row['router_count']; ?> router(s)</div>
                        <?php else: ?>
                            <span style="color:var(--ink-500);font-style:italic;">Hajasajili</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($row['router_ids'])): ?>
                            <span class="badge badge-checking mikrotik-status" data-uid="<?php echo (int)$row['id']; ?>" data-router-ids="<?php echo htmlspecialchars($row['router_ids']); ?>">
                                <i class="fa-solid fa-circle-notch fa-spin"></i> Inakagua...
                            </span>
                        <?php else: ?>
                            <span style="color:var(--ink-500);font-style:italic;font-size:11.5px;">—</span>
                        <?php endif; ?>
                    </td>
                    <td style="font-family:var(--mono);font-size:12px;color:var(--good);font-weight:700;">Tsh <?php echo number_format($row['mapato_mwezi'] ?? 0); ?></td>
                    <td style="font-size:11px;">
                        <?php
                        $ss = $row['sub_status'] ?? null;
                        // Palette ya HALI kutoka assets/tech5g.css. Rangi za zamani
                        // zilipimwa juu ya mandhari ya giza; juu ya nyeupe
                        // #07f793 ni 1.4:1 na #3fc7fd ni 1.9:1 - hazisomeki.
                        $sub_colors = ['trial' => '#2450C4', 'active' => '#0E7C4A', 'grace' => '#B45309', 'expired' => '#B42318'];
                        $sub_color  = $sub_colors[$ss] ?? '#616E80';
                        ?>
                        <?php if ($ss): ?>
                            <span style="color:<?php echo $sub_color; ?>;font-weight:700;text-transform:uppercase;"><?php echo htmlspecialchars($ss); ?></span>
                            <?php if ($row['sub_plan_name']): ?><div style="color:var(--ink-500);"><?php echo htmlspecialchars($row['sub_plan_name']); ?></div><?php endif; ?>
                        <?php else: ?>
                            <span style="color:var(--ink-500);font-style:italic;">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="actions-wrap">
                        <?php if(!$is_me): ?>
                            <?php if($status === 'pending'): ?>
                                <button class="btn btn-approve" onclick="funguaConfirm('approve',<?php echo $row['id']; ?>,'<?php echo htmlspecialchars($row['username'],ENT_QUOTES); ?>')"><i class="fa-solid fa-check"></i> Kubali</button>
                            <?php elseif($status === 'pending_reset'): ?>
                                <button class="btn btn-resetpass" onclick="funguaConfirm('approve',<?php echo $row['id']; ?>,'<?php echo htmlspecialchars($row['username'],ENT_QUOTES); ?>')"><i class="fa-solid fa-key"></i> Approve Pass</button>
                            <?php endif; ?>
                            <?php if($role !== 'admin'): ?>
                                <button class="btn btn-makeadmin" onclick="funguaConfirm('make_admin',<?php echo $row['id']; ?>,'<?php echo htmlspecialchars($row['username'],ENT_QUOTES); ?>')"><i class="fa-solid fa-star"></i> Make Admin</button>
                            <?php endif; ?>
                            <button class="btn btn-delete" onclick="funguaConfirm('delete',<?php echo $row['id']; ?>,'<?php echo htmlspecialchars($row['username'],ENT_QUOTES); ?>')"><i class="fa-solid fa-trash-can"></i> Futa</button>
                        <?php else: ?>
                            <span style="color:var(--ink-500);font-size:12px;font-style:italic;">Mstari wako</span>
                        <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endwhile; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- Footer ya zamani imeondolewa: t5Foot() ndiyo inayotoa footer moja,
     iliyotafsiriwa (te('haki_zote')). Mbili zilikuwa zinaonekana. -->

<!-- ═══ MODAL: HARIRI PLAN ═══ -->
<div class="modal-overlay" id="planModal">
    <div class="modal-content">
        <div class="modal-icon">🏷️</div>
        <h3 id="planModalTitle" style="margin-bottom:16px;">Hariri Plan</h3>
        <input type="hidden" id="planEditId">
        <div class="plan-edit-field" id="planNameField" style="display:none;">
            <label>Jina la Plan (mfano: Kati)</label>
            <input type="text" id="planEditName" maxlength="50" placeholder="Mfano: Kati">
        </div>
        <div class="plan-edit-field">
            <label>Bei (Tsh/mwaka)</label>
            <input type="number" id="planEditPrice" min="1" step="1">
        </div>
        <div class="plan-edit-field">
            <label>Idadi ya Routers</label>
            <input type="number" id="planEditRouters" min="1" step="1">
        </div>
        <div class="plan-edit-field">
            <label class="checkbox-label"><input type="checkbox" id="planEditActive"> Plan iko active (inaonekana kwa resellers)</label>
        </div>
        <div class="modal-btns">
            <button class="btn-cancel" onclick="fungaPlanModal()">Ghairi</button>
            <button class="btn-confirm" onclick="hifadhiPlan()">Hifadhi</button>
        </div>
    </div>
</div>

<!-- ═══ MODAL: CONFIRM ACTION ═══ -->
<div class="modal-overlay" id="confirmModal">
    <div class="modal-content">
        <div class="modal-icon" id="modalIcon">⚠️</div>
        <h4 id="modalTitle">Una uhakika?</h4>
        <p id="modalMsg">Je, unataka kuendelea na kitendo hiki?</p>
        <div class="modal-btns">
            <button class="btn-cancel" onclick="fungaModal()">Ghairi</button>
            <button class="btn-confirm" id="confirmBtn" onclick="tekelezaAction()">
                <i class="fa-solid fa-check" id="confirmIcon"></i>
                <span id="confirmText">Ndiyo</span>
            </button>
        </div>
    </div>
</div>

<script>
// Token ya CSRF - kila POST ya ajax_action kwenye ukurasa huu lazima iibebe.
const CSRF_TOKEN = <?php echo json_encode($_SESSION['csrf_token']); ?>;

function showToast(msg, type) {
    type = type || 'info';
    // Chombo hiki KILIKUWA HAKIPO kwenye user_dashboard.php, hivyo
    // `c` ilikuwa null na KILA toast ilikuwa inatupa TypeError. Matokeo:
    // mtumiaji anabonyeza kitufe, hakuna linalotokea, hakuna sababu.
    // Sasa kinajitengeneza chenyewe - bridge tayari inakipa mtindo.
    let c = document.getElementById('toastContainer');
    if (!c) {
        c = document.createElement('div');
        c.id = 'toastContainer';
        document.body.appendChild(c);
    }
    const t = document.createElement('div');
    t.className = 'toast ' + type;
    t.innerHTML = '<span class="toast-msg">' + msg + '</span>';
    c.appendChild(t);
    setTimeout(() => { t.remove(); }, 3500);
}

function searchTable() {
    const input = document.getElementById('liveSearch').value.toLowerCase();
    document.querySelectorAll('#userTable tbody tr').forEach(function(tr) {
        tr.style.display = tr.textContent.toLowerCase().includes(input) ? '' : 'none';
    });
}

// ── FUNCTIONS ZA PLAN ──
function funguaHaririPlan(id, jina, price, maxRouters, isActive) {
    document.getElementById('planModalTitle').textContent = 'Hariri: ' + jina;
    document.getElementById('planEditId').value = id;
    document.getElementById('planNameField').style.display = '';
    document.getElementById('planEditName').value = jina;
    document.getElementById('planEditPrice').value = price;
    document.getElementById('planEditRouters').value = maxRouters;
    document.getElementById('planEditActive').checked = (isActive == 1);
    document.getElementById('planModal').classList.add('active');
}

// Plan mpya: modal ile ile, lakini bila id na ikionyesha uwanja wa jina.
function funguaPlanMpya() {
    document.getElementById('planModalTitle').textContent = 'Tengeneza Plan Mpya';
    document.getElementById('planEditId').value = '';
    document.getElementById('planNameField').style.display = '';
    document.getElementById('planEditName').value = '';
    document.getElementById('planEditPrice').value = '';
    document.getElementById('planEditRouters').value = '';
    document.getElementById('planEditActive').checked = true;
    document.getElementById('planModal').classList.add('active');
}

function fungaPlanModal() {
    document.getElementById('planModal').classList.remove('active');
}

function hifadhiPlan() {
    const id         = document.getElementById('planEditId').value;
    const jina       = document.getElementById('planEditName').value.trim();
    const price      = document.getElementById('planEditPrice').value;
    const maxRouters = document.getElementById('planEditRouters').value;
    const isActive   = document.getElementById('planEditActive').checked ? '1' : '0';
    const niMpya     = (id === '');

    if (jina === '') {
        showToast('Weka jina la plan.', 'error');
        return;
    }
    if (!(price > 0) || !(maxRouters > 0)) {
        showToast('Bei na idadi ya routers lazima ziwe zaidi ya 0.', 'error');
        return;
    }

    const body = (niMpya
        ? 'ajax_action=add_plan&plan_name=' + encodeURIComponent(jina)
          + '&price=' + encodeURIComponent(price)
          + '&max_routers=' + encodeURIComponent(maxRouters)
          + '&is_active=' + isActive
        : 'ajax_action=update_plan&id=' + encodeURIComponent(id)
          + '&plan_name=' + encodeURIComponent(jina)
          + '&price=' + encodeURIComponent(price)
          + '&max_routers=' + encodeURIComponent(maxRouters)
          + '&is_active=' + isActive)
        + '&csrf_token=' + CSRF_TOKEN;

    fetch('admin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body
    })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            const card = document.getElementById('plan-card-' + id);
            if (card) {
                card.querySelector('.plan-price-val').textContent = data.price;
                card.querySelector('.plan-routers-val').textContent = data.max_routers;
            }
            showToast(data.msg, 'success');
            fungaPlanModal();
            setTimeout(() => { location.reload(); }, 1200);
        } else {
            showToast(data.msg || 'Hitilafu.', 'error');
        }
    })
    .catch(() => showToast('Tatizo la mtandao au mfumo.', 'error'));
}

// ── CONFIRMATION MODALS & ACTIONS ──
let pendingAction = null;
let pendingId     = null;

const modalConfigs = {
    approve: { icon: '✅', title: 'Kubali Mtumiaji', msg: (u)=>'Kumkubali <strong>'+u+'</strong>?', btnClass: 'green', btnIcon: 'fa-check', btnText: 'Ndiyo, Kubali' },
    make_admin: { icon: '⭐', title: 'Fanya Admin', msg: (u)=>'Kumfanya <strong>'+u+'</strong> kuwa Admin?', btnClass: 'orange', btnIcon: 'fa-star', btnText: 'Ndiyo, Fanya Admin' },
    delete: { icon: '🗑️', title: 'Futa Mtumiaji', msg: (u)=>'Kumfuta <strong>'+u+'</strong>?', btnClass: 'red', btnIcon: 'fa-trash-can', btnText: 'Ndiyo, Futa' },
    payout_approve: { icon: '💰', title: 'Thibitisha Cash Out', msg: (u, amt)=>'Umelipa TSh <strong>'+amt+'</strong> kwa <strong>'+u+'</strong>?', btnClass: 'green', btnIcon: 'fa-check', btnText: 'Ndiyo, Nimefanya Malipo' },
    payout_reject: { icon: '❌', title: 'Kataa Cash Out', msg: (u, amt)=>'Kukataa ombi la TSh <strong>'+amt+'</strong> la <strong>'+u+'</strong>?', btnClass: 'red', btnIcon: 'fa-xmark', btnText: 'Ndiyo, Kataa & Rejesha' }
};

function funguaConfirm(action, id, username, extraParam = '') {
    pendingAction = action;
    pendingId     = id;
    const cfg = modalConfigs[action];
    document.getElementById('modalIcon').textContent   = cfg.icon;
    document.getElementById('modalTitle').textContent  = cfg.title;
    document.getElementById('modalMsg').innerHTML      = cfg.msg(username, extraParam);
    document.getElementById('confirmBtn').className    = 'btn-confirm ' + cfg.btnClass;
    document.getElementById('confirmIcon').className   = 'fa-solid ' + cfg.btnIcon;
    document.getElementById('confirmText').textContent = cfg.btnText;
    document.getElementById('confirmModal').classList.add('active');
}

function fungaModal() {
    document.getElementById('confirmModal').classList.remove('active');
    pendingAction = null; pendingId = null;
}

function tekelezaAction() {
    if (!pendingAction || !pendingId) return;
    const action = pendingAction;
    const id     = pendingId;
    fungaModal();

    fetch('admin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'ajax_action=' + action + '&id=' + id + '&csrf_token=' + CSRF_TOKEN
    })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            showToast(data.msg, 'success');
            setTimeout(() => { location.reload(); }, 1000);
        } else {
            showToast(data.msg || 'Imeshindikana.', 'error');
        }
    })
    .catch(() => showToast('Tatizo la mtandao.', 'error'));
}

// ── MIKROTIK STATUS CHECK ──
(function() {
    const badges = Array.from(document.querySelectorAll('.mikrotik-status[data-uid]'));
    let i = 0;
    function angaliaMmoja() {
        if (i >= badges.length) return;
        const badge = badges[i];
        const uid = badge.getAttribute('data-uid');
        const routerIds = badge.getAttribute('data-router-ids') || '';

        fetch('admin.php?ajax_mikrotik_status=1&uid=' + encodeURIComponent(uid) + '&router_ids=' + encodeURIComponent(routerIds))
            .then(r => r.json())
            .then(data => {
                if (data.status === 'success' && data.total > 0 && data.online === data.total) {
                    badge.className = 'badge badge-online';
                    badge.innerHTML = '<i class="fa-solid fa-circle" style="font-size:6px;"></i> ' + data.online + '/' + data.total + ' ONLINE';
                } else if (data.status === 'success' && data.online > 0) {
                    badge.className = 'badge badge-checking';
                    badge.innerHTML = '<i class="fa-solid fa-circle" style="font-size:6px;"></i> ' + data.online + '/' + data.total + ' ONLINE';
                } else {
                    badge.className = 'badge badge-offline';
                    badge.innerHTML = '<i class="fa-solid fa-circle" style="font-size:6px;"></i> OFFLINE';
                }
            })
            .catch(() => {
                badge.className = 'badge badge-offline';
                badge.innerHTML = '<i class="fa-solid fa-triangle-exclamation" style="font-size:9px;"></i> HITILAFU';
            })
            .finally(() => { i++; angaliaMmoja(); });
    }
    if (badges.length > 0) angaliaMmoja();
})();
</script>

<?php t5Foot(); ?>
