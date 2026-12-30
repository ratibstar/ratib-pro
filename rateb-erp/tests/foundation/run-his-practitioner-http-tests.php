<?php
declare(strict_types=1);

/**
 * Direct HTTP checks for practitioner authorization and company isolation.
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
$erpDb = (string) (getenv('HIS_PRACT_HTTP_ERP_DB') ?: 'rateb_test_pract_http_erp');
$hisDb = (string) (getenv('HIS_PRACT_HTTP_HIS_DB') ?: 'rateb_test_pract_http_his');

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
CREATE TABLE rateb_employees (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, employee_code VARCHAR(40) NOT NULL, name VARCHAR(150) NOT NULL,
  user_id INT UNSIGNED NULL, status ENUM('active','inactive','terminated') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB;
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(4,1,'Nursing','NUR','active'),(2,2,'General Practice','GP','active'),(3,3,'Pediatrics','PED','active');
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active'),(3,'Synthetic New Co','syn-new','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active'),(30,3,'New Main','NEW-MAIN','active');
INSERT INTO rateb_users VALUES
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'HIS Admin A','hisa@test.invalid',0,'active'),
 (8,1,'Viewer A','viewa@test.invalid',0,'active'),
 (11,2,'HIS Admin B','hisb@test.invalid',0,'active'),
 (13,3,'HIS Admin New','hisn@test.invalid',0,'active'),
 (21,1,'Doctor A','doca@test.invalid',0,'active'),
 (22,2,'Doctor B','docb@test.invalid',0,'active'),
 (23,3,'Doctor C','docc@test.invalid',0,'active');
INSERT INTO rateb_employees VALUES
 (100,1,'E-100','Doctor A',21,'active'),
 (200,2,'E-200','Doctor B',22,'active'),
 (300,3,'E-300','Doctor C',23,'active');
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
$erp->prepare('INSERT INTO rateb_user_roles VALUES (11, :r)')->execute(['r' => $roleId(2)]);
$erp->prepare('INSERT INTO rateb_user_roles VALUES (13, :r)')->execute(['r' => $roleId(3)]);
$his->exec("INSERT INTO his_org_units (id, company_id, branch_id, parent_id, unit_type, hr_department_id, code, name, status) VALUES
 (1,1,10,NULL,'department',1,'IM',NULL,'active'),
 (2,1,10,1,'clinic',NULL,'CL-A','Clinic A','active'),
 (6,1,11,NULL,'department',4,'NUR',NULL,'active'),
 (3,1,11,6,'ward',NULL,'W-N','North ward','active'),
 (4,2,20,NULL,'department',2,'GP',NULL,'active'),
 (5,2,20,4,'clinic',NULL,'CL-B','Clinic B','active')");

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-practitioner-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'practcfg');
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
$descriptor = [1 => ['file', '/tmp/his-pract-http-server.log', 'w'], 2 => ['file', '/tmp/his-pract-http-server.log', 'a']];
$process = proc_open($cmd, $descriptor, $pipes, $root, [
    'RATEB_HIS_PRACTITIONER_HTTP_TEST' => '1',
    'RATEB_HIS_PRACTITIONER_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
]);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start practitioner HTTP server\n");
    exit(1);
}
$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/practitioners');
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
$check('practitioner HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'practck');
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
    $response = $request('POST', '/__practitioner_test/login', ['user_id' => $userId]);
    $payload = json_decode($response['body'], true);

    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
};
$count = static function () use ($his): int {
    return (int) $his->query('SELECT COUNT(*) FROM his_practitioners')->fetchColumn();
};

$guest = $request('GET', '/admin/his/practitioners?company_id=1');
$check('guest practitioner read is rejected', $guest['status'] === 404 && !str_contains($guest['body'], 'Doctor A'));

$csrf = $login(4);
$selector = $request('GET', '/admin/his/practitioners');
$check('platform Super Admin practitioner page lists every company', $selector['status'] === 200 && str_contains($selector['body'], 'Synthetic Hospital A') && str_contains($selector['body'], 'Synthetic New Co') && str_contains($selector['body'], 'name="company_id"'));
$companyA = $request('GET', '/admin/his/practitioners?company_id=1');
$check('platform Super Admin opens company A practitioners and eligible employees only', $companyA['status'] === 200 && str_contains($companyA['body'], 'Doctor A') && str_contains($companyA['body'], 'A Main') && !str_contains($companyA['body'], 'Doctor B') && !str_contains($companyA['body'], 'B Main'));
$newCompany = $request('GET', '/admin/his/practitioners?company_id=3');
$check('new company practitioner page starts empty', $newCompany['status'] === 200 && str_contains($newCompany['body'], 'Doctor C') && str_contains($newCompany['body'], 'his-practitioner-empty'));
$created = $request('POST', '/admin/his/practitioners/save', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'employee_id' => 100,
    'license_no' => 'LIC-A',
    'specialty' => 'Internal medicine',
    'branch_ids' => [10],
]);
$check('platform Super Admin can register a company A practitioner', $created['status'] === 302 && str_contains($created['headers'], 'company_id=1') && $count() === 1);
$cross = $request('POST', '/admin/his/practitioners/save', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'employee_id' => 200,
    'license_no' => 'LIC-X',
    'specialty' => 'GP',
    'branch_ids' => [10],
]);
$check('platform Super Admin cannot register another company employee under company A', $cross['status'] === 302 && str_contains($cross['headers'], 'error=employee_denied') && $count() === 1);
$missing = $request('POST', '/admin/his/practitioners/save', [
    '_csrf' => $csrf,
    'employee_id' => 100,
    'license_no' => 'LIC-NO',
    'specialty' => 'GP',
    'branch_ids' => [10],
]);
$check('platform Super Admin practitioner write without company_id is rejected', $missing['status'] === 404 && $count() === 1);

$csrfViewer = $login(8);
$viewer = $request('GET', '/admin/his/practitioners');
$check('company user without foundation administration cannot open practitioners', $viewer['status'] === 404 && !str_contains($viewer['body'], 'LIC-A'));

$csrfA = $login(7);
$own = $request('GET', '/admin/his/practitioners');
$check('tenant HIS admin sees only own company practitioners', $own['status'] === 200 && str_contains($own['body'], 'LIC-A') && str_contains($own['body'], 'Doctor A') && !str_contains($own['body'], 'Doctor B') && !str_contains($own['body'], 'his-practitioner-company'));
$foreignGet = $request('GET', '/admin/his/practitioners?company_id=2');
$check('tenant HIS admin cross-tenant read is rejected', $foreignGet['status'] === 404 && !str_contains($foreignGet['body'], 'Doctor B'));
$foreignWrite = $request('POST', '/admin/his/practitioners/save', [
    '_csrf' => $csrfA,
    'company_id' => 2,
    'employee_id' => 200,
    'license_no' => 'LIC-B',
    'specialty' => 'GP',
    'branch_ids' => [20],
]);
$check('tenant HIS admin cross-tenant write is rejected', $foreignWrite['status'] === 404 && $count() === 1);
$badCsrf = $request('POST', '/admin/his/practitioners/save', [
    '_csrf' => 'invalid',
    'employee_id' => 100,
    'license_no' => 'LIC-CSRF',
    'specialty' => 'GP',
    'branch_ids' => [10],
]);
$check('practitioner write with an invalid form token is rejected', $badCsrf['status'] === 302 && str_contains($badCsrf['headers'], 'error=csrf_invalid') && $count() === 1);

$csrfNew = $login(13);
$newOwn = $request('GET', '/admin/his/practitioners');
$check('new company tenant sees its own empty practitioner list', $newOwn['status'] === 200 && str_contains($newOwn['body'], 'Doctor C') && !str_contains($newOwn['body'], 'LIC-A') && !str_contains($newOwn['body'], 'Doctor A'));
$newWrite = $request('POST', '/admin/his/practitioners/save', [
    '_csrf' => $csrfNew,
    'employee_id' => 300,
    'license_no' => 'LIC-C',
    'specialty' => 'Pediatrics',
    'branch_ids' => [30],
]);
$check('new company can register its own practitioner', $newWrite['status'] === 302 && str_contains($newWrite['headers'], 'saved=1') && (int) $his->query('SELECT COUNT(*) FROM his_practitioners WHERE company_id = 3')->fetchColumn() === 1);
$check('company A practitioner remains after the new company write', (int) $his->query("SELECT COUNT(*) FROM his_practitioners WHERE company_id = 1 AND license_no = 'LIC-A'")->fetchColumn() === 1);
$csrfA = $login(7);
$practitionerId = (int) $his->query("SELECT id FROM his_practitioners WHERE company_id = 1 AND license_no = 'LIC-A'")->fetchColumn();
$assignedUnit = $request('POST', '/admin/his/practitioners/assign-unit', [
    '_csrf' => $csrfA,
    'id' => $practitionerId,
    'org_unit_id' => 2,
]);
$check('tenant HIS admin can assign a unit of an assigned facility', $assignedUnit['status'] === 302 && str_contains($assignedUnit['headers'], 'saved=1') && (int) $his->query('SELECT COUNT(*) FROM his_practitioner_units WHERE practitioner_id = ' . $practitionerId . ' AND org_unit_id = 2')->fetchColumn() === 1);
$foreignUnit = $request('POST', '/admin/his/practitioners/assign-unit', [
    '_csrf' => $csrfA,
    'id' => $practitionerId,
    'org_unit_id' => 5,
]);
$check('tenant HIS admin cannot assign a unit from another company', $foreignUnit['status'] === 302 && str_contains($foreignUnit['headers'], 'error=unit_denied') && (int) $his->query('SELECT COUNT(*) FROM his_practitioner_units WHERE org_unit_id = 5')->fetchColumn() === 0);
$mismatch = $request('POST', '/admin/his/practitioners/assign-unit', [
    '_csrf' => $csrfA,
    'id' => $practitionerId,
    'org_unit_id' => 3,
]);
$check('unit assignment requires the practitioner to already hold that facility', $mismatch['status'] === 302 && str_contains($mismatch['headers'], 'error=unit_facility_mismatch') && (int) $his->query('SELECT COUNT(*) FROM his_practitioner_units WHERE org_unit_id = 3')->fetchColumn() === 0);
$search = $request('GET', '/admin/his/practitioners?q=LIC-A');
$check('tenant search returns the matching practitioner and the search form', $search['status'] === 200 && str_contains($search['body'], 'LIC-A') && str_contains($search['body'], 'his-practitioner-filters') && str_contains($search['body'], 'Clinic A'));
$miss = $request('GET', '/admin/his/practitioners?q=NO-SUCH-LICENSE');
$check('tenant search with no match shows the empty search state', $miss['status'] === 200 && str_contains($miss['body'], 'his-practitioner-empty') && !str_contains($miss['body'], 'LIC-A'));
$statusOff = $request('POST', '/admin/his/practitioners/status', [
    '_csrf' => $csrfA,
    'id' => $practitionerId,
    'status' => 'inactive',
]);
$check('tenant HIS admin can deactivate a practitioner', $statusOff['status'] === 302 && (string) $his->query('SELECT status FROM his_practitioners WHERE id = ' . $practitionerId)->fetchColumn() === 'inactive');
$csrfB = $login(11);
$crossUnit = $request('POST', '/admin/his/practitioners/assign-unit', [
    '_csrf' => $csrfB,
    'company_id' => 1,
    'id' => $practitionerId,
    'org_unit_id' => 2,
]);
$check('tenant HIS admin cross-tenant unit assignment is rejected', $crossUnit['status'] === 404 && (int) $his->query('SELECT COUNT(*) FROM his_practitioner_units WHERE practitioner_id = ' . $practitionerId . ' AND org_unit_id = 2')->fetchColumn() === 1);
$check('clinical charts stay closed during practitioner HTTP checks', HisAccess::clinicalOpen() === false);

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
