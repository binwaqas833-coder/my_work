-- ============================================================
-- 2026-10-30_recovery_waivers.sql
--
-- KUSUDIO: kurekodi SEHEMU YA DAI ILIYOACHIWA (waiver / write-off)
-- iliyoidhinishwa na menejimenti, kama rekodi YAKE PEKEE - tofauti
-- kabisa na pesa iliyoingia.
--
-- TATIZO LINALOTATULIWA
-- ---------------------
-- DHAHABU (user 13) analipa dai la TSh 211,425. Alilipa TSh 211,000
-- GROSS kwa Tigo Pesa; Snippe ilikata ada ya TSh 5,275; tulipokea
-- NET TSh 205,725. Kwa mtazamo wa NET, dai linabaki pungufu TSh 5,700.
--
-- Menejimenti IMEACHIA TSh 5,700 hiyo (idhini ya 2026-10-30).
--
-- Kwa nini isiwe tu "tuandike applied_amount = 211,425"?
-- Kwa sababu hiyo ingekuwa UONGO: tungekuwa tunasema tulipokea pesa
-- ambayo HATUKUIPOKEA. Risiti LAZIMA ionyeshe senti halisi
-- zilizoingia (205,725). Pungufu iliyoachiwa ni UAMUZI, siyo pesa, na
-- uamuzi unahifadhiwa kama uamuzi - na jina la aliyeidhinisha.
--
-- Hivyo dai linafungwa kwa VIPENGELE VIWILI vinavyoonekana tofauti:
--
--     risiti  205,725  (pesa halisi, rejea ya gateway inathibitisha)
--   + waiver    5,700  (uamuzi wa menejimenti, mwidhinishaji anajulikana)
--   = -------------
--             211,425  (= claim_amount, HALIBADILIKI)
--
-- ⚠️ WAIVER HAIONGEZI SALIO. Kama risiti, jedwali hili HALIONEKANI
-- kwenye balance_helper.php. Kuachia deni HAKUMPI reseller pesa -
-- kunapunguza DAI pekee. TSh 5,700 iliyoachiwa HAIINGII kwenye wallet.
--
-- ⚠️ ONGEZA-PEKEE, NA HAKUNA NJIA YA KUREKEBISHA. Trigger zinakataa
-- UPDATE na DELETE. Waiver iliyorekodiwa VIBAYA HAIWEZI kuhaririwa;
-- inahitaji dai jipya la kurekebisha (compensating claim) lenye idhini
-- yake. Hii ni GHARAMA iliyochaguliwa kwa makusudi: msamaha wa deni ni
-- hatua ambayo mtu anaweza kutaka kuificha baadaye, hivyo haifutiki.
-- ============================================================

-- ------------------------------------------------------------
-- 1. WAIVER - sehemu ya dai iliyoachiwa kwa idhini
--
-- `uq_waiver_approval` ndiyo kinga ya kurudiwa: IDHINI MOJA = WAIVER
-- MOJA, imetekelezwa na DATABASE. Kubofya "hifadhi" mara mbili
-- hakuzalishi misamaha miwili; ya pili inarudi kama "ilikwisha
-- rekodiwa". Hii ni kanuni ile ile ya uq_external_ref kwenye risiti.
--
-- `approval_ref` HAINA default. Waiver bila rejea ya idhini
-- inayoweza kufuatiliwa (kumbukumbu ya kikao, barua, tiketi) ni
-- "mtu fulani aliamua" - ambayo ni hasa kile ambacho ukaguzi
-- unatafuta. Safu ya huduma inakataa ikiwa tupu.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS recovery_waivers (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  waiver_ref      VARCHAR(48)     NOT NULL COMMENT 'WVR-YYYYMMDD-NNNN',
  claim_id        BIGINT UNSIGNED NOT NULL,
  user_id         INT             NOT NULL COMMENT 'reseller aliyeachiwa (= claims.user_id)',
  currency        CHAR(3)         NOT NULL DEFAULT 'TZS',
  waived_amount   DECIMAL(14,2)   NOT NULL COMMENT 'kiasi kilichoachiwa - HAKIBADILIKI',
  reason          VARCHAR(255)    NOT NULL COMMENT 'kwa nini - HAINA default',
  approval_ref    VARCHAR(96)     NOT NULL COMMENT 'rejea ya idhini ya menejimenti - HAINA default',
  approved_by     INT             NOT NULL COMMENT 'users.id wa staff aliyeidhinisha',
  approved_role   VARCHAR(24)     NOT NULL DEFAULT '',
  approved_at     DATETIME        NOT NULL COMMENT 'wakati menejimenti iliidhinisha (siyo wakati wa kurekodi)',
  recorded_by     INT             NOT NULL COMMENT 'users.id wa aliyeingiza rekodi',
  recorded_at     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  idempotency_key CHAR(64)        NOT NULL COMMENT 'sha256(claim_id|approval_ref)',
  evidence        TEXT                     COMMENT 'JSON - ushahidi wa idhini',
  PRIMARY KEY (id),
  UNIQUE KEY uq_waiver_ref (waiver_ref),
  UNIQUE KEY uq_waiver_approval (claim_id, approval_ref),
  UNIQUE KEY uq_waiver_idem (idempotency_key),
  KEY idx_claim (claim_id),
  KEY idx_user (user_id),
  CONSTRAINT fk_waiver_claim FOREIGN KEY (claim_id)
    REFERENCES recovery_claims (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_recovery_waiver_no_update;
DROP TRIGGER IF EXISTS trg_recovery_waiver_no_delete;

CREATE TRIGGER trg_recovery_waiver_no_update
BEFORE UPDATE ON recovery_waivers FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'recovery_waivers ni ongeza-pekee: UPDATE imekataliwa. Tumia dai la kurekebisha.';

CREATE TRIGGER trg_recovery_waiver_no_delete
BEFORE DELETE ON recovery_waivers FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'recovery_waivers ni ongeza-pekee: DELETE imekataliwa.';

-- ------------------------------------------------------------
-- 2. AUDIT inahitaji kujua waiver
--
-- recovery_audit_events ina `receipt_id` pekee. Tukio la waiver
-- lingekosa kiungo. Jedwali ni ongeza-pekee kwa ROWS, lakini SCHEMA
-- yake inaweza kupanuka - ALTER haifuti historia.
-- ------------------------------------------------------------
-- ⚠️ SIYO `ADD COLUMN IF NOT EXISTS`. Hiyo ni sintaksi ya MariaDB
-- PEKEE; kwenye MySQL 8 inatupa kosa la sintaksi. Migration NNE
-- zilizotumia sintaksi hiyo ndizo zilizosababisha 500 kwenye
-- signup/my_mikrotiks tarehe 2026-09-13. Badala yake tunauliza
-- information_schema, ambayo ni ya kawaida (portable), ili migration
-- hii iweze kukimbia MARA MBILI bila kosa.
SET @ipo := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME   = 'recovery_audit_events'
     AND COLUMN_NAME  = 'waiver_id'
);
SET @sql := IF(@ipo = 0,
  'ALTER TABLE recovery_audit_events
     ADD COLUMN waiver_id BIGINT UNSIGNED DEFAULT NULL AFTER receipt_id',
  'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------
-- 3. HALI MPYA ZA DAI
--
-- `paid` ilikuwa inamaanisha "limelipwa". Dai lililofungwa kwa pesa
-- NA msamaha HALIKULIPWA kikamilifu, hivyo kuliita `paid`
-- kungepotosha ukaguzi. Tunatenganisha:
--
--   paid        - lilifungwa kwa PESA pekee (hakuna waiver)
--   settled     - lilifungwa kwa pesa + waiver iliyoidhinishwa
--   written_off - lilifungwa kwa WAIVER pekee (hakuna pesa kabisa)
--
-- Dai la DHAHABU litakuwa `settled`, siyo `paid`. Tofauti hii ndiyo
-- inayomwambia mkaguzi wa baadaye kwamba TSh 5,700 HAIKUINGIA.
-- ------------------------------------------------------------
ALTER TABLE recovery_claims
  MODIFY COLUMN status ENUM('open','part_paid','paid','settled','written_off','void')
    NOT NULL DEFAULT 'open';

-- ------------------------------------------------------------
-- UKAGUZI BAADA YA MIGRATION
--
--   grep -nE 'recovery_(claims|receipts|waivers|audit_events)' balance_helper.php
--   -> LAZIMA irudishe SIFURI (waiver haiongezi salio)
--
--   UPDATE recovery_waivers SET waived_amount=0 WHERE id=1;  -> ERROR 1644
--   DELETE FROM recovery_waivers WHERE id=1;                 -> ERROR 1644
--
-- Na idhini moja haiwezi kutumika mara mbili:
--   INSERT ... (claim_id=1, approval_ref='X') x2             -> ERROR 1062
--
-- Migration hii inaweza kukimbia MARA MBILI bila kosa (imethibitishwa):
-- CREATE TABLE IF NOT EXISTS, DROP TRIGGER IF EXISTS, MODIFY COLUMN
-- (enum ile ile) na ALTER yenye ulinzi wa information_schema.
-- ------------------------------------------------------------
