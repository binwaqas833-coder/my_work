-- ============================================================
-- 2026-10-30_payout_holds.sql
--
-- KUSUDIO: kuzuia cash-out ya RESELLER MMOJA bila kugusa biashara
-- yake ya kila siku na bila kuzima mfumo kwa watu wote.
--
-- TATIZO LINALOTATULIWA
-- ---------------------
-- Tarehe 2026-10-29 ukaguzi ulionyesha kwamba mfumo HAUNA njia yoyote
-- ya kuzuia cash-out ya mtu MMOJA:
--
--   • `users` HAINA column ya kuzuia (hakuna is_suspended, hakuna
--     payouts_enabled, hakuna fraud_flag) - imethibitishwa kwa DESCRIBE;
--   • `mikrotik_configs` HAINA column ya kuzima router (ina
--     `trial_enabled` pekee);
--   • kizuizi PEKEE kilichopo ni PAYOUTS_ENABLED, ambayo ni ya DUNIA
--     YOTE - ingezuia resellers WOTE, siyo mmoja.
--
-- Hivyo kuzuia DHAHABU kulihitaji mojawapo ya haya: kuzima mfumo kwa
-- wote (inaumiza wasio na hatia), au kumzuia kuuza vocha (inaumiza
-- WATEJA WAKE na pesa yake halali), au kuzima router zake (watu
-- waliolipa wangekatika). Zote tatu ni kubwa kuliko tatizo.
--
-- Jedwali hili ni njia ya NNE: kuzuia KUTOA PESA pekee.
--
-- KINACHOENDELEA KUFANYA KAZI (kwa makusudi)
-- ------------------------------------------
--   ✓ kuuza vocha                 ✓ malipo ya wateja (Snippe collection)
--   ✓ wateja kuingia WiFi         ✓ router kuwa online
--   ✓ kuona salio lake            ✓ historia yake yote
--
-- KINACHOZUIWA
-- ------------
--   ✗ kuomba cash-out (requestRouterPayout)
--   ✗ admin kuidhinisha cash-out (sendPayoutToGateway - pesa INATOKA hapo)
--
-- Pesa yake HAIPOTEI: inaendelea kuhesabiwa kama kawaida na itakuwa
-- inapatikana siku hold itakapoachiwa. Hold HAIGUSI salio hata kidogo.
--
-- ⚠️ HOLD HAIBADILISHI HESABU. Kama hold ingepunguza salio, kuachia
-- hold kungehitaji kurudisha salio - na hapo ndipo makosa ya hesabu
-- huzaliwa. Salio linabaki lile lile; kinachozuiwa ni KITENDO cha kutoa.
--
-- MUUNDO: ONGEZA-PEKEE KABISA
-- ---------------------------
-- Hakuna UPDATE mahali popote. Kuachia hold ni ROW MPYA kwenye
-- `payout_hold_releases`, siyo kubadilisha hold ya zamani. Hivyo:
--
--   • sababu na idhini ya kuweka HAZIWEZI kuhaririwa baada ya ukweli;
--   • nani aliachia na kwa idhini ipi ni rekodi yake yenyewe;
--   • "hold inafanya kazi?" ni swali la JOIN, siyo la column
--     inayoweza kuandikwa upya.
--
-- Trigger zinakataa UPDATE na DELETE kwenye JEDWALI ZOTE MBILI. Ni
-- single-statement triggers kwa makusudi (hakuna BEGIN...END), ili
-- faili hii ikimbie kwa `mysql < faili` NA kwa mgawanyaji rahisi wa
-- majaribio - bila kuhitaji DELIMITER.
-- ============================================================

-- ------------------------------------------------------------
-- 1. HOLD - kizuizi cha cash-out cha mtu mmoja
--
-- `scope`:
--   account - cash-out YOTE ya mtumiaji (router_id NULL)
--   router  - router MOJA pekee (router_id imewekwa)
--
-- `authorization_ref` na `reason` HAZINA default: kuzuia pesa ya mtu
-- bila rejea inayofuatilika ni hasa kile ambacho mkaguzi atauliza.
--
-- `uq_hold_authorization` inafanya kuweka hold kuwa IDEMPOTENT: idhini
-- ile ile kwa mtu/router ile ile = hold MOJA, imetekelezwa na database.
-- Kubofya "weka" mara mbili hakuzalishi holds mbili.
--
-- router_id HAINA foreign key kwa makusudi: router inaweza kufutwa,
-- lakini ushahidi wa kwamba cash-out yake ilizuiwa HAUPASWI kufutwa.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS payout_holds (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  hold_ref          VARCHAR(48)     NOT NULL COMMENT 'PHD-YYYYMMDD-NNNN',
  user_id           INT             NOT NULL COMMENT 'reseller anayezuiwa',
  scope             ENUM('account','router') NOT NULL DEFAULT 'account',
  router_id         INT                      DEFAULT NULL COMMENT 'LAZIMA NULL kwa scope=account',
  reason            VARCHAR(255)    NOT NULL COMMENT 'kwa nini - HAINA default',
  authorization_ref VARCHAR(96)     NOT NULL COMMENT 'rejea ya idhini - HAINA default',
  placed_by         INT             NOT NULL COMMENT 'users.id wa staff aliyeweka',
  placed_role       VARCHAR(24)     NOT NULL DEFAULT '',
  placed_at         TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  evidence          TEXT                     COMMENT 'JSON - ushahidi wa uamuzi',
  -- ⚠️ router_id YENYEWE HAIWEZI kutumika kwenye UNIQUE. MySQL
  -- inaruhusu rows NYINGI zenye NULL kwenye ufunguo wa UNIQUE, hivyo
  -- kwa scope='account' (router_id = NULL KILA WAKATI) kizuizi
  -- KINGEKUWA HAKIFANYI KAZI KABISA - holds mbili zenye idhini ile ile
  -- zingepita. Imethibitishwa kwa jaribio 2026-10-30.
  --
  -- `router_key` ni 0 badala ya NULL, hivyo UNIQUE inafanya kazi kwa
  -- scope zote mbili. router_id = 0 haipo (auto_increment huanza 1).
  router_key        INT GENERATED ALWAYS AS (IFNULL(router_id, 0)) STORED NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_hold_ref (hold_ref),
  UNIQUE KEY uq_hold_authorization (user_id, scope, router_key, authorization_ref),
  KEY idx_user (user_id),
  CONSTRAINT chk_hold_scope CHECK (
    (scope = 'account' AND router_id IS NULL) OR
    (scope = 'router'  AND router_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_payout_holds_no_update;
DROP TRIGGER IF EXISTS trg_payout_holds_no_delete;

CREATE TRIGGER trg_payout_holds_no_update
BEFORE UPDATE ON payout_holds FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'payout_holds ni ongeza-pekee: UPDATE imekataliwa. Kuachia ni row mpya kwenye payout_hold_releases.';

CREATE TRIGGER trg_payout_holds_no_delete
BEFORE DELETE ON payout_holds FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'payout_holds ni ongeza-pekee: DELETE imekataliwa.';

-- ------------------------------------------------------------
-- 2. KUACHIA - rekodi yake yenyewe, yenye idhini yake yenyewe
--
-- `uq_release_hold` inahakikisha hold MOJA inaachiwa MARA MOJA. Jaribio
-- la pili la kuachia ile ile ni 1062 - database inakataa, hivyo
-- hakuna njia ya kuficha nani aliachia kwanza.
--
-- `authorization_ref` hapa ni TOFAUTI na ile ya kuweka: kuachia pesa
-- iliyozuiwa ni uamuzi mpya unaohitaji idhini yake mpya.
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS payout_hold_releases (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  hold_id           BIGINT UNSIGNED NOT NULL,
  user_id           INT             NOT NULL COMMENT '= payout_holds.user_id',
  reason            VARCHAR(255)    NOT NULL COMMENT 'kwa nini inaachiwa - HAINA default',
  authorization_ref VARCHAR(96)     NOT NULL COMMENT 'idhini ya KUACHIA - HAINA default',
  reconciled        TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = upatanishi ulikamilika kabla ya kuachia',
  released_by       INT             NOT NULL,
  released_role     VARCHAR(24)     NOT NULL DEFAULT '',
  released_at       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  evidence          TEXT                     COMMENT 'JSON - ushahidi wa upatanishi',
  PRIMARY KEY (id),
  UNIQUE KEY uq_release_hold (hold_id),
  KEY idx_user (user_id),
  CONSTRAINT fk_release_hold FOREIGN KEY (hold_id)
    REFERENCES payout_holds (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_payout_hold_releases_no_update;
DROP TRIGGER IF EXISTS trg_payout_hold_releases_no_delete;

CREATE TRIGGER trg_payout_hold_releases_no_update
BEFORE UPDATE ON payout_hold_releases FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'payout_hold_releases ni ongeza-pekee: UPDATE imekataliwa.';

CREATE TRIGGER trg_payout_hold_releases_no_delete
BEFORE DELETE ON payout_hold_releases FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'payout_hold_releases ni ongeza-pekee: DELETE imekataliwa.';

-- ------------------------------------------------------------
-- 3. HISTORIA KAMILI - ongeza-pekee
--
-- Pamoja na kuweka/kuachia, hapa tunarekodi KILA JARIBIO
-- LILIOZUIWA. Hilo ni muhimu kwa sababu mbili: linathibitisha kwamba
-- kizuizi KINAFANYA KAZI, na linaonyesha kama reseller anajaribu
-- mara nyingi (habari ya kibiashara, siyo ya kiufundi pekee).
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS payout_hold_events (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  hold_id           BIGINT UNSIGNED          DEFAULT NULL,
  user_id           INT             NOT NULL,
  actor_user_id     INT             NOT NULL COMMENT '0 = mchakato wa mfumo',
  actor_role        VARCHAR(24)     NOT NULL DEFAULT '',
  action            VARCHAR(40)     NOT NULL COMMENT 'hold.placed|hold.released|request.blocked|dispatch.blocked',
  scope             VARCHAR(16)     NOT NULL DEFAULT '',
  router_id         INT                      DEFAULT NULL,
  amount            DECIMAL(14,2)            DEFAULT NULL COMMENT 'kiasi kilichozuiwa, kikijulikana',
  reason            VARCHAR(255)    NOT NULL DEFAULT '',
  authorization_ref VARCHAR(96)              DEFAULT NULL,
  detail            TEXT,
  created_at        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_hold (hold_id, created_at),
  KEY idx_user (user_id, created_at),
  KEY idx_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_payout_hold_events_no_update;
DROP TRIGGER IF EXISTS trg_payout_hold_events_no_delete;

CREATE TRIGGER trg_payout_hold_events_no_update
BEFORE UPDATE ON payout_hold_events FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'payout_hold_events ni ongeza-pekee: UPDATE imekataliwa.';

CREATE TRIGGER trg_payout_hold_events_no_delete
BEFORE DELETE ON payout_hold_events FOR EACH ROW
  SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'payout_hold_events ni ongeza-pekee: DELETE imekataliwa.';

-- ------------------------------------------------------------
-- UKAGUZI BAADA YA MIGRATION
--
-- Hold HAIPASWI kugusa hesabu ya salio. Jedwali hizi zinatajwa
-- kwenye njia za KUTOA pesa pekee, siyo kwenye kukokotoa:
--
--   grep -n 'payout_hold' balance_helper.php
--   -> ukaguzi wa kuzuia NDANI ya requestRouterPayout() PEKEE;
--      HAKUNA kitajo kwenye getOwnerRouterBalances/getRouterBalance
--
-- Kinga za database:
--   UPDATE payout_holds SET reason='x' WHERE id=1      -> ERROR 1644
--   DELETE FROM payout_holds WHERE id=1                -> ERROR 1644
--   INSERT release x2 (hold_id ile ile)                -> ERROR 1062
--   INSERT hold (scope='account', router_id=7)         -> ERROR 3819 (CHECK)
--   INSERT hold x2 (user/scope/router/idhini ile ile)   -> ERROR 1062
--     (kwa scope='account' PIA - ndiyo maana router_key ipo)
--
-- Faili hii inaweza kukimbia MARA MBILI bila kosa:
-- CREATE TABLE IF NOT EXISTS + DROP TRIGGER IF EXISTS.
-- ------------------------------------------------------------
