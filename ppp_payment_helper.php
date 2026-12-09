<?php
/**
 * ppp_payment_helper.php
 * -------------------------------------------------------------
 * Malipo ya PPPoE kupitia lango la Snippe.
 *
 * MGAWANYO: ppp_helper.php ina mantiki ya biashara (siku, bei,
 * router). Faili hii ina lango pekee. Lango likibadilika, hii
 * inabadilika; mantiki ya siku haibadiliki.
 *
 * ── SOMO LA KWANZA: SNIPPE HURUDISHA REFERENCE ILE ILE ──
 * Simu ileile + kiasi kilekile ndani ya sekunde ~90 hupata
 * reference ILE ILE, hata tukituma Idempotency-Key tofauti. Tarehe
 * 2026-09-18 hii iliwalipa resellers TSh 10,725 mara mbili.
 *
 * KANUNI: MALIPO MOJA YA LANGO = SIKU ZA MARA MOJA.
 *
 * Inatekelezwa kwa tabaka mbili:
 *   1. Kabla ya kuanzisha: ombi jipya la mteja yuleyule na kiasi
 *      kilekile ndani ya PPP_DIRISHA_NAKALA sekunde hurudisha
 *      ombi la ZAMANI, haliunda jipya.
 *   2. Wakati wa kukamilisha: gateway_payment_claims. PRIMARY KEY
 *      ya MySQL haina mwanya wa mbio; SELECT-kisha-INSERT ina.
 *
 * Jedwali la claims ni LILE LILE la vocha kwa makusudi: reference
 * moja ya Snippe HAIWEZI kununua vocha NA siku za PPPoE.
 *
 * ── SOMO LA PILI: SAINI HAITHIBITISHI KIASI ──
 * Saini halali inathibitisha tukio limetoka Snippe. HAITHIBITISHI
 * kuwa kilicholipwa ni kile tulichoomba. Bila ukaguzi, malipo ya
 * TSh 1,000 kwenye ombi la TSh 30,000 yangeongeza mwezi mzima.
 *
 * ── SOMO LA TATU: 'failed' INA MAANA MOJA ──
 * 'failed' = "mteja HAKULIPA". Siyo "kitu kimeharibika kwetu".
 * Nakala ni 'duplicate'. Hii inalinda ripoti za malipo.
 * -------------------------------------------------------------
 */
require_once __DIR__ . '/ppp_helper.php';

// KWA NINI require_once ZIMEFUNGWA KWA function_exists:
//
// snippe_client.php inahitaji mtandao; payment_helper.php inahitaji
// jedwali zote za vocha. Majaribio yanahitaji kupima mantiki ya
// malipo BILA hivyo viwili, kwa hiyo yanaweka matoleo yao kabla ya
// kupakia faili hii.
//
// Kwenye production hakuna kinachotofautiana: functions hazipo, kwa
// hiyo faili zinapakiwa kama kawaida. Hii ni mshono wa kujaribu, siyo
// mabadiliko ya tabia - na bila mshono, njia ya pesa ingekuwa
// HAIJAJARIBIWA kabisa, ambayo ni hatari kubwa kuliko mshono.
if (!function_exists('snippeCreatePayment')) {
    require_once __DIR__ . '/snippe_client.php';
}
// daiMalipoYaGateway() inatoka hapa. Tunalitumia jedwali LILE LILE la
// vocha kwa makusudi - ona maelezo juu.
if (!function_exists('daiMalipoYaGateway')) {
    require_once __DIR__ . '/payment_helper.php';
}

/**
 * Dirisha ambalo ombi jipya linachukuliwa kuwa ni lile lile.
 * 120 > 90 ya Snippe kwa makusudi: kukadiria juu ni salama (mteja
 * anaambiwa "ombi lipo tayari kwenye simu yako"), kukadiria chini
 * ni kumlipisha mara mbili.
 */
if (!defined('PPP_DIRISHA_NAKALA')) define('PPP_DIRISHA_NAKALA', 120);

/** Kiwango cha chini cha Snippe. Config inasema 500; UKWELI ni 5000 kwa payout. */
if (!defined('PPP_KIASI_CHA_CHINI')) define('PPP_KIASI_CHA_CHINI', 1000);

/**
 * Huhesabu siku na bei za ombi, kutoka kwenye PLAN - siyo kwenye fomu.
 *
 * Kama siku zingetoka kwenye fomu, "mwezi mmoja" ingeweza kuwa siku
 * 3650 kwa kubadilisha namba kwenye kivinjari.
 *
 * @return array{siku:int, kiasi:float, plan_id:?int, plan_jina:?string}
 * @throws RuntimeException kama hakuna plan au bei ni sifuri
 */
function pppHesabuOmbi($conn, int $user_id, array $mteja, ?int $plan_id): array
{
    if ($plan_id !== null && $plan_id > 0) {
        $st = $conn->prepare(
            "SELECT pl.* FROM ppp_plans pl
               JOIN ppp_profiles p ON p.id = pl.profile_id
              WHERE pl.id = ? AND pl.user_id = ? AND p.router_id = ? AND pl.imewashwa = 1");
        $rid = (int) $mteja['router_id'];
        $st->bind_param('iii', $plan_id, $user_id, $rid);
        $st->execute();
        $plan = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$plan) throw new RuntimeException('Plan hiyo si yako au imezimwa.');
    } else {
        if ($mteja['plan_id'] === null) {
            throw new RuntimeException('Mteja huyu hana plan. Mpe plan kwanza.');
        }
        $st = $conn->prepare("SELECT * FROM ppp_plans WHERE id = ? AND user_id = ?");
        $pid = (int) $mteja['plan_id'];
        $st->bind_param('ii', $pid, $user_id);
        $st->execute();
        $plan = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$plan) throw new RuntimeException('Plan ya mteja haipatikani.');
    }

    $siku = ($plan['mzunguko'] === 'custom')
        ? (int) $plan['siku']
        : pppSikuZaMzunguko($plan['mzunguko'], (int) $plan['siku']);

    $kiasi = pppBeiYaMteja(
        $mteja['bei_maalum']   === null ? null : (float) $mteja['bei_maalum'],
        $plan['bei_ya_ofa']    === null ? null : (float) $plan['bei_ya_ofa'],
        (float) $plan['bei']);

    if ($siku < 1)  throw new RuntimeException('Siku za plan si sahihi.');
    if ($kiasi < PPP_KIASI_CHA_CHINI) {
        throw new RuntimeException('Kiasi cha chini kinachokubalika ni TSh '
            . number_format(PPP_KIASI_CHA_CHINI) . '.');
    }

    return ['siku' => $siku, 'kiasi' => $kiasi,
            'plan_id' => (int) $plan['id'], 'plan_jina' => $plan['jina']];
}

/**
 * Ombi la malipo linalosubiri kwa mteja huyu na kiasi hiki, likiwa
 * jipya zaidi ya PPP_DIRISHA_NAKALA sekunde. Null kama hakuna.
 *
 * Hii ndiyo tabaka la KWANZA la kinga dhidi ya reference inayotumika
 * tena: tusiiulize Snippe kabisa, badala ya kuiuliza na kupata jibu
 * lile lile.
 */
function pppOmbiLinalosubiri($conn, int $user_id, int $customer_id, float $kiasi): ?array
{
    $st = $conn->prepare(
        "SELECT * FROM ppp_payments
          WHERE user_id = ? AND customer_id = ? AND hali = 'pending'
            AND ABS(kiasi - ?) < 0.01
            AND created_at > (NOW() - INTERVAL ? SECOND)
       ORDER BY created_at DESC LIMIT 1");
    $dirisha = PPP_DIRISHA_NAKALA;
    $st->bind_param('iidi', $user_id, $customer_id, $kiasi, $dirisha);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: null;
}

/**
 * Huanzisha malipo: huandika rekodi ya 'pending', KISHA huomba Snippe
 * kutuma ombi la USSD kwenye simu ya mteja.
 *
 * MPANGILIO NI WA MAKUSUDI: rekodi kwanza. Kama ombi likifika Snippe
 * lakini jibu lipotee njiani (timeout), webhook itakuja ikiwa na
 * order_reference yetu - na rekodi itakuwepo kuipokea. Tungeanza na
 * Snippe, malipo yangefika bila rekodi ya kuyapokea.
 *
 * @return array{ok:bool, ombi:?array, nakala:bool, kosa:?string, subiri:bool}
 *         subiri=true inamaanisha "hatujui, poll" - SIYO kushindwa.
 */
function pppAnzishaMalipo($conn, int $user_id, int $customer_id,
                          ?int $plan_id, string $simu): array
{
    $jibu = fn(bool $ok, ?array $ombi, bool $nakala, ?string $kosa, bool $subiri = false)
        => ['ok' => $ok, 'ombi' => $ombi, 'nakala' => $nakala,
            'kosa' => $kosa, 'subiri' => $subiri];

    // ── Mteja ni wake? ──
    $st = $conn->prepare("SELECT * FROM ppp_customers WHERE id = ? AND user_id = ? LIMIT 1");
    $st->bind_param('ii', $customer_id, $user_id);
    $st->execute();
    $mteja = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$mteja) return $jibu(false, null, false, 'Mteja hajapatikana.');

    try {
        $h = pppHesabuOmbi($conn, $user_id, $mteja, $plan_id);
    } catch (RuntimeException $e) {
        return $jibu(false, null, false, $e->getMessage());
    }

    $simu = trim($simu) !== '' ? trim($simu) : (string) ($mteja['simu'] ?? '');
    if ($simu === '') {
        return $jibu(false, null, false, 'Hakuna namba ya simu ya kulipia.');
    }
    if (snippeNetworkName($simu) === null) {
        return $jibu(false, null, false,
            'Mtandao wa namba hii hauwezi kutumika. Tumia Vodacom, Tigo/Yas, Airtel au Halotel.');
    }

    // ── TABAKA 1: ombi lile lile tena? ──
    $zamani = pppOmbiLinalosubiri($conn, $user_id, $customer_id, $h['kiasi']);
    if ($zamani !== null) {
        return $jibu(true, $zamani, true,
            'Ombi la malipo lipo tayari kwenye simu ' . $zamani['simu']
            . '. Likamilishe hapo, au subiri sekunde ' . PPP_DIRISHA_NAKALA . ' ujaribu tena.');
    }

    // ── Rekodi kwanza ──
    // 'PPP-' + hex 10 = herufi 14. Idempotency-Key ya Snippe: 30 au chini.
    $order_ref = 'PPP-' . strtoupper(bin2hex(random_bytes(5)));

    try {
        $st = $conn->prepare(
            "INSERT INTO ppp_payments
                (user_id, customer_id, kiasi, simu, order_reference, njia, hali, siku)
             VALUES (?,?,?,?,?, 'snippe', 'pending', ?)");
        $st->bind_param('iidssi', $user_id, $customer_id, $h['kiasi'], $simu, $order_ref, $h['siku']);
        $st->execute();
        $payment_id = $conn->insert_id;
        $st->close();
    } catch (Throwable $e) {
        return $jibu(false, null, false, 'Rekodi ya malipo haijaandikwa: ' . $e->getMessage());
    }

    // ── Lango limezimwa? ──
    // PAYMENT_MOCK_MODE inawaka pale SNIPPE_API_KEY haipo (mfano kwenye
    // kompyuta ya maendeleo). Bila ukaguzi huu tungempigia simu halisi
    // ya mteja kutoka kwenye box ya majaribio.
    //
    // MUHIMU: mock HAIKAMILISHI malipo. Rekodi inabaki 'pending' na
    // sababu imeandikwa. Kanuni "lango pekee huongeza siku" haina
    // mwanya wa maendeleo - mwanya wa maendeleo ni jinsi
    // retry_payment.php ilivyozalisha TSh 2.24M ya hewa.
    if (defined('PAYMENT_MOCK_MODE') && PAYMENT_MOCK_MODE) {
        $s = 'Lango la malipo limezimwa (hakuna SNIPPE_API_KEY). '
           . 'Rekodi imeandikwa lakini HAKUNA ombi lililotumwa.';
        $st = $conn->prepare("UPDATE ppp_payments SET kosa = ? WHERE id = ?");
        $st->bind_param('si', $s, $payment_id);
        $st->execute(); $st->close();
        return $jibu(true, pppPataMalipo($conn, $user_id, $payment_id), false, $s);
    }

    // ── Sasa lango ──
    $jina = (string) ($mteja['jina_kamili'] ?? '');
    $bp   = (string) ($mteja['barua_pepe'] ?? '');
    $res  = snippeCreatePayment($simu, $h['kiasi'], $order_ref, $jina, $bp);

    if (!$res['ok']) {
        // definitive=false inamaanisha ombi LINAWEZA kuwa limefika.
        // Kuiita 'failed' kungesema "mteja hakulipa" bila kujua.
        if (empty($res['definitive'])) {
            return $jibu(true, pppPataMalipo($conn, $user_id, $payment_id), false,
                'Hali ya ombi haijulikani. Tunaangalia... usilipishe tena.', true);
        }
        pppMarkMalipoFailed($conn, $user_id, $payment_id, $res['error']);
        return $jibu(false, null, false, $res['error']);
    }

    $snippe_ref = (string) ($res['reference'] ?? '');

    // ── TABAKA 1(b): Snippe ikarudisha reference ya ombi LINGINE ──
    // Dirisha la sekunde 120 halishiki kila kitu: mteja anaweza kuwa
    // na mabadiliko ya plan yenye bei ileile, au saa ya server ikawa
    // imerukwa. Reference ikiwa ya mtu mwingine, rekodi hii ni nakala.
    if ($snippe_ref !== '') {
        $st = $conn->prepare(
            "SELECT id, order_reference FROM ppp_payments
              WHERE gateway_reference = ? AND id <> ? LIMIT 1");
        $st->bind_param('si', $snippe_ref, $payment_id);
        $st->execute();
        $mwenzake = $st->get_result()->fetch_assoc();
        $st->close();

        if ($mwenzake) {
            pppMarkMalipoDuplicate($conn, $user_id, $payment_id,
                (string) $mwenzake['order_reference']);
            return $jibu(true, pppPataMalipo($conn, $user_id, (int) $mwenzake['id']), true,
                'Lango limerudisha malipo yale yale. Hakuna malipo ya pili - '
                . 'siku zitaongezwa mara MOJA.');
        }

        $st = $conn->prepare(
            "UPDATE ppp_payments SET gateway_reference = ? WHERE id = ? AND user_id = ?");
        $st->bind_param('sii', $snippe_ref, $payment_id, $user_id);
        $st->execute(); $st->close();
    }

    return $jibu(true, pppPataMalipo($conn, $user_id, $payment_id), false, null);
}

/** Malipo moja, kwa reseller huyu pekee. */
function pppPataMalipo($conn, int $user_id, int $payment_id): ?array
{
    $st = $conn->prepare('SELECT * FROM ppp_payments WHERE id = ? AND user_id = ? LIMIT 1');
    $st->bind_param('ii', $payment_id, $user_id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: null;
}

/** Malipo kwa order_reference yetu. Webhook huanzia hapa. */
function pppPataMalipoKwaRef($conn, string $order_reference): ?array
{
    $st = $conn->prepare('SELECT * FROM ppp_payments WHERE order_reference = ? LIMIT 1');
    $st->bind_param('s', $order_reference);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: null;
}

/**
 * 'failed' = MTEJA HAKULIPA. Hakuna matumizi mengine.
 * Malipo yaliyokwisha kamilika HAYAGUSWI - pesa imeingia.
 */
function pppMarkMalipoFailed($conn, int $user_id, int $payment_id, string $sababu): void
{
    $s = mb_substr($sababu, 0, 255);
    $st = $conn->prepare("UPDATE ppp_payments SET hali = 'failed', kosa = ?
                           WHERE id = ? AND user_id = ? AND hali = 'pending'");
    $st->bind_param('sii', $s, $payment_id, $user_id);
    $st->execute(); $st->close();
}

/**
 * Nakala ya malipo yale yale. SIYO 'failed' - mteja ALILIPA, mara
 * moja, na siku zilizoongezwa ziko kwenye rekodi mwenzake.
 */
function pppMarkMalipoDuplicate($conn, int $user_id, int $payment_id, string $mwenzake): void
{
    $s = mb_substr("Nakala ya malipo yale yale ya Snippe - siku ziliongezwa kwenye $mwenzake.", 0, 255);
    $st = $conn->prepare("UPDATE ppp_payments SET hali = 'duplicate', kosa = ?
                           WHERE id = ? AND user_id = ? AND hali = 'pending'");
    $st->bind_param('sii', $s, $payment_id, $user_id);
    $st->execute(); $st->close();
}

/**
 * HUKAMILISHA MALIPO YA LANGO. Hii ndiyo njia PEKEE ambayo malipo ya
 * Snippe huongeza siku. Hakuna ukurasa unaoweza kuifanya.
 *
 * Hatua, kwa mpangilio huu kwa sababu:
 *   1. KIASI LAZIMA KILINGANE - saini haithibitishi kiasi.
 *   2. DAI reference - PRIMARY KEY, haina mwanya wa mbio.
 *   3. Ongeza siku kwa pppCompletePayment() - idempotent yenyewe.
 *
 * @return array{hali:string, ujumbe:string, paid_until:?string}
 *         hali: completed | duplicate | amount_mismatch | failed | not_found
 */
function pppKamilishaKwaLango($conn, string $order_reference, string $snippe_ref,
                              ?float $kiasi_cha_gateway, string $sarafu = 'TZS'): array
{
    $m = pppPataMalipoKwaRef($conn, $order_reference);
    if (!$m) {
        return ['hali' => 'not_found', 'paid_until' => null,
                'ujumbe' => "Malipo $order_reference hayapo kwenye database."];
    }
    $user_id    = (int) $m['user_id'];
    $payment_id = (int) $m['id'];

    if ($m['hali'] === 'completed') {
        return ['hali' => 'completed', 'paid_until' => $m['paid_until_baada'],
                'ujumbe' => 'Yalikwisha kamilika.'];
    }
    if ($m['hali'] === 'duplicate') {
        return ['hali' => 'duplicate', 'paid_until' => null,
                'ujumbe' => 'Rekodi hii ni nakala; siku ziliongezwa mwenzake.'];
    }

    // ── 1. KIASI ──
    // Pesa IMEINGIA lakini kiasi kinatofautiana: hatukamilishi (siku
    // zingekuwa za bure) na hatuiti 'failed' (mteja ALILIPA). Mtu
    // LAZIMA aiangalie, kwa hiyo inabaki 'pending' na kosa limeandikwa.
    if ($kiasi_cha_gateway !== null
        && (abs((float) $m['kiasi'] - $kiasi_cha_gateway) > 0.01 || strtoupper($sarafu) !== 'TZS')) {
        $s = mb_substr('KIASI HAKILINGANI: lango limesema ' . $kiasi_cha_gateway . ' ' . $sarafu
                     . ' lakini ombi ni ' . $m['kiasi'] . ' TZS. Inahitaji ukaguzi wa mkono.', 0, 255);
        $st = $conn->prepare("UPDATE ppp_payments SET kosa = ? WHERE id = ? AND hali = 'pending'");
        $st->bind_param('si', $s, $payment_id);
        $st->execute(); $st->close();
        return ['hali' => 'amount_mismatch', 'paid_until' => null, 'ujumbe' => $s];
    }

    // ── 2. DAI ──
    if ($snippe_ref !== '') {
        $mmiliki = daiMalipoYaGateway($conn, $snippe_ref, $order_reference);
        if ($mmiliki !== $order_reference) {
            pppMarkMalipoDuplicate($conn, $user_id, $payment_id,
                $mmiliki !== '' ? $mmiliki : 'rekodi nyingine');
            return ['hali' => 'duplicate', 'paid_until' => null,
                    'ujumbe' => "Malipo haya yalidaiwa na $mmiliki."];
        }
        $st = $conn->prepare("UPDATE ppp_payments SET gateway_reference = ?
                               WHERE id = ? AND gateway_reference IS NULL");
        $st->bind_param('si', $snippe_ref, $payment_id);
        $st->execute(); $st->close();
    }

    // ── 3. SIKU ──
    // Router ni hiari: pppCompletePayment() huandika database kwanza,
    // na router ikishindikana malipo HAYAFUTWI - onyo pekee hurudi.
    // Router HAIPASWI KAMWE kuzuia siku. Kutafuta router kunakuja
    // kwanza kwa sababu pppCompletePayment() inaihitaji, lakini kosa
    // lolote hapa linakuwa null - na null inamaanisha "ongeza siku,
    // acha router". Mteja AMELIPA; router ni hatua ya pili.
    $API = null;
    try {
        $mteja = pppPataMteja2($conn, $user_id, (int) $m['customer_id']);
        if (isset($mteja['router_id'])) {
            $API = pppRouterApi($conn, $user_id, (int) $mteja['router_id']);
        }
    } catch (Throwable $e) {
        $API = null;
    }

    $r = pppCompletePayment($conn, $user_id, $payment_id, $snippe_ref, $API);
    if ($API !== null) $API->disconnect();

    if (!$r['ok']) {
        return ['hali' => 'failed', 'paid_until' => null,
                'ujumbe' => $r['kosa'] ?? 'Haijafanikiwa.'];
    }
    return ['hali' => 'completed', 'paid_until' => $r['paid_until'] ?? null,
            'ujumbe' => $r['onyo'] ?? 'Siku zimeongezwa.'];
}

/** Mteja kwa id, kwa reseller huyu. Ndogo, kwa matumizi ya ndani. */
function pppPataMteja2($conn, int $user_id, int $customer_id): array
{
    $st = $conn->prepare('SELECT * FROM ppp_customers WHERE id = ? AND user_id = ? LIMIT 1');
    $st->bind_param('ii', $customer_id, $user_id);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: [];
}

/**
 * KINGA: webhook ikipotea, huuliza Snippe moja kwa moja.
 *
 * Hili ndilo lililokosekana kwa lango la awali - webhook ikipotea,
 * mteja alilipa na hakuna kilichotokea, milele.
 */
function pppAngaliaLango($conn, int $user_id, int $payment_id): array
{
    $m = pppPataMalipo($conn, $user_id, $payment_id);
    if (!$m) return ['hali' => 'not_found', 'ujumbe' => 'Malipo hayapatikani.'];
    if ($m['hali'] !== 'pending') {
        return ['hali' => $m['hali'], 'ujumbe' => (string) ($m['kosa'] ?? ''),
                'paid_until' => $m['paid_until_baada']];
    }
    if (empty($m['gateway_reference'])) {
        return ['hali' => 'pending', 'ujumbe' => 'Bado hatuna reference ya lango.'];
    }

    $s = snippePaymentStatus((string) $m['gateway_reference']);
    if (!$s['ok']) return ['hali' => 'pending', 'ujumbe' => 'Lango hajajibu: ' . $s['error']];

    if ($s['status'] === 'success') {
        // Kiasi hakipo kwenye jibu la status, kwa hiyo null - ukaguzi
        // wa kiasi ulifanyika kwa webhook. Hii ni njia ya kurudi tu.
        return pppKamilishaKwaLango($conn, (string) $m['order_reference'],
                                    (string) $m['gateway_reference'], null);
    }
    if ($s['status'] === 'failed') {
        pppMarkMalipoFailed($conn, $user_id, $payment_id, 'Lango limesema malipo hayakukamilika.');
        return ['hali' => 'failed', 'ujumbe' => 'Malipo hayakukamilika.'];
    }
    return ['hali' => 'pending', 'ujumbe' => 'Bado inasubiriwa.'];
}
