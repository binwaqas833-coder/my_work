<?php
session_start();
include 'login_signup.php'; // $conn - kwa ajili ya kusoma bei za subscription_plans moja kwa moja

// Kama mtumiaji ameshajilogi, mpeleke moja kwa moja kwenye dashboard yake
if (isset($_SESSION['user_id'])) {
    header("Location: " . ($_SESSION['role'] == 'admin' ? "dashboard_chaguo.php" : "user_dashboard.php"));
    exit();
}

// ── BEI ZA PLANS — moja kwa moja kutoka database (siyo hardcoded) ──
// Admin akibadilisha bei kwenye admin.php, hapa panabadilika kiotomatiki
// bila kuhitaji kugusa faili hii kabisa.
$plans_landing = [];
$pl_res = mysqli_query($conn, "SELECT plan_name, price, max_routers FROM subscription_plans WHERE is_active=1 ORDER BY price ASC");
while ($pl_res && $pl_row = mysqli_fetch_assoc($pl_res)) {
    $plans_landing[] = $pl_row;
}
// Hakuna cookie/redirect nyingine hapa kwa makusudi — welcome.php ni
// landing page ya wazi kwa kila mtu asiyeingia. Mtu anayejua mfumo
// anaweza kubonyeza "Ingia" moja kwa moja, au kutumia link ya index.php.
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<!-- Uthibitisho wa domain kwa Facebook Business. LAZIMA iwe ndani ya
     <head> na iandikwe na seva - siyo kuwekwa na JavaScript,
     vinginevyo ukaguzi wa Facebook unashindwa. -->
<meta name="facebook-domain-verification" content="5stibzg3frcrsljh7snrtwlu8e4ex0" />
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Tech 5G Wi-Fi · Mfumo wa Malipo na Vocha</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="icon" type="image/png" sizes="32x32" href="favicon-32.png">
<link rel="icon" type="image/png" sizes="16x16" href="favicon-16.png">
<link rel="apple-touch-icon" sizes="192x192" href="favicon-192.png">

<!-- ══ OPEN GRAPH / KUSHIRIKISHA KWENYE WHATSAPP, FACEBOOK, N.K. ══ -->
<meta property="og:type" content="website">
<meta property="og:title" content="Tech 5G Wi-Fi · Mfumo wa Malipo na Vocha">
<meta property="og:description" content="Simamia vocha na malipo ya Wi-Fi yako kwa urahisi. Malipo kupitia M-Pesa, Airtel Money, Tigo Pesa na Halotel. Fungua akaunti yako leo.">
<meta property="og:image" content="logo.png">
<meta property="og:url" content="<?php echo (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI']; ?>">
<meta property="og:site_name" content="Tech 5G Wi-Fi">
<meta property="og:locale" content="sw_TZ">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Tech 5G Wi-Fi · Mfumo wa Malipo na Vocha">
<meta name="twitter:description" content="Simamia vocha na malipo ya Wi-Fi yako kwa urahisi kupitia M-Pesa, Airtel Money, Tigo Pesa na Halotel.">
<meta name="twitter:image" content="logo.png">
<meta name="description" content="Tech 5G Wi-Fi ni mfumo kamili wa kusimamia hotspot za Wi-Fi Zanzibar — vocha za kiotomatiki, malipo ya mtandao wa simu, na udhibiti wa router zako sehemu moja.">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
<style>
:root{
    /* Tokens hizi zinalingana na assets/tech5g.css - chanzo kimoja cha
       ukweli. Ukurasa huu ni MWANGA (uamuzi wa 2026-12-09: hakuna dark
       theme), hivyo kila jozi ya maandishi/mandhari imepimwa kwa WCAG.
       Picha mbili za Zanzibar zinatumika kama "bookends" za sinema:
       zanzibar.jpg juu (mchana), beach5.jpg chini (usiku). Maandishi
       juu yake yamepimwa dhidi ya PIKSELI NYANGAVU ZAIDI ya picha,
       siyo wastani - ndiyo hali mbaya zaidi. */
    --surface:  #FFFFFF;                /* card */
    --surface2: #EDF1F7;                /* ujazo hafifu: strip, footer */
    --border:   #DFE5EE;
    --border2:  #E7ECF4;
    --accent:   #2450C4;                /* blue-600   6.95:1 juu ya nyeupe */
    --accent2:  #1B3C9C;                /* blue-700   9.66:1 */
    --accent3:  #C2410C;                /* chungwa (chart-2) */
    --accent4:  #0D9488;                /* kijani-bahari (chart-3) */
    --good:     #0E7C4A;  --good-soft: #E7F6EE;
    --text:      #141B23;               /* ink-900   17.34:1 */
    --text-dim:  #3A4552;               /* ink-700    9.75:1 */
    --text-muted:#616E80;               /* ink-500    5.18:1 (kiwango cha chini) */
    --red: #B42318;
    --radius: 14px;
    --blur: blur(18px);

    /* Zanzibar: bahari ya kina (scrim), dhahabu ya machweo (lafudhi juu
       ya giza pekee), na maji ya kijani-bluu. */
    --deep:     #071838;
    --deep2:    #040E22;
    --gold:     #F5B544;                /* 4.22:1 juu ya scrim ya hero (kichwa kikubwa) */
    --gold-dim: #E09C2B;
    --aqua:     #35D0C4;
    --on-dark:      #FFFFFF;            /* 7.65:1 juu ya scrim ya hero */
    --on-dark-dim:  #D8E3F5;            /* 5.91:1 */
    --on-night-dim: #CBD8EC;            /* 7.81:1 juu ya scrim ya usiku */
}
*{box-sizing:border-box;margin:0;padding:0}
html{scroll-behavior:smooth}
body{
    font-family:'Inter',sans-serif;
    background-color:#F6F8FB;
    background-image:radial-gradient(1100px 520px at 50% -140px,#E6EEFD 0%,rgba(230,238,253,0) 70%);
    background-repeat:no-repeat;background-attachment:fixed;
    color:var(--text);min-height:100vh;overflow-x:hidden;
}
.wrap{position:relative;z-index:1}

/* ── NAV ──
   Juu ya picha nav ni ya uwazi (maandishi meupe); ikishuka chini ya
   hero JS inaongeza .scrolled, nav inageuka nyeupe. Bila hiyo
   maandishi meupe yangekaa juu ya ukurasa mweupe. */
.nav{
    display:flex;align-items:center;justify-content:space-between;
    padding:16px 28px;position:fixed;top:0;left:0;right:0;z-index:50;
    background:transparent;border-bottom:1px solid transparent;
    transition:background .35s ease,border-color .35s ease,box-shadow .35s ease,padding .35s ease;
}
.nav.scrolled{
    background:rgba(255,255,255,.88);
    backdrop-filter:var(--blur);-webkit-backdrop-filter:var(--blur);
    border-bottom-color:var(--border2);box-shadow:0 6px 24px rgba(7,24,56,.07);padding:11px 28px;
}
.nav-brand{display:flex;align-items:center;gap:10px;font-weight:800;font-size:17px;color:#fff;text-shadow:0 1px 10px rgba(4,14,34,.5)}
.nav.scrolled .nav-brand{color:var(--text);text-shadow:none}
.nav-brand img{width:38px;height:38px;border-radius:9px;object-fit:cover;box-shadow:0 4px 14px rgba(4,14,34,.3)}

.nav-actions{display:flex;gap:10px;align-items:center}
.lang-toggle{display:flex;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.3);border-radius:20px;padding:3px;gap:2px;backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);transition:background .35s,border-color .35s}
.nav.scrolled .lang-toggle{background:var(--surface2);border-color:var(--border2)}
.lang-btn{
    border:none;background:transparent;color:#fff;font-size:11.5px;font-weight:700;
    padding:6px 12px;border-radius:16px;cursor:pointer;transition:all 0.2s;font-family:'Inter',sans-serif;
}
.nav.scrolled .lang-btn{color:var(--text-dim)}
.lang-btn.active,.nav.scrolled .lang-btn.active{background:var(--accent);color:#fff}

.btn{
    display:inline-flex;align-items:center;gap:8px;padding:10px 20px;border-radius:10px;
    font-weight:700;font-size:13.5px;cursor:pointer;border:none;text-decoration:none;
    font-family:'Inter',sans-serif;position:relative;overflow:hidden;
    transition:transform .22s cubic-bezier(.34,1.3,.64,1),box-shadow .22s,background .22s,border-color .22s,color .22s;
}
.btn-primary{background:var(--accent);color:#fff;box-shadow:0 6px 18px rgba(36,80,196,.3)}
.btn-primary:hover{background:var(--accent2);transform:translateY(-2px);box-shadow:0 10px 26px rgba(36,80,196,.42)}
/* Mweko unaopita juu ya kitufe - unaonyesha kuwa ni cha kubonyeza. */
.btn-primary::after{
    content:"";position:absolute;inset:0;pointer-events:none;
    background:linear-gradient(110deg,transparent 30%,rgba(255,255,255,.42) 50%,transparent 70%);
    transform:translateX(-120%);
}
.btn-primary:hover::after{animation:mweko .85s ease}
@keyframes mweko{to{transform:translateX(120%)}}
.btn-outline{background:rgba(255,255,255,.1);color:#fff;border:1px solid rgba(255,255,255,.45);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px)}
.btn-outline:hover{background:rgba(255,255,255,.2);border-color:#fff;transform:translateY(-2px)}
/* Nje ya picha (nav iliyoshuka, kadi, bei) outline ni ya giza. */
.nav.scrolled .btn-outline,
.price-card .btn-outline,
.section .btn-outline{background:transparent;color:var(--text);border:1px solid var(--border);backdrop-filter:none;-webkit-backdrop-filter:none}
.nav.scrolled .btn-outline:hover,
.price-card .btn-outline:hover,
.section .btn-outline:hover{background:var(--surface2);border-color:var(--accent);color:var(--accent2)}

/* ══ HERO YA SINEMA ════════════════════════════════════════════════ */
.hero{
    position:relative;min-height:clamp(560px,86vh,760px);
    display:grid;place-items:center;text-align:center;
    padding:120px 24px 150px;overflow:hidden;isolation:isolate;
}
.hero-media{position:absolute;inset:0;z-index:0;overflow:hidden}
.hero-photo{
    width:100%;height:100%;object-fit:cover;object-position:center 38%;display:block;
    /* Scrim inayofanya maandishi yasomeke pia inafifisha rangi ya maji.
       Kuinua saturation kidogo kunarudisha kijani-bluu cha Zanzibar. */
    filter:saturate(1.18) contrast(1.05);
    transform:scale(1.06);animation:kenBurns 26s ease-in-out infinite alternate;will-change:transform;
}
@keyframes kenBurns{
    from{transform:scale(1.06) translate3d(0,0,0)}
    to{transform:scale(1.17) translate3d(-1.5%,-2%,0)}
}
/* Scrim: tabaka tatu. Ya kwanza inafanya maandishi yasomeke, ya pili
   inaweka rangi ya bahari ya kina, ya tatu inaunganisha na ukurasa
   mweupe ulio chini ili mpaka usionekane. */
.hero-scrim{
    position:absolute;inset:0;z-index:1;
    background:
      /* 1. BAMBA LA MAANDISHI. Ukanda wa mchanga mweupe wa picha
         unapita KATIKATI ya eneo la maandishi; bila bamba hili
         maandishi meupe yalipimwa 1.04:1 hapo - hayasomeki kabisa.
         Bamba ni duara lililobana safu ya maandishi PEKEE, hivyo
         pembeni maji ya kijani-bluu na mitende vinabaki vinang'aa. */
      radial-gradient(ellipse 1120px 640px at 50% 44%,
          rgba(4,14,34,.64) 0%, rgba(4,14,34,.40) 58%, rgba(4,14,34,0) 82%),
      /* 2. Scrim hafifu ya msingi: inatia giza juu (kwa ajili ya nav)
         na chini (kuunganisha na ukurasa mweupe), lakini KATIKATI
         inaachia picha ionekane. */
      linear-gradient(180deg,
          rgba(4,14,34,.56) 0%, rgba(4,14,34,.18) 40%,
          rgba(4,14,34,.30) 70%, rgba(246,248,251,.97) 99%),
      /* 3. Rangi ya bahari kwenye kona ya juu-kushoto. */
      linear-gradient(115deg,rgba(13,148,136,.20) 0%,rgba(7,24,56,0) 52%);
}
/* Nafaka hafifu - inaondoa "banding" ya gradient na kuongeza hisia ya filamu. */
.hero-grain{
    position:absolute;inset:0;z-index:2;opacity:.16;pointer-events:none;mix-blend-mode:overlay;
    background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='160' height='160'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.85' numOctaves='3'/%3E%3C/filter%3E%3Crect width='160' height='160' filter='url(%23n)' opacity='.5'/%3E%3C/svg%3E");
}
/* Mianga ya jua juu ya maji. */
.glint{position:absolute;border-radius:50%;pointer-events:none;z-index:3;filter:blur(1px);background:radial-gradient(circle,rgba(255,255,255,.9),rgba(255,255,255,0) 70%)}
.glint.g1{width:7px;height:7px;left:16%;top:62%;animation:elea 7s ease-in-out infinite}
.glint.g2{width:5px;height:5px;left:71%;top:48%;animation:elea 9s ease-in-out .9s infinite}
.glint.g3{width:9px;height:9px;left:46%;top:71%;animation:elea 11s ease-in-out 1.8s infinite}
.glint.g4{width:4px;height:4px;left:86%;top:66%;animation:elea 8s ease-in-out 2.6s infinite}
.glint.g5{width:6px;height:6px;left:30%;top:40%;animation:elea 10s ease-in-out 3.4s infinite}
@keyframes elea{
    0%,100%{opacity:0;transform:translateY(0) scale(.7)}
    45%{opacity:.95;transform:translateY(-16px) scale(1.25)}
}
.hero-inner{position:relative;z-index:5;max-width:900px;margin:0 auto}
.hero .badge{
    display:inline-flex;align-items:center;gap:8px;
    background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.34);
    backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
    padding:8px 18px;border-radius:30px;font-size:12.5px;font-weight:600;
    color:#fff;margin-bottom:22px;
}
.hero .badge i{color:var(--aqua)}
.hero h1{
    font-weight:800;font-size:clamp(30px,5.4vw,54px);line-height:1.12;
    margin-bottom:18px;color:var(--on-dark);letter-spacing:-.02em;
    text-shadow:0 2px 26px rgba(4,14,34,.45);
}
/* Sehemu ya kuangaziwa PEKEE ndiyo yenye rangi - siyo kichwa chote.
   Rangi dhabiti (--gold) ndiyo ya kurudia: 4.22:1 juu ya scrim, nayo
   inatosha kwa maandishi makubwa. @supports inalinda forced-colors. */
.hero h1 span.highlight{color:var(--gold)}
@supports (background-clip:text) and (not (forced-colors:active)){
  .hero h1 span.highlight{
      background:linear-gradient(100deg,var(--gold) 0%,#FFE6A6 38%,var(--aqua) 100%);
      background-size:220% 100%;
      -webkit-background-clip:text;background-clip:text;color:transparent;
      animation:rangiTembea 9s ease-in-out infinite;
  }
}
@keyframes rangiTembea{0%,100%{background-position:0% 50%}50%{background-position:100% 50%}}
.hero p{color:var(--on-dark-dim);font-size:16px;line-height:1.75;max-width:640px;margin:0 auto 32px;text-shadow:0 1px 14px rgba(4,14,34,.4)}
.hero-actions{display:flex;gap:14px;justify-content:center;flex-wrap:wrap}
.hero-actions .btn{padding:14px 28px;font-size:14.5px}
/* Vidokezo vidogo chini ya vitufe. */
.hero-meta{display:flex;gap:26px;justify-content:center;flex-wrap:wrap;margin-top:30px}
.hero-meta span{display:inline-flex;align-items:center;gap:8px;color:#FFFFFF;font-size:12.5px;font-weight:600;text-shadow:0 1px 10px rgba(4,14,34,.55)}
.hero-meta i{color:var(--aqua)}

/* Mawimbi yanayounganisha picha na ukurasa mweupe. Tabaka mbili
   zinazotembea kwa kasi tofauti - ndiyo inayotoa hisia ya maji. */
.hero-wave{position:absolute;left:0;right:0;bottom:-1px;z-index:3;line-height:0;pointer-events:none}
.hero-wave svg{display:block;width:200%;height:clamp(70px,9vw,120px)}
.hero-wave .w1{animation:wimbi 18s linear infinite;opacity:.55}
.hero-wave .w2{animation:wimbi 11s linear infinite reverse}
@keyframes wimbi{from{transform:translateX(0)}to{transform:translateX(-50%)}}

.scroll-cue{
    position:absolute;bottom:92px;left:50%;transform:translateX(-50%);z-index:4;
    color:rgba(255,255,255,.85);font-size:18px;text-decoration:none;
    width:38px;height:38px;display:grid;place-items:center;border-radius:50%;
    border:1px solid rgba(255,255,255,.35);background:rgba(255,255,255,.1);
    backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);
    animation:dondoa 2.2s ease-in-out infinite;
}
.scroll-cue:hover{background:rgba(255,255,255,.22)}
@keyframes dondoa{0%,100%{transform:translateX(-50%) translateY(0)}50%{transform:translateX(-50%) translateY(7px)}}

/* ── STATS STRIP (inapanda juu ya ukingo wa hero) ── */
.stats{
    max-width:1040px;margin:-66px auto 70px;display:grid;grid-template-columns:repeat(5,1fr);
    gap:14px;padding:0 24px;position:relative;z-index:6;
}
.stat-card{
    background:var(--surface);border:1px solid var(--border2);border-radius:var(--radius);
    padding:20px 14px;text-align:center;box-shadow:0 14px 40px rgba(7,24,56,.10);
    transition:transform .28s cubic-bezier(.34,1.3,.64,1),box-shadow .28s;
}
.stat-card:hover{transform:translateY(-5px);box-shadow:0 20px 50px rgba(7,24,56,.16)}
.stat-card .num{font-weight:800;font-size:23px;color:var(--accent);letter-spacing:-.02em}
.stat-card .lbl{font-size:11.5px;color:var(--text-dim);margin-top:5px;line-height:1.4}

/* ── FEATURES ── */
.section{max-width:1100px;margin:0 auto;padding:20px 24px 80px;position:relative}
.section-head{text-align:center;margin-bottom:44px}
.section-head .eyebrow{color:var(--accent2);font-size:12.5px;font-weight:700;text-transform:uppercase;letter-spacing:1.5px;margin-bottom:10px}
.section-head h2{font-weight:800;font-size:clamp(22px,3.5vw,34px);letter-spacing:-.02em}
.section-head p{color:var(--text-dim);font-size:14px;margin-top:10px;max-width:540px;margin-left:auto;margin-right:auto;line-height:1.7}

.features-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:18px}
.feature-card{
    background:var(--surface);border:1px solid var(--border2);border-radius:var(--radius);
    padding:26px 22px;position:relative;overflow:hidden;
    transition:transform .28s cubic-bezier(.34,1.3,.64,1),border-color .28s,box-shadow .28s;
}
/* Mwangaza unaofuata kipanya - unatokana na --mx/--my zinazowekwa na JS. */
.feature-card::before{
    content:"";position:absolute;inset:0;pointer-events:none;opacity:0;transition:opacity .3s;
    background:radial-gradient(260px circle at var(--mx,50%) var(--my,50%),rgba(36,80,196,.10),transparent 68%);
}
.feature-card:hover::before{opacity:1}
/* Ukingo wa juu wenye rangi unaojitokeza pale unapoelekeza. */
.feature-card::after{
    content:"";position:absolute;top:0;left:0;right:0;height:3px;transform:scaleX(0);transform-origin:left;
    background:linear-gradient(90deg,var(--accent),var(--accent4));transition:transform .4s cubic-bezier(.25,.8,.25,1);
}
.feature-card:hover::after{transform:scaleX(1)}
.feature-card:hover{transform:translateY(-6px);border-color:#C2D5FB;box-shadow:0 18px 44px rgba(7,24,56,.12)}
.feature-icon{
    width:48px;height:48px;border-radius:13px;display:grid;place-items:center;font-size:19px;margin-bottom:16px;
    transition:transform .35s cubic-bezier(.34,1.5,.64,1);
}
.feature-card:hover .feature-icon{transform:scale(1.1) rotate(-6deg)}
.feature-icon.g{background:#EAF0FE;color:var(--accent)}
.feature-icon.b{background:#E3F4F2;color:#0F766E}
.feature-icon.o{background:#FBEDE5;color:var(--accent3)}
.feature-card h3{font-size:15.5px;font-weight:700;margin-bottom:8px;position:relative}
.feature-card p{color:var(--text-dim);font-size:13px;line-height:1.65;position:relative}

/* ── HOW IT WORKS ── */
.steps{display:grid;grid-template-columns:repeat(4,1fr);gap:18px;position:relative}
/* Mstari unaounganisha hatua nne - unachorwa nyuma ya tarakimu. */
.steps::before{
    content:"";position:absolute;top:43px;left:12%;right:12%;height:2px;z-index:0;
    background:repeating-linear-gradient(90deg,var(--border) 0 7px,transparent 7px 15px);
}
.step-card{position:relative;padding:24px 18px;text-align:center;z-index:1}
.step-num{
    width:48px;height:48px;border-radius:50%;background:var(--surface);border:2px solid var(--border);
    display:grid;place-items:center;margin:0 auto 14px;font-family:'JetBrains Mono',monospace;
    font-weight:700;font-size:16px;color:var(--accent);
    box-shadow:0 6px 18px rgba(7,24,56,.08);transition:transform .3s,border-color .3s,box-shadow .3s;
}
.step-card:hover .step-num{transform:translateY(-4px) scale(1.07);border-color:var(--accent);box-shadow:0 12px 28px rgba(36,80,196,.26)}
.step-card h4{font-size:14px;font-weight:700;margin-bottom:6px}
.step-card p{font-size:12.5px;color:var(--text-dim);line-height:1.6}

/* ── PRICING / SUBSCRIPTION PLANS ── */
.pricing-note{
    text-align:center;font-size:12.5px;color:var(--accent2);background:#EAF0FE;
    border:1px solid #C2D5FB;display:inline-flex;gap:8px;align-items:center;
    padding:8px 18px;border-radius:30px;margin:0 auto 30px;font-weight:600;
}
.pricing-note i{color:var(--accent3)}
.pricing-note-wrap{text-align:center}
.pricing-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:20px;align-items:stretch}
.price-card{
    background:var(--surface);border:1px solid var(--border2);border-radius:18px;padding:32px 26px;position:relative;
    transition:transform .28s cubic-bezier(.34,1.3,.64,1),border-color .28s,box-shadow .28s;
    display:flex;flex-direction:column;
}
.price-card:hover{transform:translateY(-6px);border-color:#C2D5FB;box-shadow:0 20px 48px rgba(7,24,56,.13)}
.price-card.featured{
    border-color:var(--accent);background:linear-gradient(180deg,#F4F8FF,#FFFFFF 55%);
    box-shadow:0 18px 44px rgba(36,80,196,.16);
}
.price-card.featured::before{
    content:"";position:absolute;inset:-1px;border-radius:18px;pointer-events:none;
    border:1px solid rgba(36,80,196,.45);animation:mpigo 3.4s ease-in-out infinite;
}
@keyframes mpigo{0%,100%{opacity:.35}50%{opacity:.9}}
.price-popular{
    position:absolute;top:-13px;left:50%;transform:translateX(-50%);
    background:linear-gradient(135deg,var(--accent),var(--accent2));color:#fff;
    font-size:10.5px;font-weight:800;padding:6px 16px;border-radius:20px;
    text-transform:uppercase;letter-spacing:.5px;white-space:nowrap;
    box-shadow:0 6px 16px rgba(36,80,196,.38);
}
.price-plan-name{font-weight:800;font-size:18px;margin-bottom:6px}
.price-amount{font-weight:800;font-size:32px;color:var(--accent);margin-bottom:2px;letter-spacing:-.03em}
.price-amount span{font-size:13px;color:var(--text-dim);font-weight:400}
.price-billed{font-size:11.5px;color:var(--text-muted);margin-bottom:20px}
.price-features{list-style:none;margin:0 0 26px;padding:0;flex:1}
.price-features li{display:flex;align-items:center;gap:10px;font-size:13px;color:var(--text-dim);padding:8px 0;border-bottom:1px solid var(--border2)}
.price-features li:last-child{border-bottom:none}
.price-features li i{color:var(--good);font-size:12px;width:14px}
.price-card .btn{width:100%;justify-content:center}

@media (max-width:820px){ .pricing-grid{grid-template-columns:1fr} }

/* ── PAYMENT METHODS STRIP (logo zinazotembea kama ulaini) ── */
.pay-strip{
    max-width:1100px;margin:0 auto 80px;padding:26px 0;background:var(--surface2);
    border:1px solid var(--border2);border-radius:var(--radius);overflow:hidden;
}
.pay-strip .pay-label{
    text-align:center;color:var(--text-dim);font-size:12px;text-transform:uppercase;
    letter-spacing:1.5px;margin-bottom:16px;font-weight:600;
}
.logo-za-simu{overflow:hidden;width:100%;-webkit-mask-image:linear-gradient(90deg,transparent,#000 8%,#000 92%,transparent);mask-image:linear-gradient(90deg,transparent,#000 8%,#000 92%,transparent);}
.logo-slide{display:flex;width:fit-content;align-items:center;animation:tembeaLogo 26s linear infinite;will-change:transform;}
.logo-slide img{
    height:34px;width:auto;margin:0 26px;flex-shrink:0;display:block;
    opacity:0.95;transition:opacity 0.2s,transform 0.2s;
}
.logo-slide img:hover{opacity:1;transform:scale(1.06)}
@keyframes tembeaLogo{from{transform:translateX(0)}to{transform:translateX(-25%)}}

/* ══ CTA YA USIKU (beach5.jpg) ═════════════════════════════════════ */
.cta-section{
    position:relative;max-width:1100px;margin:0 auto 80px;padding:76px 32px;
    text-align:center;border-radius:24px;overflow:hidden;isolation:isolate;
    border:1px solid rgba(7,24,56,.18);box-shadow:0 26px 60px rgba(7,24,56,.22);
}
.cta-media{position:absolute;inset:0;z-index:0;overflow:hidden}
.cta-media img{
    width:100%;height:100%;object-fit:cover;display:block;
    transform:scale(1.08);animation:panNight 30s ease-in-out infinite alternate;will-change:transform;
}
@keyframes panNight{from{transform:scale(1.08) translate3d(-1.5%,0,0)}to{transform:scale(1.16) translate3d(1.5%,-1%,0)}}
.cta-scrim{
    position:absolute;inset:0;z-index:1;
    background:
      linear-gradient(180deg,rgba(4,14,34,.86) 0%,rgba(4,14,34,.72) 50%,rgba(4,14,34,.88) 100%),
      radial-gradient(90% 70% at 50% 120%,rgba(245,181,68,.20) 0%,rgba(4,14,34,0) 70%);
}
.cta-section .cta-eyebrow,.cta-section h2,.cta-section p,.cta-section .hero-actions{position:relative;z-index:2}
.cta-section h2{font-weight:800;font-size:clamp(24px,3.6vw,34px);margin-bottom:12px;color:var(--on-dark);letter-spacing:-.02em}
.cta-section p{color:var(--on-night-dim);font-size:15px;margin-bottom:26px;max-width:560px;margin-left:auto;margin-right:auto;line-height:1.7}
.cta-eyebrow{
    display:inline-flex;align-items:center;gap:8px;margin-bottom:16px;
    color:var(--gold);font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:1.6px;
}
.cta-section .hero-actions .btn-outline{background:rgba(255,255,255,.12);color:#fff;border:1px solid rgba(255,255,255,.5);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px)}
.cta-section .hero-actions .btn-outline:hover{background:rgba(255,255,255,.22);border-color:#fff;color:#fff}

/* ── DASHBOARD PREVIEW MOCKUP ── */
.preview-wrap{
    max-width:1000px;margin:0 auto;background:var(--surface);
    border:1px solid var(--border2);border-radius:20px;padding:16px;
    box-shadow:0 26px 70px rgba(7,24,56,.14);
    transition:transform .4s cubic-bezier(.25,.8,.25,1),box-shadow .4s;
}
.preview-wrap:hover{transform:translateY(-6px);box-shadow:0 34px 86px rgba(7,24,56,.2)}
.preview-topbar{display:flex;align-items:center;gap:7px;padding:6px 10px 14px}
.preview-topbar span{width:11px;height:11px;border-radius:50%;background:#DFE5EE}
.preview-topbar span:nth-child(1){background:#F6CFCA}
.preview-topbar span:nth-child(2){background:#F8E3C2}
.preview-topbar span:nth-child(3){background:#BFE5D0}
.preview-body{display:grid;grid-template-columns:1.3fr 1fr;gap:14px}
.preview-stat-row{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:14px}
.preview-stat{background:var(--surface2);border:1px solid var(--border2);border-radius:12px;padding:14px}
.preview-stat .p-num{font-weight:800;font-size:19px;color:var(--accent)}
.preview-stat .p-lbl{font-size:10.5px;color:var(--text-dim);margin-top:3px}
.preview-chart{background:var(--surface2);border:1px solid var(--border2);border-radius:12px;padding:16px;display:flex;align-items:flex-end;gap:8px;height:130px}
.preview-chart .bar{
    flex:1;background:linear-gradient(180deg,var(--accent),var(--accent2));border-radius:4px 4px 0 0;opacity:.9;
    height:0;transition:height .9s cubic-bezier(.25,.8,.25,1);
}
.preview-wrap.in-view .preview-chart .bar{height:var(--h)}
.preview-list{background:var(--surface2);border:1px solid var(--border2);border-radius:12px;padding:14px;display:flex;flex-direction:column;gap:10px}
.preview-row{display:flex;justify-content:space-between;align-items:center;font-size:12px;padding-bottom:9px;border-bottom:1px dashed var(--border2)}
.preview-row:last-child{border-bottom:none;padding-bottom:0}
.preview-row .code{font-family:'JetBrains Mono',monospace;color:var(--text-dim)}
.preview-row .ok{color:var(--good);font-weight:700;font-size:10.5px;background:var(--good-soft);padding:2px 8px;border-radius:20px}
@media(max-width:700px){.preview-body{grid-template-columns:1fr}}

/* ── TRUST BADGES ── */
.trust-strip{
    max-width:1000px;margin:0 auto 80px;display:flex;justify-content:center;gap:36px;flex-wrap:wrap;padding:0 24px;
}
.trust-item{display:flex;align-items:center;gap:9px;color:var(--text-dim);font-size:12.5px;font-weight:600}
.trust-item i{color:var(--accent);font-size:16px}

/* ── MAWASILIANO / LOCATION ── */
.contact-grid{display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:stretch}
.contact-info{
    background:var(--surface);border:1px solid var(--border2);border-radius:var(--radius);
    padding:28px;display:flex;flex-direction:column;gap:18px;justify-content:center;
}
.contact-row{display:flex;align-items:center;gap:14px}
.contact-row .c-icon{
    width:44px;height:44px;border-radius:12px;display:grid;place-items:center;font-size:16px;flex-shrink:0;
    background:#EAF0FE;color:var(--accent);transition:transform .3s,background .3s;
}
.contact-row:hover .c-icon{transform:scale(1.08) rotate(-5deg);background:#DCE8FD}
.contact-row .c-text .c-lbl{font-size:11px;color:var(--text-dim);text-transform:uppercase;letter-spacing:0.5px}
.contact-row .c-text a, .contact-row .c-text span{color:var(--text);font-weight:700;font-size:14.5px;text-decoration:none}
.contact-row .c-text a:hover{color:var(--accent)}
.map-wrap{border-radius:var(--radius);overflow:hidden;border:1px solid var(--border2);min-height:280px;position:relative}
.map-wrap iframe{width:100%;height:100%;min-height:280px;border:0;filter:grayscale(0.15) contrast(1.05);display:block}
.map-fallback{
    position:absolute;bottom:10px;right:10px;background:rgba(255,255,255,0.94);backdrop-filter:blur(8px);
    color:var(--text);font-size:11.5px;font-weight:600;padding:7px 12px;border-radius:8px;
    text-decoration:none;display:flex;align-items:center;gap:6px;border:1px solid var(--border2);transition:background 0.2s;
}
.map-fallback:hover{background:#EAF0FE;color:var(--accent)}
@media(max-width:700px){.contact-grid{grid-template-columns:1fr}}

/* ── FAQ (MASWALI) ── */
.faq-wrap{max-width:760px;margin:0 auto}
.faq-item{
    background:var(--surface);border:1px solid var(--border2);border-radius:14px;margin-bottom:12px;overflow:hidden;
    transition:transform 0.25s,border-color 0.25s,box-shadow 0.25s;
}
.faq-item:hover{transform:translateX(4px);border-color:#C2D5FB;box-shadow:0 10px 28px rgba(7,24,56,.09)}
.faq-item.open{border-color:var(--accent)}
.faq-q{
    display:flex;align-items:center;justify-content:space-between;gap:14px;
    padding:18px 22px;cursor:pointer;font-weight:700;font-size:14.5px;user-select:none;
}
.faq-q i{color:var(--accent);transition:transform 0.3s;flex-shrink:0}
.faq-item.open .faq-q i{transform:rotate(45deg)}
.faq-a{max-height:0;overflow:hidden;transition:max-height 0.35s ease,padding 0.35s ease}
.faq-a p{padding:0 22px 18px;color:var(--text-dim);font-size:13.5px;line-height:1.7}
.faq-item.open .faq-a{max-height:260px}

/* ── KITUFE CHA WHATSAPP KINACHOELEA ── */
.whatsapp-float{
    position:fixed;bottom:22px;right:22px;z-index:200;
    width:56px;height:56px;border-radius:50%;
    background:#25D366;display:flex;align-items:center;justify-content:center;
    color:#fff;font-size:26px;text-decoration:none;
    box-shadow:0 6px 20px rgba(37,211,102,0.5);
    animation:waPulse 2.4s ease-in-out infinite;
    transition:transform .25s;
}
.whatsapp-float:hover{transform:scale(1.08)}
@keyframes waPulse{
    0%{box-shadow:0 6px 20px rgba(37,211,102,0.5),0 0 0 0 rgba(37,211,102,0.5)}
    70%{box-shadow:0 6px 20px rgba(37,211,102,0.5),0 0 0 16px rgba(37,211,102,0)}
    100%{box-shadow:0 6px 20px rgba(37,211,102,0.5),0 0 0 0 rgba(37,211,102,0)}
}
@media(max-width:520px){
    .whatsapp-float{width:50px;height:50px;font-size:23px;bottom:16px;right:16px}
}

/* ── FOOTER ── */
.footer{
    text-align:center;padding:22px 16px;border-top:1px solid var(--border2);
    background:var(--surface2);color:var(--text-dim);font-size:12.5px;
}

/* ── ANIMATIONS ── */
@keyframes slideInLeft{ from{opacity:0;transform:translateX(-60px)} to{opacity:1;transform:translateX(0)} }
@keyframes slideInRight{ from{opacity:0;transform:translateX(60px)} to{opacity:1;transform:translateX(0)} }
@keyframes popIn{ from{opacity:0;transform:scale(0.85) translateY(-14px)} to{opacity:1;transform:scale(1) translateY(0)} }
@keyframes fadeUp{ from{opacity:0;transform:translateY(26px)} to{opacity:1;transform:translateY(0)} }
@keyframes floatY{ 0%,100%{transform:translateY(0)} 50%{transform:translateY(-6px)} }

.nav-brand img{animation:popIn 0.7s cubic-bezier(.34,1.56,.64,1) both}
.nav-actions .btn-outline{animation:slideInLeft 0.7s ease 0.15s both}
.nav-actions .btn-primary{animation:slideInRight 0.7s ease 0.15s both}

/* Kuingia kwa mfululizo kwenye hero. */
.hero .badge{animation:fadeUp .7s cubic-bezier(.25,.8,.25,1) .15s both}
.hero h1{animation:fadeUp .8s cubic-bezier(.25,.8,.25,1) .3s both}
.hero p{animation:fadeUp .8s cubic-bezier(.25,.8,.25,1) .45s both}
.hero-actions .btn-outline{animation:slideInLeft .85s cubic-bezier(.25,.8,.25,1) .6s both}
.hero-actions .btn-primary{animation:slideInRight .85s cubic-bezier(.25,.8,.25,1) .6s both}
.hero-meta{animation:fadeUp .8s cubic-bezier(.25,.8,.25,1) .78s both}
.scroll-cue{animation:fadeUp .8s ease 1s both,dondoa 2.2s ease-in-out 1.8s infinite}

/* Elementi zinazoingia scroll-ndani: zote zinaanzia hazionekani (opacity:0) */
/* kisha JS inaongeza .in-view kwa mfululizo (staggered) kupitia IntersectionObserver */
.reveal-left, .reveal-right, .reveal-up{opacity:0}
.reveal-left.in-view{animation:slideInLeft 0.7s cubic-bezier(.25,.8,.25,1) both}
.reveal-right.in-view{animation:slideInRight 0.7s cubic-bezier(.25,.8,.25,1) both}
.reveal-up.in-view{animation:fadeUp 0.7s cubic-bezier(.25,.8,.25,1) both}

@media(max-width:820px){
    .stats{grid-template-columns:repeat(3,1fr)}
    .features-grid{grid-template-columns:1fr}
    .steps{grid-template-columns:repeat(2,1fr)}
    .steps::before{display:none}
}
@media(max-width:520px){
    .nav{padding:12px 16px}
    .nav.scrolled{padding:10px 16px}
    .nav-brand span.name{display:none}
    .hero{padding:104px 18px 120px;min-height:clamp(480px,78vh,620px)}
    .hero-actions{flex-direction:column}
    .hero-actions .btn{width:100%;justify-content:center}
    .hero-meta{gap:14px;flex-direction:column}
    .scroll-cue{display:none}
    .stats{grid-template-columns:repeat(2,1fr);margin-top:-46px}
    .stats .stat-card:last-child{grid-column:1/-1}
    .steps{grid-template-columns:1fr}
    .logo-slide img{height:22px;margin:0 16px}
    .cta-section{padding:54px 20px;border-radius:18px}
}

/* ══ HESHIMA KWA WANAOZIMA MWENDO ═══════════════════════════════════
   Mtu aliyeweka "reduced motion" kwenye mfumo wake hapaswi kuona
   Ken Burns, mawimbi, wala mianga. Kila kitu kinabaki MAHALI PAKE na
   kinaonekana - siyo kufichwa (opacity:0 ya .reveal-* ingeufuta
   ukurasa mzima). */
@media (prefers-reduced-motion: reduce){
    *,*::before,*::after{
        animation-duration:.001ms !important;animation-iteration-count:1 !important;
        transition-duration:.001ms !important;scroll-behavior:auto !important;
    }
    .reveal-left,.reveal-right,.reveal-up{opacity:1 !important}
    .hero-photo,.cta-media img{transform:scale(1.06)}
    .glint,.scroll-cue{display:none}
    .preview-wrap .preview-chart .bar{height:var(--h)}
}
</style>
<link rel="stylesheet" href="responsive.css">
</head>
<body>
<div class="wrap">

    <!-- ══ NAV ══ -->
    <nav class="nav">
        <div class="nav-brand">
            <img src="logo.png" alt="Tech 5G Wi-Fi">
            <span class="name">Tech 5G Wi-Fi</span>
        </div>
        <div class="nav-actions">
            <div class="lang-toggle">
                <button class="lang-btn active" id="btn-lang-sw" onclick="badilishaLugha('sw')">SW</button>
                <button class="lang-btn" id="btn-lang-en" onclick="badilishaLugha('en')">EN</button>
            </div>
            <a href="index.php" class="btn btn-outline" data-translate="nav_ingia">Ingia</a>
            <a href="index.php#signup" class="btn btn-primary" data-translate="nav_jisajili">Jisajili</a>
        </div>
    </nav>

    <!-- ══ HERO YA SINEMA ══
         Picha (zanzibar.jpg) iko kwenye <img> siyo background-image ili
         browser iipe kipaumbele cha kupakia (LCP) na ili alt="" iseme
         wazi kuwa ni ya mapambo. Scrim iliyo juu yake ndiyo inayofanya
         maandishi meupe yasomeke - imepimwa dhidi ya pikseli nyangavu
         zaidi ya picha: 7.65:1. -->
    <section class="hero">
        <div class="hero-media" aria-hidden="true">
            <img src="zanzibar.jpg" alt="" class="hero-photo" fetchpriority="high" decoding="async">
            <div class="hero-scrim"></div>
            <div class="hero-grain"></div>
            <span class="glint g1"></span><span class="glint g2"></span><span class="glint g3"></span>
            <span class="glint g4"></span><span class="glint g5"></span>
        </div>

        <div class="hero-inner">
            <div class="badge"><i class="fa-solid fa-circle-check"></i> <span data-translate="hero_badge">Mfumo Rasmi wa Malipo ya Wi-Fi Tanzania</span></div>
            <h1><span data-translate="hero_h1_pre">Simamia Vocha na Malipo ya Wi-Fi Yako</span> <span class="highlight" data-translate="hero_h1_span">Kwa Urahisi</span></h1>
            <p data-translate="hero_p">
                Tech 5G Wi-Fi ni mfumo kamili wa kusimamia hotspot za Wi-Fi — kutengeneza vocha
                kiotomatiki, kupokea malipo kupitia M-Pesa, Airtel Money na mitandao mingine ya simu,
                kufuatilia mapato, na kudhibiti wateja wote sehemu moja.
            </p>
            <div class="hero-actions">
                <a href="index.php" class="btn btn-primary"><i class="fa-solid fa-right-to-bracket"></i> <span data-translate="hero_btn_login">Ingia Kwenye Akaunti</span></a>
                <a href="index.php#signup" class="btn btn-outline"><i class="fa-solid fa-user-plus"></i> <span data-translate="hero_btn_signup">Fungua Akaunti Mpya</span></a>
            </div>
            <div class="hero-meta">
                <span><i class="fa-solid fa-gift"></i> <span data-translate="hero_meta1">Trial ya siku 7 bila malipo</span></span>
                <span><i class="fa-solid fa-credit-card"></i> <span data-translate="hero_meta2">Hakuna kadi ya benki</span></span>
                <span><i class="fa-solid fa-location-dot"></i> <span data-translate="hero_meta3">Imejengwa Zanzibar</span></span>
            </div>
        </div>

        <!-- Mawimbi yanayounganisha picha na ukurasa mweupe ulio chini. -->
        <div class="hero-wave" aria-hidden="true">
            <svg viewBox="0 0 2880 120" preserveAspectRatio="none">
                <path class="w1" fill="#F6F8FB" d="M0,64 C240,104 480,20 720,52 C960,84 1200,110 1440,78 C1680,46 1920,8 2160,40 C2400,72 2640,104 2880,64 L2880,120 L0,120 Z"></path>
                <path class="w2" fill="#F6F8FB" d="M0,88 C240,56 480,96 720,88 C960,80 1200,38 1440,52 C1680,66 1920,100 2160,96 C2400,92 2640,58 2880,88 L2880,120 L0,120 Z"></path>
            </svg>
        </div>

        <a class="scroll-cue" href="#bei" aria-label="Teremka kwenye bei"><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></a>
    </section>

    <!-- ══ STATS ══ -->
    <div class="stats">
        <div class="stat-card reveal-up"><div class="num">24/7</div><div class="lbl" data-translate="stat_lbl1">Mfumo Unafanya Kazi</div></div>
        <div class="stat-card reveal-up"><div class="num" data-count="100" data-suffix="%">0%</div><div class="lbl" data-translate="stat_lbl2">Vocha za Kiotomatiki</div></div>
        <div class="stat-card reveal-up"><div class="num" data-count="3" data-suffix="+">0+</div><div class="lbl" data-translate="stat_lbl3">Njia za Malipo</div></div>
        <div class="stat-card reveal-up"><div class="num">Live</div><div class="lbl" data-translate="stat_lbl4">Ufuatiliaji wa Router</div></div>
        <div class="stat-card reveal-up"><div class="num" data-count="158" data-suffix="+">0+</div><div class="lbl" data-translate="stat_lbl5">Reseller Wanaotumia Sasa</div></div>
    </div>

    <!-- ══ FEATURES ══ -->
    <section class="section">
        <div class="section-head">
            <div class="eyebrow" data-translate="features_eyebrow">Vipengele</div>
            <h2 data-translate="features_h2">Kila Kitu Unachohitaji Kuendesha Biashara Yako</h2>
            <p data-translate="features_p">Mfumo mmoja unaokusaidia kuuza, kufuatilia na kudhibiti mtandao wako wa Wi-Fi bila usumbufu.</p>
        </div>
        <div class="features-grid">
            <div class="feature-card reveal-left">
                <div class="feature-icon g"><i class="fa-solid fa-bolt"></i></div>
                <h3 data-translate="feat1_h">Vocha za Haraka</h3>
                <p data-translate="feat1_p">Tengeneza na uuze vocha za Wi-Fi papo hapo, zikiwa zinasajiliwa moja kwa moja kwenye router yako ya MikroTik.</p>
            </div>
            <div class="feature-card reveal-up">
                <div class="feature-icon b"><i class="fa-solid fa-mobile-screen-button"></i></div>
                <h3 data-translate="feat2_h">Malipo ya Mtandao wa Simu</h3>
                <p data-translate="feat2_p">Wateja wanalipia kwa urahisi kupitia M-Pesa, Tigo Pesa, Airtel Money na huduma nyingine za pesa za simu.</p>
            </div>
            <div class="feature-card reveal-right">
                <div class="feature-icon o"><i class="fa-solid fa-chart-line"></i></div>
                <h3 data-translate="feat3_h">Takwimu za Mapato</h3>
                <p data-translate="feat3_p">Fuatilia mauzo, wateja hai, na hali ya malipo kwa muda halisi kupitia dashboard rahisi kuelewa.</p>
            </div>
            <div class="feature-card reveal-left">
                <div class="feature-icon g"><i class="fa-solid fa-tower-broadcast"></i></div>
                <h3 data-translate="feat4_h">Ufuatiliaji wa Router</h3>
                <p data-translate="feat4_p">Angalia hali ya station zako za MikroTik moja kwa moja — mtandaoni au chini — na upate taarifa mapema.</p>
            </div>
            <div class="feature-card reveal-up">
                <div class="feature-icon b"><i class="fa-solid fa-tags"></i></div>
                <h3 data-translate="feat5_h">Bei Zinazobadilika</h3>
                <p data-translate="feat5_p">Weka bei na speed za vifurushi vyako vya Siku, Wiki na Mwezi — badilisha wakati wowote unavyotaka.</p>
            </div>
            <div class="feature-card reveal-right">
                <div class="feature-icon o"><i class="fa-solid fa-shield-halved"></i></div>
                <h3 data-translate="feat6_h">Usalama wa Hali ya Juu</h3>
                <p data-translate="feat6_p">Ulinzi dhidi ya majaribio ya kubashiri vocha, akaunti tofauti kwa kila muuzaji (reseller), na taarifa salama za wateja.</p>
            </div>
        </div>
    </section>

    <!-- ══ DASHBOARD PREVIEW ══ -->
    <section class="section">
        <div class="section-head reveal-up">
            <div class="eyebrow" data-translate="preview_eyebrow">Muonekano wa Ndani</div>
            <h2 data-translate="preview_h2">Dashboard Inayokupa Udhibiti Kamili</h2>
            <p data-translate="preview_p">Fuatilia mapato, vocha, na hali ya router zako zote kwa dakika — bila kuhitaji ujuzi wa kiufundi.</p>
        </div>
        <div class="preview-wrap reveal-up">
            <div class="preview-topbar"><span></span><span></span><span></span></div>
            <div class="preview-stat-row">
                <div class="preview-stat"><div class="p-num">Tsh 486K</div><div class="p-lbl" data-translate="preview_lbl1">Mapato ya Leo</div></div>
                <div class="preview-stat"><div class="p-num">37</div><div class="p-lbl" data-translate="preview_lbl2">Vocha Zilizouzwa</div></div>
                <div class="preview-stat"><div class="p-num" data-translate="preview_online">Online</div><div class="p-lbl" data-translate="preview_lbl3">Hali ya Router</div></div>
            </div>
            <div class="preview-body">
                <div class="preview-chart">
                    <div class="bar" style="--h:35%"></div>
                    <div class="bar" style="--h:55%"></div>
                    <div class="bar" style="--h:40%"></div>
                    <div class="bar" style="--h:72%"></div>
                    <div class="bar" style="--h:50%"></div>
                    <div class="bar" style="--h:88%"></div>
                    <div class="bar" style="--h:65%"></div>
                </div>
                <div class="preview-list">
                    <div class="preview-row"><span class="code">TXN-A72F91</span><span class="ok">COMPLETED</span></div>
                    <div class="preview-row"><span class="code">TXN-B10C44</span><span class="ok">COMPLETED</span></div>
                    <div class="preview-row"><span class="code">TXN-D93E02</span><span class="ok">COMPLETED</span></div>
                    <div class="preview-row"><span class="code">TXN-F55A81</span><span class="ok">COMPLETED</span></div>
                </div>
            </div>
        </div>
    </section>

    <!-- ══ HOW IT WORKS ══ -->
    <section class="section">
        <div class="section-head">
            <div class="eyebrow" data-translate="how_eyebrow">Jinsi Inavyofanya Kazi</div>
            <h2 data-translate="how_h2">Hatua Nne Rahisi</h2>
        </div>
        <div class="steps">
            <div class="step-card reveal-left">
                <div class="step-num">1</div>
                <h4 data-translate="step1_h">Mteja Anachagua Kifurushi</h4>
                <p data-translate="step1_p">Anaunganisha na Wi-Fi na kuchagua kifurushi cha Siku, Wiki au Mwezi kwenye ukurasa wa malipo.</p>
            </div>
            <div class="step-card reveal-up">
                <div class="step-num">2</div>
                <h4 data-translate="step2_h">Analipa kwa Simu</h4>
                <p data-translate="step2_p">Analipa kupitia M-Pesa, Airtel Money au mtandao mwingine wa pesa za simu aliopo nao.</p>
            </div>
            <div class="step-card reveal-up">
                <div class="step-num">3</div>
                <h4 data-translate="step3_h">Vocha Inatengenezwa</h4>
                <p data-translate="step3_p">Mfumo unatengeneza vocha kiotomatiki na kuiunganisha na router yako ya MikroTik.</p>
            </div>
            <div class="step-card reveal-right">
                <div class="step-num">4</div>
                <h4 data-translate="step4_h">Anaunganishwa Papo Hapo</h4>
                <p data-translate="step4_p">Mteja anaingia mtandaoni moja kwa moja bila kusubiri — huduma inaanza mara moja.</p>
            </div>
        </div>
    </section>

    <!-- ══ PRICING / SUBSCRIPTION PLANS ══ -->
    <section class="section" id="bei">
        <div class="section-head">
            <div class="eyebrow" data-translate="pricing_eyebrow">Bei</div>
            <h2 data-translate="pricing_h2">Chagua Mpango Unaokufaa</h2>
            <p data-translate="pricing_p">Kila mpango una trial ya siku 7 bila malipo - jaribu mfumo kabla ya kulipa.</p>
        </div>
        <div class="pricing-note-wrap">
            <div class="pricing-note"><i class="fa-solid fa-gift"></i> <span data-translate="pricing_trial_note">Trial ya Siku 7 Bila Malipo kwa Kila Mpango</span></div>
        </div>
        <div class="pricing-grid">
            <?php
            $reveal_classes = ['reveal-left', 'reveal-up', 'reveal-right'];
            $jumla_plans = count($plans_landing);
            foreach ($plans_landing as $i => $plan):
                $ni_featured = ($jumla_plans === 3 && $i === 1); // kadi ya kati (bei ya wastani)
                $ni_mwisho   = ($i === $jumla_plans - 1);
                $reveal      = $reveal_classes[$i] ?? 'reveal-up';
                $routers_n   = (int)$plan['max_routers'];
            ?>
            <div class="price-card <?php echo $ni_featured ? 'featured' : ''; ?> <?php echo $reveal; ?>">
                <?php if ($ni_featured): ?>
                    <span class="price-popular" data-translate="price_popular_tag">Maarufu Zaidi</span>
                <?php endif; ?>
                <div class="price-plan-name"><?php echo htmlspecialchars($plan['plan_name']); ?></div>
                <div class="price-amount">Tsh <?php echo number_format($plan['price']); ?><span data-translate="price_per_year">/mwaka</span></div>
                <div class="price-billed"><?php echo $routers_n; ?> Router<?php echo $routers_n > 1 ? 's' : ''; ?></div>
                <ul class="price-features">
                    <li><i class="fa-solid fa-check"></i> <span
                        data-translate="<?php echo $routers_n > 1 ? 'price_feat_routers_p' : 'price_feat_routers_s'; ?>"
                        data-n="<?php echo $routers_n; ?>"><?php echo $routers_n > 1
                            ? "Routers {$routers_n} za MikroTik"
                            : "Router {$routers_n} ya MikroTik"; ?></span></li>
                    <li><i class="fa-solid fa-check"></i> <span data-translate="price_feat_vouchers">Vocha zisizo na kikomo</span></li>
                    <?php if ($routers_n > 1): ?>
                        <li><i class="fa-solid fa-check"></i> <span data-translate="price_feat_switch">Badilisha kati ya routers kwa kubonyeza</span></li>
                        <li><i class="fa-solid fa-check"></i> <span data-translate="price_feat_perrouter">Bei tofauti kwa kila router</span></li>
                    <?php else: ?>
                        <li><i class="fa-solid fa-check"></i> <span data-translate="price_feat_dashboard">Dashboard kamili ya mauzo</span></li>
                        <li><i class="fa-solid fa-check"></i> <span data-translate="price_feat_payments">Malipo ya mtandao wa simu</span></li>
                    <?php endif; ?>
                    <li><i class="fa-solid fa-check"></i> <span data-translate="<?php echo $ni_mwisho ? 'price_feat_priority' : 'price_feat_support'; ?>"><?php echo $ni_mwisho ? 'Kipaumbele cha Msaada' : 'Msaada wa Haraka'; ?></span></li>
                </ul>
                <a href="index.php#signup" class="btn <?php echo $ni_featured ? 'btn-primary' : 'btn-outline'; ?>"><i class="fa-solid fa-gift"></i> <span data-translate="price_btn_trial">Anza Trial ya Siku 7</span></a>
            </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ══ PAYMENT METHODS (logo zinazotembea) ══ -->
    <div class="pay-strip reveal-up">
        <p class="pay-label" data-translate="pay_label">Tunakubali Malipo Kupitia</p>
        <div class="logo-za-simu">
            <div class="logo-slide">
                <img src="mixx.PNG" alt="Mixx by Yas">
                <img src="halopesa.png" alt="HaloPesa">
                <img src="Airtel-Money.png" alt="Airtel Money">
                <img src="m-pesa.png" alt="M-Pesa">
                <img src="mixx.PNG" alt="Mixx by Yas">
                <img src="halopesa.png" alt="HaloPesa">
                <img src="Airtel-Money.png" alt="Airtel Money">
                <img src="m-pesa.png" alt="M-Pesa">
                <img src="mixx.PNG" alt="Mixx by Yas">
                <img src="halopesa.png" alt="HaloPesa">
                <img src="Airtel-Money.png" alt="Airtel Money">
                <img src="m-pesa.png" alt="M-Pesa">
                <img src="mixx.PNG" alt="Mixx by Yas">
                <img src="halopesa.png" alt="HaloPesa">
                <img src="Airtel-Money.png" alt="Airtel Money">
                <img src="m-pesa.png" alt="M-Pesa">
            </div>
        </div>
    </div>

    <!-- ══ TRUST BADGES ══ -->
    <div class="trust-strip reveal-up">
        <div class="trust-item"><i class="fa-solid fa-certificate"></i> <span data-translate="trust1">Biashara Iliyosajiliwa Rasmi</span></div>
        <div class="trust-item"><i class="fa-solid fa-lock"></i> <span data-translate="trust2">Malipo Salama na Yaliyofichwa</span></div>
        <div class="trust-item"><i class="fa-solid fa-headset"></i> <span data-translate="trust3">Msaada wa Haraka</span></div>
        <div class="trust-item"><i class="fa-solid fa-clock-rotate-left"></i> <span data-translate="trust4">Mfumo wa Muda Halisi</span></div>
    </div>

    <!-- ══ MAWASILIANO NA MAHALI TULIPO ══ -->
    <section class="section">
        <div class="section-head">
            <div class="eyebrow" data-translate="contact_eyebrow">Wasiliana Nasi</div>
            <h2 data-translate="contact_h2">Tuko Tayari Kukusaidia</h2>
            <p data-translate="contact_p">Una swali au unahitaji msaada wa kuanzisha akaunti yako? Tupigie au tutembelee.</p>
        </div>
        <div class="contact-grid">
            <div class="contact-info reveal-left">
                <div class="contact-row">
                    <div class="c-icon"><i class="fa-solid fa-phone"></i></div>
                    <div class="c-text">
                        <div class="c-lbl" data-translate="c_lbl_phone">Simu / WhatsApp</div>
                        <a href="tel:+255777360300">+255 777 360 300</a>
                    </div>
                </div>
                <div class="contact-row">
                    <div class="c-icon"><i class="fa-brands fa-whatsapp"></i></div>
                    <div class="c-text">
                        <div class="c-lbl" data-translate="c_lbl_whatsapp">Tuandikie WhatsApp</div>
                        <a href="https://wa.me/255777360300" target="_blank" rel="noopener" data-translate="c_whatsapp_btn">Bofya Kuzungumza</a>
                    </div>
                </div>
                <div class="contact-row">
                    <div class="c-icon"><i class="fa-solid fa-envelope"></i></div>
                    <div class="c-text">
                        <div class="c-lbl" data-translate="c_lbl_email">Barua Pepe</div>
                        <a href="mailto:tech5gwifi@gmail.com">tech5gwifi@gmail.com</a>
                    </div>
                </div>
                <div class="contact-row">
                    <div class="c-icon"><i class="fa-solid fa-location-dot"></i></div>
                    <div class="c-text">
                        <div class="c-lbl" data-translate="c_lbl_location">Mahali Tulipo</div>
                        <span>Tech 5G Headquarter, Zanzibar</span>
                    </div>
                </div>
            </div>
            <div class="map-wrap reveal-right">
                <iframe
                    src="https://maps.google.com/maps?q=-6.161942,39.215844(Tech%205G%20Headquarter)&z=17&ie=UTF8&iwloc=&output=embed"
                    width="100%" height="100%" style="border:0;min-height:280px"
                    allowfullscreen="" loading="lazy"
                    referrerpolicy="no-referrer-when-downgrade"
                    title="Tech 5G Headquarter - Zanzibar">
                </iframe>
                <a href="https://maps.app.goo.gl/poxL4wo2CJAkjuPu7"
                   target="_blank" rel="noopener" class="map-fallback">
                    <i class="fa-solid fa-up-right-from-square"></i> <span data-translate="map_fallback">Fungua kwenye Google Maps</span>
                </a>
            </div>
        </div>
    </section>

    <!-- ══ MASWALI YANAYOULIZWA MARA KWA MARA (FAQ) ══ -->
    <section class="section">
        <div class="section-head">
            <div class="eyebrow" data-translate="faq_eyebrow">Maswali</div>
            <h2 data-translate="faq_h2">Maswali Yanayoulizwa Mara kwa Mara</h2>
        </div>
        <div class="faq-wrap">
            <div class="faq-item reveal-left">
                <div class="faq-q" onclick="toggleFaq(this)">
                    <span data-translate="faqQ1">Inachukua muda gani kuanzisha akaunti?</span>
                    <i class="fa-solid fa-plus"></i>
                </div>
                <div class="faq-a"><p data-translate="faqA1">Baada ya kujisajili na kuweka bei za vifurushi vyako, akaunti yako iko tayari kutumika mara moja — hakuna kusubiri.</p></div>
            </div>
            <div class="faq-item reveal-right">
                <div class="faq-q" onclick="toggleFaq(this)">
                    <span data-translate="faqQ2">Je, ninaweza kutumia mitandao yote ya pesa za simu?</span>
                    <i class="fa-solid fa-plus"></i>
                </div>
                <div class="faq-a"><p data-translate="faqA2">Ndiyo. Mfumo unakubali M-Pesa (Vodacom), Airtel Money, Tigo Pesa, na Halotel — wateja wako wanaweza kulipa kwa mtandao wowote wanaotumia.</p></div>
            </div>
            <div class="faq-item reveal-left">
                <div class="faq-q" onclick="toggleFaq(this)">
                    <span data-translate="faqQ3">Nini kinatokea kama mteja amelipa lakini hakupata vocha?</span>
                    <i class="fa-solid fa-plus"></i>
                </div>
                <div class="faq-a"><p data-translate="faqA3">Dashboard yako ina ukurasa maalum wa "Hali za Malipo" unaokuruhusu kutafuta malipo yaliyokwama na kuyakamilisha kwa kubonyeza kitufe kimoja.</p></div>
            </div>
            <div class="faq-item reveal-right">
                <div class="faq-q" onclick="toggleFaq(this)">
                    <span data-translate="faqQ4">Je, ninaweza kubadilisha bei na speed za vifurushi baadaye?</span>
                    <i class="fa-solid fa-plus"></i>
                </div>
                <div class="faq-a"><p data-translate="faqA4">Ndiyo, unaweza kubadilisha bei, siku, na speed za vifurushi vyako wakati wowote kupitia Mipangilio kwenye dashboard yako.</p></div>
            </div>
            <div class="faq-item reveal-left">
                <div class="faq-q" onclick="toggleFaq(this)">
                    <span data-translate="faqQ5">Je, taarifa za wateja wangu ziko salama?</span>
                    <i class="fa-solid fa-plus"></i>
                </div>
                <div class="faq-a"><p data-translate="faqA5">Ndiyo. Mfumo unatumia usalama wa hali ya juu kulinda taarifa za malipo na akaunti — kila muuzaji (reseller) anaona taarifa za wateja wake pekee.</p></div>
            </div>
        </div>
    </section>

    <!-- ══ FINAL CTA: USIKU ZANZIBAR (beach5.jpg) ══
         Picha ya pili inafunga ukurasa jinsi ya kwanza ilivyouanzisha.
         Scrim hapa ni nzito zaidi (.86) kwa sababu picha ina taa za
         rangi ya dhahabu zenye mwangaza mkali. -->
    <section class="cta-section reveal-up">
        <div class="cta-media" aria-hidden="true">
            <img src="beach5.jpg" alt="" loading="lazy" decoding="async">
            <div class="cta-scrim"></div>
        </div>
        <div class="cta-eyebrow"><i class="fa-solid fa-moon"></i> <span data-translate="cta_eyebrow">Mfumo Haulali</span></div>
        <h2 data-translate="cta_h2">Uko Tayari Kuanza?</h2>
        <p data-translate="cta_p">Fungua akaunti yako ya muuzaji (reseller) leo na uanze kuuza vocha za Wi-Fi kwa dakika chache.</p>
        <div class="hero-actions">
            <a href="index.php#signup" class="btn btn-primary"><i class="fa-solid fa-user-plus"></i> <span data-translate="cta_btn_signup">Jisajili Sasa</span></a>
            <a href="index.php" class="btn btn-outline"><i class="fa-solid fa-right-to-bracket"></i> <span data-translate="cta_btn_login">Nina Akaunti Tayari</span></a>
        </div>
    </section>

    <footer class="footer">© <?php echo date('Y'); ?> Tech 5G Wi-Fi Billing System &nbsp;·&nbsp; <span data-translate="footer_rights">Haki zote zimehifadhiwa</span></footer>

</div>

<a href="https://wa.me/255777360300" target="_blank" rel="noopener" class="whatsapp-float" title="Tuandikie WhatsApp">
    <i class="fa-brands fa-whatsapp"></i>
</a>

<script>
// ══ Scroll-reveal na animation ya mfululizo (staggered) ══
// Kila elementi yenye class reveal-left/right/up inaonekana taratibu
// inapoingia kwenye screen wakati mtumiaji anaskroli chini.
(function(){
    const els = document.querySelectorAll('.reveal-left, .reveal-right, .reveal-up');

    // Delay ya mfululizo ndani ya kundi moja (mfano features-grid) kwa mpangilio wa DOM
    const containers = document.querySelectorAll('.features-grid, .steps, .stats, .faq-wrap');
    containers.forEach(container => {
        const items = container.querySelectorAll('.reveal-left, .reveal-right, .reveal-up');
        items.forEach((item, i) => {
            item.style.animationDelay = (i * 0.12) + 's';
        });
    });

    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.classList.add('in-view');
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });

    els.forEach(el => observer.observe(el));

    // ══ Namba zinazojihesabu (count-up) kwenye sehemu ya STATS ══
    function hesabuNamba(el) {
        const target = parseInt(el.getAttribute('data-count'), 10);
        const suffix = el.getAttribute('data-suffix') || '';
        const muda = 1400; // milisekunde
        const anzo = performance.now();

        function tick(sasa) {
            const p = Math.min((sasa - anzo) / muda, 1);
            const rahisishwa = 1 - Math.pow(1 - p, 3); // ease-out cubic
            const thamani = Math.round(target * rahisishwa);
            el.textContent = thamani + suffix;
            if (p < 1) requestAnimationFrame(tick);
        }
        requestAnimationFrame(tick);
    }

    const nambaObserver = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                hesabuNamba(entry.target);
                nambaObserver.unobserve(entry.target);
            }
        });
    }, { threshold: 0.4 });

    document.querySelectorAll('.num[data-count]').forEach(el => nambaObserver.observe(el));
})();

// ══ FAQ accordion ══
// ══ Nav: uwazi juu ya picha, nyeupe ikishuka ══
// Bila hii maandishi meupe ya nav yangekaa juu ya ukurasa mweupe
// mara tu mtu anaposhuka chini ya hero.
(function(){
    const nav = document.querySelector('.nav');
    if (!nav) return;
    let ticking = false;
    function sasisha(){
        nav.classList.toggle('scrolled', window.scrollY > 60);
        ticking = false;
    }
    window.addEventListener('scroll', function(){
        if (!ticking) { window.requestAnimationFrame(sasisha); ticking = true; }
    }, { passive: true });
    sasisha();
})();

// ══ Mwangaza unaofuata kipanya kwenye kadi ══
// Inaweka --mx/--my ambazo CSS inazitumia kwenye radial-gradient.
// Inarukwa kabisa kwa wanaotumia kugusa au waliozima mwendo.
(function(){
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    if (!window.matchMedia('(hover: hover)').matches) return;
    document.querySelectorAll('.feature-card').forEach(function(card){
        card.addEventListener('pointermove', function(e){
            const r = card.getBoundingClientRect();
            card.style.setProperty('--mx', (e.clientX - r.left) + 'px');
            card.style.setProperty('--my', (e.clientY - r.top)  + 'px');
        });
    });
})();

function toggleFaq(qEl) {
    const item = qEl.closest('.faq-item');
    const wasOpen = item.classList.contains('open');
    document.querySelectorAll('.faq-item.open').forEach(i => i.classList.remove('open'));
    if (!wasOpen) item.classList.add('open');
}

// ══ LUGHA MBILI (SWAHILI / ENGLISH) ══
const tafsiri = {
    sw: {
        nav_ingia: "Ingia", nav_jisajili: "Jisajili",
        hero_badge: "Mfumo Rasmi wa Malipo ya Wi-Fi Tanzania",
        hero_h1_pre: "Simamia Vocha na Malipo ya Wi-Fi Yako",
        hero_h1_span: "Kwa Urahisi",
        hero_p: "Tech 5G Wi-Fi ni mfumo kamili wa kusimamia hotspot za Wi-Fi — kutengeneza vocha kiotomatiki, kupokea malipo kupitia Mixx by yas, Hao Pesa na mitandao mingine ya simu, kufuatilia mapato, na kudhibiti wateja wote sehemu moja.",
        hero_btn_login: "Ingia Kwenye Akaunti", hero_btn_signup: "Fungua Akaunti Mpya",
        stat_lbl1: "Mfumo Unafanya Kazi", stat_lbl2: "Vocha za Kiotomatiki", stat_lbl3: "Njia za Malipo",
        stat_lbl4: "Ufuatiliaji wa Router", stat_lbl5: "Reseller Wanaotumia Sasa",
        features_eyebrow: "Vipengele", features_h2: "Kila Kitu Unachohitaji Kuendesha Biashara Yako",
        features_p: "Mfumo mmoja unaokusaidia kuuza, kufuatilia na kudhibiti mtandao wako wa Wi-Fi bila usumbufu.",
        feat1_h: "Vocha za Haraka", feat1_p: "Tengeneza na uuze vocha za Wi-Fi papo hapo, zikiwa zinasajiliwa moja kwa moja kwenye router yako ya MikroTik.",
        feat2_h: "Malipo ya Mtandao wa Simu", feat2_p: "Wateja wanalipia kwa urahisi kupitia M-Pesa, Tigo Pesa, Airtel Money na huduma nyingine za pesa za simu.",
        feat3_h: "Takwimu za Mapato", feat3_p: "Fuatilia mauzo, wateja hai, na hali ya malipo kwa muda halisi kupitia dashboard rahisi kuelewa.",
        feat4_h: "Ufuatiliaji wa Router", feat4_p: "Angalia hali ya station zako za MikroTik moja kwa moja — mtandaoni au chini — na upate taarifa mapema.",
        feat5_h: "Bei Zinazobadilika", feat5_p: "Weka bei na speed za vifurushi vyako vya Siku, Wiki na Mwezi — badilisha wakati wowote unavyotaka.",
        feat6_h: "Usalama wa Hali ya Juu", feat6_p: "Ulinzi dhidi ya majaribio ya kubashiri vocha, akaunti tofauti kwa kila muuzaji (reseller), na taarifa salama za wateja.",
        preview_eyebrow: "Muonekano wa Ndani", preview_h2: "Dashboard Inayokupa Udhibiti Kamili",
        preview_p: "Fuatilia mapato, vocha, na hali ya router zako zote kwa dakika — bila kuhitaji ujuzi wa kiufundi.",
        preview_lbl1: "Mapato ya Leo", preview_lbl2: "Vocha Zilizouzwa", preview_lbl3: "Hali ya Router", preview_online: "Online",
        how_eyebrow: "Jinsi Inavyofanya Kazi", how_h2: "Hatua Nne Rahisi",
        step1_h: "Mteja Anachagua Kifurushi", step1_p: "Anaunganisha na Wi-Fi na kuchagua kifurushi cha Siku, Wiki au Mwezi kwenye ukurasa wa malipo.",
        step2_h: "Analipa kwa Simu", step2_p: "Analipa kupitia M-Pesa, Airtel Money au mtandao mwingine wa pesa za simu aliopo nao.",
        step3_h: "Vocha Inatengenezwa", step3_p: "Mfumo unatengeneza vocha kiotomatiki na kuiunganisha na router yako ya MikroTik.",
        step4_h: "Anaunganishwa Papo Hapo", step4_p: "Mteja anaingia mtandaoni moja kwa moja bila kusubiri — huduma inaanza mara moja.",
        hero_meta1: "Trial ya siku 7 bila malipo", hero_meta2: "Hakuna kadi ya benki",
        hero_meta3: "Imejengwa Zanzibar", cta_eyebrow: "Mfumo Haulali",
        pay_label: "Tunakubali Malipo Kupitia",
        trust1: "Biashara Iliyosajiliwa Rasmi", trust2: "Malipo Salama na Yaliyofichwa",
        trust3: "Msaada wa Haraka", trust4: "Mfumo wa Muda Halisi",
        contact_eyebrow: "Wasiliana Nasi", contact_h2: "Tuko Tayari Kukusaidia",
        contact_p: "Una swali au unahitaji msaada wa kuanzisha akaunti yako? Tupigie au tutembelee.",
        c_lbl_phone: "Simu / WhatsApp", c_lbl_whatsapp: "Tuandikie WhatsApp", c_whatsapp_btn: "Bofya Kuzungumza",
        c_lbl_email: "Barua Pepe", c_lbl_location: "Mahali Tulipo", map_fallback: "Fungua kwenye Google Maps",
        faq_eyebrow: "Maswali", faq_h2: "Maswali Yanayoulizwa Mara kwa Mara",
        faqQ1: "Inachukua muda gani kuanzisha akaunti?",
        faqA1: "Baada ya kujisajili na kuweka bei za vifurushi vyako, akaunti yako iko tayari kutumika mara moja — hakuna kusubiri.",
        faqQ2: "Je, ninaweza kutumia mitandao yote ya pesa za simu?",
        faqA2: "Ndiyo. Mfumo unakubali M-Pesa (Vodacom), Airtel Money, Tigo Pesa, na Halotel — wateja wako wanaweza kulipa kwa mtandao wowote wanaotumia.",
        faqQ3: "Nini kinatokea kama mteja amelipa lakini hakupata vocha?",
        faqA3: "Dashboard yako ina ukurasa maalum wa \"Hali za Malipo\" unaokuruhusu kutafuta malipo yaliyokwama na kuyakamilisha kwa kubonyeza kitufe kimoja.",
        faqQ4: "Je, ninaweza kubadilisha bei na speed za vifurushi baadaye?",
        faqA4: "Ndiyo, unaweza kubadilisha bei, siku, na speed za vifurushi vyako wakati wowote kupitia Mipangilio kwenye dashboard yako.",
        faqQ5: "Je, taarifa za wateja wangu ziko salama?",
        faqA5: "Ndiyo. Mfumo unatumia usalama wa hali ya juu kulinda taarifa za malipo na akaunti — kila muuzaji (reseller) anaona taarifa za wateja wake pekee.",
        cta_h2: "Uko Tayari Kuanza?", cta_p: "Fungua akaunti yako ya muuzaji (reseller) leo na uanze kuuza vocha za Wi-Fi kwa dakika chache.",
        cta_btn_signup: "Jisajili Sasa", cta_btn_login: "Nina Akaunti Tayari",
        pricing_eyebrow: "Bei", pricing_h2: "Chagua Mpango Unaokufaa",
        pricing_p: "Kila mpango una trial ya siku 7 bila malipo - jaribu mfumo kabla ya kulipa.",
        pricing_trial_note: "Trial ya Siku 7 Bila Malipo kwa Kila Mpango",
        price_per_year: "/mwaka",
        price_solo_billed: "Router 1", price_pro_billed: "Routers 3", price_max_billed: "Routers 10",
        price_popular_tag: "Maarufu Zaidi",
        price_feat_routers_s: "Router {n} ya MikroTik", price_feat_routers_p: "Routers {n} za MikroTik",
        price_feat_vouchers: "Vocha zisizo na kikomo", price_feat_dashboard: "Dashboard kamili ya mauzo",
        price_feat_payments: "Malipo ya mtandao wa simu", price_feat_support: "Msaada wa Haraka",
        price_feat_switch: "Badilisha kati ya routers kwa kubonyeza", price_feat_perrouter: "Bei tofauti kwa kila router",
        price_feat_priority: "Kipaumbele cha Msaada", price_btn_trial: "Anza Trial ya Siku 7",
        footer_rights: "Haki zote zimehifadhiwa"
    },
    en: {
        nav_ingia: "Login", nav_jisajili: "Sign Up",
        hero_badge: "Official Wi-Fi Billing System in Tanzania",
        hero_h1_pre: "Manage Your Wi-Fi Vouchers and Payments",
        hero_h1_span: "In Easy Way",
        hero_p: "Tech 5G Wi-Fi is a complete hotspot management system — generate vouchers automatically, receive payments via Mixx by yas, Halo Pesa and other mobile networks, track revenue, and manage all your customers in one place.",
        hero_btn_login: "Login to Your Account", hero_btn_signup: "Create New Account",
        stat_lbl1: "System Always Online", stat_lbl2: "Automatic Vouchers", stat_lbl3: "Payment Methods",
        stat_lbl4: "Router Monitoring", stat_lbl5: "Active Resellers",
        features_eyebrow: "Features", features_h2: "Everything You Need to Run Your Business",
        features_p: "One system to help you sell, track, and manage your Wi-Fi network without hassle.",
        feat1_h: "Instant Vouchers", feat1_p: "Generate and sell Wi-Fi vouchers instantly, automatically registered on your MikroTik router.",
        feat2_h: "Mobile Money Payments", feat2_p: "Customers pay easily via M-Pesa, Tigo Pesa, Airtel Money and other mobile money services.",
        feat3_h: "Revenue Analytics", feat3_p: "Track sales, active customers, and payment status in real time through an easy-to-understand dashboard.",
        feat4_h: "Router Monitoring", feat4_p: "Check the status of your MikroTik stations instantly — online or offline — and get early alerts.",
        feat5_h: "Flexible Pricing", feat5_p: "Set prices and speeds for your Daily, Weekly, and Monthly packages — change them anytime you want.",
        feat6_h: "Advanced Security", feat6_p: "Protection against voucher brute-force attempts, separate accounts per reseller, and secure customer data.",
        preview_eyebrow: "Behind the Scenes", preview_h2: "A Dashboard That Gives You Full Control",
        preview_p: "Track revenue, vouchers, and the status of all your routers in seconds — no technical skills required.",
        preview_lbl1: "Today's Revenue", preview_lbl2: "Vouchers Sold", preview_lbl3: "Router Status", preview_online: "Online",
        how_eyebrow: "How It Works", how_h2: "Four Simple Steps",
        step1_h: "Customer Selects a Package", step1_p: "Connects to the Wi-Fi and selects a Daily, Weekly, or Monthly package on the payment page.",
        step2_h: "Pays via Mobile Money", step2_p: "Pays through M-Pesa, Airtel Money, or any other mobile money network they use.",
        step3_h: "Voucher is Generated", step3_p: "The system automatically generates a voucher and registers it on your MikroTik router.",
        step4_h: "Instantly Connected", step4_p: "The customer gets online right away without waiting — service starts immediately.",
        hero_meta1: "7-day free trial", hero_meta2: "No bank card needed",
        hero_meta3: "Built in Zanzibar", cta_eyebrow: "The System Never Sleeps",
        pay_label: "We Accept Payments Via",
        trust1: "Officially Registered Business", trust2: "Secure & Encrypted Payments",
        trust3: "Fast Support", trust4: "Real-Time System",
        contact_eyebrow: "Contact Us", contact_h2: "We're Ready to Help",
        contact_p: "Have a question or need help setting up your account? Call us or visit.",
        c_lbl_phone: "Phone / WhatsApp", c_lbl_whatsapp: "Message Us on WhatsApp", c_whatsapp_btn: "Tap to Chat",
        c_lbl_email: "Email", c_lbl_location: "Our Location", map_fallback: "Open in Google Maps",
        faq_eyebrow: "FAQ", faq_h2: "Frequently Asked Questions",
        faqQ1: "How long does it take to set up an account?",
        faqA1: "After signing up and setting your package prices, your account is ready to use immediately — no waiting.",
        faqQ2: "Can I use all mobile money networks?",
        faqA2: "Yes. The system accepts M-Pesa (Vodacom), Airtel Money, Tigo Pesa, and Halotel — your customers can pay with whichever network they use.",
        faqQ3: "What happens if a customer paid but didn't receive a voucher?",
        faqA3: "Your dashboard has a dedicated \"Payment Status\" page that lets you find stuck payments and complete them with one click.",
        faqQ4: "Can I change package prices and speeds later?",
        faqA4: "Yes, you can change the price, duration, and speed of your packages anytime through Settings on your dashboard.",
        faqQ5: "Is my customers' data safe?",
        faqA5: "Yes. The system uses advanced security to protect payment and account data — each reseller only sees their own customers' information.",
        cta_h2: "Ready to Get Started?", cta_p: "Create your reseller account today and start selling Wi-Fi vouchers in minutes.",
        cta_btn_signup: "Sign Up Now", cta_btn_login: "I Already Have an Account",
        pricing_eyebrow: "Pricing", pricing_h2: "Choose the Plan That Fits You",
        pricing_p: "Every plan includes a 7-day free trial - try the system before you pay.",
        pricing_trial_note: "7-Day Free Trial on Every Plan",
        price_per_year: "/year",
        price_solo_billed: "1 Router", price_pro_billed: "3 Routers", price_max_billed: "10 Routers",
        price_popular_tag: "Most Popular",
        price_feat_routers_s: "{n} MikroTik Router", price_feat_routers_p: "{n} MikroTik Routers",
        price_feat_vouchers: "Unlimited vouchers", price_feat_dashboard: "Full sales dashboard",
        price_feat_payments: "Mobile money payments", price_feat_support: "Fast support",
        price_feat_switch: "Switch between routers with one click", price_feat_perrouter: "Different pricing per router",
        price_feat_priority: "Priority support", price_btn_trial: "Start 7-Day Trial",
        footer_rights: "All rights reserved"
    }
};

function badilishaLugha(lugha) {
    document.querySelectorAll('[data-translate]').forEach(el => {
        const key = el.getAttribute('data-translate');
        let txt = tafsiri[lugha][key];
        if (!txt) return;
        // Idadi ya routers inatoka kwenye database, hivyo maandishi yana
        // nafasi ya {n}. Bila hii mstari huo ungebaki Kiswahili daima.
        const n = el.getAttribute('data-n');
        if (n !== null) txt = txt.replace('{n}', n);
        el.textContent = txt;
    });
    document.getElementById('btn-lang-sw').classList.toggle('active', lugha === 'sw');
    document.getElementById('btn-lang-en').classList.toggle('active', lugha === 'en');
    document.documentElement.setAttribute('lang', lugha);
    try { localStorage.setItem('tsg_lugha', lugha); } catch(e) {}
}

// Rudisha lugha aliyochagua mtumiaji hapo awali (kama browser inaruhusu localStorage)
(function(){
    try {
        const saved = localStorage.getItem('tsg_lugha');
        if (saved === 'en') badilishaLugha('en');
    } catch(e) {}
})();
</script>
</body>
</html>