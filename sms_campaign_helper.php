<?php
/**
 * sms_campaign_helper.php
 * ------------------------------------------------------------------
 * Kampeni za SMS: kujenga orodha, kukadiria bei, na kutuma kwa batch.
 *
 * Maelezo ya KWA NINI tunajenga kwetu badala ya kutumia campaign API
 * ya Kliqo yako kwenye migrations/2026-12-09_sms_campaigns.sql (sababu
 * nne zilizothibitishwa kwa kuijaribu live).
 *
 * ── HATUA NNE, NA MOJA PEKEE INAYOTUMIA PESA ──
 *
 *   1. smsCampTengeneza()  - kuandika draft. Hakuna kinachotumwa.
 *   2. smsCampThibitisha() - kujenga orodha + bei. Hakuna kinachotumwa.
 *   3. smsCampAnzisha()    - kuruhusu. Hakuna kinachotumwa BADO.
 *   4. smsCampTumaBatch()  - HII inatuma na kutumia pesa.
 *
 * Hatua 2 inapiga PICHA ya orodha. Kwa nini picha na siyo query
 * inayokimbia wakati wa kutuma: orodha ikibadilika kati ya "nimeona
 * bei TSh 21,340" na "tuma", mtumiaji amelipia kitu ambacho hakuona.
 * Picha inafanya bei iliyoonyeshwa kuwa bei halisi.
 *
 * ── SALIO LIKIISHA, TUNASIMAMA. HATUFELI 900 ──
 *
 * Key yetu haina scope ya wallet.view, hivyo salio linajulikana TU
 * wakati wa kutuma (402). Kampeni ya wapokeaji 970 ikifika 402 kwa wa
 * 300, wa 301 hadi 970 SIYO "wameshindikana" - hawajatumiwa bado.
 * Kuwaita 'failed' kungemaanisha hawatajaribiwa tena na mtumiaji
 * angeona "670 zimeshindikana" wakati tatizo ni salio pekee.
 *
 * Hivyo 402 INASIMAMISHA kampeni (hali='paused',
 * sababu_kusimama='insufficient_funds'). Salio likiongezwa, kampeni
 * inaendelea pale ilipoishia - wapokeaji waliobaki bado 'pending'.
 * Hii ni tabia ILE ILE ya Kliqo wenyewe (pause_reason) kwa makusudi.
 *
 * ── KUTUMA MARA MBILI ──
 *
 * Reference ni 'SMS-CAMP-{campaign_id}-{recipient_id}', na
 * sms_messages.reference ina UNIQUE KEY. Hivyo cron mbili
 * zinazokimbia pamoja, au batch iliyorudiwa, HAZIWEZI kutuma mbili -
 * ya pili inagonga duplicate key bila kugusa mtandao.
 * ------------------------------------------------------------------
 */

require_once __DIR__ . '/config.php';

if (!function_exists('smsTuma')) {
    require_once __DIR__ . '/sms_helper.php';
}

/** Wapokeaji kwa batch moja. Kila mmoja ni ombi moja la HTTP. */
if (!defined('SMS_CAMP_BATCH')) define('SMS_CAMP_BATCH', 50);

/** Kikomo cha orodha. Kinga ya kuandika rekodi laki moja kwa bahati mbaya. */
if (!defined('SMS_CAMP_KIKOMO')) define('SMS_CAMP_KIKOMO', 5000);

/**
 * KAMPENI NI ZA ADMIN PEKEE.
 *
 * ── KWA NINI ──
 *
 * Kliqo wana pochi MOJA ya biashara yote ya Tech5G. Hakuna pochi kwa
 * kila reseller. Hivyo kampeni ya reseller inatumia PESA ZA TECH5G,
 * siyo zake.
 *
 * Bila lango hili, kila reseller angeweza kutuma kampeni kwa wateja
 * wake WOTE, mara nyingi apendavyo. Kinga ya nakala ni ya KAMPENI
 * MOJA, hivyo kampeni MPYA kwa watu wale wale ni gharama mpya kila
 * mara. Mmoja angeweza kumaliza salio kwa matangazo yake, na dalili
 * ya kwanza ingekuwa 402 inayosimamisha kampeni ya mtu MWINGINE.
 *
 * SMS za KIAUTOMATIKI (onyo la kuisha, taarifa ya kukatwa,
 * uthibitisho wa malipo) HAZIGUSWI na lango hili: hizo ni huduma ya
 * Tech5G ikifanya kazi, na ni sawa Tech5G kuzilipia. Lango ni kwa
 * matangazo ya hiari pekee.
 *
 * ── HII NI HATUA YA MUDA ──
 *
 * Suluhisho la kudumu ni kujua NANI ANALIPA: Tech5G kwa mipaka, au
 * reseller kutoka salio lake. Hilo ni uamuzi wa kibiashara, siyo wa
 * kiufundi, na linagusa pesa - hivyo halikubahatishwa. Mara
 * ukiamuliwa, badilisha HAPA (sehemu moja), siyo kwenye ukurasa.
 */
if (!defined('SMS_CAMP_ADMIN_PEKEE')) define('SMS_CAMP_ADMIN_PEKEE', true);

/**
 * Je mtumiaji huyu anaruhusiwa kutengeneza/kutuma kampeni?
 *
 * Ipo kama function yenye jina ili sera iwe SEHEMU MOJA
 * inayojaribiwa, badala ya `if` iliyotapakaa kwenye ukurasa.
 */
function smsCampRuhusaKutuma(bool $is_admin): bool
{
    return SMS_CAMP_ADMIN_PEKEE ? $is_admin : true;
}

// ══════════════════════════════════════════════════════════════════
//  1. KUBINAFSISHA
// ══════════════════════════════════════════════════════════════════

/**
 * Weka {{jina}} na {{namba}} kwenye ujumbe.
 *
 * Tunatumia muundo ULE ULE wa Kliqo ({{...}}) ili mtu aliyejifunza
 * console yao asihitaji kujifunza kingine.
 *
 * Jina likiwa tupu, tunatumia 'Mteja' - siyo kuacha '{{jina}}'
 * ikionekana kwenye simu ya mteja. Kliqo wenyewe wana 'name_fallback'
 * kwa sababu ile ile.
 */
function smsCampBinafsisha(string $ujumbe, ?string $jina, string $phone): string
{
    $jina_fupi = smsJinaFupi($jina, 'Mteja');

    return str_replace(
        ['{{jina}}', '{{name}}', '{{first_name}}', '{{namba}}', '{{phone}}'],
        [$jina_fupi, $jina_fupi, $jina_fupi, kliqoLocalPhone($phone), kliqoLocalPhone($phone)],
        $ujumbe
    );
}

/** Je ujumbe bado una {{...}} ambayo hatujui? */
function smsCampVigezoVisivyojulikana(string $ujumbe): array
{
    if (!preg_match_all('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/', $ujumbe, $m)) {
        return [];
    }
    $zinazojulikana = ['jina', 'name', 'first_name', 'namba', 'phone'];
    return array_values(array_unique(array_diff($m[1], $zinazojulikana)));
}

// ══════════════════════════════════════════════════════════════════
//  2. CHANZO CHA WAPOKEAJI
// ══════════════════════════════════════════════════════════════════

/** Majina ya malengo kwa Kiswahili, kwa UI. */
const SMS_CAMP_MALENGO = [
    'ppp_active'     => 'Wateja wa PPPoE walio hai',
    'ppp_expiring'   => 'PPPoE: muda unaisha karibu',
    'hotspot_recent' => 'Hotspot: walionunua hivi karibuni',
    'hotspot_all'    => 'Hotspot: walionunua wakati wowote',
    'manual'         => 'Orodha yangu mwenyewe',
];

/**
 * Soma wapokeaji ghafi kutoka chanzo kilichochaguliwa.
 *
 * KILA query imefungwa kwa user_id. Reseller HAWEZI kutuma SMS kwa
 * wateja wa reseller mwingine - hiyo ni sheria ya tenancy ya mfumo
 * wote, na SMS siyo mahali pa kuivunja.
 *
 * $is_admin = true inaondoa kifungo hicho KWA MAKUSUDI (admin anaweza
 * kutuma kwa wote), na ndiyo maana inapitishwa wazi badala ya
 * kudhaniwa.
 */
function smsCampChanzo($conn, int $user_id, string $lengo, int $siku, ?string $namba_mkono,
                       bool $is_admin = false): array
{
    $kikomo = SMS_CAMP_KIKOMO;

    // ── Orodha ya mkono ──
    if ($lengo === 'manual') {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) $namba_mkono) as $n) {
            $n = trim($n);
            if ($n !== '') {
                $out[] = ['phone' => $n, 'jina' => null];
            }
        }
        return array_slice($out, 0, $kikomo);
    }

    $kifungo = $is_admin ? '' : ' AND user_id = ?';

    switch ($lengo) {
        case 'ppp_active':
            $sql = "SELECT simu AS phone, jina_kamili AS jina
                      FROM ppp_customers
                     WHERE hali = 'active' AND simu IS NOT NULL AND simu <> ''"
                 . str_replace('user_id', 'user_id', $kifungo)
                 . " ORDER BY id DESC LIMIT ?";
            $aina = $is_admin ? 'i' : 'ii';
            break;

        case 'ppp_expiring':
            $sql = "SELECT simu AS phone, jina_kamili AS jina
                      FROM ppp_customers
                     WHERE hali = 'active' AND simu IS NOT NULL AND simu <> ''
                       AND paid_until IS NOT NULL AND paid_until > NOW()
                       AND paid_until <= DATE_ADD(NOW(), INTERVAL ? DAY)"
                 . $kifungo
                 . " ORDER BY paid_until ASC LIMIT ?";
            $aina = $is_admin ? 'ii' : 'iii';
            break;

        case 'hotspot_recent':
            // Walionunua KWA MAFANIKIO. 'completed' pekee - mtu
            // ambaye malipo yake yalishindikana hajawa mteja.
            $sql = "SELECT phone, NULL AS jina
                      FROM payment_transactions
                     WHERE status = 'completed' AND phone IS NOT NULL AND phone <> ''
                       AND created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)"
                 . $kifungo
                 . " GROUP BY phone ORDER BY MAX(created_at) DESC LIMIT ?";
            $aina = $is_admin ? 'ii' : 'iii';
            break;

        case 'hotspot_all':
            $sql = "SELECT phone, NULL AS jina
                      FROM payment_transactions
                     WHERE status = 'completed' AND phone IS NOT NULL AND phone <> ''"
                 . $kifungo
                 . " GROUP BY phone ORDER BY MAX(created_at) DESC LIMIT ?";
            $aina = $is_admin ? 'i' : 'ii';
            break;

        default:
            return [];
    }

    // Jenga vigezo kwa mpangilio ule ule wa '?' kwenye SQL.
    $params = [];
    if (in_array($lengo, ['ppp_expiring', 'hotspot_recent'], true)) {
        $params[] = $siku;
    }
    if (!$is_admin) {
        $params[] = $user_id;
    }
    $params[] = $kikomo;

    $st = $conn->prepare($sql);
    $st->bind_param($aina, ...$params);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    return $rows;
}

// ══════════════════════════════════════════════════════════════════
//  3. KUTENGENEZA NA KUTHIBITISHA
// ══════════════════════════════════════════════════════════════════

/** Andika kampeni mpya kama draft. Hakuna kinachotumwa. */
function smsCampTengeneza($conn, int $user_id, array $d, ?int $created_by = null): int
{
    $st = $conn->prepare(
        "INSERT INTO sms_campaigns
            (user_id, jina, ujumbe, lengo, lengo_siku, namba_mkono, scheduled_at, created_by)
         VALUES (?,?,?,?,?,?,?,?)"
    );
    $jina   = mb_substr(trim($d['jina']), 0, 150);
    $ujumbe = trim($d['ujumbe']);
    $lengo  = $d['lengo'];
    $siku   = (int) ($d['lengo_siku'] ?? 30);
    $mkono  = $d['namba_mkono'] ?? null;
    $sched  = $d['scheduled_at'] ?? null;
    $st->bind_param('isssissi', $user_id, $jina, $ujumbe, $lengo, $siku, $mkono, $sched, $created_by);
    $st->execute();
    $id = (int) $conn->insert_id;
    $st->close();
    return $id;
}

function smsCampPata($conn, int $user_id, int $id, bool $is_admin = false): ?array
{
    $sql = "SELECT * FROM sms_campaigns WHERE id = ?" . ($is_admin ? '' : ' AND user_id = ?') . " LIMIT 1";
    $st  = $conn->prepare($sql);
    if ($is_admin) { $st->bind_param('i', $id); }
    else           { $st->bind_param('ii', $id, $user_id); }
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

/**
 * Jenga orodha ya wapokeaji na kadiria bei.
 *
 * Hii ni hatua inayojibu swali "nani atapata, nani hatapata, na
 * itagharimu kiasi gani" - KABLA ya kutumia pesa. Haitumi chochote.
 *
 * Inaweza kuitwa tena: inafuta orodha ya awali na kujenga mpya, kwa
 * sababu ujumbe au lengo linaweza kuwa limebadilika (na urefu wa
 * ujumbe NDIYO bei).
 */
function smsCampThibitisha($conn, int $user_id, int $campaign_id, bool $is_admin = false): array
{
    $k = smsCampPata($conn, $user_id, $campaign_id, $is_admin);
    if (!$k) {
        return ['ok' => false, 'kosa' => 'Kampeni haipo.'];
    }
    if (in_array($k['hali'], ['running', 'completed', 'partially_failed', 'cancelled'], true)) {
        return ['ok' => false, 'kosa' => 'Kampeni hii haiwezi kuthibitishwa tena (hali: ' . $k['hali'] . ').'];
    }

    $visivyojulikana = smsCampVigezoVisivyojulikana($k['ujumbe']);
    if ($visivyojulikana) {
        return ['ok' => false,
                'kosa' => 'Ujumbe una vigezo tusiyoyajua: {{' . implode('}}, {{', $visivyojulikana)
                        . '}}. Tunajua {{jina}} na {{namba}} pekee.'];
    }

    $ghafi = smsCampChanzo($conn, (int) $k['user_id'], $k['lengo'], (int) $k['lengo_siku'],
                           $k['namba_mkono'], $is_admin);

    // ── Chuja: namba mbovu na nakala ──
    // UNIQUE KEY (campaign_id, phone) ingezuia nakala yenyewe, lakini
    // tunazihesabu hapa ili mtumiaji AONE kwamba kati ya 970 kuna 180
    // nakala - mteja aliyelipa mara 5 yuko mara 5 kwenye malipo.
    $achwa = ['namba_mbovu' => 0, 'nakala' => 0];
    $safi  = [];
    $zilizoonekana = [];

    foreach ($ghafi as $r) {
        $p = kliqoLocalPhone((string) $r['phone']);
        if (!kliqoPhoneValid($p)) { $achwa['namba_mbovu']++; continue; }
        if (isset($zilizoonekana[$p])) { $achwa['nakala']++; continue; }
        $zilizoonekana[$p] = true;
        $safi[] = ['phone' => $p, 'jina' => $r['jina'] ?? null];
    }

    // ── Andika picha ──
    $conn->begin_transaction();
    try {
        $st = $conn->prepare("DELETE FROM sms_campaign_recipients WHERE campaign_id = ?");
        $st->bind_param('i', $campaign_id);
        $st->execute(); $st->close();

        $sehemu_jumla = 0;
        $st = $conn->prepare(
            "INSERT INTO sms_campaign_recipients (campaign_id, phone, jina, ujumbe, sehemu)
             VALUES (?,?,?,?,?)"
        );
        foreach ($safi as $r) {
            $u   = smsCampBinafsisha($k['ujumbe'], $r['jina'], $r['phone']);
            $seg = kliqoSegments($u);
            $sehemu_jumla += $seg;
            $st->bind_param('isssi', $campaign_id, $r['phone'], $r['jina'], $u, $seg);
            $st->execute();
        }
        $st->close();

        // Bei: HATUWEZI kuiuliza Kliqo (quote ni 404 kwa business keys,
        // wallet.view haipo). Hivyo ni kadirio kutoka bei ya SMS moja
        // tunayoijua. Ni KADIRIO, na UI inasema hivyo.
        $bei = SMS_BEI_KWA_SEHEMU > 0 ? $sehemu_jumla * SMS_BEI_KWA_SEHEMU : null;

        $hali = $safi ? 'ready' : 'draft';
        $st = $conn->prepare(
            "UPDATE sms_campaigns
                SET wapokeaji = ?, sehemu_kadirio = ?, bei_kadirio = ?,
                    walioachwa = ?, sababu_achwa = ?, hali = ?,
                    zimetumwa = 0, zimeshindikana = 0, sababu_kusimama = NULL
              WHERE id = ?"
        );
        $n       = count($safi);
        $ach_n   = array_sum($achwa);
        $ach_js  = json_encode($achwa);
        $st->bind_param('iidissi', $n, $sehemu_jumla, $bei, $ach_n, $ach_js, $hali, $campaign_id);
        $st->execute(); $st->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return ['ok' => false, 'kosa' => 'Kujenga orodha kumeshindikana: ' . $e->getMessage()];
    }

    return [
        'ok'         => true,
        'wapokeaji'  => count($safi),
        'sehemu'     => $sehemu_jumla,
        'bei'        => $bei,
        'walioachwa' => $achwa,
        'hali'       => $hali,
        'tahadhari'  => count($safi) === 0
            ? 'Hakuna mpokeaji hata mmoja. Angalia lengo lako.' : null,
    ];
}

/**
 * Ruhusu kampeni kuanza kutuma.
 *
 * $confirm ni LAZIMA iwe kweli. Hiyo siyo urasimu: hii ndiyo hatua
 * inayobadilisha kampeni kutoka "nadharia" kuwa "pesa", na UI ina
 * hatua mbili kwa sababu ile ile ambayo Kliqo wenyewe wanataka
 * {confirm: true}.
 */
function smsCampAnzisha($conn, int $user_id, int $campaign_id, bool $confirm,
                        bool $is_admin = false): array
{
    if (!$confirm) {
        return ['ok' => false, 'kosa' => 'Hakuna uthibitisho.'];
    }

    $k = smsCampPata($conn, $user_id, $campaign_id, $is_admin);
    if (!$k) {
        return ['ok' => false, 'kosa' => 'Kampeni haipo.'];
    }
    if (!in_array($k['hali'], ['ready', 'paused'], true)) {
        return ['ok' => false, 'kosa' => 'Kampeni haiko tayari (hali: ' . $k['hali'] . ').'];
    }
    if ((int) $k['wapokeaji'] === 0) {
        return ['ok' => false, 'kosa' => 'Hakuna mpokeaji. Thibitisha kwanza.'];
    }

    $st = $conn->prepare(
        "UPDATE sms_campaigns
            SET hali = 'running', sababu_kusimama = NULL,
                started_at = COALESCE(started_at, NOW())
          WHERE id = ? AND hali IN ('ready','paused')"
    );
    $st->bind_param('i', $campaign_id);
    $st->execute();
    $n = $st->affected_rows;
    $st->close();

    return $n > 0
        ? ['ok' => true, 'hali' => 'running']
        : ['ok' => false, 'kosa' => 'Hali imebadilika; jaribu tena.'];
}

/** Simamisha, endelea, au futa. */
function smsCampBadiliHali($conn, int $user_id, int $campaign_id, string $kitendo,
                           bool $is_admin = false): array
{
    $ramani = [
        'pause'  => ['running'],
        'resume' => ['paused'],
        'cancel' => ['draft', 'ready', 'running', 'paused'],
    ];
    if (!isset($ramani[$kitendo])) {
        return ['ok' => false, 'kosa' => 'Kitendo halijulikani.'];
    }

    $hali_mpya = ['pause' => 'paused', 'resume' => 'running', 'cancel' => 'cancelled'][$kitendo];
    $sababu    = $kitendo === 'pause' ? 'manual' : null;

    $k = smsCampPata($conn, $user_id, $campaign_id, $is_admin);
    if (!$k) {
        return ['ok' => false, 'kosa' => 'Kampeni haipo.'];
    }
    if (!in_array($k['hali'], $ramani[$kitendo], true)) {
        return ['ok' => false, 'kosa' => 'Haiwezekani kutoka hali "' . $k['hali'] . '".'];
    }

    $st = $conn->prepare("UPDATE sms_campaigns SET hali = ?, sababu_kusimama = ? WHERE id = ?");
    $st->bind_param('ssi', $hali_mpya, $sababu, $campaign_id);
    $st->execute(); $st->close();

    return ['ok' => true, 'hali' => $hali_mpya];
}

// ══════════════════════════════════════════════════════════════════
//  4. KUTUMA — HATUA INAYOTUMIA PESA
// ══════════════════════════════════════════════════════════════════

/**
 * Je kosa la SMS hii linapaswa kusimamisha kampeni?
 *
 * Hii ni KANUNI MUHIMU KULIKO ZOTE kwenye faili hii, na ndiyo maana
 * ipo kama function yenye jina badala ya `if` ndani ya mzunguko:
 * inajaribiwa moja kwa moja.
 *
 * Tofauti inayofanya kazi: kosa la MPOKEAJI MMOJA (namba mbovu,
 * ujumbe mbovu) ni lake pekee - kampeni inaendelea na wengine. Kosa
 * la AKAUNTI (salio limeisha, rate limit) ni kweli kwa WOTE
 * waliobaki, hivyo kuendelea kungeharibu mamia ya rekodi na kuficha
 * tatizo halisi nyuma ya "670 zimeshindikana".
 *
 * Mfano halisi: kampeni ya wapokeaji 970 ikifika 402 kwa wa 300.
 * Wa 301-970 HAWAJATUMIWA. Kuwaita 'failed' kungemaanisha
 * hawatajaribiwa tena, na mtumiaji aliyeongeza salio angebaki
 * akishangaa kwa nini hawapati ujumbe.
 *
 * @param array|null $rek rekodi ya sms_messages, au null
 * @return string|null 'insufficient_funds' | 'rate_limited' | null
 */
function smsCampSababuKusimama(?array $rek): ?string
{
    if ($rek === null) {
        return null;
    }

    $http = (int) ($rek['http'] ?? 0);
    $code = strtoupper((string) ($rek['error_code'] ?? ''));

    // Tunakagua VYOTE viwili kwa sababu `error_code` inatoka kwa
    // Kliqo na inaweza kubadilika, lakini 402 ni HTTP - haibadiliki.
    if ($http === 402 || $code === 'INSUFFICIENT_BALANCE') {
        return 'insufficient_funds';
    }

    if ($http === 429 || str_contains($code, 'RATE_LIMITED')
        || $code === 'DAILY_LIMIT_REACHED' || $code === 'DAILY_SPEND_CAP_REACHED') {
        return 'rate_limited';
    }

    return null;
}

/**
 * Tuma batch moja ya kampeni inayokimbia.
 *
 * Inarudisha hesabu, na 'simama' ikiwa kampeni imesimamishwa
 * (salio/rate limit) ili mlaji ajue kutoendelea.
 *
 * Mlaji wake ni sms_campaign_run.php (cron). Hairudii yenyewe kwa
 * makusudi: batch moja kwa mzunguko inamaanisha kampeni ya 970
 * inachukua dakika 20, na hiyo inaipa Kliqo nafasi ya kupumua badala
 * ya kutupiga 429.
 */
function smsCampTumaBatch($conn, int $campaign_id, int $ukubwa = SMS_CAMP_BATCH): array
{
    $jibu = ['zimetumwa' => 0, 'zimeshindikana' => 0, 'zimerukwa' => 0,
             'simama' => null, 'zimebaki' => 0];

    $k = smsCampPata($conn, 0, $campaign_id, true);
    if (!$k || $k['hali'] !== 'running') {
        $jibu['simama'] = 'haiko_running';
        return $jibu;
    }

    $st = $conn->prepare(
        "SELECT id, phone, ujumbe FROM sms_campaign_recipients
          WHERE campaign_id = ? AND hali = 'pending'
       ORDER BY id ASC LIMIT ?"
    );
    $st->bind_param('ii', $campaign_id, $ukubwa);
    $st->execute();
    $wapokeaji = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    foreach ($wapokeaji as $w) {
        $rid = (int) $w['id'];

        // Reference ya mpokeaji HUYU kwenye kampeni HII. UNIQUE KEY
        // kwenye sms_messages inafanya hii kuwa mara-moja-kabisa.
        $ref = smsRef('CAMP', $campaign_id . '-' . $rid, '');

        $r = smsTuma($conn, $w['phone'], (string) $w['ujumbe'], $ref,
                     'campaign', (int) $k['user_id']);

        // ── Je kosa hili linapaswa KUSIMAMISHA, siyo kufeli? ──
        if (!$r['ok'] && !$r['duplicate']) {
            $rek    = $r['id'] ? smsPataKwaRef($conn, $ref) : null;
            $sababu = smsCampSababuKusimama($rek);

            if ($sababu === 'insufficient_funds') {
                // Mpokeaji huyu anabaki 'pending' - HAJATUMIWA.
                $st = $conn->prepare(
                    "UPDATE sms_campaigns SET hali='paused', sababu_kusimama='insufficient_funds'
                      WHERE id = ? AND hali='running'");
                $st->bind_param('i', $campaign_id);
                $st->execute(); $st->close();
                $jibu['simama'] = 'insufficient_funds';
                break;
            }

            if ($sababu === 'rate_limited') {
                // Rate limit: simama BATCH, siyo kampeni. Mzunguko
                // ujao utaendelea pale ilipoishia.
                $jibu['simama'] = 'rate_limited';
                break;
            }
        }

        // ── Andika matokeo ya mpokeaji ──
        if ($r['duplicate']) {
            // Ilikwisha tumwa (cron iliyopishana). Tunaifuata rekodi
            // halisi badala ya kuihesabu mara mbili.
            $rek  = smsPataKwaRef($conn, $ref);
            $hali = $rek ? ($rek['hali'] === 'skipped' ? 'skipped' : $rek['hali']) : 'sent';
            $mid  = $rek['id'] ?? null;
            $kosa = null;
            $jibu['zimerukwa']++;
        } elseif ($r['ok']) {
            $hali = 'sent'; $mid = $r['id']; $kosa = null;
            $jibu['zimetumwa']++;
        } else {
            $hali = $r['hali'] === 'skipped' ? 'skipped' : 'failed';
            $mid  = $r['id'];
            $kosa = mb_substr($r['kosa'], 0, 255);
            if ($hali === 'failed') { $jibu['zimeshindikana']++; } else { $jibu['zimerukwa']++; }
        }

        try {
            $st = $conn->prepare(
                "UPDATE sms_campaign_recipients
                    SET hali = ?, sms_message_id = ?, kosa = ?, sent_at = NOW()
                  WHERE id = ?");
            $st->bind_param('sisi', $hali, $mid, $kosa, $rid);
            $st->execute(); $st->close();
        } catch (Throwable $e) {
            // Rekodi ya mpokeaji imeshindikana. SMS imeshaenda.
            // Kuendelea ni bora kuliko kusimamisha kampeni yote.
        }
    }

    // ── Hesabu kutoka DB, siyo kutoka counters za batch hii ──
    // Kampeni inachukua batch nyingi; jumla LAZIMA itoke kwenye
    // jedwali, vinginevyo kila batch ingeanza kuhesabu upya.
    try {
        $st = $conn->prepare(
            "UPDATE sms_campaigns c SET
                zimetumwa = (SELECT COUNT(*) FROM sms_campaign_recipients
                              WHERE campaign_id = c.id AND hali IN ('sent','delivered')),
                zimeshindikana = (SELECT COUNT(*) FROM sms_campaign_recipients
                              WHERE campaign_id = c.id AND hali = 'failed')
              WHERE c.id = ?");
        $st->bind_param('i', $campaign_id);
        $st->execute(); $st->close();
    } catch (Throwable $e) {
    }

    $jibu['zimebaki'] = (int) ($conn->query(
        "SELECT COUNT(*) c FROM sms_campaign_recipients
          WHERE campaign_id = " . (int) $campaign_id . " AND hali = 'pending'"
    )->fetch_assoc()['c'] ?? 0);

    // ── Imekamilika? ──
    if ($jibu['zimebaki'] === 0 && $jibu['simama'] === null) {
        $feli = (int) $conn->query(
            "SELECT COUNT(*) c FROM sms_campaign_recipients
              WHERE campaign_id = " . (int) $campaign_id . " AND hali = 'failed'"
        )->fetch_assoc()['c'];

        $hali_mwisho = $feli > 0 ? 'partially_failed' : 'completed';
        $st = $conn->prepare(
            "UPDATE sms_campaigns SET hali = ?, completed_at = NOW()
              WHERE id = ? AND hali = 'running'");
        $st->bind_param('si', $hali_mwisho, $campaign_id);
        $st->execute(); $st->close();
        $jibu['simama'] = 'imekamilika';
    }

    return $jibu;
}

/** Kampeni zinazopaswa kutumwa SASA. */
function smsCampZinazokimbia($conn): array
{
    $sql = "SELECT id, user_id, jina FROM sms_campaigns
             WHERE hali = 'running'
                OR (hali = 'ready' AND scheduled_at IS NOT NULL AND scheduled_at <= NOW())
          ORDER BY started_at ASC, id ASC";
    return $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
}
