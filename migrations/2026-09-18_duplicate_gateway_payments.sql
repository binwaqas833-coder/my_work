-- ============================================================
-- 2026-09-18_duplicate_gateway_payments.sql
--
-- TATIZO LILILOSABABISHA MIGRATION HII (2026-09-18):
-- Reseller alikuwa analipwa MARA MBILI kwa malipo MAMOJA ya mteja.
--
-- JINSI LILIVYOTOKEA:
--   1. Mteja anabonyeza "Lipa". lipia.php inatengeneza rekodi MPYA
--      (transaction_id mpya) kisha inaomba Snippe waanzishe STK push.
--   2. Push inachelewa kuonekana kwenye simu, mteja anarudi nyuma na
--      kubonyeza tena. lipia.php inatengeneza rekodi YA PILI.
--   3. Snippe HAWAANZISHI malipo mapya: ombi la pili lina namba ile
--      ile ya simu na kiasi kile kile ndani ya sekunde ~90, hivyo
--      wanarudisha 'reference' ILE ILE ya malipo ya kwanza.
--      (Idempotency-Key yetu ni ya kipekee kwa kila jaribio, hivyo
--      HAIZUII hili - wao wana dedupe yao ya ndani.)
--   4. Sasa rekodi ZETU MBILI zinaelekeza kwenye MALIPO MAMOJA.
--   5. Mteja anaingiza PIN. Pesa YA MARA MOJA inatoka.
--   6. Webhook inakamilisha rekodi ya kwanza (metadata.transaction_id).
--      check_payment_status.php inauliza Snippe kwa rekodi ya pili -
--      reference ni ile ile, jibu ni 'success' - inakamilisha nayo.
--   7. Vocha MBILI, na net_amount MBILI kwenye salio la reseller.
--
-- Kwa kila tukio: mteja alilipa TSh 1,000, reseller aliongezewa
-- TSh 1,950 badala ya TSh 975. Vocha ya pili haikuwahi kutumiwa na
-- mtu yeyote (mteja aliona kodi MOJA tu kwenye skrini yake).
--
-- UTHIBITISHO kabla ya migration hii: rejea 11 za Snippe zilikuwa na
-- miamala 2 'completed' kila moja. Katika KILA moja, vocha moja ilikuwa
-- 'used'/'expired' (mteja yupo mtandaoni) na nyingine 'unused' bila
-- expiry_date kabisa - yaani hakuna aliyewahi kuitumia.
--
-- KIINI CHA TATIZO: hakukuwa na kanuni popote inayosema
-- "MALIPO MAMOJA YA GATEWAY = VOCHA MOJA = MKOPO MMOJA".
-- gateway_reference ilikuwa na KEY ya kawaida tu, siyo UNIQUE.
--
-- SULUHISHO (tabaka tatu):
--   1. gateway_payment_claims - jedwali la ku-claim malipo ya gateway
--      kabla ya kutengeneza vocha. PRIMARY KEY inafanya mchakato wa
--      KWANZA pekee ushinde; wa pili anapata duplicate-key na anajua
--      yeye ni nakala. Hii ndiyo inayozuia mbio (race) za sekunde.
--   2. hali mpya 'duplicate' - rekodi inayoelekeza kwenye malipo
--      ambayo tayari yamekwisha tolewa vocha. net_amount = 0, hivyo
--      HAIINGII kwenye salio la reseller (balance_helper.php
--      inahesabu status='completed' pekee).
--   3. UNIQUE index juu ya column inayozalishwa (generated column)
--      completed_gateway_ref - hata SQL ya mkono haiwezi kukamilisha
--      miamala miwili juu ya reference moja.
--
-- Kuitumia kwenye VPS:
--   set -a; . /var/www/tech5g/private/secrets.env; set +a
--   mysql -h"$DB_HOST" -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" \
--         < migrations/2026-09-18_duplicate_gateway_payments.sql
-- ============================================================

-- ── 1. HALI MPYA: 'duplicate' ──────────────────────────────
-- LAZIMA ifanyike KABLA ya generated column hapa chini: mara column
-- hiyo itakapotegemea `status`, MySQL haitakubali tena kuibadilisha.
ALTER TABLE payment_transactions
  MODIFY status enum('pending','paid_pending_voucher','completed','failed','duplicate')
         COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending';


-- ── 2. JEDWALI LA KU-CLAIM MALIPO YA GATEWAY ───────────────
-- Mstari mmoja kwa kila malipo HALISI ya Snippe. Unaandikwa na
-- payment_helper.php KABLA vocha haijatengenezwa. PRIMARY KEY ndiyo
-- mlinzi: INSERT ya pili juu ya reference ile ile inashindikana, na
-- hapo tunajua muamala huu ni nakala ya mwenzake.
CREATE TABLE IF NOT EXISTS gateway_payment_claims (
  gateway_reference varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  transaction_id    varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  claimed_at        datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (gateway_reference),
  KEY idx_claim_txn (transaction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ── 3. KUMBUKUMBU YA UREKEBISHAJI (audit) ──────────────────
-- Hili ni badiliko la PESA, hivyo linaacha alama ya kudumu: nani
-- alibaki, nani alihesabiwa nakala, na kiasi gani kilirudishwa.
-- Usilifute - ndiyo ushahidi wa kwa nini salio lilipungua.
CREATE TABLE IF NOT EXISTS payment_duplicate_audit (
  transaction_id    varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  gateway_reference varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  role              enum('keep','duplicate') NOT NULL,
  user_id           int NOT NULL,
  router_id         int DEFAULT NULL,
  amount            decimal(10,2) NOT NULL,
  net_reversed      decimal(10,2) NOT NULL DEFAULT '0.00',
  voucher_code      varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  voucher_status    varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  noted_at          datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (transaction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ── 4. TAMBUA NANI ABAKI NA NANI NI NAKALA ─────────────────
-- Mshindi (keep) ni yule ambaye vocha yake ILITUMIKA KWELI
-- ('used'/'expired'): huyo ndiye mteja aliyeunganishwa. Kama zote
-- hazikutumika, tunabakisha ya KWANZA kwa muda.
--
-- SIYO "ya kwanza daima": kwenye rejea SN17897364204089928 vocha
-- iliyotumika ni ya muamala wa PILI (mteja aliunganishwa na jaribio
-- lake la pili). Kufuata muda pekee kungemnyima reseller pesa
-- aliyoichuma halali na kuacha vocha hai ikihesabiwa kama nakala.
INSERT IGNORE INTO payment_duplicate_audit
      (transaction_id, gateway_reference, role, user_id, router_id, amount,
       net_reversed, voucher_code, voucher_status)
SELECT x.transaction_id, x.gateway_reference,
       IF(x.rn = 1, 'keep', 'duplicate'),
       x.user_id, x.router_id, x.amount,
       IF(x.rn = 1, 0.00, x.net_amount),
       x.voucher_code, x.voucher_status
  FROM (
        SELECT p.transaction_id, p.gateway_reference, p.user_id, p.router_id,
               p.amount, p.net_amount, v.voucher_code, v.status AS voucher_status,
               ROW_NUMBER() OVER (
                   PARTITION BY p.gateway_reference
                   ORDER BY (v.status IS NOT NULL AND v.status <> 'unused') DESC,
                            p.created_at ASC,
                            p.id ASC
               ) AS rn
          FROM payment_transactions p
          LEFT JOIN vouchers v ON v.transaction_id = p.transaction_id
         WHERE p.status = 'completed'
           AND p.gateway_reference IS NOT NULL
           AND p.gateway_reference <> ''
           AND p.gateway_reference IN (
                 SELECT gateway_reference
                   FROM (SELECT gateway_reference
                           FROM payment_transactions
                          WHERE status = 'completed'
                            AND gateway_reference IS NOT NULL
                            AND gateway_reference <> ''
                          GROUP BY gateway_reference
                         HAVING COUNT(*) > 1) d
               )
       ) x;


-- ── 5. RUDISHA PESA ILIYOONGEZWA KIMAKOSA ──────────────────
-- status='duplicate' + net_amount=0 kunaondoa mkopo kwenye salio
-- (balance_helper.php inajumlisha status='completed' pekee).
-- amount HAIGUSWI: ni ushahidi wa kiasi kilichoombwa kwenye jaribio.
UPDATE payment_transactions p
  JOIN payment_duplicate_audit d ON d.transaction_id = p.transaction_id
   SET p.status      = 'duplicate',
       p.fee_amount  = 0.00,
       p.net_amount  = 0.00,
       p.fail_reason = CONCAT('Nakala ya malipo yale yale ya Snippe (', p.gateway_reference,
                              ') - vocha ilitolewa kwenye muamala mwingine.'),
       p.updated_at  = NOW()
 WHERE d.role = 'duplicate'
   AND p.status = 'completed';


-- ── 6. ZIMA VOCHA ZA NAKALA ────────────────────────────────
-- Hizi ni vocha ambazo hakuna mteja anazo: mteja aliona kodi MOJA
-- kwenye skrini yake. Lakini ZIPO hai kwenye MikroTik ya reseller,
-- hivyo ni akaunti ya bure inayoning'inia.
--
-- Tunaziweka 'used' na expiry_date iliyopita ILI cron iliyopo tayari
-- (expire_vouchers.php) iziondoe kwenye router yenyewe kisha iziweke
-- 'expired'. Cron hiyo inachukua status='used' PEKEE - ndiyo maana
-- hatuziwekei 'expired' moja kwa moja hapa: zingebaki hai kwenye
-- router milele bila mtu kuzigusa.
UPDATE vouchers v
  JOIN payment_duplicate_audit d ON d.transaction_id = v.transaction_id
   SET v.status      = 'used',
       v.expiry_date = DATE_SUB(NOW(), INTERVAL 1 MINUTE)
 WHERE d.role = 'duplicate'
   AND v.status = 'unused';


-- ── 7. ANDIKA CLAIM ZA MIAMALA ILIYOBAKI ───────────────────
-- Miamala YOTE iliyokamilika inapata claim yake, siyo ile ya nakala
-- pekee: vinginevyo webhook ya zamani ikirudiwa kesho, rekodi ya
-- 'completed' isiyo na claim ingeweza kudaiwa upya.
INSERT IGNORE INTO gateway_payment_claims (gateway_reference, transaction_id, claimed_at)
SELECT p.gateway_reference, p.transaction_id, COALESCE(p.updated_at, p.created_at)
  FROM payment_transactions p
 WHERE p.status = 'completed'
   AND p.gateway_reference IS NOT NULL
   AND p.gateway_reference <> '';


-- ── 8. KINGA YA MWISHO: HAIWEZEKANI KISTRUCTURE ────────────
-- Generated column inashika gateway_reference kwa rekodi 'completed'
-- PEKEE (nyingine ni NULL, na NULL hazigongani kwenye UNIQUE index).
-- Matokeo: hakuna njia yoyote - code, cron, wala SQL ya mkono -
-- inayoweza kukamilisha miamala miwili juu ya malipo mamoja.
--
-- Miamala ya MOCK (bila gateway_reference) haiguswi.
ALTER TABLE payment_transactions
  ADD COLUMN completed_gateway_ref varchar(64)
      COLLATE utf8mb4_unicode_ci
      GENERATED ALWAYS AS (IF(status = 'completed', gateway_reference, NULL)) STORED,
  ADD UNIQUE KEY uq_completed_gateway_ref (completed_gateway_ref);
