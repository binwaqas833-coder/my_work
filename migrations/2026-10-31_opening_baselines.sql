-- ============================================================
-- 2026-10-31_opening_baselines.sql
--
-- KUSUDIO: kuhifadhi MSINGI WA KUANZIA (opening baseline) wa upatanishi
-- wa reseller — kama KUMBUKUMBU PEKEE, siyo pesa.
--
-- ⚠️⚠️ HII SIYO PESA. HAIONGEZI SALIO. HAIPUNGUZI DENI. ⚠️⚠️
--
-- Jedwali hili LINASOMWA na ukurasa wa taarifa PEKEE. HAISOMWI na:
--     balance_helper.php      (kukokotoa salio)
--     payout_helper.php       (kutuma pesa)
--     cash_out.php            (kuomba pesa)
-- Hiyo ndiyo kinga kuu: kiasi cha msingi HAKIWEZI kuwa salio kwa
-- sababu hesabu ya salio HAIIONI, siyo kwa sababu tumekumbuka kuiacha.
-- Jaribio linathibitisha kutokuwepo huko.
--
-- KWA NINI JEDWALI HILI LINAHITAJIKA
-- ----------------------------------
-- Tarehe 2026-10-30 ilipendekezwa "opening balance" ya TSh 222,475 kwa
-- DHAHABU. Uchunguzi ulionyesha kwamba KILA kiasi kilikuwa TAYARI ndani
-- ya salio linalokokotolewa:
--
--   KWEREKWE 22,425  -> miamala 23 ya 29 Okt, status='completed'
--   JUMBI    11,700  -> miamala 12 ya 29 Okt, status='completed'
--   MOMBASA 174,350  -> ndiyo `available` yenyewe iliyokokotolewa
--   (+ 14,000 ambayo HAIKUPATIKANA chanzo chake hata kimoja)
--
-- Kuziongeza kama mkopo kungetengeneza TSh 174,350 ya salio la HEWA
-- kwenye MOMBASA, na kungesamehe kimyakimya TSh 48,125 ya deni la
-- KWEREKWE/JUMBI bila idhini ya kuandika-off. Hilo ni HASA tukio la
-- 2026-10-28 (retry_payment.php) lililotengeneza TSh 2.24M ya hewa.
--
-- Hivyo uamuzi wa menejimenti (2026-10-31): KUMBUKUMBU PEKEE.
--
-- MTIRIRIKO (flow) vs AKIBA (stock) — TOFAUTI MUHIMU
-- ---------------------------------------------------
-- "TSh 22,425 ya mauzo ya 29 Okt" ni MTIRIRIKO: kiasi kilichoingia
-- katika KIPINDI. "TSh 174,350 ya salio linalopatikana" ni AKIBA:
-- hali katika WAKATI MMOJA. Hivi VIWILI HAVIFANANI na HAVIJUMLISHWI.
-- Kuviweka kwenye column moja bila kuvitofautisha ni kosa la hesabu,
-- hivyo `basis` ni LAZIMA na haina default.
-- ============================================================

CREATE TABLE IF NOT EXISTS reseller_opening_baselines (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  baseline_ref    VARCHAR(48)     NOT NULL COMMENT 'OBL-YYYYMMDD-<uid>-NN',
  user_id         INT             NOT NULL COMMENT 'reseller',
  router_id       INT             NOT NULL COMMENT 'kila router ina row YAKE - hakuna kuchanganya',
  currency        CHAR(3)         NOT NULL DEFAULT 'TZS',

  -- Kiasi na MAANA yake. `basis` HAINA default kwa makusudi.
  opening_amount  DECIMAL(14,2)   NOT NULL COMMENT 'HAIBADILIKI',
  basis           ENUM('verified_net_sales_for_period','available_balance_at')
                                  NOT NULL COMMENT 'mtiririko au akiba - LAZIMA ielezwe',
  period_start    DATETIME                 DEFAULT NULL COMMENT 'kwa mtiririko pekee (UTC)',
  effective_at    DATETIME        NOT NULL COMMENT 'wakati msingi unahusu (UTC)',
  effective_tz    VARCHAR(40)     NOT NULL COMMENT 'ukanda uliotumika kuhesabu, mf. Africa/Dar_es_Salaam',

  -- Vipengele vya ledger KATIKA `effective_at`, ili kiasi kiweze
  -- kujengwa upya na kuhojiwa miaka mingi baadaye.
  led_net_collected DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  led_disputed      DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  led_paid_held     DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  led_position      DECIMAL(14,2) NOT NULL DEFAULT 0.00 COMMENT 'net - disputed - paid',
  led_txn_count     INT           NOT NULL DEFAULT 0,

  -- Je kiasi kinalingana na ledger? Msingi usiolingana HAUFICHWI -
  -- unarekodiwa kama HAUJATHIBITISHWA, pamoja na tofauti yake.
  verified        TINYINT(1)      NOT NULL DEFAULT 0,
  variance        DECIMAL(14,2)   NOT NULL DEFAULT 0.00 COMMENT 'opening_amount - led_position (kwa akiba)',

  reason          VARCHAR(255)    NOT NULL COMMENT 'HAINA default',
  evidence_ref    VARCHAR(255)    NOT NULL COMMENT 'HAINA default - chanzo cha kiasi',
  notes           TEXT,

  established_by  INT             NOT NULL COMMENT 'users.id wa admin aliyeidhinisha',
  established_role VARCHAR(24)    NOT NULL DEFAULT '',
  created_at      TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (id),
  UNIQUE KEY uq_baseline_ref (baseline_ref),
  -- IDEMPOTENCY: msingi MMOJA kwa (reseller, router, wakati, maana).
  -- Kubofya "hifadhi" mara mbili hakuzalishi rekodi mbili.
  UNIQUE KEY uq_baseline_slot (user_id, router_id, effective_at, basis),
  KEY idx_user (user_id, router_id),
  CONSTRAINT chk_baseline_amount CHECK (opening_amount >= 0),
  CONSTRAINT chk_baseline_period CHECK (
    (basis = 'verified_net_sales_for_period' AND period_start IS NOT NULL) OR
    (basis = 'available_balance_at'          AND period_start IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_opening_baselines_no_update;
DROP TRIGGER IF EXISTS trg_opening_baselines_no_delete;

CREATE TRIGGER trg_opening_baselines_no_update
BEFORE UPDATE ON reseller_opening_baselines FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'reseller_opening_baselines ni ongeza-pekee: UPDATE imekataliwa.';

CREATE TRIGGER trg_opening_baselines_no_delete
BEFORE DELETE ON reseller_opening_baselines FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'reseller_opening_baselines ni ongeza-pekee: DELETE imekataliwa.';

-- ------------------------------------------------------------
-- UKAGUZI BAADA YA MIGRATION
--
-- Kinga kuu - jedwali hili HALIPASWI kutajwa kwenye hesabu ya pesa:
--   grep -c reseller_opening_baselines balance_helper.php   -> 0
--   grep -c reseller_opening_baselines payout_helper.php    -> 0
--   grep -c reseller_opening_baselines cash_out.php         -> 0
--
-- Ongeza-pekee:
--   UPDATE reseller_opening_baselines SET opening_amount=1 WHERE id=1; -> 1644
--   DELETE FROM reseller_opening_baselines WHERE id=1;                 -> 1644
--
-- Idempotency:
--   INSERT x2 (user/router/effective_at/basis ile ile)                 -> 1062
--
-- Mtiririko LAZIMA uwe na period_start; akiba LAZIMA isiwe nayo:
--   INSERT (basis='available_balance_at', period_start=...)            -> 3819
--
-- ⚠️ TRIGGER zinahitaji MySQL root kwenye VPS hii (tech5g hupata 1419
-- kwa sababu log_bin=1 bila SUPER). Faili inakwama kwenye trigger ya
-- KWANZA, hivyo THIBITISHA jedwali NA trigger baada ya kutumia.
-- ------------------------------------------------------------
