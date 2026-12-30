<?php
declare(strict_types=1);

/**
 * HTTP checks for the HIS service catalog and facility price list.
 * Throwaway rateb_test_* databases and a loopback PHP server only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$password = (string) (getenv('HIS_TEST_DB_PASS') !== false ? getenv('HIS_TEST_DB_PASS') : 'rateb');
$erpDb = (string) (getenv('HIS_PRICE_HTTP_ERP_DB') ?: 'rateb_test_price_http_erp');
$hisDb = (string) (getenv('HIS_PRICE_HTTP_HIS_DB') ?: 'rateb_test_price_http_his');

foreach (['RATEB_ENV', 'APP_ENV'] as $envKey) {
    if (strtolower((string) getenv($envKey)) === 'production') {
        fwrite(STDERR, "Refusing to run: {$envKey}=production\n");
        exit(2);
    }
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1', 'mysql'], true)) {
    fwrite(STDERR, "Refusing to run against non-local host {$host}\n");
    exit(2);
}
foreach ([$erpDb, $hisDb] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisMigrationRunner;

$failed = 0;
$passed = 0;
$check = static function (string $label, bool $ok) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
foreach ([$erpDb, $hisDb] as $name) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpDb . ';charset=utf8mb4', $user, $password, $options);
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);
(new HisMigrationRunner($his, $hisDb, $erpDb, $root . '/migrations-his'))->run();

$erp->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NULL, status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_users (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_roles (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL, description TEXT NULL, is_system TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_company_slug (company_id, slug)) ENGINE=InnoDB;
CREATE TABLE rateb_permissions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL UNIQUE, module VARCHAR(50) NULL, description TEXT NULL, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
CREATE TABLE rateb_role_permissions (role_id INT UNSIGNED NOT NULL, permission_id INT UNSIGNED NOT NULL, PRIMARY KEY (role_id, permission_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_roles (user_id INT UNSIGNED NOT NULL, role_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, role_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_branches (user_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, branch_id)) ENGINE=InnoDB;
CREATE TABLE rateb_invoices (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, invoice_no VARCHAR(50) NOT NULL) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (8,1,'Accountant A','acct@test.invalid',0,'active'),
 (9,1,'Restricted A','rest@test.invalid',0,'active'),
 (11,2,'Sysadmin B','adminb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,10);
SQL);
$erp->exec('ALTER TABLE rateb_companies ADD COLUMN modules TEXT NULL');
$erp->exec('UPDATE rateb_companies SET modules = \'["his"]\'');
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($his));
$templates = new HisRoleTemplateService($erp);
$templates->ensureForCompany(1);
$templates->ensureForCompany(2);
$roleId = static function (int $companyId, string $key) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :c AND slug = :s');
    $stmt->execute(['c' => $companyId, 's' => HisPermissionCatalog::roleSlug($key)]);

    return (int) $stmt->fetchColumn();
};
$assign = static function (int $userId, int $role) use ($erp): void {
    $erp->prepare('INSERT INTO rateb_user_roles VALUES (:u, :r)')->execute(['u' => $userId, 'r' => $role]);
};
$assign(1, $roleId(1, 'physician'));
$assign(7, $roleId(1, 'system_administrator'));
$assign(8, $roleId(1, 'accountant'));
$assign(9, $roleId(1, 'system_administrator'));
$assign(11, $roleId(2, 'system_administrator'));
$his->exec("INSERT INTO his_master_data (company_id, category, code, name, name_ar, status) VALUES
 (1,'service_category','CONS','Consultation','استشارة','active'),
 (2,'service_category','CONS','Consultation','استشارة','active')");

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-price-list-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'pricecfg');
file_put_contents($configPath, json_encode([
    'erp_db' => $erpDb,
    'his_db' => $hisDb,
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
], JSON_UNESCAPED_SLASHES));
chmod($configPath, 0600);
$cmd = [PHP_BINARY, '-S', $listen, $router];
$descriptor = [1 => ['file', '/tmp/his-price-http-server.log', 'w'], 2 => ['file', '/tmp/his-price-http-server.log', 'a']];
$process = proc_open($cmd, $descriptor, $pipes, $root, [
    'RATEB_HIS_PLATFORM_SCOPE_HTTP_TEST' => '1',
    'RATEB_HIS_PRICE_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
]);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start price list HTTP server\n");
    exit(1);
}
$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/service-catalog');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
    $probeBody = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($probeBody !== false && $code > 0) {
        $ready = true;
        break;
    }
    usleep(100000);
}
$status = proc_get_status($process);
$check('catalog HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'priceck');
$request = static function (string $method, string $path, array $fields = []) use ($base, $cookie): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return [
        'status' => $status,
        'headers' => substr($raw, 0, $headerSize),
        'body' => substr($raw, $headerSize),
    ];
};
$login = static function (int $userId) use ($request): string {
    $response = $request('POST', '/__price_test/login', ['user_id' => $userId]);
    $payload = json_decode($response['body'], true);

    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
};
$saved = static function (array $response): bool {
    return $response['status'] === 302 && str_contains($response['headers'], 'saved=1');
};
$serviceId = static function (string $code, int $companyId = 1) use ($his): int {
    $stmt = $his->prepare('SELECT id FROM his_service_catalog WHERE company_id = :cid AND code = :code LIMIT 1');
    $stmt->execute(['cid' => $companyId, 'code' => $code]);

    return (int) $stmt->fetchColumn();
};
$auditCount = static function (string $action, int $companyId = 1) use ($his): int {
    $stmt = $his->prepare('SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = :cid AND action = :action');
    $stmt->execute(['cid' => $companyId, 'action' => $action]);

    return (int) $stmt->fetchColumn();
};

$check('guest cannot open the catalog or the price list', $request('GET', '/admin/his/service-catalog')['status'] === 404 && $request('GET', '/admin/his/price-list')['status'] === 404);

$csrf = $login(4);
$platformCatalog = $request('GET', '/admin/his/service-catalog');
$check('platform admin must choose one company before the catalog', $platformCatalog['status'] === 200 && str_contains($platformCatalog['body'], 'name="company_id"') && !str_contains($platformCatalog['body'], 'CONSULT'));
$check('platform admin cannot save a catalog service before choosing a company', $request('POST', '/admin/his/service-catalog/save', ['_csrf' => $csrf, 'code' => 'CONSULT', 'name' => 'Consultation'])['status'] === 404);

$csrf = $login(7);
$catalogPage = $request('GET', '/admin/his/service-catalog');
$check('company administrator opens the catalog', $catalogPage['status'] === 200 && str_contains($catalogPage['body'], 'name="code"') && !str_contains($catalogPage['body'], 'his_catalog_'));
$created = $request('POST', '/admin/his/service-catalog/save', [
    '_csrf' => $csrf,
    'code' => 'consult',
    'name' => 'Consultation',
    'name_ar' => 'استشارة',
    'category_code' => 'CONS',
]);
$consultId = $serviceId('CONSULT');
$check('catalog save stores the service and writes the audit row', $saved($created) && $consultId > 0 && $auditCount('his_service_catalog_created') === 1);
$edit = $request('GET', '/admin/his/service-catalog?id=' . $consultId);
$check('catalog edit form keeps the code and shows the current name', $edit['status'] === 200 && str_contains($edit['body'], 'CONSULT') && str_contains($edit['body'], 'Consultation') && str_contains($edit['body'], 'name="id"'));
$updated = $request('POST', '/admin/his/service-catalog/save', [
    '_csrf' => $csrf,
    'id' => $consultId,
    'name' => 'Outpatient consultation',
    'name_ar' => 'استشارة خارجية',
    'category_code' => 'CONS',
]);
$updatedRow = $his->query('SELECT code, name FROM his_service_catalog WHERE id = ' . $consultId)->fetch(PDO::FETCH_ASSOC);
$check('catalog update changes the name and keeps the code', $saved($updated) && is_array($updatedRow) && $updatedRow['code'] === 'CONSULT' && $updatedRow['name'] === 'Outpatient consultation' && $auditCount('his_service_catalog_updated') === 1);

$check('catalog save without a form token is rejected', $request('POST', '/admin/his/service-catalog/save', ['code' => 'LAB1', 'name' => 'Lab'])['status'] === 302 && $serviceId('LAB1') === 0);

$priceSave = $request('POST', '/admin/his/price-list/save', [
    '_csrf' => $csrf,
    'branch_id' => 10,
    'service_id' => $consultId,
    'payer_class' => 'cash',
    'amount' => '150.00',
]);
$cash = $his->query("SELECT id, amount_cents, currency FROM his_price_list WHERE company_id = 1 AND branch_id = 10 AND service_id = {$consultId} AND payer_class = 'cash'")->fetch(PDO::FETCH_ASSOC);
$check('price save stores cents and writes the audit row', $saved($priceSave) && is_array($cash) && (int) $cash['amount_cents'] === 15000 && $cash['currency'] === 'SAR' && $auditCount('his_price_list_saved') === 1);
$insurance = $request('POST', '/admin/his/price-list/save', [
    '_csrf' => $csrf,
    'branch_id' => 10,
    'service_id' => $consultId,
    'payer_class' => 'insurance',
    'amount' => '120.50',
]);
$check('insurance price is stored separately from the cash price', $saved($insurance) && (int) $his->query("SELECT amount_cents FROM his_price_list WHERE company_id = 1 AND payer_class = 'insurance' AND service_id = {$consultId}")->fetchColumn() === 12050);
$pricePage = $request('GET', '/admin/his/price-list');
$check('price list shows the SAR amount before tax', $pricePage['status'] === 200 && str_contains($pricePage['body'], '150.00 SAR') && str_contains($pricePage['body'], '120.50 SAR') && str_contains($pricePage['body'], 'A Main') && !str_contains($pricePage['body'], 'his_price_'));
$check('price cannot be saved for another company facility', $request('POST', '/admin/his/price-list/save', ['_csrf' => $csrf, 'branch_id' => 20, 'service_id' => $consultId, 'payer_class' => 'cash', 'amount' => '10'])['status'] === 302 && (int) $his->query('SELECT COUNT(*) FROM his_price_list WHERE branch_id = 20')->fetchColumn() === 0);

$csrfB = $login(11);
$request('POST', '/admin/his/service-catalog/save', ['_csrf' => $csrfB, 'code' => 'CONSULT', 'name' => 'Clinic consult', 'category_code' => 'CONS']);
$otherId = $serviceId('CONSULT', 2);
$csrf = $login(7);
$check('company administrator cannot open another company service', $otherId > 0 && $request('GET', '/admin/his/service-catalog?id=' . $otherId)['status'] === 404 && $request('GET', '/admin/his/service-catalog?company_id=2')['status'] === 404);
$ownCatalog = $request('GET', '/admin/his/service-catalog');
$check('company catalog does not show the other company service name', $ownCatalog['status'] === 200 && str_contains($ownCatalog['body'], 'استشارة خارجية') && !str_contains($ownCatalog['body'], 'Clinic consult'));

$login(8);
$accountantPrices = $request('GET', '/admin/his/price-list');
$check('accountant can view the price list and cannot open the catalog', $accountantPrices['status'] === 200 && str_contains($accountantPrices['body'], '150.00 SAR') && !str_contains($accountantPrices['body'], 'his/price-list/save') && $request('GET', '/admin/his/service-catalog')['status'] === 404);
$check('accountant cannot save a price', $request('POST', '/admin/his/price-list/save', ['_csrf' => $login(8), 'branch_id' => 10, 'service_id' => $consultId, 'payer_class' => 'cash', 'amount' => '1'])['status'] === 404 && (int) $his->query("SELECT amount_cents FROM his_price_list WHERE id = " . (int) $cash['id'])->fetchColumn() === 15000);

$login(1);
$check('physician cannot open the catalog or the price list', $request('GET', '/admin/his/service-catalog')['status'] === 404 && $request('GET', '/admin/his/price-list')['status'] === 404);

$csrfRestricted = $login(9);
$restrictedPrices = $request('GET', '/admin/his/price-list');
$check('facility-limited administrator sees only the assigned facility', $restrictedPrices['status'] === 200 && str_contains($restrictedPrices['body'], 'A Main') && !str_contains($restrictedPrices['body'], 'A North'));
$check('facility-limited administrator cannot price another facility', $request('POST', '/admin/his/price-list/save', ['_csrf' => $csrfRestricted, 'branch_id' => 11, 'service_id' => $consultId, 'payer_class' => 'cash', 'amount' => '90'])['status'] === 302 && (int) $his->query('SELECT COUNT(*) FROM his_price_list WHERE branch_id = 11')->fetchColumn() === 0);

$csrf = $login(4);
$platformOne = $request('GET', '/admin/his/service-catalog?company_id=1');
$check('platform admin opens one company catalog', $platformOne['status'] === 200 && str_contains($platformOne['body'], 'استشارة خارجية') && !str_contains($platformOne['body'], 'Clinic consult'));
$platformSave = $request('POST', '/admin/his/price-list/save', [
    '_csrf' => $csrf,
    'company_id' => 2,
    'branch_id' => 20,
    'service_id' => $otherId,
    'payer_class' => 'cash',
    'amount' => '80',
]);
$check('platform admin prices the selected company only', $saved($platformSave) && (int) $his->query("SELECT amount_cents FROM his_price_list WHERE company_id = 2 AND branch_id = 20")->fetchColumn() === 8000 && (int) $his->query('SELECT COUNT(*) FROM his_price_list WHERE company_id = 1 AND amount_cents = 8000')->fetchColumn() === 0);

$deactivated = $request('POST', '/admin/his/service-catalog/status', [
    '_csrf' => $login(7),
    'id' => $consultId,
    'status' => 'inactive',
]);
$check('catalog status change is audited', $saved($deactivated) && (string) $his->query('SELECT status FROM his_service_catalog WHERE id = ' . $consultId)->fetchColumn() === 'inactive' && $auditCount('his_service_catalog_deactivated') === 1);
$check('catalog and price audit chains stay intact', (new SensitiveAuditService($his))->verifyChain(1)['ok'] === true && (new SensitiveAuditService($his))->verifyChain(2)['ok'] === true);
$check('no ERP invoice was created', (int) $erp->query('SELECT COUNT(*) FROM rateb_invoices')->fetchColumn() === 0);
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$status = proc_get_status($process);
if (!empty($status['pid'])) {
    posix_kill((int) $status['pid'], SIGTERM);
}
proc_terminate($process);
proc_close($process);
@unlink($cookie);
@unlink($configPath);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
