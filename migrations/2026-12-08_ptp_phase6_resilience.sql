-- =====================================================================
-- 2026-12-08_ptp_phase6_resilience.sql
-- Hatua ya 6: OSPF, failover, intaneti mbadala ya site
-- ---------------------------------------------------------------------
-- §6-B inaagiza mpangilio: "local backup second, since it needs route
-- preference and health-triggered failover; OSPF only if the topology
-- stops being a tree."
--
-- Kwa hiyo OSPF HAIWASHWI kila mahali. Kwenye MTI, OSPF hainunui
-- chochote: hakuna njia mbadala ya kuhamia. Inakuwa na maana PALE
-- TU topology inapoacha kuwa mti - yaani kuna njia ya ziada.
--
-- NA HAPA NDIPO SHERIA YA HATUA YA 4 INAPOFAFANULIWA:
-- Hatua ya 4 inakataa KILA mzunguko kama "critical". Sababu ilikuwa
-- sahihi kwa mzunguko wa L2 (bridge): broadcast storm inaua mtandao
-- mzima. LAKINI njia ya ziada iliyo-ROUTED (kila link ina /30 yake)
-- SIYO mzunguko wa L2 hata kidogo - hakuna flooding, na OSPF ndiyo
-- inayoisimamia. Hiyo ndiyo failover yenyewe.
--
-- Kwa hiyo baada ya hatua hii, mzunguko ni:
--   • CRITICAL  - kama link yoyote ndani yake haina transit /30,
--                 au node zake hazina OSPF (bado ni bridge loop)
--   • INAKUBALIKA - kama link ZOTE zina /30 NA pande zote zina OSPF
--
-- HAKUNA ANDIKO KWENYE ROUTER kwenye hatua hii pia.
-- =====================================================================

-- ── 1. Gharama ya OSPF kwa kila link ──
-- NULL = ihesabiwe kutoka expected_mbps (ref 100 Mbps, kama RouterOS).
SET @ipo := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'ptp_links'
                AND column_name = 'ospf_cost');
SET @sql := IF(@ipo = 0,
    "ALTER TABLE ptp_links ADD COLUMN ospf_cost INT NULL AFTER expected_mbps",
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ── 2. OSPF kwa kila node ──
-- router_id HAIHIFADHIWI hapa: inatokana na anwani ya mgmt /32
-- iliyotengwa kwenye ip_allocations (aina 'site_mgmt'). Kuihifadhi
-- mara mbili kungeruhusu zikatofautiana, na router-id mbili
-- zinazofanana huvunja OSPF kimyakimya.
CREATE TABLE IF NOT EXISTS ptp_ospf (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT        NOT NULL,
    node_id    INT        NOT NULL,
    imewashwa  TINYINT(1) NOT NULL DEFAULT 0,
    area       VARCHAR(15) NOT NULL DEFAULT '0.0.0.0',   -- backbone
    created_at TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ospf_node (node_id),
    KEY idx_ospf_user (user_id),
    CONSTRAINT fk_ospf_user FOREIGN KEY (user_id) REFERENCES users(id)         ON DELETE CASCADE,
    CONSTRAINT fk_ospf_node FOREIGN KEY (node_id) REFERENCES network_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. Intaneti mbadala ya site ──
-- Njia ya kawaida ni kupitia hub. Hii ni ya DHARURA: distance kubwa
-- zaidi, hivyo inatumika PALE TU njia ya hub imekufa.
CREATE TABLE IF NOT EXISTS site_internet (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT         NOT NULL,
    node_id    INT         NOT NULL,
    gateway    VARCHAR(45) NOT NULL,              -- lango la ISP wa hapo
    interface  VARCHAR(64) NULL,                  -- hiari: interface ya ISP
    distance   TINYINT     NOT NULL DEFAULT 20,   -- LAZIMA iwe kubwa kuliko ya hub
    uchunguzi  VARCHAR(45) NULL,                  -- IP ya kupima afya (mf. 8.8.8.8)
    imewashwa  TINYINT(1)  NOT NULL DEFAULT 1,
    created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_internet_node (node_id),
    KEY idx_internet_user (user_id),
    CONSTRAINT fk_int_user FOREIGN KEY (user_id) REFERENCES users(id)         ON DELETE CASCADE,
    CONSTRAINT fk_int_node FOREIGN KEY (node_id) REFERENCES network_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
