<?php
session_start();
include 'login_signup.php';
require_once 'error_logger.php';
require_once 'mikrotik_helper.php'; // toleo JIPYA (multi-router) - lazima liwepo kabla ya kutumika hapa chini
require_once 'subscription_helper.php';
// CHANZO KIMOJA cha salio. Formula ya pesa HAIRUDIWI hapa kwa makusudi -
// kuirudia kwenye view ni hasa aina ya kuachana ambayo balance_helper.php
// inakataza kwenye kichwa chake.
require_once 'balance_helper.php';
require_once 'opening_baseline_helper.php';
require_once 'layout.php';   // mpangilio wa pamoja (assets/tech5g.css)

if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$my_id = $_SESSION['user_id'];

// ── MUHIMU: SUBSCRIPTION GATE — HAIMHUSU ADMIN (Admin ana routers zake
// mwenyewe lakini halazimiki kulipia subscription). Kwa resellers wengine:
// 'expired' inazuia dashboard hii (routers zake zinaendelea kufanya kazi
// kwa wateja, kizuizi ni PHP tu). 'grace' inaruhusiwa kuendelea lakini
// tunaonyesha banner ya onyo juu. ──
$is_admin = (($_SESSION['role'] ?? '') === 'admin');

if ($is_admin) {
    $subscription_info = ['status' => 'active', 'plan_name' => null, 'max_routers' => PHP_INT_MAX, 'expires_at' => null, 'grace_until' => null];
} else {
    $subscription_info = getSubscriptionStatus($conn, $my_id);
    if ($subscription_info['status'] === 'expired') {
        header("Location: subscribe.php");
        exit();
    }
}

// ── MUHIMU: MULTI-ROUTER — dashboard nzima inaonyesha data ya router
// "active" ya sasa pekee. Kama hakuna router iliyochaguliwa (au bado
// hana router yoyote), mpeleke "My Mikrotiks" kwanza.
$router_id = (int)($_SESSION['active_router_id'] ?? 0);
if ($router_id > 0) {
    // Thibitisha router hii bado ni yake (usalama - session inaweza kubaki
    // na router_id ya zamani kama ilifutwa)
    $own_chk = $conn->prepare("SELECT router_id FROM mikrotik_configs WHERE router_id=? AND user_id=?");
    $own_chk->bind_param("ii", $router_id, $my_id);
    $own_chk->execute();
    if ($own_chk->get_result()->num_rows === 0) {
        $router_id = 0;
        unset($_SESSION['active_router_id']);
    }
    $own_chk->close();
}
if ($router_id <= 0) {
    header("Location: my_mikrotiks.php");
    exit();
}

// ── AJAX: FUTA VOCHA (legacy inline handler - sasa scoped kwa router_id pia) ──
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['vu_action']) && $_POST['vu_action']==='delete') {
    header('Content-Type: application/json');
    $vid = (int)$_POST['id'];
    $d = $conn->prepare("DELETE FROM vouchers WHERE id=? AND user_id=? AND router_id=?");
    $d->bind_param("iii", $vid, $my_id, $router_id);
    $d->execute();
    echo json_encode(['status' => $d->affected_rows > 0 ? 'success' : 'error']);
    exit();
}

// ── MAPATO ──
$today       = date('Y-m-d');
$start_week  = date('Y-m-d', strtotime('monday this week'));
$start_month = date('Y-m-01');

$q1 = mysqli_query($conn,"SELECT SUM(price) as total FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND type='paid' AND DATE(created_at)='$today'");
$d1 = mysqli_fetch_assoc($q1);
$q2 = mysqli_query($conn,"SELECT SUM(price) as total FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND type='paid' AND created_at>='$start_week'");
$d2 = mysqli_fetch_assoc($q2);
$q3 = mysqli_query($conn,"SELECT SUM(price) as total FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND type='paid' AND created_at>='$start_month'");
$d3 = mysqli_fetch_assoc($q3);
$q4 = mysqli_query($conn,"SELECT COUNT(*) as total FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used'");
$d4 = mysqli_fetch_assoc($q4);

// ── MIKROTIK + WATEJA ACTIVE ──
require_once('routeros_api.class.php');
// mikrotik_helper.php tayari ime-require'iwa juu (kabla ya redirect check)

$count = 0;
$last_seen = null;
$active_users_list = [];
$mikrotik_ip = ''; // inatumika chini kwenye kadi ya "Hali ya MikroTik"

$MK_API = getMikrotikConnection($router_id, $my_id, $conn);
$mikrotik_online = false; // hii ndiyo hali HALISI ya connection, si kama IP tu ipo DB
if ($MK_API) {
    $mikrotik_online = true;
    $active_users_list = getActiveHotspotUsers($MK_API);
    $count = is_array($active_users_list) ? count($active_users_list) : 0;
    $MK_API->disconnect();
}

// Taarifa za router "active" ya sasa (jina + IP kwa ajili ya status badge)
$mikrotik_router_id = '';
$router_label       = '';
$cfg_ip_q = $conn->prepare("SELECT mikrotik_ip, router_id, router_label FROM mikrotik_configs WHERE router_id=? AND user_id=? LIMIT 1");
$cfg_ip_q->bind_param("ii", $router_id, $my_id);
$cfg_ip_q->execute();
$cfg_res = $cfg_ip_q->get_result();
if ($cfg_res && $cfg_res->num_rows > 0) {
    $cfg_row = $cfg_res->fetch_assoc();
    $mikrotik_ip        = $cfg_row['mikrotik_ip'] ?? '';
    $mikrotik_router_id = $cfg_row['router_id'] ?? '';
    $router_label       = $cfg_row['router_label'] ?? '';
}
$cfg_ip_q->close();

// ── LAST SEEN ──
$q_last = mysqli_query($conn,"SELECT created_at FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used' ORDER BY created_at DESC LIMIT 1");
if ($q_last && mysqli_num_rows($q_last)>0) {
    $last_seen = mysqli_fetch_assoc($q_last)['created_at'];
}

// ── GRAFU DATA (siku 7) ──
$grafu_labels = []; $grafu_data = [];
for ($i=6; $i>=0; $i--) {
    $siku = date('Y-m-d', strtotime("-$i days"));
    $grafu_labels[] = ['Jpi','Jtt','Jnn','Jtno','Alh','Ij','Jmo'][date('w', strtotime($siku))];
    $qg = mysqli_query($conn,"SELECT SUM(price) as total FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND type='paid' AND DATE(created_at)='$siku'");
    $grafu_data[] = (int)(mysqli_fetch_assoc($qg)['total'] ?? 0);
}

// ── TARIFFS ──
$t_stmt = $conn->prepare("SELECT * FROM tariffs WHERE user_id=? AND router_id=? ORDER BY price ASC");
$t_stmt->bind_param("ii", $my_id, $router_id);
$t_stmt->execute();
$tariffs_result = $t_stmt->get_result();

// ── VOCHA MFUMO: DATA ──
$vm_stats = [];
$vm_stats['total']  = $conn->query("SELECT COUNT(*) c FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id'")->fetch_assoc()['c'] ?? 0;
$vm_stats['unused'] = $conn->query("SELECT COUNT(*) c FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='unused'")->fetch_assoc()['c'] ?? 0;
$vm_stats['used']   = $conn->query("SELECT COUNT(*) c FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used'")->fetch_assoc()['c'] ?? 0;
$vm_stats['synced'] = $conn->query("SELECT COUNT(*) c FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND mikrotik_synced=1")->fetch_assoc()['c'] ?? 0;
$vm_list = $conn->query("SELECT * FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' ORDER BY created_at DESC LIMIT 200");

// ── MIPANGILIO: TAARIFA ZA AKAUNTI ──
$acc_stmt = $conn->prepare("SELECT username, email, phone, alert_email, notify_station_offline, created_at FROM users WHERE id = ?");
$acc_stmt->bind_param("i", $my_id);
$acc_stmt->execute();
$account = $acc_stmt->get_result()->fetch_assoc();

// ── MIPANGILIO: MIKROTIK STATUS (READ-ONLY) ──
$mk_stmt = $conn->prepare("SELECT mikrotik_ip, allowed_ips, router_label FROM mikrotik_configs WHERE router_id = ? AND user_id = ?");
$mk_stmt->bind_param("ii", $router_id, $my_id);
$mk_stmt->execute();
$mikrotik_info = $mk_stmt->get_result()->fetch_assoc();

// ── MIPANGILIO: TARIFFS ZOTE (kwa CRUD) ──
$mp_tariffs_stmt = $conn->prepare("SELECT * FROM tariffs WHERE user_id = ? AND router_id = ? ORDER BY price ASC");
$mp_tariffs_stmt->bind_param("ii", $my_id, $router_id);
$mp_tariffs_stmt->execute();
$mp_tariffs = $mp_tariffs_stmt->get_result();

// ── STATIONS ──
$total_stations = 0; $online_stations = 0; $stations_html = "";
$st_result = $conn->query("SELECT ap.*, u.username FROM access_points ap JOIN users u ON ap.user_id=u.id WHERE ap.user_id='$my_id'");
if ($st_result && $st_result->num_rows > 0) {
    $total_stations = $st_result->num_rows;
    while ($row = $st_result->fetch_assoc()) {
        $ip    = $row['ip_address'];
        $eneo  = $row['eneo_ilipo'] ?? 'Eneo halijasajiliwa';
        $jina  = htmlspecialchars($row['jina_la_ap'].' ('.$row['username'].')');
        $out = []; $rc = 1;
        if (stripos(PHP_OS, 'WIN') === 0) {
            // Windows: -n = idadi ya packets, -w = muda wa kusubiri kwa MILISEKUNDI
            exec("ping -n 1 -w 1000 ".escapeshellarg($ip), $out, $rc);
        } else {
            // Linux/Unix/Mac: -c = idadi ya packets, -W = muda wa kusubiri kwa SEKUNDE
            exec("ping -c 1 -W 1 ".escapeshellarg($ip), $out, $rc);
        }
        if ($rc===0) { $online_stations++; $sc="on"; $st="ONLINE"; $border=""; }
        else         { $sc="off"; $st="OFFLINE"; $border="style='border-color:rgba(255,61,87,0.3);'"; }
        $idadi = 0;
        $parts = explode('.',$ip); $subnet = $parts[0].'.'.$parts[1].'.'.$parts[2].'.';
        if (is_array($active_users_list)) foreach ($active_users_list as $u) if (isset($u['address']) && strpos($u['address'],$subnet)===0) $idadi++;
        $stations_html .= '<div class="station-box" '.$border.'><h4>'.$jina.'</h4><p class="station-eneo"><i class="fa-solid fa-location-dot"></i> '.htmlspecialchars($eneo).'</p><p class="station-wateja"><i class="fa-solid fa-users"></i> Wateja: '.$idadi.' Active</p><div class="station-status '.$sc.'"><div class="dot '.$sc.'"></div>'.$st.'</div></div>';
    }
} else {
    $stations_html = "<p class='empty-msg'>Hauna vituo vilivyosajiliwa kwa sasa.</p>";
}

// ── QUERIES ZA TABLES ──
$vocha_query   = mysqli_query($conn,"SELECT * FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' ORDER BY created_at DESC LIMIT 30");
$warning_query = mysqli_query($conn,"SELECT * FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used' AND expiry_date BETWEEN NOW() AND (NOW() + INTERVAL 24 HOUR) ORDER BY expiry_date ASC");
$expired_query = mysqli_query($conn,"SELECT * FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND (status='expired' OR expiry_date < NOW()) ORDER BY expiry_date DESC LIMIT 30");

// ── VOCHA USED STATS ──
$vu_total  = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used'"))['c'] ?? 0;
$vu_leo    = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used' AND DATE(created_at)=CURDATE()"))['c'] ?? 0;
$vu_mapato = mysqli_fetch_assoc(mysqli_query($conn,"SELECT SUM(price) s FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used'"))['s'] ?? 0;
$vu_active = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used' AND expiry_date > NOW()"))['c'] ?? 0;
$vu_query  = mysqli_query($conn,"SELECT * FROM vouchers WHERE user_id='$my_id' AND router_id='$router_id' AND status='used' ORDER BY created_at DESC");

// ── HELPERS ──
function packageBadge($pkg) {
    $p = strtolower($pkg ?? '');
    if (strpos($p,'daily')!==false||strpos($p,'siku')!==false)  return ['class'=>'siku', 'label'=>'SIKU'];
    if (strpos($p,'weekly')!==false||strpos($p,'wiki')!==false) return ['class'=>'wiki', 'label'=>'WIKI'];
    return ['class'=>'mwezi','label'=>'MWEZI'];
}
function formatWA($phone) {
    $phone = preg_replace('/[^0-9]/','', $phone);
    return (substr($phone,0,1)=='0') ? '255'.substr($phone,1) : $phone;
}
?>
<?php
// ══════════════════════════════════════════════════════════════════
//  MWONEKANO — umehamia layout.php (assets/tech5g.css)
// ══════════════════════════════════════════════════════════════════
//
// SEHEMU ZOTE NNE zimehamia mfumo mpya (assets/tech5g.css):
// Dashibodi, Vocha Mfumo, Vocha Zilizotumika, na Mipangilio.
//
// Kilichobaki cha zamani ni MODALS saba pekee. Markup yao haijaguswa
// kwa sababu JS inazitegemea kwa ID, lakini rangi zao zimepakwa upya
// kwa palette ya mwanga ndani ya assets/legacy-dashboard.css.
//
// Paneli mbili za Mipangilio (Madai ya Kurejesha Pesa, Msingi Mpya)
// zina mantiki ya PESA ndani ya markup yao. Hazijaandikwa upya;
// zimefungwa kwenye .t5-remap ambayo inaelekeza tokens zao za zamani
// (var(--good), var(--ink-500)) kwenye palette mpya.

$tabs = [
    'dashboard'    => ['chart-pie',    'nav_dashibodi'],
    'vocha'        => ['ticket',       'vocha_mfumo'],
    'voucher-used' => ['circle-check', 'vocha_zilizotumika'],
    'mipangilio'   => ['sliders',      'mip_kichwa'],
];

$vitendo = '';
foreach ($tabs as $tid => $t) {
    $vitendo .= '<button class="t5-btn t5-btn-sm' . ($tid === 'dashboard' ? ' t5-btn-primary' : '')
              . '" data-tab="' . $tid . '" onclick="onyeshaSection(\'' . $tid . '\')">'
              . '<i class="fa-solid fa-' . $t[0] . '"></i> <span class="hide-sm">' . te($t[1]) . '</span></button>';
}

t5Head(t('nav_dashibodi'), 'user_dashboard.php', $is_admin, [
    'sub' => 'Router: <strong>' . h($router_label ?: $mikrotik_ip ?: ('#' . $router_id)) . '</strong>',
    'vitendo' => $vitendo,
    // Sehemu tatu bado zina markup ya zamani - CSS yao imefungwa
    // chini ya .t5-legacy. Ondoa mstari huu zikihama zote.
    'css' => ['assets/legacy-dashboard.css', 'assets/tech5g-bridge.css'],
]);

if (($subscription_info['status'] ?? '') === 'grace') {
    t5Alert('Usajili wako umeisha muda. Unaendelea kutumia kwa muda wa neema - '
          . 'lipia ili usikatike.', 'warn');
}
?>

<!-- ══ DASHIBODI ════════════════════════════════════════════════════ -->
<div id="dashboard" class="t5-tab" data-sehemu>

    <div class="t5-grid t5-grid-4 t5-mb-5">
        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i></span> <?= te('dash_mapato_leo') ?></div>
            <div class="t5-stat-value"><?= h(number_format($d1['total'] ?? 0)) ?></div>
            <div class="t5-stat-meta">TSh</div>
        </div>

        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-chart-line" aria-hidden="true"></i></span> <?= te('dash_wiki_hii') ?></div>
            <div class="t5-stat-value"><?= h(number_format($d2['total'] ?? 0)) ?></div>
            <div class="t5-stat-meta">TSh</div>
        </div>

        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-wallet" aria-hidden="true"></i></span> <?= te('dash_mwezi_huu') ?></div>
            <div class="t5-stat-value"><?= h(number_format($d3['total'] ?? 0)) ?></div>
            <div class="t5-stat-meta">TSh</div>
        </div>

        <div class="t5-stat">
            <div class="t5-stat-top">
                <span class="t5-stat-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span> <?= te('dash_wateja_online') ?></div>
            <div class="t5-stat-value"><?= (int) $count ?></div>
            <div class="t5-stat-meta">
                <span class="t5-dot t5-dot-good"></span> sasa hivi
                &middot; vocha <?= h(number_format($d4['total'] ?? 0)) ?> zimetumika
            </div>
        </div>
    </div>

    <div class="t5-grid t5-grid-2 t5-mb-5">
        <!-- ── Mwenendo wa wiki ── -->
        <div class="t5-card">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-chart-line" aria-hidden="true"></i> <?= te('dash_mwenendo') ?></h3>
                <span class="t5-xs t5-dim"><?= te('dash_mapato_kwa_siku') ?></span>
            </div>
            <div class="t5-card-body">
                <?php $jumla_wiki = array_sum($grafu_data ?? []); ?>
                <?php if ($jumla_wiki <= 0): ?>
                    <div class="t5-empty" style="padding:var(--s-5) 0">
                        <div class="t5-empty-icon"><i class="fa-solid fa-chart-line" aria-hidden="true"></i></div>
                        <h3><?= te('dash_hakuna_mapato') ?></h3>
                        <p>Chati itaonekana vocha ya kwanza ikilipiwa.</p>
                    </div>
                <?php else: ?>
                    <div style="height:220px"><canvas id="grafuWiki"></canvas></div>
                <?php endif; ?>
            </div>
            <div class="t5-card-foot t5-xs t5-dim">
                Shughuli ya mwisho:
                <strong><?= $last_seen ? h(date('d M, H:i', strtotime($last_seen))) : '—' ?></strong>
            </div>
        </div>

        <!-- ── Vifurushi ── -->
        <div class="t5-card">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-tags" aria-hidden="true"></i> <?= te('dash_bei_vifurushi') ?></h3>
                <a class="t5-btn t5-btn-sm" href="setup_tariffs.php">
                    <i class="fa-solid fa-pen"></i> <?= te('hariri') ?></a>
            </div>
            <?php $tariffs_result->data_seek(0); ?>
            <?php if ($tariffs_result->num_rows === 0): ?>
                <div class="t5-card-body">
                    <div class="t5-empty" style="padding:var(--s-5) 0">
                        <div class="t5-empty-icon"><i class="fa-solid fa-tags" aria-hidden="true"></i></div>
                        <h3><?= te('dash_hakuna_kifurushi') ?></h3>
                        <p>Weka bei ili wateja waweze kununua.</p>
                        <a class="t5-btn t5-btn-primary t5-btn-sm" href="setup_tariffs.php">Weka vifurushi</a>
                    </div>
                </div>
            <?php else: ?>
            <div class="t5-table-scroll">
                <table class="t5-table">
                    <thead>
                        <tr><th><?= te('kifurushi') ?></th><th class="t5-num"><?= te('bei') ?></th><th class="t5-num"><?= te('siku') ?></th></tr>
                    </thead>
                    <tbody>
                    <?php while ($row = $tariffs_result->fetch_assoc()): ?>
                        <tr>
                            <td><?= h($row['package_type']) ?></td>
                            <td class="t5-num t5-mono"><?= h(number_format($row['price'])) ?>/=</td>
                            <td class="t5-num t5-mono t5-dim"><?= (int) $row['duration_days'] ?></td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Watumiaji active sasa ── -->
    <div class="t5-card t5-mb-5">
        <div class="t5-card-head">
            <h3><i class="fa-solid fa-users-line" aria-hidden="true"></i> <?= te('dash_watumiaji') ?></h3>
            <span class="t5-xs t5-dim"><?= (int) $count ?> sasa hivi</span>
        </div>
        <?php if (!$active_users_list): ?>
            <div class="t5-card-body">
                <div class="t5-empty" style="padding:var(--s-5) 0">
                    <div class="t5-empty-icon"><i class="fa-solid fa-users-line" aria-hidden="true"></i></div>
                    <h3><?= te('dash_hakuna_mtu') ?></h3>
                    <p>Watumiaji wanaoingia sasa wataonekana hapa.</p>
                </div>
            </div>
        <?php else: ?>
        <div class="t5-table-scroll">
            <table class="t5-table t5-table-stack">
                <thead>
                    <tr><th><?= te('jina_simu') ?></th><th>IP</th><th>Uptime</th><th>Data</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($active_users_list as $u): ?>
                    <tr>
                        <td data-label="Jina/Simu" class="t5-mono t5-strong"><?= h($u['user'] ?? '—') ?></td>
                        <td data-label="IP" class="t5-mono t5-sm t5-dim"><?= h($u['address'] ?? '—') ?></td>
                        <td data-label="Uptime" class="t5-mono t5-sm"><?= h($u['uptime'] ?? '—') ?></td>
                        <td data-label="Data" class="t5-mono t5-sm t5-dim">
                            <?= h($u['bytes-in'] ?? '—') ?>
                        </td>
                        <td data-label="">
                            <button class="t5-btn t5-btn-danger t5-btn-sm"
                                    onclick="kataInternet('<?= h($u['user'] ?? '') ?>')"
                                    title="Kata mtandao">
                                <i class="fa-solid fa-plug-circle-xmark"></i>
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- ── Wanaomaliza / Walioisha ── -->
    <div class="t5-grid t5-grid-2">
        <div class="t5-card">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-bell" style="color:var(--warn)" aria-hidden="true"></i> <?= te('dash_wanaomaliza') ?></h3>
            </div>
            <?php if (!$warning_query || mysqli_num_rows($warning_query) === 0): ?>
                <div class="t5-card-body">
                    <div class="t5-empty" style="padding:var(--s-5) 0">
                        <div class="t5-empty-icon"><i class="fa-solid fa-bell" aria-hidden="true"></i></div>
                        <h3>Hakuna anayemaliza</h3>
                        <p>Wateja wanaoisha ndani ya saa 24 wataonekana hapa.</p>
                    </div>
                </div>
            <?php else: ?>
            <div class="t5-table-scroll">
                <table class="t5-table t5-table-stack">
                    <thead><tr><th><?= te('simu') ?></th><th><?= te('kifurushi') ?></th><th><?= te('inaisha') ?></th><th></th></tr></thead>
                    <tbody>
                    <?php while ($w = mysqli_fetch_assoc($warning_query)): ?>
                        <tr>
                            <td data-label="Simu" class="t5-mono"><?= h($w['phone']) ?></td>
                            <td data-label="Kifurushi" class="t5-sm"><?= h($w['package_type']) ?></td>
                            <td data-label="Inaisha" class="t5-sm t5-dim">
                                <?= h(date('d/m H:i', strtotime($w['expiry_date']))) ?>
                            </td>
                            <td data-label="">
                                <div class="t5-row">
                                    <a class="t5-btn t5-btn-ghost t5-btn-sm"
                                       href="https://wa.me/<?= h(formatWA($w['phone'])) ?>"
                                       target="_blank" rel="noopener" title="WhatsApp">
                                        <i class="fa-brands fa-whatsapp"></i>
                                    </a>
                                    <button class="t5-btn t5-btn-sm"
                                            onclick="funguaRenewModal('<?= h($w['phone']) ?>','<?= h($w['package_type']) ?>')">
                                        Renew
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="t5-card">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-clock" style="color:var(--danger)" aria-hidden="true"></i> <?= te('dash_walioisha') ?></h3>
            </div>
            <?php if (!$expired_query || mysqli_num_rows($expired_query) === 0): ?>
                <div class="t5-card-body">
                    <div class="t5-empty" style="padding:var(--s-5) 0">
                        <div class="t5-empty-icon"><i class="fa-solid fa-clock" aria-hidden="true"></i></div>
                        <h3>Hakuna aliyeisha</h3>
                        <p>Wateja walioisha muda wataonekana hapa.</p>
                    </div>
                </div>
            <?php else: ?>
            <div class="t5-table-scroll">
                <table class="t5-table t5-table-stack">
                    <thead><tr><th><?= te('simu') ?></th><th><?= te('iliisha') ?></th><th><?= te('kifurushi') ?></th><th></th></tr></thead>
                    <tbody>
                    <?php while ($e = mysqli_fetch_assoc($expired_query)): ?>
                        <tr>
                            <td data-label="Simu" class="t5-mono"><?= h($e['phone']) ?></td>
                            <td data-label="Iliisha" class="t5-sm t5-dim">
                                <?= h(date('d/m H:i', strtotime($e['expiry_date']))) ?>
                            </td>
                            <td data-label="Kifurushi" class="t5-sm"><?= h($e['package_type']) ?></td>
                            <td data-label="">
                                <div class="t5-row">
                                    <a class="t5-btn t5-btn-ghost t5-btn-sm"
                                       href="https://wa.me/<?= h(formatWA($e['phone'])) ?>"
                                       target="_blank" rel="noopener" title="WhatsApp">
                                        <i class="fa-brands fa-whatsapp"></i>
                                    </a>
                                    <button class="t5-btn t5-btn-sm"
                                            onclick="funguaRenewModal('<?= h($e['phone']) ?>','<?= h($e['package_type']) ?>')">
                                        Renew
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endwhile; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>


<!-- Sehemu zote tatu zimehama mfumo mpya. Kifuniko cha .t5-legacy
     kimeondolewa: sheria zake za `table`, `th`, `input` zilikuwa
     zinashinda zile za assets/tech5g.css. Kilichobaki cha zamani ni
     MODALS pekee, na hizo zina sheria zao zisizo kwenye scope. -->
    <!-- ══ VOCHA MFUMO ══════════════════════════════════════════════
         ID/class/data-* ZOTE zimehifadhiwa kwa JS: vmFilter() inasoma
         data-code/phone/pkg/status/sync; vmUpdateSelected() inasoma
         .vm-check pamoja na data-code/pkg/price/days (vmPrintSelected
         inazitumia); vmFutaMoja inaondoa #vmr-{id}. -->
    <div id="vocha" class="t5-tab" data-sehemu hidden>

        <div class="t5-grid t5-grid-4 t5-mb-5">
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-ticket" aria-hidden="true"></i></span> <?= te('vocha_zote') ?></div>
                <div class="t5-stat-value"><?= h(number_format($vm_stats['total'])) ?></div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span> <?= te('hali_haijatumika') ?></div>
                <div class="t5-stat-value"><?= h(number_format($vm_stats['unused'])) ?></div>
                <div class="t5-stat-meta">zinasubiri mteja</div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span> <?= te('hali_imetumika') ?></div>
                <div class="t5-stat-value"><?= h(number_format($vm_stats['used'])) ?></div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i></span> <?= te('vocha_zipo_routerni') ?></div>
                <div class="t5-stat-value"><?= h(number_format($vm_stats['synced'])) ?></div>
                <?php if ((int) $vm_stats['total'] > (int) $vm_stats['synced']): ?>
                    <div class="t5-stat-meta" style="color:var(--warn-ink)">
                        <?= h(number_format((int) $vm_stats['total'] - (int) $vm_stats['synced'])) ?> hazijapanda
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="t5-card">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i> <?= te('vocha_mfumo') ?></h3>
                <div class="t5-row t5-wrap">
                    <button class="t5-btn t5-btn-primary t5-btn-sm" onclick="vmFunguaGenModal()">
                        <i class="fa-solid fa-plus"></i> <?= te('vocha_tengeneza') ?></button>
                    <!-- Kitufe hiki HAKIKUWEPO KABISA. Modal #vochaModal,
                         tengenezaVochaBure() na mode=free kwenye
                         generate_vouchers.php vyote vilikuwepo tangu mwanzo,
                         lakini hakuna kilichokuwa kinaifungua - kipengele
                         kilikuwa hakifikiki kwa njia yoyote. -->
                    <button class="t5-btn t5-btn-sm" onclick="funguaModal('vochaModal')">
                        <i class="fa-solid fa-gift"></i> <?= te('vocha_bure') ?></button>
                    <button class="t5-btn t5-btn-sm" onclick="vmPrintSelected()">
                        <i class="fa-solid fa-print"></i> <?= te('vocha_chapisha') ?></button>
                    <button class="t5-btn t5-btn-danger t5-btn-sm" id="vm-futa-btn" hidden
                            onclick="vmFutaZilizochaguliwa()">
                        <i class="fa-solid fa-trash-can"></i> <?= te('vocha_futa_zilizo') ?></button>
                </div>
            </div>

            <div class="t5-card-body" style="padding-bottom:0">
                <div class="t5-filters">
                    <div class="t5-search">
                        <i class="fa-solid fa-magnifying-glass t5-search-icon" aria-hidden="true"></i>
                        <input class="t5-input" type="text" id="vmSearch"
                               placeholder="Tafuta kodi au namba ya simu..." oninput="vmFilter()">
                    </div>
                    <select class="t5-select" id="vmFilterPkg" onchange="vmFilter()" style="width:auto">
                        <option value="">Vifurushi vyote</option>
                        <option value="siku">Siku</option>
                        <option value="wiki">Wiki</option>
                        <option value="mwezi">Mwezi</option>
                    </select>
                    <select class="t5-select" id="vmFilterStatus" onchange="vmFilter()" style="width:auto">
                        <option value="">Hali zote</option>
                        <option value="unused">Haijatumika</option>
                        <option value="used">Imetumika</option>
                        <option value="expired">Imeisha</option>
                    </select>
                    <select class="t5-select" id="vmFilterSync" onchange="vmFilter()" style="width:auto">
                        <option value="">Sync zote</option>
                        <option value="1">Ipo routerni</option>
                        <option value="0">Haijapanda</option>
                    </select>

                    <div class="t5-spacer"></div>
                    <span class="t5-xs t5-dim">
                        Inaonyesha: <strong id="vm-visible"><?= (int) $vm_stats['total'] ?></strong>
                    </span>
                    <span class="t5-xs" id="vm-sel-count" style="color:var(--blue-700)" hidden>
                        <i class="fa-solid fa-check-double"></i>
                        <strong id="vm-sel-num">0</strong> zimechaguliwa
                    </span>
                </div>
            </div>

            <div class="t5-table-scroll">
                <table class="t5-table t5-table-stack" id="vmTable">
                    <thead>
                        <tr>
                            <th style="width:36px">
                                <input type="checkbox" id="vmSelectAll" onchange="vmSelectAllFn(this)"
                                       aria-label="Chagua zote" style="width:15px;height:15px;cursor:pointer">
                            </th>
                            <th><?= te('vocha_kodi') ?></th><th><?= te('kifurushi') ?></th><th class="t5-num"><?= te('bei') ?></th>
                            <th class="t5-num"><?= te('siku') ?></th><th><?= te('simu') ?></th><th><?= te('hali') ?></th>
                            <th><?= te('vocha_zipo_routerni') ?></th><th><?= te('tarehe') ?></th><th></th>
                        </tr>
                    </thead>
                    <tbody id="vm-tbody">
                    <?php
                    if ($vm_list && $vm_list->num_rows > 0):
                        while ($row = $vm_list->fetch_assoc()):
                            $pb = packageBadge($row['package_type'] ?? '');
                            $sb = [
                                'unused'  => ['info',   'hourglass-half', 'Haijatumika'],
                                'used'    => ['good',   'circle-check',   'Imetumika'],
                                'expired' => ['muted',  'clock',          'Imeisha'],
                            ][$row['status']] ?? ['muted', 'question', $row['status']];
                    ?>
                        <tr id="vmr-<?= (int) $row['id'] ?>"
                            data-code="<?= h(strtolower($row['voucher_code'] ?? '')) ?>"
                            data-phone="<?= h(strtolower($row['phone'] ?? '')) ?>"
                            data-pkg="<?= h($pb['class']) ?>"
                            data-status="<?= h($row['status']) ?>"
                            data-sync="<?= (int) $row['mikrotik_synced'] ?>">
                            <td data-label="">
                                <input type="checkbox" class="vm-check" value="<?= (int) $row['id'] ?>"
                                       data-code="<?= h($row['voucher_code'] ?? '') ?>"
                                       data-pkg="<?= h($row['package_type'] ?? '') ?>"
                                       data-price="<?= h($row['price'] ?? 0) ?>"
                                       data-days="<?= h($row['duration_days'] ?? 1) ?>"
                                       onchange="vmUpdateSelected()" aria-label="Chagua vocha"
                                       style="width:15px;height:15px;cursor:pointer">
                            </td>
                            <td data-label="Kodi">
                                <span class="t5-mono t5-strong"><?= h($row['voucher_code'] ?? '—') ?></span>
                                <button class="t5-btn t5-btn-ghost t5-btn-sm"
                                        onclick="vmCopyCode('<?= h($row['voucher_code'] ?? '') ?>')"
                                        aria-label="Nakili kodi" title="Nakili">
                                    <i class="fa-regular fa-copy"></i>
                                </button>
                            </td>
                            <td data-label="Kifurushi"><?= t5Badge('info', 'ticket', $pb['label']) ?></td>
                            <td data-label="Bei" class="t5-num t5-mono"><?= h(number_format($row['price'] ?? 0)) ?></td>
                            <td data-label="Siku" class="t5-num t5-mono t5-dim"><?= h($row['duration_days'] ?? '—') ?></td>
                            <td data-label="Simu" class="t5-mono t5-sm">
                                <?= $row['phone'] ? h($row['phone']) : '<span class="t5-dim">&mdash;</span>' ?>
                            </td>
                            <td data-label="Hali"><?= t5Badge($sb[0], $sb[1], $sb[2]) ?></td>
                            <td data-label="Routerni">
                                <?= $row['mikrotik_synced']
                                    ? t5Badge('good', 'circle-check', 'ipo')
                                    : t5Badge('muted', 'minus', 'local') ?>
                            </td>
                            <td data-label="Tarehe" class="t5-xs t5-dim t5-nowrap">
                                <?= h(date('d/m/Y H:i', strtotime($row['created_at']))) ?>
                            </td>
                            <td data-label="">
                                <div class="t5-row">
                                    <?php if (!$row['phone']): ?>
                                    <button class="t5-btn t5-btn-sm"
                                            onclick="vmAssignPhone(<?= (int) $row['id'] ?>,'<?= h($row['voucher_code'] ?? '') ?>')">
                                        <i class="fa-solid fa-user-plus"></i> <?= te('vocha_kabidhi') ?></button>
                                    <?php endif; ?>
                                    <button class="t5-btn t5-btn-danger t5-btn-sm"
                                            onclick="vmFutaMoja(<?= (int) $row['id'] ?>)" aria-label="Futa vocha">
                                        <i class="fa-solid fa-trash-can"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr id="vm-empty">
                            <td colspan="10">
                                <div class="t5-empty" style="padding:var(--s-5) 0">
                                    <div class="t5-empty-icon">
                                        <i class="fa-solid fa-ticket-simple" aria-hidden="true"></i>
                                    </div>
                                    <h3><?= te('vocha_hakuna') ?></h3>
                                    <p>Bonyeza "Tengeneza vocha" kuanza.</p>
                                    <button class="t5-btn t5-btn-primary t5-btn-sm" onclick="vmFunguaGenModal()">
                                        <i class="fa-solid fa-plus"></i> <?= te('vocha_tengeneza') ?></button>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div><!-- END #vocha -->


    <!-- ══ SECTION 3: VOCHA ZILIZOTUMIKA ══ -->
    <!-- ══ VOCHA ZILIZOTUMIKA ═══════════════════════════════════════
         ID na data-* ZOTE zimehifadhiwa: vuFilter() inasoma
         data-phone/code/pkg/exp, vuSelectAll/vuUpdateSelected
         zinasoma .vu-check, na vuFutaMoja inaondoa #vur-{id}. -->
    <div id="voucher-used" class="t5-tab" data-sehemu hidden>

        <div class="t5-grid t5-grid-4 t5-mb-5">
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span>
                    Jumla zilizotumika
                </div>
                <div class="t5-stat-value"><?= h(number_format($vu_total)) ?></div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-calendar-day" aria-hidden="true"></i></span>
                    Zilizotumika leo
                </div>
                <div class="t5-stat-value"><?= h(number_format($vu_leo)) ?></div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
                    Mapato ya used
                </div>
                <div class="t5-stat-value"><?= h(number_format($vu_mapato)) ?></div>
                <div class="t5-stat-meta">TSh</div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">
                    <span class="t5-stat-icon"><i class="fa-solid fa-wifi" aria-hidden="true"></i></span>
                    Bado hai
                </div>
                <div class="t5-stat-value"><?= h(number_format($vu_active)) ?></div>
                <div class="t5-stat-meta">hazijaisha muda</div>
            </div>
        </div>

        <div class="t5-card">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-list-check" aria-hidden="true"></i> <?= te('vocha_zilizotumika') ?></h3>
                <span class="t5-xs t5-dim">
                    Zinaonyeshwa: <strong id="vuVisible"><?= (int) $vu_total ?></strong>
                </span>
            </div>

            <div class="t5-card-body" style="padding-bottom:0">
                <div class="t5-filters">
                    <div class="t5-search">
                        <i class="fa-solid fa-magnifying-glass t5-search-icon" aria-hidden="true"></i>
                        <input class="t5-input" type="text" id="vuSearch"
                               placeholder="Saka namba ya simu au kodi..." oninput="vuFilter()">
                    </div>
                    <select class="t5-select" id="vuFilterPkg" onchange="vuFilter()" style="width:auto">
                        <option value="">Vifurushi vyote</option>
                        <option value="siku">Siku</option>
                        <option value="wiki">Wiki</option>
                        <option value="mwezi">Mwezi</option>
                    </select>
                    <select class="t5-select" id="vuFilterExp" onchange="vuFilter()" style="width:auto">
                        <option value="">Hali zote</option>
                        <option value="active">Bado hai</option>
                        <option value="expired">Zimeisha</option>
                    </select>

                    <div class="t5-spacer"></div>

                    <div id="vuSelectedInfo" class="t5-row" hidden>
                        <span class="t5-sm t5-dim"><span id="vuSelNum">0</span> zimechaguliwa</span>
                        <button class="t5-btn t5-btn-danger t5-btn-sm" onclick="vuFutaNyingi()">
                            <i class="fa-solid fa-trash-can"></i> Futa
                        </button>
                    </div>
                </div>
            </div>

            <div class="t5-table-scroll">
                <table class="t5-table t5-table-stack" id="vuTable">
                    <thead>
                        <tr>
                            <th style="width:36px">
                                <input type="checkbox" id="vuSelectAll" onchange="vuSelectAll(this)"
                                       aria-label="Chagua zote" style="width:15px;height:15px;cursor:pointer">
                            </th>
                            <th><?= te('simu') ?></th><th><?= te('kifurushi') ?></th><th><?= te('vocha_kodi') ?></th>
                            <th class="t5-num"><?= te('bei') ?></th><th><?= te('muamala') ?></th>
                            <th><?= te('ilianzishwa') ?></th><th><?= te('inaisha') ?></th><th></th>
                        </tr>
                    </thead>
                    <tbody id="vu-tbody">
                    <?php
                    if ($vu_query && mysqli_num_rows($vu_query) > 0):
                        while ($row = mysqli_fetch_assoc($vu_query)):
                            $b  = packageBadge($row['package_type'] ?? '');
                            $et = strtotime($row['expiry_date'] ?? '');
                            $df = $et - time();
                            // Beji ya kuisha: rangi + IKONI + maandishi
                            if     ($et && $df > 86400) { $eb = ['good',  'circle-check']; }
                            elseif ($et && $df > 0)     { $eb = ['warn',  'clock']; }
                            else                        { $eb = ['danger','circle-xmark']; }
                            $elabel   = $et ? date('d/m/Y H:i', $et) : '—';
                            $clabel   = date('d/m/Y H:i', strtotime($row['created_at']));
                            $exp_data = ($df > 0) ? 'active' : 'expired';
                    ?>
                        <tr id="vur-<?= (int) $row['id'] ?>"
                            data-phone="<?= h(strtolower($row['phone'] ?? '')) ?>"
                            data-code="<?= h(strtolower($row['voucher_code'] ?? '')) ?>"
                            data-pkg="<?= h($b['class']) ?>"
                            data-exp="<?= h($exp_data) ?>">
                            <td data-label="">
                                <input type="checkbox" class="vu-check" value="<?= (int) $row['id'] ?>"
                                       onchange="vuUpdateSelected()" aria-label="Chagua vocha"
                                       style="width:15px;height:15px;cursor:pointer">
                            </td>
                            <td data-label="Simu" class="t5-mono t5-strong"><?= h($row['phone'] ?? '—') ?></td>
                            <td data-label="Kifurushi"><?= t5Badge('info', 'ticket', $b['label']) ?></td>
                            <td data-label="Kodi" class="t5-mono t5-sm"><?= h($row['voucher_code'] ?? '—') ?></td>
                            <td data-label="Bei" class="t5-num t5-mono"><?= h(number_format($row['price'] ?? 0)) ?></td>
                            <td data-label="Muamala" class="t5-sm t5-dim"><?= h($row['payment_method'] ?? '—') ?></td>
                            <td data-label="Ilianzishwa" class="t5-xs t5-dim t5-nowrap"><?= h($clabel) ?></td>
                            <td data-label="Inaisha" class="t5-nowrap">
                                <?= t5Badge($eb[0], $eb[1], $elabel) ?>
                            </td>
                            <td data-label="">
                                <button class="t5-btn t5-btn-danger t5-btn-sm"
                                        onclick="vuFutaMoja(<?= (int) $row['id'] ?>)"
                                        aria-label="Futa vocha">
                                    <i class="fa-solid fa-trash-can"></i>
                                </button>
                            </td>
                        </tr>
                    <?php endwhile; else: ?>
                        <tr id="vu-empty-row">
                            <td colspan="9">
                                <div class="t5-empty" style="padding:var(--s-5) 0">
                                    <div class="t5-empty-icon">
                                        <i class="fa-solid fa-ticket-simple" aria-hidden="true"></i>
                                    </div>
                                    <h3>Hakuna vocha zilizotumika</h3>
                                    <p>Vocha zitakapotumika na wateja, zitaonekana hapa.</p>
                                </div>
                            </td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div><!-- END #voucher-used -->


    <!-- ══ SECTION 4: MIPANGILIO ══ -->
    <!-- ══ MIPANGILIO ═══════════════════════════════════════════════
         ID za vipengele vya fomu ZIMEHIFADHIWA: acc_email, acc_phone,
         new_password, confirm_password, alert_email, notify_enabled,
         allowed_ips, mp-tariff-grid, mp-empty-tariffs, mp-tariff-{id}.
         JS (mpSaveAccount, mpChangePassword, mpSaveAlertSettings,
         mpSaveWhitelist, mpFutaTariff, mpFunguaEditTariff) inazitegemea. -->
    <div id="mipangilio" class="t5-tab" data-sehemu hidden>

        <!-- 1) VIFURUSHI -->
        <div class="t5-card t5-mb-5">
            <div class="t5-card-head">
                <h3><i class="fa-solid fa-tags" aria-hidden="true"></i> <?= te('mip_bei_vifurushi') ?></h3>
                <button class="t5-btn t5-btn-primary t5-btn-sm" onclick="mpFunguaAddTariff()">
                    <i class="fa-solid fa-plus"></i> <?= te('mip_tengeneza_kif') ?></button>
            </div>
            <div class="t5-card-body">
                <div class="t5-grid t5-grid-3" id="mp-tariff-grid">
                <?php
                $mp_tariffs->data_seek(0);
                if ($mp_tariffs->num_rows > 0):
                    while ($row = $mp_tariffs->fetch_assoc()):
                        $ikoni = 'calendar-plus';
                        $p = strtolower($row['package_type']);
                        if (strpos($p,'siku') !== false || strpos($p,'daily') !== false)  { $ikoni = 'clock'; }
                        elseif (strpos($p,'wiki') !== false || strpos($p,'weekly') !== false) { $ikoni = 'calendar-days'; }
                ?>
                    <div class="t5-card" id="mp-tariff-<?= (int) $row['id'] ?>" style="box-shadow:none">
                        <div class="t5-card-body">
                            <div class="t5-row" style="align-items:flex-start;gap:var(--s-3)">
                                <span class="t5-stat-icon"><i class="fa-solid fa-<?= h($ikoni) ?>" aria-hidden="true"></i></span>
                                <div style="flex:1;min-width:0">
                                    <div class="t5-strong"><?= h($row['package_type']) ?></div>
                                    <div class="t5-xs t5-dim">
                                        TSh <?= h(number_format($row['price'])) ?> &middot;
                                        siku <?= (int) $row['duration_days'] ?>
                                    </div>
                                    <?php if (!empty($row['speed'])): ?>
                                        <div style="margin-top:var(--s-2)">
                                            <?= t5Badge('info', 'gauge-high', $row['speed']) ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="t5-card-foot">
                            <div class="t5-row" style="justify-content:flex-end">
                                <button class="t5-btn t5-btn-sm"
                                        onclick='mpFunguaEditTariff(<?= json_encode($row) ?>)'>
                                    <i class="fa-solid fa-pen"></i> <?= te('hariri') ?></button>
                                <button class="t5-btn t5-btn-danger t5-btn-sm"
                                        onclick="mpFutaTariff(<?= (int) $row['id'] ?>,'<?= h($row['package_type']) ?>')"
                                        aria-label="Futa kifurushi">
                                    <i class="fa-solid fa-trash-can"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endwhile; else: ?>
                    <p class="t5-dim t5-sm" id="mp-empty-tariffs" style="grid-column:1/-1;margin:0">
                        Hujaongeza kifurushi chochote bado. Bonyeza "Tengeneza kifurushi" kuanza.
                    </p>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="t5-grid t5-grid-2 t5-mb-5">
            <!-- 2) AKAUNTI -->
            <div class="t5-card">
                <div class="t5-card-head">
                    <h3><i class="fa-solid fa-user-gear" aria-hidden="true"></i> <?= te('mip_taarifa_akaunti') ?></h3>
                </div>
                <form onsubmit="mpSaveAccount(event)">
                    <div class="t5-card-body">
                        <div class="t5-grid t5-grid-2">
                            <div class="t5-field">
                                <label class="t5-label"><?= te('mip_jina_mtumiaji') ?></label>
                                <input class="t5-input" type="text" disabled
                                       value="<?= h($account['username']) ?>">
                            </div>
                            <div class="t5-field">
                                <label class="t5-label"><?= te('mip_tarehe_kujiunga') ?></label>
                                <input class="t5-input" type="text" disabled
                                       value="<?= h(date('d M Y', strtotime($account['created_at']))) ?>">
                            </div>
                            <div class="t5-field">
                                <label class="t5-label" for="acc_email"><?= te('barua_pepe') ?></label>
                                <input class="t5-input" type="email" id="acc_email"
                                       value="<?= h($account['email'] ?? '') ?>" placeholder="email@example.com">
                            </div>
                            <div class="t5-field t5-mb-0">
                                <label class="t5-label" for="acc_phone">Namba ya simu</label>
                                <input class="t5-input" type="tel" id="acc_phone"
                                       value="<?= h($account['phone'] ?? '') ?>" placeholder="0712345678">
                            </div>
                        </div>
                    </div>
                    <div class="t5-card-foot" style="text-align:right">
                        <button class="t5-btn t5-btn-primary t5-btn-sm" type="submit">
                            <i class="fa-solid fa-floppy-disk"></i> Hifadhi taarifa
                        </button>
                    </div>
                </form>

                <form onsubmit="mpChangePassword(event)">
                    <div class="t5-card-body" style="border-top:1px solid var(--ink-100)">
                        <h4 class="t5-mb-3">
                            <i class="fa-solid fa-lock" style="color:var(--warn)" aria-hidden="true"></i> <?= te('mip_badilisha_nywila') ?></h4>
                        <div class="t5-grid t5-grid-2">
                            <div class="t5-field t5-mb-0">
                                <label class="t5-label" for="new_password"><?= te('mip_nywila_mpya') ?></label>
                                <input class="t5-input" type="password" id="new_password"
                                       placeholder="••••••••" minlength="6" required>
                            </div>
                            <div class="t5-field t5-mb-0">
                                <label class="t5-label" for="confirm_password">Thibitisha</label>
                                <input class="t5-input" type="password" id="confirm_password"
                                       placeholder="••••••••" minlength="6" required>
                            </div>
                        </div>
                    </div>
                    <div class="t5-card-foot" style="text-align:right">
                        <button class="t5-btn t5-btn-sm" type="submit">
                            <i class="fa-solid fa-key"></i> <?= te('mip_badilisha_nywila') ?></button>
                    </div>
                </form>
            </div>

            <!-- 3) MIKROTIK + 4) ALERT + 5) WHITELIST -->
            <div>
                <div class="t5-card t5-mb-4">
                    <div class="t5-card-head">
                        <h3><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i> <?= te('mip_hali_mikrotik') ?></h3>
                    </div>
                    <div class="t5-card-body">
                        <?php if ($mikrotik_online): ?>
                            <div class="t5-alert t5-alert-good t5-mb-0">
                                <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                                <div>
                                    <strong><?= te('mip_imeunganishwa') ?></strong>
                                    IP: <span class="t5-mono"><?= h($mikrotik_info['mikrotik_ip']) ?></span>
                                </div>
                            </div>
                        <?php elseif (!empty($mikrotik_info['mikrotik_ip'])): ?>
                            <div class="t5-alert t5-alert-warn t5-mb-0">
                                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                                <div>
                                    <strong><?= te('mip_haifikiki') ?></strong>
                                    IP: <span class="t5-mono"><?= h($mikrotik_info['mikrotik_ip']) ?></span><br>
                                    Hakikisha router iko mtandaoni, au wasiliana na msimamizi.
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="t5-alert t5-alert-info t5-mb-0">
                                <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                                <div>
                                    <strong><?= te('mip_hujaunganishwa') ?></strong>
                                    Wasiliana na msimamizi kuunganisha MikroTik yako.
                                </div>
                            </div>
                        <?php endif; ?>
                        <div class="t5-xs t5-dim" style="margin-top:var(--s-3)">
                            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
                            Mipangilio hii inasimamiwa na msimamizi.
                        </div>
                    </div>
                </div>

                <div class="t5-card t5-mb-4">
                    <div class="t5-card-head">
                        <h3><i class="fa-solid fa-envelope" aria-hidden="true"></i> <?= te('mip_arifa_router') ?></h3>
                    </div>
                    <form onsubmit="mpSaveAlertSettings(event)">
                        <div class="t5-card-body">
                            <div class="t5-field">
                                <label class="t5-label" for="alert_email"><?= te('mip_barua_arifa') ?></label>
                                <input class="t5-input" type="email" id="alert_email"
                                       value="<?= h($account['alert_email'] ?? '') ?>"
                                       placeholder="<?= h($account['email'] ?? 'email@example.com') ?>">
                                <div class="t5-hint">Wacha wazi kutumia barua pepe yako ya akaunti.</div>
                            </div>
                            <div class="t5-field t5-mb-0">
                                <label class="t5-row" style="cursor:pointer;gap:var(--s-2)">
                                    <input type="checkbox" id="notify_enabled" style="width:auto;margin:0"
                                           <?= ((int) ($account['notify_station_offline'] ?? 1) === 1) ? 'checked' : '' ?>>
                                    <span class="t5-sm">Nitumie arifa router ikizima</span>
                                </label>
                                <div class="t5-hint">
                                    Inatumwa kwa barua pepe NA SMS, mara moja kwa kila mabadiliko ya hali.
                                </div>
                            </div>
                        </div>
                        <div class="t5-card-foot" style="text-align:right">
                            <button class="t5-btn t5-btn-primary t5-btn-sm" type="submit">
                                <i class="fa-solid fa-floppy-disk"></i> <?= te('hifadhi') ?></button>
                        </div>
                    </form>
                </div>

                <div class="t5-card">
                    <div class="t5-card-head">
                        <h3><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> <?= te('mip_ip_whitelist') ?></h3>
                    </div>
                    <form onsubmit="mpSaveWhitelist(event)">
                        <div class="t5-card-body">
                            <div class="t5-field t5-mb-0">
                                <label class="t5-label" for="allowed_ips"><?= te('mip_ip_zinazoruhusiwa') ?></label>
                                <input class="t5-input t5-mono" type="text" id="allowed_ips"
                                       value="<?= h($mikrotik_info['allowed_ips'] ?? '') ?>"
                                       placeholder="10.64.0.0/22">
                                <div class="t5-hint">
                                    Tenganisha kwa koma. Hizi pekee ndizo zinazoruhusiwa kufikia API ya router.
                                </div>
                            </div>
                        </div>
                        <div class="t5-card-foot" style="text-align:right">
                            <button class="t5-btn t5-btn-primary t5-btn-sm" type="submit">
                                <i class="fa-solid fa-floppy-disk"></i> Hifadhi whitelist
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- 6) MADAI  7) MSINGI — mantiki ya PESA haijaguswa.
             Zimefungwa kwenye .t5-remap ili tokens zao za zamani
             (var(--good), var(--ink-500)) zielekee palette MPYA
             bila kuandika upya hesabu zilizo ndani. -->
        <div class="t5-remap">
<?php
        // ── 6) MADAI YA KUREJESHA PESA (KUSOMA PEKEE) ──
        // Inaonekana TU kama reseller huyu ana dai. Hesabu zinafanyika
        // kwenye SQL (DECIMAL ni sahihi kabisa), hivyo ukurasa huu hauhitaji
        // recovery_helper.php.
        //
        // KINACHOONEKANA: dai lake, alicholipa, kilichobaki, risiti zake.
        // KINACHOFICHWA: evidence_ref, notes, basis/netting (mazungumzo ya
        // ndani ya menejimenti), ukaguzi, na majina ya staff.
        // try/catch NI LAZIMA: PHP 8.1+ huwasha MYSQLI_REPORT_STRICT, hivyo
        // jedwali lisilokuwepo hutupa exception. Kabla migration ya
        // 2026-10-29 kutekelezwa, hiyo ingeZIMA dashboard ya KILA reseller.
        // Hapa kipengele kinajificha kimyakimya badala ya kuangusha ukurasa,
        // hivyo mpangilio wa deploy (faili kwanza au migration kwanza)
        // hauna umuhimu.
        $my_claims   = [];
        $my_receipts = [];
        try {
            $st = $conn->prepare(
                "SELECT c.claim_ref, c.claim_amount, c.currency, c.status, c.opened_at,
                        IFNULL((SELECT SUM(r.applied_amount) FROM recovery_receipts r
                                 WHERE r.claim_id = c.id), 0) paid_amount,
                        IFNULL((SELECT SUM(w.waived_amount) FROM recovery_waivers w
                                 WHERE w.claim_id = c.id), 0) waived_amount,
                        c.claim_amount
                          - IFNULL((SELECT SUM(r.applied_amount) FROM recovery_receipts r
                                     WHERE r.claim_id = c.id), 0)
                          - IFNULL((SELECT SUM(w.waived_amount) FROM recovery_waivers w
                                     WHERE w.claim_id = c.id), 0) outstanding_amount,
                        c.id cid
                   FROM recovery_claims c
                  WHERE c.user_id = ? AND c.status <> 'void'
                  ORDER BY c.opened_at DESC"
            );
            $st->bind_param('i', $my_id);
            $st->execute();
            $rs = $st->get_result();
            while ($row = $rs->fetch_assoc()) $my_claims[] = $row;
            $st->close();

            if ($my_claims) {
                $st = $conn->prepare(
                    "SELECT r.receipt_ref, r.claim_id, r.method, r.external_reference,
                            r.instrument_reference, r.value_date, r.gross_amount,
                            r.fee_amount, r.net_amount, r.applied_amount, r.fee_borne_by,
                            r.gateway_verified
                       FROM recovery_receipts r
                      WHERE r.user_id = ? ORDER BY r.value_date, r.id"
                );
                $st->bind_param('i', $my_id);
                $st->execute();
                $rs = $st->get_result();
                while ($row = $rs->fetch_assoc()) $my_receipts[] = $row;
                $st->close();
            }
        } catch (Throwable $e) {
            // Jedwali bado halipo (migration haijakimbia) au hitilafu nyingine.
            // Dashboard inaendelea; kipengele hiki kinajificha.
            $my_claims = [];
        }

        if ($my_claims):
        ?>
        <section class="panel">
            <div class="panel-title"><h3><i class="fa-solid fa-scale-balanced"></i> Madai ya Kurejesha Pesa</h3></div>
            <p style="font-size:12px;color:var(--text-dim);margin-bottom:14px;line-height:1.6;">
                Hapa ni rekodi ya deni lililodaiwa na pesa uliyorejesha. Risiti hizi
                <strong>hazibadilishi salio lako</strong> na <strong>haziathiri cash-out</strong> —
                ni uthibitisho wa pesa iliyoingia kwa dai lililoorodheshwa pekee.
            </p>

            <?php foreach ($my_claims as $c): ?>
                <div style="border:1px solid var(--border);border-radius:10px;padding:14px;margin-bottom:14px;">
                    <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
                        <strong style="font-family:ui-monospace,monospace;font-size:13px;"><?php echo htmlspecialchars($c['claim_ref']); ?></strong>
                        <span style="font-size:12px;color:var(--text-dim);">
                            <?php echo htmlspecialchars(strtoupper($c['status'])); ?>
                        </span>
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;font-size:13px;">
                        <div><span style="color:var(--text-dim);font-size:11px;display:block;">Dai la awali</span>
                             TSh <?php echo number_format((float)$c['claim_amount'], 2); ?></div>
                        <div><span style="color:var(--text-dim);font-size:11px;display:block;">Ulicholipa</span>
                             TSh <?php echo number_format((float)$c['paid_amount'], 2); ?></div>
                        <?php if ((float)$c['waived_amount'] > 0): ?>
                        <div><span style="color:var(--text-dim);font-size:11px;display:block;">Ulioachiwa</span>
                             TSh <?php echo number_format((float)$c['waived_amount'], 2); ?></div>
                        <?php endif; ?>
                        <div><span style="color:var(--text-dim);font-size:11px;display:block;">Kilichobaki</span>
                             <strong>TSh <?php echo number_format((float)$c['outstanding_amount'], 2); ?></strong></div>
                    </div>

                    <?php
                    $rows = array_filter($my_receipts, fn($r) => (int)$r['claim_id'] === (int)$c['cid']);
                    if ($rows): ?>
                    <div style="overflow-x:auto;margin-top:12px;">
                    <table style="width:100%;border-collapse:collapse;font-size:12px;">
                        <tr style="color:var(--text-dim);text-align:left;">
                            <th style="padding:6px 8px;">Risiti</th><th style="padding:6px 8px;"><?= te('tarehe') ?></th>
                            <th style="padding:6px 8px;">Njia</th><th style="padding:6px 8px;">Rejea</th>
                            <th style="padding:6px 8px;text-align:right;">Ulilipa</th>
                            <th style="padding:6px 8px;text-align:right;">Ada</th>
                            <th style="padding:6px 8px;text-align:right;">Imepunguza deni</th>
                        </tr>
                        <?php foreach ($rows as $r): ?>
                        <tr style="border-top:1px solid var(--border);">
                            <td style="padding:6px 8px;font-family:ui-monospace,monospace;"><?php echo htmlspecialchars($r['receipt_ref']); ?></td>
                            <td style="padding:6px 8px;"><?php echo htmlspecialchars($r['value_date']); ?></td>
                            <td style="padding:6px 8px;"><?php echo htmlspecialchars($r['method']); ?>
                                <?php echo $r['gateway_verified'] ? ' ✓' : ''; ?></td>
                            <td style="padding:6px 8px;font-family:ui-monospace,monospace;font-size:11px;">
                                <?php echo htmlspecialchars($r['instrument_reference'] ?: $r['external_reference']); ?></td>
                            <td style="padding:6px 8px;text-align:right;">TSh <?php echo number_format((float)$r['gross_amount'], 2); ?></td>
                            <td style="padding:6px 8px;text-align:right;">TSh <?php echo number_format((float)$r['fee_amount'], 2); ?></td>
                            <td style="padding:6px 8px;text-align:right;"><strong>TSh <?php echo number_format((float)$r['applied_amount'], 2); ?></strong></td>
                        </tr>
                        <?php endforeach; ?>
                    </table>
                    </div>
                    <?php if ((float)$c['outstanding_amount'] > 0): ?>
                        <p style="font-size:12px;color:var(--accent);margin:10px 0 0;line-height:1.6;">
                            Deni hili bado halijakamilika. Ada ya mtandao inayokatwa wakati
                            unatuma pesa hupunguza kinachotufikia, hivyo kilichopunguza deni
                            kinaweza kuwa chini ya ulicholipa.
                        </p>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>


        <?php
        // ══════════════════════════════════════════════════════════
        //  MSINGI MPYA WA KUANZIA (New Opening Balance)
        //
        //  ⚠️ NAMBA HIZI SIYO PESA INAYOWEZA KUTOLEWA. Ni kumbukumbu
        //  za upatanishi. Zinaonyeshwa KANDO ya salio halisi ili
        //  reseller aone tofauti, siyo badala yake.
        //
        //  HAKUNA kujumlisha msingi + salio mahali popote hapa.
        //  Misingi ya MTIRIRIKO (mauzo ya kipindi) na AKIBA (salio la
        //  wakati mmoja) zinajumlishwa TOFAUTI - haviwezi kuchanganywa.
        //
        //  Kipengele kinajificha kimyakimya kama migration haijakimbia,
        //  ili mpangilio wa deploy usiangushe dashboard ya mtu yeyote.
        // ══════════════════════════════════════════════════════════
        $my_baselines = [];
        $my_live = [];
        try {
            $my_baselines = baselineList($conn, $my_id);
            if ($my_baselines) {
                $my_live = getOwnerRouterBalances($conn, $my_id)['routers'] ?? [];
            }
        } catch (Throwable $e) {
            $my_baselines = [];
        }

        if ($my_baselines):
            $lbl = ['verified_net_sales_for_period' => 'Mauzo ya kipindi',
                    'available_balance_at'          => 'Salio la wakati mmoja'];
            $by_router = [];
            foreach ($my_baselines as $bb) { $by_router[(int)$bb['router_id']][] = $bb; }
        ?>
        <section class="panel">
            <div class="panel-title"><h3><i class="fa-solid fa-flag-checkered"></i> Msingi Mpya wa Kuanzia</h3></div>

            <div style="border:1px solid #F0C27A;background:var(--warn-soft);
                        border-radius:10px;padding:12px 14px;margin-bottom:14px;
                        font-size:12.5px;line-height:1.65;color:var(--warn-ink);">
                <strong>Hizi ni namba za KUMBUKUMBU, siyo pesa mpya.</strong>
                Zinaonyesha mahali upatanishi wa mahesabu ulipoanzia —
                <strong>HAZIJAWEKWA kwenye salio lako</strong>, hazitokani na
                malipo mapya, na <strong>HAZIWEZI kutolewa</strong>.
                Salio lako halisi linalopatikana linaonyeshwa kando ya kila router.
            </div>

            <?php foreach ($by_router as $rid => $rows):
                    $live = $my_live[$rid] ?? null; ?>
                <div style="border:1px solid var(--border);border-radius:10px;padding:14px;margin-bottom:12px;">
                    <div style="font-weight:600;font-size:14px;margin-bottom:10px;">
                        <?php echo htmlspecialchars($rows[0]['router_label'] ?? ('Router ' . $rid)); ?>
                        <span style="color:var(--text-dim);font-weight:400;font-size:12px;">· router <?php echo (int)$rid; ?></span>
                    </div>
                    <?php foreach ($rows as $bb): ?>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;font-size:13px;margin-bottom:8px;">
                        <div>
                            <span style="color:var(--text-dim);font-size:11px;display:block;">
                                Msingi · <?php echo htmlspecialchars($lbl[$bb['basis']] ?? $bb['basis']); ?>
                            </span>
                            TSh <?php echo number_format((float)$bb['opening_amount'], 2); ?>
                            <?php if ((int)$bb['verified'] !== 1): ?>
                                <span style="color:var(--warn-ink);font-size:11px;display:block;margin-top:2px;">
                                    haijathibitishwa (ledger: TSh <?php echo number_format((float)$bb['led_position'], 2); ?>)
                                </span>
                            <?php endif; ?>
                        </div>
                        <div>
                            <span style="color:var(--text-dim);font-size:11px;display:block;">Inahusu</span>
                            <?php echo htmlspecialchars(substr((string)$bb['effective_at'], 0, 16)); ?>
                            <span style="color:var(--text-dim);font-size:11px;"> UTC</span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <div style="border-top:1px solid var(--border);margin-top:8px;padding-top:8px;font-size:13px;">
                        <span style="color:var(--text-dim);font-size:11px;display:block;">
                            Salio HALISI linalopatikana sasa (hili ndilo la cash-out)
                        </span>
                        <strong>TSh <?php echo $live ? number_format((float)$live['available'], 2) : '0.00'; ?></strong>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php
            // Routers zisizo na msingi - zinatajwa WAZI badala ya kuachwa kimya.
            $pending = [];
            foreach (($my_live ?: []) as $rid => $rr) {
                if (!isset($by_router[$rid])) $pending[] = $rr['router_label'] ?: ('Router ' . $rid);
            }
            if ($pending): ?>
                <div style="font-size:12.5px;color:var(--text-dim);margin-bottom:12px;">
                    <strong><?php echo htmlspecialchars(implode(', ', $pending)); ?></strong> —
                    inasubiri upatanishi (hakuna msingi uliowekwa bado).
                </div>
            <?php endif; ?>

            <?php
            $tot_flow  = baselineTotalByBasis($my_baselines, 'verified_net_sales_for_period');
            $tot_stock = baselineTotalByBasis($my_baselines, 'available_balance_at');
            ?>
            <div style="border-top:1px solid var(--border);padding-top:12px;font-size:13px;line-height:1.8;">
                <div>Jumla ya misingi ya <strong>mauzo ya kipindi</strong>:
                     TSh <?php echo number_format((float)$tot_flow, 2); ?></div>
                <div>Jumla ya misingi ya <strong>salio la wakati mmoja</strong>:
                     TSh <?php echo number_format((float)$tot_stock, 2); ?></div>
                <div style="color:var(--text-dim);font-size:12px;margin-top:6px;">
                    Jumla hizi mbili <strong>HAZIJUMLISHWI pamoja</strong> — moja ni mauzo ya
                    kipindi, nyingine ni hali ya wakati mmoja. Na <strong>hakuna hata moja
                    inayoongezwa kwenye salio lako</strong>.
                </div>
            </div>
        </section>
        <?php endif; ?>

        </div><!-- END .t5-remap -->
    </div><!-- END #mipangilio - KUFUNGA HALISI.
         Sehemu hii ilikuwa inafungwa na tagi ya kufunga iliyokaa CHINI ya
         modals zote, hivyo modals 7 zilikuwa NDANI yake. Sehemu isiyo hai ni
         display:none (.t5-tab[hidden]), kwa hiyo modal yoyote iliyofunguliwa
         haikuonekana kamwe na kitufe kilionekana "hakifanyi kazi". -->



<!-- </main> ya zamani imeondolewa: t5Foot() ndiyo inafunga <main> sasa -->
<!-- ══════════════════════════════════════
     MODALS
══════════════════════════════════════ -->

<!-- Modal: Hariri Kifurushi (Dashboard quick edit) -->
<div class="modal-overlay" id="tariffModal">
    <div class="modal-content">
        <div class="modal-header">
            <h4><i class="fa-solid fa-pen-to-square"></i> <span id="modalTitle">Hariri Kifurushi</span></h4>
            <button class="modal-close-x" onclick="fungaModal('tariffModal')">&times;</button>
        </div>
        <form onsubmit="saveTariffChanges(event)">
            <input type="hidden" id="edit_bando_id">
            <div class="modal-label">Bei Mpya (Tsh)</div>
            <input type="number" id="edit_price" class="modal-input" required min="0" placeholder="Ingiza bei mpya">
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="fungaModal('tariffModal')"><?= te('ghairi') ?></button>
                <button type="submit" class="btn-save"><i class="fa-solid fa-floppy-disk"></i> <?= te('hifadhi') ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Vocha ya Bure -->
<div class="modal-overlay" id="vochaModal">
    <div class="modal-content">
        <div class="modal-header">
            <h4><i class="fa-solid fa-gift"></i> Gawa Vocha ya Bure</h4>
            <button class="modal-close-x" onclick="fungaModal('vochaModal')">&times;</button>
        </div>
        <div class="modal-label">Namba ya Simu ya Mteja (hiari)</div>
        <input type="tel" id="vochaBurePhone" class="modal-input" placeholder="0712 345 678">
        <div class="modal-label">Chagua Aina ya Kifurushi</div>
        <select id="mudaWaBure" class="modal-select-field">
            <?php
            $t_stmt_bure = $conn->prepare("SELECT * FROM tariffs WHERE user_id=? AND router_id=? ORDER BY duration_days ASC");
            $t_stmt_bure->bind_param("ii", $my_id, $router_id);
            $t_stmt_bure->execute();
            $t_res_bure = $t_stmt_bure->get_result();
            if ($t_res_bure->num_rows > 0): while ($t = $t_res_bure->fetch_assoc()): ?>
            <option value="<?php echo htmlspecialchars($t['package_type']); ?>">
                <?php echo htmlspecialchars(ucfirst($t['package_type'])); ?> — Siku <?php echo (int)$t['duration_days']; ?> (bei ya kawaida Tsh <?php echo number_format($t['price']); ?>)
            </option>
            <?php endwhile; else: ?>
            <option value="">-- Hujaweka vifurushi bado --</option>
            <?php endif; $t_stmt_bure->close(); ?>
        </select>
        <div style="display:flex;gap:10px;margin-bottom:6px;">
            <div style="flex:2;">
                <div class="modal-label">Muonekano wa Vocha</div>
                <select id="vochaBure-code-format" class="modal-select-field">
                    <option value="numeric">Namba tu</option>
                    <option value="alpha">Herufi tu</option>
                    <option value="alnum">Herufi + Namba</option>
                </select>
            </div>
            <div style="flex:1;">
                <div class="modal-label">Urefu</div>
                <select id="vochaBure-code-length" class="modal-select-field">
                    <option value="4">4</option>
                    <option value="5">5</option>
                    <option value="6" selected>6</option>
                    <option value="8">8</option>
                    <option value="10">10</option>
                </select>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn-cancel" onclick="fungaModal('vochaModal')"><?= te('ghairi') ?></button>
            <button class="btn-save" id="vochaBureBtn" onclick="tengenezaVochaBure()"><i class="fa-solid fa-sparkles"></i> Tengeneza</button>
        </div>
    </div>
</div>

<!-- Modal: Generate Vocha -->
<div class="modal-overlay" id="vmGenModal">
    <div class="modal-content" style="max-width:500px;">
        <div class="modal-header">
            <h4><i class="fa-solid fa-wand-magic-sparkles"></i> Generate Vocha</h4>
            <button class="modal-close-x" onclick="fungaModal('vmGenModal')">&times;</button>
        </div>
        <div style="display:flex;gap:10px;margin-bottom:16px;">
            <div style="flex:2;">
                <div class="modal-label">Muonekano wa Vocha</div>
                <select id="vm-code-format" class="modal-select-field" onchange="vmUpdateCodePreview()">
                    <option value="numeric">Namba tu (mfano 483920)</option>
                    <option value="alpha">Herufi tu (mfano KDJQXM)</option>
                    <option value="alnum">Herufi + Namba (mfano A3K9Q1)</option>
                </select>
            </div>
            <div style="flex:1;">
                <div class="modal-label">Urefu</div>
                <select id="vm-code-length" class="modal-select-field" onchange="vmUpdateCodePreview()">
                    <option value="4">4</option>
                    <option value="5">5</option>
                    <option value="6" selected>6</option>
                    <option value="8">8</option>
                    <option value="10">10</option>
                </select>
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:20px;font-size:12px;color:var(--ink-500);">
            <i class="fa-solid fa-eye"></i> Mfano wa vocha: <span id="vm-code-preview" style="font-family:var(--mono);font-weight:700;color:var(--good);letter-spacing:2px;">483920</span>
        </div>
        <div style="display:flex;gap:0;margin-bottom:20px;background:var(--ink-100);border-radius:10px;padding:4px;">
            <button class="vm-tab-btn active" id="tab-batch" onclick="vmSwitchTab('batch')" style="flex:1;padding:9px;border-radius:8px;cursor:pointer;font-size:13px;font-weight:700;font-family:'DM Sans',sans-serif;transition:all 0.2s;"><i class="fa-solid fa-layer-group"></i> Batch (Nyingi)</button>
            <button class="vm-tab-btn" id="tab-single" onclick="vmSwitchTab('single')" style="flex:1;padding:9px;border-radius:8px;cursor:pointer;font-size:13px;font-weight:700;font-family:'DM Sans',sans-serif;transition:all 0.2s;"><i class="fa-solid fa-user"></i> Moja (na Simu)</button>
        </div>
        <div id="vm-tab-batch">
            <div class="modal-label"><?= te('kifurushi') ?></div>
            <select id="vm-pkg-batch" class="modal-select-field" onchange="vmUpdateBatchPreview()">
                <?php
                $t_stmt4 = $conn->prepare("SELECT * FROM tariffs WHERE user_id=? AND router_id=? ORDER BY price ASC");
                $t_stmt4->bind_param("ii", $my_id, $router_id);
                $t_stmt4->execute();
                $t_res4 = $t_stmt4->get_result();
                if ($t_res4->num_rows > 0): while ($t = $t_res4->fetch_assoc()): ?>
                <option value="<?php echo htmlspecialchars($t['package_type']); ?>" data-price="<?php echo $t['price']; ?>" data-days="<?php echo $t['duration_days']; ?>"><?php echo htmlspecialchars($t['package_type']); ?> — Tsh <?php echo number_format($t['price']); ?> (Siku <?php echo $t['duration_days']; ?>)</option>
                <?php endwhile; else: ?>
                <option value="daily" data-price="1000" data-days="1">Siku — Tsh 1,000</option>
                <option value="weekly" data-price="5000" data-days="7">Wiki — Tsh 5,000</option>
                <option value="monthly" data-price="15000" data-days="30">Mwezi — Tsh 15,000</option>
                <?php endif; ?>
            </select>
            <div class="modal-label">Idadi ya Vocha</div>
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:18px;">
                <input type="range" id="vm-qty" min="1" max="100" value="10" oninput="vmUpdateBatchPreview()" style="flex:1;accent-color:var(--good);height:4px;">
                <div style="background:var(--info-soft);border:1px solid var(--blue-200);border-radius:8px;padding:6px 14px;font-family:var(--mono);font-weight:700;color:var(--blue-700);min-width:48px;text-align:center;" id="vm-qty-display">10</div>
            </div>
            <div style="background:var(--ink-50);border:1px solid var(--ink-200);border-radius:10px;padding:14px;margin-bottom:18px;">
                <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;text-align:center;">
                    <div><div style="font-size:10px;color:var(--ink-500);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px;">Idadi</div><div style="font-family:var(--mono);font-weight:700;color:var(--ink-900);" id="prev-qty">10</div></div>
                    <div><div style="font-size:10px;color:var(--ink-500);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px;">Bei/Moja</div><div style="font-family:var(--mono);font-weight:700;color:var(--good);" id="prev-price">—</div></div>
                    <div><div style="font-size:10px;color:var(--ink-500);text-transform:uppercase;letter-spacing:1px;margin-bottom:4px;">Jumla</div><div style="font-family:var(--mono);font-weight:700;color:var(--blue-600);" id="prev-total">—</div></div>
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:18px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;color:var(--ink-500);"><input type="checkbox" id="vm-sync-mikrotik" checked style="accent-color:var(--good);width:16px;height:16px;"> Panda kwenye MikroTik Hotspot moja kwa moja</label>
            </div>
            <div class="modal-footer">
                <button class="btn-cancel" onclick="fungaModal('vmGenModal')"><?= te('ghairi') ?></button>
                <button class="btn-save" id="vmGenBtn" onclick="vmGenerate('batch')"><i class="fa-solid fa-wand-magic-sparkles"></i> Tengeneza</button>
            </div>
        </div>
        <div id="vm-tab-single" style="display:none;">
            <div class="modal-label">Namba ya Simu ya Mteja</div>
            <input type="tel" id="vm-phone-single" class="modal-input" placeholder="0712 345 678">
            <div class="modal-label"><?= te('kifurushi') ?></div>
            <select id="vm-pkg-single" class="modal-select-field">
                <?php
                $t_res4->data_seek(0);
                if ($t_res4->num_rows > 0): while ($t = $t_res4->fetch_assoc()): ?>
                <option value="<?php echo htmlspecialchars($t['package_type']); ?>" data-price="<?php echo $t['price']; ?>" data-days="<?php echo $t['duration_days']; ?>"><?php echo htmlspecialchars($t['package_type']); ?> — Tsh <?php echo number_format($t['price']); ?></option>
                <?php endwhile; else: ?>
                <option value="daily" data-price="1000" data-days="1">Siku</option>
                <option value="weekly" data-price="5000" data-days="7">Wiki</option>
                <option value="monthly" data-price="15000" data-days="30">Mwezi</option>
                <?php endif; ?>
            </select>
            <div class="modal-label">Njia ya Malipo</div>
            <select id="vm-payment" class="modal-select-field">
                <option value="M-Pesa">M-Pesa</option><option value="Tigo Pesa">Tigo Pesa</option><option value="Airtel Money">Airtel Money</option><option value="Halopesa">Halopesa</option><option value="Mkoba">Mkoba</option><option value="Cash">Cash</option><option value="Bure">Bure (Free)</option>
            </select>
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:18px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;color:var(--ink-500);"><input type="checkbox" id="vm-sync-single" checked style="accent-color:var(--good);width:16px;height:16px;"> Panda kwenye MikroTik Hotspot</label>
            </div>
            <div class="modal-footer">
                <button class="btn-cancel" onclick="fungaModal('vmGenModal')"><?= te('ghairi') ?></button>
                <button class="btn-save" id="vmSingleBtn" onclick="vmGenerate('single')"><i class="fa-solid fa-plus"></i> Tengeneza & Assign</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Assign Phone -->
<div class="modal-overlay" id="vmAssignModal">
    <div class="modal-content" style="max-width:380px;">
        <div class="modal-header">
            <h4><i class="fa-solid fa-user-plus"></i> Assign Namba ya Simu</h4>
            <button class="modal-close-x" onclick="fungaModal('vmAssignModal')">&times;</button>
        </div>
        <div style="background:var(--ink-50);border:1px solid var(--ink-200);border-radius:10px;padding:12px 16px;margin-bottom:18px;display:flex;align-items:center;gap:10px;">
            <i class="fa-solid fa-ticket" style="color:var(--good);font-size:18px;"></i>
            <div><div style="font-size:10px;color:var(--ink-500);text-transform:uppercase;letter-spacing:1px;">Kodi ya Vocha</div><div style="font-family:var(--mono);font-weight:700;font-size:15px;color:var(--blue-600);" id="vmAssignCode">—</div></div>
        </div>
        <input type="hidden" id="vmAssignId">
        <div class="modal-label">Namba ya Simu ya Mteja</div>
        <input type="tel" id="vmAssignPhone" class="modal-input" placeholder="0712 345 678">
        <div class="modal-label">Njia ya Malipo</div>
        <select id="vmAssignPayment" class="modal-select-field">
            <option value="M-Pesa">M-Pesa</option><option value="Tigo Pesa">Tigo Pesa</option><option value="Airtel Money">Airtel Money</option><option value="Cash">Cash</option><option value="Bure">Bure (Free)</option>
        </select>
        <div class="modal-footer">
            <button class="btn-cancel" onclick="fungaModal('vmAssignModal')"><?= te('ghairi') ?></button>
            <button class="btn-save" onclick="vmSaveAssign()"><i class="fa-solid fa-floppy-disk"></i> <?= te('hifadhi') ?></button>
        </div>
    </div>
</div>

<!-- Modal: Renew -->
<div class="modal-overlay" id="renewModal">
    <div class="modal-content">
        <div class="modal-header">
            <h4><i class="fa-solid fa-rotate"></i> Renew Kifurushi</h4>
            <button class="modal-close-x" onclick="fungaModal('renewModal')">&times;</button>
        </div>
        <div class="renew-info-box">
            <i class="fa-solid fa-user" style="color:var(--blue-600);font-size:16px;"></i>
            <div><div style="font-size:11px;color:var(--ink-500);text-transform:uppercase;letter-spacing:1px;">Mteja</div><div style="font-weight:700;font-size:15px;" id="renew_phone_display">—</div></div>
            <div style="margin-left:auto;text-align:right;"><div style="font-size:11px;color:var(--ink-500);">Kifurushi cha awali</div><div id="renew_old_pkg" style="font-size:12px;font-weight:600;color:var(--warn);">—</div></div>
        </div>
        <input type="hidden" id="renew_username">
        <div class="modal-label">Chagua Kifurushi Kipya</div>
        <select id="renew_package" class="modal-select-field">
            <?php
            $t_stmt5 = $conn->prepare("SELECT * FROM tariffs WHERE user_id=? AND router_id=? ORDER BY price ASC");
            $t_stmt5->bind_param("ii", $my_id, $router_id);
            $t_stmt5->execute();
            $t_res5 = $t_stmt5->get_result();
            if($t_res5->num_rows>0): while($t=$t_res5->fetch_assoc()): ?>
                <option value="<?php echo htmlspecialchars($t['package_type']); ?>"><?php echo htmlspecialchars($t['package_type']); ?> — Tsh <?php echo number_format($t['price']); ?> (Siku <?php echo $t['duration_days']; ?>)</option>
            <?php endwhile; else: ?>
                <option value="daily">Siku</option><option value="weekly">Wiki</option><option value="monthly">Mwezi</option>
            <?php endif; ?>
        </select>
        <div class="modal-footer">
            <button class="btn-cancel" onclick="fungaModal('renewModal')"><?= te('ghairi') ?></button>
            <button class="btn-save" id="renewBtn" onclick="tekelezaRenew()"><i class="fa-solid fa-rotate"></i> Fanya Renew</button>
        </div>
    </div>
</div>

<!-- Modal: Confirm Delete -->
<div class="modal-overlay" id="confirmModal">
    <div class="modal-content" style="text-align:center;max-width:360px;">
        <div style="font-size:44px;margin-bottom:14px;">🗑️</div>
        <h4 style="font-size:18px;font-weight:800;margin-bottom:8px;">Una uhakika?</h4>
        <p id="confirmMsg" style="color:var(--ink-500);font-size:13px;margin-bottom:22px;line-height:1.6;">Unataka kufuta?</p>
        <div style="display:flex;gap:10px;justify-content:center;">
            <button class="btn-cancel" onclick="fungaModal('confirmModal')"><?= te('ghairi') ?></button>
            <button class="btn-danger" id="confirmBtn" onclick="tekelezaFuta()"><i class="fa-solid fa-trash-can"></i> Ndiyo, Futa</button>
        </div>
    </div>
</div>

<!-- Modal: Ongeza/Hariri Kifurushi (Mipangilio) -->
<div class="modal-overlay" id="mpTariffModal">
    <div class="modal-content">
        <div class="modal-header">
            <h4><i class="fa-solid fa-tags"></i> <span id="mpTariffModalTitle">tengeza Kifurushi</span></h4>
            <button class="modal-close-x" onclick="fungaModal('mpTariffModal')">&times;</button>
        </div>
        <form onsubmit="mpSaveTariff(event)">
            <input type="hidden" id="mp_tariff_id">
            <div class="modal-label">Jina la Kifurushi</div>
            <input type="text" id="mp_tariff_name" class="modal-input" placeholder="Mfano: daily, weekly, monthly" required>
            <div class="modal-label">Bei (Tsh)</div>
            <input type="number" id="mp_tariff_price" class="modal-input" min="1" required>
            <div class="modal-label">Muda (Siku)</div>
            <input type="number" id="mp_tariff_days" class="modal-input" min="0" step="0.1" placeholder="Mfano: 1, 7, 30 " required>
            <div class="modal-label">Speed</div>
            <input type="text" id="mp_tariff_speed" class="modal-input" placeholder="Mfano: 6 Mbps" required>
            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="fungaModal('mpTariffModal')"><?= te('ghairi') ?></button>
                <button type="submit" class="btn-save" id="mpTariffSaveBtn"><i class="fa-solid fa-floppy-disk"></i> <?= te('hifadhi') ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Print Area -->
<div id="vmPrintArea" style="display:none;"></div>

<!-- Tagi ya kufunga yatima imeondolewa: #mipangilio inafungwa juu, kabla ya modals. -->

<?php
ob_start();
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>

// ══ TOAST ══
function showToast(msg, type='success') {
    const icons={success:'fa-circle-check',error:'fa-circle-xmark',warning:'fa-triangle-exclamation',info:'fa-circle-info'};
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
    const t=document.createElement('div');
    t.className='toast '+type;
    t.innerHTML=`<i class="fa-solid ${icons[type]||'fa-circle-info'} ti"></i><span>${msg}</span>`;
    c.appendChild(t);
    setTimeout(()=>{t.style.animation='toastOut 0.4s ease forwards';setTimeout(()=>t.remove(),400);},6000);
}

// ══ NAKILI ROUTER ID ══
function nakiliRouterId(routerId) {
    navigator.clipboard.writeText(routerId).then(()=>showToast('Router ID imenakiliwa! 📋','info'));
}

// ══ SECTIONS ══
function onyeshaSection(id) {
    // Sehemu NNE, zote kwenye mfumo mpya. `hidden` ndiyo mamlaka
    // PEKEE ya kuonyesha/kuficha - hakuna class inayolazimisha
    // display, hivyo hakuna mifumo miwili inayoweza kupigana.
    document.querySelectorAll('[data-sehemu]').forEach(function (el) {
        el.hidden = (el.id !== id);
        el.classList.toggle('active', el.id === id);
    });
    document.querySelectorAll('[data-tab]').forEach(function (b) {
        b.classList.toggle('t5-btn-primary', b.dataset.tab === id);
    });
    try { localStorage.setItem('t5_sehemu', id); } catch (e) {}
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Rudisha sehemu aliyokuwa nayo mara ya mwisho.
document.addEventListener('DOMContentLoaded', function () {
    // #hash kwanza: viungo vya nav (mfano user_dashboard.php#vocha)
    // lazima vifungue sehemu iliyoombwa, siyo ile ya mara ya mwisho.
    var s = (location.hash || '').replace('#', '');
    if (!s || !document.getElementById(s)) {
        s = null;
        try { s = localStorage.getItem('t5_sehemu'); } catch (e) {}
    }
    if (s && document.getElementById(s)) onyeshaSection(s);
});

// Kubonyeza kiungo kile kile ukiwa tayari kwenye ukurasa hakuleti
// upakiaji mpya - hashchange ndiyo tukio pekee linalotokea.
window.addEventListener('hashchange', function () {
    var h = (location.hash || '').replace('#', '');
    if (h && document.getElementById(h)) onyeshaSection(h);
});

// ══ SIDEBAR ══
const sidebar=document.getElementById('sidebar');
function toggleSidebar(){sidebar.classList.toggle('active');}
document.addEventListener('click',function(e){
    if(!sidebar.contains(e.target)&&!e.target.closest('.menu-toggle')&&sidebar.classList.contains('active'))
        sidebar.classList.remove('active');
});

// ══ MODALS ══
function funguaModal(id){document.getElementById(id).classList.add('active');}
function fungaModal(id){document.getElementById(id).classList.remove('active');}

// ══ GRAFU: mwenendo wa wiki ══
//
// Canvas ipo TU kama kuna mapato (vinginevyo tunaonyesha empty state),
// hivyo lazima tuangalie kabla ya getContext - bila hivyo ni
// "Cannot read properties of null" na JS YOTE ya ukurasa inakufa.
(function () {
    var el = document.getElementById('grafuWiki');
    if (!el || typeof Chart === 'undefined') return;

    new Chart(el.getContext('2d'), {
        type: 'line',
        data: {
            labels: <?php echo json_encode($grafu_labels); ?>,
            datasets: [{
                label: 'Mapato (TSh)',
                data: <?php echo json_encode($grafu_data); ?>,
                // --chart-1 ya mfumo (imepimwa kwa validate_palette.js)
                borderColor: 'var(--blue-600)',
                backgroundColor: 'rgba(36,80,196,0.08)',
                borderWidth: 2,
                tension: 0.35,
                fill: true,
                pointBackgroundColor: 'var(--blue-600)',
                pointBorderColor: '#fff',
                pointBorderWidth: 2,
                pointRadius: 4,
                pointHoverRadius: 6
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },   // series MOJA - hakuna haja ya legend
                tooltip: {
                    backgroundColor: 'var(--ink-900)',
                    padding: 10,
                    displayColors: false,
                    callbacks: {
                        label: function (c) {
                            return 'TSh ' + Number(c.parsed.y).toLocaleString();
                        }
                    }
                }
            },
            scales: {
                x: { grid: { display: false },
                     ticks: { color: 'var(--ink-500)', font: { size: 11 } } },
                y: { beginAtZero: true,
                     grid: { color: 'var(--ink-100)' },
                     border: { display: false },
                     ticks: { color: 'var(--ink-500)', font: { size: 11 },
                              callback: function (v) { return Number(v).toLocaleString(); } } }
            }
        }
    });
})();

// ══ HARIRI KIFURUSHI (dashboard quick edit) ══
function haririKifurushi(id,jina,bei){
    document.getElementById('modalTitle').innerText='Hariri: '+jina;
    document.getElementById('edit_bando_id').value=id;
    document.getElementById('edit_price').value=Math.round(bei);
    funguaModal('tariffModal');
}
function saveTariffChanges(e){
    e.preventDefault();
    const id=document.getElementById('edit_bando_id').value;
    const price=document.getElementById('edit_price').value;
    fetch('update_tariff.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:`id=${id}&price=${price}`})
    .then(r=>r.json())
    .then(d=>{
        if(d.status==='success'){fungaModal('tariffModal');showToast('Bei imebadilishwa! 🎉','success');setTimeout(()=>location.reload(),1500);}
        else showToast('Kuna shida: '+(d.message||'Imeshindikana'),'error');
    })
    .catch(()=>showToast('Tatizo la mtandao.','error'));
}

// ══ VOCHA YA BURE ══
function tengenezaVochaBure(){
    const pkg = document.getElementById('mudaWaBure').value;
    const phone = document.getElementById('vochaBurePhone').value.trim();

    if (!pkg) {
        showToast('Hujaweka vifurushi bado. Enda kwenye Mipangilio kuweka bei kwanza.', 'error');
        return;
    }

    const btn = document.getElementById('vochaBureBtn');
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Inatengeneza...';

    const params = new URLSearchParams({
        mode: 'free',
        package: pkg,
        phone: phone,
        payment: 'Bure',
        sync_mikrotik: '1',
        code_format: document.getElementById('vochaBure-code-format').value,
        code_length: document.getElementById('vochaBure-code-length').value
    });

    fetch('generate_vouchers.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: params.toString()
    })
    .then(r => r.json())
    .then(d => {
        btn.disabled = false;
        btn.innerHTML = orig;
        showToast(d.message || (d.status === 'success' ? 'Vocha imetengenezwa!' : 'Imeshindikana.'), d.status);
        if (d.status === 'success') {
            fungaModal('vochaModal');
            document.getElementById('vochaBurePhone').value = '';
            if (d.codes && d.codes.length > 0) {
                setTimeout(() => showToast('Namba ya vocha: ' + d.codes[0], 'info'), 600);
            }
            setTimeout(() => window.location.reload(), 2200);
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = orig;
        showToast('Tatizo la mtandao.', 'error');
    });
}

// ══ FUTA VOCHA (shared delete logic) ══
let pendingDeleteId=null;
let _vmMultiDelete=null;
let _mpPendingDeleteTariff=null;
function futaVocha(id){
    pendingDeleteId=id;
    _vmMultiDelete=null;
    document.getElementById('confirmMsg').textContent='Unataka kufuta vocha hii? Kitendo hiki hakiwezi kurudishwa.';
    funguaModal('confirmModal');
}
function tekelezaFuta(){
    fungaModal('confirmModal');

    // ── Futa Tariff (Mipangilio) ──
    if (_mpPendingDeleteTariff !== null) {
        const tid = _mpPendingDeleteTariff;
        _mpPendingDeleteTariff = null;
        fetch('mp_delete_tariff.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:`id=${tid}`})
        .then(r=>r.json())
        .then(d=>{
            if (d.status === 'success') {
                const el = document.getElementById('mp-tariff-'+tid);
                if (el) { el.style.transition='opacity 0.3s, transform 0.3s'; el.style.opacity='0'; el.style.transform='scale(0.9)'; setTimeout(()=>el.remove(), 300); }
                showToast('Kifurushi kimefutwa.', 'info');
            } else {
                showToast(d.message || 'Imeshindikana kufuta.', 'error');
            }
        })
        .catch(()=>showToast('Tatizo la mtandao.','error'));
        return;
    }

    if(_vmMultiDelete&&_vmMultiDelete.length){
        const ids=[..._vmMultiDelete];
        _vmMultiDelete=null;
        let done=0;
        ids.forEach(id=>{
            fetch('delete_voucher.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:`id=${id}`})
            .then(r=>r.json()).then(d=>{
                if(d.status==='success'){
                    const row=document.getElementById('vmr-'+id)||document.getElementById('vur-'+id)||document.getElementById('v-'+id);
                    if(row){row.classList.add('removing');setTimeout(()=>row.remove(),420);}
                }
                done++;
                if(done===ids.length){showToast(`Vocha ${done} zimefutwa.`,'info');vmUpdateSelected();vuUpdateSelected();}
            });
        });
    } else {
        fetch('delete_voucher.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:`id=${pendingDeleteId}`})
        .then(r=>r.json())
        .then(d=>{
            if(d.status==='success'){
                const row=document.getElementById('vmr-'+pendingDeleteId)||document.getElementById('vur-'+pendingDeleteId)||document.getElementById('v-'+pendingDeleteId);
                if(row){row.classList.add('removing');setTimeout(()=>row.remove(),420);}
                showToast('Vocha imefutwa.','info');
            } else showToast('Imeshindikana kufuta.','error');
        })
        .catch(()=>showToast('Tatizo la mtandao.','error'));
    }
}

// ══ KATA INTERNET ══
function kataInternet(username){
    if(!confirm('Umuhakikisha unataka kumkata: '+username+'?')) return;
    fetch('kick_user.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:`username=${encodeURIComponent(username)}`})
    .then(r=>r.json())
    .then(d=>{
        if(d.status==='success'){showToast(username+' amekatwa mtandao.','warning');setTimeout(()=>location.reload(),1500);}
        else showToast('Imeshindikana kumkata.','error');
    })
    .catch(()=>showToast('Tatizo la mtandao.','error'));
}

// ══ RENEW ══
function funguaRenewModal(phone,oldPkg){
    document.getElementById('renew_username').value=phone;
    document.getElementById('renew_phone_display').textContent=phone;
    document.getElementById('renew_old_pkg').textContent=oldPkg;
    funguaModal('renewModal');
}
function tekelezaRenew(){
    const username=document.getElementById('renew_username').value;
    const pkg=document.getElementById('renew_package').value;
    if(!username||!pkg){showToast('Tafadhali jaza taarifa zote.','error');return;}
    const btn=document.getElementById('renewBtn');
    const orig=btn.innerHTML;
    btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Inafanya...';
    btn.disabled=true;
    fetch('renew.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:`username=${encodeURIComponent(username)}&package=${encodeURIComponent(pkg)}`})
    .then(r=>r.json())
    .then(d=>{
        btn.innerHTML=orig;btn.disabled=false;
        if(d.status==='success'){fungaModal('renewModal');showToast(d.message,'success');setTimeout(()=>location.reload(),2000);}
        else showToast(d.message||'Imeshindikana kufanya renew.','error');
    })
    .catch(()=>{btn.innerHTML=orig;btn.disabled=false;showToast('Tatizo la mtandao.','error');});
}

// ══ SEARCH (main table) ══
function tafutaKwenyeJedwali(){
    const input=document.getElementById('searchBox').value.toLowerCase();
    const filter=document.getElementById('filterBox').value.toLowerCase();
    document.querySelectorAll('#vochaTable tbody tr').forEach(tr=>{
        const simu=(tr.cells[0]?.textContent||'').toLowerCase();
        const bando=(tr.cells[1]?.textContent||'').toLowerCase();
        const vocha=(tr.cells[2]?.textContent||'').toLowerCase();
        tr.style.display=(simu.includes(input)||vocha.includes(input))&&(!filter||bando.includes(filter))?'':'none';
    });
}

// ══ VOUCHER USED FILTER ══
function vuFilter(){
    const search=document.getElementById('vuSearch').value.toLowerCase();
    const pkg=document.getElementById('vuFilterPkg').value;
    const exp=document.getElementById('vuFilterExp').value;
    let visible=0;
    document.querySelectorAll('#vu-tbody tr[id^="vur-"]').forEach(tr=>{
        const mS=!search||tr.dataset.phone.includes(search)||tr.dataset.code.includes(search);
        const mP=!pkg||tr.dataset.pkg===pkg;
        const mE=!exp||tr.dataset.exp===exp;
        tr.style.display=(mS&&mP&&mE)?'':'none';
        if(mS&&mP&&mE) visible++;
    });
    document.getElementById('vuVisible').textContent=visible;
    const nr=document.getElementById('vu-no-results');
    const ee=document.getElementById('vu-empty-row');
    if(visible===0&&!ee){
        if(!nr){const tr=document.createElement('tr');tr.id='vu-no-results';tr.innerHTML='<td colspan="9"><div class="t5-empty" style="padding:var(--s-5) 0"><div class="t5-empty-icon"><i class="fa-solid fa-magnifying-glass"></i></div><h3><?= te('vocha_hakuna_matokeo') ?></h3><p>Hakuna vocha inayolingana na utafutaji wako.</p></div></td>';document.getElementById('vu-tbody').appendChild(tr);}
    } else if(nr) nr.remove();
}
function vuSelectAll(cb){
    document.querySelectorAll('#vu-tbody tr[id^="vur-"]').forEach(tr=>{
        if(tr.style.display!=='none'){const c=tr.querySelector('.vu-check');if(c)c.checked=cb.checked;}
    });
    vuUpdateSelected();
}
function vuUpdateSelected(){
    const n=document.querySelectorAll('.vu-check:checked').length;
    const info=document.getElementById('vuSelectedInfo');
    // `hidden`, siyo class ya "visible": CSS iliyokuwa ikiifanya ionekane
    // imeondoka pamoja na markup ya zamani.
    info.hidden = (n === 0);
    document.getElementById('vuSelNum').textContent=n;
}
function vuFutaMoja(id){
    pendingDeleteId=id;
    _vmMultiDelete=null;
    document.getElementById('confirmMsg').textContent='Unataka kufuta vocha hii?';
    funguaModal('confirmModal');
}
function vuFutaNyingi(){
    const checks=Array.from(document.querySelectorAll('.vu-check:checked'));
    if(!checks.length)return;
    _vmMultiDelete=checks.map(c=>c.value);
    document.getElementById('confirmMsg').textContent=`Unataka kufuta vocha ${checks.length} zilizochaguliwa?`;
    funguaModal('confirmModal');
}

// ══ VM: TAB SWITCH ══
function vmSwitchTab(tab){
    document.getElementById('vm-tab-batch').style.display=tab==='batch'?'':'none';
    document.getElementById('vm-tab-single').style.display=tab==='single'?'':'none';
    document.getElementById('tab-batch').classList.toggle('active',tab==='batch');
    document.getElementById('tab-single').classList.toggle('active',tab==='single');
}
function vmFunguaGenModal(){ vmUpdateBatchPreview(); funguaModal('vmGenModal'); }
function vmUpdateBatchPreview(){
    const sel=document.getElementById('vm-pkg-batch');
    const opt=sel.options[sel.selectedIndex];
    const qty=parseInt(document.getElementById('vm-qty').value);
    const price=parseInt(opt?.dataset.price||0);
    document.getElementById('vm-qty-display').textContent=qty;
    document.getElementById('prev-qty').textContent=qty;
    document.getElementById('prev-price').textContent='Tsh '+price.toLocaleString();
    document.getElementById('prev-total').textContent='Tsh '+(qty*price).toLocaleString();
}
function vmUpdateCodePreview(){
    const format=document.getElementById('vm-code-format').value;
    const length=parseInt(document.getElementById('vm-code-length').value,10);
    const setsAndSamples={
        numeric:'0123456789',
        alpha:'ABCDEFGHJKLMNPQRSTUVWXYZ',
        alnum:'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'
    };
    const chars=setsAndSamples[format]||setsAndSamples.numeric;
    let sample='';
    for(let i=0;i<length;i++) sample+=chars[Math.floor(Math.random()*chars.length)];
    document.getElementById('vm-code-preview').textContent=sample;
}
document.addEventListener('DOMContentLoaded',vmUpdateCodePreview);
function vmGenerate(mode){
    const btn=document.getElementById(mode==='batch'?'vmGenBtn':'vmSingleBtn');
    const origHTML=btn.innerHTML;
    const codeFormat=document.getElementById('vm-code-format').value;
    const codeLength=document.getElementById('vm-code-length').value;
    let body=`mode=${mode}&code_format=${encodeURIComponent(codeFormat)}&code_length=${encodeURIComponent(codeLength)}`;
    if(mode==='batch'){
        const sel=document.getElementById('vm-pkg-batch');
        const opt=sel.options[sel.selectedIndex];
        body+=`&package=${encodeURIComponent(sel.value)}&price=${opt?.dataset.price||0}&days=${opt?.dataset.days||1}&qty=${document.getElementById('vm-qty').value}&sync_mikrotik=${document.getElementById('vm-sync-mikrotik').checked?1:0}`;
    } else {
        const phone=document.getElementById('vm-phone-single').value.trim();
        if(!phone){showToast('Ingiza namba ya simu.','error');return;}
        const sel=document.getElementById('vm-pkg-single');
        const opt=sel.options[sel.selectedIndex];
        body+=`&package=${encodeURIComponent(sel.value)}&price=${opt?.dataset.price||0}&days=${opt?.dataset.days||1}&phone=${encodeURIComponent(phone)}&payment=${encodeURIComponent(document.getElementById('vm-payment').value)}&sync_mikrotik=${document.getElementById('vm-sync-single').checked?1:0}`;
    }
    btn.innerHTML='<i class="fa-solid fa-spinner fa-spin"></i> Inatengeneza...';
    btn.disabled=true;
    fetch('generate_vouchers.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body})
    .then(r=>r.json())
    .then(d=>{
        btn.innerHTML=origHTML;btn.disabled=false;
        if(d.status==='success'){fungaModal('vmGenModal');showToast(d.message||'Vocha zimetengenezwa! ✨','success');setTimeout(()=>location.reload(),1800);}
        else showToast(d.message||'Imeshindikana.','error');
    })
    .catch(()=>{btn.innerHTML=origHTML;btn.disabled=false;showToast('Tatizo la mtandao.','error');});
}
function vmAssignPhone(id,code){
    document.getElementById('vmAssignId').value=id;
    document.getElementById('vmAssignCode').textContent=code;
    document.getElementById('vmAssignPhone').value='';
    funguaModal('vmAssignModal');
}
function vmSaveAssign(){
    const id=document.getElementById('vmAssignId').value;
    const phone=document.getElementById('vmAssignPhone').value.trim();
    const payment=document.getElementById('vmAssignPayment').value;
    if(!phone){showToast('Ingiza namba ya simu.','error');return;}
    fetch('assign_voucher.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:`id=${id}&phone=${encodeURIComponent(phone)}&payment=${encodeURIComponent(payment)}`})
    .then(r=>r.json())
    .then(d=>{
        if(d.status==='success'){fungaModal('vmAssignModal');showToast('Vocha imeassignwa kwa '+phone+'! ✅','success');setTimeout(()=>location.reload(),1500);}
        else showToast(d.message||'Imeshindikana.','error');
    })
    .catch(()=>showToast('Tatizo la mtandao.','error'));
}
function vmFilter(){
    const search=document.getElementById('vmSearch').value.toLowerCase();
    const pkg=document.getElementById('vmFilterPkg').value;
    const status=document.getElementById('vmFilterStatus').value;
    const sync=document.getElementById('vmFilterSync').value;
    let visible=0;
    document.querySelectorAll('#vm-tbody tr[id^="vmr-"]').forEach(tr=>{
        const mS=!search||tr.dataset.code.includes(search)||tr.dataset.phone.includes(search);
        const mP=!pkg||tr.dataset.pkg===pkg;
        const mSt=!status||tr.dataset.status===status;
        const mSy=sync===''||tr.dataset.sync===sync;
        tr.style.display=(mS&&mP&&mSt&&mSy)?'':'none';
        if(mS&&mP&&mSt&&mSy)visible++;
    });
    document.getElementById('vm-visible').textContent=visible;
    const ex=document.getElementById('vm-no-results');
    const ee=document.getElementById('vm-empty');
    if(visible===0&&!ee){
        if(!ex){const tr=document.createElement('tr');tr.id='vm-no-results';tr.innerHTML='<td colspan="10"><div class="t5-empty" style="padding:var(--s-5) 0"><div class="t5-empty-icon"><i class="fa-solid fa-magnifying-glass"></i></div><h3><?= te('vocha_hakuna_matokeo') ?></h3><p>Hakuna vocha inayolingana na utafutaji wako.</p></div></td>';document.getElementById('vm-tbody').appendChild(tr);}
    } else if(ex) ex.remove();
}
function vmSelectAllFn(cb){
    document.querySelectorAll('#vm-tbody tr[id^="vmr-"]').forEach(tr=>{
        if(tr.style.display!=='none'){const c=tr.querySelector('.vm-check');if(c)c.checked=cb.checked;}
    });
    vmUpdateSelected();
}
function vmUpdateSelected(){
    const n=document.querySelectorAll('.vm-check:checked').length;
    // `hidden`, siyo style.display: vipengele hivi sasa vinaanza na
    // sifa ya `hidden`, na style.display='' HAIIONDOI.
    document.getElementById('vm-sel-count').hidden = (n === 0);
    document.getElementById('vm-futa-btn').hidden  = (n === 0);
    document.getElementById('vm-sel-num').textContent=n;
}
function vmCopyCode(code){
    navigator.clipboard.writeText(code).then(()=>showToast('Kodi imenakiliwa! 📋','info'));
}
function vmFutaMoja(id){
    pendingDeleteId=id;
    _vmMultiDelete=null;
    document.getElementById('confirmMsg').textContent='Unataka kufuta vocha hii? Kumbuka kuifuta pia kwenye MikroTik kama inahitajika.';
    funguaModal('confirmModal');
}
function vmFutaZilizochaguliwa(){
    const checks=Array.from(document.querySelectorAll('.vm-check:checked'));
    if(!checks.length)return;
    _vmMultiDelete=checks.map(c=>c.value);
    document.getElementById('confirmMsg').textContent=`Unataka kufuta vocha ${checks.length} zilizochaguliwa?`;
    funguaModal('confirmModal');
}
function vmPrintSelected(){
    const checks=Array.from(document.querySelectorAll('.vm-check:checked'));
    if(!checks.length){showToast('Chagua vocha angalau moja kwanza.','warning');return;}
    const cards=checks.map(c=>{
        const code=c.dataset.code||'—';
        const pkg=c.dataset.pkg||'—';
        const price=parseInt(c.dataset.price)||0;
        const days=c.dataset.days||'—';
        return `<div class="vm-print-card">
            <div class="pc-brand">🛜 Tech 5G Wi-Fi </div>
            <hr class="pc-line"> 
            <div class="pc-pkg">${pkg.toUpperCase()} · Siku ${days}</div>
            <div class="pc-code">${code}</div>
            <div class="pc-price">Tsh ${price.toLocaleString()}</div>
            <hr class="pc-line">
            <div class="pc-wifi">Tumia kwenye Wi-Fi hotspot · Asante!</div>
        </div>`;
    }).join('');

    // ── Fungua dirisha jipya kuprinti (badala ya @media print CSS isiyoaminika ── 
    const printWin = window.open('', '_blank', 'width=900,height=700');
    if (!printWin) {
        showToast('Browser imezuia pop-up. Ruhusu pop-ups kwenye site hii kisha jaribu tena.', 'error');
        return;
    }
    printWin.document.write(`<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Vocha - Print</title>
<style>
    body{font-family:Arial,Helvetica,sans-serif;margin:0;padding:15px;}
    .vm-print-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;}
    .vm-print-card{border:2px dashed #333;border-radius:8px;padding:14px;text-align:center;page-break-inside:avoid;}
    .vm-print-card .pc-brand{font-size:11px;font-weight:700;color:#000;margin-bottom:8px;letter-spacing:1px;}
    .vm-print-card .pc-code{font-family:'Courier New',monospace;font-size:22px;font-weight:900;color:#000;letter-spacing:3px;margin:10px 0;border:1px solid #ddd;padding:8px;border-radius:4px;background:#f9f9f9;}
    .vm-print-card .pc-pkg{font-size:12px;color:#3A4552;margin-bottom:4px;}
    .vm-print-card .pc-price{font-size:16px;font-weight:700;color:#000;}
    .vm-print-card .pc-days{font-size:11px;color:#616E80;margin-top:4px;}
    .vm-print-card .pc-line{border:none;border-top:1px dashed #ccc;margin:8px 0;}
    .vm-print-card .pc-wifi{font-size:10px;color:#616E80;}
    @media print{ @page{ margin:10mm; } }
</style>
<link rel="stylesheet" href="responsive.css">
</head>
<body>
    <div class="vm-print-grid">${cards}</div>
    <script>
        window.onload = function(){
            window.print();
            window.onafterprint = function(){ window.close(); };
        };
    <\/script>
</body>
</html>`);
    printWin.document.close();
}

// ══════════════════════════════════════
// MIPANGILIO — TARIFFS CRUD
// ══════════════════════════════════════
function mpFunguaAddTariff(){
    document.getElementById('mpTariffModalTitle').textContent = 'Ongeza Kifurushi';
    document.getElementById('mp_tariff_id').value = '';
    document.getElementById('mp_tariff_name').value = '';
    document.getElementById('mp_tariff_price').value = '';
    document.getElementById('mp_tariff_days').value = '';
    document.getElementById('mp_tariff_speed').value = '';
    funguaModal('mpTariffModal');
}
function mpFunguaEditTariff(data){
    document.getElementById('mpTariffModalTitle').textContent = 'Hariri: ' + data.package_type;
    document.getElementById('mp_tariff_id').value = data.id;
    document.getElementById('mp_tariff_name').value = data.package_type;
    document.getElementById('mp_tariff_price').value = Math.round(data.price);
    document.getElementById('mp_tariff_days').value = data.duration_days;
    document.getElementById('mp_tariff_speed').value = data.speed;
    funguaModal('mpTariffModal');
}
function mpSaveTariff(e){
    e.preventDefault();
    const btn = document.getElementById('mpTariffSaveBtn');
    const orig = btn.innerHTML;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Inahifadhi...';
    btn.disabled = true;
    const body = new URLSearchParams({
        id: document.getElementById('mp_tariff_id').value,
        package_type: document.getElementById('mp_tariff_name').value,
        price: document.getElementById('mp_tariff_price').value,
        duration_days: document.getElementById('mp_tariff_days').value,
        speed: document.getElementById('mp_tariff_speed').value
    });
    fetch('mp_save_tariff.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body})
    .then(r=>r.json())
    .then(d=>{
        btn.innerHTML = orig; btn.disabled = false;
        if (d.status === 'success') {
            fungaModal('mpTariffModal');
            showToast('Kifurushi kimehifadhiwa! 🎉', 'success');
            setTimeout(()=>location.reload(), 1200);
        } else {
            showToast(d.message || 'Imeshindikana.', 'error');
        }
    })
    .catch(()=>{btn.innerHTML=orig;btn.disabled=false;showToast('Tatizo la mtandao.','error');});
}
function mpFutaTariff(id, name){
    _mpPendingDeleteTariff = id;
    document.getElementById('confirmMsg').textContent = `Una uhakika unataka kufuta kifurushi "${name}"? Vocha zilizopo hazitaguswa, lakini hutaweza kutengeneza vocha mpya na kifurushi hiki.`;
    funguaModal('confirmModal');
}


// ══════════════════════════════════════
// MIPANGILIO — TAARIFA ZA AKAUNTI
// ══════════════════════════════════════
function mpSaveAccount(e){
    e.preventDefault();
    const email = document.getElementById('acc_email').value;
    const phone = document.getElementById('acc_phone').value;
    fetch('mp_save_account.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:`email=${encodeURIComponent(email)}&phone=${encodeURIComponent(phone)}`})
    .then(r=>r.json())
    .then(d=>{
        if (d.status === 'success') showToast('Taarifa zimehifadhiwa! ✅', 'success');
        else showToast(d.message || 'Imeshindikana.', 'error');
    })
    .catch(()=>showToast('Tatizo la mtandao.','error'));
}
function mpChangePassword(e){
    e.preventDefault();
    const p1 = document.getElementById('new_password').value;
    const p2 = document.getElementById('confirm_password').value;
    if (p1 !== p2) { showToast('Password hazifanani.', 'error'); return; }
    if (p1.length < 6) { showToast('Password lazima iwe na herufi 6 au zaidi.', 'error'); return; }
    fetch('mp_change_password.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:`password=${encodeURIComponent(p1)}`})
    .then(r=>r.json())
    .then(d=>{
        if (d.status === 'success') {
            showToast('Password imebadilishwa! ✅', 'success');
            document.getElementById('new_password').value = '';
            document.getElementById('confirm_password').value = '';
        } else showToast(d.message || 'Imeshindikana.', 'error');
    })
    .catch(()=>showToast('Tatizo la mtandao.','error'));
}

// ══════════════════════════════════════
// MIPANGILIO — ALERT EMAIL & WHITELIST
// ══════════════════════════════════════
function mpSaveAlertSettings(e){
    e.preventDefault();
    const email = document.getElementById('alert_email').value;
    const enabled = document.getElementById('notify_enabled').checked ? 1 : 0;
    fetch('save_alert_settings.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:`email=${encodeURIComponent(email)}&enabled=${enabled}`})
    .then(r=>r.json())
    .then(d=>{
        if (d.status === 'success') showToast('Mipangilio imehifadhiwa! ✅', 'success');
        else showToast(d.message || 'Imeshindikana.', 'error');
    })
    .catch(()=>showToast('Tatizo la mtandao.','error'));
}
function mpSaveWhitelist(e){
    e.preventDefault();
    const ips = document.getElementById('allowed_ips').value;
    fetch('save_whitelist.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:`ips=${encodeURIComponent(ips)}`})
    .then(r=>r.json())
    .then(d=>{
        if (d.status === 'success') showToast('Whitelist imehifadhiwa! ✅', 'success');
        else showToast(d.message || 'Imeshindikana.', 'error');
    })
    .catch(()=>showToast('Tatizo la mtandao.','error'));
}

</script>
<?php
t5Foot(ob_get_clean());
