-- ════════════════════════════════════════════════════════════════════
--  2026-12-09_sms_campaigns.sql
--  Kampeni za SMS (bulk) kwa wateja wa Tech5G
-- ════════════════════════════════════════════════════════════════════
--
--  ── KWA NINI TUNAJENGA KWETU NA SIYO KUTUMIA CAMPAIGN API YA KLIQO ──
--
--  Kliqo WANA campaign API (/v1/sms/campaigns), na key yetu INA scopes
--  zake zote tatu. Lakini haitufai, kwa sababu nne zilizothibitishwa
--  kwa kuijaribu LIVE tarehe 2026-12-09:
--
--   1. HAIKUBALI NAMBA ZA SIMU. Docs yao: "Never phone numbers: a field
--      like `to`, `phones` or `recipients` is refused." Wapokeaji ni
--      `audience_ids` au `contact_ids` PEKEE - maana yake tungelazimika
--      kwanza kuhamishia wateja WOTE 970 kwenye database YAO kama
--      contacts, pamoja na consent, kisha kuwaweka kwenye audiences.
--      Hiyo ni kunakili data ya wateja wetu kwenda kwa mtu wa tatu
--      ili kutuma SMS tunayoweza kutuma bila kufanya hivyo.
--
--   2. MUUNDO HALISI HAULINGANI NA DOCS. Docs inasema create inachukua
--      {name, audience_ids, message, sender_name, purpose} na inarudisha
--      status 'draft'. API HALISI inarudisha {sender, audience:"picked",
--      group, name_fallback, queued_count, refused_count, stop_reason}
--      na status 'queued' - hakuna draft, hakuna purpose, hakuna
--      audience_ids. Kujenga kwa docs kungevunjika.
--
--   3. POST /v1/sms/campaigns NA MWILI MTUPU INARUDISHA HTTP 500,
--      siyo 400. Hiyo ni server yao kuvunjika, siyo validation. Siyo
--      busara kubahatisha muundo wa endpoint inayotumia PESA.
--
--   4. GET /v1/sms/campaigns/{id}/recipients INARUDISHA 404
--      "This endpoint isn't available for business API keys." Hivyo
--      hata tungetumia campaign yao, HATUWEZI kuona nani alipata SMS
--      na nani hakupata. Hilo pekee linaifanya isitumike: kampeni
--      usiyoweza kuikagua si kampeni, ni tumaini.
--
--  Hivyo tunatumia POST /v1/sms (njia ILIYOTHIBITISHWA) mara moja kwa
--  mpokeaji, na kuhifadhi kila mmoja kwetu. Faida: tunajua hali ya KILA
--  mpokeaji, tunatumia kinga ya duplicate tuliyokwisha kujenga, na
--  data ya wateja wetu inabaki kwetu.
--
--  Docs wanashauri campaign "over thousands of individual sends".
--  Tech5G ina wateja 970 wenye namba - kwenye batch za 50 kila dakika
--  hiyo ni dakika 20. Ushauri huo unaanza kuwa na maana kwa maelfu,
--  siyo mamia. Kampeni yetu ikifika maelfu, tutaangalia tena.
--
--  ── JEDWALI MBILI ──
--
--  1. sms_campaigns — kampeni yenyewe, na HALI yake.
--  2. sms_campaign_recipients — MPOKEAJI MMOJA MMOJA, picha
--     iliyopigwa wakati wa kuthibitisha. Kwa nini picha na siyo query
--     inayokimbia wakati wa kutuma: orodha ikibadilika kati ya
--     "nimeona bei" na "tuma", mtumiaji amelipia kitu ambacho hakuona.
--     Picha inafanya bei iliyoonyeshwa kuwa bei halisi.
-- ════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS sms_campaigns (
    id            INT AUTO_INCREMENT PRIMARY KEY,

    -- Reseller mmiliki. Kampeni ya reseller inafika wateja WAKE pekee.
    user_id       INT NOT NULL,

    jina          VARCHAR(150) NOT NULL,

    -- Ujumbe, pamoja na {{jina}} kama anataka kubinafsisha.
    ujumbe        TEXT NOT NULL,

    -- Chanzo cha wapokeaji. Ona smsCampJengaOrodha().
    --   ppp_active     - wateja wa PPPoE walio hai
    --   ppp_expiring   - PPPoE wanaoisha karibu
    --   hotspot_recent - walionunua vocha hivi karibuni
    --   hotspot_all    - walionunua vocha wakati wowote
    --   manual         - orodha iliyoandikwa kwa mkono
    lengo         VARCHAR(32) NOT NULL DEFAULT 'manual',

    -- Siku za nyuma kwa 'hotspot_recent', au siku za mbele kwa
    -- 'ppp_expiring'. Haina maana kwa malengo mengine.
    lengo_siku    SMALLINT NOT NULL DEFAULT 30,

    -- Namba zilizoandikwa kwa mkono (lengo = 'manual').
    namba_mkono   TEXT NULL,

    -- draft            - inaandikwa, haina orodha
    -- ready            - orodha imejengwa na bei inajulikana
    -- running          - inatuma
    -- paused           - imesimamishwa (ona sababu_kusimama)
    -- completed        - zote zimetumwa
    -- partially_failed - imekamilika lakini baadhi zimeshindikana
    -- cancelled        - imefutwa kabla ya kumaliza
    hali          ENUM('draft','ready','running','paused','completed',
                       'partially_failed','cancelled')
                  NOT NULL DEFAULT 'draft',

    -- Msamiati ULE ULE wa Kliqo, kwa makusudi: manual,
    -- insufficient_funds, sender_not_approved, rate_limited.
    sababu_kusimama VARCHAR(40) NULL,

    -- Picha ya bei wakati wa kuthibitisha. Hii ndiyo iliyoonyeshwa
    -- kwa mtumiaji, hivyo ndiyo tunayoihifadhi.
    wapokeaji     INT NOT NULL DEFAULT 0,
    sehemu_kadirio INT NOT NULL DEFAULT 0,
    bei_kadirio   DECIMAL(12,2) NULL,

    -- Walioachwa, na kwa nini. Mtumiaji anapaswa kujua kuwa kati ya
    -- 970 aliwafikia 931 na 39 walikuwa na namba mbovu.
    walioachwa    INT NOT NULL DEFAULT 0,
    sababu_achwa  TEXT NULL COMMENT 'JSON: namba mbovu, nakala, hana namba',

    zimetumwa     INT NOT NULL DEFAULT 0,
    zimeshindikana INT NOT NULL DEFAULT 0,

    scheduled_at  DATETIME NULL COMMENT 'NULL = anza mara moja',
    started_at    DATETIME NULL,
    completed_at  DATETIME NULL,

    created_by    INT NULL COMMENT 'users.id aliyeianzisha',
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    KEY idx_camp_user (user_id, created_at),
    KEY idx_camp_hali (hali, scheduled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sms_campaign_recipients (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    campaign_id   INT NOT NULL,

    phone         VARCHAR(20) NOT NULL,
    jina          VARCHAR(100) NULL COMMENT 'kwa {{jina}}',

    -- Ujumbe BAADA ya kubinafsisha. Tunauhifadhi kwa sababu
    -- {{jina}} inabadilisha urefu, na urefu ndiyo bei.
    ujumbe        TEXT NULL,
    sehemu        SMALLINT NOT NULL DEFAULT 1,

    -- pending  - bado
    -- sent     - imekubaliwa na Kliqo
    -- delivered- simu imethibitisha (kutoka sms_reconcile.php)
    -- failed   - imeshindikana
    -- skipped  - haikutumwa kabisa (namba mbovu / nakala)
    hali          ENUM('pending','sent','delivered','failed','skipped')
                  NOT NULL DEFAULT 'pending',

    -- Kiungo cha rekodi halisi ya SMS. Hapo ndipo hali ya kweli ipo.
    sms_message_id INT NULL,

    kosa          VARCHAR(255) NULL,
    sent_at       DATETIME NULL,

    -- Namba ILE ILE haiwezi kuwa mara mbili kwenye kampeni MOJA.
    -- Mteja aliyelipa mara 5 yuko kwenye payment_transactions mara 5;
    -- bila ufunguo huu angepata SMS 5 na tungelipia 5.
    UNIQUE KEY uq_camp_phone (campaign_id, phone),
    KEY idx_rcpt_hali (campaign_id, hali)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
