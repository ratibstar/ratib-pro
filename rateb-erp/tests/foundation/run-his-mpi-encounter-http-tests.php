<?php
declare(strict_types=1);

/**
 * HTTP checks for the HIS patient registry and encounters.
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
$erpDb = (string) (getenv('HIS_MPI_HTTP_ERP_DB') ?: 'rateb_test_mpi_http_erp');
$hisDb = (string) (getenv('HIS_MPI_HTTP_HIS_DB') ?: 'rateb_test_mpi_http_his');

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
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (2,1,'Reception A','recv@test.invalid',0,'active'),
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (9,1,'Nurse North','nurse@test.invalid',0,'active'),
 (11,2,'Reception B','recvb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,11);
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
$assign(2, $roleId(1, 'receptionist'));
$assign(7, $roleId(1, 'system_administrator'));
$assign(9, $roleId(1, 'nurse'));
$assign(11, $roleId(2, 'receptionist'));

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-mpi-encounter-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'mpicfg');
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
$descriptor = [1 => ['file', '/tmp/his-mpi-http-server.log', 'w'], 2 => ['file', '/tmp/his-mpi-http-server.log', 'a']];
$process = proc_open($cmd, $descriptor, $pipes, $root, [
    'RATEB_HIS_PLATFORM_SCOPE_HTTP_TEST' => '1',
    'RATEB_HIS_MPI_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
]);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start MPI HTTP server\n");
    exit(1);
}
$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/patients');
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
$check('MPI HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'mpick');
$request = static function (string $method, string $path, array $fields = []) use ($base, $cookie): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $raw = (string) curl_exec($ch);
    $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => $code, 'body' => substr($raw, $headerSize), 'headers' => substr($raw, 0, $headerSize)];
};
$login = static function (int $userId) use ($request): string {
    $response = $request('POST', '/__mpi_test/login', ['user_id' => $userId]);
    $json = json_decode($response['body'], true);

    return is_array($json) ? (string) ($json['csrf'] ?? '') : '';
};
$saved = static function (array $response): bool {
    return $response['status'] === 302 && str_contains($response['headers'], 'saved=1');
};

$guest = $request('GET', '/admin/his/patients?company_id=1');
$check('guest cannot open the patient registry', $guest['status'] === 404);

$csrf = $login(2);
$created = $request('POST', '/admin/his/patients/save', [
    '_csrf' => $csrf,
    'name_en' => 'Amina Saleh',
    'name_ar' => 'أمينة صالح',
    'sex' => 'female',
    'date_of_birth' => '1990-04-12',
    'national_id' => '1000000001',
    'mobile' => '0500000001',
    'preferred_language' => 'ar',
]);
$patientId = (int) $his->query("SELECT id FROM his_patients WHERE company_id = 1 AND mrn = 'MRN-000001'")->fetchColumn();
$check('receptionist registers a patient and writes the audit row', $saved($created) && $patientId > 0 && (int) $his->query("SELECT COUNT(*) FROM his_sensitive_audit_log WHERE action = 'his_patient_created'")->fetchColumn() === 1);
$page = $request('GET', '/admin/his/patients');
$check('receptionist sees the registered patient', $page['status'] === 200 && str_contains($page['body'], 'MRN-000001') && (str_contains($page['body'], 'Amina Saleh') || str_contains($page['body'], 'أمينة صالح')));
$dup = $request('POST', '/admin/his/patients/save', [
    '_csrf' => $csrf,
    'name_en' => 'Amina Saleh',
    'sex' => 'female',
    'date_of_birth' => '1990-04-12',
    'national_id' => '1000000001',
    'mobile' => '0500000001',
    'preferred_language' => 'ar',
]);
$check('duplicate create is refused', $dup['status'] === 302 && str_contains($dup['headers'], 'duplicate_patient') && (int) $his->query('SELECT COUNT(*) FROM his_patients WHERE company_id = 1')->fetchColumn() === 1);

$csrfPhys = $login(1);
$physWrite = $request('POST', '/admin/his/patients/save', [
    '_csrf' => $csrfPhys,
    'name_en' => 'Other',
    'sex' => 'male',
    'date_of_birth' => '1980-01-01',
    'mobile' => '0500000099',
    'preferred_language' => 'en',
]);
$check('physician cannot register a patient', $physWrite['status'] === 404 && (int) $his->query('SELECT COUNT(*) FROM his_patients WHERE company_id = 1')->fetchColumn() === 1);
$opened = $request('POST', '/admin/his/encounters/save', [
    '_csrf' => $csrfPhys,
    'patient_id' => $patientId,
    'branch_id' => 10,
    'encounter_type' => 'outpatient',
]);
$encounterId = (int) $his->query('SELECT id FROM his_encounters WHERE company_id = 1 AND patient_id = ' . $patientId)->fetchColumn();
$check('physician opens an encounter', $saved($opened) && $encounterId > 0);
$detail = $request('GET', '/admin/his/encounters?id=' . $encounterId);
$check('encounter page shows the encounter number for a later charge', $detail['status'] === 200 && str_contains($detail['body'], (string) $encounterId) && (str_contains($detail['body'], 'later charge') || str_contains($detail['body'], 'مرجع الرسم لاحقاً')));

$csrfAdmin = $login(7);
$adminPatients = $request('GET', '/admin/his/patients');
$check('foundation administrator cannot open the patient registry', $adminPatients['status'] === 404);

$csrfOther = $login(11);
$otherPage = $request('GET', '/admin/his/patients');
$check('other company receptionist does not see this patient', $otherPage['status'] === 200 && !str_contains($otherPage['body'], 'Amina Saleh') && !str_contains($otherPage['body'], 'أمينة صالح') && !str_contains($otherPage['body'], 'MRN-000001'));
$cross = $request('GET', '/admin/his/patients?id=' . $patientId);
$check('other company cannot open this patient record', $cross['status'] === 404);

$csrfNurse = $login(9);
$north = $request('GET', '/admin/his/encounters');
$check('north facility nurse does not see the main facility encounter', $north['status'] === 200 && (str_contains($north['body'], 'No encounters are in your authorized view.') || str_contains($north['body'], 'لا توجد زيارات في نطاقك المصرح.')) && !str_contains($north['body'], 'A Main'));
$northDetail = $request('GET', '/admin/his/encounters?id=' . $encounterId);
$check('north facility nurse cannot open the main facility encounter', $northDetail['status'] === 404);
$northOpen = $request('POST', '/admin/his/encounters/save', [
    '_csrf' => $csrfNurse,
    'patient_id' => $patientId,
    'branch_id' => 10,
    'encounter_type' => 'outpatient',
]);
$check('north facility nurse cannot open a main facility encounter', $northOpen['status'] === 302 && str_contains($northOpen['headers'], 'facility_denied') && (int) $his->query('SELECT COUNT(*) FROM his_encounters WHERE branch_id = 10')->fetchColumn() === 1);

$csrfPlatform = $login(4);
$selector = $request('GET', '/admin/his/patients');
$check('platform administrator chooses a company before seeing patients', $selector['status'] === 200 && str_contains($selector['body'], 'Synthetic Hospital A') && !str_contains($selector['body'], 'Amina Saleh'));
$companyA = $request('GET', '/admin/his/patients?company_id=1');
$check('platform administrator sees the selected company patients', $companyA['status'] === 200 && (str_contains($companyA['body'], 'Amina Saleh') || str_contains($companyA['body'], 'أمينة صالح')));
$companyB = $request('GET', '/admin/his/patients?company_id=2');
$check('platform administrator does not mix companies', $companyB['status'] === 200 && !str_contains($companyB['body'], 'Amina Saleh') && !str_contains($companyB['body'], 'أمينة صالح'));

$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);
$check('MPI screens do not create charges or invoices', (int) $his->query('SELECT COUNT(*) FROM his_charges')->fetchColumn() === 0 && $his->query("SHOW TABLES LIKE 'his_invoices'")->fetchColumn() === false);

proc_terminate($process);
proc_close($process);
@unlink($configPath);
@unlink($cookie);

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
