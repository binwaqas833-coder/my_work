-- ════════════════════════════════════════════════════════════════════
--  2026-12-09_kliqo_sms.sql
--  SMS kupitia Kliqo (api.kliqo.klikcel.com)
-- ════════════════════════════════════════════════════════════════════
--
--  Jedwali MBILI, kwa kazi mbili tofauti kabisa:
--
--  1. sms_messages — rekodi ya KILA SMS tunayoanzisha.
--
--     `reference` ina UNIQUE KEY, na hiyo SIYO ya mapambo: ndiyo kinga
--     ya kutuma mara mbili. Reference ni jina LETU (mfano
--     'SMS-PPPEXP-412-20261209'), tunaituma pia kama Idempotency-Key
--     kwa Kliqo. Hivyo kuna safu MBILI za ulinzi:
--       - DB: INSERT ya pili ya reference ile ile inagonga duplicate key
--             KABLA ya kugusa mtandao. Hii ni atomic — cron mbili
--             zinazokimbia pamoja haziwezi kutuma mbili.
--       - Kliqo: Idempotency-Key ile ile inarudisha SMS ya KWANZA.
--     Ndiyo mfumo ule ule wa gateway_payment_claims kwenye malipo:
--     UNIQUE key ndiyo mlinzi, siyo SELECT-kisha-INSERT.
--
--     KWA NINI kuandika kabla ya kutuma, siyo baada: kama tungetuma
--     kwanza, ombi lililokatika mtandaoni lingetuacha hatujui kama SMS
--     imeenda — na pesa za pochi zimekwisha. Tunaandika 'pending',
--     tunatuma, tunarekebisha. Rekodi ya 'pending' iliyokaa muda mrefu
--     ni dalili ya tatizo, siyo siri.
--
--  2. sms_webhook_events — ku-dedupe matukio ya webhook.
--
--     Docs ya Kliqo: "delivery is at-least-once, so the same event can
--     arrive twice" na "de-duplicate on the event id". Hivyo event id
--     ni PRIMARY KEY. Tofauti na Snippe (ambapo hali ya malipo yenyewe
--     ilikuwa kinga), hapa tukio ni TAARIFA tu — hakuna hali ya
--     kugeuza inayojikinga yenyewe, hivyo jedwali ni LAZIMA.
--
--  HAKUNA kitu kinachogusa ppp_customers wala vouchers. SMS ni taarifa;
--  haipaswi KAMWE kuzuia malipo wala kuingia kwa mteja.
-- ════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS sms_messages (
    id          INT AUTO_INCREMENT PRIMARY KEY,

    -- Reseller anayehusika. NULL = ujumbe wa mfumo (mfano jaribio).
    user_id     INT NULL,

    -- Jina LETU. Ni Idempotency-Key pia. UNIQUE = kinga ya kutuma mbili.
    reference   VARCHAR(64) NOT NULL,

    -- id ya Kliqo. Inajulikana BAADA ya ombi kufanikiwa.
    kliqo_id    VARCHAR(64) NULL,

    phone       VARCHAR(20) NOT NULL,
    message     TEXT NOT NULL,
    sender      VARCHAR(32) NULL,

    -- Aina ya ujumbe: ppp_expiry_warning, ppp_expired, ppp_payment,
    -- voucher, test. Inatuwezesha kuhesabu bei kwa aina.
    aina        VARCHAR(32) NOT NULL DEFAULT 'other',

    -- pending  = rekodi imeandikwa, ombi bado
    -- sent     = Kliqo wamekubali (haijafika simu bado)
    -- delivered= simu imethibitisha
    -- failed   = imekataliwa au haikufika
    -- skipped  = lango limezimwa; HAKUNA ombi lililotumwa
    hali        ENUM('pending','sent','delivered','failed','skipped')
                NOT NULL DEFAULT 'pending',

    -- Hali ya mwisho ya Kliqo: delivered|failed|waiting|no_report.
    -- 'no_report' = imetumwa lakini mtandao haukuthibitisha kwa saa 48.
    outcome     VARCHAR(20) NULL,

    segments    SMALLINT NOT NULL DEFAULT 0,

    -- Docs: "Money is returned as a string with four decimal places,
    -- never as a float — parse it as a decimal." Hivyo DECIMAL.
    price_tzs   DECIMAL(12,4) NULL,

    error_code  VARCHAR(64) NULL,
    kosa        VARCHAR(255) NULL,
    http        SMALLINT NOT NULL DEFAULT 0,

    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_sms_reference (reference),
    KEY idx_sms_kliqo (kliqo_id),
    KEY idx_sms_user  (user_id, created_at),
    KEY idx_sms_hali  (hali, created_at),
    KEY idx_sms_phone (phone, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_webhook_events (
    -- id ya tukio kutoka Kliqo. PRIMARY KEY = dedupe ya at-least-once.
    event_id    VARCHAR(128) NOT NULL PRIMARY KEY,

    aina        VARCHAR(64) NOT NULL,

    -- Tunahifadhi payload ghafi kwa uchunguzi. Muundo wa matukio ya
    -- Kliqo haujakamilika kwenye docs, hivyo payload halisi ni rekodi
    -- yetu pekee ya kweli.
    payload     TEXT NULL,

    received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    KEY idx_swe_aina (aina, received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
