-- ============================================================
-- 2026-10-28_transaction_disputes.sql
--
-- TATIZO: tukio la 2026-10-28 liliacha TSh 2,242,695 ya mkopo wa hewa
-- kwenye payment_transactions zenye status='completed'. Salio
-- linakokotolewa kutoka hapo (balance_helper.php), hivyo pesa hiyo
-- ILIKUWA INAWEZA KUTOLEWA hata baada ya exploit kuzuiwa - DHAHABU
-- aliomba 390,000 kisha 440,000 zaidi BAADA ya kuzuiwa.
--
-- Marekebisho ya ledger yanahitaji IDHINI (maker-checker), hivyo
-- hayaweza kufanyika haraka. Lakini pesa haiwezi kusubiri idhini.
--
-- SULUHISHO: jedwali hili linaWEKA ALAMA muamala kuwa "haujathibitishwa"
-- BILA kugusa historia. balance_helper.php inaondoa alama hizi kwenye
-- salio linaloweza kutolewa, hivyo:
--
--   • historia ya kifedha inabaki KAMA ILIVYO (hakuna kughairi);
--   • pesa isiyothibitishwa HAIWEZI kutolewa mara moja;
--   • marekebisho halisi yanaendelea kusubiri idhini kwa utaratibu;
--   • alama inaweza kuondolewa (resolution='dismissed') ikiwa ushahidi
--     mpya unathibitisha muamala ulikuwa halali.
--
-- HII SIYO MAREKEBISHO YA SALIO. Ni kizuizi (hold) chenye ushahidi.
-- payment_transactions HAIGUSWI.
--
-- MySQL 8.0 - hakuna `ADD COLUMN IF NOT EXISTS`.
-- ============================================================

CREATE TABLE IF NOT EXISTS transaction_disputes (
  transaction_id  VARCHAR(50)     NOT NULL COMMENT 'payment_transactions.transaction_id',
  user_id         INT                      DEFAULT NULL,
  router_id       INT                      DEFAULT NULL,
  net_amount      DECIMAL(10,2)   NOT NULL DEFAULT 0.00 COMMENT 'mkopo ulio mashakani',
  anomaly_class   VARCHAR(48)     NOT NULL DEFAULT '',
  internal_status VARCHAR(32)     NOT NULL DEFAULT '',
  gateway_status  VARCHAR(32)     NOT NULL DEFAULT '' COMMENT 'Snippe ilisema nini',
  confidence      ENUM('confirmed','probable','unresolved') NOT NULL DEFAULT 'unresolved',
  evidence        VARCHAR(255)    NOT NULL DEFAULT '',
  batch_ref       VARCHAR(40)     NOT NULL DEFAULT '' COMMENT 'run ya reconcile iliyoigundua',
  detected_at     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME                 DEFAULT NULL,

  -- Alama inapoondolewa: 'corrected' (marekebisho yametekelezwa kwa idhini)
  -- au 'dismissed' (ushahidi mpya unathibitisha muamala ulikuwa halali).
  -- resolved_at IS NULL = alama INASHIKILIA pesa SASA.
  resolved_at     DATETIME                 DEFAULT NULL,
  resolution      VARCHAR(32)              DEFAULT NULL,
  resolved_by     INT                      DEFAULT NULL,

  PRIMARY KEY (transaction_id),
  KEY idx_live   (resolved_at, confidence),
  KEY idx_router (router_id, resolved_at),
  KEY idx_user   (user_id, resolved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PRIMARY KEY juu ya transaction_id ndiyo inayofanya kuandika alama
-- kuwa idempotent: reconcile.php inaweza kukimbia mara elfu, alama
-- inabaki MOJA kwa kila muamala (INSERT ... ON DUPLICATE KEY UPDATE).

-- Ukaguzi wa haraka wa kiasi kinachoshikiliwa sasa:
--
--   SELECT router_id, COUNT(*) n, SUM(net_amount) kiasi
--     FROM transaction_disputes
--    WHERE resolved_at IS NULL AND confidence = 'confirmed'
--    GROUP BY router_id;
