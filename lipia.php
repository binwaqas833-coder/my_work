<?php
/**
 * lipia.php
 * -------------------------------------------------------------
 * Inapokea fomu kutoka index_backup.php, inaanzisha malipo kupitia
 * Snippe, na kuhifadhi rekodi ya "pending" kwenye payment_transactions.
 * (Bila SNIPPE_API_KEY mfumo hurudi MOCK - angalia PAYMENT_MOCK_MODE
 * kwenye config.php.)
 *
 * MUHIMU (MULTI-ROUTER): sasa inapokea router_id pia (siyo user_id peke
 * yake) - tariff HALISI (chanzo cha ukweli) inatafutwa kwa router_id,
 * na router_id inahifadhiwa kwenye payment_transactions ili
 * payment_helper.php ijue vocha itengenezwe/kupandishwe router ipi.
 *
 * HAITENGENEZI VOUCHER MOJA KWA MOJA hapa - hilo linatokea ndani ya
 * payment_helper.php::completeVoucherPayment().
 * -------------------------------------------------------------
 */

session_start();
include 'login_signup.php';
require_once 'payment_helper.php';
require_once 'snippe_client.php';   // Snippe (malipo halisi)

// ── 1. POKEA DATA KUTOKA FOMU YA index_backup.php ──
$package_type = strtolower(trim($_POST['package_type'] ?? ''));
$user_id      = intval($_POST['user_id'] ?? 0);
$router_id    = intval($_POST['router_id'] ?? 0);
$namba_simu   = trim($_POST['namba_simu'] ?? '');

$client_mac = $_SESSION['client_mac'] ?? '';
$client_ip  = $_SESSION['client_ip']  ?? '';

function onyeshaUkurasaWaHitilafu($ujumbe) {
    http_response_code(400);
    echo "<!DOCTYPE html><html lang='sw'><head><meta charset='UTF-8'><title>Hitilafu</title>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'></head>
    <body style='font-family:Inter,system-ui,-apple-system,sans-serif;text-align:center;padding:60px 20px;background:#F6F8FB;'>
    <div style='background:#fff;max-width:420px;margin:0 auto;padding:30px;border-radius:14px;box-shadow:0 4px 20px rgba(0,0,0,0.1);'>
    <h2 style='color:#B42318;'>⚠️ Hitilafu</h2>
    <p style='color:#3A4552;line-height:1.6;'>" . htmlspecialchars($ujumbe) . "</p>
    <a href='index_backup.php' style='display:inline-block;margin-top:14px;padding:10px 20px;background:#2450C4;color:#fff;border-radius:8px;text-decoration:none;'>Rudi Nyuma</a>
    </div></body></html>";
    exit();
}

// ── 2. VALIDATION YA MSINGI ──
if (empty($package_type) || $user_id <= 0 || $router_id <= 0 || empty($namba_simu)) {
    onyeshaUkurasaWaHitilafu("Taarifa za malipo hazijakamilika. Tafadhali rudi nyuma na ujaze fomu kwa usahihi.");
}
if (!preg_match('/^0[67]\d{8}$/', $namba_simu)) {
    onyeshaUkurasaWaHitilafu("Namba ya simu '$namba_simu' si sahihi. Tumia muundo: 07XXXXXXXX.");
}

// Snippe inakubali Vodacom, Tigo/Yas, Airtel na Halotel. Tunakagua HAPA
// (kabla ya kutengeneza rekodi yoyote) ili mteja wa TTCL apate ujumbe
// wazi mara moja, badala ya muamala kukwama kama 'failed' bila maelezo.
if (snippeNetworkName($namba_simu) === null) {
    onyeshaUkurasaWaHitilafu("Mtandao wa namba '$namba_simu' hauwezi kutumika kwa malipo kwa sasa. Tafadhali tumia namba ya Vodacom, Tigo/Yas, Airtel au Halotel.");
}

// ── 3. THIBITISHA router_id HII KWELI NI YA user_id HII (usalama) ──
$rc_stmt = $conn->prepare("SELECT router_id FROM mikrotik_configs WHERE router_id = ? AND user_id = ? LIMIT 1");
$rc_stmt->bind_param("ii", $router_id, $user_id);
$rc_stmt->execute();
if ($rc_stmt->get_result()->num_rows === 0) {
    $rc_stmt->close();
    onyeshaUkurasaWaHitilafu("Router hii haipatikani. Tafadhali rudi nyuma na ujaribu tena.");
}
$rc_stmt->close();

// ── 4. TAFUTA TARIFF HALISI - sasa kwa router_id (chanzo cha ukweli) ──
$t_stmt = $conn->prepare("SELECT * FROM tariffs WHERE router_id = ? AND package_type = ? LIMIT 1");
$t_stmt->bind_param("is", $router_id, $package_type);
$t_stmt->execute();
$tariff = $t_stmt->get_result()->fetch_assoc();
$t_stmt->close();

if (!$tariff) {
    onyeshaUkurasaWaHitilafu("Kifurushi hicho hakipatikani kwa router hii. Tafadhali rudi nyuma na uchague tena.");
}
$price = (float)$tariff['price'];

// Snippe haikubali kiasi chini ya SNIPPE_MIN_AMOUNT (TSh 500). Tariff
// ya bei ndogo kuliko hapo haiwezi kulipiwa - mwambie mteja mapema
// badala ya kumuacha aanzishe muamala utakaokataliwa.
if (!PAYMENT_MOCK_MODE && $price < SNIPPE_MIN_AMOUNT) {
    onyeshaUkurasaWaHitilafu("Kifurushi hiki (TSh " . number_format($price) . ") kiko chini ya kiwango cha chini cha malipo (TSh " . number_format(SNIPPE_MIN_AMOUNT) . "). Tafadhali chagua kifurushi kingine.");
}

// ── 5. JE KUNA MALIPO YALE YALE AMBAYO BADO YAPO NJIANI? ──
//
// Mteja asipoona STK push mara moja hurudi nyuma na kubonyeza "Lipa"
// tena. Hapo awali kila mbonyezo lilitengeneza rekodi MPYA - lakini
// Snippe HAWAANZISHI malipo mapya kwa namba na kiasi kile kile ndani
// ya muda mfupi: wanarudisha reference ILE ILE ya malipo ya kwanza.
//
// Matokeo yake (2026-09-18): rekodi ZETU MBILI zikaelekeza kwenye
// MALIPO MAMOJA, zote zikakamilika, na reseller akalipwa MARA MBILI
// kwa pesa iliyotoka MARA MOJA. Rejea 11 ziliathirika.
//
// Hivyo: ombi la pili halianzishi malipo mapya. Linamrudisha mteja
// kwenye ukurasa wa kusubiri wa muamala ULE ULE - push ya kwanza
// bado ipo kwenye simu yake, na ndiyo atakayoilipia.
//
// DAKIKA 2: dirisha halisi la dedupe la Snippe lililopimwa kwenye data
// yetu ni sekunde ~81 (rejea moja ilitumika tena baada ya sekunde 81).
// Dakika 2 linaifunika kwa nafasi. Kupanua zaidi kungezuia mteja
// anayetaka KWELI kununua vocha ya pili ya kifurushi kile kile -
// jambo ambalo baada ya dirisha hilo Snippe huliruhusu kama malipo
// mapya kabisa.
$dup = $conn->prepare(
    "SELECT transaction_id FROM payment_transactions
      WHERE user_id = ? AND router_id = ? AND phone = ? AND package_type = ?
        AND amount = ? AND status IN ('pending','paid_pending_voucher')
        AND created_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)
      ORDER BY created_at DESC LIMIT 1"
);
$dup->bind_param("iissd", $user_id, $router_id, $namba_simu, $package_type, $price);
$dup->execute();
$linaloendelea = $dup->get_result()->fetch_assoc();
$dup->close();

if ($linaloendelea) {
    // Tumia muamala uliopo. HAKUNA ombi jipya kwa Snippe.
    $transaction_id = $linaloendelea['transaction_id'];
} else {
    // ── 6. TENGENEZA REJEA YA KIPEKEE NA HIFADHI KAMA "PENDING" ──
    // (bado si voucher - malipo hayajathibitika)
    $transaction_id = 'TXN-' . strtoupper(bin2hex(random_bytes(6)));

    $ins = $conn->prepare("
        INSERT INTO payment_transactions (user_id, router_id, phone, package_type, amount, transaction_id, status, client_mac, client_ip)
        VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?)
    ");
    $ins->bind_param("iissdsss", $user_id, $router_id, $namba_simu, $package_type, $price, $transaction_id, $client_mac, $client_ip);
    $ins->execute();
    $ins->close();

    // ── 7. ANZISHA MALIPO HALISI KWENYE GATEWAY (USSD prompt kwenye simu) ──
    // Rekodi ya 'pending' tayari ipo hapo juu KABLA ya ombi hili kwa makusudi:
    // kama gateway itapokea ombi lakini jibu lipotee njiani (timeout), tunataka
    // bado tuwe na rekodi yenye external_id ile ile ambayo callback itaitambua.
    if (!PAYMENT_MOCK_MODE) {
        $malipo = snippeCreatePayment($namba_simu, $price, $transaction_id);

        if (!$malipo['ok']) {
            markTransactionFailed($conn, $transaction_id, $malipo['error']);
            logSystemError($conn, 'lipia.php', 'Kuanzisha malipo kumeshindikana: ' . $malipo['error'], [
                'user_id'   => $user_id,
                'router_id' => $router_id,
                'context'   => ['transaction_id' => $transaction_id, 'phone' => $namba_simu],
            ]);
            onyeshaUkurasaWaHitilafu("Imeshindikana kuanzisha malipo: " . $malipo['error']);
        }

        // Hifadhi reference ya Snippe. TOFAUTI na gateway iliyotangulia, hii
        // INATUMIKA: check_payment_status.php huitumia kuuliza hali moja kwa
        // moja, hivyo webhook ikipotea mteja bado anaunganishwa.
        $g = $conn->prepare(
            "UPDATE payment_transactions SET gateway_uuid=?, gateway_reference=? WHERE transaction_id=?"
        );
        $g->bind_param("sss", $malipo['reference'], $malipo['reference'], $transaction_id);
        $g->execute();
        $g->close();
    }
}

// ── 7. ONYESHA UKURASA WA "KUSUBIRI MALIPO" (JS itapoll hadi ikamilike) ──
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Inasubiri Malipo...</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
    body{font-family:Inter,system-ui,-apple-system,sans-serif;background:#F6F8FB;display:flex;justify-content:center;align-items:center;min-height:100vh;margin:0;padding:20px;}
    .card{background:#fff;max-width:400px;width:100%;padding:34px 28px;border-radius:16px;box-shadow:0 8px 30px rgba(0,0,0,0.12);text-align:center;}
    .icon{font-size:54px;margin-bottom:12px;}
    h2{margin:0 0 10px;color:#2450C4;}
    p{color:#3A4552;line-height:1.6;font-size:14px;}
    .code-box{background:#EAF0FE;border:2px dashed #2450C4;border-radius:10px;padding:14px;margin:18px 0;font-size:22px;font-weight:700;letter-spacing:3px;color:#1B3C9C;}
    .warn{color:#B42318;font-size:13px;margin-top:10px;}
    .spinner{width:44px;height:44px;border:4px solid #DFE5EE;border-top-color:#2450C4;border-radius:50%;margin:0 auto 16px;animation:spin 0.9s linear infinite;}
    @keyframes spin{to{transform:rotate(360deg);}}
    .phone-hint{font-size:12px;color:#616E80;margin-top:14px;}
</style>
</head>
<body>
<div class="card" id="card">
    <div class="spinner" id="spinner"></div>
    <h2 id="title">Tafadhali Kamilisha Malipo</h2>
    <p id="msg">Tumetuma ombi la malipo (STK Push) kwenye simu namba <b><?php echo htmlspecialchars($namba_simu); ?></b>. Ingiza PIN yako pale itakapokuomba.</p>
    <p class="phone-hint">Usifunge ukurasa huu - utaunganishwa kiotomatiki mara malipo yatakapokamilika.</p>
</div>

<script>
const REF = <?php echo json_encode($transaction_id); ?>;
let jaribio = 0;

// MUDA WA KUSUBIRI: dakika 6 (120 x sekunde 3).
//
// Awali ilikuwa 40 (dakika 2) - na hiyo ilikuwa FUPI KULIKO UKWELI.
// Tarehe 2026-09-04 webhook ya Snippe ilifika DAKIKA 3:43 baada ya
// mteja kuanzisha malipo; ukurasa wake ulikuwa umeshakata tamaa na
// kuandika "Muda umeisha" wakati pesa ilikuwa tayari imetoka.
// Mteja anayeingiza PIN yake polepole hapaswi kuambiwa amekosa.
const MAX_JARIBIO = 120;

// Tunapojua pesa imeingia (status 'processing'), kukata tamaa siyo
// chaguo tena - ni suala la kusubiri tu vocha iandaliwe.
let pesa_imeingia = false;

function angaliaHaliYaMalipo() {
    jaribio++;
    fetch('check_payment_status.php?ref=' + encodeURIComponent(REF))
        .then(r => r.json())
        .then(data => {
            if (data.status === 'completed') {
                onyeshaMafanikio(data.voucher_code);
            } else if (data.status === 'failed') {
                onyeshaHitilafu(data.message || 'Malipo yameshindikana.');
            } else if (data.status === 'processing') {
                // Pesa IPO. Endelea kusubiri bila kikomo cha MAX_JARIBIO,
                // lakini punguza kasi ya kupiga seva (sekunde 5).
                pesa_imeingia = true;
                onyeshaInaandaliwa(data.message);
                setTimeout(angaliaHaliYaMalipo, 5000);
            } else if (jaribio >= MAX_JARIBIO && !pesa_imeingia) {
                onyeshaMudaUmeisha();
            } else {
                setTimeout(angaliaHaliYaMalipo, 3000);
            }
        })
        .catch(() => setTimeout(angaliaHaliYaMalipo, 3000));
}

// Pesa imeingia, vocha inaandaliwa (mfano router ya eneo hili ilikuwa
// imezima kwa muda). Ujumbe huu SIYO wa hitilafu - spinner inaendelea.
function onyeshaInaandaliwa(ujumbe) {
    document.getElementById('title').textContent = 'Malipo Yamepokelewa ✅';
    document.getElementById('msg').innerHTML =
        (ujumbe || 'Malipo yako yamepokelewa. Tunaandaa vocha yako...') +
        '<br><br>Tafadhali subiri, usifunge ukurasa huu.' +
        '<br><span style="font-size:12px;color:#616E80;">Namba ya rejea: <b>' + REF + '</b></span>';
}

function onyeshaMafanikio(kodi) {
    document.getElementById('spinner').style.display = 'none';
    document.getElementById('card').innerHTML = `
        <div class="icon">✅</div>
        <h2 style="color:#0B5C37;">Umeunganishwa Kikamilifu!</h2>
        <p>Malipo yamekamilika. Furahia intaneti yako Asante!</p>
        <div class="code-box">${kodi}</div>
        <p style="font-size:12px;color:#616E80;">Tunza namba hii ya vocha kwa rejea.</p>
    `;
}

// Hatujapata jibu la mwisho ndani ya dakika 6. HATUSEMI "imeshindikana" -
// hatujui. Tunampa mteja namba ya rejea na kitufe cha kuangalia tena:
// kama pesa ilitoka, vocha yake itaonekana hapa hapa mara itakapoandaliwa
// (webhook iliyochelewa, au cron ya retry_pending_vouchers.php).
function onyeshaMudaUmeisha() {
    document.getElementById('spinner').style.display = 'none';
    document.getElementById('card').innerHTML = `
        <div class="icon">⏳</div>
        <h2 style="color:#B45309;">Bado Tunasubiri Jibu</h2>
        <p>Hatujapata uthibitisho wa malipo bado. <b>Kama pesa imetoka kwenye simu yako, usiwe na wasiwasi</b> - vocha yako itatolewa mara tu tutakapothibitisha.</p>
        <div class="code-box" style="font-size:15px;letter-spacing:1px;">${REF}</div>
        <p style="font-size:12px;color:#616E80;">Tunza namba hii ya rejea.</p>
        <button id="btn-angalia" style="margin-top:14px;padding:10px 20px;background:#2450C4;color:#fff;border:0;border-radius:8px;font-size:14px;cursor:pointer;">Angalia Tena</button>
        <br>
        <a href="index_backup.php" style="display:inline-block;margin-top:12px;font-size:13px;color:#2450C4;">Rudi Nyuma</a>
    `;
    document.getElementById('btn-angalia').addEventListener('click', function () {
        this.disabled = true;
        this.textContent = 'Inaangalia...';
        fetch('check_payment_status.php?ref=' + encodeURIComponent(REF))
            .then(r => r.json())
            .then(data => {
                if (data.status === 'completed')      onyeshaMafanikio(data.voucher_code);
                else if (data.status === 'failed')    onyeshaHitilafu(data.message || 'Malipo yameshindikana.');
                else {
                    this.disabled = false;
                    this.textContent = 'Angalia Tena';
                }
            })
            .catch(() => { this.disabled = false; this.textContent = 'Angalia Tena'; });
    });
}

function onyeshaHitilafu(ujumbe) {
    document.getElementById('spinner').style.display = 'none';
    document.getElementById('card').innerHTML = `
        <div class="icon">⚠️</div>
        <h2 style="color:#B42318;">Hitilafu</h2>
        <p>${ujumbe}</p>
        <a href="index_backup.php" style="display:inline-block;margin-top:14px;padding:10px 20px;background:#2450C4;color:#fff;border-radius:8px;text-decoration:none;">Rudi Nyuma</a>
    `;
}

setTimeout(angaliaHaliYaMalipo, 2000);
</script>
</body>
</html>
