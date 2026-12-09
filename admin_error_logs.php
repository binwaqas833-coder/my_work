<?php
/**
 * admin_error_logs.php
 * -------------------------------------------------------------
 * Admin anaona makosa yote yaliyoandikwa na logSystemError() kutoka
 * mfumo mzima (MikroTik, malipo, database, n.k.), na anaweza kuchuja
 * kwa 'source' au kufuta zilizopitwa na wakati.
 * -------------------------------------------------------------
 */
session_start();
include 'login_signup.php';
require_once 'layout.php';   // mpangilio wa pamoja

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit();
}

// ── AJAX: futa error logs zote (au zilizo zaidi ya siku X) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'clear_logs') {
    header('Content-Type: application/json');
    $days = (int)($_POST['older_than_days'] ?? 0);
    if ($days > 0) {
        $stmt = $conn->prepare("DELETE FROM error_logs WHERE created_at < (NOW() - INTERVAL ? DAY)");
        $stmt->bind_param("i", $days);
        $stmt->execute();
    } else {
        $conn->query("DELETE FROM error_logs");
    }
    echo json_encode(['status' => 'success', 'message' => 'Error logs zimefutwa.']);
    exit();
}

// ── CHUJA ──
$source_filter = trim($_GET['source'] ?? '');
$where = "1=1";
$params = [];
$types = "";
if ($source_filter !== '') {
    $where .= " AND source = ?";
    $params[] = $source_filter;
    $types .= "s";
}

$PER_PAGE = 40;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $PER_PAGE;

$count_stmt = $conn->prepare("SELECT COUNT(*) AS c FROM error_logs WHERE $where");
if ($types) $count_stmt->bind_param($types, ...$params);
$count_stmt->execute();
$total = (int)$count_stmt->get_result()->fetch_assoc()['c'];
$count_stmt->close();
$total_pages = max(1, (int)ceil($total / $PER_PAGE));

$sql = "SELECT * FROM error_logs WHERE $where ORDER BY created_at DESC LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
$all_params = array_merge($params, [$PER_PAGE, $offset]);
$stmt->bind_param($types . "ii", ...$all_params);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Orodha ya "sources" tofauti (kwa dropdown ya kuchuja)
$sources = $conn->query("SELECT DISTINCT source FROM error_logs ORDER BY source ASC")->fetch_all(MYSQLI_ASSOC);
?>
<?php
// Mwonekano: mpangilio wa pamoja (assets/tech5g.css).
// Markup ya ndani imebaki ILE ILE - assets/tech5g-bridge.css
// inaipaka kwa muundo mpya. Ona kichwa cha faili hiyo.
t5Head(t('nav_kumbukumbu'), 'admin_error_logs.php', true, [
    'css' => ['assets/tech5g-bridge.css'],
]);
?>

<div class="wrap">

    <!-- Header Section -->
    <div class="header-card">
        <div class="brand-logo">
            <div class="brand-icon"><i class="fa-solid fa-bug"></i></div>
            <div>
                <div class="brand-name">Tech 5G Wi-Fi</div>
                <div class="brand-sub"><i class="fa-solid fa-shield-halved"></i> Admin Error Logs</div>
            </div>
        </div>
        <div class="top-actions">
            <a class="back-btn" href="admin.php"><i class="fa-solid fa-arrow-left"></i> Rudi Admin Dashboard</a>
            <button class="logout-btn-header" onclick="thibitishaLogout()"><i class="fa-solid fa-right-from-bracket"></i> Logout</button>
        </div>
    </div>

    <!-- Toolbar Section -->
    <div class="toolbar">
        <form method="GET" style="display:flex;gap:8px;align-items:center;">
            <select name="source" onchange="this.form.submit()">
                <option value="">Sources zote</option>
                <?php foreach ($sources as $s): ?>
                    <option value="<?php echo htmlspecialchars($s['source']); ?>" <?php echo $source_filter === $s['source'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($s['source']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </form>
        <button class="btn btn-red" onclick="futaLogs(7)"><i class="fa-solid fa-trash-can"></i> Futa > siku 7</button>
        <button class="btn btn-red" onclick="futaLogs(30)"><i class="fa-solid fa-trash-can"></i> Futa > siku 30</button>
        <button class="btn btn-red" onclick="futaLogs(0)"><i class="fa-solid fa-dumpster"></i> Futa Zote</button>
        <span style="color:var(--text-dim);font-size:12.5px;margin-left:auto;">Jumla: <b><?php echo number_format($total); ?></b></span>
    </div>

    <?php if (empty($rows)): ?>
        <div class="empty">
            <i class="fa-solid fa-circle-check" style="font-size:36px;color:var(--accent);margin-bottom:10px;display:block;"></i>
            Hakuna error logs zilizopatikana. Mfumo uko safi! 🎉
        </div>
    <?php else: ?>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Muda</th>
                    <th>Source</th>
                    <th>User / Router</th>
                    <th>Ujumbe</th>
                    <th>Context</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td style="white-space:nowrap;color:var(--text-dim);font-size:11.5px;font-family:'Space Mono',monospace;">
                        <?php echo date('d M, H:i:s', strtotime($r['created_at'])); ?>
                    </td>
                    <td><span class="src-tag"><?php echo htmlspecialchars($r['source']); ?></span></td>
                    <td style="font-size:11.5px;font-family:'Space Mono',monospace;">
                        <?php echo $r['user_id'] ? 'U:' . (int)$r['user_id'] : '—'; ?>
                        <?php echo $r['router_id'] ? ' / R:' . (int)$r['router_id'] : ''; ?>
                    </td>
                    <td class="msg"><?php echo htmlspecialchars($r['message']); ?></td>
                    <td class="ctx"><?php echo $r['context'] ? htmlspecialchars($r['context']) : '—'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="pager">
        <?php
        $qs = $source_filter !== '' ? '&source=' . urlencode($source_filter) : '';
        for ($p = 1; $p <= $total_pages; $p++):
        ?>
            <a href="?page=<?php echo $p; ?><?php echo $qs; ?>" class="<?php echo $p === $page ? 'active' : ''; ?>"><?php echo $p; ?></a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>

</div>

<!-- Modal ya Logout Confirmation -->
<div id="logoutModal" class="modal-overlay">
    <div class="modal-content">
        <h4 style="font-family:'Syne',sans-serif;font-size:17px;font-weight:800;margin-bottom:12px;color:#fff;">
            <i class="fa-solid fa-right-from-bracket" style="color:var(--red);"></i> Unahakika Unataka Kutoka?
        </h4>
        <p style="font-size:13px;color:var(--text-dim);margin-bottom:20px;">
            Je, una uhakika unataka kuondoka kwenye mfumo wa Admin?
        </p>
        <div style="display:flex;justify-content:flex-end;gap:10px;">
            <button onclick="fungaModal('logoutModal')" style="background:rgba(255,255,255,0.08);color:rgba(255,255,255,0.7);border:1px solid rgba(255,255,255,0.15);padding:9px 18px;border-radius:8px;cursor:pointer;font-weight:600;font-size:13px;">Ghairi</button>
            <a href="logout.php" style="background:var(--red);color:#fff;text-decoration:none;padding:9px 20px;border-radius:8px;font-weight:700;font-size:13px;display:inline-flex;align-items:center;gap:6px;">Ndio, Logout</a>
        </div>
    </div>
</div>

<footer class="footer">
    &copy; <?php echo date('Y'); ?> Tech 5G Wi-Fi System. Haki zote zimehifadhiwa.
</footer>

<script>
function thibitishaLogout() {
    document.getElementById('logoutModal').classList.add('active');
}
function fungaModal(id) {
    document.getElementById(id).classList.remove('active');
}

function futaLogs(days) {
    if (!confirm('Una uhakika unataka kufuta error logs hizi? Hatua hii haiwezi kutenduliwa.')) return;
    fetch('admin_error_logs.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'ajax_action=clear_logs&older_than_days=' + days
    })
    .then(r => r.json())
    .then(() => location.reload())
    .catch(() => alert('Hitilafu ya mtandao.'));
}
</script>

<?php t5Foot(); ?>
