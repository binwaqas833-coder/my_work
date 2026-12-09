<?php
/**
 * ppp_ui.php
 * -------------------------------------------------------------
 * Kichwa na mitindo inayoshirikiwa na kurasa zote za PPPoE.
 * Imetolewa hapa ili kurasa tatu zisiwe na nakala tatu za CSS
 * ileile - ikibadilika mahali hapa, zote zinabadilika.
 *
 * h() pia ipo hapa kwa sababu kila ukurasa unaihitaji.
 * -------------------------------------------------------------
 */
if (!function_exists('h')) {
    function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

/** Siku zilizobaki, au null kama hana mwisho wa malipo. */
if (!function_exists('sikuZilizobaki')) {
    function sikuZilizobaki(?string $paid_until): ?int
    {
        if ($paid_until === null || $paid_until === '') return null;
        $ts = strtotime($paid_until);
        if ($ts === false) return null;
        return (int) floor(($ts - time()) / 86400);
    }
}

const PPP_MZUNGUKO_SW = [
    'daily' => 'kila siku', 'weekly' => 'kila wiki', 'monthly' => 'kila mwezi',
    'quarterly' => 'robo mwaka', 'biannual' => 'nusu mwaka', 'annual' => 'mwaka',
    'custom' => 'maalum',
];

/** Beji ya hali ya mteja: [class, ikoni, lebo]. */
function pppBejiYaHali(string $hali): array
{
    return [
        'active'    => ['p-active', 'circle-check', 'Hai'],
        'suspended' => ['p-susp',   'pause',        'Amesimama'],
        'disabled'  => ['p-dis',    'ban',          'Amezimwa'],
        'expired'   => ['p-exp',    'clock',        'Muda umeisha'],
    ][$hali] ?? ['p-dis', 'question', $hali];
}

function pppHead(string $kichwa): void
{
?>
<!DOCTYPE html>
<html lang="sw">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($kichwa) ?> · Tech 5G Wi-Fi</title>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<link rel="icon" type="image/png" sizes="32x32" href="favicon-32.png">
<link rel="apple-touch-icon" sizes="192x192" href="favicon-192.png">
<link rel="preload" as="image" href="beach5.jpg">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Space+Mono:wght@400;700&family=Syne:wght@400;600;700;800&family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
    :root{
        --surface: rgba(255,255,255,0.18);
        --surface2: rgba(255,255,255,0.10);
        --border: rgba(255,255,255,0.35);
        --border2: rgba(255,255,255,0.20);
        --accent: #07f793;
        --accent2: #3fc7fd;
        --accent3: #ff6b35;
        --text: #fff;
        --text-dim: rgba(255,255,255,0.65);
        --text-muted: rgba(255,255,255,0.40);
        --red: #ff3d57;
        --radius: 14px;
        --blur: blur(18px);
    }
    *{box-sizing:border-box;margin:0;padding:0;}
    body{
        font-family:'DM Sans',sans-serif;
        background-color:#0d1b17;
        background-image:linear-gradient(rgba(0,0,0,0.5),rgba(0,0,0,0.5)),url(beach5.jpg);
        background-size:cover; background-position:center; background-attachment:fixed;
        color:var(--text); min-height:100vh; padding:26px 16px;
    }
    body::before{content:'';position:fixed;inset:0;background:rgba(0,0,0,0.30);
        pointer-events:none;z-index:0;}
    .wrap{max-width:1000px;margin:0 auto;width:100%;position:relative;z-index:1;}
    .card{
        background:var(--surface); backdrop-filter:var(--blur);
        -webkit-backdrop-filter:var(--blur); border:1px solid var(--border2);
        border-radius:var(--radius); padding:20px 24px; margin-bottom:20px;
    }
    .head{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;}
    h1{font-family:'Syne',sans-serif;font-size:1.5rem;font-weight:800;letter-spacing:-.02em;}
    h1 i{color:var(--accent);margin-right:8px;}
    .sub{color:var(--text-dim);font-size:.85rem;margin-top:4px;}
    .btn{
        display:inline-flex;align-items:center;gap:7px;font-family:'DM Sans',sans-serif;
        font-size:.85rem;font-weight:600;padding:9px 16px;border-radius:10px;
        border:1px solid var(--border);background:var(--surface2);color:var(--text);
        cursor:pointer;text-decoration:none;transition:.16s;
    }
    .btn:hover{background:var(--surface);transform:translateY(-1px);}
    .btn-main{background:var(--accent);border-color:var(--accent);color:#04281b;}
    .btn-main:hover{background:#0affa0;}
    .btn-sm{padding:6px 11px;font-size:.78rem;}
    .btn-red{border-color:rgba(255,61,87,.55);color:#ffc2cb;}
    .btn-red:hover{background:rgba(255,61,87,.18);}

    .stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:12px;}
    .stat{
        background:var(--surface2);border:1px solid var(--border2);
        border-radius:11px;padding:13px 15px;
    }
    .stat .n{font-family:'Space Mono',monospace;font-size:1.5rem;font-weight:700;line-height:1;}
    .stat .l{color:var(--text-dim);font-size:.72rem;text-transform:uppercase;
        letter-spacing:.07em;margin-top:6px;}
    .stat.warn .n{color:var(--accent3);}
    .stat.bad  .n{color:var(--red);}
    .stat.good .n{color:var(--accent);}

    table{width:100%;border-collapse:collapse;font-size:.86rem;}
    th{
        text-align:left;padding:9px 10px;color:var(--text-dim);font-size:.7rem;
        text-transform:uppercase;letter-spacing:.07em;font-weight:600;
        border-bottom:1px solid var(--border2);white-space:nowrap;
    }
    td{padding:11px 10px;border-bottom:1px solid rgba(255,255,255,0.08);vertical-align:middle;}
    tr:last-child td{border-bottom:none;}
    .mono{font-family:'Space Mono',monospace;}
    .uname{font-weight:600;}
    .dim{color:var(--text-dim);font-size:.78rem;}
    .muted{color:var(--text-muted);}

    .pill{
        display:inline-flex;align-items:center;gap:5px;font-size:.7rem;font-weight:600;
        padding:3px 9px;border-radius:20px;border:1px solid;white-space:nowrap;
    }
    .p-active{color:var(--accent);border-color:rgba(7,247,147,.45);background:rgba(7,247,147,.12);}
    .p-susp  {color:var(--accent3);border-color:rgba(255,107,53,.45);background:rgba(255,107,53,.12);}
    .p-exp   {color:var(--red);border-color:rgba(255,61,87,.45);background:rgba(255,61,87,.12);}
    .p-dis   {color:var(--text-muted);border-color:var(--border2);background:var(--surface2);}
    .p-sync  {color:var(--accent2);border-color:rgba(63,199,253,.45);background:rgba(63,199,253,.12);}

    .toast{
        border-radius:11px;padding:13px 16px;margin-bottom:18px;font-size:.88rem;
        display:flex;align-items:flex-start;gap:10px;border:1px solid;
    }
    .t-ok  {background:rgba(7,247,147,.14);border-color:rgba(7,247,147,.45);}
    .t-kosa{background:rgba(255,61,87,.14);border-color:rgba(255,61,87,.45);}
    .t-tahadhari{background:rgba(255,107,53,.14);border-color:rgba(255,107,53,.45);}

    .empty{text-align:center;padding:38px 20px;color:var(--text-dim);}
    .empty i{font-size:2.2rem;color:var(--text-muted);display:block;margin-bottom:12px;}
    .empty strong{display:block;color:var(--text);font-size:1rem;margin-bottom:6px;
        font-family:'Syne',sans-serif;}

    form.add{display:none;}
    form.add.open{display:block;}
    .grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(215px,1fr));gap:14px;}
    label{display:block;font-size:.74rem;color:var(--text-dim);text-transform:uppercase;
        letter-spacing:.06em;margin-bottom:5px;font-weight:600;}
    input,select,textarea{
        width:100%;background:rgba(0,0,0,0.25);border:1px solid var(--border2);
        border-radius:9px;padding:10px 12px;color:var(--text);font-size:.88rem;
        font-family:'DM Sans',sans-serif;
    }
    input:focus,select:focus,textarea:focus{outline:none;border-color:var(--accent);}
    select option{background:#11241d;color:#fff;}
    .hint{font-size:.72rem;color:var(--text-muted);margin-top:5px;}
    .vitendo{display:flex;gap:6px;justify-content:flex-end;}
    .scroll{overflow-x:auto;}
    @media(max-width:640px){
        .card{padding:16px;}
        th,td{padding:8px 6px;}
        .hide-sm{display:none;}
    }
</style>
</head>
<?php
}
