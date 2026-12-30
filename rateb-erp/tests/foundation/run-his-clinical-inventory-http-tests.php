<?php
declare(strict_types=1);

/**
 * Direct HTTP checks for clinical inventory readiness authorization and isolation.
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
$erpDb = 'rateb_test_inventory_http_erp';
$hisDb = 'rateb_test_inventory_http_his';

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
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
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
CREATE TABLE rateb_warehouses (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NULL, name VARCHAR(150) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_inventory (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, warehouse_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL,
  item_code VARCHAR(20) NULL, item_name VARCHAR(255) NOT NULL, sku VARCHAR(80) NULL, quantity DECIMAL(12,3) NOT NULL DEFAULT 0,
  unit VARCHAR(30) NOT NULL DEFAULT 'unit', expiry_date DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active'
) ENGINE=InnoDB;
CREATE TABLE rateb_inventory_batches (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, inventory_id INT UNSIGNED NOT NULL, batch_no VARCHAR(80) NOT NULL,
  quantity DECIMAL(12,3) NOT NULL DEFAULT 0, expiry_date DATE NULL, warehouse_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active'),(3,'Synthetic New Co','syn-new','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active'),(30,3,'New Main','NEW-MAIN','active');
INSERT INTO rateb_users VALUES
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'HIS Admin A','hisa@test.invalid',0,'active'),
 (8,1,'Viewer A','viewa@test.invalid',0,'active'),
 (9,1,'North Admin','north@test.invalid',0,'active'),
 (11,2,'HIS Admin B','hisb@test.invalid',0,'active'),
 (13,3,'HIS Admin New','hisn@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,11);
INSERT INTO rateb_warehouses VALUES (100,1,10,'A Main Store','active'),(110,1,11,'A North Store','active'),(200,2,20,'B Store','active');
INSERT INTO rateb_inventory VALUES
 (1,1,100,10,'MED-A','Saline A','SAL-A',12.000,'box','2020-01-01','active'),
 (2,1,110,11,'MED-N','Gauze North','GAU-N',4.000,'pack','2099-01-10','active'),
 (4,2,200,20,'MED-B','Saline B','SAL-B',8.000,'box','2020-01-01','active');
INSERT INTO rateb_inventory_batches VALUES
 (11,1,1,'AA1001',6.000,'2020-01-01',100,10),
 (12,1,2,'AA1002',4.000,'2099-01-10',110,11),
 (21,2,4,'BB2001',8.000,'2020-01-01',200,20);
SQL);
$erp->exec('ALTER TABLE rateb_companies ADD COLUMN modules TEXT NULL');
$erp->exec('UPDATE rateb_companies SET modules = \'["his"]\'');
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($his));
$templates = new HisRoleTemplateService($erp);
$templates->ensureForCompany(1);
$templates->ensureForCompany(2);
$templates->ensureForCompany(3);
$roleId = static function (int $companyId) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :c AND slug = :s');
    $stmt->execute(['c' => $companyId, 's' => HisPermissionCatalog::roleSlug('system_administrator')]);

    return (int) $stmt->fetchColumn();
};
$erp->prepare('INSERT INTO rateb_user_roles VALUES (7, :r)')->execute(['r' => $roleId(1)]);
$erp->prepare('INSERT INTO rateb_user_roles VALUES (9, :r)')->execute(['r' => $roleId(1)]);
$erp->prepare('INSERT INTO rateb_user_roles VALUES (11, :r)')->execute(['r' => $roleId(2)]);
$erp->prepare('INSERT INTO rateb_user_roles VALUES (13, :r)')->execute(['r' => $roleId(3)]);

$itemCount = (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory')->fetchColumn();
$batchCount = (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory_batches')->fetchColumn();

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-clinical-inventory-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'invcfg');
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
$descriptor = [1 => ['file', '/tmp/his-inventory-http-server.log', 'w'], 2 => ['file', '/tmp/his-inventory-http-server.log', 'a']];
$process = proc_open($cmd, $descriptor, $pipes, $root, [
    'RATEB_HIS_INVENTORY_HTTP_TEST' => '1',
    'RATEB_HIS_INVENTORY_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
]);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start inventory HTTP server\n");
    exit(1);
}
$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/inventory');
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
$check('inventory HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'invck');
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
$login = static function (int $userId) use ($request): void {
    $request('POST', '/__inventory_test/login', ['user_id' => $userId]);
};

$guest = $request('GET', '/admin/his/inventory?company_id=1&locale=en');
$check('guest inventory read is rejected', $guest['status'] === 404 && !str_contains($guest['body'], 'Saline A'));

$login(4);
$selector = $request('GET', '/admin/his/inventory?locale=en');
$check('platform Super Admin inventory page lists every company', $selector['status'] === 200 && str_contains($selector['body'], 'Synthetic Hospital A') && str_contains($selector['body'], 'Synthetic New Co') && str_contains($selector['body'], 'name="company_id"') && !str_contains($selector['body'], 'Saline A'));
$companyA = $request('GET', '/admin/his/inventory?company_id=1&locale=en');
$check('platform Super Admin opens company A stock only', $companyA['status'] === 200 && str_contains($companyA['body'], 'Saline A') && str_contains($companyA['body'], 'Gauze North') && str_contains($companyA['body'], 'AA1001') && str_contains($companyA['body'], 'A Main') && !str_contains($companyA['body'], 'Saline B') && !str_contains($companyA['body'], 'BB2001'));
$check('expired and in-date stock are distinguished', str_contains($companyA['body'], 'Expired') && str_contains($companyA['body'], 'In date'));
$check('readiness page links to ERP inventory screens', str_contains($companyA['body'], 'ERP inventory') && str_contains($companyA['body'], 'ERP warehouses') && str_contains($companyA['body'], 'ERP batches'));
$check('English inventory page is left to right', str_contains($companyA['body'], 'dir="ltr"') && str_contains($companyA['body'], 'does not dispense'));
$arabic = $request('GET', '/admin/his/inventory?company_id=1&locale=ar');
$check('Arabic inventory page is right to left', $arabic['status'] === 200 && str_contains($arabic['body'], 'dir="rtl"') && str_contains($arabic['body'], 'راجع أصناف المخزون') && str_contains($arabic['body'], 'منتهٍ'));
$newCompany = $request('GET', '/admin/his/inventory?company_id=3&locale=en');
$check('new company inventory page starts empty', $newCompany['status'] === 200 && str_contains($newCompany['body'], 'his-inventory-empty') && !str_contains($newCompany['body'], 'Saline A'));
$unknown = $request('GET', '/admin/his/inventory?company_id=99&locale=en');
$check('platform Super Admin unknown company is rejected', $unknown['status'] === 404 && !str_contains($unknown['body'], 'Saline A'));

$login(8);
$viewer = $request('GET', '/admin/his/inventory?locale=en');
$check('company user without foundation administration cannot open inventory readiness', $viewer['status'] === 404 && !str_contains($viewer['body'], 'Saline A'));

$login(7);
$own = $request('GET', '/admin/his/inventory?locale=en');
$check('tenant HIS admin sees only own company stock', $own['status'] === 200 && str_contains($own['body'], 'Saline A') && str_contains($own['body'], 'Gauze North') && !str_contains($own['body'], 'Saline B') && !str_contains($own['body'], 'his-inventory-company'));
$foreign = $request('GET', '/admin/his/inventory?company_id=2&locale=en');
$check('tenant HIS admin cross-tenant read is rejected', $foreign['status'] === 404 && !str_contains($foreign['body'], 'Saline B'));
$write = $request('POST', '/admin/his/inventory', ['item_id' => 1, 'quantity' => '1']);
$check('inventory readiness rejects writes', $write['status'] === 404);

$login(9);
$north = $request('GET', '/admin/his/inventory?locale=en');
$check('facility-limited user sees north stock only', $north['status'] === 200 && str_contains($north['body'], 'Gauze North') && str_contains($north['body'], 'A North') && !str_contains($north['body'], 'Saline A') && !str_contains($north['body'], 'A Main'));

$login(13);
$newOwn = $request('GET', '/admin/his/inventory?locale=en');
$check('new company tenant sees its own empty inventory', $newOwn['status'] === 200 && str_contains($newOwn['body'], 'his-inventory-empty') && !str_contains($newOwn['body'], 'Saline A'));

$login(11);
$companyB = $request('GET', '/admin/his/inventory?locale=en');
$check('second company tenant sees only company B stock', $companyB['status'] === 200 && str_contains($companyB['body'], 'Saline B') && str_contains($companyB['body'], 'BB2001') && !str_contains($companyB['body'], 'Saline A'));

$check('opening readiness does not change ERP stock rows', (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory')->fetchColumn() === $itemCount && (int) $erp->query('SELECT COUNT(*) FROM rateb_inventory_batches')->fetchColumn() === $batchCount);
$check('clinical charts stay closed during inventory HTTP checks', HisAccess::clinicalOpen() === false);

$status = proc_get_status($process);
if (!empty($status['pid'])) {
    posix_kill((int) $status['pid'], SIGTERM);
}
proc_terminate($process);
proc_close($process);
@unlink($cookie);
@unlink($configPath);
HisRoleChangeAudit::useAuditFactory(null);

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
    $admin->exec('DROP DATABASE IF EXISTS `' . $hisDb . '`');
}
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
