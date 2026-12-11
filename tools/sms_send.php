<?php
/**
 * tools/sms_send.php
 * ------------------------------------------------------------------
 * Kutuma SMS kwa mkono kutoka CLI — kwa majaribio na kwa dharura.
 *
 *   php tools/sms_send.php 0712345678                 # ujumbe wa jaribio
 *   php tools/sms_send.php 0712,0713 "Ujumbe wangu"   # ujumbe wako
 *   php tools/sms_send.php --hali REF                 # hali ya SMS
 *   php tools/sms_send.php --me                       # thibitisha key
 *
 * INAPITIA sms_helper.php — siyo curl ya moja kwa moja. Hiyo ni kwa
 * makusudi: jaribio linalopita njia NYINGINE halithibitishi njia
 * halisi. Hivyo rekodi inaandikwa, reference inajengwa, kinga ya
 * duplicate inafanya kazi — kila kitu kama SMS ya mteja halisi.
 *
 * SIRI: inatoka env. Kwenye seva, pool ya FPM inayo; kwa CLI tunasoma
 * pool hiyo. Kwenye PC, weka secrets.local.php. Bila hivyo utaona
 * 'skipped' — rekodi imeandikwa, hakuna SMS iliyoenda.
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI pekee.\n");
}

// Soma env kutoka pool ya FPM kama tupo kwenye seva.
$pool = '/etc/php/8.3/fpm/pool.d/tech5g.conf';
if (is_readable($pool)) {
    foreach (file($pool, FILE_IGNORE_NEW_LINES) as $l) {
        if (preg_match('/^env\[([A-Z_0-9]+)\]\s*=\s*(.*)$/', $l, $m)) {
            $v = trim($m[2]);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            if (getenv($m[1]) === false) {
                putenv($m[1] . '=' . $v);
            }
        }
    }
}

$app = is_dir('/var/www/tech5g/app') ? '/var/www/tech5g/app' : __DIR__ . '/..';
require_once $app . '/config.php';
require_once $app . '/sms_helper.php';

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
t5WekaSaaZaMysql($conn);   // saa za Tanzania kwa cron pia
if ($conn->connect_error) {
    exit("DB: " . $conn->connect_error . "\n");
}
$conn->set_charset('utf8mb4');

// ── --me: thibitisha key ──
if (($argv[1] ?? '') === '--me') {
    $r = kliqoMe();
    echo "HTTP {$r['http']}\n";
    echo json_encode($r['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit($r['ok'] ? 0 : 1);
}

// ── --hali REF: angalia hali ya SMS iliyotumwa ──
if (($argv[1] ?? '') === '--hali') {
    $ref = $argv[2] ?? '';
    $rek = smsPataKwaRef($conn, $ref);
    if (!$rek) {
        exit("Rekodi haipo: $ref\n");
    }
    printf("%-14s %s\n", 'reference', $rek['reference']);
    printf("%-14s %s\n", 'phone',     $rek['phone']);
    printf("%-14s %s\n", 'hali',      $rek['hali']);
    printf("%-14s %s\n", 'outcome',   $rek['outcome'] ?? '-');
    printf("%-14s %s\n", 'kliqo_id',  $rek['kliqo_id'] ?? '-');
    printf("%-14s %s\n", 'segments',  $rek['segments']);
    printf("%-14s %s\n", 'price_tzs', $rek['price_tzs'] ?? '-');
    printf("%-14s %s\n", 'kosa',      $rek['kosa'] ?? '-');

    // Uliza Kliqo hali ya SASA (webhook inaweza kuwa haijafika).
    if (!empty($rek['kliqo_id'])) {
        $r = kliqoGetSms($rek['kliqo_id']);
        echo "\n-- Kliqo wanasema sasa (HTTP {$r['http']}) --\n";
        echo json_encode($r['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }
    exit(0);
}

// ── Kutuma ──
$namba_zote = array_filter(array_map('trim', explode(',', $argv[1] ?? '')));
if (!$namba_zote) {
    exit("Matumizi: php tools/sms_send.php 0712345678[,0713...] [\"ujumbe\"]\n");
}

$ujumbe = $argv[2] ?? smsTemplateJaribio();

echo "Lango : " . (KLIQO_ENABLED ? 'LIPO (' . KLIQO_BASE_URL . ')' : 'HALIPO - hakuna key') . "\n";
echo "Mtumaji: " . KLIQO_SENDER . "\n";
echo "Ujumbe : " . $ujumbe . "\n";
echo "Urefu  : " . mb_strlen($ujumbe) . " herufi, sehemu " . kliqoSegments($ujumbe)
   . (kliqoNiGsm7($ujumbe) ? " (GSM-7)" : " (UCS-2 - BEI MARA MBILI)") . "\n\n";

$mafanikio = 0;
foreach ($namba_zote as $namba) {
    // Reference ya jaribio ina sekunde, ili kutuma tena mara moja
    // kusigonge kinga ya duplicate.
    $ref = smsRef('TEST', kliqoLocalPhone($namba) . '-' . date('YmdHis'), '');

    $r = smsTuma($conn, $namba, $ujumbe, $ref, 'test', null);

    printf("%-12s %-10s %s\n",
        kliqoLocalPhone($namba),
        $r['hali'],
        $r['ok'] ? ('OK  ref=' . $ref) : ('KOSA: ' . $r['kosa']));

    if ($r['ok']) {
        $mafanikio++;
    }
}

echo "\nZimefanikiwa: $mafanikio / " . count($namba_zote) . "\n";
exit($mafanikio === count($namba_zote) ? 0 : 1);
