<?php
/**
 * sms_campaign_run.php  —  CRON, kila dakika
 * -------------------------------------------------------------
 * Hutuma batch moja ya KILA kampeni inayokimbia.
 *
 * ── KWA NINI BATCH MOJA KWA MZUNGUKO, SIYO ZOTE ──
 *
 * Kampeni ya wapokeaji 970 kwa batch za 50 inachukua dakika 20. Hiyo
 * ni kwa makusudi:
 *
 *  1. Kliqo wana rate limit kwa kila key (429 + Retry-After). Kutuma
 *     970 kwa mkupuo mmoja kungetugonga nayo, na kila SMS
 *     iliyokataliwa ni mpokeaji ambaye hakupata ujumbe.
 *  2. Mzunguko mrefu unaonekana. Kampeni inayosimama kwa salio
 *     inasimama baada ya SMS 300, siyo baada ya kuharibu zote.
 *  3. Cron ya dakika moja inaweza kusimamishwa kwa kuzima kampeni -
 *     mtumiaji ana kitufe cha "Simamisha" ambacho kinafanya kazi
 *     ndani ya dakika moja.
 *
 * Kampeni NYINGI zinazokimbia pamoja: kila moja inapata batch yake
 * kwa mzunguko, hivyo ya pili haisubiri ya kwanza kumaliza.
 *
 * ENDESHA:
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php /var/www/tech5g/app/sms_campaign_run.php
 * -------------------------------------------------------------
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("sms_campaign_run.php ni ya CLI pekee.\n");
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/error_logger.php';
require_once __DIR__ . '/sms_campaign_helper.php';

function campLog(string $u): void
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $u . PHP_EOL;
}

if (!SMS_ENABLED) {
    campLog('SMS zimezimwa (SMS_ENABLED=0).');
    exit(0);
}
if (!KLIQO_ENABLED) {
    campLog('Lango la SMS halijasanidiwa (KLIQO_API_KEY).');
    exit(0);
}

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
t5WekaSaaZaMysql($conn);   // saa za Tanzania kwa cron pia
if ($conn->connect_error) {
    campLog('DATABASE HAIPATIKANI: ' . $conn->connect_error);
    exit(1);
}
$conn->set_charset('utf8mb4');

try {
    $kampeni = smsCampZinazokimbia($conn);
} catch (Throwable $e) {
    campLog('KUSOMA KAMPENI KUMESHINDIKANA: ' . $e->getMessage());
    exit(1);
}

if (!$kampeni) {
    exit(0); // kimya: hali ya kawaida ni hakuna kampeni
}

foreach ($kampeni as $k) {
    $id = (int) $k['id'];

    // Kampeni iliyopangwa muda wake umefika: iwashe kwanza.
    // smsCampAnzisha() inahitaji $confirm - uthibitisho ulifanyika
    // pale mtumiaji alipoipanga, na scheduled_at ndiyo rekodi yake.
    $sasa = smsCampPata($conn, 0, $id, true);
    if ($sasa && $sasa['hali'] === 'ready') {
        $r = smsCampAnzisha($conn, (int) $sasa['user_id'], $id, true, true);
        if (!$r['ok']) {
            campLog("#$id {$k['jina']}: kuanzisha kumeshindikana - {$r['kosa']}");
            continue;
        }
        campLog("#$id {$k['jina']}: muda uliopangwa umefika, inaanza.");
    }

    try {
        $r = smsCampTumaBatch($conn, $id);
    } catch (Throwable $e) {
        campLog("#$id {$k['jina']}: KOSA - " . $e->getMessage());
        logSystemError($conn, 'sms_campaign_run.php',
            "Batch ya kampeni #$id imeshindikana: " . $e->getMessage(),
            ['user_id' => (int) $k['user_id'], 'context' => ['campaign_id' => $id]]);
        continue;
    }

    campLog(sprintf('#%d %s: %d zimetumwa, %d zimeshindikana, %d zimerukwa, %d zimebaki%s',
        $id, $k['jina'], $r['zimetumwa'], $r['zimeshindikana'], $r['zimerukwa'], $r['zimebaki'],
        $r['simama'] ? ' [' . $r['simama'] . ']' : ''));

    // Salio limeisha ni jambo la kumwambia mtu, siyo la kuandika
    // kwenye log ambayo hakuna anayeisoma. Kampeni imesimama na
    // wapokeaji waliobaki BADO wanasubiri.
    if ($r['simama'] === 'insufficient_funds') {
        logSystemError($conn, 'sms_campaign_run.php',
            "Kampeni #$id ({$k['jina']}) IMESIMAMA: salio la pochi ya Kliqo limeisha. "
          . "Wapokeaji {$r['zimebaki']} bado wanasubiri. Ongeza salio, kisha bonyeza 'Endelea'.",
            ['user_id' => (int) $k['user_id'],
             'context' => ['campaign_id' => $id, 'zimebaki' => $r['zimebaki'],
                           'zimetumwa' => $r['zimetumwa']]]);
    }
}

exit(0);
