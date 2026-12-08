-- =====================================================================
-- 2026-12-08_ptp_phase2_metrics.sql
-- Hatua ya 2 ya PtP: kuona afya ya link
-- ---------------------------------------------------------------------
-- Inaongeza vitu VITATU tu kwenye `link_metrics`:
--
--   tx_bytes / rx_bytes  counters MBICHI za interface.
--   idx_metric_bucket    index kwa ajili ya kufuta kumbukumbu za zamani.
--
-- KWA NINI counters mbichi: `tx_mbps` HAIWEZI kusomwa moja kwa moja
-- kutoka router. RouterOS inatoa counter inayoongezeka tu, hivyo kasi
-- ni (counter_sasa - counter_iliyopita) / (sekunde zilizopita).
-- Bila kuhifadhi counter mbichi, mzunguko ujao hauna cha kutoa tofauti
-- - na hakuna jedwali lingine la kuiweka. Hivyo inakaa hapa, kwenye
-- bucket ile ile inayotumia.
--
-- KWA NINI index: retention inafuta kwa `bucket_start` kwa link ZOTE.
-- PRIMARY KEY ni (link_id, bucket_start), hivyo query ya
-- "bucket_start < X" HAIWEZI kutumia PK (bucket_start ni sehemu ya pili
-- ya key). Bila index hii kufuta kunakuwa full scan kila mzunguko.
--
-- ── MYSQL 8 ──
-- HAKUNA `ADD COLUMN IF NOT EXISTS` - hiyo ni syntax ya MariaDB PEKEE
-- na MySQL 8 inaikataa (somo la 2026-09-13: migrations nne zilivunjika
-- kwa sababu hiyo hasa). Badala yake tunakagua information_schema na
-- kuendesha ALTER kwa PREPARE - hivyo faili hii ni salama kuiendesha
-- mara nyingi.
--
-- HAKUNA `CREATE TRIGGER` - mtumiaji wa database hana ruhusa hiyo
-- (ERROR 1419) na migration ingekwama hapo na kuacha sehemu
-- iliyobaki bila kuendeshwa, ikitoka na exit code 0.
-- =====================================================================

-- ── 1. tx_bytes ──
SET @ipo := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE()
                AND table_name   = 'link_metrics'
                AND column_name  = 'tx_bytes');
SET @sql := IF(@ipo = 0,
    'ALTER TABLE link_metrics ADD COLUMN tx_bytes BIGINT UNSIGNED NULL AFTER rx_mbps',
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ── 2. rx_bytes ──
SET @ipo := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE()
                AND table_name   = 'link_metrics'
                AND column_name  = 'rx_bytes');
SET @sql := IF(@ipo = 0,
    'ALTER TABLE link_metrics ADD COLUMN rx_bytes BIGINT UNSIGNED NULL AFTER tx_bytes',
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ── 3. index ya retention ──
SET @ipo := (SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE()
                AND table_name   = 'link_metrics'
                AND index_name   = 'idx_metric_bucket');
SET @sql := IF(@ipo = 0,
    'ALTER TABLE link_metrics ADD KEY idx_metric_bucket (bucket_start)',
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
