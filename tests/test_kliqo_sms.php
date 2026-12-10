<?php
/**
 * tests/test_kliqo_sms.php — SMS kupitia Kliqo
 *
 * Endesha:  TEST_DB=tech5g_test php tests/run.php
 *
 * Majaribio haya yanalenga mambo MATATU yanayogharimu halisi:
 *
 *  1. BEI. Alama MOJA isiyo ya GSM-7 inapunguza SMS kutoka herufi 160
 *     hadi 70 — SMS moja inakuwa tatu, kwa bei mara tatu. Kila
 *     template inakaguliwa: ni GSM-7, na ni sehemu MOJA.
 *
 *  2. KUTUMA MARA MBILI. Cron inakimbia kila saa. Bila kinga, mteja
 *     mmoja angepata onyo lile lile mara 24 kwa siku, na tungelipia
 *     zote. Kinga ni UNIQUE KEY kwenye reference — inakaguliwa dhidi
 *     ya DB halisi, siyo kwa nadharia.
 *
 *  3. SMS HAIPASWI KUVUNJA KITU KINGINE. smsTuma() haitupi exception
 *     kwa chochote — namba mbaya, lango lililozimwa, jedwali
 *     lililopotea. Mlaji wake ni webhook ya MALIPO; exception hapo
 *     ingefanya Snippe wajaribu tena malipo yaliyofanikiwa.
 */
$ROOT = dirname(__DIR__);

require_once $ROOT . '/config.php';
require_once $ROOT . '/kliqo_client.php';
require_once $ROOT . '/sms_helper.php';

kikundi('Kliqo: namba za simu');

linganisha('0712345678', kliqoLocalPhone('255712345678'), 'kimataifa -> ndani');
linganisha('0712345678', kliqoLocalPhone('+255 712 345 678'), '+255 na nafasi -> ndani');
linganisha('0712345678', kliqoLocalPhone('712345678'), 'bila sifuri -> ndani');
linganisha('0712345678', kliqoLocalPhone('0712345678'), 'ndani -> ndani (haibadiliki)');
linganisha('255712345678', kliqoMsisdn('0712345678'), 'ndani -> kimataifa');

thibitisha(kliqoPhoneValid('0712345678'), 'Yas inakubaliwa');
thibitisha(kliqoPhoneValid('0620360300'), 'Halotel inakubaliwa');
thibitisha(kliqoPhoneValid('0784000111'), 'Airtel inakubaliwa');

// Hii ni tofauti ya KUSUDIO na snippeNetworkName(): TTCL hawana mobile
// money, lakini SMS inawafikia. Kutumia ramani ya malipo hapa
// kungemnyima mteja wa TTCL taarifa zake bila sababu.
thibitisha(kliqoPhoneValid('0732000111'), 'TTCL INAKUBALIWA kwa SMS (tofauti na malipo)');

thibitisha(!kliqoPhoneValid('0512345678'), 'kianzio kisicho halali kinakataliwa');
thibitisha(!kliqoPhoneValid('071234567'),  'namba fupi inakataliwa');
thibitisha(!kliqoPhoneValid('07123456789'),'namba ndefu inakataliwa');
thibitisha(!kliqoPhoneValid(''),           'namba tupu inakataliwa');

kikundi('Kliqo: sehemu na bei');

thibitisha(kliqoNiGsm7('Tech5G: Habari Amiri, lipia TSh 12,500.'), 'Kiswahili cha kawaida ni GSM-7');
thibitisha(!kliqoNiGsm7('Tech5G: asante 🙏'), 'emoji SIYO GSM-7');
thibitisha(!kliqoNiGsm7('Tech5G: muda umeisha — lipia'), 'em-dash SIYO GSM-7');

linganisha(1, kliqoSegments(str_repeat('a', 160)), 'herufi 160 = sehemu 1');
linganisha(2, kliqoSegments(str_repeat('a', 161)), 'herufi 161 = sehemu 2');
linganisha(0, kliqoSegments(''), 'ujumbe mtupu = sehemu 0');

// UCS-2: mpaka ni 70, siyo 160.
thibitisha(kliqoSegments(str_repeat('a', 80) . '🙏') > 1, 'emoji + herufi 80 = sehemu zaidi ya 1');

// MPAKA WA KWELI WA UCS-2, na ndiyo mtego: emoji ni KIPANDE MBILI cha
// UTF-16, hivyo mb_strlen INADANGANYA. Herufi 69 + emoji = mb_strlen
// 70 (inaonekana inatosha) lakini ni vipande 71 = SMS MBILI. Herufi 68
// + emoji = vipande 70 = SMS MOJA. Majaribio haya mawili ndiyo
// yanayolinda hesabu ya UTF-16 isirudi kuwa mb_strlen.
linganisha(1, kliqoSegments(str_repeat('a', 68) . '🙏'),
    'herufi 68 + emoji = vipande 70 = sehemu 1');
linganisha(2, kliqoSegments(str_repeat('a', 69) . '🙏'),
    'herufi 69 + emoji = vipande 71 = sehemu 2 (mb_strlen ingesema 70!)');

// Alfabeti ya GSM-7 lazima ijumuishe hizi. Zilikuwa zimepotea kimya
// kimya kwa sababu "$¥èéùìòÇ" kwenye nukuu mbili ni VARIABLE ya PHP.
thibitisha(kliqoNiGsm7('@£$¥èéùìòÇ'), 'herufi za sarafu/lafudhi ni GSM-7');
thibitisha(kliqoNiGsm7('¤§¿äöñüàÄÖÑÜßÉ'), 'herufi za Kilatini zenye lafudhi ni GSM-7');
thibitisha(kliqoNiGsm7('ΔΦΓΛΩΠΨΣΘΞ'), 'herufi za Kigiriki za GSM ni GSM-7');

// Herufi hizi zinachukua nafasi MBILI kwenye GSM-7.
thibitisha(kliqoSegments(str_repeat('{', 81)) === 2, '{ x81 = sehemu 2 (inachukua nafasi mbili)');

kikundi('Kliqo: template zinatoshea SMS MOJA');

$templates = [
    'onyo'            => smsTemplatePppOnyo('Amiri Mussa', '2026-12-15', 25000),
    'imeisha'         => smsTemplatePppImeisha('Amiri Mussa', 25000),
    'malipo'          => smsTemplatePppMalipo('Amiri Mussa', 25000, '2027-01-15'),
    'malipo_offline'  => smsTemplatePppMalipoOffline('Amiri Mussa', 25000),
    'jaribio'         => smsTemplateJaribio(),
];

foreach ($templates as $jina => $t) {
    thibitisha(kliqoNiGsm7($t), "template '$jina' ni GSM-7 (bei ya 160, siyo 70)");
    thibitisha(kliqoSegments($t) === 1,
        "template '$jina' ni sehemu MOJA (" . mb_strlen($t) . " herufi)");
    thibitisha(strpos($t, 'Tech5G') === 0, "template '$jina' inaanza na 'Tech5G'");
}

// Jina refu halipaswi kuvunja bajeti. Jina la herufi 40 ni halisi
// (watu wanaandika majina matatu kamili).
$t = smsTemplatePppOnyo(str_repeat('M', 40), '2026-12-15', 25000);
thibitisha(kliqoSegments($t) === 1, 'onyo lenye jina la herufi 40 bado ni sehemu MOJA');

kikundi('Kliqo: template za hotspot na reseller');

// Hizi ni SMS za wateja HALISI (hotspot ~69 vocha/siku). Jina la
// reseller, label ya router na kodi ya vocha zote zinatoka kwa
// watumiaji, hivyo zinajaribiwa kwa HALI MBAYA ZAIDI: data ndefu
// kupita kiasi. Sehemu mbili = bei mara mbili kwa SMS 1,350 za mwezi.
$hotspot = [
    'vocha'            => smsTemplateVocha('SK-609909', 30),
    'vocha_kodi_ndefu' => smsTemplateVocha('ABCD-123456789012345678', 1),
    'vocha_onyo'       => smsTemplateVochaOnyo('SK-609909', '2026-12-15'),
    'vocha_onyo_ndefu' => smsTemplateVochaOnyo('ABCD-123456789012345678', '2026-12-15'),
    'vocha_imeisha'    => smsTemplateVochaImeisha('ABCD-123456789012345678'),
    'karibu'           => smsTemplateResellerKaribu('Hafidh Daddy'),
    'karibu_jina_refu' => smsTemplateResellerKaribu(str_repeat('M', 60)),
    'usajili'          => smsTemplateUsajiliHai(str_repeat('N', 60), '2027-12-09'),
    'cashout'          => smsTemplateCashOut(9999999, '255712345678'),
    'router_down'      => smsTemplateRouterHali(str_repeat('R', 60), true),
    'router_up'        => smsTemplateRouterHali(str_repeat('R', 60), false),
];
foreach ($hotspot as $jina => $t) {
    thibitisha(kliqoNiGsm7($t), "template '$jina' ni GSM-7");
    thibitisha(kliqoSegments($t) === 1,
        "template '$jina' ni sehemu MOJA (" . mb_strlen($t) . " herufi)");
    thibitisha(strpos($t, 'Tech5G') === 0, "template '$jina' inaanza na 'Tech5G'");
}

// Kodi ya vocha LAZIMA ionekane - huo ndiyo kusudi lote la SMS hii.
thibitisha(strpos(smsTemplateVocha('SK-609909', 1), 'SK-609909') !== false,
    'SMS ya vocha INA kodi (ndiyo kusudi lake)');
// Ujumbe wa router uliozima unataja kwamba pesa HAZIPOTEI - hilo ndiyo
// swali la kwanza la reseller.
thibitisha(strpos(smsTemplateRouterHali('X', true), 'HAZIPOTEI') !== false,
    'SMS ya router iliyozima inasema pesa HAZIPOTEI');

linganisha('siku 1',  smsMuda(1),  'siku 1');
linganisha('wiki 1',  smsMuda(7),  'wiki 1');
linganisha('mwezi 1', smsMuda(30), 'mwezi 1');
linganisha('siku 14', smsMuda(14), 'siku 14 (nyingine)');

kikundi('Kliqo: swichi ya kuzima aina');

// Bei haijulikani na vocha ni ~1,350 kwa mwezi, hivyo uwezo wa kuzima
// aina MOJA bila kugusa code ni muhimu.
thibitisha(smsAinaImezimwa('voucher_issued') === (SMS_AINA_ZIMEZIMWA !== ''
    && in_array('voucher_issued', array_map('trim', explode(',', strtolower(SMS_AINA_ZIMEZIMWA))), true)),
    'smsAinaImezimwa inakubaliana na SMS_AINA_ZIMEZIMWA');
thibitisha(smsAinaImezimwa('aina_isiyopo') === false, 'aina isiyo kwenye orodha HAIJAZIMWA');

kikundi('Kliqo: reference');

linganisha('SMS-PPPEXP-412-' . date('Ymd'), smsRef('pppexp', 412), 'reference ya kila siku');
linganisha(smsRef('pppexp', 412), smsRef('pppexp', 412), 'reference ILE ILE siku moja');
thibitisha(smsRef('pppexp', 412) !== smsRef('pppexp', 413), 'wateja tofauti = reference tofauti');
linganisha('SMS-PAY-99', smsRef('pay', 99, ''), 'kipindi tupu = reference ya mara moja kabisa');
thibitisha(mb_strlen(smsRef('aina', str_repeat('x', 200))) <= 64,
    'reference haipiti herufi 64 (VARCHAR na Idempotency-Key)');

// ══════════════════════════════════════════════════════════════════
//  DB halisi
// ══════════════════════════════════════════════════════════════════

$db = getenv('TEST_DB');
if (!$db) {
    kikundi('Kliqo DB: imerukwa (weka TEST_DB)');
    return;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli(getenv('DB_HOST') ?: 'localhost', getenv('DB_USER') ?: 'root',
                   getenv('DB_PASS') ?: '', $db);
$conn->set_charset('utf8mb4');

$conn->query("DROP TABLE IF EXISTS sms_messages");
$conn->query("DROP TABLE IF EXISTS sms_webhook_events");

// Schema ILE ILE ya migrations/2026-12-09_kliqo_sms.sql.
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
$conn->query("CREATE TABLE sms_webhook_events (
    event_id VARCHAR(128) NOT NULL PRIMARY KEY, aina VARCHAR(64) NOT NULL,
    payload TEXT NULL, received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)");

kikundi('Kliqo DB: kinga ya kutuma mara mbili');

$ref = smsRef('pppexp', 777);
$id1 = smsAndikaOmbi($conn, $ref, '0712345678', 'Jaribio', 'test', 4);
thibitisha($id1 !== null && $id1 > 0, 'ombi la kwanza linaandikwa');

// Hii ndiyo kinga: INSERT ya pili ya reference ileile. KABLA ya
// mtandao, siyo baada.
$id2 = smsAndikaOmbi($conn, $ref, '0712345678', 'Jaribio', 'test', 4);
linganisha(null, $id2, 'reference ileile INAKATALIWA (duplicate key)');

$id3 = smsAndikaOmbi($conn, smsRef('pppexp', 778), '0712345679', 'Jaribio', 'test', 4);
thibitisha($id3 !== null, 'reference tofauti inaandikwa');

$n = $conn->query("SELECT COUNT(*) c FROM sms_messages WHERE reference = '$ref'")
          ->fetch_assoc()['c'];
linganisha(1, (int) $n, 'kuna rekodi MOJA pekee kwa reference hiyo');

kikundi('Kliqo DB: smsTuma haitupi exception KAMWE');

// Namba mbaya: jibu la array, siyo exception.
$r = smsTuma($conn, '0512345678', 'Jaribio', smsRef('bad', 1), 'test', 4);
thibitisha(is_array($r), 'namba mbaya inarudisha array');
thibitisha($r['ok'] === false, 'namba mbaya: ok = false');
linganisha('bad_phone', $r['hali'], 'namba mbaya: hali = bad_phone');

// Jedwali lililopotea: bado array, siyo exception. Hii ndiyo njia
// ambayo webhook ya malipo ingeiona kama mambo yameharibika sana.
$conn->query("RENAME TABLE sms_messages TO sms_messages_hifadhi");
$r = smsTuma($conn, '0712345678', 'Jaribio', smsRef('nomesa', 1), 'test', 4);
thibitisha(is_array($r), 'jedwali lililopotea inarudisha array, SIYO exception');
thibitisha($r['ok'] === false, 'jedwali lililopotea: ok = false');
linganisha('exception', $r['hali'], 'jedwali lililopotea: hali = exception (imenaswa)');
$conn->query("RENAME TABLE sms_messages_hifadhi TO sms_messages");

kikundi('Kliqo DB: lango lililozimwa HALITUMI');

if (KLIQO_ENABLED) {
    // Key ipo kwenye mazingira haya; hatutumi SMS halisi kwenye
    // majaribio. Tunaruka badala ya kutumia pesa.
    thibitisha(true, 'imerukwa: KLIQO_API_KEY ipo, hatutumi SMS halisi');
} else {
    $ref_off = smsRef('off', 1, '');
    $r = smsTuma($conn, '0712345678', smsTemplateJaribio(), $ref_off, 'test', 4);
    linganisha('skipped', $r['hali'], 'lango halipo: hali = skipped');
    thibitisha($r['imetumwa'] === false, 'lango halipo: HAKUNA SMS iliyotumwa');

    $rek = smsPataKwaRef($conn, $ref_off);
    thibitisha($rek !== null, 'rekodi imeandikwa HATA lango lipokuwa halipo');
    linganisha('skipped', $rek['hali'], 'rekodi ya DB inasema skipped');

    // Kutuma tena reference ileile: duplicate, siyo SMS ya pili.
    $r2 = smsTuma($conn, '0712345678', smsTemplateJaribio(), $ref_off, 'test', 4);
    thibitisha($r2['duplicate'] === true, 'jaribio la pili ni duplicate');
    thibitisha($r2['imetumwa'] === true, 'duplicate inasema imetumwa (ILIKWISHA kutumwa)');
}

kikundi('Kliqo DB: hali kutoka jibu la Kliqo');

$ref_ok = smsRef('jibu', 1, '');
$id = smsAndikaOmbi($conn, $ref_ok, '0712345678', 'Jaribio', 'test', 4);

// Jibu la mafanikio: 'queued' ya Kliqo inakuwa 'sent' kwetu.
smsSasishaKutokaJibu($conn, $id, [
    'ok' => true, 'sent' => true, 'http' => 201, 'definitive' => true,
    'error_code' => '', 'error' => '',
    'data' => ['id' => 'sms_abc123', 'status' => 'queued', 'segments' => 1,
               'price_tzs' => '22.0000', 'outcome' => 'waiting'],
]);
$rek = smsPataKwaRef($conn, $ref_ok);
linganisha('sent', $rek['hali'], "'queued' ya Kliqo = 'sent' kwetu");
linganisha('sms_abc123', $rek['kliqo_id'], 'kliqo_id imehifadhiwa');
linganisha('22.0000', $rek['price_tzs'], 'bei imehifadhiwa kama decimal, siyo float');
linganisha(1, (int) $rek['segments'], 'segments kutoka Kliqo (siyo kadirio letu)');

// MTANDAO ULIOKATIKA: hali inabaki 'pending', SIYO 'failed'.
// Hii ni muhimu: SMS inaweza kuwa imeenda na pesa zimekatwa.
// Kusema 'failed' kungesababisha kutuma tena na kulipa mara mbili.
$ref_net = smsRef('net', 1, '');
$id = smsAndikaOmbi($conn, $ref_net, '0712345678', 'Jaribio', 'test', 4);
smsSasishaKutokaJibu($conn, $id, [
    'ok' => false, 'sent' => false, 'http' => 0, 'definitive' => false,
    'error_code' => 'network', 'error' => 'Mtandao: timeout', 'data' => null,
]);
$rek = smsPataKwaRef($conn, $ref_net);
linganisha('pending', $rek['hali'], "mtandao uliokatika = 'pending', SIYO 'failed'");

// SALIO LILIYOISHA (402): hii NI definitive — docs: "Nothing was sent".
$ref_402 = smsRef('salio', 1, '');
$id = smsAndikaOmbi($conn, $ref_402, '0712345678', 'Jaribio', 'test', 4);
smsSasishaKutokaJibu($conn, $id, [
    'ok' => false, 'sent' => true, 'http' => 402, 'definitive' => true,
    'error_code' => 'INSUFFICIENT_BALANCE',
    'error' => 'Not enough credit to send this message.',
    'data' => ['error' => ['code' => 'INSUFFICIENT_BALANCE'], 'required_tzs' => '22.0000'],
]);
$rek = smsPataKwaRef($conn, $ref_402);
linganisha('failed', $rek['hali'], 'salio lililoisha (402) = failed (definitive)');
linganisha('INSUFFICIENT_BALANCE', $rek['error_code'], 'error_code ya Kliqo imehifadhiwa');

kikundi('Kliqo DB: hali kutoka webhook');

$ok = smsSasishaKutokaTukio($conn, 'sms_abc123', '', 'delivered', 'delivered', null);
thibitisha($ok, 'tukio linapata rekodi kwa kliqo_id');
linganisha('delivered', smsPataKwaRef($conn, $ref_ok)['hali'], 'hali imekuwa delivered');

// Tukio la 'sent' lililofika KUCHELEWA halipaswi kurudisha nyuma
// 'delivered'. Matukio hayafiki kwa mpangilio.
smsSasishaKutokaTukio($conn, 'sms_abc123', '', 'sent', 'waiting', null);
linganisha('delivered', smsPataKwaRef($conn, $ref_ok)['hali'],
    "'sent' iliyochelewa HAIRUDISHI 'delivered' nyuma");

// 'failed' INARUHUSIWA kubadilisha 'delivered' — kama mtandao
// umesahihisha taarifa yake, ukweli mpya unashinda.
smsSasishaKutokaTukio($conn, 'sms_abc123', '', 'failed', 'failed', 'Namba imezimwa');
linganisha('failed', smsPataKwaRef($conn, $ref_ok)['hali'], "'failed' INAWEZA kubadilisha 'delivered'");
linganisha('Namba imezimwa', smsPataKwaRef($conn, $ref_ok)['kosa'], 'sababu imehifadhiwa');

// Tukio la SMS tusiyoijua: false, siyo exception.
$ok = smsSasishaKutokaTukio($conn, 'sms_haipo', 'REF-HAIPO', 'delivered', 'delivered', null);
thibitisha($ok === false, 'tukio la SMS isiyojulikana inarudisha false (siyo exception)');

// Kupata kwa reference kama kliqo_id haipo kwenye tukio.
$ok = smsSasishaKutokaTukio($conn, '', $ref_net, 'delivered', 'delivered', null);
thibitisha($ok, 'tukio linapata rekodi kwa reference tukikosa kliqo_id');

kikundi('Kliqo DB: dedupe ya matukio');

$conn->query("INSERT INTO sms_webhook_events (event_id, aina) VALUES ('evt_1', 'sms.delivered')");
$mara_mbili = false;
try {
    $conn->query("INSERT INTO sms_webhook_events (event_id, aina) VALUES ('evt_1', 'sms.delivered')");
} catch (mysqli_sql_exception $e) {
    $mara_mbili = ((int) $e->getCode() === 1062);
}
thibitisha($mara_mbili, 'event id ileile INAKATALIWA (at-least-once delivery)');

kikundi('Kliqo: kuunganisha na PPPoE');

linganisha('Amiri',  smsJinaFupi('Amiri Mussa Juma'), 'jina la kwanza pekee');
linganisha('Amiri',  smsJinaFupi('  Amiri  '), 'nafasi zinaondolewa');
linganisha('mteja',  smsJinaFupi(''), 'jina tupu -> "mteja"');
linganisha('mteja',  smsJinaFupi(null), 'jina null -> "mteja"');
thibitisha(mb_strlen(smsJinaFupi(str_repeat('M', 60))) <= 20, 'jina refu linakatwa herufi 20');

// Jedwali la plans linahitajika kwa smsPppBei().
$conn->query("CREATE TABLE IF NOT EXISTS ppp_plans (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, profile_id INT NOT NULL,
    jina VARCHAR(150) NOT NULL, bei DECIMAL(12,2) NOT NULL,
    bei_ya_ofa DECIMAL(12,2) NULL)");
$conn->query("TRUNCATE ppp_plans");
$conn->query("INSERT INTO ppp_plans (id, user_id, profile_id, jina, bei, bei_ya_ofa)
              VALUES (1, 4, 1, 'Mwezi', 30000, NULL), (2, 4, 1, 'Ofa', 30000, 25000)");

// bei_maalum inashinda kila kitu - sheria ileile ya pppHesabuOmbi().
linganisha(18000.0, smsPppBei($conn, ['bei_maalum' => 18000, 'plan_id' => 1]),
    'bei_maalum inashinda bei ya plan');
linganisha(30000.0, smsPppBei($conn, ['bei_maalum' => null, 'plan_id' => 1]),
    'bei inatoka kwenye plan');
linganisha(25000.0, smsPppBei($conn, ['bei_maalum' => null, 'plan_id' => 2]),
    'bei_ya_ofa inashinda bei');
linganisha(0.0, smsPppBei($conn, ['plan_id' => null]), 'bila plan, bei = 0');
linganisha(0.0, smsPppBei($conn, ['plan_id' => 9999]), 'plan isiyopo, bei = 0 (siyo exception)');

// Mteja BILA namba ya simu: jibu safi, siyo exception, na HAKUNA
// rekodi inayoandikwa (hakuna kitu cha kutuma).
$kabla = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'];
$r = smsPppOnyo($conn, ['id' => 5, 'user_id' => 4, 'simu' => null,
                        'jina_kamili' => 'Amiri', 'paid_until' => '2026-12-15',
                        'plan_id' => 1]);
linganisha('no_phone', $r['hali'], 'mteja bila simu: hali = no_phone');
thibitisha($r['ok'] === false, 'mteja bila simu: ok = false');
$baada = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'];
linganisha($kabla, $baada, 'mteja bila simu: HAKUNA rekodi iliyoandikwa');

if (!KLIQO_ENABLED) {
    // Onyo: reference ina tarehe, hivyo cron inayokimbia mara 288 kwa
    // siku inatuma MARA MOJA. Hii ndiyo kinga inayozuia bili ya SMS 288.
    $mteja = ['id' => 412, 'user_id' => 4, 'simu' => '0712345678',
              'jina_kamili' => 'Amiri Mussa', 'paid_until' => '2026-12-15',
              'plan_id' => 1, 'bei_maalum' => null];

    $r1 = smsPppOnyo($conn, $mteja);
    thibitisha($r1['duplicate'] === false, 'onyo la kwanza: siyo duplicate');
    $r2 = smsPppOnyo($conn, $mteja);
    thibitisha($r2['duplicate'] === true,  'onyo la pili siku ileile: DUPLICATE');
    $r3 = smsPppOnyo($conn, $mteja);
    thibitisha($r3['duplicate'] === true,  'onyo la tatu: bado duplicate');

    $n = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages
                              WHERE aina = 'ppp_expiry_warning'")->fetch_assoc()['c'];
    linganisha(1, $n, 'majaribio MATATU = rekodi MOJA (bili moja, siyo tatu)');

    // Kukatwa ni tukio TOFAUTI na onyo, hivyo reference tofauti -
    // mteja anaweza kupata onyo leo NA taarifa ya kukatwa leo.
    $r = smsPppImeisha($conn, $mteja);
    thibitisha($r['duplicate'] === false, 'taarifa ya kukatwa SIYO duplicate ya onyo');
    linganisha(2, (int) $conn->query("SELECT COUNT(*) c FROM sms_messages
                                       WHERE aina IN ('ppp_expiry_warning','ppp_expired')
                                         AND phone = '0712345678'")
                        ->fetch_assoc()['c'], 'onyo na kukatwa ni SMS mbili tofauti');

    // Malipo: reference inatokana na payment_id (bila tarehe), kwa
    // sababu webhook ya Snippe inajaribu tena mara 5.
    $r1 = smsPppMalipo($conn, $mteja, 25000, '2027-01-09', 9001, false);
    thibitisha($r1['duplicate'] === false, 'SMS ya malipo ya kwanza');
    $r2 = smsPppMalipo($conn, $mteja, 25000, '2027-01-09', 9001, false);
    thibitisha($r2['duplicate'] === true,
        'webhook ikijaribu tena malipo YALE YALE: SMS MOJA');

    // Malipo mengine (payment_id tofauti) = SMS nyingine. Mteja
    // anayelipa mara mbili anapaswa kupata uthibitisho mara mbili.
    $r3 = smsPppMalipo($conn, $mteja, 25000, '2027-02-09', 9002, false);
    thibitisha($r3['duplicate'] === false, 'malipo MENGINE = SMS nyingine');

    // Ujumbe wa router iliyo chini ni TOFAUTI, na ni wa ukweli.
    smsPppMalipo($conn, $mteja, 25000, '2027-03-09', 9003, true);
    $rek = smsPataKwaRef($conn, smsRef('PPPPAY', 9003, ''));
    thibitisha($rek !== null, 'SMS ya malipo-offline imeandikwa');
    thibitisha(strpos($rek['message'], 'hitilafu ya kiufundi') !== false,
        'malipo-offline inasema kuna hitilafu, HAIDAI ameunganishwa');
    thibitisha(strpos($rek['message'], 'Tumepokea') !== false,
        'malipo-offline bado inakiri pesa imepokelewa');
} else {
    thibitisha(true, 'imerukwa: KLIQO_API_KEY ipo, hatutumi SMS halisi');
}

kikundi('Kliqo DB: hotspot na reseller - kutuma mara mbili');

// Aina iliyozimwa inarudi KABLA ya kuandika rekodi, hivyo haiwezi
// kuwa 'duplicate'. Majaribio ya dedupe yanahitaji aina ziwe hai.
$aina_hai = !smsAinaImezimwa('voucher_issued') && !smsAinaImezimwa('cashout_paid')
         && !smsAinaImezimwa('reseller_welcome') && !smsAinaImezimwa('router_alert');

if (!KLIQO_ENABLED && $aina_hai) {
    // VOCHA: reference ni ya voucher_id, BILA tarehe. Vocha moja =
    // SMS moja kabisa. Hii ni muhimu kwa sababu completeVoucherPayment
    // inaweza kufikiwa na webhook YA SNIPPE (inajaribu mara 5), poll ya
    // ukurasa, NA cron ya retry_pending_vouchers - njia TATU kwa vocha
    // moja.
    $r1 = smsVochaImetolewa($conn, 4, 5001, '0712345678', 'SK-609909', 1);
    thibitisha($r1['duplicate'] === false, 'SMS ya vocha ya kwanza');
    $r2 = smsVochaImetolewa($conn, 4, 5001, '0712345678', 'SK-609909', 1);
    thibitisha($r2['duplicate'] === true,
        'njia ya pili kwa vocha ILE ILE: SMS MOJA (webhook+poll+cron)');

    $r3 = smsVochaImetolewa($conn, 4, 5002, '0712345678', 'SK-609910', 1);
    thibitisha($r3['duplicate'] === false, 'vocha NYINGINE = SMS nyingine');

    // Mteja hana namba: HAKUNA rekodi (hakuna kitu kilichoweza kutumwa).
    $kabla = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'];
    $r = smsVochaImetolewa($conn, 4, 5003, null, 'SK-609911', 1);
    linganisha('no_phone', $r['hali'], 'vocha bila namba: no_phone');
    linganisha($kabla, (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'],
        'vocha bila namba: HAKUNA rekodi');

    // CASH-OUT: poll inakimbia kila dakika 5; payout moja = SMS moja.
    $r1 = smsCashOutImelipwa($conn, 4, 77, '0712345678', 50000);
    $r2 = smsCashOutImelipwa($conn, 4, 77, '0712345678', 50000);
    thibitisha($r1['duplicate'] === false && $r2['duplicate'] === true,
        'cash-out: poll inayorudiwa = SMS MOJA');

    // KARIBU: mara moja kwa reseller, milele.
    $r1 = smsResellerKaribu($conn, 9, '0712345678', 'Said');
    $r2 = smsResellerKaribu($conn, 9, '0712345678', 'Said');
    thibitisha($r1['duplicate'] === false && $r2['duplicate'] === true,
        'karibu: kuthibitisha tena = SMS MOJA');

    // ROUTER: reference ina SAA, hivyo router inayoparuka haitumi
    // SMS 100 kwa siku - mara moja kwa saa kwa kila mpito.
    $r1 = smsRouterHali($conn, 4, 12, '0712345678', 'MKOANI 2', true);
    $r2 = smsRouterHali($conn, 4, 12, '0712345678', 'MKOANI 2', true);
    thibitisha($r1['duplicate'] === false && $r2['duplicate'] === true,
        'router: imezima mara mbili saa moja = SMS MOJA');
    // Lakini 'imerudi' ni tukio TOFAUTI na 'imezima'.
    $r3 = smsRouterHali($conn, 4, 12, '0712345678', 'MKOANI 2', false);
    thibitisha($r3['duplicate'] === false, 'router: imerudi ni tukio tofauti na imezima');
} else {
    thibitisha(true, KLIQO_ENABLED
        ? 'imerukwa: KLIQO_API_KEY ipo, hatutumi SMS halisi'
        : 'imerukwa: aina fulani zimezimwa (SMS_AINA_ZIMEZIMWA)');
}

kikundi('Kliqo DB: onyo la vocha (wiki/mwezi pekee)');

// Sheria ya kuchagua: duration_days >= 7, na dirisha linafuata urefu.
// Hii ndiyo query ya expire_vouchers.php awamu ya pili, ikijaribiwa
// dhidi ya DB halisi - kwa sababu hiyo ndiyo inayoamua NANI anapata
// SMS, na kosa hapo ni SMS kwa mtu asiyestahili au ukimya kwa
// anayestahili.
$conn->query("DROP TABLE IF EXISTS vouchers_t");
$conn->query("CREATE TABLE vouchers_t (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, voucher_code VARCHAR(20),
    phone VARCHAR(20), status VARCHAR(12), duration_days INT, expiry_date DATETIME)");

// (siku, saa_hadi_kuisha, inatarajiwa)
$kesi = [
    [1,  2,  false, 'siku 1, saa 2 - HAIPATI onyo (95% ya vocha zote)'],
    [1,  20, false, 'siku 1, saa 20 - HAIPATI onyo'],
    [7,  20, true,  'wiki, saa 20 - INAPATA (dirisha siku 1)'],
    [7,  40, false, 'wiki, saa 40 - BADO (zaidi ya siku 1)'],
    [30, 40, true,  'mwezi, saa 40 - INAPATA (dirisha siku 2)'],
    [30, 60, false, 'mwezi, saa 60 - BADO (zaidi ya siku 2)'],
    [14, 20, true,  'siku 14, saa 20 - INAPATA kama wiki'],
    [14, 40, false, 'siku 14, saa 40 - BADO (dirisha la wiki)'],
];
foreach ($kesi as $i => [$siku, $saa, $tarajiwa, $maelezo]) {
    $conn->query("INSERT INTO vouchers_t (user_id,voucher_code,phone,status,duration_days,expiry_date)
                  VALUES (4,'V$i','0712345678','used',$siku,
                          DATE_ADD(NOW(), INTERVAL $saa HOUR))");
}
// Vocha zisizostahili kwa sababu NYINGINE
$conn->query("INSERT INTO vouchers_t (user_id,voucher_code,phone,status,duration_days,expiry_date)
              VALUES (4,'VNOPH',NULL,'used',30,DATE_ADD(NOW(), INTERVAL 40 HOUR)),
                     (4,'VUNUSED','0712345678','unused',30,NULL),
                     (4,'VEXP','0712345678','used',30,DATE_SUB(NOW(), INTERVAL 1 HOUR))");

$sql = "SELECT voucher_code FROM vouchers_t
         WHERE status='used' AND phone IS NOT NULL AND phone<>''
           AND expiry_date IS NOT NULL AND expiry_date > NOW()
           AND duration_days >= 7
           AND ((duration_days >= 30 AND expiry_date <= DATE_ADD(NOW(), INTERVAL 2 DAY))
             OR (duration_days <  30 AND expiry_date <= DATE_ADD(NOW(), INTERVAL 1 DAY)))";
$zilizopatikana = [];
foreach ($conn->query($sql)->fetch_all(MYSQLI_ASSOC) as $r) {
    $zilizopatikana[$r['voucher_code']] = true;
}

foreach ($kesi as $i => [$siku, $saa, $tarajiwa, $maelezo]) {
    thibitisha(isset($zilizopatikana["V$i"]) === $tarajiwa, $maelezo);
}
thibitisha(!isset($zilizopatikana['VNOPH']),   'bila namba ya simu: HAIPATI');
thibitisha(!isset($zilizopatikana['VUNUSED']), 'haijatumika (hakuna saa inayokwenda): HAIPATI');
thibitisha(!isset($zilizopatikana['VEXP']),    'imeshaisha: HAIPATI onyo (inapata ya kukatwa)');

// Onyo ni mara MOJA kabisa: cron ya dakika 5 + dirisha la siku 2
// = mizunguko 576 kwa vocha moja.
if (!KLIQO_ENABLED && !smsAinaImezimwa('voucher_warning')) {
    $r1 = smsVochaOnyo($conn, 4, 7001, '0712345678', 'SK-700100', '2026-12-15');
    $r2 = smsVochaOnyo($conn, 4, 7001, '0712345678', 'SK-700100', '2026-12-15');
    thibitisha($r1['duplicate'] === false && $r2['duplicate'] === true,
        'onyo la vocha ni mara MOJA (mizunguko 576 -> SMS 1)');
    // Onyo na taarifa ya kukatwa ni matukio TOFAUTI ya vocha ILE ILE.
    $r3 = smsVochaImeisha($conn, 4, 7001, '0712345678', 'SK-700100');
    thibitisha($r3['duplicate'] === false,
        'onyo na kukatwa ni SMS mbili tofauti kwa vocha moja');
}

$conn->query("DROP TABLE IF EXISTS vouchers_t");

kikundi('Kliqo DB: aina iliyozimwa HAIACHI rekodi');

// Endesha kwa SMS_AINA_ZIMEZIMWA="voucher_issued" ili kuona hii
// ikifanya kazi. Bila hiyo, tunakagua tu kwamba haijazimwa.
if (smsAinaImezimwa('voucher_issued')) {
    $kabla = (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'];
    $r = smsVochaImetolewa($conn, 4, 6001, '0712345678', 'SK-700001', 1);
    linganisha('imezimwa', $r['hali'], 'aina iliyozimwa: hali = imezimwa');
    thibitisha($r['imetumwa'] === false, 'aina iliyozimwa: HAKUNA SMS');
    linganisha($kabla, (int) $conn->query("SELECT COUNT(*) c FROM sms_messages")->fetch_assoc()['c'],
        'aina iliyozimwa: HAKUNA rekodi iliyoandikwa');
} else {
    thibitisha(smsAinaImezimwa('voucher_issued') === false,
        'voucher_issued haijazimwa kwenye mazingira haya');
}

$conn->query("DROP TABLE IF EXISTS sms_messages");
$conn->query("DROP TABLE IF EXISTS sms_webhook_events");
