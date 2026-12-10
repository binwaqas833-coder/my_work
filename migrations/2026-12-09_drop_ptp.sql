-- =====================================================================
-- 2026-12-09_drop_ptp.sql
-- Huondoa kipengele cha PtP (topolojia ya link za redio)
-- ---------------------------------------------------------------------
-- UAMUZI WA MTUMIAJI, 2026-12-09: dhana tunayohitaji ni PPPoE -
-- wateja wa kudumu - siyo topolojia ya link kati ya site. PtP
-- iliondolewa kabisa na PPPoE ikajengwa mahali pake.
--
-- Hakuna data inayopotea: jedwali zote za PtP kwenye production
-- zilikuwa TUPU (node 0, link 0). Hakuna reseller aliyewahi kuzitumia.
--
-- KINACHOBAKI (kwa makusudi): kazi ya ULINZI WA KUANDIKA -
-- router_safety.php na router_config_backups. Hiyo haikuwa ya PtP;
-- ni ulinzi wa router kwa ujumla, na PPPoE ndiyo njia ya KWANZA
-- inayoandika kwenye router, hivyo inaihitaji ZAIDI.
--
-- Mpangilio wa kufuta unafuata FK: watoto kwanza.
-- =====================================================================

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS site_internet;
DROP TABLE IF EXISTS ptp_ospf;
DROP TABLE IF EXISTS site_queues;
DROP TABLE IF EXISTS ptp_permissions;
DROP TABLE IF EXISTS transit_networks;
DROP TABLE IF EXISTS link_metrics;
DROP TABLE IF EXISTS ptp_links;
DROP TABLE IF EXISTS network_events;
DROP TABLE IF EXISTS ip_allocations;
DROP TABLE IF EXISTS ip_pools;
DROP TABLE IF EXISTS network_nodes;
DROP TABLE IF EXISTS router_endpoints;
DROP TABLE IF EXISTS config_backups;   -- imerithiwa na router_config_backups
DROP TABLE IF EXISTS sites;

SET FOREIGN_KEY_CHECKS = 1;
