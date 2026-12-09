-- =====================================================================
-- 2026-12-09_ptp_phase6_distance_unsigned.sql
-- Marekebisho ya Hatua ya 6: site_internet.distance iwe TINYINT UNSIGNED
-- ---------------------------------------------------------------------
-- KOSA LILILOREKEBISHWA HAPA:
-- Safu ilitengenezwa kama TINYINT (yenye alama), yaani -128..127.
-- Lakini RouterOS inakubali distance 1..255, na ptpSetSiteInternet()
-- inakubali hadi 255 pia. Kwa hiyo thamani 128..255 - ambazo ni
-- HALALI kabisa kwa RouterOS - zilikataliwa na MySQL yenyewe:
--
--   mysqli_sql_exception: Out of range value for column 'distance'
--
-- Majaribio hayakuliona kwa sababu yalitumia 20 na 256 pekee: 20
-- inapita, 256 inakataliwa na ukaguzi wa PHP kabla ya kufika MySQL.
-- Pengo lililokuwa halijajaribiwa lilikuwa 128..255.
--
-- Data iliyopo ni salama: ukaguzi wa PHP haukuwahi kuruhusu chini ya 2,
-- hivyo hakuna thamani hasi ya kubadilisha.
-- =====================================================================

-- Kinga: kama kuna thamani hasi (haipaswi kuwepo), simamisha.
SET @hasi := (SELECT COUNT(*) FROM site_internet WHERE distance < 0);
SET @sql := IF(@hasi > 0,
    'SELECT * FROM `SIMAMA: site_internet ina distance hasi - kagua kwa mkono`',
    'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- Badilisha tu kama bado ni yenye alama.
SET @ni_unsigned := (SELECT COUNT(*) FROM information_schema.columns
                      WHERE table_schema = DATABASE()
                        AND table_name   = 'site_internet'
                        AND column_name  = 'distance'
                        AND column_type LIKE '%unsigned%');
SET @sql := IF(@ni_unsigned = 0,
    'ALTER TABLE site_internet MODIFY COLUMN distance TINYINT UNSIGNED NOT NULL DEFAULT 20',
    'SELECT "distance tayari ni unsigned" AS hali');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
