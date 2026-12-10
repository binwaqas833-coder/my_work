<?php
/**
 * ppp_malipo_status.php?id=N   →  JSON
 * -------------------------------------------------------------
 * Ukurasa wa kusubiri unapoll hapa kila sekunde 3.
 *
 * HII NDIYO KINGA YA WEBHOOK IKIPOTEA. Webhook ni njia ya kwanza;
 * ikikosekana, poll hii huuliza Snippe moja kwa moja
 * (pppAngaliaLango) na jibu la Snippe ndilo uthibitisho.
 *
 * MUHIMU: endpoint hii HAIKAMILISHI malipo yenyewe. Inauliza lango,
 * na lango likisema 'success', pppKamilishaKwaLango() ndiyo
 * inayoongeza siku - ikiwa na ukaguzi wa kiasi na claim ya
 * reference, sawasawa na webhook. Hakuna njia ya kuongeza siku
 * bila lango kuthibitisha.
 * -------------------------------------------------------------
 */
session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'subscription_helper.php';

// ── LANGO LA PLAN: PPPoE ni kipengele cha Tech-Max ──
// Kuficha kiungo kwenye menyu HAKUTOSHI - mtu anaweza kuandika
// ukurasa huu kwenye URL bar. Ukaguzi halisi ni hapa, kabla ya
// output yoyote na kabla ya kugusa database au router.
hakikishaPppoe($conn, (int) $_SESSION['user_id'], (($_SESSION['role'] ?? '') === 'admin'), true);
require_once 'routeros_api.class.php';
require_once 'error_logger.php';
require_once 'router_safety.php';
require_once 'ppp_helper.php';
require_once 'ppp_payment_helper.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user_id    = (int) $_SESSION['user_id'];
$payment_id = (int) ($_GET['id'] ?? 0);

function jibu(array $d): void { echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

if ($payment_id <= 0) {
    http_response_code(400);
    jibu(['hali' => 'kosa', 'ujumbe' => 'id haipo.']);
}

try {
    $r = pppAngaliaLango($conn, $user_id, $payment_id);
} catch (Throwable $e) {
    // Poll ikitupa 500, JS inajaribu tena - kwa hiyo kosa la kudumu
    // lingezalisha mzunguko wa milele. Tunarudisha 'pending' na
    // kuandika log; JS itakata tamaa baada ya MAX_JARIBIO.
    logSystemError($conn, 'ppp_malipo_status.php', $e->getMessage(),
        ['user_id' => $user_id, 'context' => ['payment_id' => $payment_id]]);
    jibu(['hali' => 'pending', 'ujumbe' => 'Inaangaliwa...']);
}

$m = pppPataMalipo($conn, $user_id, $payment_id);

$paid_until = $r['paid_until'] ?? ($m['paid_until_baada'] ?? null);

jibu([
    'hali'       => $r['hali'],
    'ujumbe'     => $r['ujumbe'] ?? '',
    'paid_until' => $paid_until ? date('d/m/Y', strtotime($paid_until)) : null,
    // Siku zimeongezwa lakini router haijarekebishwa: mteja AMELIPA,
    // kwa hiyo hii ni taarifa ya kusawazisha, siyo kosa.
    'onyo'       => ($r['hali'] === 'completed'
                     && !empty($r['ujumbe'])
                     && $r['ujumbe'] !== 'Siku zimeongezwa.'
                     && $r['ujumbe'] !== 'Yalikwisha kamilika.')
                    ? $r['ujumbe'] : null,
]);
