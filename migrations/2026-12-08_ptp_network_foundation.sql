-- ============================================================
-- 2026-12-08_ptp_network_foundation.sql
-- Msingi wa usimamizi wa mtandao wa Point-to-Point (PtP).
--
-- AWAMU YA 1 PEKEE: hii ni MODELI ya data tu. Hakuna kitu kwenye
-- awamu hii kinachoandika kwenye router. Kuandika kwenye router
-- kunakuja Awamu ya 3, na LAZIMA config_backups + config_revisions
-- ziwe tayari kwanza - router ya mbali iliyoharibiwa na write mbovu
-- inahitaji safari ya kimwili kwenda kuirekebisha.
--
-- MAAMUZI MAWILI YALIYOTHIBITISHWA (2026-12-08):
--   1. Address space inaweza kupangwa upya.
--   2. TUNNEL MOJA KWA HUB PEKEE - siyo tunnel kwa kila router.
--      Router za sites za mbali zinafikiwa kwa NJIA (route) kupitia
--      hub, siyo kwa tunnel yao wenyewe.
--
-- KWA NINI jedwali jipya la `router_endpoints` badala ya kutumia
-- `mikrotik_configs`:
--   `mikrotik_configs` NDIYO kipimo cha malipo. countUserRouters()
--   (mikrotik_helper.php:128) inahesabu mistari yake, na
--   my_mikrotiks.php:101 inalinganisha na subscription_plans.max_routers.
--   tech5g-provision-peer inatumia kikomo HICHO HICHO tena kwa tunnels.
--   Kwa hiyo kama endpoint za PtP zingewekwa humo, reseller mwenye
--   sites 50 angetumia quota ~50-100 na angelazimika kufanya upgrade
--   ya plan ili kumiliki backhaul yake mwenyewe. Hilo ndilo
--   hasa linalozuiwa na sharti "PtP links must not become billable".
--   Hivyo: endpoint za miundombinu zinakaa hapa, na zina bendera
--   `is_infrastructure` ili zisihesabiwe kamwe.
--
-- UTENGANO WA WAMILIKI (tenant isolation): mfumo huu wa zamani
-- hauna row-level security. Ulinzi ni `user_id` kwenye KILA query.
-- Hivyo jedwali LOTE hapa yana user_id, na kila query mpya LAZIMA
-- iwe na `AND user_id = ?`. Kukosa hilo ni kuvujisha data ya
-- reseller mwingine kimya kimya.
--
-- Kuitumia:
--   mysql -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" < .../2026-12-08_ptp_network_foundation.sql
-- Salama kuiendesha zaidi ya mara moja (CREATE TABLE IF NOT EXISTS,
-- na INSERT za pools zinatumia INSERT IGNORE).
--
-- HAKUNA TRIGGER hapa kwa makusudi: user wa database hana ruhusa ya
-- CREATE TRIGGER (ERROR 1419), na migration ikikwama kwenye trigger
-- inaacha zilizobaki bila kutekelezwa kimya kimya.
-- HAKUNA `ADD COLUMN IF NOT EXISTS` kwa makusudi: ni syntax ya
-- MariaDB pekee na MySQL 8 inaikataa.
-- ============================================================

-- ── 1. SITES: eneo la kimwili. Kiwango kipya JUU ya router. ──
-- Mfumo wa zamani hauna dhana ya "site" kabisa; router MOJA ilikuwa
-- ndiyo site. PtP inahitaji sites nyingi chini ya hub moja.
CREATE TABLE IF NOT EXISTS sites (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT          NOT NULL,              -- reseller mmiliki
    jina            VARCHAR(160) NOT NULL,
    eneo            VARCHAR(255) NULL,                  -- maelezo ya mahali
    latitudo        DECIMAL(10,7) NULL,
    longitudo       DECIMAL(10,7) NULL,
    status          ENUM('active','planned','suspended') NOT NULL DEFAULT 'planned',
    created_at      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_site_user (user_id),
    CONSTRAINT fk_site_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 2. ROUTER ENDPOINTS: router za miundombinu (SIYO za malipo) ──
-- is_infrastructure = 1 inamaanisha: HAIHESABIWI kwenye max_routers,
-- HAIPEWI tunnel yake, na HAIONEKANI kwenye kurasa za mapato.
CREATE TABLE IF NOT EXISTS router_endpoints (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    user_id            INT          NOT NULL,
    site_id            INT          NULL,
    jina               VARCHAR(120) NOT NULL,
    vendor             VARCHAR(24)  NOT NULL DEFAULT 'mikrotik',
    mgmt_ip            VARCHAR(45)  NULL,               -- anwani ya kusimamia
    api_port           INT          NOT NULL DEFAULT 8728,
    api_user           VARCHAR(50)  NULL,
    api_pass           VARCHAR(255) NULL,               -- AES-256-GCM (mt_encrypt)
    routeros_version   VARCHAR(32)  NULL,               -- inajazwa na poll ya kusoma
    is_infrastructure  TINYINT(1)   NOT NULL DEFAULT 1, -- 1 = HAILIPIWI
    billable_router_id INT          NULL,               -- kama hii NDIYO router ya hotspot
    created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ep_user (user_id),
    KEY idx_ep_site (site_id),
    KEY idx_ep_billable (is_infrastructure, user_id),
    CONSTRAINT fk_ep_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_ep_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. NETWORK NODES: nafasi ya kila site kwenye topology ──
-- TUNNEL MOJA KWA HUB: `wg_peer_id` inajazwa kwa hub PEKEE.
-- Node za 'relay'/'edge' zinaachwa NULL na zinafikiwa kupitia
-- `reached_via_node_id` (route kupitia hub), siyo tunnel yao.
CREATE TABLE IF NOT EXISTS network_nodes (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    user_id             INT          NOT NULL,
    site_id             INT          NOT NULL,
    endpoint_id         INT          NULL,
    node_role           ENUM('hub','relay','edge') NOT NULL DEFAULT 'edge',
    wg_peer_id          INT          NULL,   -- hub PEKEE; LAZIMA NULL kwa relay/edge
    reached_via_node_id INT          NULL,   -- hub inayotumika kuifikia
    created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_node_site (site_id),
    KEY idx_node_user (user_id),
    KEY idx_node_role (user_id, node_role),
    CONSTRAINT fk_node_user     FOREIGN KEY (user_id)     REFERENCES users(id)            ON DELETE CASCADE,
    CONSTRAINT fk_node_site     FOREIGN KEY (site_id)     REFERENCES sites(id)            ON DELETE CASCADE,
    CONSTRAINT fk_node_endpoint FOREIGN KEY (endpoint_id) REFERENCES router_endpoints(id) ON DELETE SET NULL,
    CONSTRAINT fk_node_wgpeer   FOREIGN KEY (wg_peer_id)  REFERENCES wg_peers(id)         ON DELETE SET NULL,
    CONSTRAINT fk_node_via      FOREIGN KEY (reached_via_node_id) REFERENCES network_nodes(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 4. PtP LINKS ──
CREATE TABLE IF NOT EXISTS ptp_links (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT          NOT NULL,
    jina           VARCHAR(160) NOT NULL,
    a_node_id      INT          NOT NULL,
    b_node_id      INT          NOT NULL,
    link_type      ENUM('wireless','ethernet','fiber') NOT NULL DEFAULT 'wireless',
    frequency_mhz  INT          NULL,
    channel_width  INT          NULL,
    expected_mbps  INT          NULL,
    distance_km    DECIMAL(6,2) NULL,
    status         ENUM('up','down','degraded','planned','unknown') NOT NULL DEFAULT 'planned',
    last_state_at  DATETIME     NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_link_user (user_id),
    KEY idx_link_nodes (a_node_id, b_node_id),
    CONSTRAINT fk_link_user FOREIGN KEY (user_id)   REFERENCES users(id)         ON DELETE CASCADE,
    CONSTRAINT fk_link_a    FOREIGN KEY (a_node_id) REFERENCES network_nodes(id) ON DELETE CASCADE,
    CONSTRAINT fk_link_b    FOREIGN KEY (b_node_id) REFERENCES network_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 5. IPAM: pools + allocations ──
-- `purpose`: wg_tunnel = anwani za tunnel za hub (10.60.0.0/24, ILIYOPO)
--            node_mgmt = anwani za kusimamia router za mbali
--            transit   = /30 za kila PtP link
CREATE TABLE IF NOT EXISTS ip_pools (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT          NULL,      -- NULL = pool ya mfumo wote
    jina        VARCHAR(120) NOT NULL,
    cidr        VARCHAR(45)  NOT NULL,
    purpose     ENUM('wg_tunnel','node_mgmt','transit','customer') NOT NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pool_cidr (cidr),
    KEY idx_pool_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- UNIQUE KEY kwenye cidr ndiyo inayozuia anwani ile ile kutolewa mara
-- mbili. Hii ni mbinu ile ile ya tech5g-provision-peer, lakini hapo
-- flock ndiyo ilinda; hapa database ndiyo inalinda.
CREATE TABLE IF NOT EXISTS ip_allocations (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    pool_id        INT          NOT NULL,
    user_id        INT          NOT NULL,
    cidr           VARCHAR(45)  NOT NULL,
    assigned_type  ENUM('node','link','hub_tunnel') NOT NULL,
    assigned_id    INT          NOT NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    released_at    DATETIME     NULL,
    UNIQUE KEY uq_alloc_cidr (cidr),
    KEY idx_alloc_pool (pool_id),
    KEY idx_alloc_user (user_id),
    KEY idx_alloc_target (assigned_type, assigned_id),
    CONSTRAINT fk_alloc_pool FOREIGN KEY (pool_id) REFERENCES ip_pools(id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_user FOREIGN KEY (user_id) REFERENCES users(id)    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 6. TRANSIT NETWORKS: /30 ya kila link ──
CREATE TABLE IF NOT EXISTS transit_networks (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT         NOT NULL,
    link_id    INT         NOT NULL,
    cidr       VARCHAR(45) NOT NULL,
    a_address  VARCHAR(45) NOT NULL,
    b_address  VARCHAR(45) NOT NULL,
    created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_transit_link (link_id),
    UNIQUE KEY uq_transit_cidr (cidr),
    KEY idx_transit_user (user_id),
    CONSTRAINT fk_transit_user FOREIGN KEY (user_id) REFERENCES users(id)     ON DELETE CASCADE,
    CONSTRAINT fk_transit_link FOREIGN KEY (link_id) REFERENCES ptp_links(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 7. LINK METRICS: historia ya ubora wa link ──
-- MUHIMU KUHUSU UKUBWA: router_health inahifadhi mstari MMOJA kwa router
-- na kuuandika upya - hakuna historia. PtP inahitaji historia.
-- Kwa sites 50 x endpoint 2 x kila dakika 5 = ~2.9M mistari kwa mwaka
-- kwa reseller MMOJA. Hivyo:
--   - PRIMARY KEY ni (link_id, bucket_start): hakuna id ya ziada
--   - bucket_start ni dakika 5 zilizokamilika, siyo muda kamili
--   - LAZIMA kuwe na kazi ya kufuta/kukusanya ya zamani (retention)
--     kabla ya kuwasha polling kwa kiwango kikubwa.
CREATE TABLE IF NOT EXISTS link_metrics (
    link_id      INT         NOT NULL,
    bucket_start DATETIME    NOT NULL,
    tx_mbps      DECIMAL(8,2) NULL,
    rx_mbps      DECIMAL(8,2) NULL,
    signal_dbm   SMALLINT    NULL,
    ccq          TINYINT     NULL,
    latency_ms   DECIMAL(7,2) NULL,
    loss_pct     DECIMAL(5,2) NULL,
    PRIMARY KEY (link_id, bucket_start),
    CONSTRAINT fk_metric_link FOREIGN KEY (link_id) REFERENCES ptp_links(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 8. NETWORK EVENTS ──
-- error_logs ipo na inatumika, lakini ni ya makosa ya programu.
-- Matukio ya mtandao (link imeanguka, imerudi) yanahitaji
-- kukubaliwa (acknowledge) na mtu, hivyo jedwali lake.
CREATE TABLE IF NOT EXISTS network_events (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT          NOT NULL,
    link_id         INT          NULL,
    node_id         INT          NULL,
    severity        ENUM('info','warning','critical') NOT NULL DEFAULT 'info',
    kind            VARCHAR(60)  NOT NULL,
    detail          TEXT         NULL,
    occurred_at     DATETIME     NOT NULL,
    acknowledged_at DATETIME     NULL,
    KEY idx_event_user (user_id, occurred_at),
    KEY idx_event_open (user_id, acknowledged_at),
    CONSTRAINT fk_event_user FOREIGN KEY (user_id) REFERENCES users(id)         ON DELETE CASCADE,
    CONSTRAINT fk_event_link FOREIGN KEY (link_id) REFERENCES ptp_links(id)     ON DELETE SET NULL,
    CONSTRAINT fk_event_node FOREIGN KEY (node_id) REFERENCES network_nodes(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 9. MPANGO WA ANWANI (ulioidhinishwa 2026-12-08) ──
-- 10.60.0.0/24  tunnel za hub. HAIBADILIKI - peers 26 zilizopo
--               zinaendelea kufanya kazi. Kwa tunnel moja kwa hub,
--               /24 inatosha hub 253; hakuna sababu ya kuihamisha.
-- 10.64.0.0/12  nafasi ya chini ya hub. Kila hub inapata /22:
--                 x.x.0.0/24  -> mgmt ya node za mbali
--                 x.x.1.0/24  -> /30 za transit (link 63)
--                 x.x.2.0/23  -> akiba
--               /12 inatoa hub 1,024 - mara 4 ya kikomo cha tunnel,
--               hivyo tunnel ndiyo kikomo, siyo anwani.
INSERT IGNORE INTO ip_pools (user_id, jina, cidr, purpose) VALUES
    (NULL, 'Hub tunnels (wg1)',        '10.60.0.0/24', 'wg_tunnel'),
    (NULL, 'Downstream site space',    '10.64.0.0/12', 'node_mgmt');
