-- =====================================================================
-- 2026-12-08_ptp_phase5_policy.sql
-- Hatua ya 5: sera (bandwidth queues + ruhusa za mtandao)
-- ---------------------------------------------------------------------
-- §13.4: "Role model is two-valued (admin/user), so 'may manage PtP'
-- cannot be expressed today. Needed before resellers self-provision."
--
-- MUHIMU KUHUSU KUTOBADILISHA TABIA ILIYOPO:
-- Leo kila mtumiaji aliyeingia ana uwezo KAMILI wa PtP kwenye data
-- YAKE (ptp_topology.php haikagui role hata kidogo - $is_admin
-- inahesabiwa lakini haitumiki popote).
--
-- Jedwali hili HALIBADILISHI hilo. Lina MAAMUZI YA WAZI pekee; pale
-- hakuna safu, chaguo-msingi la msimbo linatumika, nalo linalingana na
-- tabia ya leo. Kuhamia mfumo wa "kataa kwa chaguo-msingi" kungefunga
-- resellers 12 nje ya kazi yao usiku mmoja.
--
-- ISIPOKUWA MOJA, na ndiyo sababu ya hatua hii: `ptp_write`
-- (kuandika kwenye router) inakataliwa kwa chaguo-msingi KWA KILA
-- MTU, admin akiwemo. Lazima itolewe kwa uwazi.
--
-- HAKUNA ANDIKO KWENYE ROUTER kwenye hatua hii pia.
-- =====================================================================

-- ── 1. Ruhusa za PtP ──
-- `imeruhusiwa`: 1 = ruhusu, 0 = kataa. Safu ikikosekana, chaguo-msingi
-- la msimbo (PTP_RUHUSA_CHAGUO) linatumika.
CREATE TABLE IF NOT EXISTS ptp_permissions (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT         NOT NULL,
    ruhusa         VARCHAR(24) NOT NULL,   -- ptp_view|ptp_edit|ptp_ipam|ptp_backup|ptp_write
    imeruhusiwa    TINYINT(1)  NOT NULL,
    imetolewa_na   INT         NULL,       -- admin aliyeamua
    imetolewa_lini DATETIME    NOT NULL,
    maelezo        VARCHAR(255) NULL,      -- kwa nini - ukaguzi wa baadaye
    UNIQUE KEY uq_perm (user_id, ruhusa),
    KEY idx_perm_user (user_id),
    CONSTRAINT fk_perm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 2. Bandwidth queues kwa kila site ──
-- Kikomo cha site NZIMA (aggregate), siyo cha mteja mmoja mmoja.
-- Queue za wateja binafsi ziko kwenye hotspot ya router, siyo hapa.
CREATE TABLE IF NOT EXISTS site_queues (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT        NOT NULL,
    node_id        INT        NOT NULL,
    download_mbps  INT        NOT NULL,
    upload_mbps    INT        NOT NULL,
    priority       TINYINT    NOT NULL DEFAULT 8,   -- RouterOS: 1 (juu) .. 8 (chini)
    imewashwa      TINYINT(1) NOT NULL DEFAULT 1,
    created_at     TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_queue_node (node_id),
    KEY idx_queue_user (user_id),
    CONSTRAINT fk_queue_user FOREIGN KEY (user_id) REFERENCES users(id)         ON DELETE CASCADE,
    CONSTRAINT fk_queue_node FOREIGN KEY (node_id) REFERENCES network_nodes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
