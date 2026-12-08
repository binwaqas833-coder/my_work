-- =====================================================================
-- 2026-12-08_ptp_phase3_ipam.sql
-- Kufungua njia ya ROUTING YA SITE NYINGI + msingi wa backup
-- ---------------------------------------------------------------------
-- ── TATIZO LILILOKUWA LINAZUIA ──
-- LAN za wateja zote ni `192.168.x` kwa template. Hub ikiwa lango,
-- site mbili zenye `192.168.1.0/24` zinagongana - hub haiwezi kujua
-- ipi ni ipi, na route moja inaua nyingine.
--
-- ── KWA NINI SIYO KUBWA KAMA ILIVYOONEKANA ──
-- Uamuzi wa 2026-12-08 (§6-B ya ripoti): **lango SIYO VPS**. Trafiki ya
-- wateja inatoka kwenye intaneti YA HUB, siyo kupitia VPS. Hivyo:
--
--   • LAN za wateja HAZIHITAJI kufikiwa na VPS kabisa.
--   • Kwa hiyo HAZIINGII kwenye WireGuard AllowedIPs.
--   • /22 iliyokwishawekwa kwenye wg1 INABAKI ILIVYO - hakuna
--     kugusa WireGuard tena.
--
-- Zinahitaji kuwa za KIPEKEE ndani ya eneo la routing la hub PEKEE
-- (hub na site zake), kwa sababu hub ndiyo inayoroute kati yao.
--
-- ── MPANGO WA ANWANI ──
--   10.60.0.0/24   tunnel za hub            (ILIYOPO, haibadiliki)
--   10.64.0.0/12   MIUNDOMBINU kwa kila hub /22  (ILIYOPO, iko kwenye
--                  AllowedIPs) -> x.x.0.0/24 mgmt, x.x.1.0/24 transit
--   10.128.0.0/9   LAN ZA WATEJA kwa kila hub /18  (MPYA, HAIKO kwenye
--                  AllowedIPs kwa makusudi)
--
-- /18 kwa hub = /24 sitini na nne = site 64 kwa kila hub. Lengo ni 50.
--
-- Index ya hub inatokana na octet ya tunnel (i = octet - 2). Octet
-- hizo ni za KIPEKEE KIDUNIA kwenye wg1, hivyo block za hub
-- haziwezi kugongana hata kati ya reseller tofauti. Ndiyo maana
-- `uq_alloc_cidr` ya kipekee kidunia ni sahihi hapa, siyo kali mno.
--
-- MySQL 8: ALTER kwa PREPARE baada ya kukagua information_schema.
-- HAKUNA `IF NOT EXISTS` (ya MariaDB) wala CREATE TRIGGER (ERROR 1419).
-- =====================================================================

-- ── 1. assigned_type: ongeza aina za site ──
SET @ipo := (SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE()
                AND table_name   = 'ip_allocations'
                AND column_name  = 'assigned_type'
                AND column_type LIKE '%site_lan%');
SET @sql := IF(@ipo = 0,
    "ALTER TABLE ip_allocations
       MODIFY COLUMN assigned_type
       ENUM('node','link','hub_tunnel','site_lan','site_mgmt') NOT NULL",
    'DO 0');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ── 2. Pool ya LAN za wateja ──
-- INSERT IGNORE + uq_pool_cidr = salama kuiendesha mara nyingi.
INSERT IGNORE INTO ip_pools (user_id, jina, cidr, purpose) VALUES
    (NULL, 'Customer LANs (per-hub /18)', '10.128.0.0/9', 'customer');

-- ── 3. BACKUP ZA CONFIG (lango la Hatua ya 3) ──
-- HAKUNA ANDIKO kwenye router litakaloruhusiwa kabla jedwali hili
-- lifanye kazi. Router za PtP ziko kwenye site za mbali nyuma ya link
-- ya wireless; andiko baya linakata link, na kurejesha kunahitaji
-- KWENDA KWA MIGUU. Kwa hiyo: backup kwanza, ndipo kuandika.
--
-- Backup inachukuliwa kwa `/export` - ambayo ni KUSOMA: inarudisha
-- config kama maandishi, HAITENGENEZI faili kwenye router.
-- (`/system/backup/save` INGETENGENEZA faili - hiyo ni andiko, na
--  ndiyo maana HAITUMIKI hapa.)
CREATE TABLE IF NOT EXISTS config_backups (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT          NOT NULL,
    endpoint_id  INT          NOT NULL,
    taken_at     DATETIME     NOT NULL,
    chanzo       ENUM('manual','pre_change','scheduled') NOT NULL DEFAULT 'manual',
    ros_version  VARCHAR(32)  NULL,
    identity     VARCHAR(120) NULL,
    mistari      INT          NOT NULL DEFAULT 0,   -- mistari ya config
    sha256       CHAR(64)     NOT NULL,             -- kugundua mabadiliko
    config_text  MEDIUMTEXT   NOT NULL,
    KEY idx_bk_user (user_id, taken_at),
    KEY idx_bk_endpoint (endpoint_id, taken_at),
    KEY idx_bk_hash (endpoint_id, sha256),
    CONSTRAINT fk_bk_user     FOREIGN KEY (user_id)     REFERENCES users(id)            ON DELETE CASCADE,
    CONSTRAINT fk_bk_endpoint FOREIGN KEY (endpoint_id) REFERENCES router_endpoints(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
