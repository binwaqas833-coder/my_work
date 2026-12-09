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
require_once 'layout.php';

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
    t5Head(t('sms_kampeni'), 'sms_campaigns.php', $is_admin, [
        'sub' => 'Zinahitaji ruhusa ya admin',
    ]);
    t5Empty(
        'lock',
        'Kampeni zinatumwa na admin',
        'SMS zinalipiwa kutoka pochi moja ya Tech5G, hivyo matangazo ya wingi '
      . 'yanapitia admin. Unahitaji kutuma ujumbe kwa wateja wako? Wasiliana na admin.',
        '<a class="t5-btn t5-btn-primary" href="sms_wallet.php">'
      . '<i class="fa-solid fa-chart-pie"></i> Matumizi yangu</a>'
    );
    ?>
    <div class="t5-alert t5-alert-info" style="max-width:620px;margin:var(--s-5) auto 0">
        <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
        <div>
            SMS za kiautomatiki &mdash; vocha, onyo la kuisha muda, taarifa ya kukatwa,
            na uthibitisho wa malipo &mdash; zinaendelea kama kawaida kwa wateja wako.
        </div>
    </div>
    <?php
    t5Foot();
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

// Hali -> [aina ya beji, ikoni, lebo]. Rangi + IKONI + maandishi.
$beji = [
    'draft'            => ['muted',  'pen',           'Draft'],
    'ready'            => ['info',   'circle-check',  'Tayari'],
    'running'          => ['good',   'paper-plane',   'Inatuma'],
    'paused'           => ['warn',   'pause',         'Imesimama'],
    'completed'        => ['good',   'circle-check',  'Imekamilika'],
    'partially_failed' => ['warn',   'triangle-exclamation', 'Nusu imefeli'],
    'cancelled'        => ['muted',  'xmark',         'Imefutwa'],
];

$sababu_sw = [
    'manual' => 'imesimamishwa kwa mkono',
    'insufficient_funds' => 'SALIO LA POCHI LIMEISHA',
    'sender_not_approved' => 'jina la mtumaji halijaidhinishwa',
    'rate_limited' => 'Kliqo wanatuzuia kwa muda',
];
?>
<?php
t5Head(t('sms_kampeni'), 'sms_campaigns.php', $is_admin, [
    'sub' => KLIQO_ENABLED
        ? 'Lango: Kliqo &middot; mtumaji <strong>' . h(KLIQO_SENDER) . '</strong>'
        : '<strong style="color:var(--danger-ink)">Lango la SMS halijasanidiwa</strong>',
    'vitendo' =>
        '<a class="t5-btn" href="sms_wallet.php"><i class="fa-solid fa-wallet"></i> Pochi</a>'
      . '<button class="t5-btn t5-btn-primary" data-t5-modal-open="m-mpya">'
      . '<i class="fa-solid fa-plus"></i> Kampeni mpya</button>',
]);

t5Alert($toast, $toast_ni === 'ok' ? 'good' : ($toast_ni === 'kosa' ? 'danger' : 'warn'));
?>

<?php if (!$kampeni): ?>
    <?php t5Empty('bullhorn', t('sms_hakuna_kampeni'),
        'Kampeni inakuwezesha kutuma ujumbe mmoja kwa wateja wako wote. '
      . 'Utaona wapokeaji na bei kabla ya kutuma.',
        '<button class="t5-btn t5-btn-primary" data-t5-modal-open="m-mpya">'
      . '<i class="fa-solid fa-plus"></i> Kampeni mpya</button>'); ?>
<?php endif; ?>

<?php foreach ($kampeni as $k):
    [$b_aina, $b_ikoni, $b_lebo] = $beji[$k['hali']] ?? ['muted', 'question', $k['hali']];
    $jumla_r = (int) $k['wapokeaji'];
    $done    = (int) $k['zimetumwa'] + (int) $k['zimeshindikana'];
    $pct     = $jumla_r > 0 ? (int) round($done * 100 / $jumla_r) : 0;
    $bei_txt = $k['bei_kadirio'] !== null ? number_format((float) $k['bei_kadirio'], 0) : '?';
?>
<div class="t5-card t5-mb-4">
    <div class="t5-card-head">
        <div>
            <h3><?= h($k['jina']) ?> <?= t5Badge($b_aina, $b_ikoni, $b_lebo) ?></h3>
            <div class="t5-xs t5-dim" style="margin-top:4px">
                <?= h(SMS_CAMP_MALENGO[$k['lengo']] ?? $k['lengo']) ?>
                &middot; <?= h(date('d/m/Y H:i', strtotime($k['created_at']))) ?>
            </div>
        </div>
    </div>

    <div class="t5-card-body">
        <?php if ($k['sababu_kusimama']): ?>
            <div class="t5-alert t5-alert-<?= $k['sababu_kusimama'] === 'insufficient_funds' ? 'danger' : 'warn' ?>">
                <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                <div><?= h($sababu_sw[$k['sababu_kusimama']] ?? $k['sababu_kusimama']) ?></div>
            </div>
        <?php endif; ?>

        <div class="t5-grid t5-grid-4 t5-mb-4">
            <div class="t5-stat">
                <div class="t5-stat-top"><?= te('wapokeaji') ?></div>
                <div class="t5-stat-value"><?= $jumla_r ?></div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">Sehemu</div>
                <div class="t5-stat-value"><?= (int) $k['sehemu_kadirio'] ?></div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">TSh (kadirio)</div>
                <div class="t5-stat-value"><?= h($bei_txt) ?></div>
            </div>
            <div class="t5-stat">
                <div class="t5-stat-top">Zimetumwa</div>
                <div class="t5-stat-value"><?= (int) $k['zimetumwa'] ?></div>
                <?php if ((int) $k['zimeshindikana'] > 0): ?>
                    <div class="t5-stat-meta" style="color:var(--danger-ink)">
                        <?= (int) $k['zimeshindikana'] ?> zimefeli
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="t5-mono t5-sm" style="padding:var(--s-3);background:var(--ink-50);
             border:1px solid var(--ink-100);border-radius:var(--r-md)">
            <?= nl2br(h(mb_substr($k['ujumbe'], 0, 300))) ?>
        </div>

        <?php if ((int) $k['walioachwa'] > 0):
            $ach = json_decode((string) $k['sababu_achwa'], true) ?: [];
            $maneno = ['namba_mbovu' => 'namba mbovu', 'nakala' => 'nakala'];
            $sehemu_txt = [];
            foreach ($ach as $kk => $vv) {
                if ((int) $vv > 0) { $sehemu_txt[] = (int) $vv . ' ' . ($maneno[$kk] ?? $kk); }
            }
        ?>
            <div class="t5-xs t5-dim" style="margin-top:var(--s-3)">
                <i class="fa-solid fa-filter" aria-hidden="true"></i>
                Walioachwa <?= (int) $k['walioachwa'] ?>: <?= h(implode(', ', $sehemu_txt)) ?>
            </div>
        <?php endif; ?>

        <?php if (in_array($k['hali'], ['running','paused','completed','partially_failed'], true)): ?>
            <div style="margin-top:var(--s-4)">
                <div style="height:6px;background:var(--ink-100);border-radius:var(--r-full);overflow:hidden">
                    <div style="height:100%;width:<?= $pct ?>%;background:var(--blue-600)"></div>
                </div>
                <div class="t5-xs t5-dim" style="margin-top:4px">
                    <?= $done ?> / <?= $jumla_r ?> (<?= $pct ?>%)
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="t5-card-foot">
        <div class="t5-row t5-wrap">
            <?php if (in_array($k['hali'], ['draft','ready'], true)): ?>
                <form method="post" data-t5-lock>
                    <input type="hidden" name="kitendo" value="thibitisha">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="t5-btn t5-btn-sm" type="submit">
                        <span class="t5-btn-label"><i class="fa-solid fa-rotate"></i> Hesabu upya</span>
                    </button>
                </form>
            <?php endif; ?>

            <?php if ($k['hali'] === 'ready' && $jumla_r > 0): ?>
                <button class="t5-btn t5-btn-primary t5-btn-sm"
                        data-t5-modal-open="m-tuma-<?= (int) $k['id'] ?>">
                    <i class="fa-solid fa-paper-plane"></i> <?= te('tuma_sasa') ?></button>
            <?php endif; ?>

            <?php if ($k['hali'] === 'running'): ?>
                <form method="post" data-t5-lock>
                    <input type="hidden" name="kitendo" value="pause">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="t5-btn t5-btn-sm" type="submit">
                        <span class="t5-btn-label"><i class="fa-solid fa-pause"></i> <?= te('simamisha') ?></span>
                    </button>
                </form>
            <?php endif; ?>

            <?php if ($k['hali'] === 'paused'): ?>
                <form method="post" data-t5-lock>
                    <input type="hidden" name="kitendo" value="resume">
                    <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
                    <button class="t5-btn t5-btn-primary t5-btn-sm" type="submit">
                        <span class="t5-btn-label"><i class="fa-solid fa-play"></i> <?= te('endelea') ?></span>
                    </button>
                </form>
            <?php endif; ?>

            <div class="t5-spacer"></div>

            <?php if (!in_array($k['hali'], ['completed','partially_failed','cancelled'], true)): ?>
                <button class="t5-btn t5-btn-danger t5-btn-sm"
                        data-t5-modal-open="m-futa-<?= (int) $k['id'] ?>">
                    <i class="fa-solid fa-xmark"></i> Futa
                </button>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?php
// ══ MODALS ════════════════════════════════════════════════════════════
// Uthibitisho wa KUTUMA ni modal, siyo confirm() ya browser, kwa sababu
// moja ya kiusalama: JS ikishindikana, confirm() HUTUMA bila kuuliza
// (fail-open), lakini modal HAIFUNGUKI kabisa (fail-closed). Kwa kitendo
// kinachotumia pesa, fail-closed ndiyo sahihi.
ob_start();
?>
<!-- Kampeni mpya -->
<div class="t5-modal" id="m-mpya" hidden role="dialog" aria-modal="true" aria-labelledby="m-mpya-t">
  <div class="t5-modal-box" style="max-width:560px">
    <form method="post" data-t5-lock>
      <input type="hidden" name="kitendo" value="tengeneza">
      <div class="t5-modal-head">
        <h3 id="m-mpya-t"><?= te('sms_kampeni_mpya') ?></h3>
        <button class="t5-btn t5-btn-ghost t5-btn-sm" type="button" data-t5-modal-close aria-label="Funga">
          <i class="fa-solid fa-xmark"></i>
        </button>
      </div>
      <div class="t5-modal-body">
        <div class="t5-field">
          <label class="t5-label" for="c-jina">Jina <span class="t5-req">*</span></label>
          <input class="t5-input" id="c-jina" name="jina" required maxlength="150"
                 placeholder="Mfano: Ofa ya Desemba" autofocus>
          <div class="t5-hint">La kwako pekee &mdash; wateja hawaloni.</div>
        </div>

        <div class="t5-field">
          <label class="t5-label" for="c-lengo"><?= te('sms_nani_apate') ?><span class="t5-req">*</span></label>
          <select class="t5-select" id="c-lengo" name="lengo">
            <?php foreach (SMS_CAMP_MALENGO as $lk => $lv): ?>
              <option value="<?= h($lk) ?>"><?= h($lv) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="t5-field" id="c-siku-wrap" hidden>
          <label class="t5-label" for="c-siku">Siku</label>
          <input class="t5-input" id="c-siku" name="lengo_siku" type="number" value="30" min="1" max="365">
        </div>

        <div class="t5-field" id="c-mkono-wrap" hidden>
          <label class="t5-label" for="c-mkono">Namba (koma au mstari mpya)</label>
          <textarea class="t5-textarea" id="c-mkono" name="namba_mkono"
                    placeholder="0712345678, 0765432100"></textarea>
        </div>

        <div class="t5-field t5-mb-0">
          <label class="t5-label" for="c-ujumbe">
            Ujumbe <span class="t5-req">*</span>
            <span class="t5-xs t5-dim">&mdash; unaweza kutumia <code>{{jina}}</code></span>
          </label>
          <textarea class="t5-textarea" id="c-ujumbe" name="ujumbe" required maxlength="900"
                    placeholder="Habari {{jina}}, Tech5G ina ofa..."></textarea>
          <div class="t5-hint" id="c-hesabu"></div>
        </div>
      </div>
      <div class="t5-modal-foot">
        <button class="t5-btn" type="button" data-t5-modal-close><?= te('ghairi') ?></button>
        <button class="t5-btn t5-btn-primary" type="submit">
          <span class="t5-btn-label"><i class="fa-solid fa-calculator"></i> Tengeneza na uone bei</span>
        </button>
      </div>
      <div class="t5-card-foot t5-xs t5-dim" style="border-radius:0 0 var(--r-xl) var(--r-xl)">
        Hakuna SMS inayotumwa hapa. Utaona wapokeaji na bei kwanza.
      </div>
    </form>
  </div>
</div>

<?php foreach ($kampeni as $k):
    $bei_txt = $k['bei_kadirio'] !== null ? number_format((float) $k['bei_kadirio'], 0) : '?';
?>
  <?php if ($k['hali'] === 'ready' && (int) $k['wapokeaji'] > 0): ?>
  <!-- Uthibitisho wa KUTUMA: hatua inayotumia pesa -->
  <div class="t5-modal" id="m-tuma-<?= (int) $k['id'] ?>" hidden role="dialog"
       aria-modal="true" aria-labelledby="m-tuma-t-<?= (int) $k['id'] ?>">
    <div class="t5-modal-box" style="max-width:440px">
      <div class="t5-modal-body">
        <div class="t5-row" style="align-items:flex-start;gap:var(--s-4)">
          <div class="t5-confirm-icon"><i class="fa-solid fa-paper-plane"></i></div>
          <div>
            <h3 id="m-tuma-t-<?= (int) $k['id'] ?>" class="t5-mb-3">
              Tuma SMS <?= (int) $k['wapokeaji'] ?>?
            </h3>
            <p class="t5-sm t5-mb-0">
              Kadirio la gharama ni <strong>TSh <?= h($bei_txt) ?></strong>.
              Hii <strong>inatumia pesa</strong> na haiwezi kurudishwa.
            </p>
          </div>
        </div>
      </div>
      <div class="t5-modal-foot">
        <button class="t5-btn" type="button" data-t5-modal-close><?= te('ghairi') ?></button>
        <form method="post" data-t5-lock style="display:inline">
          <input type="hidden" name="kitendo" value="tuma">
          <input type="hidden" name="confirm" value="1">
          <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
          <button class="t5-btn t5-btn-primary" type="submit">
            <span class="t5-btn-label"><?= te('tuma_sasa') ?></span>
          </button>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!in_array($k['hali'], ['completed','partially_failed','cancelled'], true)): ?>
  <div class="t5-modal" id="m-futa-<?= (int) $k['id'] ?>" hidden role="dialog"
       aria-modal="true" aria-labelledby="m-futa-t-<?= (int) $k['id'] ?>">
    <div class="t5-modal-box" style="max-width:400px">
      <div class="t5-modal-body">
        <div class="t5-row" style="align-items:flex-start;gap:var(--s-4)">
          <div class="t5-confirm-icon"><i class="fa-solid fa-triangle-exclamation"></i></div>
          <div>
            <h3 id="m-futa-t-<?= (int) $k['id'] ?>" class="t5-mb-3">Futa kampeni hii?</h3>
            <p class="t5-sm t5-mb-0">
              <?= h($k['jina']) ?> itafutwa. Wapokeaji waliobaki hawatatumiwa.
            </p>
          </div>
        </div>
      </div>
      <div class="t5-modal-foot">
        <button class="t5-btn" type="button" data-t5-modal-close><?= te('ghairi') ?></button>
        <form method="post" data-t5-lock style="display:inline">
          <input type="hidden" name="kitendo" value="cancel">
          <input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
          <button class="t5-btn t5-btn-danger" type="submit">
            <span class="t5-btn-label">Futa</span>
          </button>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>
<?php endforeach; ?>

<script>
/* Hesabu ya herufi/sehemu wakati mtu anaandika. Inaonyesha BEI
   ikipanda: alama moja isiyo ya GSM-7 inapunguza 160 hadi 70, na
   sehemu inaruka kutoka 1 hadi 3 mbele ya macho yake. */
(function () {
    var GSM = "@£$¥èéùìòÇ\nØø\rÅåΔΦΓΛΩΠΨΣΘΞ_"
        + " !\"#¤%&'()*+,-./0123456789:;<=>?"
        + "¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§"
        + "¿abcdefghijklmnopqrstuvwxyzäöñüà"
        + "ÆæßÉ\f^{}\\[~]|€";

    function hesabu(t) {
        if (!t) return { herufi: 0, sehemu: 0, gsm: true };
        var gsm = Array.from(t).every(function (c) { return GSM.indexOf(c) !== -1; });
        var n;
        if (gsm) {
            n = t.length + Array.from(t).filter(function (c) {
                return "^{}[]~|\\€".indexOf(c) !== -1;
            }).length;
            return { herufi: n, sehemu: n <= 160 ? 1 : Math.ceil(n / 153), gsm: true };
        }
        n = 0;
        for (var i = 0; i < t.length; i++) {
            n += t.codePointAt(i) > 0xFFFF ? 2 : 1;
            if (t.codePointAt(i) > 0xFFFF) i++;
        }
        return { herufi: n, sehemu: n <= 70 ? 1 : Math.ceil(n / 67), gsm: false };
    }

    var ta = document.getElementById('c-ujumbe');
    var out = document.getElementById('c-hesabu');
    if (ta && out) {
        var sasisha = function () {
            var r = hesabu(ta.value);
            out.innerHTML = r.herufi + ' herufi &middot; <strong>SMS ' + r.sehemu
                + '</strong> kwa mpokeaji'
                + (r.gsm ? '' : ' &middot; <span style="color:var(--warn-ink)">herufi za pekee: mpaka ni 70, siyo 160</span>');
        };
        ta.addEventListener('input', sasisha);
        sasisha();
    }

    var lengo = document.getElementById('c-lengo');
    if (lengo) {
        var malengo = function () {
            document.getElementById('c-mkono-wrap').hidden = (lengo.value !== 'manual');
            document.getElementById('c-siku-wrap').hidden =
                !(lengo.value === 'ppp_expiring' || lengo.value === 'hotspot_recent');
        };
        lengo.addEventListener('change', malengo);
        malengo();
    }
})();
</script>
<?php
t5Foot(ob_get_clean());
?>
