-- ============================================================
-- 2026-10-29_reseller_recovery_claims.sql
--
-- TATIZO: tukio la 2026-10-28 liliacha UPUNGUFU wa hesabu kwa
-- reseller (DHAHABU: TSh 211,425). Reseller anaweza kurejesha pesa
-- hiyo - na DHAHABU alirejesha kiasi 2026-10-29. Lakini mfumo HAUNA
-- mahali pa kurekodi pesa INAYOINGIA kurudisha deni.
--
-- KWA NINI SIYO manual_payment_recoveries: jedwali hilo linarekodi
-- malipo ya MTEJA yanayogeuzwa vocha, na linaMPA mkopo mmiliki
-- (`owner_user_id`). Hapa ni KINYUME: reseller analipa SISI, na
-- HAKUNA mkopo unaotolewa. Kutumia jedwali hilo kungeongeza salio
-- la reseller - hasa kinyume cha lengo.
--
-- KWA NINI SIYO remediation_cases: hizo ni MAREKEBISHO ya ledger
-- (debit/credit) yanayosubiri maker-checker. Risiti hii siyo
-- marekebisho - ni PESA HALISI iliyopokelewa. Kuzichanganya
-- kungefanya apply-path ya remediation ihesabu kitu kimoja mara mbili.
--
-- KANUNI KUU: hakuna jedwali lolote hapa linaloingia kwenye hesabu ya
-- salio. balance_helper.php inasoma payment_transactions,
-- payout_requests, transaction_disputes, mikrotik_configs na users
-- PEKEE. Hivyo risiti ya kurejesha HAIWEZI kuongeza salio la
-- reseller - siyo kwa sababu tumekumbuka kutoihesabu, bali kwa sababu
-- hesabu HAIIONI kabisa. Hiyo ni dhamana ya kimuundo.
--
-- MySQL 8.0 (SIYO MariaDB): hakuna `ADD COLUMN IF NOT EXISTS`.
-- ============================================================

-- ------------------------------------------------------------
-- 1. DAI (claim) - deni tunalolidai kwa reseller
--
-- `claim_amount` HAIBADILIKI KAMWE baada ya kufunguliwa. Kiasi
-- kilicholipwa hakihifadhiwi hapa; kinakokotolewa kwa SUM() ya risiti
-- ndani ya transaction yenye lock. Hivyo hakuna namba mbili
-- zinazoweza kutofautiana.
--
-- `netting_assumed` ni MUHIMU KISHERIA: upungufu wa DHAHABU ni
-- 211,425 IKIWA netting kati ya routers inaruhusiwa; ikiwa
-- hairuhusiwi ni 359,450 na tunamdai 148,025 kwenye router 7.
-- HAKUNA MKATABA uliopatikana, hivyo swali hili HALINA jibu. Dai
-- lolote linalofunguliwa LAZIMA liseme lilichukua mtazamo upi.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS recovery_claims (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  claim_ref       VARCHAR(48)     NOT NULL COMMENT 'RCL-YYYYMMDD-<uid>-NN',
  user_id         INT             NOT NULL COMMENT 'reseller tunayemdai',
  currency        CHAR(3)         NOT NULL DEFAULT 'TZS',
  claim_amount    DECIMAL(14,2)   NOT NULL COMMENT 'HAIBADILIKI - kiasi cha awali',
  basis           VARCHAR(32)     NOT NULL DEFAULT '' COMMENT 'netted|per_router',
  netting_assumed TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = kiasi kinadhania netting inaruhusiwa',
  evidence_ref    VARCHAR(255)    NOT NULL DEFAULT '' COMMENT 'folda ya ushahidi iliyokokotoa kiasi',
  status          ENUM('open','part_paid','paid','written_off','void')
                                  NOT NULL DEFAULT 'open',
  opened_by       INT             NOT NULL COMMENT 'users.id wa staff aliyefungua',
  opened_at       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  settled_at      DATETIME                 DEFAULT NULL COMMENT 'wakati ilifikia paid',
  notes           TEXT,
  PRIMARY KEY (id),
  UNIQUE KEY uq_claim_ref (claim_ref),
  KEY idx_user_status (user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 2. RISITI (receipt) - pesa ILIYOINGIA kurudisha deni
--
-- `uq_external_ref` ni kinga kuu ya kurudiwa: rejea MOJA ya gateway =
-- risiti MOJA, imetekelezwa na DATABASE yenyewe, siyo na PHP. Hii ni
-- kanuni ile ile iliyozuia malipo ya Snippe kudaiwa mara mbili
-- (uq_completed_gateway_ref) - tukio la 2026-09-18 lilitugharimu
-- TSh 10,725 kwa kutokuwa nayo.
--
-- gross/fee/net vinahifadhiwa VYOTE VITATU kwa sababu reseller
-- aliyelipa kwa mobile money hulipa GROSS, lakini sisi tunapokea NET
-- (Snippe hukata 2.5% kwenye collection). Nani abebe ada ni swali la
-- POLICY, hivyo `applied_amount` inahifadhiwa tofauti na vyote -
-- ndiyo inayopunguza deni, na operator anaieleza wazi.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS recovery_receipts (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  receipt_ref          VARCHAR(48)     NOT NULL COMMENT 'RCP-YYYYMMDD-NNNN',
  claim_id             BIGINT UNSIGNED NOT NULL,
  user_id              INT             NOT NULL,
  method               ENUM('snippe','bank','cash','other') NOT NULL,
  external_reference   VARCHAR(96)     NOT NULL COMMENT 'rejea ya gateway/benki - LAZIMA iwe halisi',
  instrument_reference VARCHAR(96)              DEFAULT NULL COMMENT 'mfano: Tigo Pesa 26306570011083',
  currency             CHAR(3)         NOT NULL DEFAULT 'TZS',
  gross_amount         DECIMAL(14,2)   NOT NULL COMMENT 'alicholipa reseller',
  fee_amount           DECIMAL(14,2)   NOT NULL DEFAULT 0.00 COMMENT 'ada ya gateway',
  net_amount           DECIMAL(14,2)   NOT NULL COMMENT 'tulichopokea kwenye float',
  applied_amount       DECIMAL(14,2)   NOT NULL COMMENT 'kinachopunguza deni',
  fee_borne_by         ENUM('reseller','platform','unset') NOT NULL DEFAULT 'unset',
  value_date           DATE            NOT NULL COMMENT 'siku pesa ilitoka kwake',
  gateway_verified     TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = tuliuliza gateway na ikathibitisha',
  gateway_status       VARCHAR(32)     NOT NULL DEFAULT '',
  payer_name           VARCHAR(120)    NOT NULL DEFAULT '',
  payer_phone          VARCHAR(24)     NOT NULL DEFAULT '',
  confirmed_by         INT             NOT NULL COMMENT 'staff aliyerekodi',
  confirmed_at         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  idempotency_key      CHAR(64)        NOT NULL COMMENT 'SHA-256(method|external_reference)',
  evidence             TEXT            COMMENT 'JSON ya jibu la gateway',
  PRIMARY KEY (id),
  UNIQUE KEY uq_receipt_ref (receipt_ref),
  UNIQUE KEY uq_idempotency (idempotency_key),
  UNIQUE KEY uq_external_ref (method, external_reference),
  KEY idx_claim (claim_id, confirmed_at),
  KEY idx_user (user_id, confirmed_at),
  CONSTRAINT fk_receipt_claim FOREIGN KEY (claim_id)
    REFERENCES recovery_claims (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 3. UKAGUZI (audit) - ONGEZA PEKEE
--
-- KWA NINI SIYO error_logs: admin_error_logs.php ina "DELETE FROM
-- error_logs" (zote) na purge ya siku. Rekodi ya kifedha
-- inayoweza kufutwa na mtu anayeikagua haithibitishi chochote.
--
-- Triggers chini zinakataa UPDATE na DELETE kwenye jedwali hili kwa
-- SIGNAL. Hivyo "append-only" siyo ahadi ya kanuni za PHP - ni
-- DATABASE inayokataa. Hata mtu mwenye haki kamili za app hawezi
-- kubadilisha historia bila kuondoa trigger kwanza (kitendo ambacho
-- chenyewe kinaonekana).
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS recovery_audit_events (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  claim_id           BIGINT UNSIGNED          DEFAULT NULL,
  receipt_id         BIGINT UNSIGNED          DEFAULT NULL,
  actor_user_id      INT             NOT NULL COMMENT '0 = mchakato wa mfumo',
  actor_role         VARCHAR(24)     NOT NULL DEFAULT '',
  action             VARCHAR(40)     NOT NULL COMMENT 'claim.opened|receipt.recorded|claim.part_paid|claim.paid|receipt.refused',
  from_state         VARCHAR(24)     NOT NULL DEFAULT '',
  to_state           VARCHAR(24)     NOT NULL DEFAULT '',
  currency           CHAR(3)         NOT NULL DEFAULT 'TZS',
  amount             DECIMAL(14,2)            DEFAULT NULL,
  external_reference VARCHAR(96)              DEFAULT NULL,
  detail             TEXT,
  created_at         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_claim (claim_id, created_at),
  KEY idx_actor (actor_user_id, created_at),
  KEY idx_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_recovery_audit_no_update;
DROP TRIGGER IF EXISTS trg_recovery_audit_no_delete;

CREATE TRIGGER trg_recovery_audit_no_update
BEFORE UPDATE ON recovery_audit_events FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'recovery_audit_events ni ongeza-pekee: UPDATE imekataliwa.';

CREATE TRIGGER trg_recovery_audit_no_delete
BEFORE DELETE ON recovery_audit_events FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'recovery_audit_events ni ongeza-pekee: DELETE imekataliwa.';

-- ------------------------------------------------------------
-- UKAGUZI BAADA YA MIGRATION
--
-- Risiti haipaswi KAMWE kuonekana kwenye salio. Thibitisha kwamba
-- hakuna jedwali jipya linalotajwa kwenye balance_helper.php:
--
--   grep -nE 'recovery_(claims|receipts|audit_events)' balance_helper.php
--   -> LAZIMA irudishe SIFURI
--
-- Na kwamba audit haiwezi kuguswa:
--
--   UPDATE recovery_audit_events SET amount=0 WHERE id=1;  -> ERROR 1644
--   DELETE FROM recovery_audit_events WHERE id=1;          -> ERROR 1644
-- ------------------------------------------------------------
