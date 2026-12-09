-- =====================================================================
-- 2026-12-09_pppoe_foundation.sql
-- PPPoE: wateja wa kudumu (siyo voucher za hotspot)
-- ---------------------------------------------------------------------
-- DHANA (kutoka kitonga, billing/models.py):
--
--   ppp_profiles  = kiwango cha kasi kinachotekelezwa na router
--                   (/ppp/profile). Kinaelezea rate-limit, pool ya IP,
--                   DNS. Hiki NDICHO router inachokijua.
--
--   ppp_plans     = KIFURUSHI anachonunua mteja. Bei, mzunguko wa
--                   malipo, kikomo cha data, bei ya ofa. Router
--                   HAIKIJUI kabisa - ni cha kibiashara tu.
--
--   ppp_customers = MTEJA mwenyewe (/ppp/secret). Jina la kuingia,
--                   nenosiri, simu, anwani, paid_until, hali.
--
--   ppp_payments  = malipo. Kila moja huongeza siku kwenye paid_until.
--
-- KWA NINI profile NA plan ni vitu VIWILI:
-- Profile ni kile router inachotekeleza; plan ni kile mteja ananunua.
-- Plan NYINGI zinaweza kutumia profile MOJA - kiwango kilekile cha
-- 10 Mbps kikiuzwa kwa mwezi, robo mwaka na mwaka kwa bei tofauti.
-- Vikichanganywa, kubadilisha bei kungebadilisha kasi ya kila mteja.
--
-- TOFAUTI KUBWA NA VOUCHER ZILIZOPO:
-- Voucher huzaliwa upya kila malipo. PPPoE HAIZAI upya - malipo
-- HUONGEZA siku kwenye akaunti ileile, na kama mteja bado ana siku
-- zilizobaki, zinaongezwa JUU ya zilizopo, siyo kuanzia leo.
--
-- Mteja ameunganishwa na ROUTER (mikrotik_configs), siyo na site.
-- =====================================================================

-- ── 1. Profile: kiwango cha kasi kwenye router ──
CREATE TABLE IF NOT EXISTS ppp_profiles (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    router_id       INT NOT NULL,
    jina            VARCHAR(100) NOT NULL COMMENT 'jina la /ppp/profile kwenye router',
    rate_limit      VARCHAR(100) NULL COMMENT 'mfano 5M/10M (upload/download)',
    local_address   VARCHAR(45)  NULL COMMENT 'IP ya router kwenye tunnel',
    remote_address  VARCHAR(100) NULL COMMENT 'jina la pool au IP ya kudumu',
    dns_server      VARCHAR(255) NULL,
    address_pool    VARCHAR(100) NULL,
    bei_ya_mwezi    DECIMAL(12,2) NOT NULL DEFAULT 0,
    imewashwa       TINYINT(1) NOT NULL DEFAULT 1,
    imesawazishwa   TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'imeshaandikwa kwenye router?',
    mikrotik_id     VARCHAR(50) NULL COMMENT '.id kwenye router',
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_profile (user_id, router_id, jina),
    KEY idx_profile_router (router_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 2. Plan: kifurushi cha kibiashara ──
CREATE TABLE IF NOT EXISTS ppp_plans (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL,
    profile_id      INT NOT NULL,
    jina            VARCHAR(150) NOT NULL,
    maelezo         TEXT NULL,
    bei             DECIMAL(12,2) NOT NULL,
    bei_ya_ofa      DECIMAL(12,2) NULL COMMENT 'NULL = hakuna ofa',
    lebo_ya_ofa     VARCHAR(50) NULL,
    mzunguko        ENUM('daily','weekly','monthly','quarterly','biannual','annual','custom')
                    NOT NULL DEFAULT 'monthly',
    siku            INT NOT NULL DEFAULT 30 COMMENT 'siku zinazotolewa; custom pekee ndiyo huru',
    kikomo_gb       DECIMAL(10,2) NULL COMMENT 'NULL = bila kikomo',
    kasi_download   VARCHAR(20) NULL COMMENT 'maandishi ya kuonyesha, mf. 10 Mbps',
    kasi_upload     VARCHAR(20) NULL,
    mpangilio       INT NOT NULL DEFAULT 0,
    ni_maarufu      TINYINT(1) NOT NULL DEFAULT 0,
    imewashwa       TINYINT(1) NOT NULL DEFAULT 1,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_plan_user (user_id),
    KEY idx_plan_profile (profile_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 3. Mteja ──
CREATE TABLE IF NOT EXISTS ppp_customers (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    user_id         INT NOT NULL COMMENT 'reseller mmiliki',
    router_id       INT NOT NULL,
    profile_id      INT NOT NULL,
    plan_id         INT NULL,
    username        VARCHAR(100) NOT NULL COMMENT 'jina la kuingia la PPPoE',
    password_enc    VARBINARY(512) NOT NULL COMMENT 'IMEFICHWA - ona mt_encrypt()',
    service         VARCHAR(50) NOT NULL DEFAULT 'pppoe',
    jina_kamili     VARCHAR(200) NULL,
    simu            VARCHAR(20)  NULL,
    barua_pepe      VARCHAR(190) NULL,
    anwani          TEXT NULL COMMENT 'mahali alipo, maandishi huru',
    static_ip       VARCHAR(45)  NULL,
    mac_address     VARCHAR(17)  NULL COMMENT 'caller-id; si lazima',
    bei_maalum      DECIMAL(12,2) NULL COMMENT 'ikiwekwa, inashinda bei ya plan',
    paid_until      DATETIME NULL COMMENT 'NULL = haina mwisho',
    malipo_ya_mwisho_tarehe DATETIME NULL,
    malipo_ya_mwisho_kiasi  DECIMAL(12,2) NULL,
    hali            ENUM('active','suspended','disabled','expired') NOT NULL DEFAULT 'active',
    maelezo         TEXT NULL,
    imesawazishwa   TINYINT(1) NOT NULL DEFAULT 0,
    mikrotik_id     VARCHAR(50) NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_cust (user_id, router_id, username),
    KEY idx_cust_hali (hali, paid_until),
    KEY idx_cust_router (router_id),
    KEY idx_cust_simu (simu)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 4. Malipo ──
-- order_reference ni UNIQUE: lango moja la malipo = malipo MOJA.
-- Hili ndilo somo la Snippe kutumia tena reference ileile.
CREATE TABLE IF NOT EXISTS ppp_payments (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    user_id            INT NOT NULL,
    customer_id        INT NOT NULL,
    kiasi              DECIMAL(12,2) NOT NULL,
    simu               VARCHAR(20) NOT NULL,
    order_reference    VARCHAR(100) NOT NULL,
    payment_reference  VARCHAR(100) NULL COMMENT 'kutoka Snippe',
    njia               VARCHAR(50) NOT NULL DEFAULT 'snippe',
    hali               ENUM('pending','completed','failed','expired') NOT NULL DEFAULT 'pending',
    siku               INT NOT NULL DEFAULT 30 COMMENT 'siku yanayolipia',
    paid_until_kabla   DATETIME NULL COMMENT 'ilikuwaje kabla - kwa ukaguzi',
    paid_until_baada   DATETIME NULL,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at       DATETIME NULL,
    UNIQUE KEY uq_order_ref (order_reference),
    KEY idx_pay_customer (customer_id, created_at),
    KEY idx_pay_hali (hali)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── 5. Backup za config, sasa kwa ROUTER (siyo endpoint ya PtP) ──
CREATE TABLE IF NOT EXISTS router_config_backups (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL,
    router_id    INT NOT NULL,
    taken_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    chanzo       VARCHAR(32) NOT NULL DEFAULT 'manual',
    mistari      INT NOT NULL,
    sha256       CHAR(64) NOT NULL,
    config_text  MEDIUMTEXT NOT NULL,
    KEY idx_bk_router (router_id, taken_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
