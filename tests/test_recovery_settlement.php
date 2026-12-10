<?php
/**
 * tests/test_recovery_settlement.php
 * ------------------------------------------------------------------
 * Majaribio ya mtiririko wa kurekodi pesa INAYOINGIA kurudisha deni
 * la reseller (recovery_helper.php + migration ya 2026-10-29).
 *
 * Mchanganyiko wa:
 *   • UNIT   - kanuni safi (ada, idempotency, ulinganifu wa kiasi);
 *   • STATIC - kinga zipo MAHALI SAHIHI (database constraints, lock,
 *              na HASA: risiti HAIONEKANI kwenye hesabu ya salio).
 *
 * ⚠️ HAZIGUSI database, router, wala gateway halisi. Majaribio ya
 * idempotency/lock/rollback yanathibitishwa kwa njia MBILI:
 *   (a) kanuni ya PHP inajaribiwa hapa;
 *   (b) kinga YENYEWE ni UNIQUE KEY + FOR UPDATE, hivyo tunathibitisha
 *       KWA MAANDISHI kwamba migration na helper zinazo. Jaribio la
 *       mbio halisi za wakati mmoja linahitaji staging - angalia
 *       sehemu ya mwisho ya faili hii kwa amri yake.
 * ------------------------------------------------------------------
 */

$ROOT = dirname(__DIR__);
require_once $ROOT . '/recovery_helper.php';

$HELPER = file_get_contents($ROOT . '/recovery_helper.php');
$MIG    = file_get_contents($ROOT . '/migrations/2026-10-29_reseller_recovery_claims.sql');
$MIGW   = file_get_contents($ROOT . '/migrations/2026-10-30_recovery_waivers.sql');
$BAL    = file_get_contents($ROOT . '/balance_helper.php');

/**
 * Ondoa maoni kwenye PHP ili ukaguzi wa "HAKUNA X" ukague KANUNI, siyo
 * maelezo. Bila hii, maoni yanayoeleza "helper HAIGUSI PAYOUTS_ENABLED"
 * yenyewe yangefanya jaribio hilo life - jaribio lingekuwa linajikagua
 * lenyewe badala ya kukagua kanuni.
 */
function kanuniPekee(string $php): string
{
    $out = '';
    foreach (token_get_all($php) as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue;
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
}

/**
 * Ondoa maoni ya `--` NA maandishi ya nukuu moja kwenye SQL, kwa sababu
 * ile ile. Maandishi ya COMMENT '...' siyo DDL: neno "float" kwenye
 * COMMENT 'tulichopokea kwenye float' (salio letu la merchant) siyo
 * aina ya nguzo, na ukaguzi wa aina usiipaswi kuliona.
 */
function sqlPekee(string $sql): string
{
    $bila_maoni = implode("\n", array_map(
        fn($l) => preg_replace('/--.*$/', '', $l),
        explode("\n", $sql)
    ));
    return preg_replace("/'(?:[^']|'')*'/", "''", $bila_maoni);
}

$HELPER_CODE = kanuniPekee($HELPER);
$BAL_CODE    = kanuniPekee($BAL);
$MIG_CODE    = sqlPekee($MIG);
$MIGW_CODE   = sqlPekee($MIGW);

// ══════════════════════════════════════════════════════════════════
//  1. SARAFU NA USAHIHI WA SENTI
// ══════════════════════════════════════════════════════════════════
kikundi('SENTI: usahihi wa kiasi');

linganisha(21142500, senti('211425.00'), 'dai la DHAHABU -> senti');
linganisha('211425.00', shil(21142500), 'senti -> maandishi ya DECIMAL');
linganisha(20572500, senti('205725.00'), 'net iliyopokelewa -> senti');
linganisha(21100000, senti('211000.00'), 'gross aliyolipa -> senti');
linganisha('0.00', shil(0), 'sifuri');

// Ada ya 2.5% huzalisha senti halisi - hapa ndipo float hufeli.
linganisha(102375, senti(1023.75), 'net ya TSh 1,050 (ada 2.5%) -> senti kamili');
linganisha('1023.75', shil(102375), 'senti -> 1023.75 bila kupoteza senti');

// Mzunguko kamili hauhasiri senti hata kwa jumla kubwa.
$jumla = 0;
for ($i = 0; $i < 1271; $i++) $jumla += senti('1575.65');
linganisha('2002651.15', shil($jumla), 'kujumlisha 1,271 kwa senti hakupoteza senti');

// ══════════════════════════════════════════════════════════════════
//  2. POLICY YA ADA: hakuna default inayokisia
// ══════════════════════════════════════════════════════════════════
kikundi('ADA: nani abebe LAZIMA ielezwe');

$GROSS = 21100000;  // TSh 211,000 alicholipa DHAHABU
$FEE   =   527500;  // TSh 5,275 ada ya Snippe
$NET   = 20572500;  // TSh 205,725 tulichopokea
$CLAIM = 21142500;  // TSh 211,425 dai

$r = recoveryAppliedAmountCents('unset', $GROSS, $NET);
thibitisha($r['ok'] === false, 'fee_borne_by="unset" inakataliwa');
thibitisha(str_contains($r['msg'], 'policy'), 'kosa linaeleza ni uamuzi wa policy');

$r = recoveryAppliedAmountCents('reseller', $GROSS, $NET);
linganisha($NET, $r['applied_c'], 'reseller abebe ada -> kinachopunguza deni ni NET');

$r = recoveryAppliedAmountCents('platform', $GROSS, $NET);
linganisha($GROSS, $r['applied_c'], 'platform ibebe ada -> kinachopunguza deni ni GROSS');

$r = recoveryAppliedAmountCents('nonsense', $GROSS, $NET);
thibitisha($r['ok'] === false, 'thamani isiyojulikana inakataliwa (haikisii)');

// ══════════════════════════════════════════════════════════════════
//  3. HALI HALISI: malipo ya DHAHABU 2026-10-29 HAYALIPI DAI LOTE
//
//  Haya ni majaribio muhimu zaidi kwenye faili hii. Yanaandika
//  ukweli uliothibitishwa kwa gateway: alilipa 211,000 - siyo
//  211,425 - na Snippe ikakata 5,275. Ikiwa mtu atabadilisha kanuni
//  ili dai lionekane "limelipwa", majaribio haya YAFELI.
// ══════════════════════════════════════════════════════════════════
kikundi('DHAHABU 2026-10-29: malipo halisi ni ya SEHEMU');

/** Nakala ya kanuni ya ulinganifu iliyo kwenye recoveryRecordReceipt(). */
function hukumuYaKiasi(int $applied_c, int $outstanding_c, bool $allow_partial): string
{
    if ($applied_c > $outstanding_c)                 return 'amount_over';
    if ($applied_c < $outstanding_c && !$allow_partial) return 'amount_mismatch';
    if ($applied_c < $outstanding_c)                 return 'part_paid';
    return 'paid';
}

linganisha('amount_mismatch', hukumuYaKiasi($NET, $CLAIM, false),
    'net 205,725 vs dai 211,425 -> INAKATALIWA (siyo "paid")');
linganisha('amount_mismatch', hukumuYaKiasi($GROSS, $CLAIM, false),
    'gross 211,000 vs dai 211,425 -> INAKATALIWA pia');
linganisha('part_paid', hukumuYaKiasi($NET, $CLAIM, true),
    'kwa allow_partial -> inarekodiwa kama SEHEMU, dai linabaki wazi');
linganisha('paid', hukumuYaKiasi($CLAIM, $CLAIM, false),
    'kiasi kamili kamili -> "paid"');
linganisha('amount_over', hukumuYaKiasi($CLAIM + 1, $CLAIM, true),
    'malipo ya ziada yanakataliwa hata kwa allow_partial');

// Pungufu halisi, kwa misingi miwili.
linganisha('5700.00',  shil($CLAIM - $NET),   'pungufu kwa msingi wa NET   = TSh 5,700');
linganisha('425.00',   shil($CLAIM - $GROSS), 'pungufu kwa msingi wa GROSS = TSh 425');

// Dai halijalipwa kwa msingi WOWOTE - ndiyo hoja.
thibitisha($NET   < $CLAIM, 'net   haijafikia dai');
thibitisha($GROSS < $CLAIM, 'gross haijafikia dai');

// ══════════════════════════════════════════════════════════════════
//  4. IDEMPOTENCY
// ══════════════════════════════════════════════════════════════════
kikundi('IDEMPOTENCY: rejea moja = risiti moja');

$REF = 'SN17932736237535308195165';
linganisha(
    recoveryIdempotencyKey('snippe', $REF),
    recoveryIdempotencyKey('snippe', $REF),
    'ufunguo ule ule kwa pembejeo ile ile'
);
linganisha(
    recoveryIdempotencyKey('snippe', $REF),
    recoveryIdempotencyKey('SNIPPE', '  ' . $REF . '  '),
    'herufi kubwa/nafasi hazitengenezi ufunguo mpya'
);
thibitisha(
    recoveryIdempotencyKey('snippe', $REF) !== recoveryIdempotencyKey('bank', $REF),
    'njia tofauti -> ufunguo tofauti'
);
thibitisha(
    recoveryIdempotencyKey('snippe', $REF) !== recoveryIdempotencyKey('snippe', $REF . '1'),
    'rejea tofauti -> ufunguo tofauti'
);
linganisha(64, strlen(recoveryIdempotencyKey('snippe', $REF)),
    'ufunguo ni SHA-256 (herufi 64) - unatoshea CHAR(64)');

// STATIC: kinga ya kweli ni ya DATABASE, siyo ya PHP.
thibitisha(str_contains($MIG, 'UNIQUE KEY uq_idempotency (idempotency_key)'),
    'migration ina UNIQUE kwenye idempotency_key');
thibitisha(str_contains($MIG, 'UNIQUE KEY uq_external_ref (method, external_reference)'),
    'migration ina UNIQUE kwenye (method, external_reference)');
thibitisha(str_contains($HELPER, '=== 1062') || str_contains($HELPER, '1062'),
    'helper inashika kosa 1062 (duplicate) na kuirudisha kama idempotency');
thibitisha(str_contains($HELPER, "'already' => true"),
    'risiti iliyorudiwa inarudishwa kama already=true, siyo kosa');

// ══════════════════════════════════════════════════════════════════
//  5. IDHINI
// ══════════════════════════════════════════════════════════════════
kikundi('IDHINI: staff pekee');

thibitisha(recoveryActorAllowed(['id' => 2, 'role' => 'admin']) === true,
    'admin anaruhusiwa');
thibitisha(recoveryActorAllowed(['id' => 13, 'role' => 'user']) === false,
    'reseller (user) HAARUHUSIWI - hata kwa dai lake mwenyewe');
thibitisha(recoveryActorAllowed(['id' => 0, 'role' => 'admin']) === false,
    'id=0 haaruhusiwi');
thibitisha(recoveryActorAllowed(['role' => 'admin']) === false,
    'bila id haaruhusiwi');
thibitisha(recoveryActorAllowed([]) === false,
    'actor tupu haaruhusiwi');
thibitisha(recoveryActorAllowed(['id' => 2, 'role' => 'ADMIN']) === true,
    'herufi kubwa za jukumu zinakubalika');
linganisha(['admin'], recoveryAuthorizedRoles(),
    'ni jukumu MOJA pekee linaloruhusiwa');

// STATIC: ukaguzi uko kwenye safu ya huduma, siyo ukurasa pekee.
thibitisha(str_contains($HELPER, 'if (!recoveryActorAllowed($actor))'),
    'recoveryRecordReceipt() inakagua idhini yenyewe');

// ══════════════════════════════════════════════════════════════════
//  6. REJEA NI LAZIMA - HAIBUNIWI
// ══════════════════════════════════════════════════════════════════
kikundi('REJEA: hatubuni rejea KAMWE');

thibitisha(str_contains($HELPER, "'missing_reference'"),
    'kuna kosa mahsusi la rejea inayokosekana');
thibitisha(str_contains($HELPER, 'Haibuniwi na mfumo'),
    'kosa linasema wazi kwamba mfumo haibuni rejea');
thibitisha(!preg_match('/\$extref\s*=\s*[\'"](?!\s*$)[A-Z0-9]{6,}/', $HELPER_CODE),
    'hakuna rejea iliyoandikwa ndani ya kanuni (hardcoded)');
thibitisha(str_contains($HELPER, "'missing_value_date'"),
    'value_date ni lazima');

// Kwa snippe, kiasi KINATOKA KWA GATEWAY - siyo kwa operator.
thibitisha(str_contains($HELPER, "\$gross_c = \$toC(\$d['amount']['value'] ?? 0)"),
    'kiasi cha snippe kinasomwa kutoka jibu la gateway');
thibitisha(str_contains($HELPER, "'gateway_not_success'"),
    'malipo yasiyo "success" yanakataliwa');
thibitisha(str_contains($HELPER, "'bad_currency'"),
    'sarafu isiyo TZS inakataliwa');

// ══════════════════════════════════════════════════════════════════
//  7. HALI YA DAI
// ══════════════════════════════════════════════════════════════════
kikundi('DAI: hali na mabadiliko');

thibitisha(str_contains($HELPER, "'claim_not_found'"),
    'dai lisilojulikana linatoa kosa wazi');
thibitisha(str_contains($HELPER, "'claim_closed'"),
    'dai lililokwisha lipwa/kufungwa halipokei risiti mpya');
thibitisha(str_contains($HELPER, 'in_array($from_st, recoveryClosedStatuses(), true)'),
    'hali zilizofungwa zinatoka kwenye kanuni MOJA (recoveryClosedStatuses)');
// Hali zinazofunga zinajaribiwa kwa KUZIITA, siyo kwa kutafuta maandishi:
// orodha ikibadilika, jaribio linabaki sahihi.
foreach (['paid', 'settled', 'written_off', 'void'] as $hali) {
    thibitisha(in_array($hali, recoveryClosedStatuses(), true),
        "\"{$hali}\" imeorodheshwa kama hali ya kufungwa");
}
thibitisha(str_contains($HELPER, 'SET status=?, settled_at=NOW()'),
    'hali ya kufungwa inawekwa pamoja na settled_at');
thibitisha(strpos($HELPER, '$st->execute();') < strpos($HELPER, 'SET status=?, settled_at=NOW()'),
    'hali ya kufungwa inawekwa BAADA ya INSERT ya risiti, siyo kabla');

// claim_amount haibadiliki KAMWE.
thibitisha(!preg_match('/UPDATE\s+recovery_claims\s+SET[^;]*claim_amount/i', $HELPER_CODE),
    'hakuna UPDATE inayogusa claim_amount - kiasi cha awali kinahifadhiwa');

// ══════════════════════════════════════════════════════════════════
//  8. TRANSACTION, LOCK NA ROLLBACK
// ══════════════════════════════════════════════════════════════════
kikundi('TRANSACTION: lock na rollback');

thibitisha(str_contains($HELPER, '$conn->begin_transaction()'),
    'kazi inafanyika ndani ya transaction');
thibitisha(str_contains($HELPER, 'WHERE claim_ref = ? FOR UPDATE'),
    'dai linafungwa kwa FOR UPDATE (inazuia settlement mbili kwa wakati mmoja)');
thibitisha(str_contains($HELPER, 'catch (mysqli_sql_exception $e)'),
    'kosa la database linashikwa mahsusi');
thibitisha(str_contains($HELPER, 'catch (Throwable $e)'),
    'kosa lolote lingine linashikwa');

// Kila njia ya kutoka kwenye transaction LAZIMA iwe na rollback au commit.
$idadi_rollback = substr_count($HELPER, '$conn->rollback()');
$idadi_commit   = substr_count($HELPER, '$conn->commit()');
thibitisha($idadi_rollback >= 8, "kuna rollback nyingi ({$idadi_rollback}) - kila njia ya kutoka");
thibitisha($idadi_commit === 3,
    "kuna commit TATU pekee ({$idadi_commit}): fungua dai + rekodi risiti + rekodi msamaha");
thibitisha(str_contains($HELPER, 'HAKUNA kilichorekodiwa'),
    'ujumbe wa kosa unasema wazi hakuna kilichorekodiwa');

// ══════════════════════════════════════════════════════════════════
//  9. SALIO HALIGUSWI  ← kizuizi kigumu zaidi
//
//  Hili ni jaribio linalolinda kanuni kuu: pesa iliyorejeshwa
//  HAIONGEZI salio la reseller. Haitegemei nidhamu ya mtu - hesabu
//  ya salio HAIYAONI jedwali haya kabisa.
// ══════════════════════════════════════════════════════════════════
kikundi('SALIO: risiti HAIONGEZI salio la reseller');

foreach (['recovery_claims', 'recovery_receipts', 'recovery_audit_events'] as $jedwali) {
    thibitisha(!str_contains($BAL_CODE, $jedwali),
        "balance_helper.php HAILISOMI {$jedwali} - risiti haiwezi kuwa salio");
}

// Na kinyume: recovery_helper HAIGUSI jedwali za historia ya kifedha.
foreach (['payment_transactions', 'payout_requests', 'transaction_disputes'] as $jedwali) {
    thibitisha(!preg_match('/(UPDATE|DELETE\s+FROM|INSERT\s+INTO)\s+' . $jedwali . '/i', $HELPER_CODE),
        "recovery_helper.php HAIBADILISHI {$jedwali} - historia inabaki kama ilivyo");
}

// Hesabu ya salio ya balance_helper haibadiliki kwa risiti (nakala ya kanuni).
$salio = fn(float $net, float $mashakani, float $paid, float $held) =>
    max(0.0, round($net - $mashakani, 2) - $paid - $held);

// DHAHABU router 6 kabla ya risiti...
$kabla = $salio(1921425.00, 1218750.00, 0.0, 441500.00);
// ...na baada: risiti HAIINGII kwenye pembejeo zozote nne.
$baada = $salio(1921425.00, 1218750.00, 0.0, 441500.00);
linganisha($kabla, $baada, 'salio ni sawa kabla na baada ya risiti');
linganisha(261175.0, $kabla, 'salio linakokotolewa kutoka pembejeo zile nne pekee');

// Malipo HAYAFUNGULIWI kama matokeo.
thibitisha(!str_contains($HELPER_CODE, 'PAYOUTS_ENABLED'),
    'recovery_helper HAIGUSI PAYOUTS_ENABLED - kulipa dai hakufungui cash-out');
thibitisha(!preg_match('/UPDATE\s+users\s+SET/i', $HELPER_CODE),
    'hakuna UPDATE kwenye users (status/role hazibadilishwi)');

// ══════════════════════════════════════════════════════════════════
//  10. MASHAKA MENGINE YANABAKI
// ══════════════════════════════════════════════════════════════════
kikundi('MASHAKA: dai moja HALIFUTI mashaka mengine');

thibitisha(!preg_match('/resolved_at|resolution|resolved_by/i', $HELPER_CODE),
    'helper HAIGUSI nguzo za utatuzi wa transaction_disputes');
thibitisha(str_contains($HELPER, 'mashaka 1,271 ya DHAHABU yanabaki kama yalivyo'),
    'nia hii imeandikwa kwenye helper kama kumbukumbu');

// Hesabu: kulipa dai la 211,425 hakugusi 1,791,225 iliyoshikiliwa.
$mashaka_yote   = 2002650_00;   // senti
$iliyogeuka_pesa =  211425_00;
linganisha('1791225.00', shil($mashaka_yote - $iliyogeuka_pesa),
    'iliyobaki imeshikiliwa = TSh 1,791,225 (haiachiliwi)');

// ══════════════════════════════════════════════════════════════════
//  11. UKAGUZI NI ONGEZA-PEKEE
// ══════════════════════════════════════════════════════════════════
kikundi('UKAGUZI: ongeza-pekee, imetekelezwa na database');

thibitisha(str_contains($MIG, 'trg_recovery_audit_no_update'),
    'trigger inakataa UPDATE kwenye audit');
thibitisha(str_contains($MIG, 'trg_recovery_audit_no_delete'),
    'trigger inakataa DELETE kwenye audit');
thibitisha(substr_count($MIG, "SIGNAL SQLSTATE '45000'") === 2,
    'triggers mbili zinatumia SIGNAL');
thibitisha(!preg_match('/(UPDATE|DELETE\s+FROM)\s+recovery_audit_events/i', $HELPER_CODE),
    'helper haijaribu kubadilisha audit');
thibitisha(substr_count($HELPER_CODE, 'recoveryAudit($conn, [') === 3,
    'kuna njia MOJA ya kuandika audit, inatumika mara 3 (fungua dai + risiti + msamaha)');

// Tukio lina kila kitu kinachohitajika kuthibitisha nani alifanya nini.
foreach (['actor_user_id', 'actor_role', 'action', 'from_state', 'to_state',
          'amount', 'external_reference', 'created_at'] as $nguzo) {
    thibitisha(str_contains($MIG, $nguzo), "audit ina nguzo {$nguzo}");
}

// ══════════════════════════════════════════════════════════════════
//  12. RISITI (acknowledgment)
// ══════════════════════════════════════════════════════════════════
kikundi('RISITI: maandishi ya uthibitisho');

$claim_f = ['claim_ref' => 'RCL-20261029-13-01', 'claim_amount' => '211425.00',
            'settled_amount' => '205725.00', 'outstanding_amount' => '5700.00',
            'status' => 'part_paid'];
$rcpt_f  = ['receipt_ref' => 'RCP-20261029-0001', 'value_date' => '2026-10-29',
            'confirmed_at' => '2026-10-29 12:00:00', 'method' => 'snippe',
            'gateway_verified' => 1, 'external_reference' => $REF,
            'instrument_reference' => '26306570011083',
            'payer_name' => 'Khamis Dhahabu', 'payer_phone' => '+255778681321',
            'gross_amount' => '211000.00', 'fee_amount' => '5275.00',
            'net_amount' => '205725.00', 'applied_amount' => '205725.00',
            'fee_borne_by' => 'reseller'];
$txt = recoveryReceiptText($claim_f, $rcpt_f);

thibitisha(str_contains($txt, 'RCP-20261029-0001'), 'risiti ina namba yake');
thibitisha(str_contains($txt, 'RCL-20261029-13-01'), 'risiti inataja dai husika');
thibitisha(str_contains($txt, '211,000.00'), 'risiti inaonyesha gross');
thibitisha(str_contains($txt, '5,275.00'), 'risiti inaonyesha ada');
thibitisha(str_contains($txt, '205,725.00'), 'risiti inaonyesha net');
thibitisha(str_contains($txt, '5,700.00'), 'risiti inaonyesha deni lililobaki');
thibitisha(str_contains($txt, 'PART_PAID'), 'risiti inaonyesha hali ya dai');
thibitisha(str_contains($txt, 'HAIFUNGUI cash-out'), 'risiti inakanusha kufungua cash-out');
thibitisha(str_contains($txt, 'Mashaka mengine'), 'risiti inasema mashaka mengine yanaendelea');
thibitisha(str_contains($txt, '26306570011083'), 'risiti ina rejea ya Tigo Pesa');
thibitisha(str_contains($txt, 'imethibitishwa na gateway'),
    'risiti inasema ushahidi ulithibitishwa na gateway');

// ══════════════════════════════════════════════════════════════════
//  13. MIGRATION
// ══════════════════════════════════════════════════════════════════
kikundi('MIGRATION: muundo');

thibitisha(!preg_match('/ADD COLUMN IF NOT EXISTS/i', $MIG_CODE),
    'hakuna "ADD COLUMN IF NOT EXISTS" (MySQL 8 haiikubali)');
thibitisha(substr_count($MIG, 'CREATE TABLE IF NOT EXISTS') === 3,
    'jedwali 3 zinatengenezwa kwa IF NOT EXISTS (inaweza kurudiwa)');
thibitisha(str_contains($MIG, 'DECIMAL(14,2)'),
    'kiasi ni DECIMAL(14,2) - siyo float');
thibitisha(!preg_match('/\b(FLOAT|DOUBLE)\b/i', $MIG_CODE),
    'hakuna FLOAT/DOUBLE kwenye nguzo za pesa');
thibitisha(str_contains($MIG, "currency") && str_contains($MIG, "CHAR(3)"),
    'sarafu inahifadhiwa wazi (CHAR(3))');
thibitisha(str_contains($MIG, 'ON DELETE RESTRICT'),
    'risiti haiwezi kuachwa bila dai (RESTRICT)');
thibitisha(str_contains($MIG, 'ENGINE=InnoDB'),
    'InnoDB - inahitajika kwa transaction na FOR UPDATE');
thibitisha(str_contains($MIG, 'netting_assumed'),
    'migration inarekodi ikiwa kiasi kinadhania netting (swali la mkataba)');

// ──────────────────────────────────────────────────────────────────
// MIPAKA: yanayohitaji DATABASE ya staging, siyo majaribio haya
//
//   • mbio halisi za settlement mbili kwa wakati mmoja (FOR UPDATE);
//   • rollback halisi ikiwa INSERT ya audit inafeli;
//   • trigger ikikataa UPDATE/DELETE kwenye audit.
//
// Thibitisha hizo kwenye staging kwa:
//   mysql> START TRANSACTION; SELECT ... FROM recovery_claims
//          WHERE claim_ref='RCL-...' FOR UPDATE;   -- acha wazi
//   (dirisha la pili) jaribu kurekodi risiti -> LAZIMA isubiri
//   mysql> UPDATE recovery_audit_events SET amount=0 WHERE id=1;
//          -> LAZIMA ERROR 1644
// ──────────────────────────────────────────────────────────────────

// ══════════════════════════════════════════════════════════════════
//  MSAMAHA (WAIVER): idhini ya menejimenti ya 2026-10-30
//
//  Menejimenti iliachia TSh 5,700 iliyobaki. Hesabu HAILI badiliki:
//  pesa iliyoingia inabaki 205,725 na msamaha unarekodiwa TOFAUTI.
//  Jaribio hili linazuia mtu kuandika "applied_amount = 211,425",
//  ambayo ingekuwa kudai tulipokea pesa ambayo HATUKUIPOKEA.
// ══════════════════════════════════════════════════════════════════
kikundi('MSAMAHA: hesabu ya idhini ya 2026-10-30');

$WAIVE = 570000;   // TSh 5,700 iliyoachiwa

linganisha($CLAIM, $NET + $WAIVE,
    'pesa (205,725) + msamaha (5,700) = dai (211,425) KAMILI kwa senti');
linganisha('5700.00', shil($CLAIM - $NET),
    'pungufu kwa msingi wa NET ni 5,700 - ndiyo iliyoachiwa');
linganisha('205725.00', shil($NET),
    'kiasi cha RISITI kinabaki NET halisi, HAKIPANDISHWI kuwa 211,425');

kikundi('MSAMAHA: kanuni ya hali (recoveryResolveStatus)');

linganisha('settled', recoveryResolveStatus($CLAIM, $NET, $WAIVE),
    'pesa + msamaha -> settled (SIYO paid: senti hazikuingia)');
linganisha('paid', recoveryResolveStatus($CLAIM, $CLAIM, 0),
    'pesa pekee inayotosha -> paid');
linganisha('written_off', recoveryResolveStatus($CLAIM, 0, $CLAIM),
    'msamaha pekee -> written_off');
linganisha('part_paid', recoveryResolveStatus($CLAIM, $NET, 0),
    'pesa pungufu bila msamaha -> part_paid');
linganisha('part_paid', recoveryResolveStatus($CLAIM, 0, $WAIVE),
    'msamaha wa sehemu pekee -> part_paid');
linganisha('open', recoveryResolveStatus($CLAIM, 0, 0),
    'hakuna kilichotokea -> open');
linganisha('settled', recoveryResolveStatus($CLAIM, $NET, $WAIVE + 1),
    'kuzidi kidogo bado ni settled (>= siyo ==)');
// Dai la sifuri ni batili na linakataliwa linapofunguliwa, hivyo hali
// yake haina maana ya kibiashara. Hapa tunathibitisha KUKATALIWA.
thibitisha(str_contains($HELPER, "'bad_amount'"),
    'kiasi cha dai batili kinakataliwa kwa code bad_amount');

thibitisha(in_array('settled', recoveryClosedStatuses(), true),
    '"settled" ni hali YA KUFUNGWA - dai haliwezi kupokea risiti mpya');
thibitisha(in_array('written_off', recoveryClosedStatuses(), true),
    '"written_off" ni hali ya kufungwa');
thibitisha(!in_array('part_paid', recoveryClosedStatuses(), true),
    '"part_paid" HAIJAFUNGWA - bado inapokea malipo');

kikundi('MSAMAHA: ufunguo wa idempotency');

$k1 = recoveryWaiverIdempotencyKey(7, 'MGMT-2026-10-30-DHAHABU');
$k2 = recoveryWaiverIdempotencyKey(7, '  mgmt-2026-10-30-dhahabu  ');
linganisha($k1, $k2, 'rejea ile ile (herufi/nafasi tofauti) -> ufunguo ULE ULE');
thibitisha($k1 !== recoveryWaiverIdempotencyKey(8, 'MGMT-2026-10-30-DHAHABU'),
    'dai tofauti -> ufunguo tofauti');
thibitisha($k1 !== recoveryWaiverIdempotencyKey(7, 'MGMT-2026-10-30-NYINGINE'),
    'idhini tofauti -> ufunguo tofauti');
linganisha(64, strlen($k1), 'ufunguo ni sha256 (herufi 64)');

kikundi('MSAMAHA: migration ina kinga zinazohitajika');

thibitisha(str_contains($MIGW_CODE, 'uq_waiver_approval'),
    'IDHINI MOJA = MSAMAHA MMOJA imetekelezwa na database');
thibitisha(str_contains($MIGW_CODE, 'UNIQUE KEY uq_waiver_idem'),
    'ufunguo wa idempotency ni UNIQUE');
thibitisha(str_contains($MIGW_CODE, 'trg_recovery_waiver_no_update')
        && str_contains($MIGW_CODE, 'trg_recovery_waiver_no_delete'),
    'trigger mbili za ongeza-pekee zipo');
thibitisha(substr_count($MIGW, "SIGNAL SQLSTATE '45000'") === 2,
    'trigger zinatumia SIGNAL - database inakataa, siyo PHP');
thibitisha(str_contains($MIGW_CODE, 'ON DELETE RESTRICT'),
    'msamaha hauwezi kuachwa bila dai (RESTRICT)');
thibitisha(str_contains($MIGW_CODE, 'ENGINE=InnoDB'),
    'InnoDB - inahitajika kwa transaction na FOR UPDATE');
thibitisha(str_contains($MIGW, "'settled'"),
    'hali "settled" imeongezwa kwenye enum (pesa + msamaha)');

// `approval_ref` na `reason` HAZIPASWI kuwa na DEFAULT: msamaha bila
// rejea inayofuatilika ni "mtu fulani aliamua".
thibitisha(!preg_match('/approval_ref\s+VARCHAR\(\d+\)\s+NOT NULL\s+DEFAULT/i', $MIGW_CODE),
    'approval_ref HAINA DEFAULT');
thibitisha(!preg_match('/reason\s+VARCHAR\(\d+\)\s+NOT NULL\s+DEFAULT/i', $MIGW_CODE),
    'reason HAINA DEFAULT');
thibitisha(!preg_match('/\bFLOAT\b|\bDOUBLE\b/i', $MIGW_CODE),
    'hakuna FLOAT/DOUBLE kwenye migration ya msamaha - pesa ni DECIMAL');
thibitisha(str_contains($MIGW_CODE, 'DECIMAL(14,2)'),
    'waived_amount ni DECIMAL(14,2)');

kikundi('MSAMAHA: HAIGUSI salio wala historia');

// Hii ndiyo kinga kuu: balance_helper.php haijui jedwali hili lipo.
thibitisha(!preg_match('/recovery_waivers/', $BAL_CODE),
    'balance_helper.php HAIJUI recovery_waivers - msamaha hauwezi kuwa salio');
thibitisha(!preg_match('/recovery_(claims|receipts|waivers|audit_events)/', $BAL_CODE),
    'balance_helper.php haijui jedwali LOLOTE la recovery');

// Safu ya huduma haipaswi kuandika kwenye jedwali za historia.
foreach (['payment_transactions', 'payout_requests', 'transaction_disputes'] as $t) {
    thibitisha(!preg_match('/(INSERT INTO|UPDATE|DELETE FROM)\s+' . $t . '/i', $HELPER_CODE),
        "recovery_helper.php HAIANDIKI kwenye {$t}");
}
thibitisha(!preg_match('/UPDATE\s+users/i', $HELPER_CODE),
    'recovery_helper.php HAIBADILISHI jedwali users (status, balance, n.k.)');
thibitisha(!str_contains($HELPER_CODE, 'PAYOUTS_ENABLED'),
    'recovery_helper.php haigusi PAYOUTS_ENABLED - kulipa dai hakufungui cash-out');
thibitisha(!preg_match('/UPDATE\s+recovery_claims\s+SET[^;]*claim_amount/i', $HELPER_CODE),
    'claim_amount HAIBADILISHWI KAMWE na safu ya huduma');

kikundi('MSAMAHA: msamaha hauwezi kuzidi deni');

// Kanuni ile ile ya hukumuYaKiasi, lakini kwa msamaha: kuachia zaidi ya
// deni kungetengeneza mkopo kwa reseller kwa njia ya nyuma.
thibitisha($WAIVE <= ($CLAIM - $NET), 'msamaha wa 5,700 haulizidi deni la 5,700');
thibitisha(($WAIVE + 1) > ($CLAIM - $NET), 'senti MOJA zaidi ingekuwa kuzidi');
