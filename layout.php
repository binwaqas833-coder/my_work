<?php
/**
 * layout.php
 * -------------------------------------------------------------
 * Mpangilio WA PAMOJA wa kurasa zote za reseller.
 *
 * Inachukua nafasi ya pppHead() (ppp_ui.php) na ya <style> 23
 * zilizokuwa ndani ya PHP. Tokens za rangi, vipengele na responsive
 * zote zimo assets/tech5g.css - sehemu MOJA.
 *
 * ── JINSI YA KUITUMIA ──
 *
 *   require_once 'layout.php';
 *   t5Head('Wateja wa PPPoE', 'ppp_customers.php', $is_admin);
 *       ... maudhui ya ukurasa ...
 *   t5Foot();
 *
 * t5Head() inaandika kila kitu kuanzia <!DOCTYPE> hadi kufungua
 * <main class="t5-page">. t5Foot() inafunga na kupakia JS.
 *
 * ── NAV: VIUNGO VINAVYOFANYA KAZI PEKEE ──
 *
 * Kila kiungo hapa kinaelekea ukurasa ULIOPO na data HALISI nyuma
 * yake. Vitu vilivyo kwenye brief lakini HAVIPO (IP pools -
 * jedwali liliondolewa pamoja na PtP; active sessions - hakuna
 * jedwali; reports; users & permissions) HAVIMO. Kiungo kisichofanya
 * kazi ni mbaya kuliko kutokuwa na kiungo: mtumiaji anabofya, kitu
 * hakitokei, na anaacha kuamini menyu yote.
 *
 * ── ZINGATIA ──
 *
 * HAIBADILISHI auth. Kila ukurasa unaendelea kuita auth_check.php
 * wenyewe KABLA ya kuita t5Head(). Mpangilio ni wa KUONYESHA pekee;
 * si lango la usalama.
 * -------------------------------------------------------------
 */

require_once __DIR__ . '/lang.php';
// Menyu inahitaji kujua plan ya mtumiaji ili kuficha PPPoE kwa
// wasiolipia Tech-Max. Faili hii ina function pekee (hakuna output,
// hakuna $conn inayohitajika wakati wa ku-include).
require_once __DIR__ . '/subscription_helper.php';

if (!function_exists('h')) {
    function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
}

/**
 * Menyu. [kundi => [[url, ikoni, lebo, admin_pekee, uwezo?], ...]]
 *
 * uwezo (hiari) = kipengele kinachohitaji plan fulani. 'pppoe'
 * kinaonekana kwa Tech-Max pekee. Kuficha hapa ni UREMBO; lango halisi
 * liko ndani ya kila ukurasa (hakikishaPppoe()), kwa sababu kiungo
 * kilichofichwa bado kinafikika kwa kuandika URL.
 *
 * admin_pekee = true inamaanisha reseller HAIONI kabisa. Kwa kampeni
 * za SMS hiyo siyo mapambo: pochi ya Kliqo ni MOJA ya Tech5G, hivyo
 * kampeni ya reseller ingetumia pesa za Tech5G (ona
 * smsCampRuhusaKutuma()).
 */
/**
 * Uwezo wa mtumiaji wa sasa, kwa ajili ya kuchuja menyu.
 *
 * Inahesabiwa MARA MOJA kwa request. Admin ana kila kitu. Reseller
 * anapata 'pppoe' endapo plan yake ina has_pppoe=1.
 *
 * Ikikosa $conn (ukurasa usiopakia login_signup.php) inarudisha
 * uwezo mtupu - kipengele kinafichwa badala ya kuvuja.
 */
function t5Uwezo(): array
{
    static $uwezo = null;
    if ($uwezo !== null) return $uwezo;

    $is_admin = (($_SESSION['role'] ?? '') === 'admin');
    if ($is_admin) return $uwezo = ['pppoe' => true];

    $conn = $GLOBALS['conn'] ?? null;
    $uid  = (int) ($_SESSION['user_id'] ?? 0);

    $ppp = false;
    if ($uid > 0 && $conn instanceof mysqli && function_exists('pppoeInaruhusiwa')) {
        try {
            $ppp = pppoeInaruhusiwa($conn, $uid, false);
        } catch (Throwable $e) {
            $ppp = false;   // menyu kamwe isizime ukurasa
        }
    }
    return $uwezo = ['pppoe' => $ppp];
}

function t5Menu(): array
{
    return [
        'nav_muhtasari' => [
            ['user_dashboard.php', 'gauge-high', 'nav_dashibodi', false],
        ],
        'nav_mtandao' => [
            ['my_mikrotiks.php',  'server',           'nav_routers',      false],
            ['ppp_customers.php', 'users-rectangle',  'nav_ppp_wateja',   false, 'pppoe'],
            ['ppp_profiles.php',  'sliders',          'nav_ppp_profiles', false, 'pppoe'],
        ],
        'nav_hotspot' => [
            // SIYO generate_vouchers.php: hiyo ni endpoint ya AJAX
            // inayorudisha JSON, siyo ukurasa. Kiungo chake kilikuwa
            // kinamwonyesha mtumiaji JSON ghafi.
            ['user_dashboard.php#vocha', 'ticket', 'nav_tengeneza_vocha', false],
            ['setup_tariffs.php',     'tags',   'nav_vifurushi',       false],
        ],
        'nav_biashara' => [
            ['malipo_status.php', 'credit-card',         'nav_malipo',  false],
            ['cash_out.php',      'money-bill-transfer', 'nav_cashout', false],
            ['subscribe.php',     'id-card',             'nav_usajili', false],
        ],
        'nav_mawasiliano' => [
            ['sms_campaigns.php', 'bullhorn', 'nav_sms_kampeni',  true],
            ['sms_wallet.php',    'wallet',   'nav_sms_matumizi', false],
        ],
        'nav_admin' => [
            ['admin.php',              'user-shield',    'nav_resellers',    true],
            ['admin_error_logs.php',   'clipboard-list', 'nav_kumbukumbu',   true],
            ['admin_recoveries.php',   'rotate-left',    'nav_madai',        true],
            ['admin_payout_holds.php', 'hand',           'nav_zilizozuiwa',  true],
        ],
    ];
}

/**
 * Anza ukurasa.
 *
 * @param string $kichwa  kinachoonekana kwenye <title> na topbar
 * @param string $hapa    jina la faili la ukurasa huu (kwa aria-current)
 * @param bool   $is_admin
 * @param array  $opts    ['sub' => maandishi ya pili, 'vitendo' => HTML ya vitufe]
 */
function t5Head(string $kichwa, string $hapa = '', bool $is_admin = false, array $opts = []): void
{
    $jina_mtumiaji = $_SESSION['username'] ?? '';
    $sub     = $opts['sub']     ?? '';
    $vitendo = $opts['vitendo'] ?? '';
    // CSS za ziada (mfano legacy-dashboard.css wakati wa kuhama).
    $css_za_ziada = $opts['css'] ?? [];
?>
<!DOCTYPE html>
<html lang="<?= h(lang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($kichwa) ?> · Tech5G</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="icon" type="image/png" sizes="32x32" href="favicon-32.png">
<link rel="apple-touch-icon" sizes="192x192" href="favicon-192.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/tech5g.css">
<?php foreach ($css_za_ziada as $__c): ?>
<link rel="stylesheet" href="<?= h($__c) ?>">
<?php endforeach; ?>
</head>
<body>
<div class="t5-shell" data-t5-shell data-nav="closed">

    <aside class="t5-sidebar">
        <div class="t5-brand">
            <span class="t5-brand-mark">5G</span> Tech5G
        </div>

        <nav class="t5-nav" aria-label="<?= te('menyu_kuu') ?>">
            <?php foreach (t5Menu() as $kundi => $vitu):
                // Kundi lenye vitu vya admin pekee linafichwa kabisa
                // kwa reseller - siyo kuonyesha kichwa cha kundi tupu.
                $uwezo = t5Uwezo();
                $vinavyoonekana = array_filter($vitu, function ($v) use ($is_admin, $uwezo) {
                    if ($v[3] && !$is_admin) return false;          // admin pekee
                    $hitaji = $v[4] ?? null;                        // plan inahitajika?
                    if ($hitaji !== null && empty($uwezo[$hitaji])) return false;
                    return true;
                });
                if (!$vinavyoonekana) continue;
            ?>
            <div class="t5-nav-group">
                <div class="t5-nav-label"><?= te($kundi) ?></div>
                <?php foreach ($vinavyoonekana as $v):
                    [$url, $ikoni, $lebo] = $v;
                    $ni_hapa = ($url === $hapa);
                ?>
                <a class="t5-nav-item" href="<?= h($url) ?>"
                   <?= $ni_hapa ? 'aria-current="page"' : '' ?>>
                    <i class="fa-solid fa-<?= h($ikoni) ?>" aria-hidden="true"></i>
                    <?= te($lebo) ?>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
        </nav>

        <div class="t5-nav-foot">
            <a class="t5-nav-item" href="logout.php">
                <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i> <?= te('toka') ?>
            </a>
        </div>
    </aside>
    <div class="t5-scrim" aria-hidden="true"></div>

    <div class="t5-main">
        <header class="t5-topbar">
            <button class="t5-burger" data-t5-burger aria-expanded="false" aria-label="<?= te('fungua_menyu') ?>">
                <i class="fa-solid fa-bars" aria-hidden="true"></i>
            </button>
            <h1><?= h($kichwa) ?></h1>
            <div class="t5-topbar-spacer"></div>

            <?php if ($jina_mtumiaji !== ''): ?>
            <div class="t5-dd">
                <button class="t5-btn t5-btn-sm" data-t5-dd-toggle="t5-dd-acct"
                        aria-expanded="false" aria-haspopup="true">
                    <i class="fa-solid fa-user" aria-hidden="true"></i>
                    <span class="hide-sm"><?= h($jina_mtumiaji) ?></span>
                    <i class="fa-solid fa-chevron-down t5-xs" aria-hidden="true"></i>
                </button>
                <div class="t5-dd-menu" id="t5-dd-acct" data-t5-dd-menu hidden role="menu">
                    <a class="t5-dd-item" href="user_dashboard.php" role="menuitem">
                        <i class="fa-solid fa-gauge-high" aria-hidden="true"></i> <?= te('nav_dashibodi') ?>
                    </a>
                    <div class="t5-dd-sep"></div>
                    <?php foreach (LUGHA_ZINAZOKUBALIWA as $__l): if ($__l === lang()) continue; ?>
                    <a class="t5-dd-item" href="<?= h(langUrl($__l)) ?>" role="menuitem">
                        <i class="fa-solid fa-language" aria-hidden="true"></i>
                        <?= $__l === 'en' ? 'English' : 'Kiswahili' ?>
                    </a>
                    <?php endforeach; ?>
                    <div class="t5-dd-sep"></div>
                    <a class="t5-dd-item t5-dd-item-danger" href="logout.php" role="menuitem">
                        <i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i> <?= te('toka') ?>
                    </a>
                </div>
            </div>
            <?php endif; ?>
        </header>

        <main class="t5-page">
        <?php if ($sub !== '' || $vitendo !== ''): ?>
            <div class="t5-page-head">
                <div>
                    <?php if ($sub !== ''): ?>
                        <div class="t5-page-sub"><?= $sub /* HTML inayoruhusiwa - mlaji huandika */ ?></div>
                    <?php endif; ?>
                </div>
                <?php if ($vitendo !== ''): ?>
                    <div class="t5-row t5-wrap"><?= $vitendo ?></div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
<?php
}

/**
 * Funga ukurasa.
 *
 * @param string $extra HTML inayokwenda KABLA ya </body> (modals, script)
 */
function t5Foot(string $extra = '', bool $footer = true): void
{
?>
        <?php if ($footer): ?>
        <footer class="t5-xs t5-dim" style="text-align:center;padding:var(--s-5) var(--s-4) var(--s-3)">
            &copy; <?= date('Y') ?> Tech5G Wi-Fi Billing System &middot; <?= te('haki_zote') ?>
        </footer>
        <?php endif; ?>
        </main>
    </div>
</div>
<div class="t5-toasts" aria-live="polite"></div>
<?= $extra ?>
<script src="assets/tech5g.js"></script>
</body>
</html>
<?php
}


/**
 * Ukurasa wa kuingia / kuthibitisha — BILA sidebar.
 *
 * Kurasa hizi zinaonekana kabla mtu HAJAINGIA, hivyo menyu ya
 * reseller haina maana pale: haiwezi kubofyeka, na inaonyesha
 * sehemu ambazo mtu asiye na akaunti hawezi kuzifikia. Badala
 * yake ni kadi moja katikati.
 */
function t5HeadAuth(string $kichwa, array $opts = []): void
{
    $css_za_ziada = $opts['css'] ?? [];
    // Muonekano wa picha ni wa KUOMBA ($opts['hero']); kurasa
    // zisizoomba zinabaki na kadi ya katikati kama zilivyokuwa.
    // t5FootAuth inahitaji kujua ili ifunge tag sahihi.
    $hero = !empty($opts['hero']);
    $GLOBALS['__t5_auth_hero'] = $hero;
?>
<!DOCTYPE html>
<html lang="<?= h(lang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($kichwa) ?> · Tech5G</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/tech5g.css">
<?php foreach ($css_za_ziada as $__c): ?>
<link rel="stylesheet" href="<?= h($__c) ?>">
<?php endforeach; ?>
<style>
    .t5-auth {
        min-height: 100vh; display: grid; place-items: center;
        padding: var(--s-5) var(--s-4); background: var(--ink-50);
    }
    .t5-auth-box { width: 100%; max-width: 420px; }
    .t5-auth-brand {
        display: flex; align-items: center; justify-content: center; gap: var(--s-2);
        margin-bottom: var(--s-5);
        font-size: var(--fs-xl); font-weight: 700; color: var(--ink-900);
        letter-spacing: -0.02em;
    }
    .t5-auth-brand .t5-brand-mark { width: 32px; height: 32px; font-size: var(--fs-md); }
    .t5-auth-foot {
        text-align: center; margin-top: var(--s-5);
        font-size: var(--fs-xs); color: var(--ink-500);
    }

    /* ══ MUONEKANO WA PICHA (opts['hero']) ════════════════════════════
       Kurasa za kuingia PEKEE ndizo zinazoomba muonekano huu. Kurasa
       nyingine za t5HeadAuth (verify_email, start_subscription_payment)
       zinabaki kama zilivyo - kadi iliyo katikati. */
    .t5-auth-split {
        display: grid; grid-template-columns: 1.04fr .96fr;
        min-height: 100vh; padding: 0; place-items: stretch;
    }
    .t5-auth-art {
        position: relative; overflow: hidden; isolation: isolate;
        display: flex; flex-direction: column; justify-content: space-between;
        padding: 44px 46px; color: #fff;
    }
    .t5-auth-art img.t5-art-photo {
        position: absolute; inset: 0; z-index: 0;
        width: 100%; height: 100%; object-fit: cover; object-position: center 40%;
        filter: saturate(1.18) contrast(1.05);
        transform: scale(1.06); animation: t5Ken 30s ease-in-out infinite alternate;
        will-change: transform;
    }
    @keyframes t5Ken {
        from { transform: scale(1.06) translate3d(0,0,0) }
        to   { transform: scale(1.16) translate3d(-2%,-2%,0) }
    }
    /* Scrim imepimwa dhidi ya pikseli nyangavu zaidi ya picha, siyo
       wastani: mchanga mweupe ndio hali mbaya zaidi. */
    .t5-auth-art::before {
        content: ""; position: absolute; inset: 0; z-index: 1;
        background:
          linear-gradient(180deg, rgba(4,14,34,.62) 0%, rgba(4,14,34,.46) 42%, rgba(4,14,34,.80) 100%),
          radial-gradient(90% 60% at 20% 88%, rgba(4,14,34,.60) 0%, rgba(4,14,34,0) 70%),
          linear-gradient(120deg, rgba(13,148,136,.22) 0%, rgba(7,24,56,0) 55%);
    }
    .t5-auth-art > * { position: relative; z-index: 2; }
    .t5-art-brand {
        display: flex; align-items: center; gap: 11px;
        font-size: 18px; font-weight: 800; letter-spacing: -.02em; color: #fff;
    }
    .t5-art-brand img { width: 40px; height: 40px; border-radius: 10px; object-fit: cover;
        box-shadow: 0 6px 18px rgba(4,14,34,.4); }
    .t5-art-copy h2 {
        font-size: clamp(24px, 2.6vw, 33px); font-weight: 800; line-height: 1.18;
        letter-spacing: -.02em; margin-bottom: 14px; color: #fff;
        text-shadow: 0 2px 22px rgba(4,14,34,.5);
    }
    /* Kifungu cha dhahabu kisigawanyike katikati ya mistari. */
    .t5-art-copy h2 em { font-style: normal; color: #F5B544; white-space: nowrap; }
    .t5-art-copy > p {
        color: #D8E3F5; font-size: 14.5px; line-height: 1.7; max-width: 42ch; margin-bottom: 22px;
        text-shadow: 0 1px 12px rgba(4,14,34,.5);
    }
    .t5-art-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 11px; }
    .t5-art-list li {
        display: flex; align-items: center; gap: 11px;
        color: #fff; font-size: 13.5px; font-weight: 500;
        text-shadow: 0 1px 10px rgba(4,14,34,.55);
    }
    .t5-art-list i {
        width: 26px; height: 26px; flex: none; border-radius: 8px; display: grid; place-items: center;
        background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.3);
        color: #35D0C4; font-size: 11px;
    }
    .t5-auth-panel {
        display: grid; place-items: center; padding: 44px 28px;
        background: var(--ink-50); position: relative;
    }
    .t5-auth-split .t5-auth-box { max-width: 408px; }
    .t5-auth-split .t5-auth-brand { display: none; }   /* chapa iko kwenye picha */
    .t5-auth-back {
        position: absolute; top: 22px; right: 28px;
        font-size: var(--fs-sm); color: var(--ink-500); text-decoration: none;
        display: inline-flex; align-items: center; gap: 6px;
    }
    .t5-auth-back:hover { color: var(--blue-700); }

    @media (max-width: 920px) {
        .t5-auth-split { grid-template-columns: 1fr; min-height: 0; }
        .t5-auth-art { min-height: 208px; padding: 22px 24px; }
        .t5-auth-art .t5-art-copy > p, .t5-auth-art .t5-art-list { display: none; }
        .t5-art-copy h2 { font-size: 21px; margin-bottom: 0; }
        .t5-auth-panel { padding: 30px 20px 46px; }
        .t5-auth-back { top: 14px; right: 18px; }
    }
    @media (prefers-reduced-motion: reduce) {
        .t5-auth-art img.t5-art-photo { animation: none; transform: scale(1.06); }
    }
</style>
</head>
<body>
<?php if ($hero): ?>
<div class="t5-auth t5-auth-split">
    <!-- Upande wa picha ni wa MAPAMBO: kila neno muhimu lipo kwenye
         fomu upande wa pili, hivyo alt="" ni sahihi hapa. -->
    <aside class="t5-auth-art">
        <img src="zanzibar.jpg" alt="" class="t5-art-photo" fetchpriority="high" decoding="async">
        <a class="t5-art-brand" href="welcome.php">
            <img src="logo.png" alt=""> Tech 5G Wi-Fi
        </a>
        <div class="t5-art-copy">
            <h2><?= te('auth_art_h') ?> <em><?= te('auth_art_h_em') ?></em></h2>
            <p><?= te('auth_art_p') ?></p>
            <ul class="t5-art-list">
                <li><i class="fa-solid fa-check" aria-hidden="true"></i> <?= te('auth_art_1') ?></li>
                <li><i class="fa-solid fa-check" aria-hidden="true"></i> <?= te('auth_art_2') ?></li>
                <li><i class="fa-solid fa-check" aria-hidden="true"></i> <?= te('auth_art_3') ?></li>
            </ul>
        </div>
    </aside>
    <main class="t5-auth-panel">
        <a class="t5-auth-back" href="welcome.php">
            <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> <?= te('auth_back') ?>
        </a>
        <div class="t5-auth-box">
<?php else: ?>
<div class="t5-auth">
    <div class="t5-auth-box">
        <div class="t5-auth-brand">
            <span class="t5-brand-mark">5G</span> Tech5G
        </div>
<?php endif;
}

/** Funga ukurasa wa kuingia. */
function t5FootAuth(string $extra = ''): void
{
?>
        <div class="t5-auth-foot">
            &copy; <?= date('Y') ?> Tech5G Wi-Fi &middot; <?= te('haki_zote') ?>
        </div>
    </div>
<?php if (!empty($GLOBALS['__t5_auth_hero'])): ?>
    </main>
<?php endif; ?>
</div>
<div class="t5-toasts" aria-live="polite"></div>
<?= $extra ?>
<script src="assets/tech5g.js"></script>
</body>
</html>
<?php
}

/**
 * Toast ya seva: ujumbe uliotokana na POST.
 *
 * Inatumia .t5-alert (ya ndani ya ukurasa), SIYO toast inayopotea -
 * matokeo ya kitendo yanapaswa kubaki yanaonekana baada ya redirect,
 * siyo kutoweka baada ya sekunde tano.
 */
function t5Alert(?string $ujumbe, string $aina = 'good'): void
{
    if ($ujumbe === null || $ujumbe === '') return;

    $ikoni = [
        'good'   => 'circle-check',
        'warn'   => 'triangle-exclamation',
        'danger' => 'circle-exclamation',
        'info'   => 'circle-info',
    ][$aina] ?? 'circle-info';
?>
    <div class="t5-alert t5-alert-<?= h($aina) ?>">
        <i class="fa-solid fa-<?= h($ikoni) ?>" aria-hidden="true"></i>
        <div><?= h($ujumbe) ?></div>
    </div>
<?php
}

/**
 * Beji ya hali -> HTML kamili (rangi + ikoni + maandishi).
 *
 * Rangi PEKEE haitoshi: CVD, karatasi nyeusi-nyeupe, na
 * forced-colors mode wote wanahitaji njia ya pili. Ndiyo maana
 * function hii HAIRUHUSU beji bila ikoni na lebo.
 */
function t5Badge(string $aina, string $ikoni, string $lebo): string
{
    $ruhusa = ['good', 'warn', 'danger', 'info', 'muted'];
    if (!in_array($aina, $ruhusa, true)) { $aina = 'muted'; }

    return '<span class="t5-badge t5-badge-' . $aina . '">'
         . '<i class="fa-solid fa-' . h($ikoni) . '" aria-hidden="true"></i> '
         . h($lebo) . '</span>';
}

/** Ramani ya hali za PPPoE kwenda beji ya mfumo mpya. */
function t5BadgeHaliPpp(string $hali): string
{
    $r = [
        'active'    => ['good',   'circle-check', 'Hai'],
        'suspended' => ['warn',   'pause',        'Amesimama'],
        'disabled'  => ['muted',  'ban',          'Amezimwa'],
        'expired'   => ['danger', 'clock',        'Muda umeisha'],
    ][$hali] ?? ['muted', 'question', $hali];

    return t5Badge($r[0], $r[1], $r[2]);
}

/** Hali tupu yenye maelezo na kitendo. */
function t5Empty(string $ikoni, string $kichwa, string $maelezo, string $kitendo = '',
                 bool $ni_kosa = false): void
{
?>
    <div class="t5-card">
        <div class="t5-card-body">
            <div class="t5-empty<?= $ni_kosa ? ' t5-empty-error' : '' ?>">
                <div class="t5-empty-icon">
                    <i class="fa-solid fa-<?= h($ikoni) ?>" aria-hidden="true"></i>
                </div>
                <h3><?= h($kichwa) ?></h3>
                <p><?= h($maelezo) ?></p>
                <?= $kitendo ?>
            </div>
        </div>
    </div>
<?php
}
