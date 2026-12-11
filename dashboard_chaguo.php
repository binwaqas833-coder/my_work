<?php
session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'routeros_api.class.php';
require_once 'layout.php';   // mpangilio wa pamoja
require_once 'mikrotik_helper.php';     // helper mpya (mysqli version)

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    $_SESSION['toast'] = ['type' => 'error', 'msg' => 'Huna ruhusa ya kufikia ukurasa huu. 🚫'];
    header("Location: index.php");
    exit();
}

// ── AJAX: FUTA ANTENA ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action']) && $_POST['ajax_action'] === 'delete_station') {
    header('Content-Type: application/json');
    $station_id = (int)$_POST['station_id'];
    $del = $conn->prepare("DELETE FROM access_points WHERE id=?");
    $del->bind_param("i", $station_id);
    $del->execute();
    echo json_encode(['status' => $del->affected_rows > 0 ? 'success' : 'error', 'msg' => $del->affected_rows > 0 ? 'Antena imefutwa.' : 'Imeshindikana kufuta.']);
    exit();
}

// ── HIFADHI / SASISHA ANTENA (STATION) ──
if (isset($_POST['save_station'])) {
    $reseller_user_id = $conn->real_escape_string($_POST['user_id']);
    $jina_la_ap       = $conn->real_escape_string($_POST['jina_la_ap']);
    $ip_address       = $conn->real_escape_string($_POST['ip_address']);
    $eneo_ilipo       = $conn->real_escape_string($_POST['eneo_ilipo'] ?? '');
    $edit_station_id  = (int)($_POST['edit_station_id'] ?? 0);
    $tarehe           = date('Y-m-d H:i:s');

    if ($edit_station_id > 0) {
        // ── SASISHA ANTENA ILIYOPO (mfano: router/antena imebadilishwa) ──
        $sql_station = "UPDATE access_points
                         SET jina_la_ap='$jina_la_ap', ip_address='$ip_address', eneo_ilipo='$eneo_ilipo'
                         WHERE id=$edit_station_id AND user_id='$reseller_user_id'";
        $success_msg = "Antena ($jina_la_ap) imesasishwa kwa mafanikio! ✏️";
    } else {
        // ── ONGEZA ANTENA MPYA ──
        $sql_station = "INSERT INTO access_points (user_id, jina_la_ap, ip_address, eneo_ilipo, tarehe_ya_kufungwa, status)
                         VALUES ('$reseller_user_id', '$jina_la_ap', '$ip_address', '$eneo_ilipo', '$tarehe', 'offline')";
        $success_msg = "Antena ($jina_la_ap) imehifadhiwa kwa mafanikio! 🎉";
    }

    if ($conn->query($sql_station) === TRUE) {
        $_SESSION['toast'] = ['type' => 'success', 'msg' => $success_msg];
    } else {
        $_SESSION['toast'] = ['type' => 'error', 'msg' => 'Hitilafu ya Database: ' . $conn->error];
    }
    header("Location:dashboard_chaguo.php");
    exit();
}

// ── WATEJA + ANTENA ZAO ──
$current_admin = $conn->real_escape_string($_SESSION['username']);
$res = mysqli_query($conn, "SELECT id, username, role FROM users WHERE role='user' OR username='$current_admin' ORDER BY username ASC");
$wateja = [];
while ($row = mysqli_fetch_assoc($res)) {
    // Vuta antena za kila user
    $uid = (int)$row['id'];
    $st  = mysqli_query($conn, "SELECT id, jina_la_ap, ip_address, eneo_ilipo, status FROM access_points WHERE user_id=$uid ORDER BY id ASC");
    $row['stations'] = [];
    while ($s = mysqli_fetch_assoc($st)) $row['stations'][] = $s;

    // Vuta mipangilio ya MikroTik iliyopo (kama ipo) - kwa ajili ya kuonyesha/edit
    // Hatuvuti api_pass hapa - siri haipaswi kurudishwa kwenye ukurasa/fomu.
    //
    // MULTI-ROUTER: reseller mmoja anaweza kuwa na router NYINGI. Awali hapa
    // kulikuwa "LIMIT 1" bila ORDER BY, hivyo admin aliona router MOJA tu
    // (yoyote) na fomu ilituma user_id peke yake - kila "Sasisha" ikaunda
    // router mpya badala ya kusasisha. Sasa tunavuta ZOTE, na kila fomu
    // inatuma router_id yake.
    $mt_row = mysqli_query($conn, "SELECT router_id, router_label, mikrotik_ip, api_user FROM mikrotik_configs WHERE user_id=$uid ORDER BY router_id ASC");
    $row['mikrotiks'] = [];
    while ($m = mysqli_fetch_assoc($mt_row)) $row['mikrotiks'][] = $m;

    $wateja[] = $row;
}

// ── STATS ──
$total_users    = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM users WHERE role='user'"))['c'] ?? 0;
$total_stations = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM access_points"))['c'] ?? 0;
$total_mikrotik = mysqli_fetch_assoc(mysqli_query($conn,"SELECT COUNT(*) c FROM mikrotik_configs"))['c'] ?? 0;
?>
<?php
// Mwonekano: mpangilio wa pamoja (assets/tech5g.css). Markup ya
// ndani imebaki ILE ILE - assets/tech5g-bridge.css inaipaka kwa
// muundo mpya. Ona kichwa cha faili hiyo kwa sababu.
t5Head('Admin Dashboard', 'user_dashboard.php', true, [
    'sub' => 'Karibu, <strong>' . h($_SESSION['username'] ?? '') . '</strong> &mdash; usimamizi wa mfumo',
    'vitendo' =>
        '<a class="t5-btn" href="user_dashboard.php"><i class="fa-solid fa-chart-pie"></i> Billing</a>'
      . '<a class="t5-btn" href="admin.php"><i class="fa-solid fa-user-shield"></i> Admin Panel</a>',
    'css' => ['assets/tech5g-bridge.css'],
]);
?>

<div id="toastContainer"></div>

<?php if(isset($_SESSION['toast'])): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    showToast(
        '<?php echo addslashes(htmlspecialchars($_SESSION['toast']['msg'], ENT_QUOTES)); ?>',
        '<?php echo $_SESSION['toast']['type']; ?>'
    );
});
</script>
<?php unset($_SESSION['toast']); ?>
<?php endif; ?>

<div class="wrapper">

    <!-- HEADER -->
    <!-- STAT CARDS -->
    <div class="stats-row">
        <div class="stat-card c1">
            <div class="stat-label">Jumla ya Wateja</div>
            <div class="stat-value"><?php echo $total_users; ?></div>
            <div class="stat-sub">Resellers wote</div>
            <i class="fa-solid fa-users stat-icon"></i>
        </div>
        <div class="stat-card c2">
            <div class="stat-label">Vituo (Stations)</div>
            <div class="stat-value" id="totalStationsVal"><?php echo $total_stations; ?></div>
            <div class="stat-sub">Access Points zote</div>
            <i class="fa-solid fa-tower-broadcast stat-icon"></i>
        </div>
        <div class="stat-card c3">
            <div class="stat-label">MikroTik Configs</div>
            <div class="stat-value"><?php echo $total_mikrotik; ?></div>
            <div class="stat-sub">Routers zilizosajiliwa</div>
            <i class="fa-solid fa-router stat-icon"></i>
        </div>
    </div>

    <!-- MAIN TABLE -->
    <div class="panel">
        <div class="panel-title">
            <h3><i class="fa-solid fa-users-gear"></i> Wateja (Owners & Resellers)</h3>
            <span style="font-family:var(--mono);font-size:11px;color:var(--ink-500);">
                <?php echo count($wateja); ?> watumiaji
            </span>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="width:14%;">Jina la Mteja</th>
                        <th style="width:8%;">Role</th>
                        <th style="width:36%;">Mipangilio ya MikroTik</th>
                        <th style="width:20%;">Ongeza Station</th>
                        <th style="width:22%;">Antena Zilizopo</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach($wateja as $row):
                    $is_me = ($row['username'] === $_SESSION['username']);
                ?>
                <tr>
                    <!-- Jina -->
                    <td>
                        <strong style="color:var(--blue-600);"><?php echo htmlspecialchars($row['username']); ?></strong>
                        <?php if($is_me): ?>
                        <span class="badge-me" style="margin-top:4px;">Wewe</span>
                        <?php endif; ?>
                    </td>

                    <!-- Role -->
                    <td>
                        <?php if($row['role']==='admin'): ?>
                            <span class="badge-admin">ADMIN</span>
                        <?php else: ?>
                            <span class="badge-user">USER</span>
                        <?php endif; ?>
                    </td>

                    <!-- MikroTik Form -->
                    <td>
                        <?php /* Fomu MOJA kwa kila router aliyonayo - kila moja inatuma router_id yake */ ?>
                        <?php foreach ($row['mikrotiks'] as $mt): ?>
                        <form action="save_mikrotik.php" method="POST" class="mini-form" style="margin-bottom:8px;">
                            <input type="hidden" name="user_id"    value="<?php echo $row['id']; ?>">
                            <input type="hidden" name="router_id"  value="<?php echo (int)$mt['router_id']; ?>">
                            <input type="hidden" name="mteja_name" value="<?php echo htmlspecialchars($row['username']); ?>">
                            <div class="mini-head">
                                <span class="rtr-chip">#<?php echo (int)$mt['router_id']; ?></span>
                                <span class="rtr-name"><?php echo htmlspecialchars($mt['router_label']); ?></span>
                            </div>
                            <input type="text"     name="mikrotik_ip" class="mini-input" placeholder="IP ya Router"
                                   value="<?php echo htmlspecialchars($mt['mikrotik_ip']); ?>" required>
                            <input type="text"     name="api_user"    class="mini-input" placeholder="API User"
                                   value="<?php echo htmlspecialchars($mt['api_user']); ?>" required>
                            <input type="password" name="api_pass"    class="mini-input"
                                   placeholder="API Pass (acha wazi kubaki ile ile)"
                                   autocomplete="new-password">
                            <button type="submit" class="btn btn-green btn-sm">
                                <i class="fa-solid fa-floppy-disk"></i> Sasisha
                            </button>
                        </form>
                        <?php endforeach; ?>

                        <?php /* Fomu ya kuongeza router MPYA (haina router_id).
                                 Imekunjwa: haihitajiki mara nyingi, na ikiwa wazi
                                 kwa kila mteja ilifanya jedwali lisisomeke. */ ?>
                        <details class="rtr-add">
                        <summary><i class="fa-solid fa-plus"></i> Router mpya</summary>
                        <form action="save_mikrotik.php" method="POST" class="mini-form">
                            <input type="hidden" name="user_id"    value="<?php echo $row['id']; ?>">
                            <input type="hidden" name="mteja_name" value="<?php echo htmlspecialchars($row['username']); ?>">
                            <input type="text"     name="mikrotik_ip" class="mini-input" placeholder="IP ya Router" required>
                            <input type="text"     name="api_user"    class="mini-input" placeholder="API User" required>
                            <input type="password" name="api_pass"    class="mini-input" placeholder="API Pass"
                                   autocomplete="new-password" required>
                            <button type="submit" class="btn btn-blue btn-sm">
                                <i class="fa-solid fa-plus"></i> Ongeza
                            </button>
                        </form>
                        </details>
                    </td>

                    <!-- Ongeza Station -->
                    <td>
                        <button class="btn btn-blue btn-sm"
                            onclick="funguaStationModal(<?php echo $row['id']; ?>, '<?php echo htmlspecialchars($row['username'],ENT_QUOTES); ?>')">
                            <i class="fa-solid fa-plus"></i> Ongeza Station
                        </button>
                    </td>

                    <!-- ✅ Antena Zilizopo + Futa -->
                    <td>
                        <div class="stations-list" id="stations-list-<?php echo $row['id']; ?>">
                        <?php if(!empty($row['stations'])): ?>
                            <?php foreach($row['stations'] as $st): ?>
                            <div class="station-item" id="station-item-<?php echo $st['id']; ?>">
                                <div class="station-info">
                                    <div class="station-name">
                                        <i class="fa-solid fa-tower-broadcast" style="font-size:10px;color:var(--blue-600);margin-right:4px;"></i>
                                        <?php echo htmlspecialchars($st['jina_la_ap']); ?>
                                    </div>
                                    <div class="station-ip"><?php echo htmlspecialchars($st['ip_address']); ?></div>
                                    <?php if($st['eneo_ilipo']): ?>
                                    <div class="station-eneo">
                                        <i class="fa-solid fa-location-dot" style="font-size:9px;color:var(--danger);"></i>
                                        <?php echo htmlspecialchars($st['eneo_ilipo']); ?>
                                    </div>
                                    <?php endif; ?>
                                </div>
                                <div style="display:flex;flex-direction:column;align-items:flex-end;gap:4px;">
                                    <span class="badge-<?php echo $st['status']==='online'?'online':'offline'; ?>">
                                        <?php echo strtoupper($st['status']); ?>
                                    </span>
                                    <div style="display:flex;gap:4px;">
                                        <button class="btn btn-blue btn-sm"
                                            onclick="funguaEditStation(<?php echo $st['id']; ?>, <?php echo $row['id']; ?>, '<?php echo htmlspecialchars($row['username'],ENT_QUOTES); ?>', '<?php echo htmlspecialchars($st['jina_la_ap'],ENT_QUOTES); ?>', '<?php echo htmlspecialchars($st['ip_address'],ENT_QUOTES); ?>', '<?php echo htmlspecialchars($st['eneo_ilipo'],ENT_QUOTES); ?>')"
                                            style="padding:4px 10px;font-size:10px;">
                                            <i class="fa-solid fa-pen"></i>
                                        </button>
                                        <button class="btn btn-red btn-sm"
                                            onclick="funguaFutaStation(<?php echo $st['id']; ?>, '<?php echo htmlspecialchars($st['jina_la_ap'],ENT_QUOTES); ?>', <?php echo $row['id']; ?>)"
                                            style="padding:4px 10px;font-size:10px;">
                                            <i class="fa-solid fa-trash-can"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <div class="station-empty" id="no-stations-<?php echo $row['id']; ?>">
                                <i class="fa-solid fa-circle-info" style="font-size:10px;"></i>
                                Hakuna antena bado
                            </div>
                        <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- Footer ya zamani imeondolewa: t5Foot() ndiyo inayotoa footer moja,
     iliyotafsiriwa (te('haki_zote')). Mbili zilikuwa zinaonekana. -->

<!-- ═══ MODAL: ONGEZA STATION ═══ -->
<div class="modal-overlay" id="stationModal">
    <div class="modal-content">
        <div class="modal-header">
            <h4 id="stationModalTitle"><i class="fa-solid fa-tower-broadcast"></i> Ongeza Antena (Station)</h4>
            <button class="modal-close-x" onclick="fungaModal('stationModal')">&times;</button>
        </div>
        <form action="" method="POST" id="stationForm">
            <input type="hidden" name="save_station" value="1">
            <input type="hidden" name="user_id" id="station_user_id">
            <input type="hidden" name="edit_station_id" id="edit_station_id" value="">

            <div class="modal-label">Mteja</div>
            <div id="station_mteja_display"
                 style="background:var(--ink-50);border:1px solid var(--ink-200);border-radius:9px;padding:10px 14px;margin-bottom:14px;font-weight:700;color:var(--blue-600);">
            </div>

            <div class="modal-label">Jina la Antena</div>
            <input type="text" name="jina_la_ap" class="modal-input" placeholder="Mfano: Station A" required>

            <div class="modal-label">IP ya Access Point</div>
            <input type="text" name="ip_address" class="modal-input" placeholder="Mfano: 192.168.10.1" required>

            <div class="modal-label">Eneo Ilipo (si lazima)</div>
            <input type="text" name="eneo_ilipo" class="modal-input" placeholder="Mfano: Mtaa wa Mji Mpya">

            <div class="modal-footer">
                <button type="button" class="btn-cancel" onclick="fungaModal('stationModal')">Ghairi</button>
                <button type="submit" class="btn-save" id="stationSaveBtn">
                    <i class="fa-solid fa-tower-broadcast"></i> Hifadhi Station
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ═══ MODAL: CONFIRM FUTA STATION ═══ -->
<div class="modal-overlay" id="deleteStationModal">
    <div class="modal-content sm">
        <div class="modal-icon-big">🗑️</div>
        <h4 style="font-size:18px;font-weight:800;margin-bottom:8px;">Futa Antena?</h4>
        <p id="deleteStationMsg" style="color:var(--ink-500);font-size:13px;margin-bottom:22px;line-height:1.6;"></p>
        <div class="modal-footer center">
            <button class="btn-cancel" onclick="fungaModal('deleteStationModal')">Ghairi</button>
            <button class="btn-confirm-red" id="confirmDeleteBtn" onclick="tekelezaFutaStation()">
                <i class="fa-solid fa-trash-can"></i> Ndiyo, Futa
            </button>
        </div>
    </div>
</div>

<script>
// ══ TOAST ══
function showToast(msg, type) {
    type = type || 'info';
    const icons = { success:'fa-circle-check', error:'fa-circle-xmark', warning:'fa-triangle-exclamation', info:'fa-circle-info' };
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
    t.innerHTML = '<i class="fa-solid '+(icons[type]||'fa-circle-info')+' ti"></i><span class="toast-msg">'+msg+'</span><button class="toast-close" onclick="this.parentElement.remove()">✕</button>';
    c.appendChild(t);
    setTimeout(function() { t.style.animation='toastOut 0.4s ease forwards'; setTimeout(function(){t.remove();},400); }, 4000);
}

// ══ MODAL: FUNGUA / FUNGA ══
function funguaModal(id) { document.getElementById(id).classList.add('active'); }
function fungaModal(id)  { document.getElementById(id).classList.remove('active'); }

// Funga ukibonyeza nje
['stationModal','deleteStationModal'].forEach(function(id) {
    document.getElementById(id).addEventListener('click', function(e) {
        if (e.target === this) fungaModal(id);
    });
});

// ══ ONGEZA STATION MODAL (mpya) ══
function funguaStationModal(userId, username) {
    document.getElementById('stationForm').reset();
    document.getElementById('station_user_id').value = userId;
    document.getElementById('station_mteja_display').textContent = username;
    document.getElementById('edit_station_id').value = '';

    // Hakikisha modal iko kwenye hali ya "Ongeza" (siyo "Badilisha")
    document.getElementById('stationModalTitle').innerHTML = '<i class="fa-solid fa-tower-broadcast"></i> Ongeza Antena (Station)';
    document.getElementById('stationSaveBtn').innerHTML = '<i class="fa-solid fa-tower-broadcast"></i> Hifadhi Station';

    funguaModal('stationModal');
}

// ══ BADILISHA STATION ILIYOPO ══
function funguaEditStation(stationId, userId, username, jina, ip, eneo) {
    document.getElementById('stationForm').reset();
    document.getElementById('station_user_id').value = userId;
    document.getElementById('station_mteja_display').textContent = username;
    document.getElementById('edit_station_id').value = stationId;

    // Jaza taarifa zilizopo za antena hii
    document.querySelector('#stationForm input[name="jina_la_ap"]').value = jina;
    document.querySelector('#stationForm input[name="ip_address"]').value = ip;
    document.querySelector('#stationForm input[name="eneo_ilipo"]').value = eneo;

    // Badilisha modal iwe kwenye hali ya "Badilisha"
    document.getElementById('stationModalTitle').innerHTML = '<i class="fa-solid fa-pen"></i> Badilisha Antena';
    document.getElementById('stationSaveBtn').innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Sasisha Station';

    funguaModal('stationModal');
}

// ══ FUTA STATION ══
let pendingStationId  = null;
let pendingUserId     = null;

function funguaFutaStation(stationId, jinaStation, userId) {
    pendingStationId = stationId;
    pendingUserId    = userId;
    document.getElementById('deleteStationMsg').innerHTML =
        'Una uhakika unataka kufuta antena <strong>' + jinaStation + '</strong>?<br>' +
        '<small style="color:var(--danger);">Kitendo hiki hakiwezi kurudishwa!</small>';
    funguaModal('deleteStationModal');
}

function tekelezaFutaStation() {
    if (!pendingStationId) return;
    fungaModal('deleteStationModal');

    const btn  = document.getElementById('confirmDeleteBtn');
    const orig = btn.innerHTML;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Inafuta...';
    btn.disabled  = true;

    fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'ajax_action=delete_station&station_id=' + pendingStationId
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        btn.innerHTML = orig;
        btn.disabled  = false;

        if (data.status === 'success') {
            // Ondoa station item kwa animation
            const item = document.getElementById('station-item-' + pendingStationId);
            if (item) {
                item.classList.add('removing');
                setTimeout(function() {
                    item.remove();
                    // Kama hakuna stations zilizobaki, onyesha "Hakuna antena"
                    const list = document.getElementById('stations-list-' + pendingUserId);
                    if (list && !list.querySelector('.station-item')) {
                        list.innerHTML = '<div class="station-empty"><i class="fa-solid fa-circle-info" style="font-size:10px;"></i> Hakuna antena bado</div>';
                    }
                }, 420);
            }
            // Punguza hesabu ya stations
            const sv = document.getElementById('totalStationsVal');
            if (sv) sv.textContent = Math.max(0, parseInt(sv.textContent) - 1);

            showToast('Antena imefutwa. 🗑️', 'info');
        } else {
            showToast(data.msg || 'Imeshindikana kufuta.', 'error');
        }
    })
    .catch(function() {
        btn.innerHTML = orig;
        btn.disabled  = false;
        showToast('Tatizo la mtandao. Jaribu tena.', 'error');
    });
}
</script>

<?php t5Foot(); ?>
