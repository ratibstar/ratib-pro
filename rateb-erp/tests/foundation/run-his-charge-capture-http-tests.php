<?php
declare(strict_types=1);

/**
 * HTTP checks for cash charge capture.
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
$erpDb = (string) (getenv('HIS_CHARGE_HTTP_ERP_DB') ?: 'rateb_test_charge_http_erp');
$hisDb = (string) (getenv('HIS_CHARGE_HTTP_HIS_DB') ?: 'rateb_test_charge_http_his');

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

use Rateb\App\Foundation\HisEncounterService;
use Rateb\App\Foundation\HisMasterDataService;
use Rateb\App\Foundation\HisPatientService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisPriceListService;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\HisServiceCatalogService;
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
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NULL, status ENUM('active','suspended','pending') NOT NULL DEFAULT 'active', modules TEXT NULL) ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_users (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_roles (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL, description TEXT NULL, is_system TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uk_company_slug (company_id, slug)) ENGINE=InnoDB;
CREATE TABLE rateb_permissions (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, slug VARCHAR(100) NOT NULL UNIQUE, module VARCHAR(50) NULL, description TEXT NULL, created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
CREATE TABLE rateb_role_permissions (role_id INT UNSIGNED NOT NULL, permission_id INT UNSIGNED NOT NULL, PRIMARY KEY (role_id, permission_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_roles (user_id INT UNSIGNED NOT NULL, role_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, role_id)) ENGINE=InnoDB;
CREATE TABLE rateb_user_branches (user_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NOT NULL, PRIMARY KEY (user_id, branch_id)) ENGINE=InnoDB;
CREATE TABLE rateb_invoices (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, invoice_no VARCHAR(50) NOT NULL) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active','["his"]'),(2,'Synthetic Clinic B','syn-b','active','["his"]');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (8,1,'Accountant A','acct@test.invalid',0,'active'),
 (9,1,'Accountant North','acctn@test.invalid',0,'active'),
 (11,2,'Accountant B','acctb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,11);
SQL);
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
$assign(9, $roleId(1, 'accountant'));
$assign(11, $roleId(2, 'accountant'));

(new HisMasterDataService($erp, $his))->create(1, 7, [
    'category' => 'service_category', 'code' => 'CONS', 'name' => 'Consultation', 'name_ar' => 'استشارة', 'branch_id' => 0, 'org_unit_id' => 0,
], null);
$service = (new HisServiceCatalogService($erp, $his))->create(1, 7, [
    'code' => 'consult', 'name' => 'Consultation', 'name_ar' => 'استشارة', 'category_code' => 'CONS',
]);
(new HisPriceListService($erp, $his))->save(1, 7, [
    'branch_id' => 10, 'service_id' => (int) $service['id'], 'payer_class' => 'cash', 'amount' => '150.00',
], null);
$patient = (new HisPatientService($erp, $his))->create(1, 7, [
    'name_en' => 'Amina Saleh', 'name_ar' => 'أمينة صالح', 'sex' => 'female', 'date_of_birth' => '1990-04-12',
    'nationality' => 'SA', 'national_id' => '1000000001', 'iqama' => '', 'passport' => '', 'mobile' => '0500000001',
    'address' => 'Riyadh', 'preferred_language' => 'ar',
]);
$encounters = new HisEncounterService($erp, $his);
$visit = $encounters->create(1, 1, ['patient_id' => (int) $patient['id'], 'branch_id' => 10, 'encounter_type' => 'outpatient'], null);
$encounters->transition(1, 1, (int) $visit['id'], 'arrived', null);
(new HisMasterDataService($erp, $his))->create(2, 11, [
    'category' => 'service_category', 'code' => 'CONS', 'name' => 'Consultation', 'name_ar' => 'استشارة', 'branch_id' => 0, 'org_unit_id' => 0,
], null);
$serviceB = (new HisServiceCatalogService($erp, $his))->create(2, 11, [
    'code' => 'consult-b', 'name' => 'Consultation B', 'name_ar' => 'استشارة ب', 'category_code' => 'CONS',
]);
(new HisPriceListService($erp, $his))->save(2, 11, [
    'branch_id' => 20, 'service_id' => (int) $serviceB['id'], 'payer_class' => 'cash', 'amount' => '90.00',
], null);
$patientB = (new HisPatientService($erp, $his))->create(2, 11, [
    'name_en' => 'Noura Clinic', 'name_ar' => 'نورة العيادة', 'sex' => 'female', 'date_of_birth' => '1988-02-02',
    'nationality' => 'SA', 'national_id' => '1000000002', 'iqama' => '', 'passport' => '', 'mobile' => '0500000002',
    'address' => 'Jeddah', 'preferred_language' => 'ar',
]);
$visitB = $encounters->create(2, 11, ['patient_id' => (int) $patientB['id'], 'branch_id' => 20, 'encounter_type' => 'outpatient'], null);
$encounters->transition(2, 11, (int) $visitB['id'], 'arrived', null);
$erp->exec("INSERT INTO rateb_branches VALUES (12,1,'A Closed','A-CLOSED','inactive')");

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$configPath = tempnam(sys_get_temp_dir(), 'chargecfg');
file_put_contents($configPath, json_encode([
    'erp_db' => $erpDb, 'his_db' => $hisDb, 'host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password,
], JSON_UNESCAPED_SLASHES));
chmod($configPath, 0600);
$process = proc_open([PHP_BINARY, '-S', $listen, $root . '/tests/foundation/his-charge-capture-http-router.php'], [
    1 => ['file', '/tmp/his-charge-http-server.log', 'w'],
    2 => ['file', '/tmp/his-charge-http-server.log', 'a'],
], $pipes, $root, [
    'RATEB_HIS_PLATFORM_SCOPE_HTTP_TEST' => '1',
    'RATEB_HIS_CHARGE_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
]);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start charge capture HTTP server\n");
    exit(1);
}
$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/charge-capture');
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
$check('charge capture HTTP server accepts loopback requests', $ready && !empty(proc_get_status($process)['running']));

$cookie = tempnam(sys_get_temp_dir(), 'chargeck');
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

    return ['status' => $status, 'headers' => substr($raw, 0, $headerSize), 'body' => substr($raw, $headerSize)];
};
$login = static function (int $userId) use ($request): string {
    $response = $request('POST', '/__charge_test/login', ['user_id' => $userId]);
    $payload = json_decode($response['body'], true);

    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
};

$check('guest cannot open charge capture', $request('GET', '/admin/his/charge-capture')['status'] === 404);
$csrf = $login(4);
$selector = $request('GET', '/admin/his/charge-capture');
$check('platform administrator chooses a company before charge capture', $selector['status'] === 200 && str_contains($selector['body'], 'Synthetic Hospital A') && !str_contains($selector['body'], 'Amina Saleh'));
$companyA = $request('GET', '/admin/his/charge-capture?company_id=1');
$check('platform administrator sees the selected company encounter', $companyA['status'] === 200 && str_contains($companyA['body'], 'MRN-000001') && !str_contains($companyA['body'], 'diagnosis'));
$check('platform administrator selecting one company does not see the other company encounter', !str_contains($companyA['body'], 'Noura Clinic') && !str_contains($companyA['body'], 'A Closed'));
$companyB = $request('GET', '/admin/his/charge-capture?company_id=2');
$check('platform administrator sees only the second selected company', $companyB['status'] === 200 && (str_contains($companyB['body'], 'Noura Clinic') || str_contains($companyB['body'], 'نورة العيادة')) && !str_contains($companyB['body'], 'Amina Saleh'));
$check('platform administrator with an invalid company is denied', $request('GET', '/admin/his/charge-capture?company_id=999')['status'] === 404);
$platformSaveMissing = $request('POST', '/admin/his/charge-capture/save', [
    '_csrf' => $csrf,
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
]);
$check('platform save without a company creates no charge', $platformSaveMissing['status'] === 404 && (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 0);
$platformCross = $request('POST', '/admin/his/charge-capture/save?company_id=1', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'encounter_id' => (int) $visitB['id'],
    'service_id' => (int) $serviceB['id'],
    'quantity' => 1,
]);
$check('platform save rejects an encounter from another company', $platformCross['status'] === 302 && str_contains($platformCross['headers'], 'error=encounter_denied') && (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 0);
$platformForeignFacility = $request('POST', '/admin/his/charge-capture/save', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'branch_id' => 20,
    'encounter_id' => (int) $visitB['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
]);
$check('platform save rejects a manipulated cross-company facility', $platformForeignFacility['status'] === 302 && str_contains($platformForeignFacility['headers'], 'error=encounter_denied') && (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 0);
$csrf = $login(8);
$page = $request('GET', '/admin/his/charge-capture');
$check('accountant can open charge capture', $page['status'] === 200 && str_contains($page['body'], 'MRN-000001') && str_contains($page['body'], 'charge-capture/save'));
$saved = $request('POST', '/admin/his/charge-capture/save', [
    '_csrf' => $csrf,
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
]);
$check('accountant captures a cash charge', $saved['status'] === 302 && str_contains($saved['headers'], 'saved=1') && (int) $his->query('SELECT amount_cents FROM his_charges WHERE company_id = 1')->fetchColumn() === 15000);
$listed = $request('GET', '/admin/his/charge-capture');
$check('captured charge is listed with the cash amount', $listed['status'] === 200 && str_contains($listed['body'], '150.00 SAR'));
$check('physician cannot open charge capture', $login(1) !== '' && $request('GET', '/admin/his/charge-capture')['status'] === 404);
$check('foundation administrator cannot capture a charge', $login(7) !== '' && $request('POST', '/admin/his/charge-capture/save', [
    '_csrf' => $login(7),
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
])['status'] === 404 && (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 1);
$csrfNorth = $login(9);
$north = $request('GET', '/admin/his/charge-capture');
$check('facility-limited accountant does not see the main facility charge', $north['status'] === 200 && !str_contains($north['body'], '150.00 SAR') && !str_contains($north['body'], 'Amina Saleh'));
$check('facility-limited accountant cannot charge the main facility encounter', $request('POST', '/admin/his/charge-capture/save', [
    '_csrf' => $csrfNorth,
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
])['status'] === 302 && (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 1);
$northManipulated = $request('POST', '/admin/his/charge-capture/save', [
    '_csrf' => $csrfNorth,
    'company_id' => 1,
    'branch_id' => 10,
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
]);
$check('facility-limited save rejects a manipulated facility parameter', $northManipulated['status'] === 302 && (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 1);
$csrfOther = $login(11);
$other = $request('GET', '/admin/his/charge-capture');
$check('other company accountant does not see this company charge', $other['status'] === 200 && !str_contains($other['body'], 'Amina Saleh') && !str_contains($other['body'], '150.00 SAR'));
$otherCross = $request('POST', '/admin/his/charge-capture/save', [
    '_csrf' => $csrfOther,
    'company_id' => 1,
    'encounter_id' => (int) $visit['id'],
    'service_id' => (int) $service['id'],
    'quantity' => 1,
]);
$check('other company save rejects a manipulated company and encounter', $otherCross['status'] === 404 && (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 1);
$check('charge capture writes no ERP invoice', (int) $erp->query('SELECT COUNT(*) FROM rateb_invoices')->fetchColumn() === 0);
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

proc_terminate($process);
proc_close($process);
@unlink($configPath);
@unlink($cookie);

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
