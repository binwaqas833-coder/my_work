<?php
/**
 * poll_payouts.php — CLI TU (cron)
 * ------------------------------------------------------------------
 * Inauliza Snippe hali ya kila ombi la cash-out lililo 'awaiting_approval'
 * na kulikamilisha: 'success' (pesa imefika) au 'failed' (salio la
 * reseller linarudishwa kiotomatiki).
 *
 * KWA NINI CRON WAKATI KUNA WEBHOOK? snippe_webhook.php inaharakisha
 * matokeo, lakini webhook inaweza kupotea (Snippe wanajaribu mara 5
 * kisha wanaacha). Cron hii ndiyo inayohakikisha kila ombi linafika
 * mwisho wake hata hivyo.
 *
 * Matumizi (VPS):
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php /var/www/tech5g/app/poll_payouts.php
 *
 * Cron (kila dakika 5):
 *   *(slash)5 * * * * root set -a; . /var/www/tech5g/private/secrets.env; set +a; \
 *     php /var/www/tech5g/app/poll_payouts.php >> /var/log/tech5g-payouts.log 2>&1
 *
 * Ni salama kuiendesha mara nyingi: pollPayoutStatus() hubadilisha rekodi
 * pale tu hali imebadilika, na refundPayout() haigusi ombi lililokwisha fika mwisho.
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

$APP_DIR = getenv('TECH5G_DIR') ?: __DIR__;
if (!file_exists($APP_DIR . '/login_signup.php') && file_exists('/var/www/tech5g/app/login_signup.php')) {
    // Kwenye VPS mpya code iko /var/www/tech5g/app, siyo /var/www/tech5g.
    // Ukaguzi na thamani LAZIMA vilingane - vikitofautiana, $APP_DIR
    // ingeelekezwa kwenye folder isiyo na login_signup.php na require
    // ingefeli.
    $APP_DIR = '/var/www/tech5g/app';
}
chdir($APP_DIR);
require_once $APP_DIR . '/login_signup.php';    // config.php + $conn
require_once $APP_DIR . '/payout_helper.php';

$ts = date('Y-m-d H:i:s');

if (!SNIPPE_ENABLED) {
    echo "[$ts] Gateway haijasanidiwa (SNIPPE_API_KEY haipo). Hakuna kilichofanyika.\n";
    exit(0);
}

$res = $conn->query(
    "SELECT id, user_id, amount, phone_number, gateway_reference, external_id
       FROM payout_requests
      WHERE status = 'awaiting_approval'
      ORDER BY id ASC
      LIMIT 200"
);

if (!$res || $res->num_rows === 0) {
    echo "[$ts] Hakuna ombi linalosubiri.\n";
    exit(0);
}

$idadi = ['success' => 0, 'failed' => 0, 'rejected' => 0, 'bado' => 0, 'bila_rejea' => 0];

while ($po = $res->fetch_assoc()) {
    // Ombi bila gateway_reference HALIRUKWI tena. Hapo awali `continue`
    // hapa lilimaanisha ombi lililoisha muda wakati wa kutuma halikaguliwi
    // KAMWE - #12 (TSh 23,000) likakwama 'awaiting_approval' mwezi mzima
    // wakati pesa ilikwisha kwenda. pollPayoutStatus() sasa inatafuta kwa
    // rejea YETU (metadata.payout_id) kwa ombi la aina hiyo.
    if (empty($po['gateway_reference'])) {
        $idadi['bila_rejea']++;
        echo "[$ts] Ombi #{$po['id']} ({$po['external_id']}) halina reference - natafuta kwa rejea yetu...\n";
    }

    $hali = pollPayoutStatus($conn, $po);

    if ($hali === 'success') {
        $idadi['success']++;
        echo "[$ts] Ombi #{$po['id']} imekamilika (TSh {$po['amount']}).\n";

        // Mjulishe reseller kuwa sasa pesa IMEFIKA kweli
        payoutNotifyResellerSuccess($conn, (int)$po['user_id'], (float)$po['amount']);

    } elseif ($hali === 'failed' || $hali === 'rejected') {
        $idadi[$hali]++;
        echo "[$ts] Ombi #{$po['id']} $hali - salio la reseller limerudishwa.\n";
    } else {
        $idadi['bado']++;
    }
}

echo "[$ts] Jumla: success={$idadi['success']} failed={$idadi['failed']} "
   . "rejected={$idadi['rejected']} bado={$idadi['bado']} bila_rejea={$idadi['bila_rejea']}\n";
