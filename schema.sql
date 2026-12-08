-- ============================================================
-- schema_unified.sql — Muundo WA PAMOJA wa database (login_signup)
-- Hii ni MUUNGANO wa schema.sql (GitHub) + login_signup.sql (live/production)
-- HAINA DATA — muundo (structure) tu, kwa install mpya au kulinganisha.
--
-- Live DB ilikuwa "mbele zaidi" kuliko schema.sql ya GitHub - schema hii
-- imechukua muundo wa LIVE kama chanzo cha ukweli kwa kila jedwali, kisha
-- imeongeza baadhi ya FOREIGN KEY ambazo live DB bado haina (zimewekwa
-- alama "NDIO ZIADA" hapo chini) ili kulinda uadilifu wa data siku zijazo.
--
-- MABADILIKO MAKUBWA kulinganisha na schema.sql ya zamani (GitHub):
--   • users: + subscription_status, subscription_expires,
--            last_active_router_id, balance
--   • mikrotik_configs: + router_label; user_id SIYO UNIQUE tena
--            (reseller mmoja anaweza kuwa na routers kadhaa)
--   • tariffs / vouchers: + router_id (bei na vocha sasa ni per-router)
--   • JEDWALI MAPYA (yalikuwa hayapo kwenye schema.sql ya GitHub):
--            payout_requests, subscriptions, subscription_plans, error_logs
--
-- Kuitumia (terminal):
--   mysql -u root < schema_unified.sql
--
-- Kutengeneza admin wa kwanza (baada ya kuinstall PHP):
--   php -r "echo password_hash('WEKA_PASSWORD_HAPA', PASSWORD_DEFAULT), PHP_EOL;"
--   kisha:
--   INSERT INTO users (username, email, phone, password, status, role, email_verified)
--   VALUES ('admin', 'wewe@mfano.com', '07XXXXXXXX', '<hash_hapo_juu>', 'approved', 'admin', 1);
--
--   MUHIMU: email_verified LAZIMA iwe 1. Default ni 0, na mtumiaji asiye-
--   thibitishwa hawezi kuingia - ungejifungia nje ukiiacha.
-- ============================================================

CREATE DATABASE IF NOT EXISTS login_signup CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE login_signup;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS transaction_disputes;
DROP TABLE IF EXISTS recovery_receipts;
DROP TABLE IF EXISTS recovery_waivers;
DROP TABLE IF EXISTS recovery_claims;
DROP TABLE IF EXISTS manual_payment_recoveries;
DROP TABLE IF EXISTS gateway_payment_claims;
DROP TABLE IF EXISTS wg_peers;
DROP TABLE IF EXISTS router_health;
DROP TABLE IF EXISTS error_logs;
DROP TABLE IF EXISTS voucher_attempts;
DROP TABLE IF EXISTS payout_requests;
DROP TABLE IF EXISTS payment_transactions;
DROP TABLE IF EXISTS active_users;
DROP TABLE IF EXISTS access_points;
DROP TABLE IF EXISTS vouchers;
DROP TABLE IF EXISTS tariffs;
DROP TABLE IF EXISTS subscriptions;
DROP TABLE IF EXISTS subscription_plans;
DROP TABLE IF EXISTS mikrotik_configs;
DROP TABLE IF EXISTS users;

SET FOREIGN_KEY_CHECKS = 1;

-- ── WATUMIAJI (admin + resellers) ──
CREATE TABLE users (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    username                VARCHAR(100) NOT NULL UNIQUE,
    email                   VARCHAR(100) NULL,
    -- ── Uthibitisho wa barua pepe kwa OTP (otp_helper.php) ──
    -- OTP HAIHIFADHIWI WAZI: tunahifadhi hash (password_hash) tu, ili
    -- database ikivuja code zilizopo zisiweze kutumika.
    email_verified          TINYINT(1)   NOT NULL DEFAULT 0,
    otp_hash                VARCHAR(255) NULL,       -- hash ya code; NULL = hakuna inayosubiri
    otp_expires_at          DATETIME     NULL,
    otp_attempts            TINYINT      NOT NULL DEFAULT 0,  -- kuzuia kubahatisha code
    otp_sent_at             DATETIME     NULL,       -- kuzuia "Tuma tena" bila kikomo
    otp_sends_hour          TINYINT      NOT NULL DEFAULT 0,  -- rate limit ya saa moja
    otp_window_start        DATETIME     NULL,
    phone                   VARCHAR(20)  NULL,
    password                VARCHAR(255) NOT NULL,
    pending_password        VARCHAR(255) NULL,       -- password mpya inayosubiri admin a-approve (reset flow)
    parent_admin_id         INT NULL,                -- reseller huyu ni wa admin gani (hierarchy)
    role                    ENUM('user','admin') NOT NULL DEFAULT 'user',
    status                  ENUM('pending','approved','pending_reset') NOT NULL DEFAULT 'pending',
    subscription_status     ENUM('trial','active','grace','expired') NOT NULL DEFAULT 'trial',
    subscription_expires    DATETIME NULL,
    last_active_router_id   INT NULL,                -- router ya mwisho aliyoitumia (mikrotik_configs.router_id)
    alert_email             VARCHAR(150) NULL,        -- email ya kupokea alerts za station offline
    notify_station_offline  TINYINT(1)   NOT NULL DEFAULT 1,
    -- HAITUMIKI TANGU 2026-08-22. Salio la cash-out sasa linakokotolewa
    -- kwa kila router kutoka payment_transactions.net_amount kasoro maombi
    -- yaliyopo (balance_helper.php). Column imebaki kwa historia tu.
    balance                 DECIMAL(10,2) NOT NULL DEFAULT 0,
    created_at              TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_parent_admin (parent_admin_id),
    KEY fk_last_router (last_active_router_id),
    KEY idx_users_email (email)                      -- usajili huangalia email inayojirudia
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── ROUTER(S) ZA MIKROTIK ZA KILA RESELLER (reseller mmoja anaweza kuwa na routers kadhaa) ──
CREATE TABLE mikrotik_configs (
    router_id    INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL,
    router_label VARCHAR(100) NOT NULL DEFAULT 'Router Yangu',
    mikrotik_ip  VARCHAR(50)  NOT NULL,
    api_user     VARCHAR(50)  NOT NULL,
    api_pass     VARCHAR(100) NOT NULL,
    api_port     INT          NOT NULL DEFAULT 8728,
    allowed_ips  TEXT         NULL,                  -- whitelist (save_whitelist.php)
    -- Merchant anaweza kuzima "Jaribu Dakika 5 Bure" kwa router hii.
    -- Default 1 = imewashwa (tabia ya zamani isibadilike ghafla).
    trial_enabled TINYINT(1)  NOT NULL DEFAULT 1,
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── VIFURUSHI VYA SUBSCRIPTION (mipango ya malipo ya mfumo, siyo tariffs za hotspot) ──
CREATE TABLE subscription_plans (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    plan_name   VARCHAR(50)   NOT NULL,
    max_routers INT           NOT NULL,
    price       DECIMAL(10,2) NOT NULL,
    is_active   TINYINT(1)    NOT NULL DEFAULT 1,
    created_at  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── SUBSCRIPTION ZA KILA RESELLER (trial, active, grace, expired) ──
CREATE TABLE subscriptions (
    id                     INT AUTO_INCREMENT PRIMARY KEY,
    user_id                INT NOT NULL,
    plan_id                INT NULL,
    status                 ENUM('trial','pending_payment','active','grace','expired') NOT NULL DEFAULT 'trial',
    starts_at              DATETIME NOT NULL,
    expires_at             DATETIME NOT NULL,
    grace_until            DATETIME NULL,
    amount_paid            DECIMAL(10,2) NULL,
    payment_transaction_id VARCHAR(64) NULL,        -- SUB-... (external_id kwa gateway)
    gateway_uuid           VARCHAR(64) NULL,        -- reference ya Snippe (nakala)
    gateway_reference      VARCHAR(64) NULL,        -- reference ya Snippe (hali huulizwa kwa HII)
    created_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_user (user_id),
    KEY idx_status (status),
    KEY idx_plan_id (plan_id),
    KEY idx_gateway_uuid (gateway_uuid),
    KEY idx_gateway_reference (gateway_reference)    -- webhook hutafuta kwa hii
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── VIFURUSHI/BEI ZA KILA ROUTER (kila reseller-router ana bei zake) ──
CREATE TABLE tariffs (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL,
    router_id     INT NOT NULL,
    package_type  VARCHAR(50)   NOT NULL,             -- 'daily' | 'weekly' | 'monthly'
    price         DECIMAL(10,2) NOT NULL DEFAULT 0,
    duration_days INT           NOT NULL DEFAULT 1,
    speed         VARCHAR(100)  NULL,                 -- mfano '2M/2M' au '6 Mbps'
    profile_name  VARCHAR(50)   NOT NULL,              -- LAZIMA ifanane na hotspot user profile ya MikroTik
    created_at    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_router_package (router_id, package_type),
    KEY idx_user_id (user_id),
    KEY idx_router_id (router_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── VOCHA ──
CREATE TABLE vouchers (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NOT NULL,                    -- reseller mwenye vocha hii
    router_id        INT NOT NULL,                    -- router iliyotoa vocha hii
    phone            VARCHAR(20)  NOT NULL DEFAULT '',
    mac_address      VARCHAR(17)  NULL,
    voucher_code     VARCHAR(20)  NOT NULL DEFAULT 'N/A',
    package_type     ENUM('daily','weekly','monthly') NOT NULL,
    price            DECIMAL(10,2) NOT NULL DEFAULT 0,
    duration_days    INT          NOT NULL DEFAULT 1,
    mikrotik_profile VARCHAR(50)  NULL,
    status           ENUM('unused','used','expired','pending') NOT NULL DEFAULT 'unused',
    payment_method   VARCHAR(40)  NULL,                -- 'Vodacom (M-Pesa)', 'Bure', n.k.
    type             ENUM('paid','free') NOT NULL DEFAULT 'paid',
    mikrotik_synced  TINYINT(1)   NOT NULL DEFAULT 0,
    transaction_id   VARCHAR(50)  NULL,
    expiry_date      DATETIME     NULL,
    last_login_at    DATETIME     NULL,
    created_at       TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_code (user_id, voucher_code),
    KEY idx_phone (phone),
    KEY idx_router_id (router_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── ANTENA/ACCESS POINTS (kwa monitoring ya check_stations.php) ──
CREATE TABLE access_points (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    user_id             INT NOT NULL,
    jina_la_ap          VARCHAR(100) NOT NULL,
    ip_address          VARCHAR(45)  NOT NULL,
    eneo_ilipo          VARCHAR(255) NULL,
    tarehe_ya_kufungwa  DATE         NULL,
    status              ENUM('online','offline') NOT NULL DEFAULT 'offline',
    created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen           TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── WATUMIAJI WALIO ONLINE SASA (live sessions kwenye MikroTik) ──
CREATE TABLE active_users (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    phone        VARCHAR(20) NULL,
    package_type VARCHAR(20) NULL,
    ip_address   VARCHAR(20) NULL,
    mac_address  VARCHAR(17) NOT NULL,
    data_used    VARCHAR(20) NULL,
    status       VARCHAR(10) DEFAULT 'online',
    user_id      INT NULL,
    KEY idx_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── MALIPO (M-Pesa/Vodacom n.k.) ──
CREATE TABLE payment_transactions (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    user_id        INT NOT NULL,
    router_id      INT NULL,
    phone          VARCHAR(20)  NOT NULL,
    package_type   VARCHAR(100) NOT NULL,
    amount         DECIMAL(10,2) NOT NULL,          -- GROSS: alicholipa mteja kabla ya ada
    fee_percent    DECIMAL(6,3)  NOT NULL DEFAULT 3.800,  -- ada ya jukwaa (%)
    fee_amount     DECIMAL(10,2) NOT NULL DEFAULT 0.00,   -- ada halisi (imekokotolewa mara MOJA)
    net_amount     DECIMAL(10,2) NOT NULL DEFAULT 0.00,   -- anachomiliki mwenye router (gross - ada)
    transaction_id VARCHAR(64)  NOT NULL UNIQUE,   -- rejea YETU (external_id kwa gateway)
    gateway_uuid      VARCHAR(64) NULL,             -- reference ya Snippe (nakala)
    gateway_reference VARCHAR(64) NULL,             -- reference ya Snippe (hali huulizwa kwa HII)
    -- pending              = hatujui kama mteja amelipa (bado tunasubiri gateway)
    -- paid_pending_voucher = AMELIPA lakini vocha bado haijatoka (router chini
    --                        n.k.). Ni DENI: retry_pending_vouchers.php inajaribu
    --                        tena mpaka vocha itoke. Angalia payment_helper.php.
    -- completed            = amelipa NA amepata vocha
    -- failed               = HAKULIPA. Hii ndiyo maana yake pekee.
    status         ENUM('pending','paid_pending_voucher','completed','failed') NOT NULL DEFAULT 'pending',
    fail_reason    VARCHAR(255) NULL,               -- sababu halisi ya kushindikana
    delivery_attempts INT      NOT NULL DEFAULT 0,  -- mara ngapi tumejaribu kutoa vocha
    next_attempt_at   DATETIME NULL,                -- backoff: cron isijaribu kabla ya hapa
    alerted_at        DATETIME NULL,                -- reseller/admin ameshaarifiwa lini
    claimed_at     DATETIME     NULL,               -- ulinzi: webhook vs poll wasitengeneze vocha mbili
    voucher_code   VARCHAR(20)  NULL,
    client_mac     VARCHAR(20)  NULL,
    client_ip      VARCHAR(45)  NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NULL,
    KEY idx_user (user_id),
    KEY idx_txn (transaction_id),
    KEY idx_router_id (router_id),
    KEY idx_gateway_uuid (gateway_uuid),
    KEY idx_gateway_reference (gateway_reference),   -- webhook hutafuta kwa hii
    KEY idx_owner_router_status (user_id, router_id, status),
    KEY idx_status_next_attempt (status, next_attempt_at)  -- cron ya kujaribu tena
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── AFYA YA KILA ROUTER (router_health_check.php, cron kila dakika 5) ──
-- Rekodi MOJA kwa kila router: hali ya SASA, siyo historia (historia ipo
-- error_logs). Bila jedwali hili hakuna anayejua router imezima mpaka
-- mteja alipe na vocha ishindikane - ndivyo routers 1-3 zilivyokaa
-- hazifikiki kwa wiki tatu (2026-08-16 hadi 2026-09-04) bila kugundulika.
CREATE TABLE router_health (
    router_id            INT NOT NULL PRIMARY KEY,
    status               ENUM('online','offline','unknown') NOT NULL DEFAULT 'unknown',
    consecutive_failures INT      NOT NULL DEFAULT 0,   -- 2 mfululizo = tangaza imezima
    last_check_at        DATETIME NULL,
    last_ok_at           DATETIME NULL,                 -- mara ya mwisho API ilijibu
    last_error           VARCHAR(255) NULL,
    alerted_at           DATETIME NULL,
    KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── MAOMBI YA CASH OUT (payout) ZA RESELLER ── [NDIO ZIADA: haikuwepo schema.sql ya zamani]
CREATE TABLE payout_requests (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL,
    router_id    INT NULL,                          -- ombi ni la router MOJA (NULL = ombi la zamani)
    phone_number VARCHAR(20) NOT NULL,
    amount       DECIMAL(10,2) NOT NULL,            -- anachopokea mpokeaji (KAMILI)
    fee_amount   DECIMAL(10,2) NOT NULL DEFAULT 0.00, -- ada ya Snippe (flat), inashikiliwa pamoja
    external_id       VARCHAR(30) NULL,             -- PO-... (external_id kwa gateway)
    gateway_uuid      VARCHAR(64) NULL,
    gateway_reference VARCHAR(64) NULL,             -- reference ya Snippe (hali huulizwa kwa HII)
    -- 'approved' ni ya zamani (malipo ya mkono). Mtiririko mpya:
    -- pending -> awaiting_approval -> success | failed | rejected
    status       ENUM('pending','approved','awaiting_approval','success','failed','rejected')
                 NOT NULL DEFAULT 'pending',
    fail_reason  VARCHAR(255) NULL,
    approved_by  INT      NULL,                     -- admin aliyeidhinisha
    approved_at  DATETIME NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NULL,
    UNIQUE KEY uq_external_id (external_id),        -- kinga dhidi ya malipo mara mbili
    KEY idx_user_id (user_id),
    KEY idx_status (status),
    KEY idx_gateway_reference (gateway_reference),
    KEY idx_owner_router_status (user_id, router_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── KUZUIA MAJARIBIO YA VOCHA MAKOSA MAKOSA (rate limiting) ──
CREATE TABLE voucher_attempts (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    client_key        VARCHAR(128) NOT NULL UNIQUE,
    attempts          INT NOT NULL DEFAULT 1,
    first_attempt_at  DATETIME NOT NULL,
    blocked_until     DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── LOG YA MAKOSA YA MFUMO (error_logger.php) ── [NDIO ZIADA: haikuwepo schema.sql ya zamani]
CREATE TABLE error_logs (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    source     VARCHAR(60) NOT NULL,
    user_id    INT NULL,
    router_id  INT NULL,
    message    TEXT NOT NULL,
    context    TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_source (source),
    KEY idx_user (user_id),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- FOREIGN KEYS
-- Zimewekwa hapa (baada ya majedwali yote kuundwa) badala ya inline,
-- kwa sababu users <-> mikrotik_configs zina utegemezi wa pande zote mbili
-- (users.last_active_router_id -> mikrotik_configs.router_id, na
-- mikrotik_configs.user_id -> users.id).
--
-- Zilizo na "NDIO ZIADA" hazipo kwenye live DB ya sasa (haikuwa na FK
-- constraint kwenye jedwali hilo) - zimeongezwa hapa kwa uadilifu wa data.
-- Kama unapendelea kufanana 100% na live DB ya sasa, ziondoe kabla ya kuweka.
-- ============================================================

ALTER TABLE users
    ADD CONSTRAINT fk_users_parent_admin FOREIGN KEY (parent_admin_id) REFERENCES users(id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_users_last_router  FOREIGN KEY (last_active_router_id) REFERENCES mikrotik_configs(router_id) ON DELETE SET NULL;

ALTER TABLE mikrotik_configs
    ADD CONSTRAINT fk_mikrotik_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;

ALTER TABLE subscriptions
    ADD CONSTRAINT fk_subscriptions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    ADD CONSTRAINT fk_subscriptions_plan FOREIGN KEY (plan_id) REFERENCES subscription_plans(id) ON DELETE SET NULL;

ALTER TABLE tariffs
    ADD CONSTRAINT fk_tariffs_user   FOREIGN KEY (user_id)   REFERENCES users(id) ON DELETE CASCADE,
    ADD CONSTRAINT fk_tariffs_router FOREIGN KEY (router_id) REFERENCES mikrotik_configs(router_id) ON DELETE CASCADE;

ALTER TABLE vouchers
    ADD CONSTRAINT fk_vouchers_user   FOREIGN KEY (user_id)   REFERENCES users(id) ON DELETE CASCADE,
    ADD CONSTRAINT fk_vouchers_router FOREIGN KEY (router_id) REFERENCES mikrotik_configs(router_id) ON DELETE CASCADE;

ALTER TABLE access_points
    ADD CONSTRAINT fk_access_points_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE;

ALTER TABLE active_users
    ADD CONSTRAINT fk_active_users_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;

ALTER TABLE payment_transactions
    ADD CONSTRAINT fk_payment_user   FOREIGN KEY (user_id)   REFERENCES users(id) ON DELETE CASCADE,
    ADD CONSTRAINT fk_payment_router FOREIGN KEY (router_id) REFERENCES mikrotik_configs(router_id) ON DELETE SET NULL; -- NDIO ZIADA

ALTER TABLE payout_requests
    ADD CONSTRAINT fk_payout_user   FOREIGN KEY (user_id)   REFERENCES users(id) ON DELETE CASCADE, -- NDIO ZIADA
    ADD CONSTRAINT fk_payout_router FOREIGN KEY (router_id) REFERENCES mikrotik_configs(router_id) ON DELETE SET NULL;

-- ════════════════════════════════════════════════════════════════════
-- JEDWALI ZA NYONGEZA (zilikuwa kwenye production lakini hazikuwa hapa)
--  wg_peers                  -> my_mikrotiks.php (tunnel ya reseller)
--  gateway_payment_claims    -> madai ya malipo ya gateway
--  manual_payment_recoveries -> urejeshaji wa mkono
--  recovery_claims/_receipts/_waivers -> mtiririko wa kurejesha pesa
--  transaction_disputes      -> mabishano ya miamala
-- Bila hizi, my_mikrotiks.php na kurasa za malipo zinatoa
-- "Table doesn't exist" (PHP Fatal) katikati ya ukurasa.
-- ════════════════════════════════════════════════════════════════════

CREATE TABLE `wg_peers` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `tunnel_ip` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL,
  `public_key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tunnel_ip` (`tunnel_ip`),
  KEY `idx_user` (`user_id`),
  KEY `idx_active` (`user_id`,`revoked_at`)
) ENGINE=InnoDB AUTO_INCREMENT=27 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `gateway_payment_claims` (
  `gateway_reference` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `transaction_id` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `claimed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`gateway_reference`),
  KEY `idx_claim_txn` (`transaction_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `manual_payment_recoveries` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `transaction_id` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `operator_user_id` int NOT NULL DEFAULT '0' COMMENT 'nani alibonyeza (0 = mchakato wa mfumo)',
  `owner_user_id` int NOT NULL DEFAULT '0' COMMENT 'mmiliki wa muamala - anayepata salio',
  `router_id` int DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL DEFAULT '0.00',
  `status_before` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `gateway_reference` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `outcome` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'completed|imekataliwa|haijulikani|...',
  `evidence` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'gateway ilisema nini',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_txn` (`transaction_id`),
  KEY `idx_operator` (`operator_user_id`,`created_at`),
  KEY `idx_owner` (`owner_user_id`,`created_at`),
  KEY `idx_outcome` (`outcome`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `recovery_claims` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `claim_ref` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'RCL-YYYYMMDD-<uid>-NN',
  `user_id` int NOT NULL COMMENT 'reseller tunayemdai',
  `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'TZS',
  `claim_amount` decimal(14,2) NOT NULL COMMENT 'HAIBADILIKI - kiasi cha awali',
  `basis` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'netted|per_router',
  `netting_assumed` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = kiasi kinadhania netting inaruhusiwa',
  `evidence_ref` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'folda ya ushahidi iliyokokotoa kiasi',
  `status` enum('open','part_paid','paid','settled','written_off','void') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `opened_by` int NOT NULL COMMENT 'users.id wa staff aliyefungua',
  `opened_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `settled_at` datetime DEFAULT NULL COMMENT 'wakati ilifikia paid',
  `notes` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_claim_ref` (`claim_ref`),
  KEY `idx_user_status` (`user_id`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `recovery_receipts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `receipt_ref` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'RCP-YYYYMMDD-NNNN',
  `claim_id` bigint unsigned NOT NULL,
  `user_id` int NOT NULL,
  `method` enum('snippe','bank','cash','other') COLLATE utf8mb4_unicode_ci NOT NULL,
  `external_reference` varchar(96) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'rejea ya gateway/benki - LAZIMA iwe halisi',
  `instrument_reference` varchar(96) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'mfano: Tigo Pesa 26306570011083',
  `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'TZS',
  `gross_amount` decimal(14,2) NOT NULL COMMENT 'alicholipa reseller',
  `fee_amount` decimal(14,2) NOT NULL DEFAULT '0.00' COMMENT 'ada ya gateway',
  `net_amount` decimal(14,2) NOT NULL COMMENT 'tulichopokea kwenye float',
  `applied_amount` decimal(14,2) NOT NULL COMMENT 'kinachopunguza deni',
  `fee_borne_by` enum('reseller','platform','unset') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unset',
  `value_date` date NOT NULL COMMENT 'siku pesa ilitoka kwake',
  `gateway_verified` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = tuliuliza gateway na ikathibitisha',
  `gateway_status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `payer_name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `payer_phone` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `confirmed_by` int NOT NULL COMMENT 'staff aliyerekodi',
  `confirmed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `idempotency_key` char(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'SHA-256(method|external_reference)',
  `evidence` text COLLATE utf8mb4_unicode_ci COMMENT 'JSON ya jibu la gateway',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_receipt_ref` (`receipt_ref`),
  UNIQUE KEY `uq_idempotency` (`idempotency_key`),
  UNIQUE KEY `uq_external_ref` (`method`,`external_reference`),
  KEY `idx_claim` (`claim_id`,`confirmed_at`),
  KEY `idx_user` (`user_id`,`confirmed_at`),
  CONSTRAINT `fk_receipt_claim` FOREIGN KEY (`claim_id`) REFERENCES `recovery_claims` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `recovery_waivers` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `waiver_ref` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'WVR-YYYYMMDD-NNNN',
  `claim_id` bigint unsigned NOT NULL,
  `user_id` int NOT NULL COMMENT 'reseller aliyeachiwa (= claims.user_id)',
  `currency` char(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'TZS',
  `waived_amount` decimal(14,2) NOT NULL COMMENT 'kiasi kilichoachiwa - HAKIBADILIKI',
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'kwa nini - HAINA default',
  `approval_ref` varchar(96) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'rejea ya idhini ya menejimenti - HAINA default',
  `approved_by` int NOT NULL COMMENT 'users.id wa staff aliyeidhinisha',
  `approved_role` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `approved_at` datetime NOT NULL COMMENT 'wakati menejimenti iliidhinisha (siyo wakati wa kurekodi)',
  `recorded_by` int NOT NULL COMMENT 'users.id wa aliyeingiza rekodi',
  `recorded_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `idempotency_key` char(64) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'sha256(claim_id|approval_ref)',
  `evidence` text COLLATE utf8mb4_unicode_ci COMMENT 'JSON - ushahidi wa idhini',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_waiver_ref` (`waiver_ref`),
  UNIQUE KEY `uq_waiver_approval` (`claim_id`,`approval_ref`),
  UNIQUE KEY `uq_waiver_idem` (`idempotency_key`),
  KEY `idx_claim` (`claim_id`),
  KEY `idx_user` (`user_id`),
  CONSTRAINT `fk_waiver_claim` FOREIGN KEY (`claim_id`) REFERENCES `recovery_claims` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `trg_recovery_waiver_no_update` BEFORE UPDATE ON `recovery_waivers` FOR EACH ROW SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'recovery_waivers ni ongeza-pekee: UPDATE imekataliwa. Tumia dai la kurekebisha.' */;;
DELIMITER ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER `trg_recovery_waiver_no_delete` BEFORE DELETE ON `recovery_waivers` FOR EACH ROW SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'recovery_waivers ni ongeza-pekee: DELETE imekataliwa.' */;;
DELIMITER ;
CREATE TABLE `transaction_disputes` (
  `transaction_id` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'payment_transactions.transaction_id',
  `user_id` int DEFAULT NULL,
  `router_id` int DEFAULT NULL,
  `net_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT 'mkopo ulio mashakani',
  `anomaly_class` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `internal_status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `gateway_status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'Snippe ilisema nini',
  `confidence` enum('confirmed','probable','unresolved') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unresolved',
  `evidence` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `batch_ref` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'run ya reconcile iliyoigundua',
  `detected_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolution` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `resolved_by` int DEFAULT NULL,
  PRIMARY KEY (`transaction_id`),
  KEY `idx_live` (`resolved_at`,`confidence`),
  KEY `idx_router` (`router_id`,`resolved_at`),
  KEY `idx_user` (`user_id`,`resolved_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
