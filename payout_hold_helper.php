<?php
/**
 * payout_hold_helper.php — kuzuia cash-out ya RESELLER MMOJA
 * ------------------------------------------------------------------------
 * Tarehe 2026-10-29 ukaguzi ulionyesha kwamba mfumo hauna njia ya kuzuia
 * cash-out ya mtu mmoja: `users` haina column ya kuzuia, `mikrotik_configs`
 * haina ya kuzima router, na kizuizi pekee kilichopo (PAYOUTS_ENABLED) ni
 * cha DUNIA YOTE. Kuzuia mtu mmoja kulihitaji kuumiza wasio na hatia.
 *
 * Faili hii inatoa kizuizi CHEMBAMBA: inazuia KUTOA PESA pekee.
 *
 * ── KINACHOENDELEA KUFANYA KAZI (kwa makusudi) ──
 *   ✓ kuuza vocha                ✓ malipo ya wateja (collection)
 *   ✓ wateja kuingia WiFi        ✓ router kuwa online
 *   ✓ kuona salio               ✓ historia yote
 *
 * ── KINACHOZUIWA ──
 *   ✗ requestRouterPayout()  - kuomba cash-out
 *   ✗ sendPayoutToGateway()  - admin kuidhinisha (PESA INATOKA HAPO)
 *
 * Kuzuia kunafanyika KWENYE SEHEMU MBILI kwa makusudi. Kuzuia kuomba
 * pekee hakutoshi: maombi yaliyokwisha kuwa 'pending' yangeweza
 * kuidhinishwa na pesa kutoka. Kuzuia kuidhinisha pekee hakutoshi
 * pia: foleni ingejaa maombi yanayopotosha salio.
 *
 * ── KWA NINI SIYO poll_payouts.php WALA snippe_webhook.php ──
 * Hizo HAZITOI pesa - zinasoma kilichokwisha tokea kwa Snippe na
 * kurekodi ukweli. Kuzizuia kungefanya rekodi zetu zisiwe sawa na
 * ukweli wa gateway: pesa ingekuwa imetoka lakini sisi tungesema
 * bado. Hold inazuia KITENDO, haifichi UKWELI.
 *
 * ── HOLD HAIGUSI SALIO ──
 * Hakuna hesabu inayobadilika. getOwnerRouterBalances() na
 * getRouterBalance() HAZIJUI jedwali hizi. Kama hold ingepunguza
 * salio, kuachia hold kungehitaji kurudisha salio - na hapo ndipo
 * makosa ya hesabu huzaliwa.
 *
 * ── ⚠️ INAFELI KWA KUFUNGA (fail closed) ──
 * Jedwali `payout_holds` likikosekana, KUTOA PESA KUNAZUIWA, siyo
 * kuruhusiwa. Kizuizi hiki kipo kwa sababu pesa iko hatarini; meza
 * iliyopotea ni DHARURA, siyo ruhusa. Hivyo MIGRATION LAZIMA IKIMBIE
 * KABLA ya kupandisha code hii - angalia mpango wa deploy. Kosa
 * linalotokea linaeleza wazi migration ipi inahitajika.
 * ------------------------------------------------------------------------
 */

require_once __DIR__ . '/error_logger.php';

/** Majukumu yanayoruhusiwa kuweka au kuachia hold. */
function payoutHoldAuthorizedRoles(): array
{
    return ['admin'];
}

/** Mtendaji ana haki ya kuweka/kuachia hold? */
function payoutHoldActorAllowed(array $actor): bool
{
    $role = strtolower(trim((string)($actor['role'] ?? '')));
    return ((int)($actor['id'] ?? 0)) > 0
        && in_array($role, payoutHoldAuthorizedRoles(), true);
}

/**
 * Rekodi tukio la hold (ongeza-pekee). Haitupi exception: kurekodi
 * historia KAMWE hakupaswi kuzuia kizuizi chenyewe kufanya kazi.
 */
function payoutHoldEvent($conn, array $e): void
{
    try {
        $sql = "INSERT INTO payout_hold_events
                  (hold_id, user_id, actor_user_id, actor_role, action, scope,
                   router_id, amount, reason, authorization_ref, detail)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)";
        $hold_id = isset($e['hold_id']) ? (int)$e['hold_id'] : null;
        $rid     = isset($e['router_id']) ? (int)$e['router_id'] : null;
        // DECIMAL hupita kama STRING: 'd' ni float, 'i' ingekata senti.
        $amount  = isset($e['amount']) ? (string)$e['amount'] : null;
        $uid     = (int)($e['user_id'] ?? 0);
        $aid     = (int)($e['actor_user_id'] ?? 0);
        $arole   = (string)($e['actor_role'] ?? '');
        $action  = (string)$e['action'];
        $scope   = (string)($e['scope'] ?? '');
        $reason  = (string)($e['reason'] ?? '');
        $auth    = $e['authorization_ref'] ?? null;
        $detail  = isset($e['detail'])
                     ? json_encode($e['detail'], JSON_UNESCAPED_UNICODE) : null;

        $st = $conn->prepare($sql);
        $st->bind_param('iiissssssss',
            $hold_id, $uid, $aid, $arole, $action, $scope,
            $rid, $amount, $reason, $auth, $detail);
        $st->execute();
        $st->close();
    } catch (Throwable $ex) {
        // Historia imeshindikana. Kizuizi kinaendelea kufanya kazi.
        error_log('payout_hold_helper.php payoutHoldEvent: ' . $ex->getMessage());
    }
}

/**
 * Hold INAYOFANYA KAZI inayozuia cash-out ya router hii?
 *
 * "Inafanya kazi" = ipo kwenye payout_holds NA haina row kwenye
 * payout_hold_releases. Hilo ni JOIN, siyo column inayoweza
 * kuandikwa upya - ndiyo maana kuachia hakuwezi kufichwa.
 *
 * Hold ya scope='account' inazuia routers ZOTE. Hold ya
 * scope='router' inazuia router MOJA.
 *
 * @return array{found:bool, hold:?array, error:?string}
 *         found=true ikiwa KUNA kizuizi (au hatuwezi kuthibitisha
 *         kwamba hakuna - angalia $error).
 */
function payoutActiveHold($conn, int $user_id, ?int $router_id): array
{
    try {
        $sql = "SELECT h.*
                  FROM payout_holds h
                  LEFT JOIN payout_hold_releases r ON r.hold_id = h.id
                 WHERE h.user_id = ?
                   AND r.id IS NULL
                   AND (h.scope = 'account'
                        OR (h.scope = 'router' AND h.router_id = ?))
                 ORDER BY h.scope = 'account' DESC, h.id ASC
                 LIMIT 1";
        $st = $conn->prepare($sql);
        $rid = $router_id ?? 0;
        $st->bind_param('ii', $user_id, $rid);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        return ['found' => (bool)$row, 'hold' => $row ?: null, 'error' => null];
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1146) {
            // ⚠️ INAFELI KWA KUFUNGA. Hatuwezi kuthibitisha kwamba
            // hakuna kizuizi, hivyo hatutoi pesa. Angalia kichwa cha faili.
            return ['found' => true, 'hold' => null,
                    'error' => 'migration_missing'];
        }
        throw $e;
    }
}

/**
 * Ujumbe wa kuzuia. Unatofautisha kizuizi halisi na migration
 * iliyopotea, kwa sababu matendo yanayohitajika ni TOFAUTI KABISA.
 */
function payoutHoldBlockMessage(array $res, bool $for_staff = false): string
{
    if (($res['error'] ?? null) === 'migration_missing') {
        return $for_staff
            ? 'Jedwali payout_holds halipo, hivyo cash-out imezuiwa kwa '
            . 'usalama. Tumia migrations/2026-10-30_payout_holds.sql kisha '
            . 'jaribu tena.'
            : 'Cash-out imesimama kwa muda kwa sababu za kiufundi. '
            . 'Salio lako ni salama. Wasiliana na msimamizi.';
    }

    $h = $res['hold'] ?? [];
    if ($for_staff) {
        return 'Cash-out imezuiwa na hold ' . (string)($h['hold_ref'] ?? '?')
             . ' (' . (string)($h['scope'] ?? '?')
             . (isset($h['router_id']) && $h['router_id'] !== null
                 ? ' router ' . (int)$h['router_id'] : '')
             . '): ' . (string)($h['reason'] ?? '')
             . ' [idhini: ' . (string)($h['authorization_ref'] ?? '') . ']';
    }

    // Ujumbe kwa reseller: unasema WAZI kwamba pesa ni salama na
    // kwamba biashara yake inaendelea. Kutoeleza hivyo huzalisha
    // simu za hofu na malalamiko.
    return 'Cash-out ya akaunti yako imesimamishwa kwa muda wakati '
         . 'upatanishi wa mahesabu unafanyika. Salio lako LIPO SALAMA na '
         . 'linaendelea kuhesabiwa. Kuuza vocha na huduma za wateja wako '
         . 'ZINAENDELEA kama kawaida. Wasiliana na msimamizi kwa taarifa.';
}

/**
 * Weka hold. Inaidempotent kwa (mtumiaji, scope, router, idhini).
 *
 * Inatarajiwa katika $in:
 *   user_id            (lazima) reseller anayezuiwa
 *   scope              (hiari)  'account' (default) au 'router'
 *   router_id          (lazima kwa scope='router')
 *   reason             (lazima) kwa nini - hakuna default
 *   authorization_ref  (lazima) rejea ya idhini - hakuna default
 *   evidence           (hiari)  array -> JSON
 *
 * @return array ['ok'=>bool, 'code'=>string, 'msg'=>string, ...]
 */
function payoutHoldPlace($conn, array $in, array $actor): array
{
    $fail = fn(string $code, string $msg) => ['ok' => false, 'code' => $code, 'msg' => $msg];

    if (!payoutHoldActorAllowed($actor)) {
        return $fail('unauthorized', 'Kuzuia cash-out inahitaji admin aliyeingia.');
    }

    $user_id = (int)($in['user_id'] ?? 0);
    $scope   = strtolower(trim((string)($in['scope'] ?? 'account')));
    $reason  = trim((string)($in['reason'] ?? ''));
    $auth    = trim((string)($in['authorization_ref'] ?? ''));
    $rid     = isset($in['router_id']) && $in['router_id'] !== ''
                 ? (int)$in['router_id'] : null;

    if ($user_id <= 0)  return $fail('missing_user', 'Reseller anayezuiwa anahitajika.');
    if (!in_array($scope, ['account', 'router'], true)) {
        return $fail('bad_scope', 'scope lazima iwe "account" au "router".');
    }
    if ($scope === 'router' && ($rid === null || $rid <= 0)) {
        return $fail('missing_router', 'scope="router" inahitaji router_id.');
    }
    if ($scope === 'account') $rid = null;   // CHECK constraint inadai hivi

    // Sababu na idhini HAZINA default kwa makusudi: kuzuia pesa ya mtu
    // bila rejea inayofuatilika ni hasa kile mkaguzi atauliza.
    if ($reason === '') {
        return $fail('missing_reason', 'Sababu ya kuzuia inahitajika (hakuna default).');
    }
    if ($auth === '') {
        return $fail('missing_authorization',
            'Rejea ya idhini ya menejimenti inahitajika (kumbukumbu, barua au tiketi).');
    }

    $conn->begin_transaction();
    try {
        // Shika row ya mtumiaji. requestRouterPayout() inashika ILE ILE
        // kabla ya kuunda ombi, hivyo kuweka hold na kuomba cash-out
        // HAVIWEZI kupishana: ya pili inasoma hali iliyokwisha badilika.
        $lk = $conn->prepare("SELECT id, username FROM users WHERE id = ? FOR UPDATE");
        $lk->bind_param('i', $user_id);
        $lk->execute();
        $u = $lk->get_result()->fetch_assoc();
        $lk->close();
        if (!$u) {
            $conn->rollback();
            return $fail('user_not_found', 'Mtumiaji #' . $user_id . ' hayupo.');
        }

        // Hold inayofanya kazi ikiwa tayari ipo, usiongeze ya pili.
        $cur = payoutActiveHold($conn, $user_id, $rid);
        if (!empty($cur['found']) && ($cur['error'] ?? null) === null) {
            $conn->rollback();
            return ['ok' => true, 'already' => true, 'code' => 'already_held',
                    'msg' => 'Hold inayofanya kazi tayari ipo ('
                           . (string)$cur['hold']['hold_ref'] . '); hakuna ya pili iliyowekwa.',
                    'hold' => $cur['hold']];
        }
        if (($cur['error'] ?? null) === 'migration_missing') {
            $conn->rollback();
            return $fail('migration_missing',
                'Jedwali payout_holds halipo. Tumia '
              . 'migrations/2026-10-30_payout_holds.sql kwanza.');
        }

        $sq = $conn->prepare("SELECT COUNT(*) c FROM payout_holds");
        $sq->execute();
        $n = (int)($sq->get_result()->fetch_assoc()['c'] ?? 0);
        $sq->close();
        $hold_ref = sprintf('PHD-%s-%04d', date('Ymd'), $n + 1);

        $by   = (int)$actor['id'];
        $role = (string)($actor['role'] ?? '');
        $ev   = isset($in['evidence'])
                  ? json_encode($in['evidence'], JSON_UNESCAPED_UNICODE) : null;

        $st = $conn->prepare(
            "INSERT INTO payout_holds
               (hold_ref, user_id, scope, router_id, reason, authorization_ref,
                placed_by, placed_role, evidence)
             VALUES (?,?,?,?,?,?,?,?,?)"
        );
        $st->bind_param('sisississ',
            $hold_ref, $user_id, $scope, $rid, $reason, $auth, $by, $role, $ev);
        $st->execute();
        $hold_id = (int)$conn->insert_id;
        $st->close();

        payoutHoldEvent($conn, [
            'hold_id' => $hold_id, 'user_id' => $user_id,
            'actor_user_id' => $by, 'actor_role' => $role,
            'action' => 'hold.placed', 'scope' => $scope, 'router_id' => $rid,
            'reason' => $reason, 'authorization_ref' => $auth,
            'detail' => ['hold_ref' => $hold_ref, 'username' => $u['username'] ?? ''],
        ]);

        $conn->commit();

        return ['ok' => true, 'already' => false, 'code' => 'held',
                'msg' => 'Hold ' . $hold_ref . ' imewekwa. Cash-out ya '
                       . ($scope === 'account' ? 'akaunti yote' : 'router ' . $rid)
                       . ' imezuiwa. Kuuza vocha na huduma za wateja ZINAENDELEA.',
                'hold' => payoutHold($conn, $hold_id)];

    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        if ((int)$e->getCode() === 1062) {
            // Idhini ile ile imekwisha tumika - ni idempotency, siyo kosa.
            $ex = $conn->prepare(
                "SELECT * FROM payout_holds
                  WHERE user_id = ? AND scope = ? AND IFNULL(router_id,0) = ?
                    AND authorization_ref = ? LIMIT 1"
            );
            $rid0 = $rid ?? 0;
            $ex->bind_param('isis', $user_id, $scope, $rid0, $auth);
            $ex->execute();
            $row = $ex->get_result()->fetch_assoc();
            $ex->close();
            if ($row) {
                return ['ok' => true, 'already' => true, 'code' => 'already_held',
                        'msg' => 'Hold yenye idhini hii ilikwisha wekwa ('
                               . (string)$row['hold_ref'] . ').',
                        'hold' => $row];
            }
            return $fail('duplicate', 'Idhini hii imekwisha tumika.');
        }
        if ((int)$e->getCode() === 1146) {
            return $fail('migration_missing',
                'Jedwali la hold halipo: ' . $e->getMessage()
              . '. Tumia migrations/2026-10-30_payout_holds.sql kwanza.');
        }
        if ((int)$e->getCode() === 3819) {
            return $fail('bad_scope',
                'scope na router_id hazilingani (CHECK constraint).');
        }
        logSystemError($conn, 'payout_hold_helper.php',
            'Kuweka hold kumeshindikana: ' . $e->getMessage(),
            ['user_id' => $user_id, 'context' => ['authorization_ref' => $auth]]);
        return $fail('db_error', 'Hitilafu ya database; HAKUNA kilichowekwa.');
    } catch (Throwable $e) {
        $conn->rollback();
        logSystemError($conn, 'payout_hold_helper.php',
            'Kuweka hold kumeshindikana: ' . $e->getMessage(),
            ['user_id' => $user_id, 'context' => ['authorization_ref' => $auth]]);
        return $fail('error', 'Hitilafu imetokea; HAKUNA kilichowekwa.');
    }
}

/**
 * Achia hold. Ni ROW MPYA, siyo kubadilisha hold ya zamani.
 *
 * ⚠️ `reconciled` LAZIMA iwe true. Kuachia pesa iliyozuiwa kwa ukaguzi
 * wa mahesabu KABLA ukaguzi ukamilike kungeondoa sababu ya kuzuia.
 * Operator anathibitisha wazi kwamba upatanishi ulikamilika.
 *
 * Inatarajiwa katika $in:
 *   hold_ref           (lazima)
 *   reason             (lazima)
 *   authorization_ref  (lazima) idhini ya KUACHIA (mpya)
 *   reconciled         (lazima) lazima iwe true
 *   evidence           (hiari)
 */
function payoutHoldRelease($conn, array $in, array $actor): array
{
    $fail = fn(string $code, string $msg) => ['ok' => false, 'code' => $code, 'msg' => $msg];

    if (!payoutHoldActorAllowed($actor)) {
        return $fail('unauthorized', 'Kuachia hold inahitaji admin aliyeingia.');
    }

    $ref    = trim((string)($in['hold_ref'] ?? ''));
    $reason = trim((string)($in['reason'] ?? ''));
    $auth   = trim((string)($in['authorization_ref'] ?? ''));
    $recon  = !empty($in['reconciled']);

    if ($ref === '')    return $fail('missing_hold', 'hold_ref inahitajika.');
    if ($reason === '') return $fail('missing_reason', 'Sababu ya kuachia inahitajika.');
    if ($auth === '') {
        return $fail('missing_authorization',
            'Rejea ya idhini ya KUACHIA inahitajika (tofauti na ya kuweka).');
    }
    if (!$recon) {
        return $fail('not_reconciled',
            'Kuachia kunahitaji uthibitisho kwamba upatanishi wa mahesabu '
          . 'ulikamilika (reconciled). Hiyo ndiyo sababu iliyoweka hold.');
    }

    $conn->begin_transaction();
    try {
        $lk = $conn->prepare("SELECT * FROM payout_holds WHERE hold_ref = ? FOR UPDATE");
        $lk->bind_param('s', $ref);
        $lk->execute();
        $hold = $lk->get_result()->fetch_assoc();
        $lk->close();
        if (!$hold) {
            $conn->rollback();
            return $fail('hold_not_found', 'Hold "' . $ref . '" haipo.');
        }
        $hold_id = (int)$hold['id'];

        $ex = $conn->prepare("SELECT * FROM payout_hold_releases WHERE hold_id = ?");
        $ex->bind_param('i', $hold_id);
        $ex->execute();
        $already = $ex->get_result()->fetch_assoc();
        $ex->close();
        if ($already) {
            $conn->rollback();
            return ['ok' => true, 'already' => true, 'code' => 'already_released',
                    'msg' => 'Hold hii ilikwisha achiwa ' . $already['released_at']
                           . ' (idhini: ' . $already['authorization_ref'] . ').',
                    'hold' => $hold, 'release' => $already];
        }

        $by   = (int)$actor['id'];
        $role = (string)($actor['role'] ?? '');
        $uid  = (int)$hold['user_id'];
        $rec  = 1;
        $ev   = isset($in['evidence'])
                  ? json_encode($in['evidence'], JSON_UNESCAPED_UNICODE) : null;

        $st = $conn->prepare(
            "INSERT INTO payout_hold_releases
               (hold_id, user_id, reason, authorization_ref, reconciled,
                released_by, released_role, evidence)
             VALUES (?,?,?,?,?,?,?,?)"
        );
        $st->bind_param('iissiiss',
            $hold_id, $uid, $reason, $auth, $rec, $by, $role, $ev);
        $st->execute();
        $st->close();

        payoutHoldEvent($conn, [
            'hold_id' => $hold_id, 'user_id' => $uid,
            'actor_user_id' => $by, 'actor_role' => $role,
            'action' => 'hold.released', 'scope' => (string)$hold['scope'],
            'router_id' => $hold['router_id'] !== null ? (int)$hold['router_id'] : null,
            'reason' => $reason, 'authorization_ref' => $auth,
            'detail' => ['hold_ref' => $ref, 'reconciled' => true,
                         'placed_authorization_ref' => (string)$hold['authorization_ref']],
        ]);

        $conn->commit();

        return ['ok' => true, 'already' => false, 'code' => 'released',
                'msg' => 'Hold ' . $ref . ' imeachiwa. Cash-out inaruhusiwa tena, '
                       . 'ikizingatia ukaguzi wa salio uliopo.',
                'hold' => $hold];

    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        if ((int)$e->getCode() === 1062) {
            return $fail('already_released', 'Hold hii ilikwisha achiwa.');
        }
        logSystemError($conn, 'payout_hold_helper.php',
            'Kuachia hold kumeshindikana: ' . $e->getMessage(),
            ['context' => ['hold_ref' => $ref]]);
        return $fail('db_error', 'Hitilafu ya database; HAKUNA kilichoachiwa.');
    } catch (Throwable $e) {
        $conn->rollback();
        logSystemError($conn, 'payout_hold_helper.php',
            'Kuachia hold kumeshindikana: ' . $e->getMessage(),
            ['context' => ['hold_ref' => $ref]]);
        return $fail('error', 'Hitilafu imetokea; HAKUNA kilichoachiwa.');
    }
}

/** Hold moja kwa id. */
function payoutHold($conn, int $hold_id): ?array
{
    $st = $conn->prepare(
        "SELECT h.*, r.released_at, r.released_by, r.reason AS release_reason,
                r.authorization_ref AS release_authorization_ref
           FROM payout_holds h
           LEFT JOIN payout_hold_releases r ON r.hold_id = h.id
          WHERE h.id = ?"
    );
    $st->bind_param('i', $hold_id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

/** Holds zote za mtumiaji (historia), mpya kwanza. */
function payoutHoldList($conn, int $user_id): array
{
    $out = [];
    try {
        $st = $conn->prepare(
            "SELECT h.*, r.released_at, r.released_by, r.reason AS release_reason,
                    r.authorization_ref AS release_authorization_ref
               FROM payout_holds h
               LEFT JOIN payout_hold_releases r ON r.hold_id = h.id
              WHERE h.user_id = ?
              ORDER BY h.id DESC"
        );
        $st->bind_param('i', $user_id);
        $st->execute();
        $res = $st->get_result();
        while ($x = $res->fetch_assoc()) $out[] = $x;
        $st->close();
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() !== 1146) throw $e;
    }
    return $out;
}
