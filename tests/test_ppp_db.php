<?php
/**
 * tests/test_ppp_db.php — PPPoE dhidi ya database halisi
 *
 * Endesha:  TEST_DB=tech5g_test php tests/run.php
 * Bila TEST_DB majaribio haya yanarukwa (hayagusi production).
 */
$ROOT = dirname(__DIR__);
require_once $ROOT . '/ppp_helper.php';

$db = getenv('TEST_DB');
if (!$db) {
    kikundi('PPPoE DB: imerukwa (weka TEST_DB)');
    return;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = new mysqli(getenv('DB_HOST') ?: 'localhost', getenv('DB_USER') ?: 'root',
                   getenv('DB_PASS') ?: '', $db);

foreach (['ppp_payments', 'ppp_customers', 'router_config_backups'] as $t)
    $conn->query("DROP TABLE IF EXISTS $t");

$conn->query("CREATE TABLE ppp_customers (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NOT NULL,
    profile_id INT NOT NULL, plan_id INT NULL, username VARCHAR(100) NOT NULL,
    password_enc VARBINARY(512) NOT NULL, service VARCHAR(50) DEFAULT 'pppoe',
    jina_kamili VARCHAR(200) NULL, simu VARCHAR(20) NULL, barua_pepe VARCHAR(190) NULL,
    anwani TEXT NULL, static_ip VARCHAR(45) NULL, mac_address VARCHAR(17) NULL,
    bei_maalum DECIMAL(12,2) NULL, paid_until DATETIME NULL,
    malipo_ya_mwisho_tarehe DATETIME NULL, malipo_ya_mwisho_kiasi DECIMAL(12,2) NULL,
    hali ENUM('active','suspended','disabled','expired') DEFAULT 'active',
    maelezo TEXT NULL, imesawazishwa TINYINT(1) DEFAULT 0, mikrotik_id VARCHAR(50) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$conn->query("CREATE TABLE ppp_payments (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, customer_id INT NOT NULL,
    kiasi DECIMAL(12,2) NOT NULL, simu VARCHAR(20) NOT NULL,
    order_reference VARCHAR(100) NOT NULL, payment_reference VARCHAR(100) NULL,
    njia VARCHAR(50) DEFAULT 'snippe',
    hali ENUM('pending','completed','failed','expired') DEFAULT 'pending',
    siku INT DEFAULT 30, paid_until_kabla DATETIME NULL, paid_until_baada DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, completed_at DATETIME NULL,
    UNIQUE KEY uq_order_ref (order_reference))");
$conn->query("CREATE TABLE router_config_backups (
    id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, router_id INT NOT NULL,
    taken_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, chanzo VARCHAR(32) DEFAULT 'manual',
    mistari INT NOT NULL, sha256 CHAR(64) NOT NULL, config_text MEDIUMTEXT NOT NULL)");

$conn->query("INSERT INTO ppp_customers (id,user_id,router_id,profile_id,username,password_enc,paid_until,hali)
              VALUES (1,7,1,1,'mteja1','x','2026-12-20 12:00:00','active'),
                     (2,7,1,1,'mteja2','x','2026-12-01 12:00:00','active'),
                     (3,9,1,1,'wamwingine','x',NULL,'active')");

kikundi('PPPoE DB: malipo huongeza siku, hayazai upya');

$conn->query("INSERT INTO ppp_payments (id,user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (1,7,1,30000,'0712','REF-1',30)");
$kabla = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=1")->fetch_row()[0];
$r = pppCompletePayment($conn, 7, 1, 'SNP-1');
thibitisha($r['ok'] === true,  'malipo yamekamilika');
thibitisha($r['mpya'] === true, 'ni mara ya kwanza');
$baada = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=1")->fetch_row()[0];
thibitisha(strtotime($baada) > strtotime($kabla), 'paid_until imesogea mbele');
linganisha(strtotime($kabla) + 30*86400, strtotime($baada),
    'siku 30 zimeongezwa JUU ya mwisho uliopo, siyo kuanzia leo');

$n = (int) $conn->query("SELECT COUNT(*) FROM ppp_customers WHERE user_id=7")->fetch_row()[0];
linganisha(2, $n, 'hakuna mteja MPYA aliyezaliwa (tofauti na voucher)');

kikundi('PPPoE DB: malipo ni IDEMPOTENT');

/* Lango la malipo linaweza kutuma webhook ileile zaidi ya mara moja,
 * na Snippe inajulikana kutumia tena reference ileile. Malipo
 * yakihesabiwa mara mbili, mteja angepata mwezi wa bure. */
$r2 = pppCompletePayment($conn, 7, 1, 'SNP-1');
thibitisha($r2['ok'] === true,   'wito wa pili haukosei');
thibitisha($r2['mpya'] === false, 'lakini HAUKUHESABIWA tena');
$baada2 = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=1")->fetch_row()[0];
linganisha($baada, $baada2, 'paid_until HAIKUSOGEA mara ya pili');

for ($i = 0; $i < 3; $i++) pppCompletePayment($conn, 7, 1, 'SNP-1');
linganisha($baada, $conn->query("SELECT paid_until FROM ppp_customers WHERE id=1")->fetch_row()[0],
    'hata wito 5 hautoi siku za ziada');

kikundi('PPPoE DB: mteja aliyeisha muda huanzia leo');

$conn->query("INSERT INTO ppp_payments (id,user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (2,7,2,30000,'0712','REF-2',30)");
pppCompletePayment($conn, 7, 2, 'SNP-2');
$p2 = $conn->query("SELECT paid_until FROM ppp_customers WHERE id=2")->fetch_row()[0];
thibitisha(abs(strtotime($p2) - (time() + 30*86400)) < 120,
    'aliyeisha muda ameanzia LEO, siyo kuendelea kutoka tarehe iliyopita');
linganisha('active', $conn->query("SELECT hali FROM ppp_customers WHERE id=2")->fetch_row()[0],
    'malipo yamemrudisha kuwa active');

kikundi('PPPoE DB: hakuna kuvuka mipaka ya reseller');

$conn->query("INSERT INTO ppp_payments (id,user_id,customer_id,kiasi,simu,order_reference,siku)
              VALUES (3,9,3,5000,'0713','REF-3',30)");
$r3 = pppCompletePayment($conn, 7, 3, 'SNP-3');
thibitisha($r3['ok'] === false, 'reseller mwingine hawezi kukamilisha malipo yasiyo yake');
linganisha('pending', $conn->query("SELECT hali FROM ppp_payments WHERE id=3")->fetch_row()[0],
    'malipo yamebaki pending');

kikundi('PPPoE DB: order_reference ni ya KIPEKEE');

/* Somo la Snippe: lango moja la malipo = malipo MOJA = siku MOJA. */
$mara_mbili = false;
try {
    $conn->query("INSERT INTO ppp_payments (user_id,customer_id,kiasi,simu,order_reference,siku)
                  VALUES (7,1,30000,'0712','REF-1',30)");
    $mara_mbili = true;
} catch (mysqli_sql_exception $e) { /* inatarajiwa */ }
thibitisha($mara_mbili === false, 'order_reference ileile mara mbili INAKATALIWA na database');

kikundi('PPPoE DB: lango la kuandika');

class ApiGateFeki {
    public $connected = true;
    private $d;
    public function __construct($d) { $this->d = $d; }
    public function comm($amri, $args = []) { return $this->d[$amri] ?? []; }
}
$sehemu = [
    '/system/identity/print' => [['name' => 'R1']],
    '/interface/print' => [['.id'=>'*1','name'=>'e1','dynamic'=>'false'],
                           ['.id'=>'*2','name'=>'e2','dynamic'=>'false'],
                           ['.id'=>'*3','name'=>'e3','dynamic'=>'false'],
                           ['.id'=>'*4','name'=>'e4','dynamic'=>'false'],
                           ['.id'=>'*5','name'=>'e5','dynamic'=>'false']],
    '/ppp/secret/print' => [['.id'=>'*S','name'=>'mteja1','password'=>'siri','profile'=>'p1']],
];
$api = new ApiGateFeki($sehemu);

$kosa = null;
thibitisha(pppWriteAllowed($conn, 7, 1, $kosa, $api) === false, 'bila backup andiko limezuiwa');
thibitisha(str_contains($kosa ?? '', 'backup'), 'kosa linataja backup');

$kosa = null;
thibitisha(pppWriteAllowed($conn, 7, 1, $kosa, null) === false, 'bila muunganisho limezuiwa');

$bk = pppTakeBackup($conn, 7, 1, $api);
thibitisha($bk['ok'] === true && $bk['mpya'] === true, 'backup imechukuliwa');
$kosa = null;
thibitisha(pppWriteAllowed($conn, 7, 1, $kosa, $api) === true, 'sasa andiko limeruhusiwa');

// Backup ileile haijirudii bure
$bk2 = pppTakeBackup($conn, 7, 1, $api);
thibitisha($bk2['mpya'] === false, 'config isipobadilika backup haijirudii');

// Nenosiri likibadilika, lango HALIFUNGWI - nenosiri halimo kwenye backup
$s2 = $sehemu;
$s2['/ppp/secret/print'][0]['password'] = 'nyingine';
$kosa = null;
thibitisha(pppWriteAllowed($conn, 7, 1, $kosa, new ApiGateFeki($s2)) === true,
    'kubadilisha nenosiri HAKUFUNGI lango');

// Lakini mtu akiongeza secret kwa mkono, lango LINAFUNGA
$s3 = $sehemu;
$s3['/ppp/secret/print'][] = ['.id'=>'*T','name'=>'mtu-wa-mkono','password'=>'x','profile'=>'p1'];
$kosa = null;
thibitisha(pppWriteAllowed($conn, 7, 1, $kosa, new ApiGateFeki($s3)) === false,
    'secret iliyoongezwa kwa mkono INAFUNGA lango');
thibitisha(str_contains($kosa ?? '', 'IMEBADILIKA'), 'kosa linaeleza config imebadilika');

kikundi('PPPoE DB: waliokwisha muda');

$conn->query("UPDATE ppp_customers SET paid_until='2026-01-01 00:00:00', hali='active' WHERE id=2");
$w = pppWaliokwishaMuda($conn, 7);
thibitisha(count($w) === 1 && (int)$w[0]['id'] === 2, 'mteja aliyeisha muda ameonekana');
$conn->query("UPDATE ppp_customers SET paid_until=NULL WHERE id=2");
thibitisha(count(pppWaliokwishaMuda($conn, 7)) === 0, 'mteja bila kikomo haonekani kama ameisha');

kikundi('PPPoE DB: historia ya malipo');

$h = pppHistoriaYaMalipo($conn, 7, 1);
thibitisha(count($h) >= 1, 'historia ina malipo');
thibitisha($h[0]['hali'] === 'completed', 'malipo ya mwisho yamekamilika');
thibitisha(count(pppHistoriaYaMalipo($conn, 9, 1)) === 0,
    'reseller mwingine haoni historia ya mteja asiye wake');

$conn->close();
