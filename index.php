<?php
session_start();
// Kama mtumiaji ameshajilogi, mpeleke moja kwa moja kwenye dashboard
if (isset($_SESSION['user_id'])) {
    header("Location: " . ($_SESSION['role'] == 'admin' ? "dashboard_chaguo.php" : "user_dashboard.php"));
    exit();
}
require_once 'layout.php';

// Fomu ipi ifunguke: kuingia (chaguo-msingi), kujiandikisha, au kusahau.
// ?form= inatoka kwenye viungo vya ndani pekee; thamani nyingine
// inapuuzwa.
$fomu = in_array($_GET['form'] ?? '', ['signup', 'forgot'], true) ? $_GET['form'] : 'login';

t5HeadAuth('Ingia', ['hero' => true]);
?>

<?php if (isset($_GET['msg'])): ?>
    <div class="t5-alert t5-alert-warn">
        <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
        <div><?= h($_GET['msg']) ?></div>
    </div>
<?php endif; ?>

<!-- ══ INGIA ════════════════════════════════════════════════════════ -->
<form action="process_engine.php" method="POST" id="loginForm"
      class="t5-card" <?= $fomu !== 'login' ? 'hidden' : '' ?> data-t5-lock>
    <input type="hidden" name="action" value="login">
    <div class="t5-card-body">
        <h2 class="t5-mb-4">Ingia</h2>

        <div class="t5-field">
            <label class="t5-label" for="l-user">Jina la mtumiaji</label>
            <input class="t5-input" type="text" id="l-user" name="username"
                   autocomplete="username" required autofocus>
        </div>

        <div class="t5-field t5-mb-0">
            <label class="t5-label" for="l-pass">Nywila</label>
            <div style="position:relative">
                <input class="t5-input" type="password" id="l-pass" name="password"
                       autocomplete="current-password" required style="padding-right:40px">
                <button type="button" class="t5-btn t5-btn-ghost t5-btn-sm"
                        onclick="togglePass('l-pass', this)" aria-label="Onyesha nywila"
                        style="position:absolute;right:4px;top:50%;transform:translateY(-50%)">
                    <i class="fa-regular fa-eye"></i>
                </button>
            </div>
        </div>
    </div>
    <div class="t5-card-foot">
        <button class="t5-btn t5-btn-primary t5-btn-lg" type="submit" style="width:100%">
            <span class="t5-btn-label"><i class="fa-solid fa-right-to-bracket"></i> Ingia</span>
        </button>
        <div class="t5-row" style="justify-content:space-between;margin-top:var(--s-3)">
            <a href="?form=forgot" class="t5-sm">Umesahau nywila?</a>
            <a href="?form=signup" class="t5-sm">Jiandikishe</a>
        </div>
    </div>
</form>

<!-- ══ JIANDIKISHE ══════════════════════════════════════════════════ -->
<form action="process_engine.php" method="POST" id="signupForm"
      class="t5-card" <?= $fomu !== 'signup' ? 'hidden' : '' ?> data-t5-lock>
    <input type="hidden" name="action" value="signup">
    <div class="t5-card-body">
        <h2 class="t5-mb-4">Jiandikishe</h2>

        <div class="t5-field">
            <label class="t5-label" for="s-user">Jina la mtumiaji</label>
            <input class="t5-input" type="text" id="s-user" name="username"
                   autocomplete="username" required>
        </div>
        <div class="t5-field">
            <label class="t5-label" for="s-mail">Barua pepe</label>
            <input class="t5-input" type="email" id="s-mail" name="email"
                   autocomplete="email" required>
            <div class="t5-hint">Utatumiwa namba ya kuthibitisha hapa.</div>
        </div>
        <div class="t5-field">
            <label class="t5-label" for="s-simu">Namba ya simu</label>
            <input class="t5-input" type="tel" id="s-simu" name="phone"
                   autocomplete="tel" placeholder="0712345678" required>
        </div>
        <div class="t5-field t5-mb-0">
            <label class="t5-label" for="s-pass">Nywila</label>
            <div style="position:relative">
                <input class="t5-input" type="password" id="s-pass" name="password"
                       autocomplete="new-password" required style="padding-right:40px">
                <button type="button" class="t5-btn t5-btn-ghost t5-btn-sm"
                        onclick="togglePass('s-pass', this)" aria-label="Onyesha nywila"
                        style="position:absolute;right:4px;top:50%;transform:translateY(-50%)">
                    <i class="fa-regular fa-eye"></i>
                </button>
            </div>
        </div>
    </div>
    <div class="t5-card-foot">
        <button class="t5-btn t5-btn-primary t5-btn-lg" type="submit" style="width:100%">
            <span class="t5-btn-label"><i class="fa-solid fa-user-plus"></i> Jiandikishe</span>
        </button>
        <div style="text-align:center;margin-top:var(--s-3)">
            <a href="?form=login" class="t5-sm">Rudi kuingia</a>
        </div>
    </div>
</form>

<!-- ══ SAHAU NYWILA ═════════════════════════════════════════════════ -->
<form action="process_engine.php" method="POST" id="forgotForm"
      class="t5-card" <?= $fomu !== 'forgot' ? 'hidden' : '' ?> data-t5-lock>
    <input type="hidden" name="action" value="reset">
    <div class="t5-card-body">
        <h2 class="t5-mb-3">Badilisha nywila</h2>
        <p class="t5-sm t5-dim t5-mb-4">
            Ombi lako litathibitishwa na msimamizi kabla nywila mpya haijaanza kufanya kazi.
        </p>

        <div class="t5-field">
            <label class="t5-label" for="f-user">Jina la mtumiaji</label>
            <input class="t5-input" type="text" id="f-user" name="username" required>
        </div>
        <div class="t5-field t5-mb-0">
            <label class="t5-label" for="f-pass">Nywila mpya</label>
            <div style="position:relative">
                <input class="t5-input" type="password" id="f-pass" name="password"
                       autocomplete="new-password" required style="padding-right:40px">
                <button type="button" class="t5-btn t5-btn-ghost t5-btn-sm"
                        onclick="togglePass('f-pass', this)" aria-label="Onyesha nywila"
                        style="position:absolute;right:4px;top:50%;transform:translateY(-50%)">
                    <i class="fa-regular fa-eye"></i>
                </button>
            </div>
        </div>
    </div>
    <div class="t5-card-foot">
        <button class="t5-btn t5-btn-primary t5-btn-lg" type="submit" style="width:100%">
            <span class="t5-btn-label"><i class="fa-solid fa-key"></i> Tuma ombi</span>
        </button>
        <div style="text-align:center;margin-top:var(--s-3)">
            <a href="?form=login" class="t5-sm">Rudi kuingia</a>
        </div>
    </div>
</form>

<?php
ob_start();
?>
<script>
/* Onyesha/ficha nywila. Inabadilisha ikoni pia, vinginevyo mtu
   hajui kama imeonyeshwa au la. */
function togglePass(id, btn) {
    var el = document.getElementById(id);
    if (!el) return;
    var onyesha = (el.type === 'password');
    el.type = onyesha ? 'text' : 'password';
    var i = btn.querySelector('i');
    if (i) i.className = onyesha ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
    btn.setAttribute('aria-label', onyesha ? 'Ficha nywila' : 'Onyesha nywila');
}
</script>
<?php
t5FootAuth(ob_get_clean());
?>
