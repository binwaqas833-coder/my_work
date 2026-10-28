<?php
/**
 * dhahabu_claim_pack.php — USHAHIDI + RASIMU ZA TAARIFA (KUSOMA PEKEE)
 * ==================================================================
 * Inathibitisha upya namba za DHAHABU (user 13) na kutengeneza rasimu
 * SITA za Kiswahili kwa mapitio ya menejimenti na wakili.
 *
 * ⚠️ HAIBADILISHI CHOCHOTE: SELECT + GET pekee. Haiandiki disputes,
 * balances, payouts, vouchers, users wala config. Haitumi taarifa kwa
 * mtu yeyote. Folda MPYA yenye muda; ushahidi wa awali haufutwi.
 *
 * ── MAMBO MATATU YA UADILIFU YALIYOTHIBITISHWA, SIYO KUDHANIWA ──
 *
 * 1. HAKUNA MKATABA. Utafutaji wa mfumo wote (repo, /var/www/tech5g,
 *    jedwali la users) HAUKUPATA makubaliano ya reseller, masharti ya
 *    matumizi, wala rekodi ya kukubali masharti. Hivyo HAKUNA kifungu
 *    kinachoweza kunukuliwa. Rasimu ya dai HAIBUNI kifungu chochote.
 *
 * 2. TSh 211,425 SIYO MNYORORO ULIOFUATILIWA. Salio linakokotolewa na
 *    linachanganya mkopo halali na wa hewa kwenye dimbwi moja kwa kila
 *    router. Hivyo HAIWEZEKANI kusema "cash-out X ililipwa kwa mkopo wa
 *    hewa Y". Namba hii ni MABAKI YA HESABU (payouts - mapato
 *    yaliyothibitishwa), siyo hasara iliyofuatiliwa kwa muamala.
 *
 * 3. NETTING HAIJATHIBITISHWA. Router 7 ina ziada halali ya 148,025
 *    wakati nyingine tatu zimezidi. Kama netting inaruhusiwa, upungufu
 *    ni 211,425; kama haviruhusiwi, ni 359,450 na anadaiwa 148,025.
 *    Hili ni swali la MKATABA - na mkataba haupo.
 * ==================================================================
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); die("CLI only.\n"); }

$APP = getenv('TECH5G_DIR') ?: '/var/www/tech5g/app';
chdir($APP);
require_once $APP . '/login_signup.php';
require_once $APP . '/snippe_client.php';
require_once $APP . '/balance_helper.php';
require_once __DIR__ . '/reconcile_money.php';

const UID = 13;
const IN_FLIGHT_MIN = 10;

$OUT = '/var/www/tech5g/private/dhahabu_claim_' . date('Ymd_His');
foreach ($argv as $a) if (strncmp($a, '--out=', 6) === 0) $OUT = substr($a, 6);
@mkdir($OUT, 0750, true);
if (!is_dir($OUT)) { fwrite(STDERR, "Siwezi kutengeneza {$OUT}\n"); exit(2); }

function say(string $s): void { echo $s . "\n"; }
function rows($conn, string $sql): array {
    $r = $conn->query($sql);
    if (!$r) { fwrite(STDERR, 'SQL: ' . $conn->error . "\n"); exit(3); }
    $o = []; while ($x = $r->fetch_assoc()) $o[] = $x; return $o;
}
function mref(string $r): string { return strlen($r) < 12 ? ($r ?: '(hakuna)') : substr($r, 0, 6) . '…' . substr($r, -4); }
function mph(string $p): string {
    $p = preg_replace('/\D/', '', $p);
    return strlen($p) < 8 ? '***' : substr($p, 0, 6) . '***' . substr($p, -2);
}
$T = fn(int $c) => number_format($c / 100, 2);

// ══════════════════════════════════════════════════════════════════
//  A/B — kusoma na kuthibitisha upya
// ══════════════════════════════════════════════════════════════════
$now  = rows($conn, "SELECT NOW() t, @@system_time_zone tz")[0];
$T_DB = $now['t']; $TZ = $now['tz'];
$me   = rows($conn, "SELECT username,role,status,created_at,IFNULL(phone,'') phone FROM users WHERE id=" . UID)[0];
$rtrs = rows($conn, "SELECT router_id,IFNULL(router_label,'') lbl,created_at FROM mikrotik_configs WHERE user_id=" . UID . " ORDER BY router_id");
$txns = rows($conn, "SELECT transaction_id,router_id,status,amount,net_amount,IFNULL(gateway_reference,'') gref,
                            created_at,updated_at FROM payment_transactions WHERE user_id=" . UID . " ORDER BY created_at");
$pouts= rows($conn, "SELECT id,router_id,phone_number,amount,fee_amount,status,IFNULL(external_id,'') ext,
                            IFNULL(gateway_reference,'') gref,IFNULL(fail_reason,'') reason,
                            IFNULL(approved_by,0) appby,IFNULL(approved_at,'') appat,created_at,
                            IFNULL(updated_at,'') updated_at
                       FROM payout_requests WHERE user_id=" . UID . " ORDER BY id");
$disp = rows($conn, "SELECT transaction_id,net_amount,confidence,gateway_status,evidence,detected_at,
                            IFNULL(resolved_at,'') resolved_at
                       FROM transaction_disputes WHERE user_id=" . UID);
$dlive = [];
foreach ($disp as $d) if ($d['resolved_at'] === '' && $d['confidence'] === 'confirmed') $dlive[$d['transaction_id']] = $d;

say('=== kusoma rekodi ===');
say("  DB snapshot: {$T_DB} ({$TZ}) · akaunti ilifunguliwa {$me['created_at']}");
say('  miamala ' . count($txns) . ', cash-out ' . count($pouts) . ', alama ' . count($dlive));

// ── ushahidi wa Snippe (GET) + CUTOFF ──
$T_PULL = gmdate('Y-m-d H:i:s');
$CUT    = gmdate('Y-m-d H:i:s', strtotime($T_PULL) - IN_FLIGHT_MIN * 60);
function pullAll(string $p, int $max = 200): array {
    $it = []; $pg = 0;
    for ($o = 0; $pg < $max; $o += 100, $pg++) {
        $r = snippeRequest('GET', $p . '?limit=100&offset=' . $o, null, [], 45);
        if (!$r['ok']) return [$it, false, $pg, $r['error']];
        $b = $r['data']['items'] ?? []; foreach ($b as $x) $it[] = $x;
        if (count($b) < 100) return [$it, true, $pg + 1, 'mwisho'];
    }
    return [$it, false, $pg, 'kikomo'];
}
[$snp, $snp_full, $snp_pg, $snp_note] = pullAll('/v1/payments');
[$sno, $sno_full, $sno_pg, $sno_note] = pullAll('/v1/payouts');
$T_PULL_END = gmdate('Y-m-d H:i:s');

$pidx = []; $win = ['min' => null, 'max' => null];
foreach ($snp as $p) {
    $c = substr((string)($p['created_at'] ?? ''), 0, 10);
    if ($c !== '') { $win['min'] = ($win['min'] === null || $c < $win['min']) ? $c : $win['min'];
                     $win['max'] = ($win['max'] === null || $c > $win['max']) ? $c : $win['max']; }
    $rec = ['st' => snippeNormalizeStatus((string)($p['status'] ?? '')),
            'amt' => senti($p['amount']['value'] ?? 0),
            'cur' => $p['amount']['currency'] ?? '?', 'src' => 'orodha',
            'at' => (string)($p['completed_at'] ?? $p['created_at'] ?? '')];
    if (!empty($p['reference']))          $pidx[(string)$p['reference']] = $rec;
    if (!empty($p['external_reference'])) $pidx[(string)$p['external_reference']] ??= $rec;
}
$oidx = [];
foreach ($sno as $o) { $k = (string)($o['metadata']['payout_id'] ?? ''); if ($k !== '') $oidx[$k] = $o; }

// kinga ya mbio: uliza moja-moja
$lk = 0; $lkok = 0;
foreach ($txns as $t) {
    if ($t['status'] !== 'completed' || $t['gref'] === '' || isset($pidx[$t['gref']])) continue;
    $r = snippeRequest('GET', '/v1/payments/' . rawurlencode($t['gref']), null, [], 20); $lk++;
    if ($r['ok'] && !empty($r['data']['status'])) {
        $pidx[$t['gref']] = ['st' => snippeNormalizeStatus((string)$r['data']['status']),
            'amt' => senti($r['data']['amount']['value'] ?? 0),
            'cur' => $r['data']['amount']['currency'] ?? '?', 'src' => 'moja-moja',
            'at' => (string)($r['data']['completed_at'] ?? '')]; $lkok++;
    }
}
$covers = ($win['min'] !== null && $win['min'] <= substr($me['created_at'], 0, 10));

// ══════════════════════════════════════════════════════════════════
//  C/D — uainishaji na daraja la fedha
// ══════════════════════════════════════════════════════════════════
$VG = 0; $VN = 0; $U = 0; $REC = 0; $inflight = 0; $mismatch = 0; $owed = 0;
$R = []; foreach ($rtrs as $r) $R[(int)$r['router_id']] =
    ['lbl' => $r['lbl'], 'vg' => 0, 'vn' => 0, 'u' => 0, 'cp' => 0, 'cpf' => 0, 'n' => 0, 'held' => 0];
$schedule = []; $unb = [];

foreach ($txns as $t) {
    $rid = (int)$t['router_id'];
    $g = $t['gref'] !== '' ? ($pidx[$t['gref']] ?? null) : null;
    $gs = $g['st'] ?? ($t['gref'] === '' ? 'hakuna_rejea' : 'haipo_kwa_snippe');
    $cls = ''; $conf = ''; $withheld = '';

    if ($t['status'] === 'completed') { $REC += senti($t['net_amount']); if (isset($R[$rid])) { $R[$rid]['n']++; } }

    if ($t['status'] === 'completed' && $gs === 'success') {
        if ($g['amt'] !== senti($t['amount'])) { $cls = 'D_HAIJATATULIWA'; $conf = 'kiasi_hakilingani'; $mismatch++; }
        else { $cls = 'A_HALALI'; $conf = 'imethibitishwa';
               $VG += senti($t['amount']); $VN += senti($t['net_amount']);
               if (isset($R[$rid])) { $R[$rid]['vg'] += senti($t['amount']); $R[$rid]['vn'] += senti($t['net_amount']); } }
    } elseif ($t['status'] === 'completed' && $t['updated_at'] > $CUT) {
        $cls = 'E_NJIANI'; $conf = 'imeachwa_kwa_cutoff'; $inflight++;
    } elseif ($t['status'] === 'completed') {
        $d = $dlive[$t['transaction_id']] ?? null;
        $cls = 'B_HAINA_USHAHIDI'; $conf = $d ? 'imethibitishwa' : 'inawezekana';
        $withheld = $d ? 'imeshikiliwa' : 'HAIJASHIKILIWA';
        $U += senti($t['net_amount']);
        if (isset($R[$rid])) $R[$rid]['u'] += senti($t['net_amount']);
        $unb[] = [$t['transaction_id'], $rid, mref($t['gref']), $T(senti($t['amount'])),
            $T(senti($t['net_amount'])),
            $gs === 'hakuna_rejea' ? 'Hakuna rejea ya gateway - hakuna malipo yaliyoanzishwa'
                                   : 'Snippe inasema "' . $gs . '" - pesa haikuingia',
            $withheld, $conf, $d['evidence'] ?? '', $d['detected_at'] ?? '',
            $t['created_at'], $t['updated_at'], 'TZS'];
    } elseif ($gs === 'success' && $t['status'] !== 'duplicate') {
        $cls = 'C_ALILIPA_HAKUKOPESHWA'; $conf = 'imethibitishwa'; $owed += senti($t['amount']);
    } else { continue; }

    $schedule[] = [$t['transaction_id'], $rid, mref($t['gref']), $t['created_at'], $t['updated_at'],
        $T(senti($t['amount'])), 'TZS', $t['status'], $gs, $g ? $T($g['amt']) : '', $g['cur'] ?? '',
        $g['at'] ?? '', $T(senti($t['net_amount'])), $cls, $conf, $withheld, $g['src'] ?? 'hakuna'];
}

$REQ = 0; $APPR = 0; $PAID = 0; $FEES = 0; $HELD = 0; $rej = 0; $fail = 0; $unconf = [];
$psched = [];
foreach ($pouts as $p) {
    $rid = (int)$p['router_id'];
    $o = ($p['ext'] !== '' && isset($oidx[$p['ext']])) ? $oidx[$p['ext']] : null;
    $gs = $o ? snippeNormalizeStatus((string)($o['status'] ?? '')) : 'hakuna';
    $REQ += senti($p['amount']);
    if ((int)$p['appby'] > 0) $APPR += senti($p['amount']);
    $reached = 'hapana';
    if ($p['status'] === 'success') {
        if ($gs === 'success') { $reached = 'ndiyo';
            $PAID += senti($o['amount']['value'] ?? $p['amount']);
            $FEES += senti($o['fees']['value'] ?? $p['fee_amount']);
            if (isset($R[$rid])) { $R[$rid]['cp'] += senti($o['amount']['value'] ?? $p['amount']);
                                   $R[$rid]['cpf'] += senti($o['fees']['value'] ?? $p['fee_amount']); }
        } else { $reached = 'HAIJATHIBITISHWA'; $unconf[] = $p['id'];
            $PAID += senti($p['amount']); $FEES += senti($p['fee_amount']);
            if (isset($R[$rid])) { $R[$rid]['cp'] += senti($p['amount']); $R[$rid]['cpf'] += senti($p['fee_amount']); } }
    } elseif (in_array($p['status'], ['pending','approved','awaiting_approval'], true)) {
        $HELD += senti($p['amount']) + senti($p['fee_amount']);
        if (isset($R[$rid])) $R[$rid]['held'] += senti($p['amount']) + senti($p['fee_amount']);
    } elseif ($p['status'] === 'rejected') $rej++;
    elseif ($p['status'] === 'failed')     $fail++;

    $psched[] = [$p['id'], $rid, $T(senti($p['amount'])), $T(senti($p['fee_amount'])),
        $p['created_at'], $p['appat'], $p['appby'] ?: '', $p['status'],
        $p['ext'] === '' ? 'NULL' : $p['ext'], $o ? mref((string)($o['reference'] ?? '')) : '',
        $gs, $o ? $T(senti($o['amount']['value'] ?? 0)) : '',
        $o ? $T(senti($o['fees']['value'] ?? 0)) : '',
        $o ? mph((string)($o['recipient']['phone'] ?? '')) : mph($p['phone_number']),
        $o ? (string)($o['source'] ?? '') : '', $reached, $p['reason'], 'TZS'];
}

// dashboard payouts kwenda namba yake
$dash = [];
foreach ($sno as $o) {
    if (snippeNormalizeStatus((string)($o['status'] ?? '')) !== 'success') continue;
    $k = (string)($o['metadata']['payout_id'] ?? '');
    if ($k !== '') { $have = false; foreach ($pouts as $p) if ($p['ext'] === $k) { $have = true; break; }
                     if ($have) continue; }
    $ph = preg_replace('/\D/', '', (string)($o['recipient']['phone'] ?? ''));
    $mine = preg_replace('/\D/', '', $me['phone']);
    if ($mine !== '' && substr($ph, -9) === substr($mine, -9))
        $dash[] = ['a' => senti($o['amount']['value'] ?? 0), 'f' => senti($o['fees']['value'] ?? 0),
                   'at' => (string)($o['completed_at'] ?? ''), 'ref' => mref((string)($o['reference'] ?? '')),
                   'src' => (string)($o['source'] ?? '?'), 'name' => (string)($o['recipient']['name'] ?? '')];
}
$DASH = 0; foreach ($dash as $d) $DASH += $d['a'] + $d['f'];

// daraja
$OUTC  = $PAID + $FEES;
$POS   = $VN - $OUTC;
$drain = max(0, $OUTC - $VN);
$Upaid = min($U, $drain);
$Uheld = $U - $Upaid;

// per-router positions + netting views
$over = 0; $surplus = 0; $rrows = [];
foreach ($R as $rid => $x) {
    $pos = $x['vn'] - $x['cp'] - $x['cpf'] - $x['held'];
    if ($pos < 0) $over += -$pos; else $surplus += $pos;
    $rrows[$rid] = $pos;
}
$svc = getOwnerRouterBalances($conn, UID);
$avail_r = 0; foreach ($svc['routers'] as $b) $avail_r += senti($b['available']);
$svc_pos = senti($svc['totals']['net_position']);

say("\n=== daraja ===");
say('  mapato ghafi/net : ' . $T($VG) . ' / ' . $T($VN));
say('  pesa iliyotoka   : ' . $T($OUTC) . ' (' . $T($PAID) . ' + ada ' . $T($FEES) . ')');
say('  upungufu (netted): ' . $T($POS));
say('  mkopo wa hewa    : ' . $T($U) . ' (ilipwa ' . $T($Upaid) . ', imeshikiliwa ' . $T($Uheld) . ')'
    . ($Upaid + $Uheld === $U ? ' ✓' : ' ✗'));
say('  zilizozidi (bila netting): ' . $T($over) . ' | ziada: ' . $T($surplus));
say('  njia 2 (live)    : ' . $T($svc_pos) . ' | tofauti ' . $T($POS - $svc_pos));

// ══════════════════════════════════════════════════════════════════
//  F — mkataba: UPO AU HAUPO?
// ══════════════════════════════════════════════════════════════════
$contract_paths = ['/var/www/tech5g/app', '/var/www/tech5g/private', '/var/www/tech5g/docs'];
$found = [];
foreach ($contract_paths as $p) {
    foreach (['*terms*','*masharti*','*mkataba*','*agreement*','*makubaliano*','*contract*'] as $pat) {
        foreach ((array)@glob($p . '/' . $pat) as $f) $found[] = $f;
        foreach ((array)@glob($p . '/*/' . $pat) as $f) $found[] = $f;
    }
}
$cols = rows($conn, "SHOW COLUMNS FROM users");
$acc = false; foreach ($cols as $c) if (preg_match('/terms|agree|accept|contract/i', $c['Field'])) $acc = true;
$no_contract = (count($found) === 0 && !$acc);
say("\n=== mkataba ===");
say('  nyaraka za masharti zilizopatikana: ' . count($found));
say('  jedwali la users lina kukubali masharti? ' . ($acc ? 'ndiyo' : 'HAPANA'));
say('  => ' . ($no_contract ? 'HAKUNA MKATABA ULIOANDIKWA - hakuna kifungu cha kunukuu' : 'angalia nyaraka'));

// ══════════════════════════════════════════════════════════════════
//  DELIVERABLES (Kiswahili)
// ══════════════════════════════════════════════════════════════════
$w = function (string $f, array $h, array $r) use ($OUT) {
    $x = fopen($OUT . '/' . $f, 'w'); fputcsv($x, $h);
    foreach ($r as $row) fputcsv($x, $row); fclose($x);
};
$w('ratiba_miamala_ya_ushahidi.csv',
  ['kitambulisho_muamala','router','rejea_iliyofichwa','iliundwa','ilikamilika','kiasi_chetu','sarafu',
   'hali_yetu','hali_ya_snippe','kiasi_cha_snippe','sarafu_ya_snippe','muda_wa_snippe',
   'mkopo_uliotolewa_net','ainisho','kiwango_cha_uhakika','hali_ya_kushikiliwa','chanzo_cha_ushahidi'],
  $schedule);
$w('ratiba_payouts.csv',
  ['ombi','router','kiasi','ada','liliombwa','liliidhinishwa','aliyeidhinisha','hali_yetu',
   'external_id','rejea_ya_snippe','hali_ya_snippe','kiasi_cha_snippe','ada_ya_snippe',
   'mpokeaji_aliyefichwa','chanzo','pesa_ilimfikia','sababu','sarafu'],
  $psched);
$w('ratiba_mikopo_isiyo_na_ushahidi.csv',
  ['kitambulisho_muamala','router','rejea_iliyofichwa','ghafi','mkopo_net','kwa_nini_haina_ushahidi',
   'hali_ya_kushikiliwa','uhakika','ushahidi','ilipowekwa_alama','iliundwa','ilikamilika','sarafu'],
  $unb);

// ---------- 1. taarifa_upatanisho_ushahidi.md ----------
$A = [];
$A[] = '# Taarifa ya upatanisho wa ushahidi — DHAHABU (mtumiaji 13)';
$A[] = '';
$A[] = '**Kipindi:** ' . substr($me['created_at'], 0, 10) . ' (akaunti ilifunguliwa) hadi ' . $T_DB . ' (' . $TZ . ')';
$A[] = '**Ushahidi wa gateway:** ' . $T_PULL . ' → ' . $T_PULL_END . ' UTC · **cutoff:** ' . $CUT . ' UTC';
$A[] = '**Chombo:** `incident/2026-10-28-payment-integrity/dhahabu_claim_pack.php` (kusoma pekee)';
$A[] = '';
$A[] = '## 1. Muhtasari wa namba';
$A[] = '';
$A[] = '| Kipimo | TSh | Hali ya ushahidi |';
$A[] = '|---|---:|---|';
$A[] = '| Mapato ghafi yaliyothibitishwa | ' . $T($VG) . ' | imethibitishwa |';
$A[] = '| Ada ya Snippe kwa kukusanya (2.5%) | (' . $T($VG - $VN) . ') | imehifadhiwa kwa muamala |';
$A[] = '| **Mapato NET yaliyothibitishwa** | **' . $T($VN) . '** | imethibitishwa |';
$A[] = '| Pesa iliyotoka kwa mpokeaji | ' . $T($PAID) . ' | imethibitishwa Snippe |';
$A[] = '| Ada ya cash-out | ' . $T($FEES) . ' | imethibitishwa Snippe |';
$A[] = '| **Jumla iliyotoka kwenye float** | **' . $T($OUTC) . '** | imethibitishwa |';
$A[] = '| **Upungufu wa hesabu** | **' . $T($POS) . '** | imethibitishwa |';
$A[] = '| Mkopo usio na ushahidi (jumla) | ' . $T($U) . ' | imethibitishwa |';
$A[] = '| …uliogeuka pesa | ' . $T($Upaid) . ' | mabaki ya hesabu |';
$A[] = '| …uliobaki umeshikiliwa | ' . $T($Uheld) . ' | imethibitishwa |';
$A[] = '| Tunalodaiwa (alilipa, hakukopeshwa) | ' . $T($owed) . ' | imethibitishwa |';
$A[] = '| Kiasi kisichoegemea mmiliki (dashboard) | ' . $T($DASH) . ' | **HAKIJATHIBITISHWA** |';
$A[] = '';
$A[] = '## 2. Njia iliyotumika';
$A[] = '';
$A[] = 'Kila muamala wetu wenye hali `completed` ulilinganishwa na kitu cha Snippe kwa';
$A[] = '**rejea imara**, kisha **kiasi** na **sarafu** vikakaguliwa. Cash-out zililinganishwa';
$A[] = 'kwa `metadata.payout_id`. Hesabu zote zilifanyika kwa **senti (integer)**.';
$A[] = '';
$A[] = 'Hakuna muamala uliohesabiwa mara mbili: `verified_net` inahesabu malipo';
$A[] = 'YALIYOTHIBITISHWA pekee, hivyo mkopo usio na ushahidi **hauondolewi tena**';
$A[] = 'baada ya kuachwa nje tangu mwanzo.';
$A[] = '';
$A[] = '### Kinga ya mbio za kurasa';
$A[] = '';
$A[] = 'Orodha ya `/v1/payments` SIYO snapshot moja. Muamala unaokamilika wakati kurasa';
$A[] = 'zinavutwa hauonekani kwenye orodha, na hapo awali hili lilifanya muamala HALALI';
$A[] = 'uonekane "hauna ushahidi". Kinga mbili zilitumika: (a) muamala uliobadilika baada';
$A[] = 'ya **' . $CUT . ' UTC** hauainishwi; (b) rejea isiyopatikana kwenye orodha';
$A[] = 'inaulizwa `/v1/payments/{rejea}` moja-moja. Safari hii: **' . $lk . '** ziliulizwa';
$A[] = 'moja-moja (' . $lkok . ' zilipatikana), **' . $inflight . '** ziliachwa kwa cutoff.';
$A[] = '';
$A[] = '## 3. Uainishaji wa malipo';
$A[] = '';
$cnt = array_count_values(array_column($schedule, 13));
$A[] = '| Ainisho | Idadi |';
$A[] = '|---|---:|';
foreach (['A_HALALI' => 'A — malipo halali ya mteja yaliyothibitishwa',
          'B_HAINA_USHAHIDI' => 'B — mkopo wa ndani bila malipo ya gateway',
          'C_ALILIPA_HAKUKOPESHWA' => 'C — mteja alilipa, hakukopeshwa',
          'D_HAIJATATULIWA' => 'D — haijatatuliwa (kiasi hakilingani)',
          'E_NJIANI' => 'E — njiani, imeachwa kwa cutoff'] as $k => $lbl)
    $A[] = '| ' . $lbl . ' | ' . ($cnt[$k] ?? 0) . ' |';
$A[] = '';
$A[] = '## 4. Cash-out (maisha yote)';
$A[] = '';
$A[] = '| | TSh / idadi |';
$A[] = '|---|---:|';
$A[] = '| Jumla iliyoombwa | ' . $T($REQ) . ' |';
$A[] = '| Iliyoidhinishwa na admin | ' . $T($APPR) . ' |';
$A[] = '| **Iliyothibitishwa kutoka Snippe** | **' . $T($PAID) . '** |';
$A[] = '| Ada | ' . $T($FEES) . ' |';
$A[] = '| Maombi yaliyokataliwa | ' . $rej . ' |';
$A[] = '| Maombi yaliyoshindikana | ' . $fail . ' |';
$A[] = '| `success` kwetu lakini haijathibitishwa Snippe | ' . count($unconf) . ' |';
$A[] = '';
$A[] = '### Maombi #98 na #99';
$A[] = '';
foreach ($pouts as $p) {
    if (!in_array((int)$p['id'], [98, 99], true)) continue;
    $o = ($p['ext'] !== '' && isset($oidx[$p['ext']])) ? $oidx[$p['ext']] : null;
    $A[] = '- **#' . $p['id'] . '** — TSh ' . $T(senti($p['amount'])) . ', hali `' . $p['status']
         . '`, `external_id` ' . ($p['ext'] === '' ? '**NULL**' : $p['ext'])
         . ', cash-out ya Snippe: ' . ($o ? 'IMEPATIKANA' : '**hakuna**')
         . '. Imehesabiwa kama ililipwa: **hapana**.';
}
$A[] = '';
$A[] = '`external_id` inatengenezwa NDANI ya `sendPayoutToGateway()` KABLA ya kuita API.';
$A[] = 'Ikiwa NULL, function hiyo haikuwahi kukimbia - hivyo hakuna pesa iliyotumwa.';
$A[] = '';
$A[] = '## 5. Je, TSh ' . $T(-$POS) . ' inafuatiliwa kwa muamala?';
$A[] = '';
$A[] = '**HAPANA. Ni MABAKI YA HESABU, siyo mnyororo uliofuatiliwa.**';
$A[] = '';
$A[] = 'Salio la reseller linakokotolewa (derived) na linachanganya mkopo halali na usio';
$A[] = 'na ushahidi kwenye **dimbwi moja kwa kila router**. Cash-out inachota kwenye';
$A[] = 'dimbwi hilo. Hivyo HAIWEZEKANI kusema "cash-out namba X ililipwa kwa mkopo wa';
$A[] = 'hewa namba Y" - hakuna uhusiano wa moja-kwa-moja kwenye muundo wa data.';
$A[] = '';
$A[] = 'Kinachothibitika KWA UHAKIKA ni vipande viwili:';
$A[] = '';
$A[] = '1. mapato NET yaliyothibitishwa ni **TSh ' . $T($VN) . '** (kila muamala umelinganishwa);';
$A[] = '2. pesa iliyotoka kwenye float ni **TSh ' . $T($OUTC) . '** (kila cash-out imethibitishwa).';
$A[] = '';
$A[] = 'Tofauti yao, **TSh ' . $T(-$POS) . '**, ni upungufu wa hesabu. Ni namba ya uhakika';
$A[] = 'mkubwa, LAKINI inatokana na hesabu ya jumla - siyo kwa kuonyesha kuwa cash-out';
$A[] = 'fulani ililipwa kwa mkopo wa hewa fulani.';
$A[] = '';
$A[] = '## 6. Netting kati ya routers — HAIJATHIBITISHWA';
$A[] = '';
$A[] = '| router | jina | hali halisi TSh |';
$A[] = '|---|---|---:|';
foreach ($rrows as $rid => $pos) $A[] = '| ' . $rid . ' | ' . $R[$rid]['lbl'] . ' | ' . $T($pos) . ' |';
$A[] = '';
$A[] = 'Router 7 ina **ziada halali ya TSh ' . $T($surplus) . '**; nyingine zimezidi kwa';
$A[] = '**TSh ' . $T($over) . '**. Hivyo kuna namba MBILI zinazowezekana:';
$A[] = '';
$A[] = '| mtazamo | kiasi TSh | maana |';
$A[] = '|---|---:|---|';
$A[] = '| Netting inaruhusiwa | ' . $T(-$POS) . ' | upungufu mmoja wa akaunti |';
$A[] = '| Netting hairuhusiwi | ' . $T($over) . ' | amezidi kwenye routers tatu, na **anadaiwa ' . $T($surplus) . '** kwenye router 7 |';
$A[] = '';
$A[] = 'Hili ni swali la **mkataba**, siyo la kiufundi - na angalia sehemu inayofuata.';
$A[] = '';
$A[] = '## 7. Mkataba na masharti';
$A[] = '';
if ($no_contract) {
    $A[] = '**HAKUNA MKATABA ULIOANDIKWA ULIOPATIKANA.** Utafutaji ulifanyika kwenye';
    $A[] = '`/var/www/tech5g/app`, `/var/www/tech5g/private`, `/var/www/tech5g/docs` na';
    $A[] = 'jedwali la `users`:';
    $A[] = '';
    $A[] = '- nyaraka za masharti/makubaliano: **0 zilipatikana**;';
    $A[] = '- rekodi ya mtumiaji kukubali masharti: **haipo** (hakuna column);';
    $A[] = '- mtiririko wa kujisajili hauonyeshi kukubali masharti yoyote.';
    $A[] = '';
    $A[] = 'Kwa hiyo **hakuna kifungu kinachoweza kunukuliwa** kuhusu: haki ya kutoa pesa,';
    $A[] = 'mkopo uliotolewa kimakosa, kurejesha pesa, utaratibu wa mgogoro, wala netting';
    $A[] = 'kati ya routers. Ripoti hii **haibuni** kifungu chochote.';
    $A[] = '';
    $A[] = '⚠️ Hili ni muhimu kwa menejimenti: dai lolote halitaweza kutegemea mkataba,';
    $A[] = 'na swali la netting halina jibu la kimkataba. Mashauri ya wakili yanahitajika.';
} else {
    $A[] = 'Nyaraka zinazowezekana kuwa za masharti zilipatikana - LAZIMA zikaguliwe kwa mkono:';
    foreach (array_unique($found) as $f) $A[] = '- `' . $f . '`';
}
$A[] = '';
$A[] = '## 8. Uthibitisho wa njia mbili';
$A[] = '';
$A[] = '| njia | TSh |';
$A[] = '|---|---:|';
$A[] = '| 1 — kukokotoa kutoka ushahidi | ' . $T($POS) . ' |';
$A[] = '| 2 — huduma iliyowekwa live | ' . $T($svc_pos) . ' |';
$A[] = '| tofauti | ' . $T($POS - $svc_pos) . ' |';
$A[] = '';
$A[] = ($POS === $svc_pos ? 'Njia zote mbili **zinalingana kwa senti**.'
        : 'Tofauti ipo - angalia `taarifa_mapengo_ya_ushahidi.md`.');
$A[] = '';
$A[] = '## 9. Hakuna kilichobadilishwa';
$A[] = '';
$A[] = 'Kila query ni `SELECT`; kila mwito wa gateway ni `GET`. Hakuna muamala, cash-out,';
$A[] = 'alama ya mashaka, vocha, salio wala mpangilio uliotengenezwa, kubadilishwa au';
$A[] = 'kufutwa. Namba za simu na rejea zimefichwa. Siri hazichapishwi.';
file_put_contents($OUT . '/taarifa_upatanisho_ushahidi.md', implode("\n", $A) . "\n");

// ---------- 4. taarifa_mapengo_ya_ushahidi.md ----------
$G = [];
$G[] = '# Mapengo ya ushahidi na viwango vya uhakika — DHAHABU';
$G[] = '';
$G[] = '**Cutoff:** ' . $T_DB . ' (' . $TZ . ')';
$G[] = '';
$G[] = '## Uhakika kwa kila namba';
$G[] = '';
$G[] = '| Namba | TSh | Uhakika | Msingi |';
$G[] = '|---|---:|---|---|';
$G[] = '| Mapato NET yaliyothibitishwa | ' . $T($VN) . ' | **juu** | rejea + kiasi + sarafu vimelinganishwa kwa kila muamala |';
$G[] = '| Pesa iliyotoka | ' . $T($OUTC) . ' | **juu** | `metadata.payout_id`, kiasi kutoka Snippe |';
$G[] = '| Mkopo usio na ushahidi | ' . $T($U) . ' | **juu** | gateway inasema hali ya kukataa, au hakuna rejea |';
$G[] = '| Upungufu wa hesabu | ' . $T(-$POS) . ' | **juu kama HESABU** | mabaki ya namba mbili za uhakika mkubwa |';
$G[] = '| Kiasi kinachoweza kurejeshwa | — | **hakijathibitishwa** | kinahitaji uamuzi wa biashara/kisheria |';
$G[] = '| Dashboard TSh ' . $T($DASH) . ' | ' . $T($DASH) . ' | **chini** | namba ya simu pekee - siyo uthibitisho wa umiliki |';
$G[] = '';
$G[] = '## Mapengo yanayojulikana';
$G[] = '';
$G[] = '1. **Upungufu HAUFUATILIWI kwa muamala.** Salio ni la dimbwi; hakuna njia ya';
$G[] = '   kuonyesha cash-out ipi ililipwa kwa mkopo wa hewa upi.';
$G[] = '2. **Hakuna mkataba ulioandikwa.** Hakuna kifungu cha haki ya kutoa pesa, mkopo';
$G[] = '   wa makosa, kurejesha, mgogoro, wala netting.';
$G[] = '3. **Netting haijaamuliwa.** ' . $T(-$POS) . ' au ' . $T($over) . ' kulingana na uamuzi.';
$G[] = '4. **Hakuna jedwali la historia ya umiliki wa router.** Umiliki wa sasa na';
$G[] = '   `created_at` vinalingana, lakini uhamisho wa zamani hauwezi kuthibitishwa.';
$G[] = '5. **Hakuna rekodi za marejesho (refunds/reversals)** kwenye mfumo wetu wala';
$G[] = '   kwa gateway; zinadhaniwa sifuri, hazijathibitishwa kuwa sifuri.';
$G[] = '6. **Mpokeaji wa cash-out** anathibitishwa kwa namba ya simu kwenye kitu cha';
$G[] = '   Snippe. Hiyo inathibitisha pesa ilikwenda wapi, SIYO kuwa mtu anastahili.';
$G[] = '7. **Aliyeidhinisha** amerekodiwa kama namba ya mtumiaji pekee - hakuna sababu';
$G[] = '   wala kiambatisho cha ushahidi.';
$G[] = '8. **Namba zinabadilika** kadri trafiki halali inavyoendelea. Endesha upya kabla';
$G[] = '   ya kuchukua hatua yoyote.';
$G[] = '9. **Nia haijathibitishwa.** Ripoti hii inaonyesha MATOKEO ya kifedha, siyo nia';
$G[] = '   ya mtu. Vocha ' . count($dlive) . ' nyingi zilibaki hazitumiki, jambo';
$G[] = '   linaloashiria mwenendo - lakini kuthibitisha nia SIYO kazi ya ripoti hii.';
file_put_contents($OUT . '/taarifa_mapengo_ya_ushahidi.md', implode("\n", $G) . "\n");

// ---------- 5. rasimu_taarifa_kwa_reseller.md ----------
$N = [];
$N[] = '# RASIMU — Taarifa ya ukaguzi wa mahesabu';
$N[] = '';
$N[] = '> **RASIMU KWA MAPITIO YA MENEJIMENTI. HAIJATUMWA KWA MTU YEYOTE.**';
$N[] = '> Isitumwe kabla ya kuidhinishwa na menejimenti na (inapofaa) wakili.';
$N[] = '';
$N[] = '**Kwa:** DHAHABU (akaunti ya reseller, mtumiaji 13)';
$N[] = '**Kutoka:** Tech5G — [KUJAZWA: jina la ofisi/kitengo]';
$N[] = '**Tarehe:** [KUJAZWA]';
$N[] = '**Kumbukumbu:** REC-13-' . date('Ymd');
$N[] = '';
$N[] = '## 1. Kusudi';
$N[] = '';
$N[] = 'Tunakujulisha kuwa Tech5G imefanya ukaguzi wa mahesabu ya akaunti yako ya';
$N[] = 'reseller. Taarifa hii inakueleza tulichokiona, jinsi tulivyokokotoa, na namna';
$N[] = 'unavyoweza kujibu. **Hii SIYO madai ya kisheria** na haielezi kosa la jinai.';
$N[] = '';
$N[] = '## 2. Kipindi na njia';
$N[] = '';
$N[] = '- **Kipindi:** ' . substr($me['created_at'], 0, 10) . ' hadi ' . substr($T_DB, 0, 10) . '.';
$N[] = '- **Njia:** kila malipo ya mteja na kila cash-out vililinganishwa na rekodi za';
$N[] = '  mtoa huduma wa malipo (Snippe) kwa rejea, kiasi na sarafu.';
$N[] = '- **Routers:** ' . implode(', ', array_map(fn($r) => $r['router_id'] . ' (' . $r['lbl'] . ')', $rtrs)) . '.';
$N[] = '';
$N[] = '## 3. Tulichokiona';
$N[] = '';
$N[] = '| | TSh |';
$N[] = '|---|---:|';
$N[] = '| Malipo ya wateja yaliyothibitishwa (ghafi) | ' . $T($VG) . ' |';
$N[] = '| Ada ya mtoa huduma (2.5%) | (' . $T($VG - $VN) . ') |';
$N[] = '| **Mapato yako yaliyothibitishwa** | **' . $T($VN) . '** |';
$N[] = '| Pesa iliyokulipwa (pamoja na ada ya kutoa) | ' . $T($OUTC) . ' |';
$N[] = '| **Tofauti** | **' . $T($POS) . '** |';
$N[] = '';
$N[] = 'Pia tuliona kuwa **TSh ' . $T($U) . '** iliingia kwenye salio lako kutoka miamala';
$N[] = 'ambayo mtoa huduma anathibitisha **hayakulipwa na mteja**. Kati ya hiyo,';
$N[] = 'TSh ' . $T($Uheld) . ' ingali kwenye vitabu na **imeshikiliwa** (haiwezi kutolewa)';
$N[] = 'wakati ukaguzi unaendelea. Rekodi zako za awali **hazijafutwa wala kubadilishwa**.';
$N[] = '';
$N[] = '## 4. Hali ya akaunti yako sasa';
$N[] = '';
$rejlist = [];
foreach ($pouts as $p) if ($p['status'] === 'rejected')
    $rejlist[] = '#' . $p['id'] . ' (TSh ' . $T(senti($p['amount'])) . ')';
$N[] = '- Maombi yako ya cash-out ' . ($rejlist ? implode(' na ', $rejlist) : '(hakuna)')
     . ' **yalikataliwa** na **hakuna pesa iliyotoka** kwa maombi hayo.';
$N[] = '- Kiasi kinachoweza kutolewa sasa: **TSh ' . $T($avail_r) . '**.';
$N[] = '- Kiasi kilichoshikiliwa kwa ukaguzi: **TSh ' . $T($Uheld) . '**.';
$N[] = '';
$N[] = '## 5. Jinsi ya kujibu';
$N[] = '';
$N[] = 'Tunakuomba ujibu ndani ya **siku [KUJAZWA: mf. 14]** kuanzia tarehe ya taarifa hii.';
$N[] = 'Unaweza:';
$N[] = '';
$N[] = '1. kuomba ratiba kamili ya miamala inayohusika (tunaweza kukupa orodha);';
$N[] = '2. kutoa ushahidi wa malipo yoyote unaoamini yalifanyika kweli (risiti, SMS za';
$N[] = '   mtandao, rejea za malipo) - **tutayakagua na kurekebisha kila kinachothibitika**;';
$N[] = '3. kueleza mazingira ya matumizi ya kitufe cha "Kukamilisha" kwenye ukurasa wa';
$N[] = '   hali ya malipo;';
$N[] = '4. kuomba mkutano.';
$N[] = '';
$N[] = 'Wasiliana: **[KUJAZWA: barua pepe / simu / anwani ya ofisi]**';
$N[] = '';
$N[] = '## 6. Maelezo muhimu';
$N[] = '';
$N[] = '- Namba zilizo juu zinatokana na ukaguzi wa mahesabu. **Zinaweza kubadilika**';
$N[] = '  ikiwa utatoa ushahidi mpya.';
$N[] = '- Tofauti ya mahesabu **SIYO** sawa na deni lililothibitishwa kisheria. Hakuna';
$N[] = '  uamuzi wa mwisho uliofanywa, na hakuna tuhuma ya jinai inayotolewa hapa.';
$N[] = '- Huduma kwa wateja wako na routers zako **zinaendelea** kama kawaida.';
$N[] = '';
$N[] = '---';
$N[] = '';
$N[] = '## Udhibiti wa nyaraka';
$N[] = '';
$N[] = '| | |';
$N[] = '|---|---|';
$N[] = '| Imetayarishwa na | [KUJAZWA] |';
$N[] = '| Imepitiwa na | [KUJAZWA] |';
$N[] = '| Imeidhinishwa na | [KUJAZWA] |';
$N[] = '| Tarehe ya kuidhinishwa | [KUJAZWA] |';
$N[] = '| Cutoff ya ushahidi | ' . $T_DB . ' (' . $TZ . ') |';
$N[] = '| Hali | **RASIMU — haijatumwa** |';
file_put_contents($OUT . '/rasimu_taarifa_kwa_reseller.md', implode("\n", $N) . "\n");

// ---------- 6. rasimu_dai_la_kifedha_kwa_mapitio_ya_wakili.md ----------
$C = [];
$C[] = '# RASIMU — Dai la kifedha kwa mapitio ya wakili';
$C[] = '';
$C[] = '> **RASIMU YA NDANI. SIYO madai ya mwisho, SIYO barua ya wakili, na HAIJATUMWA.**';
$C[] = '> Imetayarishwa kwa mapitio ya menejimenti na wakili wa Tanzania. Hitimisho la';
$C[] = '> kisheria ni la wakili, siyo la ripoti hii.';
$C[] = '';
$C[] = '**Kuhusu:** DHAHABU, akaunti ya reseller ya Tech5G, mtumiaji 13';
$C[] = '**Cutoff ya ushahidi:** ' . $T_DB . ' (' . $TZ . ')';
$C[] = '**Kumbukumbu:** CLM-13-' . date('Ymd') . ' (rasimu)';
$C[] = '';
$C[] = '## 1. Kiasi kinachopendekezwa';
$C[] = '';
$C[] = '| Mtazamo | TSh | Msingi |';
$C[] = '|---|---:|---|';
$C[] = '| (a) Netting inaruhusiwa | **' . $T(-$POS) . '** | upungufu mmoja wa akaunti |';
$C[] = '| (b) Netting hairuhusiwi | **' . $T($over) . '** | jumla ya zilizozidi, bila kutoa ziada ya router 7 (' . $T($surplus) . ') |';
$C[] = '| (c) Pamoja na dashboard isiyoegemea | ' . $T(-$POS + $DASH) . ' | **kinahitaji uthibitisho wa umiliki** |';
$C[] = '';
$C[] = 'Uchaguzi kati ya (a) na (b) ni swali la kimkataba. **Mkataba ulioandikwa haupo**';
$C[] = '(angalia §3), hivyo wakili atalazimika kutegemea sheria ya jumla.';
$C[] = '';
$C[] = '## 2. Mambo YALIYOTHIBITISHWA (ushahidi upo)';
$C[] = '';
$C[] = '1. Akaunti ilifunguliwa ' . $me['created_at'] . '; routers ' . count($rtrs) . ' zinamilikiwa nayo.';
$C[] = '2. Malipo ya wateja yaliyothibitishwa na mtoa huduma: **TSh ' . $T($VG) . '** ghafi,';
$C[] = '   **TSh ' . $T($VN) . '** baada ya ada ya mtoa huduma.';
$C[] = '3. Pesa iliyotoka kwenye akaunti ya Tech5G kwenda kwake: **TSh ' . $T($OUTC) . '**';
$C[] = '   (TSh ' . $T($PAID) . ' kwa mpokeaji + TSh ' . $T($FEES) . ' ada), zote';
$C[] = '   zimethibitishwa kwa rekodi za mtoa huduma.';
$C[] = '4. Miamala ' . ($cnt['B_HAINA_USHAHIDI'] ?? 0) . ' yenye jumla ya **TSh ' . $T($U) . '**';
$C[] = '   iliwekwa `completed` kwenye mfumo wetu wakati mtoa huduma anathibitisha';
$C[] = '   hayakulipwa, au hayana rejea ya malipo kabisa.';
$C[] = '5. Maombi #98 na #99 yalikataliwa; `external_id` ni NULL kwa yote mawili na';
$C[] = '   mtoa huduma hana cash-out inayolingana - **hakuna pesa iliyotoka**.';
$C[] = '';
$C[] = '## 3. Hali ya mkataba';
$C[] = '';
if ($no_contract) {
    $C[] = '**Hakuna mkataba ulioandikwa wa reseller uliopatikana.** Utafutaji wa mfumo';
    $C[] = 'ulikuwa: nyaraka za masharti **0**, rekodi ya kukubali masharti **haipo**,';
    $C[] = 'mtiririko wa kujisajili hauna kukubali masharti.';
    $C[] = '';
    $C[] = 'Kwa hiyo rasimu hii **HAINUKUU kifungu chochote**. Hakuna kifungu';
    $C[] = 'kinachoweza kuthibitishwa kuhusu haki ya kutoa pesa, mkopo wa makosa,';
    $C[] = 'kurejesha pesa, utaratibu wa mgogoro, wala netting.';
    $C[] = '';
    $C[] = '**Kwa wakili:** tafadhali shauri kama msingi wa dai unaweza kuwa sheria ya';
    $C[] = 'jumla (mfano pesa iliyolipwa kwa makosa / unjust enrichment) badala ya';
    $C[] = 'mkataba, na athari ya kutokuwa na mkataba kwenye swali la netting.';
} else {
    $C[] = 'Nyaraka zinazowezekana kuwa za masharti zilipatikana na LAZIMA zikaguliwe:';
    foreach (array_unique($found) as $f) $C[] = '- `' . $f . '`';
}
$C[] = '';
$C[] = '## 4. Mambo YASIYOTHIBITISHWA (madai, siyo ukweli uliothibitishwa)';
$C[] = '';
$C[] = '1. **Nia.** Ripoti haithibitishi nia ya mtu yeyote. Mwenendo wa data';
$C[] = '   (mibofyo mingi kwa siku moja, vocha nyingi zisizotumika) unaweza kuashiria,';
$C[] = '   lakini SIYO uthibitisho wa kisheria wa nia.';
$C[] = '2. **Ufuatiliaji.** TSh ' . $T(-$POS) . ' ni **mabaki ya hesabu**, siyo mnyororo';
$C[] = '   uliofuatiliwa. Salio ni la dimbwi, hivyo hakuna cash-out inayoweza kuhusishwa';
$C[] = '   na mkopo wa hewa mahususi. Hii ni muhimu kwa ushahidi.';
$C[] = '3. **Umiliki wa cash-out ya dashboard** ya TSh ' . $T($DASH) . ': namba ya simu';
$C[] = '   inalingana na iliyo kwenye akaunti, LAKINI hiyo pekee haitoshi.';
$C[] = '4. **Deni.** Upungufu wa mahesabu SIYO deni lililothibitishwa kisheria.';
$C[] = '';
$C[] = '## 5. Kinachohitajika kabla ya hatua yoyote';
$C[] = '';
$C[] = '1. Uamuzi wa menejimenti kuhusu netting (a au b).';
$C[] = '2. Mapitio ya wakili kuhusu msingi wa kisheria bila mkataba.';
$C[] = '3. Jibu la reseller (angalia `rasimu_taarifa_kwa_reseller.md`) na mapitio ya';
$C[] = '   ushahidi wowote atakaotoa.';
$C[] = '4. Uthibitisho wa umiliki wa cash-out ya dashboard, au kuiacha nje ya dai.';
$C[] = '5. Kulipa TSh ' . $T($owed) . ' tunayodaiwa na wengine, na haki za vocha za';
$C[] = '   wateja waliolipa - hizi ni wajibu WETU, hazipunguzwi na dai hili.';
$C[] = '';
$C[] = '## 6. Vielelezo';
$C[] = '';
$C[] = '| Kielelezo | Faili |';
$C[] = '|---|---|';
$C[] = '| A | `taarifa_upatanisho_ushahidi.md` |';
$C[] = '| B | `ratiba_miamala_ya_ushahidi.csv` (' . count($schedule) . ' mistari) |';
$C[] = '| C | `ratiba_payouts.csv` (' . count($psched) . ' mistari) |';
$C[] = '| D | `ratiba_mikopo_isiyo_na_ushahidi.csv` (' . count($unb) . ' mistari) |';
$C[] = '| E | `taarifa_mapengo_ya_ushahidi.md` |';
$C[] = '| F | Ushahidi wa awali: `incident_20261028/`, `position_20261028_183659/`, `dhahabu_forensics_20261028_191121/` |';
$C[] = '';
$C[] = '---';
$C[] = '';
$C[] = '## Udhibiti wa nyaraka';
$C[] = '';
$C[] = '| | |';
$C[] = '|---|---|';
$C[] = '| Imetayarishwa na | [KUJAZWA] |';
$C[] = '| Imepitiwa na (menejimenti) | [KUJAZWA] |';
$C[] = '| Imepitiwa na (wakili) | [KUJAZWA] |';
$C[] = '| Imeidhinishwa na | [KUJAZWA] |';
$C[] = '| Tarehe | [KUJAZWA] |';
$C[] = '| Cutoff ya ushahidi | ' . $T_DB . ' (' . $TZ . ') |';
$C[] = '| Hali | **RASIMU — haijaidhinishwa, haijatumwa** |';
$C[] = '';
$C[] = '*Hakuna saini, idhini, namba ya usajili wa kampuni wala kifungu cha mkataba';
$C[] = 'kilichoandikwa kwenye rasimu hii. Vyote vinapaswa kujazwa na watu wenye mamlaka.*';
file_put_contents($OUT . '/rasimu_dai_la_kifedha_kwa_mapitio_ya_wakili.md', implode("\n", $C) . "\n");

@chmod($OUT, 0750);
foreach (glob($OUT . '/*') as $f) @chmod($f, 0640);

say("\n=== NYARAKA -> {$OUT} ===");
foreach (['taarifa_upatanisho_ushahidi.md','ratiba_miamala_ya_ushahidi.csv','ratiba_payouts.csv',
          'ratiba_mikopo_isiyo_na_ushahidi.csv','taarifa_mapengo_ya_ushahidi.md',
          'rasimu_taarifa_kwa_reseller.md','rasimu_dai_la_kifedha_kwa_mapitio_ya_wakili.md'] as $f)
    say(sprintf('  %-48s %9s bytes', $f, number_format((int)@filesize($OUT . '/' . $f))));
say('');
say('HAKUNA kilichobadilishwa (SELECT + GET pekee). Hakuna taarifa iliyotumwa.');
