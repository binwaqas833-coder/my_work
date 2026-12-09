<?php
/**
 * verify_email.php
 * -------------------------------------------------------------
 * Mtumiaji anaweka OTP ya tarakimu 6 aliyotumiwa kwenye barua pepe.
 *
 * MUHIMU: ukurasa huu HAUHITAJI kuwa umeingia mfumoni. Unatumia
 * $_SESSION['pending_verify_user_id'] - session ya "kuthibitisha tu"
 * inayowekwa na process_engine.php. Haitoi ruhusa yoyote ya dashboard.
 * -------------------------------------------------------------
 */
session_start();
include 'login_signup.php';
require_once 'otp_helper.php';
require_once 'layout.php';

$pending_id = (int)($_SESSION['pending_verify_user_id'] ?? 0);
if ($pending_id <= 0) {
    header("Location: index.php?msg=" . urlencode('Anza kwa kusajili au kuingia.'));
    exit();
}

// Taarifa za mtumiaji anayesubiri uthibitisho
$u = $conn->prepare("SELECT username, email, email_verified FROM users WHERE id = ? LIMIT 1");
$u->bind_param("i", $pending_id);
$u->execute();
$mtumiaji = $u->get_result()->fetch_assoc();
$u->close();

if (!$mtumiaji) {
    unset($_SESSION['pending_verify_user_id']);
    header("Location: index.php?msg=" . urlencode('Akaunti haijapatikana.'));
    exit();
}

if ((int)$mtumiaji['email_verified'] === 1) {
    unset($_SESSION['pending_verify_user_id']);
    header("Location: index.php?msg=" . urlencode('Barua pepe imethibitishwa. Sasa unaweza kuingia.'));
    exit();
}

// CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$toast = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        $toast = ['type' => 'error', 'msg' => 'Ombi si salama. Jaribu tena.'];
    } elseif (($_POST['kitendo'] ?? '') === 'tuma_tena') {
        $res   = otpGenerateAndSend($conn, $pending_id, (string)$mtumiaji['email'], (string)$mtumiaji['username']);
        $toast = ['type' => $res['ok'] ? 'success' : 'error', 'msg' => $res['msg']];
    } else {
        $res = otpVerify($conn, $pending_id, (string)($_POST['otp'] ?? ''));
        if ($res['ok']) {
            unset($_SESSION['pending_verify_user_id']);
            header("Location: index.php?msg=" . urlencode('Barua pepe imethibitishwa! Subiri Admin akuidhinishe kisha uingie.'));
            exit();
        }
        $toast = ['type' => 'error', 'msg' => $res['msg']];
    }
}

// Ficha sehemu ya email kwa faragha: john@site.com -> jo**@site.com
$email_iliyofichwa = (function (string $e): string {
    $at = strpos($e, '@');
    if ($at === false || $at < 2) return $e;
    return substr($e, 0, 2) . str_repeat('*', max(2, $at - 2)) . substr($e, $at);
})((string)$mtumiaji['email']);
?>
<?php
// Ukurasa wa kabla ya kuingia: kadi moja katikati, bila sidebar.
t5HeadAuth('Thibitisha barua pepe', ['css' => ['assets/tech5g-bridge.css']]);
?>
<div class="card">
    <div class="icon"><i class="fa-solid fa-envelope-circle-check"></i></div>
    <h1>Thibitisha Barua Pepe Yako</h1>
    <p class="sub">
        Tumekutumia code ya tarakimu <?php echo OTP_LENGTH; ?> kwenye<br>
        <b><?php echo htmlspecialchars($email_iliyofichwa); ?></b><br>
        Code inaisha baada ya dakika <?php echo OTP_TTL_MINUTES; ?>.
    </p>

    <?php if (!empty($_GET['msg'])): ?>
        <div class="toast success"><?php echo htmlspecialchars($_GET['msg']); ?></div>
    <?php endif; ?>
    <?php if ($toast): ?>
        <div class="toast <?php echo $toast['type']; ?>"><?php echo htmlspecialchars($toast['msg']); ?></div>
    <?php endif; ?>

    <form method="POST" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
        <input class="otp-input" type="text" name="otp" inputmode="numeric" pattern="[0-9]*"
               maxlength="<?php echo OTP_LENGTH; ?>" placeholder="------" required autofocus>
        <button class="btn" type="submit"><i class="fa-solid fa-check"></i> Thibitisha</button>
    </form>

    <form method="POST" id="formTumaTena">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token']); ?>">
        <input type="hidden" name="kitendo" value="tuma_tena">
        <button class="btn-link" type="submit" id="btnTumaTena">Hujapokea? Tuma tena</button>
    </form>

    <p class="foot">
        Angalia pia folda ya <strong>Spam/Junk</strong>.<br>
        Tatizo linaendelea? <a href="mailto:support@tech5g.co.tz">support@tech5g.co.tz</a>
    </p>
</div>

<script>
// Ruhusu tarakimu pekee, na tuma fomu code ikikamilika
const inp = document.querySelector('.otp-input');
inp.addEventListener('input', () => {
    inp.value = inp.value.replace(/\D/g, '');
    if (inp.value.length === <?php echo OTP_LENGTH; ?>) inp.form.submit();
});

// Zuia kubonyeza "Tuma tena" mfululizo (seva pia inazuia - hii ni kwa UI tu)
(function () {
    const btn = document.getElementById('btnTumaTena');
    let sekunde = <?php echo (int)OTP_RESEND_SECONDS; ?>;
    const maandishi = btn.textContent;
    const tick = () => {
        if (sekunde <= 0) { btn.disabled = false; btn.textContent = maandishi; return; }
        btn.disabled = true;
        btn.textContent = 'Tuma tena baada ya ' + sekunde + 's';
        sekunde--;
        setTimeout(tick, 1000);
    };
    tick();
})();
</script>
<?php t5FootAuth(); ?>
