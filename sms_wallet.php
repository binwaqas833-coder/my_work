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
require_once 'ppp_ui.php';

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
$hali_pill = [
    'pending' => 'p-sync', 'sent' => 'p-susp', 'delivered' => 'p-active',
    'failed' => 'p-exp', 'skipped' => 'p-dis',
];
?>
<?php pppHead('Pochi ya SMS'); ?>
<body>
<div class="wrap">

    <div class="card head">
        <div>
            <h1><i class="fas fa-wallet"></i>Pochi ya SMS &amp; matumizi</h1>
            <div class="sub">
                <?= $is_admin ? 'Mfumo wote' : 'Zako pekee' ?>
                &middot; siku <?= (int) $siku ?> zilizopita
            </div>
        </div>
        <div style="display:flex;gap:8px;">
            <a href="user_dashboard.php" class="btn"><i class="fas fa-arrow-left"></i> Dashboard</a>
            <a href="sms_campaigns.php" class="btn"><i class="fas fa-bullhorn"></i> Kampeni</a>
        </div>
    </div>

    <!-- SALIO: ADMIN PEKEE (pochi ni ya KAMPUNI, siyo ya reseller) -->
    <?php if ($is_admin): ?>
    <div class="card" style="margin-bottom:16px;">
        <h2 style="font-size:1.05rem;margin-bottom:10px;">
            <i class="fas fa-coins"></i> Salio la pochi ya Kliqo
            <span class="hint" style="font-weight:400;">&mdash; la kampuni yote</span>
        </h2>

        <?php if ($wallet['ipo']):
            $d = $wallet['data'];
            $bal = $d['balance_tzs'] ?? $d['balance'] ?? null; ?>
            <div class="stats">
                <div class="stat">
                    <strong><?= $bal !== null ? number_format((float) $bal, 0) : '?' ?></strong>
                    <span>TSh salio</span>
                </div>
            </div>
            <div class="mono hint" style="margin-top:10px;">
                <?= h(json_encode($d, JSON_UNESCAPED_SLASHES)) ?>
            </div>

        <?php elseif ($wallet['sababu'] === 'scope'): ?>
            <!-- Hii siyo hitilafu ya mfumo. Ni ukweli unaopaswa
                 kuonekana, kwa sababu mtu anayepanga kampeni ya
                 wateja 970 anahitaji kujua kwamba HATUJUI salio. -->
            <div class="toast t-tahadhari" style="margin:0;">
                <i class="fas fa-lock"></i>
                <div>
                    <strong>Salio haliwezi kuonyeshwa &mdash; key yetu haina ruhusa.</strong>
                    <div class="hint" style="margin-top:6px;">
                        Kliqo wamerudisha <code>403 FORBIDDEN</code>: key hii haina scope ya
                        <code>wallet.view</code>. Hiyo ndiyo sababu bei ya kampeni ni
                        <em>kadirio</em> na siyo hakika, na ndiyo sababu salio lililoisha
                        linajulikana tu wakati wa kutuma (<code>402</code>).
                    </div>
                    <div class="hint" style="margin-top:6px;">
                        <strong>Kurekebisha:</strong> kwenye console ya Kliqo, ongeza scope
                        <code>wallet.view</code> (na <code>usage.view</code>) kwenye key
                        <code>TECH5G WIFI</code>. Ukurasa huu utaonyesha salio mara moja
                        &mdash; hakuna code inayohitaji kubadilishwa.
                    </div>
                </div>
            </div>

        <?php elseif ($wallet['sababu'] === 'haijasanidiwa'): ?>
            <div class="toast t-kosa" style="margin:0;">
                <i class="fas fa-circle-exclamation"></i>
                <div>Lango la SMS halijasanidiwa (<code>KLIQO_API_KEY</code> haipo).</div>
            </div>
        <?php else: ?>
            <div class="toast t-kosa" style="margin:0;">
                <i class="fas fa-circle-exclamation"></i>
                <div>Kliqo hawajajibu: <?= h($wallet['sababu']) ?></div>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- MATUMIZI YETU -->
    <div class="card" style="margin-bottom:16px;">
        <h2 style="font-size:1.05rem;margin-bottom:4px;">
            <i class="fas fa-receipt"></i> Matumizi (rekodi zetu)
        </h2>
        <div class="hint" style="margin-bottom:12px;">
            Gharama inatoka <code>price_tzs</code> waliyotuambia Kliqo kwenye kila
            kutuma &mdash; siyo kadirio letu.
            <?php if ($ledger['jumla'] > 0 && $ledger['gharama'] == 0): ?>
                <br><strong>Zote zinarudi TSh 0.</strong> Hiyo inaweza kuwa kifurushi
                cha bure au bei inayopangwa baadaye &mdash; thibitisha kwenye console yao.
            <?php endif; ?>
        </div>

        <div class="stats">
            <div class="stat"><strong><?= (int) $ledger['jumla'] ?></strong><span>SMS zilizotumwa</span></div>
            <div class="stat"><strong><?= (int) $ledger['sehemu'] ?></strong><span>sehemu (= bili)</span></div>
            <div class="stat"><strong><?= number_format($ledger['gharama'], 2) ?></strong><span>TSh gharama</span></div>
            <?php foreach (['delivered', 'sent', 'failed', 'pending'] as $hh):
                if (!isset($ledger['kwa_hali'][$hh])) continue; ?>
                <div class="stat">
                    <strong><?= (int) $ledger['kwa_hali'][$hh]['hesabu'] ?></strong>
                    <span><?= h($hali_sw[$hh]) ?></span>
                </div>
            <?php endforeach; ?>
        </div>

        <div style="margin-top:12px;display:flex;gap:6px;flex-wrap:wrap;">
            <?php foreach ([7, 30, 90, 365] as $s): ?>
                <a href="?siku=<?= $s ?>" class="btn btn-sm <?= $s === $siku ? 'btn-main' : '' ?>">
                    siku <?= $s ?>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- KWA AINA -->
    <?php if ($aina): ?>
    <div class="card" style="margin-bottom:16px;">
        <h2 style="font-size:1.05rem;margin-bottom:10px;">
            <i class="fas fa-chart-pie"></i> Nini kinatumia pesa
        </h2>
        <div class="scroll">
        <table style="width:100%;border-collapse:collapse;">
            <tr class="hint" style="text-align:left;">
                <th style="padding:6px 8px;">Aina</th>
                <th style="padding:6px 8px;">SMS</th>
                <th style="padding:6px 8px;">Sehemu</th>
                <th style="padding:6px 8px;">TSh</th>
            </tr>
            <?php foreach ($aina as $a): ?>
            <tr style="border-top:1px solid var(--border2);">
                <td style="padding:8px;"><?= h($aina_sw[$a['aina']] ?? $a['aina']) ?></td>
                <td style="padding:8px;"><?= (int) $a['hesabu'] ?></td>
                <td style="padding:8px;"><?= (int) $a['sehemu'] ?></td>
                <td style="padding:8px;"><?= number_format((float) $a['gharama'], 2) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- ZA KARIBUNI -->
    <div class="card">
        <h2 style="font-size:1.05rem;margin-bottom:10px;">
            <i class="fas fa-clock-rotate-left"></i> SMS za karibuni
        </h2>
        <?php if (!$karibu): ?>
            <div class="hint">Hakuna SMS bado.</div>
        <?php else: ?>
        <div class="scroll">
        <table style="width:100%;border-collapse:collapse;font-size:0.9rem;">
            <tr class="hint" style="text-align:left;">
                <th style="padding:6px 8px;">Namba</th>
                <th style="padding:6px 8px;">Hali</th>
                <th style="padding:6px 8px;" class="hide-sm">Aina</th>
                <th style="padding:6px 8px;" class="hide-sm">Ujumbe</th>
                <th style="padding:6px 8px;">TSh</th>
                <th style="padding:6px 8px;" class="hide-sm">Lini</th>
            </tr>
            <?php foreach ($karibu as $m): ?>
            <tr style="border-top:1px solid var(--border2);">
                <td style="padding:8px;" class="mono"><?= h($m['phone']) ?></td>
                <td style="padding:8px;">
                    <span class="pill <?= h($hali_pill[$m['hali']] ?? 'p-dis') ?>">
                        <?= h($hali_sw[$m['hali']] ?? $m['hali']) ?>
                    </span>
                    <?php if ($m['hali'] === 'sent' && $m['outcome'] === 'no_report'): ?>
                        <span class="hint">hakuna ripoti</span>
                    <?php endif; ?>
                </td>
                <td style="padding:8px;" class="hide-sm hint"><?= h($aina_sw[$m['aina']] ?? $m['aina']) ?></td>
                <td style="padding:8px;" class="hide-sm hint"><?= h(mb_substr((string) $m['ujumbe'], 0, 55)) ?></td>
                <td style="padding:8px;"><?= $m['price_tzs'] !== null ? number_format((float) $m['price_tzs'], 2) : '-' ?></td>
                <td style="padding:8px;" class="hide-sm hint"><?= h(date('d/m H:i', strtotime($m['created_at']))) ?></td>
            </tr>
            <?php if ($m['kosa']): ?>
            <tr><td colspan="6" style="padding:0 8px 8px 8px;" class="hint">
                <i class="fas fa-circle-exclamation"></i> <?= h($m['kosa']) ?>
            </td></tr>
            <?php endif; ?>
            <?php endforeach; ?>
        </table>
        </div>
        <?php endif; ?>
    </div>

</div>
</body>
</html>
