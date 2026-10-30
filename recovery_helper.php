<?php
/**
 * recovery_helper.php — kurekodi pesa INAYOINGIA kurudisha deni la reseller
 * ------------------------------------------------------------------------
 * Tukio la 2026-10-28 liliacha upungufu wa hesabu kwa reseller. Reseller
 * anayerejesha pesa hiyo anahitaji risiti inayothibitika; na SISI
 * tunahitaji kuthibitisha kwamba pesa iliingia MARA MOJA, dai HUSIKA
 * lililipwa, na deni/mashaka MENGINE hayakuguswa.
 *
 * ── MIPAKA ILIYOKUSUDIWA (soma kabla ya kuhariri) ──
 *
 * 1. HAKUNA MKOPO UNAOTOLEWA. Jedwali hizi hazionekani kabisa kwenye
 *    hesabu ya salio - balance_helper.php inasoma payment_transactions,
 *    payout_requests, transaction_disputes, mikrotik_configs na users
 *    PEKEE. Risiti haiwezi kuongeza salio la reseller kwa sababu hesabu
 *    HAIIONI, siyo kwa sababu tumekumbuka kuiacha.
 *
 * 2. HAIGUSI HISTORIA. Hakuna UPDATE kwenye payment_transactions,
 *    payout_requests wala transaction_disputes hapa. Dai LIMOJA
 *    linabadilisha status; mashaka 1,271 ya DHAHABU yanabaki kama yalivyo.
 *
 * 3. HAIFUNGUI MALIPO. Hakuna kitu hapa kinachogusa PAYOUTS_ENABLED,
 *    mipaka ya fraud, wala `available_for_payout`. Kulipa dai moja
 *    HAKUREJESHI haki ya cash-out.
 *
 * 4. HESABU KWA SENTI. DECIMAL(14,2) + ada ya 2.5% huzalisha senti
 *    halisi. Kulinganisha kwa float kungefanya "211,425.00" na
 *    "211,424.999..." zionekane tofauti. Angalia senti()/shil().
 *
 * ⚠️ `applied_amount` SIYO sawa na kiasi alicholipa. Reseller anayelipa
 * kwa mobile money hulipa GROSS; sisi tunapokea NET (Snippe hukata
 * collection fee). Nani abebe ada ni swali la POLICY - `fee_borne_by`
 * LAZIMA ielezwe, haina default inayokisia.
 * ------------------------------------------------------------------------
 */

require_once __DIR__ . '/error_logger.php';

// senti()/shil() zilianzia incident/2026-10-28-payment-integrity/reconcile_money.php.
// Zinarudiwa hapa (kwa ulinzi wa function_exists) ili safu ya huduma isitegemee
// folda ya tukio, ambayo ni ushahidi wa kihistoria na haipaswi kuwa dependency.
if (!function_exists('senti')) {
    /** Badilisha thamani ya DECIMAL/float kuwa senti (integer). */
    function senti($thamani): int
    {
        return (int)round(((float)$thamani) * 100);
    }
}
if (!function_exists('shil')) {
    /** Badilisha senti kuwa maandishi ya DECIMAL(14,2) - yanafaa kwa SQL. */
    function shil(int $senti): string
    {
        return number_format($senti / 100, 2, '.', '');
    }
}

/** Majukumu yanayoruhusiwa kurekodi risiti ya kurejesha. */
function recoveryAuthorizedRoles(): array
{
    return ['admin'];
}

/**
 * Je, muigizaji huyu anaruhusiwa?
 *
 * Ukaguzi uko kwenye SAFU YA HUDUMA, siyo kwenye ukurasa pekee - ukurasa
 * mmoja ukilindwa, njia yoyote nyingine (script, API mpya, cron)
 * ingepita. Ni kanuni ile ile ya requestRouterPayout().
 */
function recoveryActorAllowed(array $actor): bool
{
    $role = strtolower(trim((string)($actor['role'] ?? '')));
    return ((int)($actor['id'] ?? 0)) > 0
        && in_array($role, recoveryAuthorizedRoles(), true);
}

/** Ufunguo wa idempotency: njia + rejea ya nje. */
function recoveryIdempotencyKey(string $method, string $external_reference): string
{
    return hash('sha256', strtolower(trim($method)) . '|' . trim($external_reference));
}

/**
 * Ongeza tukio la ukaguzi. Jedwali ni ONGEZA-PEKEE (triggers zinakataa
 * UPDATE/DELETE), hivyo hii ni njia MOJA tu ya kuandika historia.
 */
function recoveryAudit($conn, array $e): void
{
    $sql = "INSERT INTO recovery_audit_events
              (claim_id, receipt_id, waiver_id, actor_user_id, actor_role, action,
               from_state, to_state, currency, amount, external_reference, detail)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)";
    $claim_id   = isset($e['claim_id'])   ? (int)$e['claim_id']   : null;
    $receipt_id = isset($e['receipt_id']) ? (int)$e['receipt_id'] : null;
    $waiver_id  = isset($e['waiver_id'])  ? (int)$e['waiver_id']  : null;
    // DECIMAL hupita kama STRING, siyo 'i'/'d': 'i' ingekata senti kimyakimya
    // na 'd' ni float - hasa kile reconcile_money.php inakizuia.
    $amount     = isset($e['amount']) ? (string)$e['amount'] : null;
    $extref     = $e['external_reference'] ?? null;
    $detail     = isset($e['detail']) ? json_encode($e['detail'], JSON_UNESCAPED_UNICODE) : null;
    $actor_id   = (int)($e['actor_user_id'] ?? 0);
    $actor_role = (string)($e['actor_role'] ?? '');
    $action     = (string)$e['action'];
    $from_state = (string)($e['from_state'] ?? '');
    $to_state   = (string)($e['to_state'] ?? '');
    $currency   = (string)($e['currency'] ?? 'TZS');

    $st = $conn->prepare($sql);
    $st->bind_param(
        'iiiissssssss',
        $claim_id, $receipt_id, $waiver_id, $actor_id, $actor_role, $action,
        $from_state, $to_state, $currency, $amount, $extref, $detail
    );
    $st->execute();
    $st->close();
}

/**
 * Fungua dai jipya.
 *
 * `claim_amount` haibadiliki baada ya hapa. `netting_assumed` LAZIMA
 * iwe wazi: upungufu wa DHAHABU ni 211,425 ikiwa netting kati ya routers
 * inaruhusiwa, na 359,450 ikiwa hairuhusiwi. Hakuna mkataba uliopatikana,
 * hivyo dai lolote LAZIMA liseme lilichukua mtazamo upi.
 *
 * @return array ['ok'=>bool, 'msg'=>string, 'claim'=>?array]
 */
function recoveryOpenClaim($conn, array $in, array $actor): array
{
    if (!recoveryActorAllowed($actor)) {
        return ['ok' => false, 'msg' => 'Huna idhini ya kufungua dai.', 'claim' => null];
    }

    $user_id  = (int)($in['user_id'] ?? 0);
    $amount_c = senti($in['claim_amount'] ?? 0);
    $basis    = (string)($in['basis'] ?? '');
    $currency = strtoupper((string)($in['currency'] ?? 'TZS'));

    if ($user_id <= 0)                              return ['ok' => false, 'msg' => 'user_id si sahihi.', 'claim' => null];
    if ($amount_c <= 0)                             return ['ok' => false, 'msg' => 'Kiasi cha dai lazima kiwe zaidi ya sifuri.', 'claim' => null];
    if ($currency !== 'TZS')                        return ['ok' => false, 'msg' => 'Sarafu inayotumika ni TZS pekee.', 'claim' => null];
    if (!in_array($basis, ['netted', 'per_router'], true)) {
        return ['ok' => false, 'msg' => "basis lazima iwe 'netted' au 'per_router'.", 'claim' => null];
    }

    $conn->begin_transaction();
    try {
        $lk = $conn->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
        $lk->bind_param('i', $user_id);
        $lk->execute();
        if (!$lk->get_result()->fetch_assoc()) {
            $lk->close();
            $conn->rollback();
            return ['ok' => false, 'msg' => 'Mtumiaji hayupo.', 'claim' => null];
        }
        $lk->close();

        $seq = $conn->prepare("SELECT COUNT(*) c FROM recovery_claims WHERE user_id = ?");
        $seq->bind_param('i', $user_id);
        $seq->execute();
        $n = (int)($seq->get_result()->fetch_assoc()['c'] ?? 0);
        $seq->close();

        $claim_ref = sprintf('RCL-%s-%d-%02d', date('Ymd'), $user_id, $n + 1);
        $amt       = shil($amount_c);
        $netting   = !empty($in['netting_assumed']) ? 1 : 0;
        $evidence  = (string)($in['evidence_ref'] ?? '');
        $notes     = (string)($in['notes'] ?? '');
        $opened_by = (int)$actor['id'];

        $st = $conn->prepare(
            "INSERT INTO recovery_claims
               (claim_ref, user_id, currency, claim_amount, basis,
                netting_assumed, evidence_ref, status, opened_by, notes)
             VALUES (?,?,?,?,?,?,?,'open',?,?)"
        );
        // Mpangilio: claim_ref s, user_id i, currency s, claim_amount s(DECIMAL),
        // basis s, netting_assumed i, evidence_ref s, opened_by i, notes s.
        // Kuchanganya 6 na 7 kungegeuza evidence_ref (njia ya folda) kuwa 0.
        $st->bind_param('sisssisis', $claim_ref, $user_id, $currency, $amt,
                        $basis, $netting, $evidence, $opened_by, $notes);
        $st->execute();
        $claim_id = (int)$conn->insert_id;
        $st->close();

        recoveryAudit($conn, [
            'claim_id'      => $claim_id,
            'actor_user_id' => $opened_by,
            'actor_role'    => (string)$actor['role'],
            'action'        => 'claim.opened',
            'from_state'    => '',
            'to_state'      => 'open',
            'currency'      => $currency,
            'amount'        => $amt,
            'detail'        => ['basis' => $basis, 'netting_assumed' => (bool)$netting,
                                'evidence_ref' => $evidence],
        ]);

        $conn->commit();
        return ['ok' => true, 'msg' => 'Dai limefunguliwa: ' . $claim_ref,
                'claim' => recoveryClaim($conn, $claim_id)];
    } catch (Throwable $e) {
        $conn->rollback();
        logSystemError($conn, 'recovery_helper.php',
            'Kufungua dai kumeshindikana: ' . $e->getMessage(),
            ['user_id' => $user_id]);
        return ['ok' => false, 'msg' => 'Hitilafu imetokea; dai halikufunguliwa.', 'claim' => null];
    }
}

/** Soma dai moja pamoja na jumla iliyolipwa (inakokotolewa, haihifadhiwi). */
function recoveryClaim($conn, int $claim_id): ?array
{
    $st = $conn->prepare("SELECT * FROM recovery_claims WHERE id = ?");
    $st->bind_param('i', $claim_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) return null;
    return recoveryClaimWithTotals($conn, $row);
}

/**
 * Ongeza jumla zinazokokotolewa kwenye row ya dai.
 *
 * `paid_amount` (pesa) na `waived_amount` (msamaha) zinaonyeshwa
 * TOFAUTI kwa makusudi. `settled_amount` ni jumla yao. Mtu
 * anayeangalia dai LAZIMA aweze kuona senti ngapi ziliingia na senti
 * ngapi ziliachiwa - kuzichanganya ndiyo hasa kosa tunalozuia.
 */
function recoveryClaimWithTotals($conn, array $row): array
{
    $sc = recoverySettledCents($conn, (int)$row['id']);
    $claim_c = senti($row['claim_amount']);

    $row['paid_amount']        = shil($sc['paid_c']);
    $row['waived_amount']      = shil($sc['waived_c']);
    $row['settled_amount']     = shil($sc['settled_c']);
    $row['outstanding_amount'] = shil($claim_c - $sc['settled_c']);
    return $row;
}

/** Tafuta dai kwa claim_ref. */
function recoveryClaimByRef($conn, string $claim_ref): ?array
{
    $st = $conn->prepare("SELECT id FROM recovery_claims WHERE claim_ref = ?");
    $st->bind_param('s', $claim_ref);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ? recoveryClaim($conn, (int)$row['id']) : null;
}

/** Risiti zilizorekodiwa kwa dai moja. */
/**
 * Jumla ya VIPENGELE VYOTE vinavyopunguza dai, kwa senti.
 *
 * Dai linapungua kwa NJIA MBILI pekee: pesa iliyoingia (risiti) na
 * msamaha uliothibitishwa (waiver). Zinakokotolewa, HAZIHIFADHIWI -
 * hivyo haziwezi kuachana na rekodi zinazozizalisha.
 *
 * ⚠️ FUNCTION HII NDIYO CHANZO KIMOJA. Njia ya risiti na njia ya
 * waiver zote mbili zinaiita. Kama kila moja ingekokotoa deni lake,
 * zingeweza kuachana: waiver ikirekodiwa kwanza, ukaguzi wa risiti
 * usiojua waiver ungeona deni kubwa kuliko lilivyo na kuruhusu
 * malipo ya ziada.
 *
 * @return array{paid_c:int, waived_c:int, settled_c:int}
 */
function recoverySettledCents($conn, int $claim_id): array
{
    $st = $conn->prepare(
        "SELECT IFNULL(SUM(applied_amount),0) s FROM recovery_receipts WHERE claim_id = ?"
    );
    $st->bind_param('i', $claim_id);
    $st->execute();
    $paid_c = senti($st->get_result()->fetch_assoc()['s'] ?? 0);
    $st->close();

    // Jedwali la waiver linaweza kuwa HALIPO (migration ya 2026-10-30
    // haijatumika). Risiti LAZIMA iendelee kufanya kazi bila hiyo,
    // vinginevyo kuongeza waiver kungevunja mtiririko uliokuwa salama.
    $waived_c = 0;
    try {
        $st = $conn->prepare(
            "SELECT IFNULL(SUM(waived_amount),0) s FROM recovery_waivers WHERE claim_id = ?"
        );
        $st->bind_param('i', $claim_id);
        $st->execute();
        $waived_c = senti($st->get_result()->fetch_assoc()['s'] ?? 0);
        $st->close();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1146) throw $e;   // 1146 = jedwali halipo
    }

    return ['paid_c' => $paid_c, 'waived_c' => $waived_c,
            'settled_c' => $paid_c + $waived_c];
}

/**
 * Hali ya dai kutokana na vipengele vyake. KANUNI MOJA, sehemu moja.
 *
 * Tofauti kati ya `paid` na `settled` ni ya MAKUSUDI na ni muhimu kwa
 * ukaguzi: dai lililofungwa kwa pesa + msamaha HALIKULIPWA kikamilifu.
 * Kuliita `paid` kungeficha kwamba senti zilizoachiwa HAZIKUINGIA.
 */
function recoveryResolveStatus(int $claim_c, int $paid_c, int $waived_c): string
{
    if ($paid_c + $waived_c >= $claim_c) {
        if ($paid_c <= 0)   return 'written_off';   // msamaha pekee
        if ($waived_c > 0)  return 'settled';       // pesa + msamaha
        return 'paid';                              // pesa pekee
    }
    return ($paid_c + $waived_c) > 0 ? 'part_paid' : 'open';
}

/** Hali zinazofunga dai - haliwezi kupokea risiti wala waiver mpya. */
function recoveryClosedStatuses(): array
{
    return ['paid', 'settled', 'written_off', 'void'];
}

/** Misamaha yote ya dai moja, kwa mpangilio wa idhini. */
function recoveryWaivers($conn, int $claim_id): array
{
    $out = [];
    try {
        $st = $conn->prepare(
            "SELECT * FROM recovery_waivers WHERE claim_id = ? ORDER BY approved_at, id"
        );
        $st->bind_param('i', $claim_id);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $out[] = $r;
        $st->close();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1146) throw $e;
    }
    return $out;
}

function recoveryReceipts($conn, int $claim_id): array
{
    $st = $conn->prepare(
        "SELECT * FROM recovery_receipts WHERE claim_id = ? ORDER BY confirmed_at, id"
    );
    $st->bind_param('i', $claim_id);
    $st->execute();
    $out = [];
    $res = $st->get_result();
    while ($r = $res->fetch_assoc()) $out[] = $r;
    $st->close();
    return $out;
}

/**
 * Kokotoa `applied_amount` kutoka gross/net kulingana na POLICY.
 *
 * Reseller hulipa GROSS; tunapokea NET. Ada ya gateway ni gharama ya
 * NJIA aliyochagua. Nani abebe ni uamuzi wa menejimenti, hivyo hakuna
 * default inayokisia - 'unset' inakataliwa.
 *
 * @return array ['ok'=>bool, 'msg'=>string, 'applied_c'=>int]
 */
function recoveryAppliedAmountCents(string $fee_borne_by, int $gross_c, int $net_c): array
{
    switch ($fee_borne_by) {
        case 'reseller':
            // Reseller abebe ada: kinachopunguza deni ni TULICHOPOKEA.
            return ['ok' => true, 'msg' => '', 'applied_c' => $net_c];
        case 'platform':
            // Sisi tubebe ada: kinachopunguza deni ni ALICHOLIPA.
            return ['ok' => true, 'msg' => '', 'applied_c' => $gross_c];
        default:
            return ['ok' => false, 'applied_c' => 0,
                    'msg' => 'fee_borne_by LAZIMA iwe "reseller" au "platform". '
                           . 'Ada ya gateway ya TSh ' . shil($gross_c - $net_c)
                           . ' haiwezi kugawanywa kimyakimya - ni uamuzi wa policy.'];
    }
}

/**
 * REKODI RISITI YA KUREJESHA PESA.
 *
 * Hii ni kiini. Inafanya, kwa mpangilio, ndani ya transaction MOJA:
 *
 *   1. ukaguzi wa idhini;
 *   2. rejea ya nje LAZIMA iwepo (hatubuni rejea KAMWE);
 *   3. kwa method='snippe', KIASI KINATOKA KWA GATEWAY - siyo kwa
 *      operator. Operator hawezi kuandika kiasi chochote;
 *   4. lock ya dai kwa FOR UPDATE (inazuia settlement mbili kwa wakati mmoja);
 *   5. INSERT ya risiti - uq_external_ref/uq_idempotency ni kinga ya
 *      database, siyo ya PHP;
 *   6. jumla inakokotolewa upya, status inabadilika paid/part_paid;
 *   7. tukio la ukaguzi linaongezwa;
 *   8. COMMIT. Hitilafu yoyote -> ROLLBACK, hakuna nusu-hali.
 *
 * @param array $in     method, external_reference, claim_ref, value_date,
 *                      fee_borne_by, allow_partial, (bank/cash: gross_amount,
 *                      fee_amount, net_amount, payer_name, payer_phone)
 * @param array $actor  ['id'=>int, 'role'=>string]
 *
 * @return array ['ok'=>bool, 'msg'=>string, 'code'=>string,
 *                'receipt'=>?array, 'claim'=>?array, 'already'=>bool]
 */
function recoveryRecordReceipt($conn, array $in, array $actor): array
{
    $fail = fn(string $code, string $msg) =>
        ['ok' => false, 'code' => $code, 'msg' => $msg,
         'receipt' => null, 'claim' => null, 'already' => false];

    // ── 1. IDHINI ──
    if (!recoveryActorAllowed($actor)) {
        return $fail('unauthorized', 'Huna idhini ya kurekodi risiti ya kurejesha.');
    }

    $method   = strtolower(trim((string)($in['method'] ?? '')));
    $extref   = trim((string)($in['external_reference'] ?? ''));
    $claimref = trim((string)($in['claim_ref'] ?? ''));
    $fee_by   = strtolower(trim((string)($in['fee_borne_by'] ?? 'unset')));
    $partial  = !empty($in['allow_partial']);

    if (!in_array($method, ['snippe', 'bank', 'cash', 'other'], true)) {
        return $fail('bad_method', 'method lazima iwe snippe|bank|cash|other.');
    }

    // ── 2. REJEA YA NJE NI LAZIMA ──
    // Hatubuni rejea. Bila rejea halisi hakuna kitu cha kuthibitisha
    // malipo baadaye, na risiti ingekuwa dai tupu.
    if ($extref === '') {
        return $fail('missing_reference',
            'Rejea halisi ya malipo ni LAZIMA (mfano rejea ya Snippe au ya benki). '
          . 'Haibuniwi na mfumo.');
    }
    if ($claimref === '') {
        return $fail('missing_claim', 'claim_ref ni lazima - dai lipi linalipwa?');
    }

    // ── 3. THIBITISHA KWA GATEWAY (snippe) ──
    // Kiasi kinatoka KWA GATEWAY. Operator anaweka rejea pekee.
    $gross_c = senti($in['gross_amount'] ?? 0);
    $fee_c   = senti($in['fee_amount']   ?? 0);
    $net_c   = senti($in['net_amount']   ?? 0);
    $gw_ok   = 0;
    $gw_stat = '';
    $payer_n = (string)($in['payer_name'] ?? '');
    $payer_p = (string)($in['payer_phone'] ?? '');
    $instr   = (string)($in['instrument_reference'] ?? '');
    $vdate   = (string)($in['value_date'] ?? '');
    $evidence = null;

    if ($method === 'snippe') {
        if (!function_exists('snippeRequest')) {
            return $fail('gateway_unavailable',
                'snippe_client.php haijapakiwa; siwezi kuthibitisha rejea.');
        }
        $res = snippeRequest('GET', '/v1/payments/' . rawurlencode($extref), null, [], 20);
        if (empty($res['ok'])) {
            return $fail('gateway_error',
                'Snippe haikuthibitisha rejea hii: ' . (string)($res['error'] ?? 'hitilafu'));
        }
        $d = $res['data'] ?? [];
        $gw_stat = (string)($d['status'] ?? '');
        if (strtolower($gw_stat) !== 'success') {
            return $fail('gateway_not_success',
                'Snippe inasema rejea hii ni "' . $gw_stat . '", siyo "success". '
              . 'Pesa haijaingia - risiti haitarekodiwa.');
        }

        $cur = strtoupper((string)($d['amount']['currency'] ?? ''));
        if ($cur !== 'TZS') {
            return $fail('bad_currency', 'Sarafu ya malipo ni ' . $cur . ', inatakiwa TZS.');
        }

        // asset_scale=0 kwa TZS: 'value' ni SHILINGI kamili, siyo senti.
        $scale   = (int)($d['amount']['asset_scale'] ?? 0);
        $toC     = fn($v) => (int)round(((float)$v) * (100 / (10 ** $scale)));
        $gross_c = $toC($d['amount']['value'] ?? 0);
        $fee_c   = $toC($d['settlement']['fees']['value'] ?? 0);
        $net_c   = $toC($d['settlement']['net']['value']  ?? ($gross_c - $fee_c));

        $payer_n = trim(((string)($d['customer']['first_name'] ?? '')) . ' '
                      . ((string)($d['customer']['last_name'] ?? '')));
        $payer_p = (string)($d['customer']['phone'] ?? '');
        $instr   = (string)($d['metadata']['psp_callback']['transactionId']
                            ?? ($d['external_reference'] ?? ''));
        if ($vdate === '') {
            $vdate = substr((string)($d['completed_at'] ?? $d['created_at'] ?? ''), 0, 10);
        }
        $gw_ok    = 1;
        $gw_stat  = 'success';
        $evidence = ['reference' => (string)($d['reference'] ?? $extref),
                     'external_reference' => (string)($d['external_reference'] ?? ''),
                     'channel' => $d['channel'] ?? null,
                     'completed_at' => (string)($d['completed_at'] ?? ''),
                     'gross' => shil($gross_c), 'fee' => shil($fee_c), 'net' => shil($net_c)];
    } else {
        // benki/cash: hakuna API. Kiasi kinatoka kwa operator, hivyo
        // gross LAZIMA iwe wazi na net isizidi gross.
        if ($gross_c <= 0) {
            return $fail('missing_amount',
                'Kwa method=' . $method . ' kiasi (gross_amount) ni lazima.');
        }
        if ($net_c <= 0) $net_c = $gross_c - $fee_c;
        if ($net_c > $gross_c) {
            return $fail('bad_amount', 'net_amount haiwezi kuzidi gross_amount.');
        }
    }

    if ($gross_c <= 0) return $fail('bad_amount', 'Kiasi cha malipo ni sifuri.');
    if ($vdate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $vdate)) {
        return $fail('missing_value_date', 'value_date (YYYY-MM-DD) ni lazima.');
    }

    // ── POLICY: nani abebe ada ──
    $ap = recoveryAppliedAmountCents($fee_by, $gross_c, $net_c);
    if (!$ap['ok']) return $fail('fee_policy_unset', $ap['msg']);
    $applied_c = $ap['applied_c'];

    $idem = recoveryIdempotencyKey($method, $extref);

    // ── 4-8. TRANSACTION ──
    $conn->begin_transaction();
    try {
        // Lock ya dai: settlement mbili kwa wakati mmoja zinapangwa mstari.
        $lk = $conn->prepare(
            "SELECT id, user_id, currency, claim_amount, status
               FROM recovery_claims WHERE claim_ref = ? FOR UPDATE"
        );
        $lk->bind_param('s', $claimref);
        $lk->execute();
        $claim = $lk->get_result()->fetch_assoc();
        $lk->close();

        if (!$claim) {
            $conn->rollback();
            return $fail('claim_not_found', 'Dai "' . $claimref . '" halipo.');
        }
        $claim_id = (int)$claim['id'];
        $from_st  = (string)$claim['status'];

        // ── IDEMPOTENCY KWANZA, KABLA YA UKAGUZI WOWOTE WA KIASI ──
        //
        // Mpangilio huu ni MUHIMU, na jaribio la database lilibaini kosa
        // hapa: risiti ya SEHEMU ya 205,725 ikirekodiwa, deni lililobaki
        // linakuwa 5,700. Kutuma risiti ILE ILE tena kungefanya ukaguzi wa
        // kiasi uone 205,725 > 5,700 na kurudisha "amount_over" - ujumbe
        // wa kupotosha kabisa kwa jaribio la pili lisilo na madhara.
        //
        // Jaribio la pili la rejea ILE ILE ni IDEMPOTENCY, siyo malipo ya
        // ziada. Hivyo linajibiwa kwanza, bila kujali hali ya dai wala
        // kiasi kilichobaki.
        $ex = $conn->prepare("SELECT * FROM recovery_receipts WHERE idempotency_key = ?");
        $ex->bind_param('s', $idem);
        $ex->execute();
        $exr = $ex->get_result()->fetch_assoc();
        $ex->close();
        if ($exr) {
            $conn->rollback();   // hakuna kilichobadilika - hakuna cha kuhifadhi
            return ['ok' => true, 'already' => true, 'code' => 'already_recorded',
                    'msg' => 'Risiti hii ilikwisha rekodiwa (' . $exr['receipt_ref']
                           . '); hakuna rekodi ya pili iliyotengenezwa.',
                    'receipt' => $exr, 'claim' => recoveryClaim($conn, $claim_id)];
        }

        if (in_array($from_st, recoveryClosedStatuses(), true)) {
            $conn->rollback();
            return $fail('claim_closed',
                'Dai "' . $claimref . '" liko katika hali "' . $from_st . '"; '
              . 'haliwezi kupokea risiti mpya.');
        }

        // Jumla iliyopunguza dai hadi sasa: pesa + misamaha.
        // Misamaha LAZIMA ihesabiwe hapa, vinginevyo waiver
        // iliyorekodiwa kwanza ingeacha deni lionekane kubwa kuliko
        // lilivyo, na risiti ya ziada ingepita.
        $sc        = recoverySettledCents($conn, $claim_id);
        $paid_c    = $sc['paid_c'];
        $waived_c  = $sc['waived_c'];
        $settled_c = $sc['settled_c'];

        $claim_c  = senti($claim['claim_amount']);
        $outst_c  = $claim_c - $settled_c;

        if ((string)$claim['currency'] !== 'TZS') {
            $conn->rollback();
            return $fail('bad_currency', 'Dai hili si la TZS.');
        }

        // ── Ulinganifu wa kiasi ──
        if ($applied_c > $outst_c) {
            $conn->rollback();
            return $fail('amount_over',
                'Kiasi kinachotumika (TSh ' . shil($applied_c) . ') kinazidi deni lililobaki '
              . '(TSh ' . shil($outst_c) . '). Malipo ya ziada yanahitaji uamuzi wa policy.');
        }
        if ($applied_c < $outst_c && !$partial) {
            $conn->rollback();
            return $fail('amount_mismatch',
                'Kiasi hakilingani: deni lililobaki ni TSh ' . shil($outst_c)
              . ' lakini kinachotumika ni TSh ' . shil($applied_c)
              . ' (alilipa gross TSh ' . shil($gross_c) . ', ada TSh ' . shil($fee_c)
              . ', tulipokea net TSh ' . shil($net_c) . '). '
              . 'Pungufu TSh ' . shil($outst_c - $applied_c) . '. '
              . 'Kama hii ni malipo ya SEHEMU yaliyokubaliwa, tuma allow_partial=1.');
        }

        // ── INSERT ya risiti ──
        $sq = $conn->prepare("SELECT COUNT(*) c FROM recovery_receipts");
        $sq->execute();
        $rn = (int)($sq->get_result()->fetch_assoc()['c'] ?? 0);
        $sq->close();
        $receipt_ref = sprintf('RCP-%s-%04d', date('Ymd'), $rn + 1);

        $user_id = (int)$claim['user_id'];
        $g = shil($gross_c); $f = shil($fee_c); $n = shil($net_c); $a = shil($applied_c);
        $ev = $evidence === null ? null : json_encode($evidence, JSON_UNESCAPED_UNICODE);
        $by = (int)$actor['id'];

        $st = $conn->prepare(
            "INSERT INTO recovery_receipts
               (receipt_ref, claim_id, user_id, method, external_reference,
                instrument_reference, currency, gross_amount, fee_amount, net_amount,
                applied_amount, fee_borne_by, value_date, gateway_verified,
                gateway_status, payer_name, payer_phone, confirmed_by,
                idempotency_key, evidence)
             VALUES (?,?,?,?,?,?,'TZS',?,?,?,?,?,?,?,?,?,?,?,?,?)"
        );
        $st->bind_param(
            'siisssssssssisssiss',
            $receipt_ref, $claim_id, $user_id, $method, $extref,
            $instr, $g, $f, $n, $a, $fee_by, $vdate, $gw_ok,
            $gw_stat, $payer_n, $payer_p, $by, $idem, $ev
        );
        $st->execute();
        $receipt_id = (int)$conn->insert_id;
        $st->close();

        // ── Hali mpya ya dai (kanuni moja: recoveryResolveStatus) ──
        $new_settled_c = $settled_c + $applied_c;
        $to_st = recoveryResolveStatus($claim_c, $paid_c + $applied_c, $waived_c);

        if (in_array($to_st, recoveryClosedStatuses(), true)) {
            $u = $conn->prepare(
                "UPDATE recovery_claims SET status=?, settled_at=NOW() WHERE id=?"
            );
        } else {
            $u = $conn->prepare(
                "UPDATE recovery_claims SET status=? WHERE id=?"
            );
        }
        $u->bind_param('si', $to_st, $claim_id);
        $u->execute();
        $u->close();

        recoveryAudit($conn, [
            'claim_id' => $claim_id, 'receipt_id' => $receipt_id,
            'actor_user_id' => $by, 'actor_role' => (string)$actor['role'],
            'action' => 'receipt.recorded',
            'from_state' => $from_st, 'to_state' => $to_st,
            'currency' => 'TZS', 'amount' => $a,
            'external_reference' => $extref,
            'detail' => ['receipt_ref' => $receipt_ref, 'method' => $method,
                         'gross' => $g, 'fee' => $f, 'net' => $n,
                         'fee_borne_by' => $fee_by,
                         'gateway_verified' => (bool)$gw_ok,
                         'instrument_reference' => $instr,
                         'outstanding_before' => shil($outst_c),
                         'outstanding_after'  => shil($claim_c - $new_settled_c),
                         'partial' => ($to_st === 'part_paid')],
        ]);

        $conn->commit();

        $msg = in_array($to_st, recoveryClosedStatuses(), true)
            ? 'Risiti ' . $receipt_ref . ' imerekodiwa. Dai ' . $claimref
              . ' limefungwa (hali: ' . $to_st . ').'
            : 'Risiti ' . $receipt_ref . ' imerekodiwa kama malipo ya SEHEMU. Dai '
              . $claimref . ' linabaki wazi; deni lililobaki TSh '
              . shil($claim_c - $new_settled_c) . '.';

        return ['ok' => true, 'already' => false, 'code' => $to_st, 'msg' => $msg,
                'receipt' => recoveryReceipt($conn, $receipt_id),
                'claim'   => recoveryClaim($conn, $claim_id)];

    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        if ((int)$e->getCode() === 1062) {
            // Kinga ya database imefanya kazi: rejea hii ilikwisha rekodiwa.
            // SIYO hitilafu - ni idempotency.
            $ex = $conn->prepare("SELECT * FROM recovery_receipts WHERE idempotency_key = ?");
            $ex->bind_param('s', $idem);
            $ex->execute();
            $exr = $ex->get_result()->fetch_assoc();
            $ex->close();
            if ($exr) {
                return ['ok' => true, 'already' => true, 'code' => 'already_recorded',
                        'msg' => 'Risiti hii ilikwisha rekodiwa (' . $exr['receipt_ref']
                               . '); hakuna rekodi ya pili iliyotengenezwa.',
                        'receipt' => $exr,
                        'claim' => recoveryClaimByRef($conn, $claimref)];
            }
            return $fail('duplicate', 'Rejea hii imekwisha tumika kwenye risiti nyingine.');
        }
        logSystemError($conn, 'recovery_helper.php',
            'Kurekodi risiti kumeshindikana: ' . $e->getMessage(),
            ['context' => ['claim_ref' => $claimref, 'external_reference' => $extref]]);
        return $fail('db_error', 'Hitilafu ya database; HAKUNA kilichorekodiwa.');
    } catch (Throwable $e) {
        $conn->rollback();
        logSystemError($conn, 'recovery_helper.php',
            'Kurekodi risiti kumeshindikana: ' . $e->getMessage(),
            ['context' => ['claim_ref' => $claimref, 'external_reference' => $extref]]);
        return $fail('error', 'Hitilafu imetokea; HAKUNA kilichorekodiwa.');
    }
}

/** Soma risiti moja. */
function recoveryReceipt($conn, int $receipt_id): ?array
{
    $st = $conn->prepare("SELECT * FROM recovery_receipts WHERE id = ?");
    $st->bind_param('i', $receipt_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

/**
 * Maandishi ya risiti (acknowledgment) - yanafaa kwa reseller na kwa faili.
 *
 * Yanasema WAZI kwamba malipo haya HAYAFUNGUI cash-out na HAYAGUSI
 * mashaka mengine. Risiti isiyoeleza hivyo huzalisha mgogoro mpya.
 */
function recoveryReceiptText(array $claim, array $receipt): string
{
    $L = [];
    $L[] = 'RISITI YA KUREJESHA PESA / RECOVERY RECEIPT';
    $L[] = str_repeat('=', 52);
    $L[] = 'Risiti namba   : ' . $receipt['receipt_ref'];
    $L[] = 'Dai            : ' . $claim['claim_ref'];
    $L[] = 'Tarehe ya pesa : ' . $receipt['value_date'];
    $L[] = 'Imerekodiwa    : ' . $receipt['confirmed_at'] . ' UTC';
    $L[] = '';
    $L[] = 'Njia           : ' . strtoupper((string)$receipt['method'])
         . ($receipt['gateway_verified'] ? ' (imethibitishwa na gateway)' : ' (haijathibitishwa na gateway)');
    $L[] = 'Rejea          : ' . $receipt['external_reference'];
    if (!empty($receipt['instrument_reference'])) {
        $L[] = 'Rejea ya mtoa  : ' . $receipt['instrument_reference'];
    }
    if (!empty($receipt['payer_name'])) {
        $L[] = 'Mlipaji        : ' . $receipt['payer_name'] . ' ' . $receipt['payer_phone'];
    }
    $L[] = '';
    $L[] = 'Alicholipa (gross) : TSh ' . number_format((float)$receipt['gross_amount'], 2);
    $L[] = 'Ada ya gateway     : TSh ' . number_format((float)$receipt['fee_amount'], 2);
    $L[] = 'Tulichopokea (net) : TSh ' . number_format((float)$receipt['net_amount'], 2);
    $L[] = 'Kilichopunguza deni: TSh ' . number_format((float)$receipt['applied_amount'], 2)
         . '  (ada inabebwa na: ' . $receipt['fee_borne_by'] . ')';
    $L[] = '';
    $L[] = 'Dai la awali       : TSh ' . number_format((float)$claim['claim_amount'], 2);
    $L[] = 'Jumla iliyolipwa   : TSh ' . number_format((float)$claim['settled_amount'], 2);
    $L[] = 'Deni lililobaki    : TSh ' . number_format((float)$claim['outstanding_amount'], 2);
    $L[] = 'Hali ya dai        : ' . strtoupper((string)$claim['status']);
    $L[] = '';
    $L[] = str_repeat('-', 52);
    $L[] = 'MUHIMU:';
    $L[] = '• Risiti hii inahusu DAI HILI PEKEE (' . $claim['claim_ref'] . ').';
    $L[] = '• HAIFUNGUI cash-out na HAIBADILISHI salio lolote.';
    $L[] = '• Mashaka mengine yaliyobaki yanaendelea kama yalivyo.';
    $L[] = '• Historia ya malipo na cash-out HAIKUBADILISHWA.';
    return implode("\n", $L) . "\n";
}

/**
 * Ufunguo wa idempotency wa waiver: IDHINI MOJA = MSAMAHA MMOJA.
 *
 * Rejea ya idhini (kumbukumbu ya kikao, barua, tiketi) ndiyo kitu
 * halisi kinachoidhinisha. Kuitumia kama ufunguo kunafanya kubofya
 * "hifadhi" mara mbili kusiwe na madhara.
 */
function recoveryWaiverIdempotencyKey(int $claim_id, string $approval_ref): string
{
    return hash('sha256', $claim_id . '|' . strtoupper(trim($approval_ref)));
}

/**
 * Rekodi MSAMAHA wa sehemu ya dai, ulioidhinishwa na menejimenti.
 *
 * ⚠️ HII SIYO PESA. Haiongezi salio, haitengenezi muamala, haigusi
 * payment_transactions. Inapunguza DAI pekee - na inahifadhi jina la
 * aliyeidhinisha, wakati, sababu na rejea ya idhini, ili uamuzi huu
 * uweze kuhojiwa baadaye.
 *
 * Inatarajiwa katika $in:
 *   claim_ref      (lazima) dai linalopunguzwa
 *   waived_amount  (lazima) kiasi cha kuachia, > 0, si zaidi ya deni
 *   reason         (lazima) kwa nini - hakuna default
 *   approval_ref   (lazima) rejea ya idhini ya menejimenti
 *   approved_at    (lazima) wakati menejimenti iliidhinisha (Y-m-d H:i:s)
 *   evidence       (hiari)  array itakayohifadhiwa kama JSON
 *
 * @return array ['ok'=>bool, 'code'=>string, 'msg'=>string, ...]
 */
function recoveryRecordWaiver($conn, array $in, array $actor): array
{
    $fail = function (string $code, string $msg) {
        return ['ok' => false, 'code' => $code, 'msg' => $msg];
    };

    if (!recoveryActorAllowed($actor)) {
        return $fail('unauthorized',
            'Kuachia deni ni hatua ya kifedha; inahitaji admin aliyeingia.');
    }

    $claimref = trim((string)($in['claim_ref'] ?? ''));
    $reason   = trim((string)($in['reason'] ?? ''));
    $apprref  = trim((string)($in['approval_ref'] ?? ''));
    $apprat   = trim((string)($in['approved_at'] ?? ''));

    if ($claimref === '') return $fail('missing_claim', 'Dai (claim_ref) linahitajika.');

    // Sababu na rejea ya idhini HAZINA default kwa makusudi. Msamaha
    // bila hizo ni "mtu fulani aliamua" - hasa kile ambacho ukaguzi
    // hauwezi kukifuatilia.
    if ($reason === '') {
        return $fail('missing_reason',
            'Sababu ya kuachia deni inahitajika (hakuna default).');
    }
    if ($apprref === '') {
        return $fail('missing_approval_ref',
            'Rejea ya idhini ya menejimenti inahitajika (kumbukumbu, barua au tiketi).');
    }
    if ($apprat === '' || strtotime($apprat) === false) {
        return $fail('missing_approved_at',
            'Wakati halisi wa idhini (approved_at) unahitajika, muundo Y-m-d H:i:s.');
    }
    $apprat = date('Y-m-d H:i:s', strtotime($apprat));

    if (!isset($in['waived_amount']) || trim((string)$in['waived_amount']) === '') {
        return $fail('missing_amount', 'Kiasi cha kuachia kinahitajika.');
    }
    $waive_c = senti($in['waived_amount']);
    if ($waive_c <= 0) {
        return $fail('bad_amount', 'Kiasi cha kuachia lazima kiwe zaidi ya sifuri.');
    }

    $conn->begin_transaction();
    try {
        $lk = $conn->prepare(
            "SELECT * FROM recovery_claims WHERE claim_ref = ? FOR UPDATE"
        );
        $lk->bind_param('s', $claimref);
        $lk->execute();
        $claim = $lk->get_result()->fetch_assoc();
        $lk->close();

        if (!$claim) {
            $conn->rollback();
            return $fail('claim_not_found', 'Dai "' . $claimref . '" halipo.');
        }
        $claim_id = (int)$claim['id'];
        $from_st  = (string)$claim['status'];
        $idem     = recoveryWaiverIdempotencyKey($claim_id, $apprref);

        // ── IDEMPOTENCY KWANZA (kanuni ile ile ya risiti) ──
        // Idhini ile ile ikitumwa tena ni kurudia, siyo msamaha wa pili.
        // Inajibiwa kabla ya ukaguzi wa kiasi au hali ya dai, kwa
        // sababu baada ya msamaha wa kwanza deni limepungua na ukaguzi
        // wa kiasi ungekataa kwa ujumbe wa kupotosha.
        $ex = $conn->prepare("SELECT * FROM recovery_waivers WHERE idempotency_key = ?");
        $ex->bind_param('s', $idem);
        $ex->execute();
        $exr = $ex->get_result()->fetch_assoc();
        $ex->close();
        if ($exr) {
            $conn->rollback();
            return ['ok' => true, 'already' => true, 'code' => 'already_recorded',
                    'msg' => 'Msamaha huu ulikwisha rekodiwa (' . $exr['waiver_ref']
                           . '); hakuna rekodi ya pili iliyotengenezwa.',
                    'waiver' => $exr, 'claim' => recoveryClaim($conn, $claim_id)];
        }

        if (in_array($from_st, recoveryClosedStatuses(), true)) {
            $conn->rollback();
            return $fail('claim_closed',
                'Dai "' . $claimref . '" liko katika hali "' . $from_st
              . '"; haliwezi kupokea msamaha mpya.');
        }
        if ((string)$claim['currency'] !== 'TZS') {
            $conn->rollback();
            return $fail('bad_currency', 'Dai hili si la TZS.');
        }

        $sc      = recoverySettledCents($conn, $claim_id);
        $claim_c = senti($claim['claim_amount']);
        $outst_c = $claim_c - $sc['settled_c'];

        // Hairuhusiwi kuachia zaidi ya deni lililobaki: hiyo
        // ingetengeneza mkopo kwa reseller kwa njia ya nyuma.
        if ($waive_c > $outst_c) {
            $conn->rollback();
            return $fail('amount_over',
                'Kiasi cha kuachia (TSh ' . shil($waive_c) . ') kinazidi deni lililobaki '
              . '(TSh ' . shil($outst_c) . '). Msamaha hauwezi kuzidi deni.');
        }

        $sq = $conn->prepare("SELECT COUNT(*) c FROM recovery_waivers");
        $sq->execute();
        $wn = (int)($sq->get_result()->fetch_assoc()['c'] ?? 0);
        $sq->close();
        $waiver_ref = sprintf('WVR-%s-%04d', date('Ymd'), $wn + 1);

        $user_id = (int)$claim['user_id'];
        $amt     = shil($waive_c);
        $role    = (string)($actor['role'] ?? '');
        $by      = (int)$actor['id'];
        $ev      = isset($in['evidence'])
                     ? json_encode($in['evidence'], JSON_UNESCAPED_UNICODE) : null;

        // approved_by na recorded_by ni MMOJA hapa: admin anayeingiza
        // rekodi ndiye anayethibitisha kwamba idhini ipo, na
        // approval_ref ndiyo inayoelekeza kwenye uamuzi wa menejimenti.
        $st = $conn->prepare(
            "INSERT INTO recovery_waivers
               (waiver_ref, claim_id, user_id, currency, waived_amount, reason,
                approval_ref, approved_by, approved_role, approved_at,
                recorded_by, idempotency_key, evidence)
             VALUES (?,?,?,'TZS',?,?,?,?,?,?,?,?,?)"
        );
        $st->bind_param(
            'siissssisiss',
            $waiver_ref, $claim_id, $user_id, $amt, $reason,
            $apprref, $by, $role, $apprat, $by, $idem, $ev
        );
        $st->execute();
        $waiver_id = (int)$conn->insert_id;
        $st->close();

        $to_st = recoveryResolveStatus($claim_c, $sc['paid_c'], $sc['waived_c'] + $waive_c);

        if (in_array($to_st, recoveryClosedStatuses(), true)) {
            $u = $conn->prepare(
                "UPDATE recovery_claims SET status=?, settled_at=NOW() WHERE id=?"
            );
        } else {
            $u = $conn->prepare("UPDATE recovery_claims SET status=? WHERE id=?");
        }
        $u->bind_param('si', $to_st, $claim_id);
        $u->execute();
        $u->close();

        recoveryAudit($conn, [
            'claim_id' => $claim_id, 'waiver_id' => $waiver_id,
            'actor_user_id' => $by, 'actor_role' => $role,
            'action' => 'waiver.recorded',
            'from_state' => $from_st, 'to_state' => $to_st,
            'currency' => 'TZS', 'amount' => $amt,
            'external_reference' => $apprref,
            'detail' => ['waiver_ref' => $waiver_ref, 'reason' => $reason,
                         'approval_ref' => $apprref, 'approved_at' => $apprat,
                         'approved_by' => $by,
                         'paid_so_far' => shil($sc['paid_c']),
                         'waived_before' => shil($sc['waived_c']),
                         'outstanding_before' => shil($outst_c),
                         'outstanding_after' => shil($outst_c - $waive_c),
                         'is_cash' => false],
        ]);

        $conn->commit();

        $left = $outst_c - $waive_c;
        $msg  = $left <= 0
            ? 'Msamaha ' . $waiver_ref . ' wa TSh ' . $amt . ' umerekodiwa. Dai '
              . $claimref . ' limefungwa (hali: ' . $to_st . ').'
            : 'Msamaha ' . $waiver_ref . ' wa TSh ' . $amt . ' umerekodiwa. Dai '
              . $claimref . ' linabaki wazi; deni lililobaki TSh ' . shil($left) . '.';

        return ['ok' => true, 'already' => false, 'code' => $to_st, 'msg' => $msg,
                'waiver' => recoveryWaiver($conn, $waiver_id),
                'claim'  => recoveryClaim($conn, $claim_id)];

    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        if ((int)$e->getCode() === 1062) {
            // Kinga ya database imefanya kazi: idhini hii ilikwisha tumika.
            $ex = $conn->prepare("SELECT * FROM recovery_waivers WHERE idempotency_key = ?");
            $idem_safe = $idem ?? '';
            $ex->bind_param('s', $idem_safe);
            $ex->execute();
            $exr = $ex->get_result()->fetch_assoc();
            $ex->close();
            if ($exr) {
                return ['ok' => true, 'already' => true, 'code' => 'already_recorded',
                        'msg' => 'Msamaha huu ulikwisha rekodiwa (' . $exr['waiver_ref']
                               . '); hakuna rekodi ya pili iliyotengenezwa.',
                        'waiver' => $exr,
                        'claim' => recoveryClaimByRef($conn, $claimref)];
            }
            return $fail('duplicate', 'Idhini hii imekwisha tumika kwenye dai hili.');
        }
        if ((int)$e->getCode() === 1146) {
            // Jedwali LOLOTE la recovery linaweza kuwa halipo (waivers au
            // audit). Tusiseme ni lipi kwa kukisia - ujumbe wa uongo
            // ungeelekeza operator mahali pasipo sahihi.
            return $fail('migration_missing',
                'Jedwali la recovery halipo: ' . $e->getMessage()
              . '. Tumia migrations/2026-10-29_reseller_recovery_claims.sql '
              . 'na migrations/2026-10-30_recovery_waivers.sql kwanza. '
              . 'HAKUNA kilichorekodiwa.');
        }
        logSystemError($conn, 'recovery_helper.php',
            'Kurekodi msamaha kumeshindikana: ' . $e->getMessage(),
            ['context' => ['claim_ref' => $claimref, 'approval_ref' => $apprref]]);
        return $fail('db_error', 'Hitilafu ya database; HAKUNA kilichorekodiwa.');
    } catch (Throwable $e) {
        $conn->rollback();
        logSystemError($conn, 'recovery_helper.php',
            'Kurekodi msamaha kumeshindikana: ' . $e->getMessage(),
            ['context' => ['claim_ref' => $claimref, 'approval_ref' => $apprref]]);
        return $fail('error', 'Hitilafu imetokea; HAKUNA kilichorekodiwa.');
    }
}

/** Msamaha mmoja kwa id. */
function recoveryWaiver($conn, int $waiver_id): ?array
{
    $st = $conn->prepare("SELECT * FROM recovery_waivers WHERE id = ?");
    $st->bind_param('i', $waiver_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

/**
 * Maandishi ya msamaha. Yanasema WAZI kwamba hakuna pesa iliyoingia,
 * ili rekodi hii isisomwe kama risiti.
 */
function recoveryWaiverText(array $claim, array $waiver): string
{
    $L = [];
    $L[] = 'HATI YA KUACHIA DENI / APPROVED WAIVER';
    $L[] = str_repeat('=', 52);
    $L[] = 'Msamaha namba  : ' . $waiver['waiver_ref'];
    $L[] = 'Dai            : ' . $claim['claim_ref'];
    $L[] = 'Kiasi kilichoachiwa: TSh ' . number_format((float)$waiver['waived_amount'], 2);
    $L[] = '';
    $L[] = 'Sababu         : ' . $waiver['reason'];
    $L[] = 'Rejea ya idhini: ' . $waiver['approval_ref'];
    $L[] = 'Iliidhinishwa  : ' . $waiver['approved_at'] . ' (na user #' . $waiver['approved_by'] . ')';
    $L[] = 'Imerekodiwa    : ' . $waiver['recorded_at'] . ' UTC (na user #' . $waiver['recorded_by'] . ')';
    $L[] = '';
    $L[] = 'Dai la awali       : TSh ' . number_format((float)$claim['claim_amount'], 2);
    $L[] = 'Pesa iliyoingia    : TSh ' . number_format((float)$claim['paid_amount'], 2);
    $L[] = 'Iliyoachiwa (jumla): TSh ' . number_format((float)$claim['waived_amount'], 2);
    $L[] = 'Deni lililobaki    : TSh ' . number_format((float)$claim['outstanding_amount'], 2);
    $L[] = 'Hali ya dai        : ' . strtoupper((string)$claim['status']);
    $L[] = '';
    $L[] = str_repeat('-', 52);
    $L[] = 'MUHIMU:';
    $L[] = '• HII SIYO RISITI. Hakuna pesa iliyoingia kwa kipengele hiki.';
    $L[] = '• Kiasi kilichoachiwa HAKIINGII kwenye salio la reseller.';
    $L[] = '• Msamaha huu unahusu DAI HILI PEKEE (' . $claim['claim_ref'] . ').';
    $L[] = '• HAUFUNGUI cash-out na HAUBADILISHI mashaka mengine.';
    return implode("\n", $L) . "\n";
}
