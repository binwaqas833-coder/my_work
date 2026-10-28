-- ============================================================
-- 2026-10-28_payment_integrity_audit.sql
--
-- TATIZO LILILOSABABISHA MIGRATION HII (2026-10-28):
-- retry_payment.php ilikuwa inaweza kugeuza muamala wa mteja ASIYELIPA
-- kuwa 'completed', na salio la reseller linakokotolewa kutoka hapo -
-- hivyo button moja ilikuwa inatengeneza pesa inayoweza kutolewa.
--
-- JINSI LILIVYOTOKEA:
--   1. retryPaymentTransaction() iligeuza 'failed' -> 'pending', kisha
--      ikaita completeVoucherPayment() BILA kuuliza Snippe chochote.
--      Maandishi yalisema "admin amethibitisha kwenye dashboard" -
--      lakini hakuna kitu kilichokuwa kinalazimisha hilo.
--   2. retry_payment.php iliruhusu mtumiaji YEYOTE aliyeingia kufanya
--      hivyo kwa miamala YAKE MWENYEWE (admin pekee alipaswa).
--   3. Reseller mmoja aliipitia malipo_status.php ukurasa kwa ukurasa
--      akibonyeza "Kukamilisha" ~20 kwa dakika kwa saa 12 (POST 1,202
--      kwa siku moja), kisha akaomba cash-out ya TSh 1,135,000.
--
-- UCHUNGUZI ULICHUKUA MASAA kwa sababu HAKUKUWA na rekodi ya nani
-- alibonyeza, lini, kwa muamala upi, na gateway ilisema nini.
-- Jedwali la kwanza hapa chini linazuia hilo lisirudie.
--
-- MySQL 8.0 (SIYO MariaDB): hakuna `ADD COLUMN IF NOT EXISTS` hapa.
-- Angalia migrations/2026-09-13_mysql8_catchup.sql kwa maelezo.
-- ============================================================

-- ------------------------------------------------------------
-- 1. UKAGUZI WA KUREJESHA MUAMALA KWA MKONO
-- ------------------------------------------------------------
-- Kila jaribio linaandikwa: lililofanikiwa NA lililokataliwa. Jaribio
-- lililokataliwa ni muhimu KULIKO lililofanikiwa - ndilo linaloonyesha
-- mtu anajaribu kutengeneza pesa.
CREATE TABLE IF NOT EXISTS manual_payment_recoveries (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id    VARCHAR(50)     NOT NULL,
  operator_user_id  INT             NOT NULL DEFAULT 0 COMMENT 'nani alibonyeza (0 = mchakato wa mfumo)',
  owner_user_id     INT             NOT NULL DEFAULT 0 COMMENT 'mmiliki wa muamala - anayepata salio',
  router_id         INT                      DEFAULT NULL,
  amount            DECIMAL(10,2)   NOT NULL DEFAULT 0.00,
  status_before     VARCHAR(32)     NOT NULL DEFAULT '',
  gateway_reference VARCHAR(64)              DEFAULT NULL,
  outcome           VARCHAR(32)     NOT NULL DEFAULT '' COMMENT 'completed|imekataliwa|haijulikani|...',
  evidence          VARCHAR(255)    NOT NULL DEFAULT '' COMMENT 'gateway ilisema nini',
  created_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_txn      (transaction_id),
  KEY idx_operator (operator_user_id, created_at),
  KEY idx_owner    (owner_user_id, created_at),
  KEY idx_outcome  (outcome, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 2. LANGO LA IDHINI KWA MAREKEBISHO YA PESA
-- ------------------------------------------------------------
-- Marekebisho ya salio HAYATEKELEZWI na script inayoyakokotoa. Batch
-- inatengenezwa (dry run), mtu mwenye mamlaka anaisoma, kisha anaidhinisha
-- batch ILE ILE kwa evidence_hash ile ile. Ushahidi ukibadilika, hash
-- inabadilika, na idhini ya zamani HAIFAI tena.
CREATE TABLE IF NOT EXISTS remediation_batches (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_ref       VARCHAR(40)     NOT NULL COMMENT 'REM-YYYYMMDD-xxxx',
  data_cutoff_at  DATETIME        NOT NULL COMMENT 'ushahidi ulikusanywa hadi lini',
  evidence_hash   CHAR(64)        NOT NULL COMMENT 'SHA-256 ya kesi zote - idhini inashikamana na hii',
  case_count      INT             NOT NULL DEFAULT 0,
  total_debit     DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
  total_credit    DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
  status          ENUM('dry_run','approved','applied','invalidated','rejected')
                                  NOT NULL DEFAULT 'dry_run',
  prepared_by     INT                      DEFAULT NULL,
  approved_by     INT                      DEFAULT NULL COMMENT 'LAZIMA atofautiane na prepared_by',
  approved_at     DATETIME                 DEFAULT NULL,
  applied_at      DATETIME                 DEFAULT NULL,
  notes           TEXT,
  created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_batch_ref (batch_ref),
  UNIQUE KEY uq_evidence  (evidence_hash),
  KEY idx_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kesi moja = marekebisho ya muamala MMOJA. idempotency_key ni UNIQUE,
-- hivyo database YENYEWE inakataa marekebisho yale yale kutekelezwa mara
-- mbili - siyo tegemeo la script kukumbuka.
CREATE TABLE IF NOT EXISTS remediation_cases (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  batch_id          BIGINT UNSIGNED NOT NULL,
  case_ref          VARCHAR(48)     NOT NULL COMMENT 'REM-YYYYMMDD-xxxx-0001',
  idempotency_key   CHAR(64)        NOT NULL COMMENT 'SHA-256(aina|transaction_id|kiasi)',
  anomaly_class     VARCHAR(48)     NOT NULL COMMENT 'phantom_credit|unrecorded_payout|stale_payout|...',
  user_id           INT                      DEFAULT NULL,
  router_id         INT                      DEFAULT NULL,
  transaction_id    VARCHAR(50)              DEFAULT NULL,
  payout_id         INT                      DEFAULT NULL,
  gateway_reference VARCHAR(64)              DEFAULT NULL,
  currency          CHAR(3)         NOT NULL DEFAULT 'TZS',
  proposed_debit    DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
  proposed_credit   DECIMAL(14,2)   NOT NULL DEFAULT 0.00,
  internal_status   VARCHAR(32)     NOT NULL DEFAULT '',
  gateway_status    VARCHAR(32)     NOT NULL DEFAULT '',
  balance_before    DECIMAL(14,2)            DEFAULT NULL,
  balance_after     DECIMAL(14,2)            DEFAULT NULL,
  confidence        ENUM('confirmed','probable','unresolved') NOT NULL DEFAULT 'unresolved',
  needs_review      TINYINT(1)      NOT NULL DEFAULT 1,
  evidence_ref      VARCHAR(255)    NOT NULL DEFAULT '',
  root_cause        VARCHAR(255)    NOT NULL DEFAULT '',
  applied_at        DATETIME                 DEFAULT NULL,
  created_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_case_ref    (case_ref),
  UNIQUE KEY uq_idempotency (idempotency_key),
  KEY idx_batch   (batch_id),
  KEY idx_user    (user_id, router_id),
  KEY idx_class   (anomaly_class, confidence),
  CONSTRAINT fk_case_batch FOREIGN KEY (batch_id)
    REFERENCES remediation_batches (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 3. UKAGUZI: hakuna 'completed' mbili kwa malipo mamoja
-- ------------------------------------------------------------
-- uq_completed_gateway_ref (2026-09-18) tayari inalinda hili kwa
-- payment_transactions. Query hii ni ya kuthibitisha, siyo kubadilisha:
--
--   SELECT gateway_reference, COUNT(*) FROM payment_transactions
--    WHERE status='completed' AND gateway_reference IS NOT NULL
--    GROUP BY gateway_reference HAVING COUNT(*) > 1;
--
-- Matokeo LAZIMA yawe sifuri. Ilikuwa sifuri 2026-10-28.
