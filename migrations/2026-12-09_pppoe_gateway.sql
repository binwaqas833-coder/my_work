-- =====================================================================
-- 2026-12-09_pppoe_gateway.sql
-- Malipo ya PPPoE kupitia lango la Snippe + kukata muda ukiisha
-- ---------------------------------------------------------------------
-- Idempotent. MySQL 8 haina `ADD COLUMN IF NOT EXISTS`, kwa hiyo
-- kila ALTER inapitia information_schema kwanza.
--
-- KWA NINI 'duplicate' INAHITAJIKA:
-- Snippe hurudisha reference ILE ILE kwa simu+kiasi kilekile ndani ya
-- sekunde ~90, hata tukituma Idempotency-Key tofauti. Rekodi ya pili
-- SIYO 'failed' - 'failed' ina maana "mteja HAKULIPA". Mteja ALILIPA,
-- mara moja, na siku zikaongezwa kwenye rekodi mwenzake. Kuiita
-- 'failed' kungeficha ukweli na kuharibu ripoti.
--
-- gateway_payment_claims HAIGUSWI hapa kwa makusudi: PPPoE INATUMIA
-- jedwali LILE LILE la vocha. Reference moja ya Snippe haiwezi
-- kununua vocha NA siku za PPPoE - PRIMARY KEY inazuia, na hiyo ni
-- hoja kuu ya kulitumia tena badala ya kuunda jedwali jipya.
-- =====================================================================

-- ── 1. 'duplicate' kwenye hali za malipo ──
ALTER TABLE ppp_payments
    MODIFY COLUMN hali ENUM('pending','completed','failed','expired','duplicate')
    NOT NULL DEFAULT 'pending';

-- ── 2. reference ya Snippe + sababu ya kushindwa ──
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
      WHERE table_schema = DATABASE() AND table_name = 'ppp_payments'
        AND column_name = 'gateway_reference') = 0,
    'ALTER TABLE ppp_payments
        ADD COLUMN gateway_reference VARCHAR(64) NULL
            COMMENT "reference ya Snippe - ndiyo tunayowauliza kwa support"
            AFTER payment_reference,
        ADD KEY idx_pay_gwref (gateway_reference)',
    'SELECT "gateway_reference ipo tayari"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
      WHERE table_schema = DATABASE() AND table_name = 'ppp_payments'
        AND column_name = 'kosa') = 0,
    'ALTER TABLE ppp_payments
        ADD COLUMN kosa VARCHAR(255) NULL COMMENT "sababu ya kushindwa, kama ipo"
        AFTER hali',
    'SELECT "kosa ipo tayari"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ── 3. Kumbukumbu ya kukata muda ──
-- KWA NINI jedwali na siyo log ya maandishi: router ikiwa chini
-- hatuwezi kumkata mteja, na tunajaribu tena kila mzunguko. Bila
-- kumbukumbu, "tumejaribu mara 47" na "tumejaribu mara moja"
-- zinaonekana sawa, na hakuna anayejua kuwa router imekaa chini.
CREATE TABLE IF NOT EXISTS ppp_expiry_runs (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    customer_id   INT NOT NULL,
    user_id       INT NOT NULL,
    router_id     INT NOT NULL,
    paid_until    DATETIME NULL COMMENT 'muda ulioisha',
    matokeo       ENUM('imekatwa','router_haipatikani','lango_limekataa','kosa')
                  NOT NULL,
    maelezo       VARCHAR(255) NULL,
    occurred_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_exp_customer (customer_id, occurred_at),
    KEY idx_exp_matokeo (matokeo, occurred_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
