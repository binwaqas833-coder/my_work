<?php
session_start();
include 'auth_check.php';
include 'login_signup.php';   // inaleta config.php ($conn, mt_encrypt, mt_decrypt, mipangilio ya error)

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    $_SESSION['toast'] = ['type' => 'error', 'msg' => 'Huna ruhusa kufikia ukurasa huu. 🚫'];
    header("Location: index.php");
    exit();
}

require_once 'routeros_api.class.php';
require_once 'mikrotik_helper.php';

// ── Pokea RAW (SIYO escaped): creds hutumwa kwa router kama zilivyo.
// Ku-escape kabla ya kuunganisha huharibu password/username zenye herufi maalum.
$user_id     = (int)($_POST['user_id']   ?? 0);
$router_id   = (int)($_POST['router_id'] ?? 0);   // 0 = router MPYA
$mteja_name  = $_POST['mteja_name']  ?? 'Mteja';
$mikrotik_ip = trim($_POST['mikrotik_ip'] ?? '');
$api_user    = trim($_POST['api_user']    ?? '');
$api_pass    = $_POST['api_pass'] ?? '';   // usi-trim: password inaweza kuwa na nafasi

if ($user_id <= 0 || $mikrotik_ip === '' || $api_user === '') {
    $_SESSION['toast'] = ['type' => 'error', 'msg' => 'Tafadhali jaza IP na API User kabla ya kuhifadhi! ⚠️'];
    header("Location: admin.php");
    exit();
}

// ══════════════════════════════════════════════════════════════════
// MULTI-ROUTER: reseller MMOJA anaweza kuwa na router NYINGI.
// Hivyo hatutumii user_id kutambua router — tunatumia router_id.
//
// Hapo awali faili hii ilitegemea "INSERT ... ON DUPLICATE KEY UPDATE"
// kwenye user_id, na comment ilidai "user_id ni UNIQUE KEY". SI KWELI:
// kwenye jedwali, user_id ni INDEX ya kawaida (KEY idx_user_id), na
// UNIQUE ni router_id peke yake. Matokeo: ON DUPLICATE HAIKUWAHI kufyatuka,
// hivyo kila "Sasisha" ILIUNDA ROUTER MPYA badala ya kusasisha iliyopo
// (ndio sababu reseller mmoja production ana router 5).
//
// Pia "SELECT api_pass ... WHERE user_id = X LIMIT 1" ilichukua password ya
// router YOYOTE ya mtu huyo - hivyo kuacha password wazi kuli-hifadhi
// credentials za router NYINGINE kwenye router hii.
// ══════════════════════════════════════════════════════════════════
$existing = null;
if ($router_id > 0) {
    // Thibitisha router hii ni ya user huyu kabla ya kuigusa.
    $er = $conn->prepare("SELECT api_pass FROM mikrotik_configs WHERE router_id = ? AND user_id = ? LIMIT 1");
    $er->bind_param("ii", $router_id, $user_id);
    $er->execute();
    $existing = $er->get_result()->fetch_assoc();
    $er->close();

    if (!$existing) {
        $_SESSION['toast'] = ['type' => 'error', 'msg' => 'Router hiyo haipo au si ya mtumiaji huyu. 🚫'];
        header("Location: admin.php");
        exit();
    }
}

// Password: ikiachwa wazi na router tayari ipo -> baki ile ile (usiilazimishe kuandika upya)
if ($api_pass === '') {
    if ($existing) {
        $api_pass       = mt_decrypt($existing['api_pass']); // ya kutumia kwenye test ya connect
        $api_pass_store = $existing['api_pass'];             // hifadhi kama ilivyo (tayari salama)
    } else {
        $_SESSION['toast'] = ['type' => 'error', 'msg' => 'Weka API Password kwa router hii mpya. ⚠️'];
        header("Location: admin.php");
        exit();
    }
} else {
    $api_pass_store = mt_encrypt($api_pass); // encrypt kabla ya kuhifadhi
}

$API = new RouterosAPI();
$API->debug = false;

if ($API->connect($mikrotik_ip, $api_user, $api_pass)) {
    $API->disconnect();

    if ($router_id > 0) {
        // SASISHA router HII PEKEE (imethibitishwa juu kuwa ni ya user huyu).
        $sql  = "UPDATE mikrotik_configs
                    SET mikrotik_ip = ?, api_user = ?, api_pass = ?
                  WHERE router_id = ? AND user_id = ?";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("sssii", $mikrotik_ip, $api_user, $api_pass_store, $router_id, $user_id);
        $ok   = $stmt->execute();
        $stmt->close();
        $saved_router_id = $router_id;
        $verb = 'imesasishwa';
    } else {
        // ONGEZA router MPYA kwa user huyu.
        $label = 'Router ya ' . $mteja_name;
        $sql  = "INSERT INTO mikrotik_configs (user_id, router_label, mikrotik_ip, api_user, api_pass)
                 VALUES (?, ?, ?, ?, ?)";
        $stmt = $conn->prepare($sql);
        $stmt->bind_param("issss", $user_id, $label, $mikrotik_ip, $api_user, $api_pass_store);
        $ok   = $stmt->execute();
        $saved_router_id = $ok ? (int)$stmt->insert_id : 0;   // LAZIMA kabla ya close()
        $stmt->close();
        $verb = 'imehifadhiwa';
    }

    if ($ok) {
        $_SESSION['toast'] = [
            'type' => 'success',
            'msg'  => 'MikroTik ya ' . htmlspecialchars($mteja_name, ENT_QUOTES) . ' imethibitishwa na ' . $verb . '! 🎉 Router ID: ' . $saved_router_id . ' — weka namba hii kwenye login.html (var routerID) ya router hii.'
        ];
    } else {
        error_log('save_mikrotik DB error: ' . $conn->error);
        $_SESSION['toast'] = [
            'type' => 'error',
            'msg'  => 'Hitilafu ya kuhifadhi kwenye database. Jaribu tena.'
        ];
    }
} else {
    $_SESSION['toast'] = [
        'type' => 'error',
        'msg'  => 'Mawasiliano na MikroTik yamefeli! Kagua IP au API kwenye WinBox. ❌'
    ];
}

$conn->close();
header("Location: admin.php");
exit();
