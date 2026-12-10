<?php
/**
 * ppp_helper.php — wateja wa PPPoE
 * =====================================================================
 * PPPoE ni tofauti KABISA na voucher za hotspot zilizopo:
 *
 *   voucher : mteja ananunua MSIMBO. Kila malipo huzaa msimbo MPYA.
 *             Muda huhesabiwa na MikroTik kwa limit-uptime, ambayo ni
 *             muda wa KUUNGANA, siyo kalenda.
 *
 *   PPPoE   : mteja ana AKAUNTI ya kudumu (/ppp/secret). Malipo
 *             HUONGEZA siku kwenye akaunti ileile. Muda ni wa KALENDA
 *             (paid_until), na unatekelezwa kwa kuzima akaunti
 *             yenyewe - jambo ambalo limit-uptime haiwezi kufanya.
 *
 * ⚠️ HII NDIYO NJIA YA KWANZA KABISA KWENYE TECH5G INAYOANDIKA KWENYE
 *    ROUTER. Kila andiko hapa linapita kwenye pppWriteAllowed(), na
 *    hiyo inadai snapshot ya sasa ilingane na backup ya mwisho.
 */

require_once __DIR__ . '/router_safety.php';

/** Amri za KUANDIKA zinazoruhusiwa. Orodha hii ni FUPI kwa makusudi. */
const PPP_WRITE_COMMANDS = [
    '/ppp/profile/add', '/ppp/profile/set', '/ppp/profile/remove',
    '/ppp/secret/add',  '/ppp/secret/set',  '/ppp/secret/remove',
    '/ppp/active/remove',
];

/** Sehemu za PPP zinazoongezwa kwenye snapshot ya config. */
const PPP_SNAPSHOT_SECTIONS = ['/ppp/profile/print', '/ppp/secret/print'];

/**
 * Funguo za /ppp/secret zisizopaswa KAMWE kuingia kwenye backup.
 *
 * `password` ya PPPoE ni ya mteja. Backup zinahifadhiwa kwenye
 * database na zinaweza kupakuliwa, hivyo nenosiri likiingia humo
 * lingevuja kwa njia ambayo mteja hajawahi kukubali. Snapshot
 * inahitaji kujua KAMA secret imebadilika, siyo nenosiri ni lipi.
 */
const PPP_SNAPSHOT_SIRI = ['password'];

/* =====================================================================
 * MZUNGUKO WA MALIPO
 * ===================================================================*/

/** Siku zinazotolewa na kila mzunguko. 'custom' hutumia siku zilizowekwa. */
const PPP_MZUNGUKO_SIKU = [
    'daily' => 1, 'weekly' => 7, 'monthly' => 30,
    'quarterly' => 90, 'biannual' => 180, 'annual' => 365,
];

function pppSikuZaMzunguko(string $mzunguko, int $siku_maalum = 30): int
{
    return PPP_MZUNGUKO_SIKU[$mzunguko] ?? max(1, $siku_maalum);
}

/**
 * Bei halisi ya mteja: bei maalum > bei ya ofa > bei ya plan.
 *
 * Mteja anaweza kupewa bei yake mwenyewe (jirani, ndugu, ofa ya
 * zamani) bila kugusa plan ya wengine.
 */
function pppBeiYaMteja(?float $bei_maalum, ?float $bei_ya_ofa, ?float $bei_ya_plan): float
{
    if ($bei_maalum !== null)  return $bei_maalum;
    if ($bei_ya_ofa !== null)  return $bei_ya_ofa;
    return $bei_ya_plan ?? 0.0;
}

/**
 * Kiasi cha kulipa kwa siku fulani.
 *
 * Siku zikilingana na mzunguko wa plan, bei ni ya plan kamili.
 * Zisipolingana, tunagawanya kwa siku 30 na kuzidisha - na tunapandisha
 * juu (ceil), siyo chini: senti zilizopotea ni hasara ya reseller.
 */
function pppKiasiKwaSiku(float $bei, int $siku_za_plan, int $siku_zinazonunuliwa): int
{
    if ($siku_zinazonunuliwa === $siku_za_plan) return (int) round($bei);
    if ($siku_za_plan < 1) $siku_za_plan = 30;
    return (int) ceil(($bei / $siku_za_plan) * $siku_zinazonunuliwa);
}

/**
 * paid_until MPYA baada ya malipo.
 *
 * ⚠️ HII NDIYO KANUNI MUHIMU KULIKO ZOTE KWENYE PPPoE.
 *
 * Mteja akiwa BADO ana siku zilizobaki, siku mpya zinaongezwa JUU ya
 * mwisho wake uliopo - siyo kuanzia leo. Kuanzia leo kungemnyang'anya
 * siku alizokwisha zilipia, na mteja anayelipa MAPEMA ndiye
 * angeadhibiwa zaidi. Hilo ndilo kosa ambalo mifumo mingi ya bili
 * hufanya.
 *
 * Akiwa amekwisha isha (au ni mpya), tunaanzia SASA.
 */
function pppPaidUntilMpya(?string $paid_until_sasa, int $siku, ?string $sasa = null): string
{
    $sasa_ts = strtotime($sasa ?? 'now');
    $msingi  = $sasa_ts;
    if ($paid_until_sasa !== null && $paid_until_sasa !== '') {
        $ts = strtotime($paid_until_sasa);
        if ($ts !== false && $ts > $sasa_ts) $msingi = $ts;   // bado ana muda
    }
    return date('Y-m-d H:i:s', $msingi + ($siku * 86400));
}

/** Je, mteja ameisha muda? */
function pppAmeisha(?string $paid_until, ?string $sasa = null): bool
{
    if ($paid_until === null || $paid_until === '') return false;  // bila kikomo
    return strtotime($paid_until) <= strtotime($sasa ?? 'now');
}

/* =====================================================================
 * UTHIBITISHO
 * ===================================================================*/

/**
 * Husafisha MAC na kuirudisha kama AA:BB:CC:DD:EE:FF.
 *
 * MAC huenda kwenye router kama `caller-id`. Caller-id isiyo MAC ya
 * kweli HUKATAA kila jaribio la kuingia, kimyakimya - mteja anaona
 * "imeshindikana" tu. Kwa hiyo tungo yoyote isiyo MAC inakataliwa
 * hapa, siyo kupelekwa kwenye router.
 *
 * null = hakuna MAC (ni halali); false = MAC yenye kosa.
 */
function pppChujaMac($thamani): string|false|null
{
    $raw = trim((string) $thamani);
    if ($raw === '') return null;
    $hex = strtoupper(preg_replace('/[\s:.\-]/', '', $raw));
    if (strlen($hex) !== 12 || preg_match('/[^0-9A-F]/', $hex)) return false;
    return implode(':', str_split($hex, 2));
}

/**
 * Husafisha jina la kuingia la PPPoE.
 *
 * Jina huenda kwenye router kama `name=` ya /ppp/secret, hivyo
 * haliwezi kuwa chochote. Pia ndilo mteja anaandika kwenye router
 * yake mwenyewe, hivyo tunakataa herufi zinazochanganya.
 */
function pppChujaUsername($thamani): string|false|null
{
    $v = trim((string) $thamani);
    if ($v === '') return null;
    return preg_match('/^[A-Za-z0-9._@-]{3,64}$/', $v) ? $v : false;
}

/** Husafisha rate-limit ya MikroTik, mfano 5M/10M. */
function pppChujaRateLimit($thamani): string|false|null
{
    $v = trim((string) $thamani);
    if ($v === '') return null;
    return preg_match('#^\d+[kKmMgG]?/\d+[kKmMgG]?$#', $v) ? $v : false;
}

/* =====================================================================
 * KUANDIKA KWENYE ROUTER
 * ===================================================================*/

/**
 * Lango la pekee la kuandika kwenye router.
 *
 * Inakataa amri yoyote isiyo kwenye PPP_WRITE_COMMANDS. Hii ni sawa
 * kabisa na rtrRead() upande wa kusoma: orodha fupi, iliyoandikwa kwa
 * mkono, na ulinzi wa pili unaokagua kiambishi.
 *
 * @return array|null  null = amri imekataliwa au muunganisho haupo
 */
function pppRouterWrite($API, string $amri, array $args = []): ?array
{
    if (!in_array($amri, PPP_WRITE_COMMANDS, true)) return null;
    if (!str_starts_with($amri, '/ppp/'))            return null;   // ulinzi wa pili
    if (!$API || !$API->connected)                   return null;
    $out = $API->comm($amri, $args);
    return is_array($out) ? $out : [];
}

/**
 * Snapshot inayojumuisha sehemu za PPP, bila manenosiri.
 *
 * rtrConfigSnapshot() haijui chochote kuhusu PPP, na haipaswi kujua.
 * Hapa tunaongeza sehemu mbili za PPP juu yake, tukiondoa `password`
 * kabla haijafika kwenye backup.
 */
function pppConfigSnapshot($API): ?string
{
    $msingi = rtrConfigSnapshot($API);
    if ($msingi === null) return null;

    $mistari = [];
    foreach (PPP_SNAPSHOT_SECTIONS as $amri) {
        $out = $API->comm($amri);
        if (!is_array($out)) continue;
        $za_sehemu = [];
        foreach ($out as $safu) {
            if (!is_array($safu)) continue;
            if (isset($safu['dynamic']) && $safu['dynamic'] === 'true') continue;
            $safi = [];
            foreach ($safu as $k => $v) {
                if (in_array($k, PPP_SNAPSHOT_SIRI, true))      continue;  // nenosiri
                if (in_array($k, RTR_SNAPSHOT_IGNORE, true))    continue;
                if (!is_scalar($v)) continue;
                $safi[$k] = (string) $v;
            }
            if (!$safi) continue;
            ksort($safi);
            $vip = [];
            foreach ($safi as $k => $v) $vip[] = $k . '=' . $v;
            $za_sehemu[] = $amri . ' ' . implode(' ', $vip);
        }
        sort($za_sehemu);
        $mistari = array_merge($mistari, $za_sehemu);
    }
    return $mistari ? $msingi . "\n" . implode("\n", $mistari) : $msingi;
}

/**
 * Lango la andiko: je, ni salama kuandika kwenye router hii SASA?
 *
 * Inadai backup ya mwisho ILINGANE na router ilivyo sasa. Isipolingana,
 * mtu amebadilisha kitu kwa mkono tangu backup, na kuandika juu yake
 * kungeweza kufuta kazi yake - au kuturudisha kwenye hali ambayo siyo
 * ya router hii.
 *
 * Inalinganisha kwa rtrConfigDiff(), SIYO sha256 ghafi. Sababu imo
 * kwenye router_safety.php.
 */
function pppWriteAllowed($conn, int $user_id, int $router_id, ?string &$kosa, $API): bool
{
    $kosa = null;

    if (!$API || !$API->connected) {
        $kosa = 'Router haipatikani. Bila kuisoma hakuna njia ya kujua '
              . 'kama backup bado inalingana, hivyo andiko limezuiwa.';
        return false;
    }

    $st = $conn->prepare('SELECT config_text FROM router_config_backups
                           WHERE router_id = ? AND user_id = ?
                           ORDER BY taken_at DESC, id DESC LIMIT 1');
    $st->bind_param('ii', $router_id, $user_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();

    if (!$row) {
        $kosa = 'Hakuna backup ya router hii. Chukua backup kwanza - '
              . 'ndiyo njia pekee ya kurudi nyuma ikiwa andiko litaharibu.';
        return false;
    }

    $sasa = pppConfigSnapshot($API);
    if ($sasa === null) {
        $kosa = 'Config ya router haijasomeka. Andiko limezuiwa.';
        return false;
    }

    $d = rtrConfigDiff($row['config_text'], $sasa);
    if ($d['imebadilika']) {
        $kosa = sprintf(
            'Config ya router IMEBADILIKA tangu backup ya mwisho '
          . '(mistari %d imeondolewa, %d imeongezwa). Chukua backup mpya '
          . 'kwanza ili ujue unachoandika juu yake.',
            count($d['ondolewa']), count($d['ongezwa']));
        return false;
    }
    return true;
}

/** Huchukua na kuhifadhi backup ya router. */
function pppTakeBackup($conn, int $user_id, int $router_id, $API, string $chanzo = 'manual'): array
{
    $cfg = pppConfigSnapshot($API);
    if ($cfg === null)
        return ['ok' => false, 'id' => null, 'mistari' => 0, 'mpya' => false,
                'kosa' => 'Config haijasomeka kutoka router.'];

    $sha     = hash('sha256', $cfg);
    $mistari = substr_count($cfg, "\n") + 1;

    // Isipobadilika, tusijaze database na nakala zinazofanana.
    $st = $conn->prepare('SELECT id, sha256 FROM router_config_backups
                           WHERE router_id = ? AND user_id = ?
                           ORDER BY taken_at DESC, id DESC LIMIT 1');
    $st->bind_param('ii', $router_id, $user_id);
    $st->execute();
    $ya_mwisho = $st->get_result()->fetch_assoc();
    $st->close();
    if ($ya_mwisho && $ya_mwisho['sha256'] === $sha)
        return ['ok' => true, 'id' => (int) $ya_mwisho['id'], 'mistari' => $mistari,
                'mpya' => false, 'kosa' => null];

    $st = $conn->prepare('INSERT INTO router_config_backups
            (user_id, router_id, chanzo, mistari, sha256, config_text)
            VALUES (?, ?, ?, ?, ?, ?)');
    $st->bind_param('iisiss', $user_id, $router_id, $chanzo, $mistari, $sha, $cfg);
    $st->execute();
    $id = $conn->insert_id;
    $st->close();

    return ['ok' => true, 'id' => $id, 'mistari' => $mistari, 'mpya' => true, 'kosa' => null];
}

/**
 * Husukuma profile kwenye /ppp/profile.
 *
 * Profile LAZIMA iwepo kabla ya secret yoyote inayoitumia: MikroTik
 * inakataa secret inayotaja profile isiyokuwepo, na kosa lake halisemi
 * wazi tatizo ni nini.
 */
function pppSyncProfile($conn, int $user_id, array $profile, $API, ?string &$kosa): bool
{
    if (!pppWriteAllowed($conn, $user_id, (int) $profile['router_id'], $kosa, $API))
        return false;

    $rate = pppChujaRateLimit($profile['rate_limit'] ?? '');
    if ($rate === false) { $kosa = 'rate-limit si sahihi. Tumia mfumo 5M/10M.'; return false; }

    $args = ['name' => $profile['jina'], 'comment' => RTR_CONFIG_TAG];
    if ($rate !== null)                        $args['rate-limit']     = $rate;
    if (!empty($profile['local_address']))     $args['local-address']  = $profile['local_address'];
    if (!empty($profile['remote_address']))    $args['remote-address'] = $profile['remote_address'];
    if (!empty($profile['dns_server']))        $args['dns-server']     = $profile['dns_server'];

    $ipo = $API->comm('/ppp/profile/print', ['?name' => $profile['jina']]);
    if (is_array($ipo) && isset($ipo[0]['.id'])) {
        $args['.id'] = $ipo[0]['.id'];
        $r = pppRouterWrite($API, '/ppp/profile/set', $args);
    } else {
        $r = pppRouterWrite($API, '/ppp/profile/add', $args);
    }
    if ($r === null) { $kosa = 'Amri imekataliwa na lango la kuandika.'; return false; }

    $st = $conn->prepare('UPDATE ppp_profiles SET imesawazishwa = 1 WHERE id = ? AND user_id = ?');
    $pid = (int) $profile['id'];
    $st->bind_param('ii', $pid, $user_id);
    $st->execute(); $st->close();
    return true;
}

/**
 * Husukuma mteja kwenye /ppp/secret.
 *
 * `caller-id` HUTUMWA KILA MARA, hata ikiwa tupu. Kuacha ufunguo huu
 * kwenye `set` huacha thamani iliyoko kwenye router, hivyo caller-id
 * mbaya isingeweza KAMWE kufutwa kwa kusawazisha tena - na mteja
 * angebaki akishindwa kuingia bila sababu inayoonekana.
 */
function pppSyncCustomer($conn, int $user_id, array $mteja, string $password,
                         $API, ?string &$kosa): bool
{
    if (!pppWriteAllowed($conn, $user_id, (int) $mteja['router_id'], $kosa, $API))
        return false;

    $user = pppChujaUsername($mteja['username'] ?? '');
    if ($user === false || $user === null) { $kosa = 'Jina la kuingia si sahihi.'; return false; }

    $mac = pppChujaMac($mteja['mac_address'] ?? '');
    if ($mac === false) {
        $kosa = 'MAC si sahihi. Tumia AA:BB:CC:DD:EE:FF, au iache wazi. '
              . 'Thamani isiyo MAC huzuia mteja kuingia kabisa.';
        return false;
    }

    $args = [
        'name'      => $user,
        'password'  => $password,
        'profile'   => $mteja['profile_jina'],
        'service'   => $mteja['service'] ?: 'pppoe',
        'comment'   => RTR_CONFIG_TAG,
        'caller-id' => $mac ?? '',        // daima, hata tupu
        'disabled'  => ($mteja['hali'] === 'active') ? 'no' : 'yes',
    ];
    if (!empty($mteja['static_ip'])) $args['remote-address'] = $mteja['static_ip'];

    $ipo = $API->comm('/ppp/secret/print', ['?name' => $user]);
    if (is_array($ipo) && isset($ipo[0]['.id'])) {
        $args['.id'] = $ipo[0]['.id'];
        $r = pppRouterWrite($API, '/ppp/secret/set', $args);
    } else {
        $r = pppRouterWrite($API, '/ppp/secret/add', $args);
    }
    if ($r === null) { $kosa = 'Amri imekataliwa na lango la kuandika.'; return false; }

    $st = $conn->prepare('UPDATE ppp_customers SET imesawazishwa = 1 WHERE id = ? AND user_id = ?');
    $cid = (int) $mteja['id'];
    $st->bind_param('ii', $cid, $user_id);
    $st->execute(); $st->close();
    return true;
}

/**
 * Huzima mteja: secret inazimwa NA kikao hai kinakatwa.
 *
 * Kuzima secret PEKEE hakumtoi mteja aliye tayari ndani - angeendelea
 * kutumia intaneti mpaka atakapojikata mwenyewe, ambayo kwa router
 * iliyoachwa wazi inaweza kuwa siku nyingi. Ndiyo maana kikao
 * kinakatwa pia.
 */
function pppSuspendCustomer($conn, int $user_id, array $mteja, $API, ?string &$kosa): bool
{
    if (!pppWriteAllowed($conn, $user_id, (int) $mteja['router_id'], $kosa, $API))
        return false;

    $user = pppChujaUsername($mteja['username'] ?? '');
    if ($user === false || $user === null) { $kosa = 'Jina la kuingia si sahihi.'; return false; }

    $ipo = $API->comm('/ppp/secret/print', ['?name' => $user]);
    if (!is_array($ipo) || !isset($ipo[0]['.id'])) {
        $kosa = 'Secret ya mteja haipo kwenye router.';
        return false;
    }
    if (pppRouterWrite($API, '/ppp/secret/set',
            ['.id' => $ipo[0]['.id'], 'disabled' => 'yes']) === null) {
        $kosa = 'Kuzima secret kumekataliwa.';
        return false;
    }

    // Kata kikao hai, kikiwepo. Hii siyo lazima ifanikiwe - mteja
    // anaweza kuwa hayupo mtandaoni - hivyo kushindwa hapa siyo kosa.
    $hai = $API->comm('/ppp/active/print', ['?name' => $user]);
    if (is_array($hai) && isset($hai[0]['.id']))
        pppRouterWrite($API, '/ppp/active/remove', ['.id' => $hai[0]['.id']]);

    return true;
}

/** Humrudisha mteja: secret inawashwa tena. */
function pppActivateCustomer($conn, int $user_id, array $mteja, $API, ?string &$kosa): bool
{
    if (!pppWriteAllowed($conn, $user_id, (int) $mteja['router_id'], $kosa, $API))
        return false;

    $user = pppChujaUsername($mteja['username'] ?? '');
    if ($user === false || $user === null) { $kosa = 'Jina la kuingia si sahihi.'; return false; }

    $ipo = $API->comm('/ppp/secret/print', ['?name' => $user]);
    if (!is_array($ipo) || !isset($ipo[0]['.id'])) {
        $kosa = 'Secret ya mteja haipo kwenye router. Isawazishe kwanza.';
        return false;
    }
    if (pppRouterWrite($API, '/ppp/secret/set',
            ['.id' => $ipo[0]['.id'], 'disabled' => 'no']) === null) {
        $kosa = 'Kuwasha secret kumekataliwa.';
        return false;
    }
    return true;
}

/**
 * Hufungua muunganisho wa router kwa reseller huyu, au null.
 *
 * Imo hapa na siyo kwenye kurasa kwa sababu walaji wake ni WANNE:
 * kurasa tatu na webhook. Nakala nne za kitu kimoja zinamaanisha
 * mabadiliko ya nne kila mara router_id inapobadilika mahali.
 *
 * Kurudi null KUNAMAANISHA "router haipatikani" - siyo kosa la mteja,
 * na siyo sababu ya kuacha kuandika kwenye database.
 */
function pppRouterApi($conn, int $user_id, int $router_id)
{
    static $cache = [];
    $ufunguo = $user_id . ':' . $router_id;
    if (array_key_exists($ufunguo, $cache)) return $cache[$ufunguo];
    $cache[$ufunguo] = null;

    // try/catch kwa makusudi: mlaji mkuu wa hii ni njia ya MALIPO.
    // Kosa lolote la database au la mtandao hapa LAZIMA liwe "router
    // haipatikani", siyo exception - vinginevyo mteja angeweza kulipa
    // na kutopata siku kwa sababu router ilikuwa chini.
    try {
        $st = $conn->prepare("SELECT mikrotik_ip, api_port, api_user, api_pass
                                FROM mikrotik_configs
                               WHERE router_id = ? AND user_id = ?");
        $st->bind_param('ii', $router_id, $user_id);
        $st->execute();
        $r = $st->get_result()->fetch_assoc();
        $st->close();
    } catch (Throwable $e) {
        return null;
    }
    if (!$r) return null;

    $API = new RouterosAPI();
    $API->port     = (int) ($r['api_port'] ?: 8728);
    $API->attempts = 1;
    $API->timeout  = 5;
    $API->delay    = 0;
    try {
        if (!$API->connect($r['mikrotik_ip'], $r['api_user'], mt_decrypt($r['api_pass']))) {
            return null;
        }
    } catch (Throwable $e) {
        return null;
    }
    $cache[$ufunguo] = $API;
    return $API;
}

/* =====================================================================
 * MALIPO
 * ===================================================================*/

/**
 * Hukamilisha malipo: huongeza siku, na kumrudisha mteja mtandaoni.
 *
 * NI IDEMPOTENT kwa makusudi. Lango la malipo linaweza kutuma webhook
 * ileile zaidi ya mara moja, na Snippe inajulikana kutumia tena
 * reference ileile. Malipo yaliyokwisha kamilika HAYAONGEZI siku mara
 * ya pili - vinginevyo mteja angepata miezi bure kwa kosa la lango.
 *
 * Mpangilio ni wa makusudi pia: database kwanza, router baadaye.
 * Router ikishindikana, mteja AMELIPA na rekodi inaonyesha hivyo;
 * cron au mtu anaweza kusawazisha tena. Kama tungeanza na router,
 * malipo yangeweza kupotea.
 */
function pppCompletePayment($conn, int $user_id, int $payment_id,
                            string $payment_reference = '', $API = null): array
{
    $st = $conn->prepare('SELECT * FROM ppp_payments WHERE id = ? AND user_id = ? LIMIT 1');
    $st->bind_param('ii', $payment_id, $user_id);
    $st->execute();
    $p = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$p) return ['ok' => false, 'kosa' => 'Malipo hayapo.', 'mpya' => false];

    if ($p['hali'] === 'completed')
        return ['ok' => true, 'kosa' => null, 'mpya' => false,
                'paid_until' => $p['paid_until_baada']];

    $st = $conn->prepare('SELECT * FROM ppp_customers WHERE id = ? AND user_id = ? LIMIT 1');
    $cid = (int) $p['customer_id'];
    $st->bind_param('ii', $cid, $user_id);
    $st->execute();
    $m = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$m) return ['ok' => false, 'kosa' => 'Mteja hayupo.', 'mpya' => false];

    $kabla = $m['paid_until'];
    $baada = pppPaidUntilMpya($kabla, (int) $p['siku']);

    $conn->begin_transaction();
    try {
        $st = $conn->prepare("UPDATE ppp_payments
                SET hali = 'completed', payment_reference = ?, completed_at = NOW(),
                    paid_until_kabla = ?, paid_until_baada = ?
              WHERE id = ? AND hali <> 'completed'");
        $st->bind_param('sssi', $payment_reference, $kabla, $baada, $payment_id);
        $st->execute();
        $zilizobadilika = $st->affected_rows;
        $st->close();

        // Mwingine amekwisha kamilisha malipo haya kati ya kusoma na kuandika.
        if ($zilizobadilika === 0) { $conn->rollback();
            return ['ok' => true, 'kosa' => null, 'mpya' => false]; }

        $st = $conn->prepare("UPDATE ppp_customers
                SET paid_until = ?, malipo_ya_mwisho_tarehe = NOW(),
                    malipo_ya_mwisho_kiasi = ?, hali = 'active'
              WHERE id = ? AND user_id = ?");
        $kiasi = (float) $p['kiasi'];
        $st->bind_param('sdii', $baada, $kiasi, $cid, $user_id);
        $st->execute(); $st->close();

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return ['ok' => false, 'kosa' => 'Malipo hayajahifadhiwa: ' . $e->getMessage(),
                'mpya' => false];
    }

    // Router ni hatua ya pili, na kushindwa kwake HAKUFUTI malipo.
    //
    // LAKINI: kushindwa LAZIMA kuonekane. Hapo awali hapa
    // imesawazishwa ilibaki 1, kwa hiyo database ilisema 'active'
    // wakati secret ya router ilikuwa bado disabled - mteja ALILIPA
    // na hana intaneti, kitufe cha "Sawazisha" HAKIONEKANI (kinaonekana
    // kwa imesawazishwa=0 pekee), na hakuna kinachojaribu tena.
    //
    // Hii ni kinyume cha kanuni ileile ya kukata muda: database
    // haipaswi kusema amekatwa akiwa mtandaoni, WALA kusema yuko hai
    // akiwa amekatwa. Kuiweka 0 kunaleta kitufe na jaribio la cron.
    $onyo = null;
    if ($API === null) {
        pppWekaHaijasawazishwa($conn, $user_id, $cid);
        $onyo = 'Malipo yamehifadhiwa, LAKINI router haipatikani - '
              . 'mteja hataingia mpaka asawazishwe.';
    } else {
        $m['paid_until'] = $baada;
        $m['hali']       = 'active';
        $kosa_r = null;
        if (!pppActivateCustomer($conn, $user_id, $m, $API, $kosa_r)) {
            pppWekaHaijasawazishwa($conn, $user_id, $cid);
            $onyo = 'Malipo yamehifadhiwa, LAKINI router haijarekebishwa: ' . $kosa_r;
        }
    }

    // ── SMS ya uthibitisho ──
    //
    // HATUA YA MWISHO KWA MAKUSUDI. Malipo yamehifadhiwa, router
    // imeshajaribiwa. Kila kitu cha thamani kimekwisha kufanyika, hivyo
    // SMS haiwezi kuvunja chochote hata ikishindikana vibaya kiasi gani.
    //
    // function_exists(): sms_helper.php HAIPAKIWI na ppp_helper.php.
    // Hiyo ni kwa makusudi mara mbili — majaribio ya ppp_helper
    // hayahitaji jedwali za SMS, na mradi unaweza kukimbia bila lango
    // la SMS kabisa. Bila module, hatuna SMS; tuna malipo, ambayo ndiyo
    // muhimu.
    //
    // $onyo !== null inamaanisha router haijarekebishwa: mteja AMELIPA
    // na HAINGII. Ujumbe wake ni tofauti, na ni wa ukweli.
    if (function_exists('smsPppMalipo')) {
        $m['simu']        = $m['simu']        ?? null;
        $m['jina_kamili'] = $m['jina_kamili'] ?? null;
        smsPppMalipo($conn, $m, (float) $p['kiasi'], $baada, $payment_id, $onyo !== null);
    }

    return ['ok' => true, 'kosa' => null, 'mpya' => true,
            'paid_until' => $baada, 'onyo' => $onyo];
}

/**
 * Humweka mteja kama "hajasawazishwa", ili kitufe cha Sawazisha
 * kionekane na cron ijaribu tena.
 *
 * Ni UPDATE ya safu moja, lakini ipo kama function kwa sababu kila
 * njia inayoshindwa kuandika kwenye router LAZIMA iiite. Kuiacha
 * kwenye njia moja ndiyo ilivyofanya mteja aliyelipa akose intaneti
 * kimya kimya.
 */
function pppWekaHaijasawazishwa($conn, int $user_id, int $customer_id): void
{
    try {
        $st = $conn->prepare('UPDATE ppp_customers SET imesawazishwa = 0
                               WHERE id = ? AND user_id = ?');
        $st->bind_param('ii', $customer_id, $user_id);
        $st->execute();
        $st->close();
    } catch (Throwable $e) {
        // Hii haipaswi kuzuia malipo yaliyokwisha hifadhiwa.
    }
}

/**
 * Wateja wanaopaswa kuwa mtandaoni lakini router haijui: wamelipa
 * (hali='active', muda haujaisha) na imesawazishwa=0.
 *
 * Hawa ni wa kujaribiwa tena, siyo wa kukatwa.
 */
function pppWanaohitajiKusawazishwa($conn, int $kikomo = 100): array
{
    $st = $conn->prepare("SELECT * FROM ppp_customers
                           WHERE hali = 'active' AND imesawazishwa = 0
                             AND (paid_until IS NULL OR paid_until > NOW())
                        ORDER BY updated_at ASC LIMIT ?");
    $st->bind_param('i', $kikomo);
    $st->execute();
    $out = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $out;
}

/**
 * HUMKATA mteja mmoja aliyekwisha muda.
 *
 * ── KANUNI: 'expired' HAIANDIKWI MPAKA ROUTER IKUBALI ──
 * Router ikiwa chini hatuwezi kumkata. Kuandika hali='expired' hapo
 * kungekuwa UONGO unaoonekana kwenye kila ripoti: database ingesema
 * amekatwa wakati bado anatumia intaneti bila kulipa. Badala yake
 * anabaki 'active' na anajaribiwa tena mzunguko ujao.
 *
 * Imo hapa na siyo kwenye ppp_expire.php ili iwe inajaribiwa. Kanuni
 * hii ni rahisi kuivunja kwa bahati mbaya - UPDATE moja iliyohamishwa
 * juu ya ukaguzi inatosha - kwa hiyo inahitaji jaribio, siyo nia.
 *
 * @return string imekatwa | router_haipatikani | lango_limekataa
 */
function pppKataMtejaAliyeisha($conn, array $mteja, $API, ?string &$maelezo = null): string
{
    $maelezo = null;

    if ($API === null) {
        $maelezo = 'Muunganisho wa router umeshindikana.';
        return 'router_haipatikani';
    }

    $kosa = null;
    if (!pppSuspendCustomer($conn, (int) $mteja['user_id'], $mteja, $API, $kosa)) {
        $maelezo = $kosa;
        return 'lango_limekataa';
    }

    // Router imekubali. SASA tu database inaweza kusema 'expired'.
    $st = $conn->prepare("UPDATE ppp_customers SET hali = 'expired'
                           WHERE id = ? AND user_id = ? AND hali = 'active'");
    $cid = (int) $mteja['id'];
    $uid = (int) $mteja['user_id'];
    $st->bind_param('ii', $cid, $uid);
    $st->execute();
    $st->close();

    return 'imekatwa';
}

/** Wateja waliokwisha muda na bado wanaonekana hai. */
function pppWaliokwishaMuda($conn, int $user_id, int $kikomo = 200): array
{
    $st = $conn->prepare("SELECT * FROM ppp_customers
                           WHERE user_id = ? AND hali = 'active'
                             AND paid_until IS NOT NULL AND paid_until <= NOW()
                           ORDER BY paid_until LIMIT ?");
    $st->bind_param('ii', $user_id, $kikomo);
    $st->execute();
    $out = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $out;
}

/** Historia ya malipo ya mteja mmoja. */
function pppHistoriaYaMalipo($conn, int $user_id, int $customer_id, int $kikomo = 50): array
{
    $st = $conn->prepare('SELECT * FROM ppp_payments
                           WHERE user_id = ? AND customer_id = ?
                           ORDER BY created_at DESC, id DESC LIMIT ?');
    $st->bind_param('iii', $user_id, $customer_id, $kikomo);
    $st->execute();
    $out = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $out;
}

// ══════════════════════════════════════════════════════════════════
//  MSAMIATI WA MZUNGUKO NA SIKU
// ══════════════════════════════════════════════════════════════════
//
// Hizi zilikuwa ndani ya ppp_ui.php, ambayo ilikuwa faili ya UI.
// Zimehamia hapa kwa sababu SI za UI: PPP_MZUNGUKO_SW ni msamiati wa
// kikoa (daily/weekly -> Kiswahili), na sikuZilizobaki() ni hesabu ya
// tarehe. Kurasa zinazozihitaji tayari zinapakia faili hii.
//
// (ppp_ui.php imeondolewa baada ya kurasa zote nne kuhamia
// layout.php. Kuacha hizi pale kungemaanisha kupakia faili ya UI kwa
// ajili ya hesabu mbili.)

// define(), siyo const: const haiwezi kuwa ndani ya if kwenye PHP.
if (!defined('PPP_MZUNGUKO_SW')) {
    define('PPP_MZUNGUKO_SW', [
        'daily' => 'kila siku', 'weekly' => 'kila wiki', 'monthly' => 'kila mwezi',
        'quarterly' => 'robo mwaka', 'biannual' => 'nusu mwaka', 'annual' => 'mwaka',
        'custom' => 'maalum',
    ]);
}

/** Siku zilizobaki, au null kama hana mwisho wa malipo. */
if (!function_exists('sikuZilizobaki')) {
    function sikuZilizobaki(?string $paid_until): ?int
    {
        if ($paid_until === null || $paid_until === '') return null;
        $ts = strtotime($paid_until);
        if ($ts === false) return null;
        return (int) floor(($ts - time()) / 86400);
    }
}
