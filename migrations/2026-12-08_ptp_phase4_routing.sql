-- =====================================================================
-- 2026-12-08_ptp_phase4_routing.sql
-- Hatua ya 4: routing (transit, static routes, VLAN, ukaguzi wa mzunguko)
-- ---------------------------------------------------------------------
-- Kinachoongezwa ni KIDOGO kwa makusudi: jina la interface kwa kila
-- upande wa link.
--
-- Kwa nini inahitajika: `/ip route add` inahitaji GATEWAY pekee, hivyo
-- route zote zinaweza kutengenezwa bila kujua chochote kuhusu
-- interface. Lakini `/ip address add` INAHITAJI interface - huwezi
-- kuweka anwani ya transit bila kujua inakaa wapi. Bila safu hizi,
-- nusu ya config ya Hatua ya 4 ingekuwa na nafasi tupu.
--
-- Zinakubali NULL: link inaweza kuwepo kabla mtu hajajua interface.
-- Mpango wa route bado unafanya kazi; sehemu ya anwani pekee ndiyo
-- inayosubiri.
--
-- HAKUNA ANDIKO KWENYE ROUTER kwenye hatua hii pia. Hizi ni data za
-- kutengeneza MAANDISHI ya config ambayo mtu anayapitia mwenyewe.
-- =====================================================================

SET @ipo := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE()
                AND table_name   = 'ptp_links'
                AND column_name  = 'a_interface');
SET @sql := IF(@ipo = 0,
    "ALTER TABLE ptp_links
       ADD COLUMN a_interface VARCHAR(64) NULL AFTER a_node_id",
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @ipo := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE()
                AND table_name   = 'ptp_links'
                AND column_name  = 'b_interface');
SET @sql := IF(@ipo = 0,
    "ALTER TABLE ptp_links
       ADD COLUMN b_interface VARCHAR(64) NULL AFTER b_node_id",
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
