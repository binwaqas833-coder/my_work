<?php
/**
 * router_safety.php — ulinzi wa kuandika kwenye router
 * =====================================================================
 * Faili hii ina kila kitu kinachofanya ANDIKO kwenye MikroTik liwe
 * salama. Ilitokana na kazi ya PtP iliyoondolewa, lakini HAIHUSIANI na
 * PtP: ni ulinzi wa router kwa ujumla, na sasa inatumiwa na PPPoE,
 * ambayo ndiyo njia ya KWANZA kabisa inayoandika kwenye router.
 *
 * Kanuni tatu, zote zimejifunzwa kwa gharama:
 *
 *  1. KUSOMA kunapita kwenye whitelist, na kila amri lazima iishie
 *     /print. Hata amri ikiongezwa kimakosa kwenye whitelist, ulinzi
 *     wa pili unaikataa.
 *
 *  2. SNAPSHOT siyo /export. RouterOS HAIRUDISHI /export kupitia API -
 *     imethibitishwa kwenye router NANE za production (RouterOS 7.20
 *     hadi 7.25): jibu ni safu TUPU, bila kosa. Snapshot inajengwa
 *     kutoka /print.
 *
 *  3. Kila kinachobadilika chenyewe LAZIMA kiondolewe kwenye snapshot.
 *     Mtego huu umejirudia MARA TATU:
 *        sha256 ghafi -> muda wa /export
 *        kaunta za trafiki -> rx-byte, fp-tx-byte
 *        safu za dynamic -> queue za hotspot, route za DHCP
 *     Dalili ni ileile kila mara: kitu kisicho config kinaingia kwenye
 *     kipimo cha config, na lango linajifunga lenyewe milele.
 *
 * ⚠️ HATARI ILIYO WAZI: kwenye router 3 kati ya 7 snapshot mbili
 *    zilitofautiana mara MOJA kwenye jaribio la kundi, lakini
 *    HAIKUJIRUDIA kwenye majaribio 5 mfululizo kwa kila moja, wala
 *    haikusababishwa na /export. Sababu HAIJAJULIKANA. Kwa hiyo lango
 *    hili bado halijathibitishwa kikamilifu, na LAZIMA lithibitishwe
 *    tena kabla ya andiko la kwanza kwenye router ya mteja.
 */

if (!defined('RTR_BACKUP_MIN_MISTARI')) define('RTR_BACKUP_MIN_MISTARI', 5);
if (!defined('RTR_CONFIG_TAG'))         define('RTR_CONFIG_TAG', 'tech5g');

const RTR_READ_ONLY_COMMANDS = [
    '/system/identity/print',
    '/system/resource/print',
    '/system/routerboard/print',
    '/interface/print',
    '/interface/ethernet/print',
    '/interface/wireless/print',
    '/interface/wireless/registration-table/print',
    '/ip/address/print',
    '/ip/route/print',
    '/ip/neighbor/print',
    // Hatua ya 7: sehemu ambazo mfumo HUANDIKA. Snapshot lazima
    // izifunike, la sivyo lango la andiko lingekuwa linakagua kitu
    // kingine kisichohusiana na kile kinachobadilishwa.
    '/queue/simple/print',
    '/routing/ospf/instance/print',
    '/routing/ospf/area/print',
    '/routing/ospf/interface-template/print',
];

/**
 * Funguo zinazobadilika kila sekunde na HAZIHUSIANI na config.
 *
 * Hizi ni kaunta za trafiki na hali ya muda. Zikibaki kwenye snapshot,
 * snapshot mbili zilizochukuliwa sekunde mbili tofauti zinaonekana
 * TOFAUTI, na lango la andiko (ptpWriteAllowed) lingefungwa MILELE -
 * kosa lilelile nililokwisha rekebisha mara moja lilipokuwa sha256
 * ghafi. Imethibitishwa kwenye router halisi: tofauti pekee kati ya
 * usomaji mbili ilikuwa fp-rx-byte/fp-tx-byte na kaunta za paketi.
 */
const RTR_SNAPSHOT_IGNORE = [
    'rx-byte', 'tx-byte', 'rx-packet', 'tx-packet', 'rx-drop', 'tx-drop',
    'rx-error', 'tx-error', 'fp-rx-byte', 'fp-tx-byte', 'fp-rx-packet',
    'fp-tx-packet', 'fp-rps-drop', 'tx-queue-drop', 'last-link-up-time',
    'last-link-down-time', 'link-downs', 'uptime', 'free-memory',
    'free-hdd-space', 'cpu-load', 'bad-blocks', 'write-sect-total',
    'write-sect-since-reboot', 'bytes', 'packets', 'queued-bytes',
    // 'running' ni HALI ya link, siyo config. Interface ya wireless
    // hupanda na kushuka yenyewe; ikihesabiwa kama config, lango
    // lingefungwa kila link inapoyumba.
    'running', 'inactive',
    'queued-packets', 'rate', 'packet-rate', 'total-bytes', 'total-packets',
];

/** Sehemu zinazounda snapshot ya config, kwa mpangilio thabiti. */
const RTR_SNAPSHOT_SECTIONS = [
    '/system/identity/print',
    '/ip/address/print',
    '/ip/route/print',
    '/interface/print',
    '/queue/simple/print',
    '/routing/ospf/instance/print',
    '/routing/ospf/area/print',
    '/routing/ospf/interface-template/print',
];

/**
 * Huchuja jina la interface ya RouterOS.
 *
 * Majina haya huingia kwenye amri za RouterOS, hivyo hayawezi kuwa
 * kitu chochote. RouterOS yenyewe inakubali herufi, namba, nukta,
 * mstari na kistari-chini pekee.
 *
 * ⚠️ AINA YA KURUDISHA SI `?string` KWA MAKUSUDI. Ukaguzi huu uliishi
 * kwenye ptp_topology.php (iliyoondolewa) na ulikuwa `?string`, na hiyo ilifanya
 * usifanye kazi KABISA: PHP kwenye hali dhaifu hubadilisha `false`
 * kuwa `""` ikiwa aina ni `?string`, hivyo tawi la `=== false`
 * halikufikiwa hata mara moja na jina lenye kosa lilihifadhiwa kama
 * tungo tupu kimyakimya — kisha amri ya `interface=` ilitoka bila
 * thamani. Jaribio liko kwenye tests/test_ptp_resilience.php.
 *
 * null = hakuna jina (ni halali); false = jina lenye kosa.
 */
function rtrChujaIface($v): string|false|null
{
    $v = trim((string) $v);
    if ($v === '') return null;
    return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $v) ? $v : false;
}

/** Hukwepa herufi kwa ajili ya maandishi ya ndani ya " " ya RouterOS. */
function rtrRosEscape(string $txt): string
{
    return str_replace(['\\', '"', '$', "\n", "\r"],
                       ['\\\\', '\\"', '\\$', '', ''], $txt);
}

/**
 * Lango LA PEKEE la kuzungumza na router ya PtP.
 *
 * Inakataa amri yoyote isiyo kwenye whitelist, na pia amri yoyote
 * isiyoishia na `/print` (ulinzi wa pili, ikiwa mtu ataongeza amri
 * mbaya kwenye whitelist bila kufikiri).
 *
 * @return array|null  safu ya matokeo, au null ikiwa amri imekataliwa
 */
function rtrRead($API, string $command, array $args = []): ?array
{
    if (!in_array($command, RTR_READ_ONLY_COMMANDS, true)) {
        return null;                       // haipo kwenye whitelist
    }
    if (substr($command, -6) !== '/print') {
        return null;                       // ulinzi wa pili
    }
    if (!$API || !$API->connected) {
        return null;
    }
    $out = $API->comm($command, $args);
    return is_array($out) ? $out : [];
}

/**
 * Snapshot ya config kutoka amri za KUSOMA pekee.
 *
 * ⚠️ KWA NINI SIYO `/export`:
 * `/export` ni amri ya console. RouterOS HAIRUDISHI matokeo yake
 * kupitia API hata kidogo - imethibitishwa kwenye RouterOS 7.23.2
 * halisi (2026-12-09): `$API->comm('/export')` inarudisha SAFU TUPU,
 * bila kosa. Kwa hiyo ptpExportConfig() haikuwahi kufanya kazi tangu
 * ijengwe Hatua ya 3b; ilishughulikia maumbo matatu ya jibu ambayo
 * HAYATOKEI. Njia pekee ya /export halisi ni SSH (bandari 22 iko wazi
 * kwenye router, SSH-2.0-ROSSSH), lakini hiyo inahitaji akidi za SSH
 * ambazo hazipo kwenye database.
 *
 * Kwa hiyo snapshot hii inajengwa kutoka `/print` za whitelist -
 * kusoma tu, kwa akidi zilizopo. SIYO config NZIMA: inafunika sehemu
 * ambazo mfumo HUANDIKA (anwani, route, interface, queue, OSPF).
 * Hiyo ndiyo inayohitajika kwa lango la andiko - kujua kama kile
 * tunachokwenda kubadilisha bado ni kile tulichokiona.
 *
 * Umbo ni mistari iliyopangwa, hivyo inalinganishwa na rtrConfigDiff()
 * kama maandishi ya kawaida.
 */
function rtrConfigSnapshot($API): ?string
{
    if (!$API || !$API->connected) return null;

    $mistari = [];
    $sehemu_zilizopatikana = 0;

    foreach (RTR_SNAPSHOT_SECTIONS as $amri) {
        $out = rtrRead($API, $amri);
        if ($out === null) continue;          // haipo kwenye whitelist
        $sehemu_zilizopatikana++;

        $za_sehemu = [];
        foreach ($out as $safu) {
            if (!is_array($safu)) continue;

            /* Safu za DYNAMIC haziwezi kuingia kwenye snapshot.
             *
             * Hizi hazikuwekwa na mtu - RouterOS inazitengeneza yenyewe:
             * route za DHCP, anwani za DHCP client, na - muhimu zaidi -
             * queue za hotspot zinazozaliwa kila mteja anapoingia na
             * kufa anapotoka. Kwenye router halisi (10.60.0.16) route
             * ZOTE 5 na queue ZOTE 4 zilikuwa dynamic.
             *
             * Zikiingia, snapshot inabadilika kila mteja anapoungana,
             * na lango la andiko lingefungwa kwa sababu isiyohusiana
             * KABISA na config. Hii ndiyo sababu ya tatu ya mtego
             * uleule - baada ya sha256 ghafi na kaunta za trafiki.
             *
             * `/export` ya RouterOS yenyewe huziacha nje kwa sababu
             * hiyohiyo: siyo config, ni hali ya sasa.
             */
            if (isset($safu['dynamic']) && $safu['dynamic'] === 'true') continue;

            $safi = [];
            foreach ($safu as $k => $v) {
                if (in_array($k, RTR_SNAPSHOT_IGNORE, true)) continue;
                if (!is_scalar($v)) continue;
                $safi[$k] = (string) $v;
            }
            if (!$safi) continue;
            ksort($safi);                      // mpangilio thabiti
            $vipande = [];
            foreach ($safi as $k => $v) $vipande[] = $k . '=' . $v;
            $za_sehemu[] = $amri . ' ' . implode(' ', $vipande);
        }
        sort($za_sehemu);                      // mpangilio wa RouterOS hautegemewi
        $mistari = array_merge($mistari, $za_sehemu);
    }

    // Router iliyojibu lakini haikutoa sehemu YOYOTE siyo snapshot -
    // ni hitilafu. Kuihifadhi kama "backup" kungedanganya zaidi ya
    // kutokuwa na backup kabisa.
    if ($sehemu_zilizopatikana === 0) return null;
    if (!$mistari) return null;
    if (count($mistari) < RTR_BACKUP_MIN_MISTARI) return null;

    return implode("\n", $mistari);
}

/** Mistari inayofanana mwanzoni mwa safu mbili. */
function _rtrMwanzoSawa(array $a, array $b): int
{
    $n = min(count($a), count($b));
    for ($i = 0; $i < $n; $i++) if ($a[$i] !== $b[$i]) return $i;
    return $n;
}

/**
 * LCS ya safu mbili ndogo. Inarudisha jozi za index zinazolingana.
 * Ina kinga ya ukubwa: config kubwa mno inarudisha null, na mwitaji
 * anaonyesha "zote zimebadilika" badala ya kutumia GB ya kumbukumbu.
 */
function _rtrLcs(array $a, array $b): ?array
{
    $n = count($a); $m = count($b);
    if ($n * $m > 400000) return null;          // kinga ya kumbukumbu
    if ($n === 0 || $m === 0) return [];

    $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $dp[$i][$j] = ($a[$i] === $b[$j])
                ? $dp[$i + 1][$j + 1] + 1
                : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
        }
    }
    $jozi = []; $i = 0; $j = 0;
    while ($i < $n && $j < $m) {
        if ($a[$i] === $b[$j])            { $jozi[] = [$i, $j]; $i++; $j++; }
        elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) $i++;
        else                                        $j++;
    }
    return $jozi;
}

/**
 * Tofauti kati ya config mbili, mstari kwa mstari.
 *
 * Inarudisha:
 *   ['ondolewa' => [['no'=>int,'txt'=>string], ...],   // vilivyokuwepo
 *    'ongezwa'  => [['no'=>int,'txt'=>string], ...],   // vilivyoongezwa
 *    'sawa'     => int,
 *    'imebadilika' => bool,
 *    'kubwa_mno'   => bool]                            // LCS imerukwa
 *
 * Namba za mistari ni za binadamu (zinaanzia 1).
 */
function rtrConfigDiff(string $zamani, string $sasa): array
{
    // Mistari ya muda ya RouterOS (`# dec/08/2026 10:40:02 by RouterOS`)
    // inabadilika KILA export. Bila kuiondoa, kila diff ingeonyesha
    // mabadiliko wakati hakuna lolote lililobadilika.
    $safisha = function (string $txt): array {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $txt) as $mstari) {
            $t = rtrim($mstari);
            if ($t === '') continue;
            if (preg_match('/^#\s*\w{3}\/\d{2}\/\d{4}\s/', $t)) continue;
            $out[] = $t;
        }
        return $out;
    };

    $a = $safisha($zamani);
    $b = $safisha($sasa);

    $mwanzo = _rtrMwanzoSawa($a, $b);
    $a2 = array_slice($a, $mwanzo);
    $b2 = array_slice($b, $mwanzo);
    $mwisho = _rtrMwanzoSawa(array_reverse($a2), array_reverse($b2));
    $katiA  = array_slice($a2, 0, count($a2) - $mwisho);
    $katiB  = array_slice($b2, 0, count($b2) - $mwisho);

    $ondolewa = []; $ongezwa = []; $kubwa_mno = false;
    $jozi = _rtrLcs(array_values($katiA), array_values($katiB));

    if ($jozi === null) {
        $kubwa_mno = true;
        foreach ($katiA as $k => $t) $ondolewa[] = ['no' => $mwanzo + $k + 1, 'txt' => $t];
        foreach ($katiB as $k => $t) $ongezwa[]  = ['no' => $mwanzo + $k + 1, 'txt' => $t];
    } else {
        $sawaA = []; $sawaB = [];
        foreach ($jozi as [$i, $j]) { $sawaA[$i] = true; $sawaB[$j] = true; }
        foreach ($katiA as $k => $t)
            if (!isset($sawaA[$k])) $ondolewa[] = ['no' => $mwanzo + $k + 1, 'txt' => $t];
        foreach ($katiB as $k => $t)
            if (!isset($sawaB[$k])) $ongezwa[]  = ['no' => $mwanzo + $k + 1, 'txt' => $t];
    }

    return [
        'ondolewa'    => $ondolewa,
        'ongezwa'     => $ongezwa,
        'sawa'        => count($a) - count($ondolewa),
        'imebadilika' => (bool) ($ondolewa || $ongezwa),
        'kubwa_mno'   => $kubwa_mno,
    ];
}

/**
 * WAVU WA USALAMA ("commit confirmed").
 *
 * Hutengeneza scheduler ya RouterOS inayoendesha amri za KURUDISHA
 * baada ya dakika $dakika, kisha kujifuta. Mtiririko:
 *
 *   1. weka scheduler (amri ya 'weka')
 *   2. fanya mabadiliko yako
 *   3. bado unaifikia router? futa scheduler (amri ya 'futa')
 *      link imekatika? scheduler inafyatuka, config inarudi,
 *      link inarudi - HAKUNA SAFARI.
 *
 * Hatua ya 1 ni ANDIKO. Ndiyo andiko la KWANZA litakaloruhusiwa
 * kwenye router ya PtP, na kwa makusudi: wavu unakuja kabla ya kitu
 * kinachohitaji wavu.
 *
 * @param string[] $amri_za_kurudisha amri za RouterOS za kurudisha hali
 * @return array|null ['jina','weka','futa','dakika'] au null kwa pingamizi
 */
function rtrSafetyNetScript(array $amri_za_kurudisha, int $dakika = 5,
                            string $kiambishi = 'ptp-revert'): ?array
{
    if ($dakika < 1 || $dakika > 60) return null;    // nje ya mantiki
    $amri = array_values(array_filter(array_map('trim', $amri_za_kurudisha),
                                      fn($x) => $x !== ''));
    if (!$amri) return null;

    // Jina fupi, salama, la kipekee - scheduler nyingi haziwezi kuchanganyika
    $jina = $kiambishi . '-' . substr(hash('sha256', implode("\n", $amri)), 0, 8);

    // on-event inajifuta YENYEWE kwanza, ndipo inarudisha. Ikiwa
    // kurudisha kutashindwa, scheduler haitajaribu tena milele.
    $tukio = sprintf('/system scheduler remove [find name="%s"]; %s',
                     $jina, implode('; ', $amri));

    // `interval=Nm` PEKEE, bila `start-time`. RouterOS inaanza kuhesabu
    // mara tu scheduler inapowekwa, hivyo kufyatuka kwa kwanza ni baada
    // ya dakika N - jambo lililo wazi na linalotabirika.
    // `start-time=startup` INGEKUWA na maana tata kwenye router
    // iliyowashwa siku nyingi zilizopita, hivyo haitumiki.
    $weka = sprintf(
        '/system scheduler add name="%s" interval=%dm on-event="%s" comment="%s"',
        $jina, $dakika, rtrRosEscape($tukio),
        'Tech5G: wavu wa usalama. Ikifyatuka, mabadiliko yamerudishwa.');

    $futa = sprintf('/system scheduler remove [find name="%s"]', $jina);

    return ['jina' => $jina, 'weka' => $weka, 'futa' => $futa, 'dakika' => $dakika];
}
