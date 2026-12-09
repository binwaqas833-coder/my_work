<?php
/**
 * sms_wallet.php
 * -------------------------------------------------------------
 * Pochi ya SMS na matumizi.
 *
 * ── UKWELI MMOJA MUHIMU KUHUSU UKURASA HUU ──
 *
 * Key yetu ya Kliqo HAINA scope ya `wallet.view` wala `usage.view`.
 * GET /v1/wallet na GET /v1/usage zinarudisha 403. Imejaribiwa
 * 2026-12-09.
 *
 * Hivyo ukurasa huu HAUWEZI kuonyesha salio halisi la pochi - na
 * UNASEMA HIVYO, badala ya kuonyesha TSh 0 ambayo ingekuwa uongo
 * hatari: mtu angeona "0" na kuamini salio limeisha, au angeona
 * nambari nyingine na kuamini ipo.
 *
 * Kinachoonyeshwa ni LEDGER YETU: kila SMS tuliyotuma, sehemu zake,
 * na `price_tzs` KAMA KLIQO WALIVYOTUAMBIA kwenye jibu la kila
 * kutuma. Hiyo ni gharama halisi waliyotaja, siyo kadirio letu.
 *
 * Mara scope ya wallet.view ikiongezwa kwenye console ya Kliqo,
 * ukurasa huu utaonyesha salio yenyewe BILA kubadilisha code -
 * kliqoWallet() ipo tayari na jibu lake linashughulikiwa.
 * -------------------------------------------------------------
 */
session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'sms_helper.php';
require_once 'layout.php';

$user_id  = (int) $_SESSION['user_id'];
$is_admin = (($_SESSION['role'] ?? '') === 'admin');

// Reseller anaona ZAKE pekee; admin anaona zote.
$uid_filter = $is_admin ? null : $user_id;
$siku       = max(1, min(365, (int) ($_GET['siku'] ?? 30)));

// ── Salio la pochi: ADMIN PEKEE ──
//
// MUHIMU, na ni rahisi kukosea: Kliqo wana pochi MOJA kwa biashara
// yote ya Tech5G. HAKUNA pochi kwa kila reseller. Hivyo "salio" hapa
// ni salio LA KAMPUNI, siyo la mtumiaji aliyeingia.
//
// Kumwonyesha reseller namba hiyo kungemfichua hali ya kifedha ya
// kampuni kwa mtu asiyepaswa kuiona - na mbaya zaidi, angeiamini ni
// yake. Reseller anapaswa kuona MATUMIZI YAKE (ledger yetu, ambayo
// imefungwa kwa user_id), siyo salio la kampuni.
//
// Hapo awali block hii ilionyeshwa kwa KILA mtu aliyeingia. Haikuwa
// na madhara wakati API ilirudisha 403, lakini siku scope ya
// wallet.view ikiongezwa, ingekuwa uvujaji wa taarifa za kifedha.
$wallet = ['ipo' => false, 'sababu' => '', 'data' => null];
if (!$is_admin) {
    $wallet['sababu'] = 'si_admin';
} elseif (KLIQO_ENABLED) {
    $r = kliqoWallet();
    if ($r['ok']) {
        $wallet = ['ipo' => true, 'sababu' => '', 'data' => $r['data']];
    } elseif ($r['http'] === 403) {
        $wallet['sababu'] = 'scope';
    } else {
        $wallet['sababu'] = 'kosa:' . $r['http'] . ' ' . $r['error'];
    }
} else {
    $wallet['sababu'] = 'haijasanidiwa';
}

$ledger = smsLedger($conn, $uid_filter, $siku);
$aina   = smsLedgerKwaAina($conn, $uid_filter, $siku);
$karibu = smsZaKaribuni($conn, $uid_filter, 50);

$aina_sw = [
    'voucher_issued'     => 'Vocha imetolewa',
    'voucher_warning'    => 'Onyo la vocha',
    'voucher_expired'    => 'Vocha imeisha',
    'reseller_welcome'   => 'Karibu reseller',
    'subscription_active'=> 'Usajili umeanza',
    'cashout_paid'       => 'Cash-out imelipwa',
    'router_alert'       => 'Arifa ya router',
    'ppp_expiry_warning' => 'Onyo la kuisha muda',
    'ppp_expired'        => 'Taarifa ya kukatwa',
    'ppp_payment'        => 'Uthibitisho wa malipo',
    'campaign'           => 'Kampeni',
    'test'               => 'Jaribio',
    'other'              => 'Nyingine',
];
$hali_sw = [
    'pending' => 'inasubiri', 'sent' => 'imetumwa', 'delivered' => 'imefika',
    'failed' => 'imefeli', 'skipped' => 'imerukwa',
];
// Hali -> [aina ya beji, ikoni]. Rangi + IKONI + maandishi, daima.
$hali_beji = [
    'pending'   => ['warn',   'clock'],
    'sent'      => ['info',   'paper-plane'],
    'delivered' => ['good',   'circle-check'],
    'failed'    => ['danger', 'circle-xmark'],
    'skipped'   => ['muted',  'minus'],
];
?>
<?php
t5Head('Pochi ya SMS', 'sms_wallet.php', $is_admin, [
    'sub' => ($is_admin ? 'Mfumo wote' : 'Zako pekee')
           . ' &middot; siku ' . (int) $siku . ' zilizopita',
    'vitendo' => $is_admin
        ? '<a class="t5-btn" href="sms_campaigns.php"><i class="fa-solid fa-bullhorn"></i> Kampeni</a>'
        : '',
]);
?>

<?php if ($is_admin): ?>
<!-- ══ SALIO: ADMIN PEKEE ═══════════════════════════════════════════
     Kliqo wana pochi MOJA ya biashara yote. Kumwonyesha reseller
     namba hiyo kungemfichua hali ya kifedha ya kampuni, na angeiamini
     ni yake. -->
<div class="t5-card t5-mb-5">
    <div class="t5-card-head">
        <h3><i class="fa-solid fa-coins" aria-hidden="true"></i> Salio la pochi ya Kliqo</h3>
        <span class="t5-xs t5-dim">la kampuni yote</span>
    </div>
    <div class="t5-card-body">
        <?php if ($wallet['ipo']):
            $d   = $wallet['data'];
            $bal = $d['balance_tzs'] ?? $d['balance'] ?? null; ?>
            <div class="t5-stat-value">
                <?= $bal !== null ? h(number_format((float) $bal, 0)) : '?' ?>
                <span class="t5-sm t5-dim" style="font-weight:400">TSh</span>
            </div>

        <?php elseif ($wallet['sababu'] === 'scope'): ?>
            <div class="t5-alert t5-alert-warn t5-mb-0">
                <i class="fa-solid fa-lock" aria-hidden="true"></i>
                <div>
                    <strong>Salio haliwezi kuonyeshwa &mdash; key haina ruhusa</strong>
                    Kliqo wamerudisha <code>403 FORBIDDEN</code>: key hii haina scope ya
                    <code>wallet.view</code>. Hiyo ndiyo sababu bei ya kampeni ni
                    <em>kadirio</em>, na salio lililoisha linajulikana tu wakati wa
                    kutuma (<code>402</code>).
                    <div class="t5-sm" style="margin-top:var(--s-2)">
                        <strong>Kurekebisha:</strong> kwenye console ya Kliqo, ongeza scope
                        <code>wallet.view</code> kwenye key <code>TECH5G WIFI</code>.
                        Ukurasa huu utaonyesha salio mara moja &mdash; hakuna code
                        inayohitaji kubadilishwa.
                    </div>
                </div>
            </div>

        <?php elseif ($wallet['sababu'] === 'haijasanidiwa'): ?>
            <div class="t5-alert t5-alert-danger t5-mb-0">
                <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                <div>Lango la SMS halijasanidiwa (<code>KLIQO_API_KEY</code> haipo).</div>
            </div>
        <?php else: ?>
            <div class="t5-alert t5-alert-danger t5-mb-0">
                <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                <div>Kliqo hawajajibu: <?= h($wallet['sababu']) ?></div>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- ══ MATUMIZI ═════════════════════════════════════════════════════ -->
<div class="t5-grid t5-grid-4 t5-mb-4">
    <div class="t5-stat">
        <div class="t5-stat-top">
            <span class="t5-stat-icon"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i></span>
            SMS zilizotumwa
        </div>
        <div class="t5-stat-value"><?= (int) $ledger['jumla'] ?></div>
    </div>
    <div class="t5-stat">
        <div class="t5-stat-top">
            <span class="t5-stat-icon"><i class="fa-solid fa-layer-group" aria-hidden="true"></i></span>
            Sehemu (= bili)
        </div>
        <div class="t5-stat-value"><?= (int) $ledger['sehemu'] ?></div>
        <div class="t5-stat-meta">herufi 160 = sehemu 1</div>
    </div>
    <div class="t5-stat">
        <div class="t5-stat-top">
            <span class="t5-stat-icon"><i class="fa-solid fa-coins" aria-hidden="true"></i></span>
            Gharama (TSh)
        </div>
        <div class="t5-stat-value"><?= h(number_format($ledger['gharama'], 2)) ?></div>
        <div class="t5-stat-meta">kutoka Kliqo, siyo kadirio letu</div>
    </div>
    <div class="t5-stat">
        <div class="t5-stat-top">
            <span class="t5-stat-icon"><i class="fa-solid fa-circle-check" aria-hidden="true"></i></span>
            Zimefika
        </div>
        <div class="t5-stat-value"><?= (int) ($ledger['kwa_hali']['delivered']['hesabu'] ?? 0) ?></div>
        <?php if (isset($ledger['kwa_hali']['failed'])): ?>
        <div class="t5-stat-meta" style="color:var(--danger-ink)">
            <?= (int) $ledger['kwa_hali']['failed']['hesabu'] ?> zimefeli
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($ledger['jumla'] > 0 && $ledger['gharama'] == 0): ?>
<div class="t5-alert t5-alert-info">
    <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
    <div>
        <strong>Gharama zote zinarudi TSh 0</strong>
        Hiyo inaweza kuwa kifurushi cha bure au bei inayopangwa baadaye.
        Thibitisha kwenye console ya Kliqo.
    </div>
</div>
<?php endif; ?>

<div class="t5-row t5-wrap t5-mb-5">
    <span class="t5-sm t5-dim">Kipindi:</span>
    <?php foreach ([7, 30, 90, 365] as $s): ?>
        <a class="t5-btn t5-btn-sm <?= $s === $siku ? 't5-btn-primary' : '' ?>"
           href="?siku=<?= (int) $s ?>">siku <?= (int) $s ?></a>
    <?php endforeach; ?>
</div>

<!-- ══ KWA AINA ═════════════════════════════════════════════════════ -->
<?php if ($aina): ?>
<div class="t5-card t5-mb-5">
    <div class="t5-card-head">
        <h3><i class="fa-solid fa-chart-pie" aria-hidden="true"></i> Nini kinatumia pesa</h3>
    </div>
    <div class="t5-table-scroll">
        <table class="t5-table t5-table-stack">
            <thead>
                <tr>
                    <th>Aina</th>
                    <th class="t5-num">SMS</th>
                    <th class="t5-num">Sehemu</th>
                    <th class="t5-num">TSh</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($aina as $a): ?>
                <tr>
                    <td data-label="Aina"><?= h($aina_sw[$a['aina']] ?? $a['aina']) ?></td>
                    <td data-label="SMS" class="t5-num"><?= (int) $a['hesabu'] ?></td>
                    <td data-label="Sehemu" class="t5-num"><?= (int) $a['sehemu'] ?></td>
                    <td data-label="TSh" class="t5-num"><?= h(number_format((float) $a['gharama'], 2)) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- ══ ZA KARIBUNI ══════════════════════════════════════════════════ -->
<div class="t5-card">
    <div class="t5-card-head">
        <h3><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> SMS za karibuni</h3>
        <span class="t5-xs t5-dim">50 za mwisho</span>
    </div>

    <?php if (!$karibu): ?>
        <div class="t5-card-body">
            <div class="t5-empty">
                <div class="t5-empty-icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></div>
                <h3>Hakuna SMS bado</h3>
                <p>SMS za kiautomatiki huanza pale mteja anaponunua vocha au muda wake
                   unakaribia kuisha.</p>
            </div>
        </div>
    <?php else: ?>
    <div class="t5-table-scroll">
        <table class="t5-table t5-table-stack">
            <thead>
                <tr>
                    <th>Namba</th><th>Hali</th><th>Aina</th>
                    <th>Ujumbe</th><th class="t5-num">TSh</th><th>Lini</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($karibu as $m):
                [$beji_aina, $beji_ikoni] = $hali_beji[$m['hali']] ?? ['muted', 'question'];
            ?>
                <tr>
                    <td data-label="Namba" class="t5-mono"><?= h($m['phone']) ?></td>
                    <td data-label="Hali">
                        <?= t5Badge($beji_aina, $beji_ikoni, $hali_sw[$m['hali']] ?? $m['hali']) ?>
                        <?php if ($m['hali'] === 'sent' && $m['outcome'] === 'no_report'): ?>
                            <span class="t5-xs t5-dim">hakuna ripoti</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Aina" class="t5-sm t5-dim"><?= h($aina_sw[$m['aina']] ?? $m['aina']) ?></td>
                    <td data-label="Ujumbe" class="t5-sm t5-dim"><?= h(mb_substr((string) $m['ujumbe'], 0, 55)) ?></td>
                    <td data-label="TSh" class="t5-num">
                        <?= $m['price_tzs'] !== null ? h(number_format((float) $m['price_tzs'], 2)) : '&ndash;' ?>
                    </td>
                    <td data-label="Lini" class="t5-sm t5-dim t5-nowrap">
                        <?= h(date('d/m H:i', strtotime($m['created_at']))) ?>
                    </td>
                </tr>
                <?php if ($m['kosa']): ?>
                <tr>
                    <td colspan="6" class="t5-xs" style="color:var(--danger-ink);padding-top:0">
                        <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
                        <?= h($m['kosa']) ?>
                    </td>
                </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php t5Foot(); ?>
