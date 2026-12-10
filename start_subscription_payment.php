<?php
/**
 * start_subscription_payment.php
 * -------------------------------------------------------------
 * Sawa na lipia.php lakini kwa MALIPO YA SUBSCRIPTION (siyo vocha ya
 * mteja). Inatengeneza rekodi ya 'pending_payment', inaanzisha USSD Push
 * kupitia Snippe (au kuiiga ikiwa PAYMENT_MOCK_MODE imewashwa kwa sababu
 * hakuna API key), kisha inaonyesha ukurasa wa "kusubiri malipo"
 * unaopiga poll kwenye check_subscription_status.php.
 * -------------------------------------------------------------
 */
session_start();
include 'login_signup.php';
require_once 'subscription_helper.php';
require_once 'snippe_client.php';   // Snippe (malipo halisi)
require_once 'error_logger.php';
require_once 'layout.php';

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$my_id   = (int)$_SESSION['user_id'];
$plan_id = (int)($_POST['plan_id'] ?? 0);
$phone   = trim($_POST['phone'] ?? '');

function onyeshaHitilafu($ujumbe) {
    http_response_code(400);
    echo "<!DOCTYPE html><html lang='sw'><head><meta charset='UTF-8'><title>Hitilafu</title>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'></head>
    <body style='font-family:Inter,system-ui,-apple-system,sans-serif;text-align:center;padding:60px 20px;background:var(--ink-50, #F6F8FB);color:var(--ink-900, #141B23);'>
    <div style='background:var(--ink-0, #FFFFFF);max-width:420px;margin:0 auto;padding:30px;border-radius:14px;border:1px solid var(--ink-200, #DFE5EE);box-shadow:0 8px 30px rgba(20,27,35,0.08);'>
    <h2 style='color:var(--danger, #B42318);'>⚠️ Hitilafu</h2>
    <p>" . htmlspecialchars($ujumbe) . "</p>
    <a href='subscribe.php' style='display:inline-block;margin-top:14px;padding:10px 20px;background:var(--blue-600, #2450C4);color:var(--on-accent, #FFFFFF);border-radius:8px;text-decoration:none;font-weight:700;'>Rudi Nyuma</a>
    </div></body></html>";
    exit();
}

if ($plan_id <= 0 || empty($phone)) {
    onyeshaHitilafu("Tafadhali chagua plan na uweke namba ya simu sahihi.");
}
if (!preg_match('/^0[67]\d{8}$/', $phone)) {
    onyeshaHitilafu("Namba ya simu '$phone' si sahihi. Tumia muundo: 07XXXXXXXX.");
}
if (snippeNetworkName($phone) === null) {
    onyeshaHitilafu("Mtandao wa namba '$phone' hauwezi kutumika kwa malipo. Tumia Vodacom, Tigo/Yas, Airtel au Halotel.");
}

$p_stmt = $conn->prepare("SELECT * FROM subscription_plans WHERE id = ? AND is_active = 1 LIMIT 1");
$p_stmt->bind_param("i", $plan_id);
$p_stmt->execute();
$plan = $p_stmt->get_result()->fetch_assoc();
$p_stmt->close();

if (!$plan) {
    onyeshaHitilafu("Plan hiyo haipatikani.");
}

$transaction_id = createPendingSubscriptionPayment($conn, $my_id, $plan_id);

// ── ANZISHA MALIPO HALISI KWENYE GATEWAY (USSD prompt kwenye simu) ──
if (!PAYMENT_MOCK_MODE) {
    // Hapa TUNA taarifa halisi za reseller (jina + barua pepe), tofauti
    // na mteja wa hotspot ambaye hutupa namba tu.
    $malipo = snippeCreatePayment(
        $phone, (float)$plan['price'], $transaction_id,
        $_SESSION['username'] ?? '', $_SESSION['email'] ?? ''
    );

    if (!$malipo['ok']) {
        markSubscriptionPaymentFailed($conn, $transaction_id, $malipo['error']);
        logSystemError($conn, 'start_subscription_payment.php',
            'Kuanzisha malipo ya subscription kumeshindikana: ' . $malipo['error'],
            ['user_id' => $my_id, 'context' => ['transaction_id' => $transaction_id, 'plan_id' => $plan_id]]);
        onyeshaHitilafu("Imeshindikana kuanzisha malipo: " . $malipo['error']);
    }

    $g = $conn->prepare(
        "UPDATE subscriptions SET gateway_uuid=?, gateway_reference=? WHERE payment_transaction_id=?"
    );
    $g->bind_param("sss", $malipo['reference'], $malipo['reference'], $transaction_id);
    $g->execute();
    $g->close();
}
?>
<?php
// Ukurasa wa kabla ya kuingia: kadi moja katikati, bila sidebar.
t5HeadAuth('Lipia usajili', ['css' => ['assets/tech5g-bridge.css']]);
?>
<div class="card" id="card">
    <div class="spinner" id="spinner"></div>
    <h2 id="title">Tafadhali Kamilisha Malipo</h2>
    <p id="msg">Tumetuma ombi la malipo (STK Push) kwa <b><?php echo htmlspecialchars($plan['plan_name']); ?></b> kwenye simu namba <b><?php echo htmlspecialchars($phone); ?></b>. Ingiza PIN yako pale itakapokuomba.</p>
</div>

<script>
const REF = <?php echo json_encode($transaction_id); ?>;
let jaribio = 0;
const MAX_JARIBIO = 40;

function angaliaHaliYaMalipo() {
    jaribio++;
    fetch('check_subscription_status.php?ref=' + encodeURIComponent(REF))
        .then(r => r.json())
        .then(data => {
            if (data.status === 'completed') {
                onyeshaMafanikio(data.plan_name);
            } else if (data.status === 'failed') {
                onyeshaHitilafu(data.message || 'Malipo yameshindikana.');
            } else if (jaribio >= MAX_JARIBIO) {
                onyeshaHitilafu('Muda wa kusubiri umeisha. Kama pesa imetoka, wasiliana na msimamizi ukiwa na rejea: ' + REF);
            } else {
                setTimeout(angaliaHaliYaMalipo, 3000);
            }
        })
        .catch(() => setTimeout(angaliaHaliYaMalipo, 3000));
}

function onyeshaMafanikio(planJina) {
    document.getElementById('spinner').style.display = 'none';
    document.getElementById('card').innerHTML = `
        <div style="font-size:40px;">✅</div>
        <h2 style="color:var(--good-ink);">Umefanikiwa!</h2>
        <p>Plan yako ya <b>${planJina}</b> sasa inatumika kwa mwaka mzima.</p>
        <a href="user_dashboard.php" style="display:inline-block;margin-top:14px;padding:10px 20px;background:var(--blue-600);color:var(--on-accent);border-radius:8px;text-decoration:none;font-weight:700;">Rudi Dashboard</a>
    `;
}
function onyeshaHitilafu(ujumbe) {
    document.getElementById('spinner').style.display = 'none';
    document.getElementById('card').innerHTML = `
        <div style="font-size:40px;">⚠️</div>
        <h2 style="color:var(--danger);">Hitilafu</h2>
        <p>${ujumbe}</p>
        <a href="subscribe.php" style="display:inline-block;margin-top:14px;padding:10px 20px;background:var(--blue-600);color:var(--on-accent);border-radius:8px;text-decoration:none;font-weight:700;">Rudi Nyuma</a>
    `;
}

setTimeout(angaliaHaliYaMalipo, 2000);
</script>
<?php t5FootAuth(); ?>
