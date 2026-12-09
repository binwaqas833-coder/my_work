<?php
/**
 * sms_campaigns.php
 * -------------------------------------------------------------
 * Kampeni za SMS: kutengeneza, kuthibitisha (bei), kutuma, kufuatilia.
 *
 * HATUA NNE, NA MOJA PEKEE INAYOTUMIA PESA:
 *
 *   1. Tengeneza  -> draft.  Hakuna kinachotumwa.
 *   2. Thibitisha -> ready.  Orodha + bei. Hakuna kinachotumwa.
 *   3. Tuma       -> running. Cron inaanza kutuma.
 *   4. (cron)     -> HAPO ndipo pesa inatumika.
 *
 * Hatua 2 ipo kwa sababu moja: mtumiaji aone "wapokeaji 931, sehemu
 * 931, TSh 20,482" KABLA ya kubonyeza Tuma. Kampeni ya wateja 970 ni
 * pesa halisi, na mfumo usiomwambia ni kiasi gani kabla ya kutuma
 * unamwomba kubahatisha.
 *
 * mysqli iko STRICT: execute() HUTUPA exception. Kila andiko hapa
 * limo kwenye try/catch, vinginevyo mtumiaji anaona ukurasa MTUPU.
 * -------------------------------------------------------------
 */
session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'error_logger.php';
require_once 'sms_campaign_helper.php';
require_once 'ppp_ui.php';

$user_id  = (int) $_SESSION['user_id'];
$is_admin = (($_SESSION['role'] ?? '') === 'admin');
$toast    = null;
$toast_ni = 'ok';

// ══════════════════════════════════════════════════════════════════
//  LANGO: KAMPENI NI ZA ADMIN PEKEE
// ══════════════════════════════════════════════════════════════════
// Limewekwa KABLA ya kushughulikia POST kwa makusudi, hivyo
// linazuia pia ombi la POST lililoundwa kwa mkono - siyo kitufe
// kilichofichwa pekee. Sera yenyewe imo kwenye
// smsCampRuhusaKutuma(), siyo hapa.
if (!smsCampRuhusaKutuma($is_admin)) {
    pppHead('Kampeni za SMS');
    ?>
    <body>
    <div class="wrap">
        <div class="card head">
            <div>
                <h1><i class="fas fa-bullhorn"></i>Kampeni za SMS</h1>
                <div class="sub">Zinahitaji ruhusa ya admin</div>
            </div>
            <div style="display:flex;gap:8px;">
                <a href="user_dashboard.php" class="btn"><i class="fas fa-arrow-left"></i> Dashboard</a>
                <a href="sms_wallet.php" class="btn"><i class="fas fa-chart-pie"></i> Matumizi yangu</a>
            </div>
        </div>
        <div class="card empty">
            <i class="fas fa-lock"></i>
            <strong>Kampeni zinatumwa na admin</strong>
            SMS zinalipiwa kutoka pochi moja ya Tech5G, hivyo matangazo
            ya wingi yanapitia admin. Unahitaji kutuma ujumbe kwa wateja
            wako? Wasiliana na admin.
            <div class="hint" style="margin-top:14px;">
                SMS za kiautomatiki &mdash; onyo la kuisha muda, taarifa ya
                kukatwa, na uthibitisho wa malipo &mdash; zinaendelea kama
                kawaida kwa wateja wako. Unaweza kuona matumizi yako yote
                kwenye <a href="sms_wallet.php">Matumizi yangu</a>.
            </div>
        </div>
    </div>
    </body>
    </html>
    <?php
    exit();
}

// ── Vitendo ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kitendo = $_POST['kitendo'] ?? '';
    try {
        if ($kitendo === 'tengeneza') {
            $jina   = trim((string) ($_POST['jina'] ?? ''));
            $ujumbe = trim((string) ($_POST['ujumbe'] ?? ''));
            $lengo  = (string) ($_POST['lengo'] ?? 'manual');

            if ($jina === '' || $ujumbe === '') {
                throw new RuntimeException('Jina na ujumbe ni lazima.');
            }
            if (!isset(SMS_CAMP_MALENGO[$lengo])) {
                throw new RuntimeException('Lengo halijulikani.');
            }
            $vis = smsCampVigezoVisivyojulikana($ujumbe);
            if ($vis) {
                throw new RuntimeException('Vigezo tusiyoyajua: {{' . implode('}}, {{', $vis)
                    . '}}. Tunajua {{jina}} na {{namba}} pekee.');
            }

            $id = smsCampTengeneza($conn, $user_id, [
                'jina'        => $jina,
                'ujumbe'      => $ujumbe,
                'lengo'       => $lengo,
                'lengo_siku'  => (int) ($_POST['lengo_siku'] ?? 30),
                'namba_mkono' => $lengo === 'manual' ? (string) ($_POST['namba_mkono'] ?? '') : null,
            ], $user_id);

            // Thibitisha mara moja: mtumiaji aone bei bila hatua ya pili.
            $r = smsCampThibitisha($conn, $user_id, $id, $is_admin);
            $toast = $r['ok']
                ? "Kampeni imetengenezwa: wapokeaji {$r['wapokeaji']}."
                  . ($r['tahadhari'] ? ' ' . $r['tahadhari'] : '')
                : 'Kampeni imetengenezwa lakini: ' . $r['kosa'];
            $toast_ni = $r['ok'] && !$r['tahadhari'] ? 'ok' : 'tahadhari';

        } elseif ($kitendo === 'thibitisha') {
            $r = smsCampThibitisha($conn, $user_id, (int) $_POST['id'], $is_admin);
            if (!$r['ok']) { throw new RuntimeException($r['kosa']); }
            $toast = "Orodha imejengwa upya: wapokeaji {$r['wapokeaji']}, sehemu {$r['sehemu']}.";
            if ($r['tahadhari']) { $toast .= ' ' . $r['tahadhari']; $toast_ni = 'tahadhari'; }

        } elseif ($kitendo === 'tuma') {
            // $confirm inatoka kwenye fomu ya hatua ya pili.
            $r = smsCampAnzisha($conn, $user_id, (int) $_POST['id'],
                                ($_POST['confirm'] ?? '') === '1', $is_admin);
            if (!$r['ok']) { throw new RuntimeException($r['kosa']); }
            $toast = 'Kampeni imeanza. Inatumwa kwa batch kila dakika.';

        } elseif (in_array($kitendo, ['pause', 'resume', 'cancel'], true)) {
            $r = smsCampBadiliHali($conn, $user_id, (int) $_POST['id'], $kitendo, $is_admin);
            if (!$r['ok']) { throw new RuntimeException($r['kosa']); }
            $toast = ['pause' => 'Imesimamishwa.', 'resume' => 'Inaendelea.',
                      'cancel' => 'Imefutwa.'][$kitendo];
        }
    } catch (Throwable $e) {
        $toast    = $e->getMessage();
        $toast_ni = 'kosa';
        logSystemError($conn, 'sms_campaigns.php', 'Kitendo kimeshindikana: ' . $e->getMessage(),
            ['user_id' => $user_id, 'context' => ['kitendo' => $kitendo]]);
    }
}

// ── Soma kampeni ──
$kampeni = [];
try {
    $sql = "SELECT * FROM sms_campaigns" . ($is_admin ? '' : ' WHERE user_id = ?')
         . " ORDER BY id DESC LIMIT 50";
    $st = $conn->prepare($sql);
    if (!$is_admin) { $st->bind_param('i', $user_id); }
    $st->execute();
    $kampeni = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
} catch (Throwable $e) {
    $toast = 'Kusoma kampeni kumeshindikana: ' . $e->getMessage();
    $toast_ni = 'kosa';
}

$beji = [
    'draft' => ['Draft', 'p-dis'], 'ready' => ['Tayari', 'p-sync'],
    'running' => ['Inatuma', 'p-active'], 'paused' => ['Imesimama', 'p-susp'],
    'completed' => ['Imekamilika', 'p-active'],
    'partially_failed' => ['Nusu imefeli', 'p-susp'],
    'cancelled' => ['Imefutwa', 'p-exp'],
];

$sababu_sw = [
    'manual' => 'imesimamishwa kwa mkono',
    'insufficient_funds' => 'SALIO LA POCHI LIMEISHA',
    'sender_not_approved' => 'jina la mtumaji halijaidhinishwa',
    'rate_limited' => 'Kliqo wanatuzuia kwa muda',
];
?>
<?php pppHead('Kampeni za SMS'); ?>
<body>
<div class="wrap">

    <div class="card head">
        <div>
            <h1><i class="fas fa-bullhorn"></i>Kampeni za SMS</h1>
            <div class="sub">
                <?= KLIQO_ENABLED ? 'Lango: Kliqo &middot; mtumaji <strong>' . h(KLIQO_SENDER) . '</strong>'
                                  : '<strong style="color:var(--red)">Lango la SMS halijasanidiwa</strong>' ?>
            </div>
        </div>
        <div style="display:flex;gap:8px;">
            <a href="user_dashboard.php" class="btn"><i class="fas fa-arrow-left"></i> Dashboard</a>
            <a href="sms_wallet.php" class="btn"><i class="fas fa-wallet"></i> Pochi &amp; matumizi</a>
            <button class="btn btn-main" id="fungua"><i class="fas fa-plus"></i> Kampeni mpya</button>
        </div>
    </div>

    <?php if ($toast): ?>
        <div class="toast t-<?= h($toast_ni) ?>">
            <i class="fas fa-<?= $toast_ni === 'ok' ? 'circle-check'
                : ($toast_ni === 'kosa' ? 'circle-exclamation' : 'triangle-exclamation') ?>"></i>
            <div><?= h($toast) ?></div>
        </div>
    <?php endif; ?>

    <!-- Fomu -->
    <div class="card" id="fomu" style="display:none;margin-bottom:16px;">
        <h2 style="font-size:1.05rem;margin-bottom:12px;">Kampeni mpya</h2>
        <form method="post">
            <input type="hidden" name="kitendo" value="tengeneza">

            <label class="hint">Jina (la kwako, hawaoni wateja)</label>
            <input name="jina" required maxlength="150" placeholder="Mfano: Ofa ya Desemba">

            <label class="hint" style="margin-top:10px;">Nani apate?</label>
            <select name="lengo" id="lengo">
                <?php foreach (SMS_CAMP_MALENGO as $k => $v): ?>
                    <option value="<?= h($k) ?>"><?= h($v) ?></option>
                <?php endforeach; ?>
            </select>

            <div id="siku-wrap" style="display:none;margin-top:10px;">
                <label class="hint">Siku</label>
                <input type="number" name="lengo_siku" value="30" min="1" max="365">
            </div>

            <div id="mkono-wrap" style="display:none;margin-top:10px;">
                <label class="hint">Namba (tenganisha kwa koma au mstari mpya)</label>
                <textarea name="namba_mkono" rows="4"
                          placeholder="0712345678, 0765432100"></textarea>
            </div>

            <label class="hint" style="margin-top:10px;">
                Ujumbe &mdash; unaweza kutumia <code>{{jina}}</code>
            </label>
            <textarea name="ujumbe" id="ujumbe" rows="4" required maxlength="900"
                      placeholder="Habari {{jina}}, Tech5G ina ofa..."></textarea>
            <div class="hint" id="hesabu" style="margin-top:6px;"></div>

            <div style="margin-top:14px;display:flex;gap:8px;">
                <button class="btn btn-main" type="submit">
                    <i class="fas fa-calculator"></i> Tengeneza na uone bei
                </button>
                <button class="btn" type="button" id="funga">Acha</button>
            </div>
            <div class="hint" style="margin-top:8px;">
                Hakuna SMS inayotumwa hapa. Utaona wapokeaji na bei kwanza.
            </div>
        </form>
    </div>

    <?php if (!$kampeni): ?>
        <div class="card empty">
            <i class="fas fa-bullhorn"></i>
            <strong>Hakuna kampeni bado</strong>
            Kampeni inakuwezesha kutuma ujumbe mmoja kwa wateja wako wote.
        </div>
    <?php endif; ?>

    <?php foreach ($kampeni as $k):
        $b = $beji[$k['hali']] ?? [$k['hali'], 'p-dis'];
        $jumla_r = (int) $k['wapokeaji'];
        $done    = (int) $k['zimetumwa'] + (int) $k['zimeshindikana'];
        $pct     = $jumla_r > 0 ? round($done * 100 / $jumla_r) : 0;
    ?>
    <div class="card" style="margin-bottom:12px;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
            <div style="min-width:220px;">
                <strong style="font-size:1.05rem;"><?= h($k['jina']) ?></strong>
                <span class="pill <?= h($b[1]) ?>" style="margin-left:8px;"><?= h($b[0]) ?></span>
                <div class="hint" style="margin-top:6px;">
                    <?= h(SMS_CAMP_MALENGO[$k['lengo']] ?? $k['lengo']) ?>
                    &middot; <?= h(date('d/m/Y H:i', strtotime($k['created_at']))) ?>
                </div>
                <?php if ($k['sababu_kusimama']): ?>
                    <div class="hint" style="color:var(--accent3);margin-top:4px;">
                        <i class="fas fa-triangle-exclamation"></i>
                        <?= h($sababu_sw[$k['sababu_kusimama']] ?? $k['sababu_kusimama']) ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="stats" style="flex:1;min-width:260px;">
                <div class="stat"><strong><?= (int) $k['wapokeaji'] ?></strong><span>wapokeaji</span></div>
                <div class="stat"><strong><?= (int) $k['sehemu_kadirio'] ?></strong><span>sehemu</span></div>
                <div class="stat">
                    <strong><?= $k['bei_kadirio'] !== null
                        ? number_format((float) $k['bei_kadirio'], 0) : '?' ?></strong>
                    <span>TSh (kadirio)</span>
                </div>
                <div class="stat"><strong><?= (int) $k['zimetumwa'] ?></strong><span>zimetumwa</span></div>
                <?php if ((int) $k['zimeshindikana'] > 0): ?>
                <div class="stat"><strong style="color:var(--red)"><?= (int) $k['zimeshindikana'] ?></strong><span>zimefeli</span></div>
                <?php endif; ?>
            </div>
        </div>

        <div class="mono hint" style="margin-top:10px;padding:10px;background:var(--surface2);border-radius:10px;">
            <?= nl2br(h(mb_substr($k['ujumbe'], 0, 300))) ?>
        </div>

        <?php if ((int) $k['walioachwa'] > 0):
            $ach = json_decode((string) $k['sababu_achwa'], true) ?: []; ?>
            <div class="hint" style="margin-top:8px;">
                <i class="fas fa-filter"></i> Walioachwa <?= (int) $k['walioachwa'] ?>:
                <?php
                $maneno = ['namba_mbovu' => 'namba mbovu', 'nakala' => 'nakala'];
                $sehemu_txt = [];
                foreach ($ach as $kk => $vv) {
                    if ((int) $vv > 0) { $sehemu_txt[] = (int) $vv . ' ' . ($maneno[$kk] ?? $kk); }
                }
                echo h(implode(', ', $sehemu_txt));
                ?>
            </div>
        <?php endif; ?>

        <?php if (in_array($k['hali'], ['running', 'paused', 'completed', 'partially_failed'], true)): ?>
            <div style="margin-top:10px;height:6px;background:var(--surface2);border-radius:99px;overflow:hidden;">
                <div style="height:100%;width:<?= $pct ?>%;background:var(--accent);"></div>
            </div>
            <div class="hint" style="margin-top:4px;"><?= $done ?> / <?= $jumla_r ?> (<?= $pct ?>%)</div>
        <?php endif; ?>

        <div class="vitendo" style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap;">
            <?php if (in_array($k['hali'], ['draft', 'ready'], true)): ?>
                <form method="post" style="display:inline;">
                    <input type="hidden" name="kitendo" value="thibitisha">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="btn btn-sm"><i class="fas fa-rotate"></i> Hesabu upya</button>
                </form>
            <?php endif; ?>

            <?php if ($k['hali'] === 'ready' && (int) $k['wapokeaji'] > 0): ?>
                <form method="post" style="display:inline;"
                      onsubmit="return confirm('Tuma SMS <?= (int) $k['wapokeaji'] ?> kwa kadirio la TSh <?= $k['bei_kadirio'] !== null ? number_format((float) $k['bei_kadirio'], 0) : '?' ?>?\n\nHii INATUMIA PESA na haiwezi kurudishwa.');">
                    <input type="hidden" name="kitendo" value="tuma">
                    <input type="hidden" name="confirm" value="1">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="btn btn-main btn-sm"><i class="fas fa-paper-plane"></i> Tuma sasa</button>
                </form>
            <?php endif; ?>

            <?php if ($k['hali'] === 'running'): ?>
                <form method="post" style="display:inline;">
                    <input type="hidden" name="kitendo" value="pause">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="btn btn-sm"><i class="fas fa-pause"></i> Simamisha</button>
                </form>
            <?php endif; ?>

            <?php if ($k['hali'] === 'paused'): ?>
                <form method="post" style="display:inline;">
                    <input type="hidden" name="kitendo" value="resume">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="btn btn-main btn-sm"><i class="fas fa-play"></i> Endelea</button>
                </form>
            <?php endif; ?>

            <?php if (!in_array($k['hali'], ['completed', 'partially_failed', 'cancelled'], true)): ?>
                <form method="post" style="display:inline;"
                      onsubmit="return confirm('Futa kampeni hii?');">
                    <input type="hidden" name="kitendo" value="cancel">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="btn btn-red btn-sm"><i class="fas fa-xmark"></i> Futa</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>

</div>

<script>
// Hesabu ya herufi/sehemu wakati mtu anaandika. Hii inaonyesha BEI
// ikiongezeka: alama moja ya emoji inapunguza 160 hadi 70, na hesabu
// ya sehemu inaruka kutoka 1 hadi 3 mbele ya macho yake.
const GSM = "@£$¥èéùìòÇ\nØø\rÅåΔΦΓΛΩΠΨΣΘΞ_"
  + " !\"#¤%&'()*+,-./0123456789:;<=>?"
  + "¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§"
  + "¿abcdefghijklmnopqrstuvwxyzäöñüà"
  + "ÆæßÉ\f^{}\\[~]|€";

function hesabu(t) {
    if (!t) return {herufi: 0, sehemu: 0, gsm: true};
    let gsm = [...t].every(c => GSM.includes(c));
    let n;
    if (gsm) {
        n = t.length + [...t].filter(c => "^{}[]~|\\€".includes(c)).length;
        return {herufi: n, sehemu: n <= 160 ? 1 : Math.ceil(n / 153), gsm: true};
    }
    n = 0; for (const c of t) n += c.codePointAt(0) > 0xFFFF ? 2 : 1;
    return {herufi: n, sehemu: n <= 70 ? 1 : Math.ceil(n / 67), gsm: false};
}

const ta = document.getElementById('ujumbe');
const out = document.getElementById('hesabu');
function sasisha() {
    const r = hesabu(ta.value);
    out.innerHTML = r.herufi + ' herufi &middot; <strong>SMS ' + r.sehemu + '</strong> kwa mpokeaji'
        + (r.gsm ? '' : ' &middot; <span style="color:var(--accent3)">herufi za pekee: mpaka ni 70, siyo 160</span>');
}
ta.addEventListener('input', sasisha); sasisha();

const lengo = document.getElementById('lengo');
function malengo() {
    document.getElementById('mkono-wrap').style.display = lengo.value === 'manual' ? 'block' : 'none';
    document.getElementById('siku-wrap').style.display =
        (lengo.value === 'ppp_expiring' || lengo.value === 'hotspot_recent') ? 'block' : 'none';
}
lengo.addEventListener('change', malengo); malengo();

document.getElementById('fungua').onclick = () => document.getElementById('fomu').style.display = 'block';
document.getElementById('funga').onclick  = () => document.getElementById('fomu').style.display = 'none';
</script>
</body>
</html>
