<?php
/**
 * ptp_backup_download.php — Hatua ya 3 (c)
 * ---------------------------------------------------------------------
 * Hupakua backup ya config kama faili la maandishi.
 *
 * Kwa nini inahitajika SASA: andiko kwenye router bado halijaruhusiwa,
 * hivyo njia pekee ya kurudi nyuma leo ni mtu kufungua Winbox na
 * kurudisha kwa mkono. Bila kupakua, backup ingekuwa imefungwa kwenye
 * database bila faida - "tunayo nakala" isiyoweza kutumika.
 *
 * **HAIGUSI ROUTER HATA KIDOGO.** Inasoma database pekee.
 *
 * Usalama: inathibitisha umiliki ndani ya query inayochukua maudhui,
 * hivyo kubadilisha `id` kwenye URL hakuonyeshi backup ya reseller
 * mwingine.
 * ---------------------------------------------------------------------
 */

session_start();
include 'auth_check.php';
include 'login_signup.php';            // $conn
require_once 'config.php';
require_once 'ptp_router_helper.php';

$user_id   = (int) $_SESSION['user_id'];
$backup_id = (int) ($_GET['id'] ?? 0);

$bk = ptpGetBackupText($user_id, $conn, $backup_id);
if (!$bk) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Backup haipo au si yako.\n";
    exit();
}

// Jina la faili lisiwe na herufi za hatari - linatoka kwenye database,
// na identity ya router inawekwa na mtumiaji.
$jina = preg_replace('/[^A-Za-z0-9._-]/', '_',
            ($bk['identity'] ?: 'router') . '-' . str_replace([' ', ':'], ['_', ''], $bk['taken_at']));
$jina = substr($jina, 0, 80) . '.rsc';

$kichwa = "# Tech5G: backup ya config\n"
        . '# Router:  ' . ($bk['identity'] ?: '(haijulikani)') . "\n"
        . '# Endpoint: ' . $bk['endpoint_jina'] . "\n"
        . '# RouterOS: ' . ($bk['ros_version'] ?: '(haijulikani)') . "\n"
        . '# Ilichukuliwa: ' . $bk['taken_at'] . "\n"
        . "#\n"
        . "# ONYO: HII HAIWEZI KUENDESHWA KAMA ILIVYO kwenye router yenye\n"
        . "# config. Imejaa mistari ya `add` - ukiiendesha juu ya config\n"
        . "# iliyopo, unapata NAKALA MBILI za kila kitu, siyo config ya\n"
        . "# zamani. Itumie kuSOMA na kurudisha sehemu unayohitaji kwa\n"
        . "# mkono, au kwenye router iliyofanyiwa reset.\n"
        . "#\n\n";

$maudhui = $kichwa . $bk['config_text'] . "\n";

header('Content-Type: text/plain; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $jina . '"');
header('Content-Length: ' . strlen($maudhui));
header('X-Content-Type-Options: nosniff');
echo $maudhui;
