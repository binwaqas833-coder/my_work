<?php
/**
 * payment_status.php
 * -------------------------------------------------------------
 * Ukurasa wa kuonyesha hali za malipo ya miamala kwa reseller/admin.
 * Umeboreshwa kutumia user_id NA router_id ili kutenganisha miamala
 * ya router tofauti tofauti.
 * -------------------------------------------------------------
 */
session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'layout.php';   // mpangilio wa pamoja

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit();
}

$my_id            = (int)$_SESSION['user_id'];
$active_router_id = (int)($_SESSION['active_router_id'] ?? 0);

$STUCK_MINUTES = 15;

// ── Tafuta / chuja kulingana na user_id na active_router_id ──
$search = trim($_GET['q'] ?? '');

if ($active_router_id > 0) {
    $where  = "WHERE user_id = ? AND router_id = ?";
    $params = [$my_id, $active_router_id];
    $types  = "ii";
} else {
    // Fallback kama hana active router iliyochaguliwa
    $where  = "WHERE user_id = ?";
    $params = [$my_id];
    $types  = "i";
}

if ($search !== '') {
    $where .= " AND (phone LIKE ? OR transaction_id LIKE ? OR voucher_code LIKE ?)";
    $like = "%$search%";
    $params[] = $like; 
    $params[] = $like; 
    $params[] = $like;
    $types .= "sss";
}

// ── Pagination ──
$PER_PAGE = 15;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;

// Idadi jumla ya rekodi
$count_sql = "SELECT COUNT(*) AS total FROM payment_transactions $where";
$count_stmt = $conn->prepare($count_sql);
$count_stmt->bind_param($types, ...$params);
$count_stmt->execute();
$total_rows = (int)$count_stmt->get_result()->fetch_assoc()['total'];
$count_stmt->close();

$total_pages = max(1, (int)ceil($total_rows / $PER_PAGE));
if ($page > $total_pages) $page = $total_pages;
$offset = ($page - 1) * $PER_PAGE;

// Kuleta data
$sql = "SELECT * FROM payment_transactions $where ORDER BY created_at DESC LIMIT ? OFFSET ?";
$stmt = $conn->prepare($sql);
$page_params = array_merge($params, [$PER_PAGE, $offset]);
$stmt->bind_param($types . "ii", ...$page_params);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
?>
<?php
// Mwonekano: mpangilio wa pamoja (assets/tech5g.css).
// Markup ya ndani imebaki ILE ILE - assets/tech5g-bridge.css
// inaipaka kwa muundo mpya. Ona kichwa cha faili hiyo.
t5Head(t(nav_malipo), 'malipo_status.php', $is_admin ?? false, [
    'css' => ['assets/tech5g-bridge.css'],
]);
?>

<div class="wrap">

    <div class="header-card">
        <div class="brand-logo">
            <div class="brand-icon"><i class="fa-solid fa-wifi"></i></div>
            <div>
                <div class="brand-name">Tech 5G Wi-Fi</div>
                <div class="brand-sub"><i class="fa-solid fa-receipt"></i> Hali za Malipo ya Wateja</div>
            </div>
        </div>
        <div class="top-actions">
            <a class="back-btn" href="user_dashboard.php"><i class="fa-solid fa-arrow-left"></i> Rudi Dashboard</a>
            <button class="logout-btn-header" onclick="thibitishaLogout()"><i class="fa-solid fa-right-from-bracket"></i> Logout</button>
        </div>
    </div>

    <p class="sub">Tafuta mteja kwa namba yake ya simu, angalia hali halisi, na jaribu kukamilisha muamala uliokwama.</p>

    <form class="search-bar" method="GET">
        <input type="text" name="q" placeholder="Tafuta kwa namba, rejea, au voucher..." value="<?php echo htmlspecialchars($search); ?>">
        <button type="submit"><i class="fa-solid fa-magnifying-glass"></i> Tafuta</button>
    </form>

    <div class="table-wrap">
    <table>
        <thead>
            <tr>
                <th>Muda</th>
                <th>Simu</th>
                <th>Kifurushi</th>
                <th>Kiasi (Gross)</th>
                <th>Ada 3.8%</th>
                <th>Net (Mmiliki)</th>
                <th>Rejea (Transaction)</th>
                <th>Hali</th>
                <th>Voucher Code</th>
                <th>Kitendo</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($rows)): ?>
            <tr><td colspan="10" class="empty"><i class="fa-solid fa-inbox" style="font-size:24px; margin-bottom:8px; display:block;"></i>Hakuna rekodi zilizopatikana.</td></tr>
        <?php else: foreach ($rows as $r):
            $ni_pending_kwama = ($r['status'] === 'pending') && ((time() - strtotime($r['created_at'])) > $STUCK_MINUTES * 60);
            $badge_class = 'badge-' . $r['status'];

            // 'PAID_PENDING_VOUCHER' ni neno la database. Kwa mtu anayeangalia
            // ukurasa, jambo muhimu ni MOJA: pesa ipo, vocha bado.
            $ni_deni      = ($r['status'] === 'paid_pending_voucher');
            $ni_nakala    = ($r['status'] === 'duplicate');
            $status_label = $ni_deni   ? 'IMELIPWA · VOCHA INASUBIRI'
                          : ($ni_nakala ? 'NAKALA · HAIHESABIKI' : strtoupper($r['status']));
            $dakika_deni  = $ni_deni ? (int)round((time() - strtotime($r['created_at'])) / 60) : 0;
        ?>
            <tr id="row-<?php echo htmlspecialchars($r['transaction_id']); ?>">
                <td style="color:var(--text-dim); font-size:12px;"><?php echo date('d M, H:i', strtotime($r['created_at'])); ?></td>
                <td style="font-weight:600;"><?php echo htmlspecialchars($r['phone']); ?></td>
                <td><?php echo htmlspecialchars($r['package_type']); ?></td>
                <td style="font-weight:700; color:var(--accent);"><?php echo number_format($r['amount']); ?>/=</td>
                <?php // fee_amount/net_amount zinawekwa MARA MOJA muamala unapokamilika
                      // (payment_helper.php). Hazikokotolewi tena hapa - ni zilezile
                      // zinazotumika kwenye cash_out.php. ?>
                <td style="font-family:'Space Mono',monospace; font-size:12px; color:#ffb547;">
                    <?php echo $r['status'] === 'completed' ? number_format($r['fee_amount']) . '/=' : '-'; ?>
                </td>
                <td style="font-family:'Space Mono',monospace; font-size:12px; font-weight:700;">
                    <?php echo $r['status'] === 'completed' ? number_format($r['net_amount']) . '/=' : '-'; ?>
                </td>
                <td style="font-family:'Space Mono',monospace; font-size:11px; color:var(--text-dim);"><?php echo htmlspecialchars($r['transaction_id']); ?></td>
                <td>
                    <span class="badge <?php echo $badge_class; ?>" data-status-label><?php echo $status_label; ?></span>
                    <?php if ($ni_pending_kwama): ?><span class="stuck"><i class="fa-solid fa-triangle-exclamation"></i> Imekwama > <?php echo $STUCK_MINUTES; ?>m</span><?php endif; ?>
                    <?php if ($ni_deni): ?>
                    <span class="deni"><i class="fa-solid fa-hourglass-half"></i>
                        Dakika <?php echo $dakika_deni; ?> · majaribio <?php echo (int)$r['delivery_attempts']; ?>
                        <?php if (!empty($r['fail_reason'])): ?><br><?php echo htmlspecialchars($r['fail_reason']); ?><?php endif; ?>
                    </span>
                    <?php endif; ?>
                    <?php // Nakala: onyesha muamala ULIOTOA vocha, ili mtu asiwaze
                          // pesa imepotea. Hakuna kitufe cha "Kukamilisha" hapa. ?>
                    <?php if ($ni_nakala && !empty($r['fail_reason'])): ?>
                    <span class="stuck" style="color:#94a3b8;"><i class="fa-solid fa-copy"></i> <?php echo htmlspecialchars($r['fail_reason']); ?></span>
                    <?php endif; ?>
                </td>
                <td data-voucher><?php echo $r['voucher_code'] ? "<span class='voucher-code'>{$r['voucher_code']}</span>" : '-'; ?></td>
                <td>
                    <?php if (in_array($r['status'], ['pending', 'failed', 'paid_pending_voucher'])): ?>
                    <button class="btn-retry" onclick="jaribuTena('<?php echo htmlspecialchars($r['transaction_id']); ?>', this)"><i class="fa-solid fa-rotate-right"></i> Kukamilisha</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
    </div>

    <!-- Pagination -->
    <?php $qs = $search !== '' ? '&q=' . urlencode($search) : ''; ?>
    <div class="page-footer">
        <span class="info">
            Jumla ya Miamala: <?php echo number_format($total_rows); ?> &nbsp;·&nbsp; Ukurasa <?php echo $page; ?> / <?php echo $total_pages; ?>
        </span>

        <a href="?page=1<?php echo $qs; ?>" class="<?php echo $page <= 1 ? 'disabled' : ''; ?>"><i class="fa-solid fa-angles-left"></i></a>
        <a href="?page=<?php echo max(1, $page - 1); ?><?php echo $qs; ?>" class="<?php echo $page <= 1 ? 'disabled' : ''; ?>"><i class="fa-solid fa-angle-left"></i></a>

        <?php
        $range = 2;
        $start = max(1, $page - $range);
        $end   = min($total_pages, $page + $range);
        for ($p = $start; $p <= $end; $p++):
        ?>
            <a href="?page=<?php echo $p; ?><?php echo $qs; ?>" class="<?php echo $p === $page ? 'active' : ''; ?>"><?php echo $p; ?></a>
        <?php endfor; ?>

        <a href="?page=<?php echo min($total_pages, $page + 1); ?><?php echo $qs; ?>" class="<?php echo $page >= $total_pages ? 'disabled' : ''; ?>"><i class="fa-solid fa-angle-right"></i></a>
        <a href="?page=<?php echo $total_pages; ?><?php echo $qs; ?>" class="<?php echo $page >= $total_pages ? 'disabled' : ''; ?>"><i class="fa-solid fa-angles-right"></i></a>
    </div>

</div>

<!-- Pop-up Modal ya Logout Confirmation -->
<div id="logoutModal" class="modal-overlay">
    <div class="modal-content">
        <h4 style="font-family:'Syne',sans-serif;font-size:17px;font-weight:800;margin-bottom:12px;color:#fff;">
            <i class="fa-solid fa-right-from-bracket" style="color:var(--red);"></i> Unahakika Unataka Kutoka?
        </h4>
        <p style="font-size:13px;color:var(--text-dim);margin-bottom:20px;">
            Je, una uhakika unataka kuondoka kwenye mfumo?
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

<div class="toast" id="toast"></div>

<script>
function onyeshaToast(ujumbe) {
    const t = document.getElementById('toast');
    t.textContent = ujumbe;
    t.style.display = 'block';
    setTimeout(() => t.style.display = 'none', 4000);
}

function jaribuTena(ref, btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Inajaribu...';

    fetch('retry_payment.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'transaction_id=' + encodeURIComponent(ref)
    })
    .then(r => r.json())
    .then(data => {
        const row = document.getElementById('row-' + ref);
        if (data.status === 'completed') {
            row.querySelector('[data-status-label]').textContent = 'COMPLETED';
            row.querySelector('[data-status-label]').className = 'badge badge-completed';
            row.querySelector('[data-voucher]').innerHTML = "<span class='voucher-code'>" + data.voucher_code + "</span>";
            btn.remove();
            onyeshaToast('✅ Imekamilika! Voucher: ' + data.voucher_code);
        } else if (data.status === 'paid_pending_voucher') {
            // Pesa ipo, router bado haifikiki. Kitufe kinabaki - lakini
            // hakuna haja ya kukibonyeza tena: cron inajaribu yenyewe.
            row.querySelector('[data-status-label]').textContent = 'IMELIPWA · VOCHA INASUBIRI';
            row.querySelector('[data-status-label]').className = 'badge badge-paid_pending_voucher';
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-rotate-right"></i> Kukamilisha';
            onyeshaToast('💰 Pesa ipo, lakini ' + (data.message || 'vocha bado haijatoka') +
                         ' Mfumo utaendelea kujaribu wenyewe.');
        } else {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-rotate-right"></i> Kukamilisha';
            onyeshaToast('⚠️ ' + (data.message || 'Bado imeshindikana.'));
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-rotate-right"></i> Kukamilisha';
        onyeshaToast('Hitilafu ya mtandao. Jaribu tena.');
    });
}

function thibitishaLogout() {
    document.getElementById('logoutModal').classList.add('active');
}
function fungaModal(id) {
    document.getElementById(id).classList.remove('active');
}
</script>
<?php t5Foot(); ?>
