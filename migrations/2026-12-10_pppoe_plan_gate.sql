-- =====================================================================
-- 2026-12-10_pppoe_plan_gate.sql
-- PPPoE ni kipengele cha plan, siyo cha kila mtu
-- ---------------------------------------------------------------------
-- PPPoE inafunguliwa na Tech-Max pekee (Tsh 350,000/mwaka, routers 10).
-- Tech-Solo na Tech-Pro HAZIONI kipengele hiki kabisa - siyo kwenye
-- menyu, na siyo kwa kuandika URL moja kwa moja.
--
-- KWA NINI SAFU NA SIYO JINA KWENYE KODI: bei na majina ya plan
-- hubadilika. Likifungwa kwa jina 'Tech-Max' ndani ya PHP, kufungua
-- PPPoE kwa plan nyingine kesho kungehitaji kubadilisha kodi na
-- ku-deploy. Hapa ni UPDATE moja.
--
-- MySQL 8: HAKUNA `ADD COLUMN IF NOT EXISTS` (hiyo ni ya MariaDB
-- pekee na ndiyo iliyosimamisha migrations nne zilizopita katikati).
-- Tunatumia information_schema + prepared statement badala yake.
-- =====================================================================

SET @ipo := (
    SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name   = 'subscription_plans'
       AND column_name  = 'has_pppoe'
);

SET @sql := IF(@ipo = 0,
    'ALTER TABLE subscription_plans
       ADD COLUMN has_pppoe TINYINT(1) NOT NULL DEFAULT 0
       COMMENT ''1 = plan hii inafungua PPPoE''',
    'SELECT ''has_pppoe ipo tayari - hakuna kilichobadilika'' AS taarifa'
);
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- Tech-Max pekee. Kila plan nyingine inabaki 0 (ndiyo chaguo-msingi
-- la safu, hivyo plan mpya huanza IMEFUNGWA - ndiyo hali salama).
UPDATE subscription_plans SET has_pppoe = 1 WHERE plan_name = 'Tech-Max';
UPDATE subscription_plans SET has_pppoe = 0 WHERE plan_name <> 'Tech-Max';

-- Uthibitisho
SELECT id, plan_name, price, max_routers, has_pppoe
  FROM subscription_plans ORDER BY price;
