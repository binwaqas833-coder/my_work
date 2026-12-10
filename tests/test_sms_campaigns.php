<?php
/**
 * tests/test_sms_campaigns.php — kampeni za SMS
 *
 * Endesha:  TEST_DB=tech5g_test php tests/run.php
 *
 * Kampeni ya wateja 970 ni pesa halisi, mara moja, bila kurudishwa.
 * Majaribio haya yanalenga njia tatu ambazo zingegharimu:
 *
 *  1. SALIO LIKIISHA, KAMPENI INASIMAMA - haifeli waliobaki.
 *     Hii ndiyo muhimu kuliko zote: 402 kwa mpokeaji wa 300
 *     inamaanisha wa 301-970 HAWAJATUMIWA. Kuwaita 'failed'
 *     kungemaanisha hawatajaribiwa tena.
 *  2. NAKALA. Mteja aliyelipa mara 5 yuko mara 5 kwenye malipo;
 *     bila kuchuja angepata SMS 5.
 *  3. BEI INAYOONYESHWA = BEI HALISI. Orodha inapigwa PICHA wakati
 *     wa kuthibitisha, siyo kujengwa upya wakati wa kutuma.
 */
$ROOT = dirname(__DIR__);

require_once $ROOT . '/config.php';
require_once $ROOT . '/kliqo_client.php';
require_once $ROOT . '/sms_helper.php';
require_once $ROOT . '/sms_campaign_helper.php';

kikundi('Kampeni: kubinafsisha');

linganisha('Habari Amiri, karibu',
    smsCampBinafsisha('Habari {{jina}}, karibu', 'Amiri Mussa', '0712345678'),
    '{{jina}} inakuwa jina la kwanza');
linganisha('Habari Mteja, karibu',
    smsCampBinafsisha('Habari {{jina}}, karibu', null, '0712345678'),
    'jina tupu -> "Mteja", SIYO "{{jina}}" kwenye simu ya mteja');
linganisha('Habari Amiri na Amiri',
    smsCampBinafsisha('Habari {{jina}} na {{name}}', 'Amiri', '0712345678'),
    '{{name}} ni jina lingine la {{jina}}');
linganisha('Namba 0712345678',
    smsCampBinafsisha('Namba {{namba}}', null, '255712345678'),
    '{{namba}} inakuwa namba ya ndani');

linganisha([], smsCampVigezoVisivyojulikana('Habari {{jina}}, namba {{namba}}'),
    'vigezo tunavyovijua havilalamikiwi');
linganisha(['salio'], smsCampVigezoVisivyojulikana('Salio lako ni {{salio}}'),
    'kigezo tusichokijua kinanaswa');
linganisha(['balance','due_date'],
    smsCampVigezoVisivyojulikana('TSh {{balance}} kabla ya {{due_date}}'),
    'vigezo vingi visivyojulikana vinanaswa');

kikundi('Kampeni: lango la admin');

// Kliqo wana pochi MOJA ya Tech5G. Kampeni ya reseller inatumia PESA
// ZA TECH5G, siyo zake - hivyo kwa sasa ni za admin pekee. Sera ipo
// kwenye function moja ili ibadilishwe sehemu moja siku uamuzi wa
// "nani analipa" ukifanywa.
thibitisha(SMS_CAMP_ADMIN_PEKEE === true, 'kampeni ni za admin pekee kwa sasa');
thibitisha(smsCampRuhusaKutuma(true) === true,  'admin ANARUHUSIWA');
thibitisha(smsCampRuhusaKutuma(false) === false, 'reseller HAARUHUSIWI');

kikundi('Kampeni: KANUNI YA KUSIMAMA (muhimu kuliko zote)');

// Kosa la AKAUNTI: ni kweli kwa WOTE waliobaki -> SIMAMA.
linganisha('insufficient_funds', smsCampSababuKusimama(['http' => 402, 'error_code' => '']),
    'HTTP 402 inasimamisha kampeni');
linganisha('insufficient_funds',
    smsCampSababuKusimama(['http' => 0, 'error_code' => 'INSUFFICIENT_BALANCE']),
    'INSUFFICIENT_BALANCE inasimamisha hata http ikiwa 0');
linganisha('rate_limited', smsCampSababuKusimama(['http' => 429, 'error_code' => '']),
    'HTTP 429 inasimamisha batch');
linganisha('rate_limited',
    smsCampSababuKusimama(['http' => 0, 'error_code' => 'KEY_RATE_LIMITED']),
    'KEY_RATE_LIMITED inasimamisha');
linganisha('rate_limited',
    smsCampSababuKusimama(['http' => 0, 'error_code' => 'DAILY_SPEND_CAP_REACHED']),
    'DAILY_SPEND_CAP_REACHED inasimamisha');

// Kosa la MPOKEAJI MMOJA: ni lake pekee -> ENDELEA na wengine.
linganisha(null, smsCampSababuKusimama(['http' => 400, 'error_code' => 'INVALID_PHONE']),
    'namba mbovu ya mtu mmoja HAISIMAMISHI kampeni');
linganisha(null, smsCampSababuKusimama(['http' => 500, 'error_code' => '']),
    'kosa la seva moja HAISIMAMISHI kampeni');
linganisha(null, smsCampSababuKusimama(null),
    'bila rekodi, hakuna sababu ya kusimama');

// ══════════════════════════════════════════════════════════════════
//  DB halisi
// ══════════════════════════════════════════════════════════════════

$db = getenv('TEST_DB');
if (!$db) {
    kikundi('Kampeni DB: imerukwa (weka TEST_DB)');
    return;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli(getenv('DB_HOST') ?: 'localhost', getenv('DB_USER') ?: 'root',
                   getenv('DB_PASS') ?: '', $db);
$conn->set_charset('utf8mb4');

foreach (['sms_campaign_recipients', 'sms_campaigns', 'sms_messages', 'ppp_customers'] as $t) {
    $conn->query("DROP TABLE IF EXISTS $t");
}

$conn->query("CREATE TABLE sms_messages (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL,
    reference VARCHAR(64) NOT NULL, kliqo_id VARCHAR(64) NULL,
    phone VARCHAR(20) NOT NULL, message TEXT NOT NULL, sender VARCHAR(32) NULL,
    aina VARCHAR(32) NOT NULL DEFAULT 'other',
    hali ENUM('pending','sent','delivered','failed','skipped') NOT NULL DEFAULT 'pending',
    outcome VARCHAR(20) NULL, segments SMALLINT NOT NULL DEFAULT 0,
    price_tzs DECIMAL(12,4) NULL, error_code VARCHAR(64) NULL, kosa VARCHAR(255) NULL,
    http SMALLINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sms_reference (reference))");

$conn->query("CREATE TABLE sms_campaigns (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL,
    jina VARCHAR(150) NOT NULL, ujumbe TEXT NOT NULL,
    lengo VARCHAR(32) NOT NULL DEFAULT 'manual', lengo_siku SMALLINT NOT NULL DEFAULT 30,
    namba_mkono TEXT NULL,
    hali ENUM('draft','ready','running','paused','completed','partially_failed','cancelled')
         NOT NULL DEFAULT 'draft',
    sababu_kusimama VARCHAR(40) NULL,
    wapokeaji INT NOT NULL DEFAULT 0, sehemu_kadirio INT NOT NULL DEFAULT 0,
    bei_kadirio DECIMAL(12,2) NULL,
    walioachwa INT NOT NULL DEFAULT 0, sababu_achwa TEXT NULL,
    zimetumwa INT NOT NULL DEFAULT 0, zimeshindikana INT NOT NULL DEFAULT 0,
    scheduled_at DATETIME NULL, started_at DATETIME NULL, completed_at DATETIME NULL,
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");

$conn->query("CREATE TABLE sms_campaign_recipients (
    id INT AUTO_INCREMENT PRIMARY KEY, campaign_id INT NOT NULL,
    phone VARCHAR(20) NOT NULL, jina VARCHAR(100) NULL,
    ujumbe TEXT NULL, sehemu SMALLINT NOT NULL DEFAULT 1,
    hali ENUM('pending','sent','delivered','failed','skipped') NOT NULL DEFAULT 'pending',
    sms_message_id INT NULL, kosa VARCHAR(255) NULL, sent_at DATETIME NULL,
    UNIQUE KEY uq_camp_phone (campaign_id, phone))");

kikundi('Kampeni DB: kuchuja namba');

$cid = smsCampTengeneza($conn, 4, [
    'jina'   => 'Jaribio la kuchuja',
    'ujumbe' => 'Habari {{jina}}, Tech5G ina ofa.',
    'lengo'  => 'manual',
    // 0712345678 mara TATU (nakala), namba moja mbovu, TTCL moja halali
    'namba_mkono' => "0712345678, 0712345678, 255712345678, 0765432100, 0512345678, 0732000111",
], 4);
thibitisha($cid > 0, 'kampeni imeandikwa');

$r = smsCampThibitisha($conn, 4, $cid);
thibitisha($r['ok'], 'kuthibitisha kumefanikiwa');
linganisha(3, $r['wapokeaji'], 'wapokeaji 3 (0712345678, 0765432100, 0732000111)');
linganisha(2, $r['walioachwa']['nakala'], 'nakala MBILI zimeachwa (ileile mara 3)');
linganisha(1, $r['walioachwa']['namba_mbovu'], 'namba mbovu MOJA imeachwa');
linganisha('ready', $r['hali'], 'hali imekuwa ready');

// 255712345678 ni 0712345678 kwa muundo mwingine - LAZIMA ihesabiwe
// kama nakala, vinginevyo mteja mmoja anapata SMS mbili.
$n = (int) $conn->query("SELECT COUNT(*) c FROM sms_campaign_recipients
                          WHERE campaign_id = $cid AND phone = '0712345678'")->fetch_assoc()['c'];
linganisha(1, $n, '255... na 0... ni mtu MMOJA, siyo wawili');

kikundi('Kampeni DB: picha ya orodha na bei');

$w = $conn->query("SELECT phone, jina, ujumbe, sehemu FROM sms_campaign_recipients
                    WHERE campaign_id = $cid ORDER BY id")->fetch_all(MYSQLI_ASSOC);
linganisha(3, count($w), 'wapokeaji watatu wameandikwa');
thibitisha(strpos($w[0]['ujumbe'], 'Mteja') !== false,
    'ujumbe umebinafsishwa (jina tupu -> Mteja)');
thibitisha(strpos($w[0]['ujumbe'], '{{') === false,
    'HAKUNA {{...}} iliyobaki kwenye ujumbe uliohifadhiwa');
linganisha(1, (int) $w[0]['sehemu'], 'sehemu imehesabiwa kwa mpokeaji');

$k = smsCampPata($conn, 4, $cid);
linganisha(3, (int) $k['sehemu_kadirio'], 'sehemu jumla = 3');

kikundi('Kampeni DB: kutuma kunahitaji uthibitisho');

$r = smsCampAnzisha($conn, 4, $cid, false);
thibitisha($r['ok'] === false, 'bila confirm, HAIANZI');
linganisha('Hakuna uthibitisho.', $r['kosa'], 'sababu ni wazi');

linganisha('ready', smsCampPata($conn, 4, $cid)['hali'], 'hali HAIJABADILIKA');

$r = smsCampAnzisha($conn, 4, $cid, true);
thibitisha($r['ok'], 'na confirm, inaanza');
linganisha('running', smsCampPata($conn, 4, $cid)['hali'], 'hali = running');

kikundi('Kampeni DB: mabadiliko ya hali');

$r = smsCampBadiliHali($conn, 4, $cid, 'pause');
thibitisha($r['ok'], 'running -> paused inaruhusiwa');
linganisha('manual', smsCampPata($conn, 4, $cid)['sababu_kusimama'], 'sababu = manual');

$r = smsCampBadiliHali($conn, 4, $cid, 'pause');
thibitisha($r['ok'] === false, 'paused -> paused INAKATALIWA');

$r = smsCampBadiliHali($conn, 4, $cid, 'resume');
thibitisha($r['ok'], 'paused -> running inaruhusiwa');
thibitisha(smsCampPata($conn, 4, $cid)['sababu_kusimama'] === null,
    'sababu_kusimama imeondolewa');

kikundi('Kampeni DB: tenancy');

thibitisha(smsCampPata($conn, 99, $cid) === null,
    'reseller mwingine HAIONI kampeni hii');
thibitisha(smsCampPata($conn, 99, $cid, true) !== null,
    'admin anaiona');
$r = smsCampBadiliHali($conn, 99, $cid, 'cancel');
thibitisha($r['ok'] === false, 'reseller mwingine HAWEZI kuifuta');

kikundi('Kampeni DB: kutuma batch');

if (KLIQO_ENABLED) {
    thibitisha(true, 'imerukwa: KLIQO_API_KEY ipo, hatutumi SMS halisi');
} else {
    // Lango limezimwa: kila SMS inakuwa 'skipped' na HAKUNA ombi
    // lililotumwa - hivyo tunaweza kujaribu mzunguko wote bila pesa.
    $r = smsCampTumaBatch($conn, $cid, 2);
    linganisha(2, $r['zimerukwa'], 'batch ya 2: mbili zimerukwa (lango limezimwa)');
    linganisha(1, $r['zimebaki'], 'mmoja amebaki');
    thibitisha($r['simama'] === null, 'batch haijasimama');

    // Rekodi za SMS zimeandikwa kwa reference ya kampeni.
    $n = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages
                              WHERE reference LIKE 'SMS-CAMP-$cid-%'")->fetch_assoc()['c'];
    linganisha(2, $n, 'rekodi mbili za SMS zimeandikwa');

    // Batch ILE ILE tena: HAIWEZI kutuma mara mbili.
    $kabla = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'];
    $r2 = smsCampTumaBatch($conn, $cid, 2);
    $baada = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'];
    linganisha(1, $baada - $kabla, 'batch ya pili imeongeza rekodi MOJA tu (wa tatu)');
    linganisha(0, $r2['zimebaki'], 'hakuna aliyebaki');
    linganisha('imekamilika', $r2['simama'], 'kampeni imekamilika');

    $k = smsCampPata($conn, 4, $cid);
    thibitisha(in_array($k['hali'], ['completed', 'partially_failed'], true),
        'hali ya mwisho imewekwa: ' . $k['hali']);

    // Wapokeaji WOTE wamehamishwa kutoka 'pending'.
    $n = (int) $conn->query("SELECT COUNT(*) c FROM sms_campaign_recipients
                              WHERE campaign_id = $cid AND hali = 'pending'")->fetch_assoc()['c'];
    linganisha(0, $n, 'hakuna mpokeaji aliyebaki pending');
}

kikundi('Kampeni DB: ujumbe mtupu wa wapokeaji');

$cid2 = smsCampTengeneza($conn, 4, [
    'jina' => 'Bila mtu', 'ujumbe' => 'Habari', 'lengo' => 'manual',
    'namba_mkono' => '0512345678, 0000',   // zote mbovu
], 4);
$r = smsCampThibitisha($conn, 4, $cid2);
thibitisha($r['ok'], 'kuthibitisha kumefanikiwa hata bila mpokeaji');
linganisha(0, $r['wapokeaji'], 'wapokeaji sifuri');
linganisha('draft', $r['hali'], 'bila mpokeaji hali INABAKI draft (haiwezi kutumwa)');
thibitisha($r['tahadhari'] !== null, 'tahadhari imetolewa');

$r = smsCampAnzisha($conn, 4, $cid2, true);
thibitisha($r['ok'] === false, 'kampeni bila mpokeaji HAIANZI');

foreach (['sms_campaign_recipients', 'sms_campaigns', 'sms_messages'] as $t) {
    $conn->query("DROP TABLE IF EXISTS $t");
}
