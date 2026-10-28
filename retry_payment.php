<?php
/**
 * retry_payment.php
 * ------------------------------------------------------------------
 * Inaitwa na button "Kukamilisha" kwenye malipo_status.php (fetch POST).
 *
 * Matumizi: muamala umekwama - mfano mteja alilipa kweli lakini router
 * ilikuwa chini wakati huo, au webhook haikufika na mteja alifunga tab
 * kabla poll haijamaliza. Reseller/admin anathibitisha kwenye dashboard
 * ya Snippe kuwa pesa ilitoka, kisha anabonyeza button hii.
 *
 * HAITUMII PESA MPYA - inatengeneza tu vocha ya malipo yaliyokwisha
 * kufanyika.
 *
 * USALAMA: LAZIMA mtu awe amelogin, na anaruhusiwa kugusa miamala YA
 * KWAKE pekee (admin anaruhusiwa yote). Bila kizuizi hiki reseller
 * mmoja angeweza kukamilisha muamala wa reseller mwingine.
 * ------------------------------------------------------------------
 */

session_start();
include 'auth_check.php';
include 'login_signup.php';
require_once 'payment_helper.php';

header('Content-Type: application/json');

function jibu(array $data) {
    echo json_encode($data);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    jibu(['status' => 'failed', 'message' => 'Njia isiyoruhusiwa.']);
}

$transaction_id = trim($_POST['transaction_id'] ?? '');
if ($transaction_id === '') {
    jibu(['status' => 'failed', 'message' => 'Rejea ya muamala haipo.']);
}

$my_id    = (int)$_SESSION['user_id'];
$ni_admin = (($_SESSION['role'] ?? '') === 'admin');

// ── ADMIN PEKEE ──
// Button hii hukamilisha muamala na kumkopesha mmiliki salio. Mikononi
// mwa reseller ni njia ya kujitengenezea pesa: muamala wa mteja
// ASIYELIPA unageuzwa 'completed' na salio lake la cash-out linapanda.
//
// 2026-10-28: reseller mmoja aliibonyeza mara 1,202 kwa siku moja
// (akipitia malipo_status.php ukurasa kwa ukurasa), akajitengenezea
// TSh 1,870,050 ambayo haikuwahi kuingia Snippe, kisha akaomba
// cash-out ya TSh 1,135,000. Snippe pekee ilimzuia - kikomo chao cha
// 1,000,000 kwa ombi moja, SIYO ukaguzi wetu.
if (!$ni_admin) {
    http_response_code(403);
    jibu(['status'  => 'failed',
          'message' => 'Kukamilisha muamala kwa mkono hufanywa na Tech5G pekee. '
                     . 'Wasiliana na msaada ikiwa mteja alilipa na vocha haikutoka.']);
}

// ── UTHIBITISHO UPO KWENYE SAFU YA HUDUMA, SIYO HAPA ──
// retryPaymentTransaction() yenyewe inauliza Snippe na inakataa
// ('fail closed') kila muamala ambao gateway haisemi 'success'. Ukaguzi
// huo uliwekwa HUKO - siyo hapa - ili mwitaji YEYOTE mpya alindwe pia,
// siyo URL hii peke yake. Pia inaandika kila jaribio kwenye
// manual_payment_recoveries: nani, lini, muamala upi, gateway ilisema nini.
$res = retryPaymentTransaction($conn, $transaction_id, $my_id);

jibu([
    'status'       => $res['status'],
    'voucher_code' => $res['voucher_code'],
    'message'      => $res['message'],
]);
