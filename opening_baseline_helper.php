<?php
/**
 * opening_baseline_helper.php — MSINGI WA KUANZIA wa upatanishi
 * ------------------------------------------------------------------------
 * ⚠️⚠️ HII SIYO PESA ⚠️⚠️
 *
 * Faili hii inahifadhi NAMBA ZA KUMBUKUMBU zinazoonyesha mahali
 * upatanishi ulipoanzia. HAIONGEZI salio, HAIPUNGUZI deni, HAITENGENEZI
 * muamala, na HAIFUNGUI cash-out.
 *
 * KINGA KUU — KUTOKUWEPO, SIYO NIDHAMU
 * ------------------------------------
 * `reseller_opening_baselines` HAISOMWI na:
 *     balance_helper.php   — kukokotoa salio
 *     payout_helper.php    — kutuma pesa kwa gateway
 *     cash_out.php         — kuomba cash-out
 *
 * Faili hii HAIPASWI KAMWE kuitwa (require) na faili hizo tatu. Kiasi
 * cha msingi HAKIWEZI kuwa salio kwa sababu hesabu ya salio HAIIONI -
 * siyo kwa sababu mtu alikumbuka kuiacha. Jaribio linathibitisha hilo
 * kwa kuchunguza chanzo cha faili zenyewe.
 *
 * MTIRIRIKO (flow) vs AKIBA (stock)
 * ---------------------------------
 * "mauzo ya 29 Okt: 22,425" ni MTIRIRIKO - kiasi cha KIPINDI.
 * "salio linalopatikana: 168,500" ni AKIBA - hali ya WAKATI MMOJA.
 * Haviwezi kujumlishwa. `basis` LAZIMA ielezwe; haina default.
 *
 * KWA NINI VIPENGELE VYA LEDGER VINAHIFADHIWA
 * -------------------------------------------
 * Kila row inahifadhi net/disputed/paid/position KATIKA `effective_at`.
 * Hivyo mwaka ujao mtu anaweza kuuliza "namba hii ilitoka wapi?" na
 * kupata jibu bila kutegemea kumbukumbu ya mtu. Kama kiasi
 * kilichotolewa hakilingani na ledger, HAKIFICHWI: `verified=0` na
 * `variance` inahifadhi tofauti.
 * ------------------------------------------------------------------------
 */

require_once __DIR__ . '/error_logger.php';

if (!function_exists('senti')) {
    function senti($thamani): int { return (int)round(((float)$thamani) * 100); }
}
if (!function_exists('shil')) {
    function shil(int $senti): string { return number_format($senti / 100, 2, '.', ''); }
}

/** Majukumu yanayoruhusiwa kuanzisha msingi. */
function baselineAuthorizedRoles(): array
{
    return ['admin'];
}

function baselineActorAllowed(array $actor): bool
{
    $role = strtolower(trim((string)($actor['role'] ?? '')));
    return ((int)($actor['id'] ?? 0)) > 0
        && in_array($role, baselineAuthorizedRoles(), true);
}

/** Misingi inayotambulika. Mtiririko unahitaji kipindi; akiba haihitaji. */
function baselineBases(): array
{
    return ['verified_net_sales_for_period', 'available_balance_at'];
}

/**
 * Jenga upya vipengele vya ledger vya router MOJA katika wakati fulani.
 *
 * Hii ni NAKALA YA KUSOMA ya kanuni ya balance_helper.php, ikiwa na
 * kikomo cha wakati. HAIITI balance_helper.php kwa makusudi: faili hii
 * haipaswi kuwa na utegemezi kwa safu ya pesa, na safu ya pesa haipaswi
 * kujua faili hii ipo. Kanuni ni:
 *
 *   position = net(completed, <= t)
 *            - disputed(confirmed, haijatatuliwa, detected <= t)
 *            - paid_held(maombi yasiyo failed/rejected, created <= t)
 *
 * ⚠️ `available` HAIKOKOTOLEWI hapa. Msingi ni kumbukumbu; kutoa namba
 * inayoitwa "available" kungewakaribisha watu kuitumia kama salio.
 *
 * @param string|null $from  mwanzo wa kipindi (kwa mtiririko); null = tangu mwanzo
 * @return array{net:string, disputed:string, paid_held:string, position:string, txn_count:int}
 */
function baselineLedgerAt($conn, int $user_id, int $router_id,
                          string $at, ?string $from = null): array
{
    // Umiliki ni sharti: router ya mtu mwingine haiwezi kujengwa hapa.
    $own = $conn->prepare(
        "SELECT router_id FROM mikrotik_configs WHERE router_id = ? AND user_id = ? LIMIT 1"
    );
    $own->bind_param('ii', $router_id, $user_id);
    $own->execute();
    $has = (bool)$own->get_result()->fetch_assoc();
    $own->close();
    if (!$has) {
        return ['net' => '0.00', 'disputed' => '0.00', 'paid_held' => '0.00',
                'position' => '0.00', 'txn_count' => 0, 'owned' => false];
    }

    // (a) mapato halisi yaliyokamilika
    $sql = "SELECT IFNULL(SUM(net_amount),0) s, COUNT(*) c
              FROM payment_transactions
             WHERE router_id = ? AND status = 'completed' AND created_at <= ?";
    if ($from !== null) $sql .= " AND created_at >= ?";
    $st = $conn->prepare($sql);
    if ($from !== null) $st->bind_param('iss', $router_id, $at, $from);
    else                $st->bind_param('is',  $router_id, $at);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $net_c = senti($r['s'] ?? 0);
    $cnt   = (int)($r['c'] ?? 0);
    $st->close();

    // (b) yenye mashaka yaliyothibitishwa na hayajatatuliwa
    $disp_c = 0;
    try {
        $sql = "SELECT IFNULL(SUM(net_amount),0) s FROM transaction_disputes
                 WHERE router_id = ? AND confidence = 'confirmed'
                   AND resolved_at IS NULL AND detected_at <= ?";
        $st = $conn->prepare($sql);
        $st->bind_param('is', $router_id, $at);
        $st->execute();
        $disp_c = senti($st->get_result()->fetch_assoc()['s'] ?? 0);
        $st->close();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1146) throw $e;
    }

    // (c) cash-out iliyotoka au inayoshikilia (ikijumuisha ada)
    $st = $conn->prepare(
        "SELECT IFNULL(SUM(amount + fee_amount),0) s FROM payout_requests
          WHERE router_id = ? AND created_at <= ?
            AND status IN ('pending','approved','awaiting_approval','success')"
    );
    $st->bind_param('is', $router_id, $at);
    $st->execute();
    $paid_c = senti($st->get_result()->fetch_assoc()['s'] ?? 0);
    $st->close();

    return ['net' => shil($net_c), 'disputed' => shil($disp_c),
            'paid_held' => shil($paid_c),
            'position' => shil($net_c - $disp_c - $paid_c),
            'txn_count' => $cnt, 'owned' => true];
}

/**
 * Anzisha msingi wa router MOJA.
 *
 * $in: user_id, router_id, opening_amount, basis, effective_at (UTC),
 *      effective_tz, period_start (kwa mtiririko), reason, evidence_ref, notes
 *
 * @return array ['ok'=>bool,'code'=>string,'msg'=>string,'baseline'=>?array]
 */
function baselineEstablish($conn, array $in, array $actor): array
{
    $fail = fn(string $c, string $m) => ['ok' => false, 'code' => $c, 'msg' => $m];

    if (!baselineActorAllowed($actor)) {
        return $fail('unauthorized', 'Kuanzisha msingi inahitaji admin aliyeingia.');
    }

    $user_id = (int)($in['user_id'] ?? 0);
    $router  = (int)($in['router_id'] ?? 0);
    $basis   = trim((string)($in['basis'] ?? ''));
    $tz      = trim((string)($in['effective_tz'] ?? ''));
    $reason  = trim((string)($in['reason'] ?? ''));
    $ev      = trim((string)($in['evidence_ref'] ?? ''));
    $at_raw  = trim((string)($in['effective_at'] ?? ''));
    $from_raw= trim((string)($in['period_start'] ?? ''));

    if ($user_id <= 0) return $fail('missing_user', 'Reseller anahitajika.');
    if ($router  <= 0) return $fail('missing_router', 'Router inahitajika.');
    if (!in_array($basis, baselineBases(), true)) {
        return $fail('bad_basis',
            'basis lazima iwe "verified_net_sales_for_period" au "available_balance_at". '
          . 'Mtiririko na akiba HAVIFANANI, hivyo hakuna default.');
    }
    if ($reason === '') return $fail('missing_reason', 'Sababu inahitajika (hakuna default).');
    if ($ev === '')     return $fail('missing_evidence', 'Chanzo cha kiasi (evidence_ref) kinahitajika.');
    if ($tz === '')     return $fail('missing_tz', 'Ukanda wa saa uliotumika kuhesabu unahitajika.');
    if ($at_raw === '' || strtotime($at_raw) === false) {
        return $fail('missing_effective_at', 'effective_at (UTC) inahitajika, muundo Y-m-d H:i:s.');
    }
    $at = date('Y-m-d H:i:s', strtotime($at_raw));

    $from = null;
    if ($basis === 'verified_net_sales_for_period') {
        if ($from_raw === '' || strtotime($from_raw) === false) {
            return $fail('missing_period_start',
                'Mtiririko unahitaji period_start (UTC). Kiasi cha KIPINDI bila mwanzo '
              . 'wa kipindi haliwezi kuhakikiwa.');
        }
        $from = date('Y-m-d H:i:s', strtotime($from_raw));
        if (strtotime($from) > strtotime($at)) {
            return $fail('bad_period', 'period_start iko BAADA ya effective_at.');
        }
    } elseif ($from_raw !== '') {
        return $fail('bad_period',
            'Akiba (available_balance_at) HAIWEZI kuwa na period_start - ni hali ya wakati mmoja.');
    }

    if (!isset($in['opening_amount']) || trim((string)$in['opening_amount']) === '') {
        return $fail('missing_amount', 'Kiasi cha msingi kinahitajika.');
    }
    $amt_c = senti($in['opening_amount']);
    if ($amt_c < 0) return $fail('bad_amount', 'Kiasi cha msingi haliwezi kuwa hasi.');

    $conn->begin_transaction();
    try {
        // Jenga upya ledger KATIKA effective_at - hii ndiyo inayofanya
        // kiasi kiwe cha kuhojiwa, siyo cha kuaminiwa.
        $led = baselineLedgerAt($conn, $user_id, $router, $at, $from);
        if (empty($led['owned'])) {
            $conn->rollback();
            return $fail('not_owner', "Router {$router} si ya reseller #{$user_id}.");
        }

        // Kulinganisha: mtiririko unalinganishwa na mapato ya kipindi (net),
        // akiba inalinganishwa na position. Hii ni tofauti MUHIMU.
        $cmp_c = ($basis === 'verified_net_sales_for_period')
                   ? senti($led['net'])
                   : senti($led['position']);
        $var_c    = $amt_c - $cmp_c;
        $verified = ($var_c === 0) ? 1 : 0;

        $sq = $conn->prepare("SELECT COUNT(*) c FROM reseller_opening_baselines WHERE user_id = ?");
        $sq->bind_param('i', $user_id);
        $sq->execute();
        $n = (int)($sq->get_result()->fetch_assoc()['c'] ?? 0);
        $sq->close();
        $ref = sprintf('OBL-%s-%d-%02d', date('Ymd'), $user_id, $n + 1);

        $amt  = shil($amt_c);
        $var  = shil($var_c);
        $by   = (int)$actor['id'];
        $role = (string)($actor['role'] ?? '');
        $notes= (string)($in['notes'] ?? '');
        $net  = $led['net']; $dis = $led['disputed'];
        $pay  = $led['paid_held']; $pos = $led['position'];
        $tc   = (int)$led['txn_count'];

        $st = $conn->prepare(
            "INSERT INTO reseller_opening_baselines
               (baseline_ref, user_id, router_id, currency, opening_amount, basis,
                period_start, effective_at, effective_tz,
                led_net_collected, led_disputed, led_paid_held, led_position, led_txn_count,
                verified, variance, reason, evidence_ref, notes,
                established_by, established_role)
             VALUES (?,?,?,'TZS',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
        );
        $st->bind_param('siisssssssssiissssis',
            $ref, $user_id, $router, $amt, $basis, $from, $at, $tz,
            $net, $dis, $pay, $pos, $tc, $verified, $var,
            $reason, $ev, $notes, $by, $role);
        $st->execute();
        $id = (int)$conn->insert_id;
        $st->close();

        $conn->commit();

        $msg = $verified
            ? 'Msingi ' . $ref . ' umeanzishwa na UMETHIBITISHWA dhidi ya ledger.'
            : 'Msingi ' . $ref . ' umeanzishwa lakini HAUJATHIBITISHWA: ledger inasema TSh '
              . shil($cmp_c) . ', kilichotolewa ni TSh ' . $amt
              . ' (tofauti TSh ' . $var . '). Rekodi inaonyesha hilo WAZI.';

        return ['ok' => true, 'code' => $verified ? 'verified' : 'unverified',
                'msg' => $msg . ' HAKUNA salio lililobadilika.',
                'baseline' => baselineGet($conn, $id)];

    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        if ((int)$e->getCode() === 1062) {
            return $fail('already_established',
                'Msingi wa router hii, wakati huu na maana hii ulikwisha anzishwa. '
              . 'Hakuna rekodi ya pili iliyotengenezwa.');
        }
        if ((int)$e->getCode() === 3819) {
            return $fail('bad_period', 'basis na period_start hazilingani (CHECK).');
        }
        if ((int)$e->getCode() === 1146) {
            return $fail('migration_missing',
                'Jedwali reseller_opening_baselines halipo. Tumia '
              . 'migrations/2026-10-31_opening_baselines.sql kwanza.');
        }
        logSystemError($conn, 'opening_baseline_helper.php',
            'Kuanzisha msingi kumeshindikana: ' . $e->getMessage(),
            ['user_id' => $user_id, 'router_id' => $router]);
        return $fail('db_error', 'Hitilafu ya database; HAKUNA kilichorekodiwa.');
    } catch (Throwable $e) {
        $conn->rollback();
        logSystemError($conn, 'opening_baseline_helper.php',
            'Kuanzisha msingi kumeshindikana: ' . $e->getMessage(),
            ['user_id' => $user_id, 'router_id' => $router]);
        return $fail('error', 'Hitilafu imetokea; HAKUNA kilichorekodiwa.');
    }
}

/** Msingi mmoja kwa id. */
function baselineGet($conn, int $id): ?array
{
    $st = $conn->prepare("SELECT * FROM reseller_opening_baselines WHERE id = ?");
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

/** Misingi yote ya reseller, router kwa router. */
function baselineList($conn, int $user_id): array
{
    $out = [];
    try {
        $st = $conn->prepare(
            "SELECT b.*, m.router_label
               FROM reseller_opening_baselines b
               LEFT JOIN mikrotik_configs m ON m.router_id = b.router_id
              WHERE b.user_id = ?
              ORDER BY b.router_id, b.effective_at, b.id"
        );
        $st->bind_param('i', $user_id);
        $st->execute();
        $res = $st->get_result();
        while ($r = $res->fetch_assoc()) $out[] = $r;
        $st->close();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1146) throw $e;
    }
    return $out;
}

/**
 * Jumla ya misingi YA AINA MOJA pekee.
 *
 * ⚠️ HAKUNA function inayojumlisha misingi YOTE. Kujumlisha mtiririko
 * na akiba kungetoa namba isiyo na maana, na mbaya zaidi: namba
 * inayoonekana kama "salio lote". Kama unahitaji jumla, unalazimika
 * kuchagua AINA - na hilo ni la makusudi.
 *
 * Hii HAIWAKILISHI pesa inayoweza kutolewa KAMWE.
 */
function baselineTotalByBasis(array $baselines, string $basis): string
{
    $c = 0;
    foreach ($baselines as $b) {
        if (($b['basis'] ?? '') === $basis) $c += senti($b['opening_amount']);
    }
    return shil($c);
}
