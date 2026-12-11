<?php
/**
 * sms_reconcile.php  —  CRON, kila dakika 10
 * -------------------------------------------------------------
 * Huuliza Kliqo hali HALISI ya SMS tulizotuma, na kurekebisha
 * sms_messages.
 *
 * ── KWA NINI HII IPO KABISA ──
 *
 * Kwa nadharia webhook ingefanya kazi hii, na kliqo_webhook.php ipo
 * tayari. LAKINI docs ya Kliqo inaagiza kuthibitisha saini bila
 * kutaja jina la header wala algorithm (nilitafuta bundle yote yao:
 * hakuna 'hmac', 'signing', 'sha256=', 'X-Kliqo-Signature'). Hivyo
 * webhook INAPOKEA lakini HAITENDI mpaka saini ijulikane.
 *
 * Maana yake: BILA faili hii, kila SMS ingekaa 'sent' milele na
 * hatujui kama imefika. Hii ndiyo njia INAYOFANYA KAZI leo.
 *
 * Webhook ikiwashwa, hii bado ni muhimu kama kinga — docs wanasema
 * endpoint inayoshindikana INAZIMWA, hivyo tukio linaweza kupotea.
 *
 * ── KAZI MBILI ──
 *
 *  1. 'sent' -> hali ya mwisho. Rahisi: GET /v1/sms/{id}.
 *
 *  2. 'pending' BILA kliqo_id — hizi ni ngumu na ni muhimu zaidi.
 *     Ombi lilikatika mtandaoni: HATUJUI kama SMS iliyoenda. Pesa
 *     zinaweza kuwa zimekatwa. Tunatafuta kwa reference YETU
 *     (GET /v1/sms?reference=...):
 *       - ipo    -> ilienda; tunahifadhi id na hali. HATUTUMI tena.
 *       - haipo  -> haikuenda kabisa; 'failed'. Salama kutuma tena.
 *     Bila hii tungelazimika kubahatisha, na kila bahati mbaya ni
 *     SMS mbili kwa mteja mmoja au SMS sifuri.
 *
 * ── MIPAKA YA MUDA ──
 *
 * Docs: outcome 'no_report' inamaanisha "sent but unconfirmed in 48h".
 * Hivyo baada ya saa 48 hakuna cha kuuliza tena — tunaacha. Na SMS
 * mpya kuliko dakika 2 inarukwa; Kliqo bado wanaituma.
 *
 * ENDESHA:
 *   set -a; . /var/www/tech5g/private/secrets.env; set +a
 *   php /var/www/tech5g/app/sms_reconcile.php
 * -------------------------------------------------------------
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("sms_reconcile.php ni ya CLI pekee.\n");
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/error_logger.php';
require_once __DIR__ . '/sms_helper.php';

/** Kikomo kwa mzunguko mmoja. Kila SMS ni ombi moja la HTTP. */
const SMS_REC_KIKOMO = 200;

/** SMS mpya kuliko hii inarukwa (sekunde) - bado inatumwa. */
const SMS_REC_CHANGA = 120;

/** Baada ya hii hakuna cha kuuliza (saa) - docs: no_report ni 48h. */
const SMS_REC_ZEE = 48;

function recLog(string $u): void
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $u . PHP_EOL;
}

if (!KLIQO_ENABLED) {
    recLog('Lango la SMS halijasanidiwa (KLIQO_API_KEY). Hakuna cha kufanya.');
    exit(0);
}

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
t5WekaSaaZaMysql($conn);   // saa za Tanzania kwa cron pia
if ($conn->connect_error) {
    recLog('DATABASE HAIPATIKANI: ' . $conn->connect_error);
    exit(1);
}
$conn->set_charset('utf8mb4');

// ══════════════════════════════════════════════════════════════════
//  KAZI 1: 'sent' zenye kliqo_id -> hali ya mwisho
// ══════════════════════════════════════════════════════════════════
try {
    $st = $conn->prepare(
        "SELECT id, kliqo_id, phone, reference
           FROM sms_messages
          WHERE hali = 'sent'
            AND kliqo_id IS NOT NULL
            AND created_at <  DATE_SUB(NOW(), INTERVAL ? SECOND)
            AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
       ORDER BY created_at ASC
          LIMIT ?");
    $changa = SMS_REC_CHANGA; $zee = SMS_REC_ZEE; $kikomo = SMS_REC_KIKOMO;
    $st->bind_param('iii', $changa, $zee, $kikomo);
    $st->execute();
    $zinazosubiri = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
} catch (Throwable $e) {
    recLog('KUSOMA KUMESHINDIKANA: ' . $e->getMessage());
    logSystemError($conn, 'sms_reconcile.php', 'Kusoma SMS kumeshindikana: ' . $e->getMessage());
    exit(1);
}

$fika = 0; $feli = 0; $bado = 0; $hakuna_ripoti = 0; $makosa = 0;

foreach ($zinazosubiri as $m) {
    try {
        $r = kliqoGetSms((string) $m['kliqo_id']);
        if (!$r['ok']) {
            $makosa++;
            // 404 inamaanisha Kliqo hawaijui SMS hii - haiwezi kurekebishwa
            // kwa kuuliza tena, kwa hiyo tunaiacha ionekane.
            if ($r['http'] === 404) {
                recLog("  #{$m['id']} ({$m['phone']}): Kliqo hawaijui (404).");
            }
            continue;
        }

        $d       = $r['data'];
        $hali    = (string) ($d['status'] ?? '');
        $outcome = isset($d['outcome']) ? (string) $d['outcome'] : null;
        $sababu  = isset($d['reason']) ? (string) $d['reason'] : null;
        $bei     = isset($d['price_tzs']) ? (string) $d['price_tzs'] : null;
        $ecode   = isset($d['error_code']) ? (string) $d['error_code'] : null;

        // 'no_report' = imetumwa lakini mtandao haukuthibitisha kwa saa
        // 48. SIYO 'failed': SMS inaweza kuwa imefika kabisa. Tunaiacha
        // 'sent' na kuhifadhi outcome, ili tofauti ionekane.
        if ($outcome === 'no_report') {
            $hakuna_ripoti++;
            $hali_yetu = 'sent';
        } elseif ($hali === 'delivered' || $outcome === 'delivered') {
            $fika++;
            $hali_yetu = 'delivered';
        } elseif ($hali === 'failed' || $outcome === 'failed') {
            $feli++;
            $hali_yetu = 'failed';
            recLog("  #{$m['id']} ({$m['phone']}): IMEFELI - "
                 . ($sababu ?: '-') . ($ecode ? " [$ecode]" : ''));
        } else {
            $bado++;
            continue; // queued/sending - hakuna cha kubadilisha
        }

        $st = $conn->prepare(
            "UPDATE sms_messages
                SET hali = ?, outcome = ?, kosa = COALESCE(?, kosa),
                    price_tzs = COALESCE(?, price_tzs),
                    error_code = COALESCE(NULLIF(?, ''), error_code)
              WHERE id = ?");
        $sb = $sababu !== null ? mb_substr($sababu, 0, 255) : null;
        $ec = $ecode  !== null ? mb_substr($ecode, 0, 64)   : null;
        $mid = (int) $m['id'];
        $st->bind_param('sssssi', $hali_yetu, $outcome, $sb, $bei, $ec, $mid);
        $st->execute();
        $st->close();

    } catch (Throwable $e) {
        $makosa++;
        recLog("  #{$m['id']}: KOSA - " . $e->getMessage());
    }
}

if ($zinazosubiri) {
    recLog(sprintf('HALI: %d zimefika, %d zimefeli, %d bado zinaenda, %d hakuna ripoti, %d makosa (kati ya %d).',
        $fika, $feli, $bado, $hakuna_ripoti, $makosa, count($zinazosubiri)));
}

// ══════════════════════════════════════════════════════════════════
//  KAZI 2: 'pending' BILA kliqo_id — hatujui kama zilienda
// ══════════════════════════════════════════════════════════════════
// Hizi ni rekodi za ombi lililokatika mtandaoni. Hili ni SWALI LA
// PESA: kama SMS ilienda, pochi imekatwa na kutuma tena ni kulipa
// mara mbili. Reference YETU inarudi kwenye reads, hivyo tunaweza
// kuuliza badala ya kubahatisha.
try {
    $st = $conn->prepare(
        "SELECT id, reference, phone
           FROM sms_messages
          WHERE hali = 'pending'
            AND kliqo_id IS NULL
            AND created_at <  DATE_SUB(NOW(), INTERVAL ? SECOND)
            AND created_at >= DATE_SUB(NOW(), INTERVAL ? HOUR)
       ORDER BY created_at ASC
          LIMIT 50");
    $st->bind_param('ii', $changa, $zee);
    $st->execute();
    $zisizojulikana = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
} catch (Throwable $e) {
    $zisizojulikana = [];
}

if ($zisizojulikana) {
    recLog(sprintf('HAZIJULIKANI: %d SMS ambazo hatujui kama zilienda.', count($zisizojulikana)));
    $zilienda = 0; $hazikwenda = 0;

    foreach ($zisizojulikana as $m) {
        try {
            $r = kliqoFindByReference((string) $m['reference']);
            if (!$r['ok']) {
                continue; // tutajaribu mzunguko ujao
            }

            $matokeo = $r['data']['results'] ?? $r['data']['data'] ?? [];
            if (!is_array($matokeo)) {
                $matokeo = [];
            }

            if ($matokeo) {
                // SMS ILIENDA. Tunahifadhi id yake; mzunguko ujao
                // kazi ya kwanza itakamilisha hali. HATUTUMI TENA.
                $d = $matokeo[0];
                $st = $conn->prepare(
                    "UPDATE sms_messages
                        SET kliqo_id = ?, hali = 'sent',
                            segments = IF(? > 0, ?, segments),
                            price_tzs = COALESCE(?, price_tzs),
                            kosa = 'Ombi lilikatika mtandaoni, LAKINI SMS ilienda (imepatikana kwa reference).'
                      WHERE id = ?");
                $kid = isset($d['id']) ? mb_substr((string) $d['id'], 0, 64) : null;
                $seg = (int) ($d['segments'] ?? 0);
                $bei = isset($d['price_tzs']) ? (string) $d['price_tzs'] : null;
                $mid = (int) $m['id'];
                $st->bind_param('siisi', $kid, $seg, $seg, $bei, $mid);
                $st->execute();
                $st->close();
                $zilienda++;
                recLog("  #{$m['id']} ({$m['phone']}): ILIENDA (id={$kid}). Haitumwi tena.");
            } else {
                // HAIKUENDA. Salama kuiita 'failed'.
                $st = $conn->prepare(
                    "UPDATE sms_messages
                        SET hali = 'failed', error_code = 'network',
                            kosa = 'Ombi lilikatika mtandaoni na SMS HAIPO kwa Kliqo - haikuenda.'
                      WHERE id = ?");
                $mid = (int) $m['id'];
                $st->bind_param('i', $mid);
                $st->execute();
                $st->close();
                $hazikwenda++;
                recLog("  #{$m['id']} ({$m['phone']}): HAIKUENDA kabisa.");
            }
        } catch (Throwable $e) {
            recLog("  #{$m['id']}: KOSA - " . $e->getMessage());
        }
    }

    recLog(sprintf('HAZIJULIKANI JUMLA: %d zilienda, %d hazikwenda.', $zilienda, $hazikwenda));
}

// SMS zinazofeli nyingi mfululizo zinamaanisha kitu kimoja mara nyingi:
// salio la pochi limeisha. Key yetu HAINA wallet.view, hivyo
// HATUWEZI kuangalia salio - hii ndiyo dalili pekee tuliyo nayo.
if ($feli > 0 && $fika === 0 && count($zinazosubiri) >= 5) {
    logSystemError($conn, 'sms_reconcile.php',
        "SMS $feli zimefeli na HAKUNA iliyofika. Angalia salio la pochi ya Kliqo "
      . '(API yetu haina scope ya wallet.view, hivyo haliwezi kuulizwa).',
        ['context' => ['zimefeli' => $feli, 'jumla' => count($zinazosubiri)]]);
}

exit(0);
