<?php
/**
 * snippe_webhook.php
 * ------------------------------------------------------------------
 * Inaitwa NA SNIPPE YENYEWE, siyo na browser ya mtu.
 *
 * URL hii inatumwa kwa Snippe kwenye KILA ombi (webhook_url), hivyo
 * hakuna cha kusanidi kwenye dashboard yao. Inashughulikia matukio YOTE:
 *
 *   payment.completed / payment.failed / payment.voided / payment.expired
 *   payout.completed  / payout.failed  / payout.reversed
 *
 * USALAMA: kila payload imesainiwa kwa HMAC-SHA256 juu ya
 * "{timestamp}.{body ghafi}". Tunathibitisha saini KABLA ya kuamini
 * kitu chochote — bila hivyo yeyote anayejua URL hii angeweza kutuma
 * "payment.completed" ya uongo na kujipa vocha bure.
 *
 * KURUDIWA (duplicates): Snippe wanajaribu tena mara 5 kwa exponential
 * backoff, hivyo tukio LILELILE linaweza kufika mara kadhaa. Ulinzi:
 *   - vocha: claimed_at ndani ya payment_helper.php (atomic)
 *   - cash-out: ukaguzi wa hali kabla ya kubadilisha
 * Hivyo hakuna haja ya jedwali la ku-dedupe kwa event id.
 *
 * TUNAJIBU HARAKA: Snippe wanataka 2xx ndani ya sekunde 30, na kila
 * jibu lisilo 2xx linaanzisha mzunguko wa kujaribu tena.
 * ------------------------------------------------------------------
 */

include 'login_signup.php';
require_once 'snippe_client.php';
require_once 'payment_helper.php';
require_once 'subscription_helper.php';
require_once 'ppp_payment_helper.php';   // PPPoE - rejea zinaanza 'PPP-'
require_once 'sms_helper.php';           // SMS ya uthibitisho (Kliqo)
require_once 'payout_helper.php';
require_once 'error_logger.php';

header('Content-Type: application/json');

function webhookJibu(int $code, array $data) {
    http_response_code($code);
    echo json_encode($data);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    webhookJibu(405, ['received' => false, 'message' => 'POST pekee.']);
}

// ── 1. SOMA BODY GHAFI (siyo $_POST — saini ni ya bytes halisi) ──
$rawBody   = file_get_contents('php://input');
$timestamp = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';

if (!snippeVerifyWebhook($rawBody, $timestamp, $signature)) {
    logSystemError($conn, 'snippe_webhook.php', 'Webhook yenye saini isiyo sahihi imekataliwa.', [
        'context' => [
            'ip'        => $_SERVER['REMOTE_ADDR'] ?? '',
            'ina_saini' => $signature !== '',
            'tukio'     => mb_substr((string)($_SERVER['HTTP_X_WEBHOOK_EVENT'] ?? ''), 0, 40),
        ],
    ]);
    webhookJibu(401, ['received' => false, 'message' => 'Saini si sahihi.']);
}

// ── 2. Soma tukio ──
$event = json_decode($rawBody, true);
if (!is_array($event)) {
    webhookJibu(400, ['received' => false, 'message' => 'Payload haieleweki.']);
}

// Muundo mpya (2026-01-25) hutumia 'type'; wa zamani (2026-01-01) 'event'.
// Tunakubali wote wawili ili toleo la API likibadilika tusipoteze malipo.
$aina = (string)($event['type'] ?? $event['event'] ?? '');
$data = is_array($event['data'] ?? null) ? $event['data'] : $event;

if ($aina === '') {
    webhookJibu(400, ['received' => false, 'message' => 'Aina ya tukio haipo.']);
}

$snippe_ref = trim((string)($data['reference'] ?? ''));
$metadata   = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
$hali       = snippeNormalizeStatus((string)($data['status'] ?? ''));

// Hali ambayo bado haijafika mwisho — kubali kimya kimya.
if ($hali === 'pending') {
    webhookJibu(200, ['received' => true, 'message' => 'Hali bado haijakamilika.']);
}

$ni_mafanikio = ($hali === 'success');

// ══════════════════════════════════════════════════════════════════
//  MALIPO YANAYOINGIA (vocha / subscription)
// ══════════════════════════════════════════════════════════════════
if (strncmp($aina, 'payment.', 8) === 0) {

    // Rejea YETU: kwanza kutoka metadata (inafanya kazi hata kama jibu
    // la kuanzisha malipo lilipotea njiani na hatukuhifadhi reference ya
    // Snippe), kisha kwa reference ya Snippe tuliyoihifadhi.
    $external_id = trim((string)($metadata['transaction_id'] ?? ''));

    if ($external_id === '' && $snippe_ref !== '') {
        // Muamala MMOJA anaweza kuwa amekwisha dai malipo haya (mteja
        // alibonyeza "Lipa" mara mbili). Huyo ndiye mmiliki halali - siyo
        // "wa kwanza tuliyemkuta", ambaye LIMIT 1 bila ORDER BY humpa
        // MySQL uhuru wa kuchagua tofauti kila mara.
        $q = $conn->prepare("SELECT transaction_id FROM gateway_payment_claims WHERE gateway_reference = ? LIMIT 1");
        $q->bind_param("s", $snippe_ref);
        $q->execute();
        if ($row = $q->get_result()->fetch_assoc()) $external_id = $row['transaction_id'];
        $q->close();

        if ($external_id === '') {
            // Bado hakuna aliyedai - chukua rekodi ya KWANZA kwa muda.
            // completeVoucherPayment() ndiyo itakayoamua mmiliki kwa njia
            // ya atomic; hapa tunahitaji tu mahali pa kuanzia.
            $q = $conn->prepare(
                "SELECT transaction_id FROM payment_transactions
                  WHERE gateway_reference = ? ORDER BY created_at ASC, id ASC LIMIT 1"
            );
            $q->bind_param("s", $snippe_ref);
            $q->execute();
            if ($row = $q->get_result()->fetch_assoc()) $external_id = $row['transaction_id'];
            $q->close();
        }

        if ($external_id === '') {
            $q2 = $conn->prepare("SELECT payment_transaction_id FROM subscriptions WHERE gateway_reference = ? LIMIT 1");
            $q2->bind_param("s", $snippe_ref);
            $q2->execute();
            if ($row = $q2->get_result()->fetch_assoc()) $external_id = $row['payment_transaction_id'];
            $q2->close();
        }
    }

    if ($external_id === '') {
        logSystemError($conn, 'snippe_webhook.php',
            "Webhook ya malipo haikutambulika (hakuna metadata wala reference inayolingana).",
            ['context' => ['tukio' => $aina, 'snippe_ref' => $snippe_ref]]);
        webhookJibu(200, ['received' => true, 'message' => 'Rejea haitambuliki hapa.']);
    }

    // ══════════════════════════════════════════════════════════════
    //  PPPoE  —  rejea zetu zinaanza 'PPP-'
    // ══════════════════════════════════════════════════════════════
    // Inakaa KABLA ya kuhifadhi reference na kabla ya njia ya vocha
    // kwa sababu PPPoE haitumii payment_transactions kabisa: UPDATE
    // ya chini ingekuwa ya bure, na completeVoucherPayment() haina
    // mteja wa kumpa siku.
    //
    // HII NDIYO NJIA PEKEE ambayo malipo ya lango huongeza siku za
    // PPPoE. Hakuna ukurasa unaoweza kuifanya - somo la
    // retry_payment.php, pale kukamilisha malipo yasiyolipwa kwa
    // mkono kulizalisha TSh 2.24M ya hewa.
    if (strncmp($external_id, 'PPP-', 4) === 0) {

        if (!$ni_mafanikio) {
            // 'failed' hapa ina maana moja: MTEJA HAKULIPA.
            $m = pppPataMalipoKwaRef($conn, $external_id);
            if ($m) {
                pppMarkMalipoFailed($conn, (int) $m['user_id'], (int) $m['id'],
                    mb_substr('Malipo hayakukamilika: '
                        . ($data['failure_reason'] ?? $aina), 0, 255));
            }
            webhookJibu(200, ['received' => true]);
        }

        // Kiasi kinapitishwa kama lango lilivyosema; pppKamilishaKwaLango()
        // inaukaguzi. Saini inathibitisha CHANZO, siyo KIASI.
        $kiasi_cha_gateway = isset($data['amount']['value'])
            ? (float) $data['amount']['value']
            : (isset($data['amount']) && is_numeric($data['amount'])
                ? (float) $data['amount'] : null);
        $sarafu = strtoupper((string) ($data['amount']['currency'] ?? $data['currency'] ?? 'TZS'));

        try {
            $r = pppKamilishaKwaLango($conn, $external_id, $snippe_ref,
                                      $kiasi_cha_gateway, $sarafu);
        } catch (\Throwable $e) {
            // Lisitupe 500: webhook isiyojibu 2xx huanzisha mzunguko
            // wa Snippe wa kujaribu tena, na jaribio la pili
            // litakutana na hali ileile.
            logSystemError($conn, 'snippe_webhook.php',
                'PPPoE: kukamilisha kumeshindikana: ' . $e->getMessage(),
                ['context' => ['order_ref' => $external_id, 'snippe_ref' => $snippe_ref]]);
            webhookJibu(200, ['received' => true, 'message' => 'Imeandikwa kwa ukaguzi.']);
        }

        // amount_mismatch: pesa IMEINGIA lakini kiasi kinatofautiana.
        // Haikukamilishwa (siku zingekuwa za bure) wala haikuitwa
        // 'failed' (mteja ALILIPA). Mtu LAZIMA aiangalie.
        if ($r['hali'] === 'amount_mismatch' || $r['hali'] === 'failed'
            || $r['hali'] === 'not_found') {
            logSystemError($conn, 'snippe_webhook.php',
                'PPPoE: ' . $r['hali'] . ' - ' . $r['ujumbe'],
                ['context' => ['order_ref' => $external_id, 'snippe_ref' => $snippe_ref]]);
        } elseif ($r['hali'] === 'completed' && !empty($r['ujumbe'])
                  && $r['ujumbe'] !== 'Siku zimeongezwa.'
                  && $r['ujumbe'] !== 'Yalikwisha kamilika.') {
            // Siku zimeongezwa lakini router haijarekebishwa. Mteja
            // AMELIPA - hili ni onyo la kusawazisha, siyo hasara.
            logSystemError($conn, 'snippe_webhook.php',
                'PPPoE: siku zimeongezwa lakini router haijarekebishwa: ' . $r['ujumbe'],
                ['context' => ['order_ref' => $external_id, 'snippe_ref' => $snippe_ref]]);
        }

        webhookJibu(200, ['received' => true, 'hali' => $r['hali']]);
    }

    // Hifadhi reference ya Snippe (ya kunukuu kwa support yao)
    //
    // try/catch: uq_completed_gateway_ref inakataa reference moja kuwa na
    // miamala miwili 'completed'. Rekodi iliyokamilishwa bila reference
    // (mfano admin alibonyeza "Kukamilisha") ikipokea reference ya malipo
    // ambayo tayari yana muamala mwingine uliokamilika, UPDATE hii
    // inakataliwa - na hilo ni SAHIHI. Lakini lisitupe 500: webhook
    // isiyojibu 2xx huanzisha mzunguko wa Snippe wa kujaribu tena.
    if ($snippe_ref !== '') {
        try {
            if (strncmp($external_id, 'SUB-', 4) === 0) {
                $g = $conn->prepare("UPDATE subscriptions SET gateway_reference=? WHERE payment_transaction_id=?");
            } else {
                $g = $conn->prepare("UPDATE payment_transactions SET gateway_reference=? WHERE transaction_id=?");
            }
            $g->bind_param("ss", $snippe_ref, $external_id);
            $g->execute();
            $g->close();
        } catch (\Throwable $e) {
            logSystemError($conn, 'snippe_webhook.php',
                'Imeshindikana kuhifadhi reference ya Snippe: ' . $e->getMessage(),
                ['context' => ['transaction_id' => $external_id, 'snippe_ref' => $snippe_ref]]);
        }
    }

    if (strncmp($external_id, 'SUB-', 4) === 0) {
        if ($ni_mafanikio) {
            completeSubscriptionPayment($conn, $external_id);
        } else {
            markSubscriptionPaymentFailed($conn, $external_id,
                mb_substr('Malipo hayakukamilika: ' . ($data['failure_reason'] ?? $aina), 0, 255));
        }
        webhookJibu(200, ['received' => true]);
    }

    if ($ni_mafanikio) {

        // ── KIASI LAZIMA KILINGANE ──
        // Saini halali inathibitisha kuwa TUKIO limetoka Snippe. HAITHIBITISHI
        // kuwa kiasi kilicholipwa ni kile tulichoomba. Bila ukaguzi huu, malipo
        // ya TSh 1,000 kwenye muamala wa TSh 50,000 yangetoa vocha ya 50,000 na
        // kumkopesha mmiliki net ya 50,000 - pesa ambayo haikuwahi kuingia.
        //
        // Mkopo unakokotolewa kutoka payment_transactions.amount (YETU), hivyo
        // tofauti yoyote ni hasara ya kweli. Tunaiweka kama deni la ukaguzi
        // badala ya kuikamilisha au kuiita 'failed' - pesa IMEINGIA, kiasi tu
        // ndicho kinachotofautiana, na mtu LAZIMA aiangalie.
        $kiasi_cha_gateway = isset($data['amount']['value'])
            ? (float)$data['amount']['value']
            : (isset($data['amount']) && is_numeric($data['amount']) ? (float)$data['amount'] : null);

        $sarafu = strtoupper((string)($data['amount']['currency'] ?? $data['currency'] ?? 'TZS'));

        $q = $conn->prepare("SELECT amount FROM payment_transactions WHERE transaction_id=? LIMIT 1");
        $q->bind_param("s", $external_id);
        $q->execute();
        $tarajiwa = $q->get_result()->fetch_assoc();
        $q->close();

        if ($tarajiwa && $kiasi_cha_gateway !== null
            && (abs((float)$tarajiwa['amount'] - $kiasi_cha_gateway) > 0.01 || $sarafu !== 'TZS')) {

            logSystemError($conn, 'snippe_webhook.php',
                'KIASI HAKILINGANI: webhook inasema ' . $kiasi_cha_gateway . ' ' . $sarafu
                . ' lakini muamala ni ' . $tarajiwa['amount'] . ' TZS. Haikukamilishwa.',
                ['context' => ['transaction_id'    => $external_id,
                               'snippe_ref'        => $snippe_ref,
                               'kiasi_cha_gateway' => $kiasi_cha_gateway,
                               'kiasi_tarajiwa'    => (float)$tarajiwa['amount'],
                               'sarafu'            => $sarafu]]);

            markTransactionPaidPendingVoucher($conn, $external_id,
                'Kiasi cha webhook hakilingani na muamala - inahitaji ukaguzi wa mkono.');

            webhookJibu(200, ['received' => true, 'message' => 'Kiasi hakilingani - kimewekwa kwa ukaguzi.']);
        }

        $res = completeVoucherPayment($conn, $external_id, UTHIBITISHO_WEBHOOK);

        // Pesa ipo kwetu lakini vocha haijatoka. SIYO mwisho wa safari:
        // muamala umewekwa 'paid_pending_voucher' na retry_pending_vouchers.php
        // itaendelea kujaribu. Tunaandika log ili ionekane, siyo kama hasara.
        if ($res['status'] === 'paid_pending_voucher') {
            logSystemError($conn, 'snippe_webhook.php',
                'Malipo yamepokelewa lakini vocha bado haijatolewa (itajaribiwa tena): ' . $res['message'],
                ['context' => ['transaction_id' => $external_id, 'snippe_ref' => $snippe_ref]]);
        } elseif ($res['status'] === 'duplicate') {
            // Mteja alibonyeza "Lipa" mara mbili na Snippe wakarudisha
            // reference ile ile; vocha ilikwisha tolewa kwenye rekodi
            // mwenzake. Hakuna hatua - na MUHIMU: hakuna mkopo wa pili
            // kwa reseller. Tunakubali kimya kimya.
        } elseif ($res['status'] === 'failed') {
            // Haitokei kwa muamala uliolipiwa (mfano: transaction_id haipo
            // kwenye database kabisa). Ni ishara ya tatizo kubwa la data.
            logSystemError($conn, 'snippe_webhook.php',
                'Malipo yamefanikiwa Snippe lakini muamala haukupatikana: ' . $res['message'],
                ['context' => ['transaction_id' => $external_id, 'snippe_ref' => $snippe_ref]]);
        }
    } else {
        markTransactionFailed($conn, $external_id,
            mb_substr('Malipo hayakukamilika: ' . ($data['failure_reason'] ?? $aina), 0, 255));
    }
    webhookJibu(200, ['received' => true]);
}

// ══════════════════════════════════════════════════════════════════
//  KUTOA PESA (cash-out)
// ══════════════════════════════════════════════════════════════════
if (strncmp($aina, 'payout.', 7) === 0) {

    $external_id = trim((string)($metadata['payout_id'] ?? ''));

    $q = $conn->prepare(
        "SELECT id, user_id, amount, status FROM payout_requests
          WHERE " . ($external_id !== '' ? "external_id = ?" : "gateway_reference = ?") . "
          LIMIT 1"
    );
    $kitambulisho = $external_id !== '' ? $external_id : $snippe_ref;
    $q->bind_param("s", $kitambulisho);
    $q->execute();
    $po = $q->get_result()->fetch_assoc();
    $q->close();

    if (!$po) {
        webhookJibu(200, ['received' => true, 'message' => 'Ombi halijapatikana.']);
    }

    // Tayari limefika mwisho — usiliguse tena (webhook zinaweza kurudiwa).
    if (in_array($po['status'], ['success', 'failed', 'rejected'], true)) {
        webhookJibu(200, ['received' => true, 'message' => 'Ombi tayari limefika mwisho.']);
    }

    if ($ni_mafanikio) {
        $u = $conn->prepare("UPDATE payout_requests SET status='success', updated_at=NOW()
                              WHERE id=? AND status='awaiting_approval'");
        $u->bind_param("i", $po['id']);
        $u->execute();
        $imebadilika = ($u->affected_rows === 1);
        $u->close();

        if ($imebadilika) {
            payoutNotifyResellerSuccess($conn, (int)$po['user_id'], (float)$po['amount']);
        }
    } else {
        // Snippe hurudisha pesa kwenye salio LETU la merchant kiotomatiki;
        // hapa tunarudisha kwenye salio la reseller ndani ya mfumo wetu.
        $sababu = $aina === 'payout.reversed'
            ? 'Malipo yamerudishwa (reversed) na Snippe.'
            : ('Malipo yameshindikana: ' . ($data['failure_reason'] ?? 'Snippe imekataa.'));
        refundPayout($conn, (int)$po['id'], 'failed', $sababu);
    }

    webhookJibu(200, ['received' => true]);
}

// Tukio tusilolijua — kubali ili Snippe wasiendelee kujaribu.
webhookJibu(200, ['received' => true, 'message' => 'Tukio halihitaji hatua.']);
