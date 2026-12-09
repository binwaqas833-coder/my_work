<?php
/**
 * tests/test_ppp_gateway.php — malipo ya PPPoE kupitia lango
 *
 * Endesha:  TEST_DB=tech5g_test php tests/run.php
 *
 * Hapa ndipo pesa inapita, kwa hiyo majaribio yanalenga mambo
 * YALIYOKWISHA KUGHARIMU pesa halisi kwenye mfumo huu:
 *
 *   1. Snippe akirudisha reference ileile, siku zinaongezwa MARA MOJA.
 *   2. Kiasi kisicholingana HAKIONGEZI siku, na HAKIITWI 'failed'.
 *   3. Siku zinatoka kwenye PLAN, siyo kwenye fomu.
 *   4. 'failed' ina maana moja: mteja hakulipa.
 */
$ROOT = dirname(__DIR__);

$db = getenv('TEST_DB');
if (!$db) {
    kikundi('PPPoE lango: imerukwa (weka TEST_DB)');
    return;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli(getenv('DB_HOST') ?: 'localhost', getenv('DB_USER') ?: 'root',
                   getenv('DB_PASS') ?: '', $db);

// ── Mazingira ya majaribio ──
// snippe_client.php na payment_helper.php HAZIPAKIWI: zinahitaji
// mtandao na jedwali za vocha. Tunapakia ppp_helper.php pekee na
// kuandika pppKamilishaKwaLango() upya kwa ndani? HAPANA - hiyo
// ingekuwa kujaribu nakala, siyo code halisi. Badala yake tunaunda
// jedwali ambazo code halisi inazihitaji.
foreach (['ppp_payments', 'ppp_customers', 'ppp_plans', 'ppp_profiles',
          'gateway_payment_claims', 'ppp_expiry_runs'] as $t)
    $conn->query("DROP TABLE IF EXISTS $t");

$conn->query("CREATE TABLE ppp_profiles (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NOT NULL,
    jina VARCHAR(100) NOT NULL, rate_limit VARCHAR(100) NULL,
    bei_ya_mwezi DECIMAL(12,2) DEFAULT 0, imewashwa TINYINT(1) DEFAULT 1,
    imesawazishwa TINYINT(1) DEFAULT 0, mikrotik_id VARCHAR(50) NULL)");
$conn->query("CREATE TABLE ppp_plans (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, profile_id INT NOT NULL,
    jina VARCHAR(150) NOT NULL, bei DECIMAL(12,2) NOT NULL, bei_ya_ofa DECIMAL(12,2) NULL,
    mzunguko ENUM('daily','weekly','monthly','quarterly','biannual','annual','custom')
        DEFAULT 'monthly',
    siku INT DEFAULT 30, mpangilio INT DEFAULT 0, imewashwa TINYINT(1) DEFAULT 1)");
$conn->query("CREATE TABLE ppp_customers (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NOT NULL,
    profile_id INT NOT NULL, plan_id INT NULL, username VARCHAR(100) NOT NULL,
    password_enc VARBINARY(512) NOT NULL, service VARCHAR(50) DEFAULT 'pppoe',
    jina_kamili VARCHAR(200) NULL, simu VARCHAR(20) NULL, barua_pepe VARCHAR(190) NULL,
    static_ip VARCHAR(45) NULL, mac_address VARCHAR(17) NULL,
    bei_maalum DECIMAL(12,2) NULL, paid_until DATETIME NULL,
    malipo_ya_mwisho_tarehe DATETIME NULL, malipo_ya_mwisho_kiasi DECIMAL(12,2) NULL,
    hali ENUM('active','suspended','disabled','expired') DEFAULT 'active',
    imesawazishwa TINYINT(1) DEFAULT 0, mikrotik_id VARCHAR(50) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$conn->query("CREATE TABLE ppp_payments (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, customer_id INT NOT NULL,
    kiasi DECIMAL(12,2) NOT NULL, simu VARCHAR(20) NOT NULL,
    order_reference VARCHAR(100) NOT NULL, payment_reference VARCHAR(100) NULL,
    gateway_reference VARCHAR(64) NULL, njia VARCHAR(50) DEFAULT 'snippe',
    hali ENUM('pending','completed','failed','expired','duplicate') DEFAULT 'pending',
    kosa VARCHAR(255) NULL,
    siku INT DEFAULT 30, paid_until_kabla DATETIME NULL, paid_until_baada DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, completed_at DATETIME NULL,
    UNIQUE KEY uq_order_ref (order_reference), KEY idx_gw (gateway_reference))");
// Jedwali LILE LILE la vocha - ndiyo hoja kuu ya kulitumia tena.
$conn->query("CREATE TABLE gateway_payment_claims (
    gateway_reference VARCHAR(64) PRIMARY KEY, transaction_id VARCHAR(64) NOT NULL,
    claimed_at DATETIME DEFAULT CURRENT_TIMESTAMP)");

$conn->query("INSERT INTO ppp_profiles (id,user_id,router_id,jina,rate_limit)
              VALUES (1,7,1,'10M','10M/10M')");
$conn->query("INSERT INTO ppp_plans (id,user_id,profile_id,jina,bei,mzunguko,siku)
              VALUES (1,7,1,'Mwezi',30000,'monthly',30),
                     (2,7,1,'Mwaka',300000,'annual',365),
                     (3,7,1,'Maalum',5000,'custom',7)");
$conn->query("INSERT INTO ppp_customers (id,user_id,router_id,profile_id,plan_id,username,password_enc,simu,paid_until)
              VALUES (1,7,1,1,1,'juma','x','0712345678','2026-12-20 12:00:00'),
                     (2,7,1,1,1,'asha','x','0713000000',NULL),
                     (3,9,1,1,1,'wamwingine','x','0714000000',NULL)");

require_once $ROOT . '/ppp_helper.php';

// Tunapakia ppp_payment_helper.php kwa mkono BILA snippe_client.php
// (inahitaji mtandao) na bila payment_helper.php (inahitaji jedwali
// za vocha). daiMalipoYaGateway() ni kitu kimoja tunachokihitaji
// kutoka huko, na tunaiandika ILE ILE hapa - PRIMARY KEY ndiyo
// mantiki yote, kwa hiyo hakuna kinachopotea.
if (!function_exists('daiMalipoYaGateway')) {
    function daiMalipoYaGateway($conn, string $gateway_reference, string $transaction_id): string
    {
        try {
            $ins = $conn->prepare("INSERT INTO gateway_payment_claims
                                    (gateway_reference, transaction_id) VALUES (?, ?)");
            $ins->bind_param('ss', $gateway_reference, $transaction_id);
            $ins->execute(); $ins->close();
            return $transaction_id;
        } catch (\Throwable $e) {
            $q = $conn->prepare("SELECT transaction_id FROM gateway_payment_claims
                                  WHERE gateway_reference = ? LIMIT 1");
            $q->bind_param('s', $gateway_reference);
            $q->execute();
            $row = $q->get_result()->fetch_assoc();
            $q->close();
            return $row['transaction_id'] ?? '';
        }
    }
}
if (!function_exists('snippeNetworkName')) {
    function snippeNetworkName(string $n): ?string { return str_starts_with($n, '07') ? 'Test' : null; }
}
if (!function_exists('snippeCreatePayment')) {
    function snippeCreatePayment(string $s, float $k, string $e, string $j = '', string $m = ''): array {
        return $GLOBALS['__snippe_jibu'] ?? ['ok' => true, 'sent' => true,
            'reference' => 'SNP-' . $e, 'status' => 'pending', 'definitive' => true, 'error' => ''];
    }
}
if (!function_exists('snippePaymentStatus')) {
    function snippePaymentStatus(string $r): array { return $GLOBALS['__snippe_hali']
        ?? ['ok' => true, 'status' => 'pending', 'error' => '']; }
}
require_once $ROOT . '/ppp_payment_helper.php';

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: siku na bei zinatoka kwenye PLAN, siyo fomu');

$mteja = pppPataMteja2($conn, 7, 1);
$h = pppHesabuOmbi($conn, 7, $mteja, 1);
linganisha(30,      $h['siku'],  'plan ya mwezi inatoa siku 30');
linganisha(30000.0, $h['kiasi'], 'na bei 30,000');

$h = pppHesabuOmbi($conn, 7, $mteja, 2);
linganisha(365, $h['siku'], 'plan ya mwaka inatoa siku 365');

$h = pppHesabuOmbi($conn, 7, $mteja, 3);
linganisha(7, $h['siku'], "'custom' pekee hutumia safu ya siku");

$kosa = null;
try { pppHesabuOmbi($conn, 7, $mteja, 999); }
catch (RuntimeException $e) { $kosa = $e->getMessage(); }
thibitisha($kosa !== null, 'plan ya mtu mwingine inakataliwa');

// bei_maalum inashinda plan
$conn->query("UPDATE ppp_customers SET bei_maalum=12000 WHERE id=1");
$h = pppHesabuOmbi($conn, 7, pppPataMteja2($conn, 7, 1), 1);
linganisha(12000.0, $h['kiasi'], 'bei maalum ya mteja inashinda bei ya plan');
linganisha(30,      $h['siku'],  'lakini siku ZINABAKI za plan');
$conn->query("UPDATE ppp_customers SET bei_maalum=NULL WHERE id=1");

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: ombi lile lile HALIUNDI malipo mawili');

$r1 = pppAnzishaMalipo($conn, 7, 1, 1, '0712345678');
thibitisha($r1['ok'] === true,      'ombi la kwanza limefanikiwa');
thibitisha($r1['nakala'] === false, 'na siyo nakala');
$ref1 = $r1['ombi']['order_reference'];
thibitisha(str_starts_with($ref1, 'PPP-'), 'rejea inaanza PPP- (webhook inaitambua)');
thibitisha(strlen($ref1) <= 30, 'rejea ni herufi 30 au chini (kikomo cha Idempotency-Key)');

$r2 = pppAnzishaMalipo($conn, 7, 1, 1, '0712345678');
thibitisha($r2['nakala'] === true, 'ombi la PILI mara moja ni NAKALA');
linganisha($ref1, $r2['ombi']['order_reference'], 'na linarudisha ombi la ZAMANI');
linganisha(1, (int) $conn->query("SELECT COUNT(*) FROM ppp_payments
                                   WHERE customer_id=1 AND hali='pending'")->fetch_row()[0],
    'kuna rekodi MOJA ya pending, siyo mbili');

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: reference ileile ya Snippe = siku za MARA MOJA');

// Mteja 2 analipia; Snippe inarudisha reference ya mteja 1.
$GLOBALS['__snippe_jibu'] = ['ok' => true, 'sent' => true, 'reference' => 'SNP-' . $ref1,
    'status' => 'pending', 'definitive' => true, 'error' => ''];
$conn->query("UPDATE ppp_payments SET gateway_reference='SNP-$ref1' WHERE order_reference='$ref1'");

$r3 = pppAnzishaMalipo($conn, 7, 2, 1, '0713000000');
thibitisha($r3['nakala'] === true, 'reference ya mtu mwingine = nakala');
$nakala = $conn->query("SELECT hali, kosa FROM ppp_payments
                         WHERE customer_id=2 ORDER BY id DESC LIMIT 1")->fetch_assoc();
linganisha('duplicate', $nakala['hali'], "rekodi ya pili ni 'duplicate'");
thibitisha($nakala['hali'] !== 'failed',
    "SIYO 'failed' - 'failed' ina maana MTEJA HAKULIPA");
unset($GLOBALS['__snippe_jibu']);

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: kukamilisha huongeza siku MARA MOJA');

$kabla = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=1")->fetch_row()[0];
$k1 = pppKamilishaKwaLango($conn, $ref1, 'SNP-' . $ref1, 30000.0, 'TZS');
linganisha('completed', $k1['hali'], 'malipo yamekamilika');
$baada = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=1")->fetch_row()[0];
linganisha(strtotime($kabla) + 30 * 86400, strtotime($baada),
    'siku 30 zimeongezwa JUU ya mwisho uliopo');

// Webhook ileile mara ya pili
$k2 = pppKamilishaKwaLango($conn, $ref1, 'SNP-' . $ref1, 30000.0, 'TZS');
linganisha('completed', $k2['hali'], 'webhook ya pili inakubaliwa');
$baada2 = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=1")->fetch_row()[0];
linganisha($baada, $baada2, 'LAKINI siku HAZIJAONGEZWA mara ya pili');

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: claim inazuia reference moja kununua vitu viwili');

$conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (7,2,30000,'0713','PPP-MWIZI',30)");
$kabla2 = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=2")->fetch_row()[0];
$k3 = pppKamilishaKwaLango($conn, 'PPP-MWIZI', 'SNP-' . $ref1, 30000.0, 'TZS');
linganisha('duplicate', $k3['hali'], 'reference iliyodaiwa haiwezi kudaiwa tena');
$baada3 = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=2")->fetch_row()[0];
linganisha($kabla2, $baada3, 'na mteja wa pili HAKUPATA siku za bure');

// Claim ya vocha inazuia PPPoE pia - jedwali ni moja
$conn->query("INSERT INTO gateway_payment_claims (gateway_reference, transaction_id)
              VALUES ('SNP-VOCHA', 'TXN-ABC123')");
$conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (7,2,30000,'0713','PPP-BAADAYE',30)");
$k4 = pppKamilishaKwaLango($conn, 'PPP-BAADAYE', 'SNP-VOCHA', 30000.0, 'TZS');
linganisha('duplicate', $k4['hali'],
    'reference iliyonunua VOCHA haiwezi kununua siku za PPPoE');

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: KIASI lazima kilingane (saini haithibitishi kiasi)');

$conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (7,2,30000,'0713','PPP-KIASI',30)");
$kabla4 = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=2")->fetch_row()[0];
$k5 = pppKamilishaKwaLango($conn, 'PPP-KIASI', 'SNP-KIASI', 1000.0, 'TZS');
linganisha('amount_mismatch', $k5['hali'], 'TSh 1,000 kwenye ombi la 30,000 inakataliwa');
$baada4 = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=2")->fetch_row()[0];
linganisha($kabla4, $baada4, 'hakuna siku zilizoongezwa');
$m = $conn->query("SELECT hali, kosa FROM ppp_payments
                    WHERE order_reference='PPP-KIASI'")->fetch_assoc();
linganisha('pending', $m['hali'],
    "inabaki 'pending': pesa IMEINGIA, mtu LAZIMA aiangalie");
thibitisha(str_contains($m['kosa'], 'HAKILINGANI'), 'na sababu imeandikwa');

// Sarafu isiyo TZS
$conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (7,2,30000,'0713','PPP-USD',30)");
$k6 = pppKamilishaKwaLango($conn, 'PPP-USD', 'SNP-USD', 30000.0, 'USD');
linganisha('amount_mismatch', $k6['hali'], 'kiasi sahihi kwa sarafu MBAYA inakataliwa');

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: mipaka ya reseller');

$r = pppAnzishaMalipo($conn, 7, 3, 1, '0714000000');
thibitisha($r['ok'] === false, 'reseller hawezi kuanzisha malipo ya mteja asiye wake');
linganisha(0, (int) $conn->query("SELECT COUNT(*) FROM ppp_payments
                                   WHERE customer_id=3")->fetch_row()[0],
    'na hakuna rekodi iliyoandikwa');

thibitisha(pppPataMalipo($conn, 9, 1) === null,
    'reseller mwingine haoni malipo ya mteja asiye wake');

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE lango: namba mbovu na kiasi kidogo');

$r = pppAnzishaMalipo($conn, 7, 2, 1, '255712345678x');
thibitisha($r['ok'] === false, 'namba isiyo ya mtandao unaojulikana inakataliwa');

$conn->query("INSERT INTO ppp_plans (id,user_id,profile_id,jina,bei,mzunguko,siku)
              VALUES (9,7,1,'Ndogo',100,'monthly',30)");
$kosa = null;
try { pppHesabuOmbi($conn, 7, pppPataMteja2($conn, 7, 2), 9); }
catch (RuntimeException $e) { $kosa = $e->getMessage(); }
thibitisha($kosa !== null && str_contains($kosa, 'chini'),
    'bei chini ya kiwango cha lango inakataliwa kabla ya kuomba');

// ─────────────────────────────────────────────────────────────
kikundi("PPPoE lango: 'failed' ina maana MTEJA HAKULIPA");

$conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (7,2,30000,'0713','PPP-HAKULIPA',30)");
$id = (int) $conn->query("SELECT id FROM ppp_payments
                           WHERE order_reference='PPP-HAKULIPA'")->fetch_row()[0];
pppMarkMalipoFailed($conn, 7, $id, 'Mteja hakuingiza PIN.');
$m = $conn->query("SELECT hali FROM ppp_payments WHERE id=$id")->fetch_assoc();
linganisha('failed', $m['hali'], "ombi lisilokamilika ni 'failed'");

// Malipo yaliyokamilika HAYAGUSWI
pppMarkMalipoFailed($conn, 7, 1, 'jaribio la kuharibu');
$m = $conn->query("SELECT hali FROM ppp_payments WHERE id=1")->fetch_assoc();
linganisha('completed', $m['hali'],
    'malipo yaliyokwisha kamilika HAYAWEZI kuitwa failed - pesa imeingia');

// ─────────────────────────────────────────────────────────────
kikundi("PPPoE kukata muda: 'expired' haiandikwi mpaka router ikubali");

$conn->query("DROP TABLE IF EXISTS ppp_expiry_runs");
$conn->query("CREATE TABLE ppp_expiry_runs (
    id INT AUTO_INCREMENT PRIMARY KEY, customer_id INT NOT NULL, user_id INT NOT NULL,
    router_id INT NOT NULL, paid_until DATETIME NULL,
    matokeo ENUM('imekatwa','router_haipatikani','lango_limekataa','kosa') NOT NULL,
    maelezo VARCHAR(255) NULL, occurred_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

$conn->query("INSERT INTO ppp_customers (id,user_id,router_id,profile_id,plan_id,username,password_enc,paid_until,hali,imesawazishwa)
              VALUES (20,7,1,1,1,'kaisha','x','2026-11-01 00:00:00','active',1)");
$aliyeisha = pppPataMteja2($conn, 7, 20);

// ── Router chini ──
$maelezo = null;
$matokeo = pppKataMtejaAliyeisha($conn, $aliyeisha, null, $maelezo);
linganisha('router_haipatikani', $matokeo, 'router chini: matokeo ni router_haipatikani');
linganisha('active',
    $conn->query("SELECT hali FROM ppp_customers WHERE id=20")->fetch_row()[0],
    "mteja ANABAKI 'active' - database haisemi uongo kuwa amekatwa");

// ── Router ipo lakini lango la kuandika linakataa ──
// PPP_WRITE ya kweli inahitaji backup inayolingana. Hakuna backup,
// kwa hiyo lango LAZIMA likatae - na mteja abaki 'active'.
// Router bandia: inasoma kama ya kweli (snapshot inahitaji sehemu
// hizi) na inakumbuka kila andiko, ili tuone kama lango liliruhusu.
// $connected ni LAZIMA - pppWriteAllowed() huikagua kwanza.
class RouterBandia
{
    public $connected = true;
    public array $ameandika = [];
    private array $soma;

    public function __construct()
    {
        $this->soma = [
            '/system/identity/print' => [['name' => 'R1']],
            // Tano au zaidi: RTR_BACKUP_MIN_MISTARI inakataa snapshot
            // fupi mno - backup ya mistari miwili siyo backup.
            '/interface/print' => [['.id'=>'*1','name'=>'e1','dynamic'=>'false'],
                                   ['.id'=>'*2','name'=>'e2','dynamic'=>'false'],
                                   ['.id'=>'*3','name'=>'e3','dynamic'=>'false'],
                                   ['.id'=>'*4','name'=>'e4','dynamic'=>'false'],
                                   ['.id'=>'*5','name'=>'e5','dynamic'=>'false']],
            '/ppp/profile/print' => [['.id'=>'*P','name'=>'10M','rate-limit'=>'10M/10M']],
            '/ppp/secret/print' => [['.id'=>'*S','name'=>'kaisha',
                                     'password'=>'siri','profile'=>'10M']],
            '/ppp/active/print' => [['.id'=>'*A','name'=>'kaisha']],
        ];
    }

    public function comm(string $amri, array $args = [])
    {
        if (str_ends_with($amri, '/print')) return $this->soma[$amri] ?? [];
        $this->ameandika[] = $amri;
        return [];
    }
    public function disconnect() {}
}
$bandia = new RouterBandia();
$matokeo = pppKataMtejaAliyeisha($conn, $aliyeisha, $bandia, $maelezo);
linganisha('lango_limekataa', $matokeo, 'bila backup, lango linakataa kuandika');
linganisha('active',
    $conn->query("SELECT hali FROM ppp_customers WHERE id=20")->fetch_row()[0],
    "lango likikataa, mteja ANABAKI 'active'");
linganisha(0, count($bandia->ameandika), 'na HAKUNA amri iliyofika router');

// ── Backup ipo na config inalingana: sasa kukata kunaruhusiwa ──
$conn->query("DROP TABLE IF EXISTS router_config_backups");
$conn->query("CREATE TABLE router_config_backups (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NOT NULL,
    taken_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, chanzo VARCHAR(32) DEFAULT 'manual',
    mistari INT NOT NULL, sha256 CHAR(64) NOT NULL, config_text MEDIUMTEXT NOT NULL)");
$kosa = null;
$bk = pppTakeBackup($conn, 7, 1, $bandia, 'jaribio');
thibitisha($bk['ok'] === true, 'backup imechukuliwa');

$bandia2 = new RouterBandia();
$matokeo = pppKataMtejaAliyeisha($conn, $aliyeisha, $bandia2, $maelezo);
linganisha('imekatwa', $matokeo, 'backup ikilingana, mteja amekatwa');
linganisha('expired',
    $conn->query("SELECT hali FROM ppp_customers WHERE id=20")->fetch_row()[0],
    "SASA tu database inasema 'expired'");
thibitisha(in_array('/ppp/secret/set', $bandia2->ameandika, true),
    'secret imezimwa kwenye router');
thibitisha(in_array('/ppp/active/remove', $bandia2->ameandika, true),
    'NA kipindi hai kimekatwa - kuzima secret pekee humwacha mtandaoni');

// ── Mteja aliyekwisha kukatwa haguswi tena ──
$matokeo = pppKataMtejaAliyeisha($conn, pppPataMteja2($conn, 7, 20), $bandia2, $maelezo);
linganisha(1, (int) $conn->query("SELECT COUNT(*) FROM ppp_customers
                                   WHERE id=20 AND hali='expired'")->fetch_row()[0],
    'kumkata mara ya pili hakubadilishi kitu');

// ── pppWaliokwishaMuda haoni aliyekwisha katwa ──
$waliokwisha = pppWaliokwishaMuda($conn, 7);
$majina = array_column($waliokwisha, 'username');
thibitisha(!in_array('kaisha', $majina, true),
    "aliyekatwa hatokei tena kwenye orodha ya kukatwa");

// ─────────────────────────────────────────────────────────────
kikundi('PPPoE: malipo yakishindikana routerni, HAIFICHWI');

// Mteja aliyelipa, router ikikataa: database HAIPASWI kusema yuko
// hai kimya kimya. Hii ni hitilafu iliyopatikana 2026-12-09 baada
// ya kuendesha validator - imesawazishwa ilibaki 1, kwa hiyo kitufe
// cha Sawazisha (kinaonekana kwa 0 pekee) hakikuonekana, na mteja
// aliyelipa alikaa bila intaneti bila mtu kujua.
$conn->query("INSERT INTO ppp_customers (id,user_id,router_id,profile_id,plan_id,username,password_enc,paid_until,hali,imesawazishwa)
              VALUES (30,7,1,1,1,'alilipa','x','2026-12-25 00:00:00','active',1)");
$conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (7,30,30000,'0713','PPP-ROUTERCHINI',30)");

// Router haipatikani kabisa (API = null)
$r = pppCompletePayment($conn, 7, (int) $conn->query(
    "SELECT id FROM ppp_payments WHERE order_reference='PPP-ROUTERCHINI'")->fetch_row()[0],
    'SNP-RC', null);
thibitisha($r['ok'] === true, 'malipo YANAKAMILIKA hata router ikiwa chini');
thibitisha($r['mpya'] === true, 'na siku zimeongezwa');
thibitisha(!empty($r['onyo']), 'LAKINI onyo limetolewa');
linganisha(0, (int) $conn->query("SELECT imesawazishwa FROM ppp_customers
                                   WHERE id=30")->fetch_row()[0],
    'imesawazishwa=0: kitufe cha Sawazisha kitaonekana');

// Na cron inamwona
$wa = pppWanaohitajiKusawazishwa($conn);
thibitisha(in_array('alilipa', array_column($wa, 'username'), true),
    'cron inamwona mteja aliyelipa ambaye router haimjui');

// Aliyekwisha muda HAYUMO kwenye orodha ya kusawazishwa
$conn->query("INSERT INTO ppp_customers (id,user_id,router_id,profile_id,plan_id,username,password_enc,paid_until,hali,imesawazishwa)
              VALUES (31,7,1,1,1,'kaishamuda','x','2026-11-01 00:00:00','active',0)");
$wa = pppWanaohitajiKusawazishwa($conn);
thibitisha(!in_array('kaishamuda', array_column($wa, 'username'), true),
    'aliyekwisha muda HAYUMO - huyo ni wa kukatwa, siyo wa kusawazishwa');

// Lango likikataa (router ipo lakini backup hailingani): vivyo hivyo
$conn->query("UPDATE ppp_customers SET imesawazishwa=1 WHERE id=30");
$conn->query("DELETE FROM router_config_backups");
$conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (7,30,30000,'0713','PPP-LANGOKATAA',30)");
$bandia3 = new RouterBandia();
$r = pppCompletePayment($conn, 7, (int) $conn->query(
    "SELECT id FROM ppp_payments WHERE order_reference='PPP-LANGOKATAA'")->fetch_row()[0],
    'SNP-LK', $bandia3);
thibitisha($r['ok'] === true, 'lango likikataa, malipo YANABAKI');
linganisha(0, (int) $conn->query("SELECT imesawazishwa FROM ppp_customers
                                   WHERE id=30")->fetch_row()[0],
    'na mteja anawekwa kwenye orodha ya kusawazishwa');
