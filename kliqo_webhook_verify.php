<?php
/**
 * kliqo_webhook_verify.php
 * ------------------------------------------------------------------
 * Kuthibitisha saini ya webhook ya Kliqo.
 *
 * ══════════════════════════════════════════════════════════════════
 *  TATIZO: SIRI TUNAYO, MUUNDO HATUJUI
 * ══════════════════════════════════════════════════════════════════
 *
 * Docs ya Kliqo inaagiza "Verify the signature before acting" lakini
 * HAITAJI jina la header wala algorithm popote (nilitafuta bundle
 * yote yao: hakuna hmac, signing, whsec, sha256=, X-Kliqo-Signature).
 *
 * Siri yetu inaanza na `whsec_`, ambayo ni utamaduni wa Standard
 * Webhooks/Svix - lakini KUDHANI ni kosa: Stripe pia inatumia muundo
 * unaofanana na HAILINGANI kwa maelezo (payload ya Stripe ni
 * "{t}.{body}", ya Svix ni "{id}.{ts}.{body}", Stripe ni hex, Svix ni
 * base64, na Svix inasimbua siri kutoka base64 kwanza).
 *
 * ── SULUHISHO: KUJARIBU MIUNDO MINGI *SI* KUDHOOFISHA USALAMA ──
 *
 * Hili ni jambo la msingi na ni muhimu lielezwe, kwa sababu linaonekana
 * kama udhaifu na SILO:
 *
 *   Kila muundo tunaojaribu ni HMAC HALISI kwa SIRI YETU. Mtu
 *   asiyekuwa na siri HAWEZI kutoa saini sahihi kwa muundo WOWOTE.
 *   Hivyo kujaribu miundo 18 ni sawa kiusalama na kujaribu mmoja:
 *   kufanikiwa kwa lolote ni uthibitisho wa kumiliki siri.
 *
 * Kinachokuwa udhaifu ni kitu KINGINE kabisa: kukubali ombi
 * ambalo hatuwezi kuthibitisha. Hilo HATUFANYI - bila saini
 * inayolingana, jibu ni "si sahihi", bila kujali.
 *
 * Faida: tukio HALISI la kwanza linatuambia muundo WENYEWE (tunaandika
 * `scheme` iliyolingana), hivyo tunaweza kuubana baadaye bila kuwa
 * tumeishi kwa kubahatisha hata siku moja.
 *
 * ── TUNAJARIBU NINI ──
 *
 *   payload : body | {ts}.{body} | {id}.{ts}.{body}
 *   ufunguo : siri kamili | bila 'whsec_' | base64_decode | hex2bin
 *   usimbaji: hex | base64
 *
 * 3 x 4 x 2 = 24. Kila moja ni hash_hmac moja - gharama si kitu.
 *
 * `hex2bin` iliongezwa baada ya kuona siri HALISI: sehemu ya baada ya
 * 'whsec_' ni herufi 48 za HEX. Lango linaloandika siri kwa hex huwa
 * linamaanisha BYTES, hivyo hex2bin ni muundo unaowezekana ZAIDI
 * kuliko base64 kwa siri ya namna hii.
 *
 * Tunalinganisha kwa hash_equals() (siyo ===) ili tusitoe taarifa
 * kwa muda wa kulinganisha.
 * ------------------------------------------------------------------
 */

/** Herufi za mwanzo za siri za webhook, zinazoondolewa kabla ya kutumia. */
if (!defined('KLIQO_WHSEC_PREFIX')) define('KLIQO_WHSEC_PREFIX', 'whsec_');

/**
 * Chambua header zote ili kupata vitu vinavyoonekana kama saini.
 *
 * Hatujui jina, hivyo tunachukua:
 *   - header yoyote yenye 'SIGN' kwenye jina
 *   - thamani yoyote yenye muundo wa saini (v1,xxx / v1=xxx / hex 64 /
 *     base64 ya urefu wa sha256)
 *
 * Kila header inaweza kuwa na saini NYINGI (Svix inatenganisha kwa
 * nafasi wakati siri inazungushwa), hivyo tunagawanya.
 */
function kliqoSainiZinazowezekana(array $server): array
{
    $tokens = [];

    foreach ($server as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) !== 0 || !is_string($v) || $v === '') {
            continue;
        }
        // Authorization si saini ya webhook; ni siri ya aina nyingine.
        if (in_array($k, ['HTTP_AUTHORIZATION', 'HTTP_COOKIE', 'HTTP_PROXY_AUTHORIZATION'], true)) {
            continue;
        }

        $ni_jina_la_saini = (stripos($k, 'SIGN') !== false);

        foreach (preg_split('/[\s,]+/', trim($v)) as $sehemu) {
            if ($sehemu === '') {
                continue;
            }

            // 'v1=xxx' (Stripe) au 'v1,xxx' (Svix, baada ya kugawanya)
            // au 't=123' (timestamp ya Stripe - siyo saini)
            $thamani = $sehemu;
            if (preg_match('/^(v\d+|s\d*|sha\d+)[=:](.+)$/i', $sehemu, $m)) {
                $thamani = $m[2];
            } elseif (preg_match('/^(t|ts|timestamp)=/i', $sehemu)) {
                continue; // ni muda, siyo saini
            }

            $ni_muundo_wa_saini =
                   preg_match('/^[a-f0-9]{64}$/i', $thamani)          // sha256 hex
                || preg_match('/^[a-f0-9]{40}$/i', $thamani)          // sha1 hex
                || preg_match('/^[A-Za-z0-9+\/]{43}=$/', $thamani)    // sha256 base64
                || preg_match('/^[A-Za-z0-9_\-]{43}=?$/', $thamani);  // base64url

            if ($ni_jina_la_saini || $ni_muundo_wa_saini) {
                $tokens[] = ['header' => $k, 'thamani' => $thamani];
            }
        }
    }

    return $tokens;
}

/**
 * Tafuta timestamp na id kwenye header, bila kujua majina yao.
 *
 * Svix: webhook-id / webhook-timestamp (au svix-*)
 * Stripe: zimo NDANI ya header ya saini kama 't=...'
 */
function kliqoWebhookMuda(array $server, string $raw): array
{
    $ts = null; $id = null;

    foreach ($server as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) !== 0 || !is_string($v)) {
            continue;
        }

        if ($ts === null && preg_match('/(TIMESTAMP|_TS$|_TIME$)/', $k) && trim($v) !== '') {
            $ts = trim($v);
        }
        if ($id === null && preg_match('/(WEBHOOK_ID|SVIX_ID|EVENT_ID|_MSG_ID|MESSAGE_ID)/', $k)) {
            $id = trim($v);
        }

        // Stripe huweka 't=' ndani ya header ya saini.
        if ($ts === null && stripos($k, 'SIGN') !== false
            && preg_match('/(?:^|[,\s])t=(\d+)/', $v, $m)) {
            $ts = $m[1];
        }
    }

    // Tukio lenyewe linaweza kuwa na id; Svix inatumia ILE ILE.
    if ($id === null) {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            $id = (string) ($j['id'] ?? $j['event_id'] ?? '');
            if ($id === '') { $id = null; }
        }
    }

    return ['ts' => $ts, 'id' => $id];
}

/** Miundo ya ufunguo kutoka siri moja. */
function kliqoFunguoZaSiri(string $siri): array
{
    $funguo = ['kamili' => $siri];

    if (strncmp($siri, KLIQO_WHSEC_PREFIX, strlen(KLIQO_WHSEC_PREFIX)) === 0) {
        $bila = substr($siri, strlen(KLIQO_WHSEC_PREFIX));
        $funguo['bila_prefix'] = $bila;

        // Svix: sehemu ya baada ya prefix ni base64 ya BYTES za ufunguo.
        $raw = base64_decode($bila, true);
        if ($raw !== false && $raw !== '') {
            $funguo['base64'] = $raw;
        }

        // Siri yetu halisi ni HEX (herufi 48 za 0-9a-f), siyo base64.
        // Lango linaloandika siri kwa hex huwa linamaanisha BYTES, na
        // likizihesabu kama bytes ufunguo ni hex_decode - siyo string
        // ya hex. Hii ni muundo wa NNE wa ufunguo, na kwa siri ya hex
        // ndiyo inayowezekana zaidi kuliko base64.
        if (preg_match('/^(?:[0-9a-f]{2})+$/i', $bila)) {
            $hexraw = @hex2bin($bila);
            if ($hexraw !== false && $hexraw !== '') {
                $funguo['hex_decode'] = $hexraw;
            }
        }
    }

    return $funguo;
}

/**
 * Thibitisha. Inarudisha muundo uliolingana, au null.
 *
 * @return array{ok:bool, scheme:?string, header:?string, sababu:string,
 *               ts:?int, saini_zilizoonekana:int}
 */
function kliqoWebhookVerify(string $raw, array $server, string $siri,
                            int $max_age = 300, ?string $pin = null): array
{
    $jibu = ['ok' => false, 'scheme' => null, 'sababu' => '',
             'ts' => null, 'saini_zilizoonekana' => 0, 'header' => null];

    if ($siri === '') {
        $jibu['sababu'] = 'hakuna_siri';
        return $jibu;
    }

    $tokens = kliqoSainiZinazowezekana($server);
    $jibu['saini_zilizoonekana'] = count($tokens);
    if (!$tokens) {
        $jibu['sababu'] = 'hakuna_saini_kwenye_header';
        return $jibu;
    }

    $muda = kliqoWebhookMuda($server, $raw);
    $ts   = $muda['ts'];
    $id   = $muda['id'];

    $payloads = ['body' => $raw];
    if ($ts !== null) {
        $payloads['ts.body'] = $ts . '.' . $raw;
        if ($id !== null) {
            $payloads['id.ts.body'] = $id . '.' . $ts . '.' . $raw;
        }
    }

    $funguo = kliqoFunguoZaSiri($siri);

    foreach ($payloads as $pjina => $pdata) {
        foreach ($funguo as $fjina => $fdata) {
            $hex = hash_hmac('sha256', $pdata, $fdata);
            $b64 = base64_encode(hash_hmac('sha256', $pdata, $fdata, true));

            foreach (['hex' => $hex, 'base64' => $b64] as $ejina => $hesabu) {
                $scheme = $pjina . '|' . $fjina . '|' . $ejina;

                // Muundo umebanwa: tunakagua HUO pekee.
                if ($pin !== null && $pin !== '' && $pin !== $scheme) {
                    continue;
                }

                foreach ($tokens as $t) {
                    if (hash_equals($hesabu, $t['thamani'])) {
                        // ── Saini ni sahihi. SASA tu tunaangalia muda ──
                        // Mpangilio ni muhimu: kuangalia muda kwanza
                        // kungeruhusu mtu asiye na siri kujua kwamba
                        // muda wake ulikataliwa, hivyo kutupima.
                        $jibu['ok']     = true;
                        $jibu['scheme'] = $scheme;
                        $jibu['header'] = $t['header'];
                        $jibu['sababu'] = 'imethibitishwa';

                        if ($ts !== null) {
                            $tsn = is_numeric($ts) ? (int) $ts : (int) strtotime($ts);
                            $jibu['ts'] = $tsn ?: null;
                            if ($tsn > 0 && abs(time() - $tsn) > $max_age) {
                                $jibu['ok']     = false;
                                $jibu['sababu'] = 'ni_la_zamani';
                            }
                        }
                        return $jibu;
                    }
                }
            }
        }
    }

    $jibu['sababu'] = 'hakuna_muundo_uliolingana';
    return $jibu;
}
