<?php
session_start();
include 'login_signup.php';
require_once 'routeros_api.class.php';
require_once 'layout.php';   // mpangilio wa pamoja
require_once 'mikrotik_helper.php';     // toleo JIPYA (multi-router)


if (!isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$my_id = (int)$_SESSION['user_id'];

// ── MUHIMU (MULTI-ROUTER): setup ya bei sasa ni per-router, siyo per-user.
// Kama hana router yoyote bado, lazima aende my_mikrotiks.php kwanza -
// haiwezekani kuweka tariffs bila kujua ni router ipi. ──
$router_id = (int)($_SESSION['active_router_id'] ?? 0);
if ($router_id > 0) {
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

// ── KAMA ROUTER HII TAYARI INA TARIFFS, MPELEKE DASHBOARD MOJA KWA MOJA ──
$check = $conn->prepare("SELECT COUNT(*) as c FROM tariffs WHERE router_id = ?");
$check->bind_param("i", $router_id);
$check->execute();
$has_tariffs = $check->get_result()->fetch_assoc()['c'] > 0;

if ($has_tariffs) {
    header("Location: user_dashboard.php");
    exit();
}

// Jina la router hii (kwa ajili ya UI - "unaweka bei za Router X")
$rl_stmt = $conn->prepare("SELECT router_label FROM mikrotik_configs WHERE router_id = ?");
$rl_stmt->bind_param("i", $router_id);
$rl_stmt->execute();
$router_label = $rl_stmt->get_result()->fetch_assoc()['router_label'] ?? 'Router Yako';
$rl_stmt->close();
?>
<?php
// Mwonekano: mpangilio wa pamoja (assets/tech5g.css).
// Markup ya ndani imebaki ILE ILE - assets/tech5g-bridge.css
// inaipaka kwa muundo mpya. Ona kichwa cha faili hiyo.
t5Head(t('nav_vifurushi'), 'setup_tariffs.php', $is_admin ?? false, [
    'css' => ['assets/tech5g-bridge.css'],
]);
?>

<div id="toastContainer"></div>

<div class="wrap">
    <div class="card">
        <div class="head">
            <div class="icon"><i class="fa-solid fa-tags"></i></div>
            <h1>Weka Bei za Vifurushi Vyako</h1>
            <p>Kwa router: <strong style="color:var(--good);"><?php echo htmlspecialchars($router_label); ?></strong> —
               weka bei za vifurushi vitatu vya msingi. Unaweza kuvibadilisha wakati wowote baadaye kwenye Mipangilio.</p>
        </div>

        <form id="tariffSetupForm">
            <!-- SIKU -->
            <div class="pkg-card" id="card-siku">
                <div class="pkg-head">
                    <div class="pkg-icon g"><i class="fa-solid fa-clock"></i></div>
                    <div>
                        <div class="pkg-title">Kifurushi cha Siku</div>
                        <div class="pkg-sub">Daily Package</div>
                    </div>
                </div>
                <div class="field-row">
                    <div>
                        <label class="field-label">Bei (Tsh)</label>
                        <input type="number" class="field-input" name="siku_price" placeholder="1000" min="1">
                    </div>
                    <div>
                        <label class="field-label">Speed</label>
                        <input type="text" class="field-input" name="siku_speed" placeholder="4 Mbps">
                    </div>
                </div>
            </div>

            <!-- WIKI -->
            <div class="pkg-card" id="card-wiki">
                <div class="pkg-head">
                    <div class="pkg-icon b"><i class="fa-solid fa-calendar-days"></i></div>
                    <div>
                        <div class="pkg-title">Kifurushi cha Wiki</div>
                        <div class="pkg-sub">Weekly Package</div>
                    </div>
                </div>
                <div class="field-row">
                    <div>
                        <label class="field-label">Bei (Tsh)</label>
                        <input type="number" class="field-input" name="wiki_price" placeholder="5000" min="1">
                    </div>
                    <div>
                        <label class="field-label">Speed</label>
                        <input type="text" class="field-input" name="wiki_speed" placeholder="4 Mbps">
                    </div>
                </div>
            </div>

            <!-- MWEZI -->
            <div class="pkg-card" id="card-mwezi">
                <div class="pkg-head">
                    <div class="pkg-icon o"><i class="fa-solid fa-calendar-plus"></i></div>
                    <div>
                        <div class="pkg-title">Kifurushi cha Mwezi</div>
                        <div class="pkg-sub">Monthly Package</div>
                    </div>
                </div>
                <div class="field-row">
                    <div>
                        <label class="field-label">Bei (Tsh)</label>
                        <input type="number" class="field-input" name="mwezi_price" placeholder="15000" min="1">
                    </div>
                    <div>
                        <label class="field-label">Speed</label>
                        <input type="text" class="field-input" name="mwezi_speed" placeholder="10 Mbps">
                    </div>
                </div>
            </div>

            <div class="actions">
                <button type="button" class="btn btn-skip" onclick="askSkipSetup()">
                    <i class="fa-solid fa-forward"></i> Ruka kwa Sasa
                </button>
                <button type="submit" class="btn btn-primary" id="saveBtn">
                    <i class="fa-solid fa-floppy-disk"></i> Hifadhi na Endelea
                </button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: CONFIRM SKIP -->
<div class="modal-overlay" id="skipModal">
    <div class="modal-content">
        <div class="micon">⏭️</div>
        <h4>Una uhakika unataka kuruka?</h4>
        <p>Hutaweza kuuza vocha hadi uweke bei za vifurushi baadaye kwenye Mipangilio.</p>
        <div class="modal-footer-center">
            <button class="btn-cancel" onclick="fungaModal('skipModal')">Ghairi</button>
            <button class="btn-confirm-skip" onclick="confirmSkip()">
                <i class="fa-solid fa-forward"></i> Ndiyo, Ruka
            </button>
        </div>
    </div>
</div>

<script>
// ══ TOAST (sawa na user_dashboard.php) ══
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
    setTimeout(()=>{t.style.animation='toastOut 0.4s ease forwards';setTimeout(()=>t.remove(),400);},3500);
}

// ══ MODALS ══
function funguaModal(id){document.getElementById(id).classList.add('active');}
function fungaModal(id){document.getElementById(id).classList.remove('active');}

// ══ VALIDATION YA FOMU (kuonyesha toast badala ya alert/error box) ══
function validateForm() {
    const fields = [
        {name:'siku_price',  card:'card-siku',  label:'Bei ya Siku'},
        {name:'siku_speed',  card:'card-siku',  label:'Speed ya Siku'},
        {name:'wiki_price',  card:'card-wiki',  label:'Bei ya Wiki'},
        {name:'wiki_speed',  card:'card-wiki',  label:'Speed ya Wiki'},
        {name:'mwezi_price', card:'card-mwezi', label:'Bei ya Mwezi'},
        {name:'mwezi_speed', card:'card-mwezi', label:'Speed ya Mwezi'},
    ];

    document.querySelectorAll('.pkg-card').forEach(c => c.classList.remove('invalid'));

    let firstError = null;
    for (const f of fields) {
        const input = document.querySelector(`[name="${f.name}"]`);
        const value = input.value.trim();
        if (!value || (input.type === 'number' && parseFloat(value) <= 0)) {
            document.getElementById(f.card).classList.add('invalid');
            if (!firstError) firstError = f.label;
        }
    }

    if (firstError) {
        showToast(`Tafadhali jaza: ${firstError} (na sehemu zingine zilizoangaziwa kwa rangi nyekundu).`, 'error');
        return false;
    }
    return true;
}

// ══ SUBMIT FOMU ══
document.getElementById('tariffSetupForm').addEventListener('submit', function(e) {
    e.preventDefault();

    if (!validateForm()) return;

    const btn = document.getElementById('saveBtn');
    const orig = btn.innerHTML;
    const formData = new FormData(this);
    const params = new URLSearchParams(formData);

    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Inahifadhi...';

    fetch('save_initial_tariffs.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: params.toString()
    })
    .then(r => r.json())
    .then(d => {
        if (d.status === 'success') {
            showToast('Vifurushi vimehifadhiwa! karibu kwenye dashboard yako... 🎉', 'success');
            setTimeout(() => { window.location.href = 'user_dashboard.php'; }, 2000);
        } else {
            showToast(d.message || 'Imeshindikana kuhifadhi. Jaribu tena.', 'error');
            btn.disabled = false;
            btn.innerHTML = orig;
        }
    })
    .catch(() => {
        showToast('Tatizo la mtandao. Jaribu tena.', 'error');
        btn.disabled = false;
        btn.innerHTML = orig;
    });
});

// ══ SKIP SETUP (modal badala ya confirm()) ══
function askSkipSetup() {
    funguaModal('skipModal');
}

function confirmSkip() {
    fungaModal('skipModal');
    showToast('Sawa, unaelekezwa kwenye dashboard...', 'info');
    setTimeout(() => {
        window.location.href = 'user_dashboard.php';
    }, 900);
}
</script>
<?php t5Foot(); ?>
