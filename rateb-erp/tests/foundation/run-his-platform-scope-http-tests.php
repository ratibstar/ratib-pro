<?php
declare(strict_types=1);

/**
 * Platform Super Admin company selection for documents, approvals, master data, and audit.
 * Throwaway rateb_test_* databases only. Clinical charts stay closed.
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
$erpDb = (string) (getenv('HIS_SCOPE_ERP_DB') ?: 'rateb_test_scope_erp');
$hisDb = (string) (getenv('HIS_SCOPE_HIS_DB') ?: 'rateb_test_scope_his');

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

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
$roleAuditDb = $hisDb . '_ra';
foreach ([$erpDb, $hisDb, $roleAuditDb] as $name) {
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
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_eap_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_uuid CHAR(36) NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    request_no VARCHAR(40) NOT NULL,
    title VARCHAR(190) NOT NULL,
    related_module VARCHAR(60) NULL,
    related_type VARCHAR(60) NULL,
    related_id INT UNSIGNED NULL,
    workflow_status VARCHAR(40) NOT NULL DEFAULT 'draft',
    requester_user_id INT UNSIGNED NULL,
    notes TEXT NULL,
    deleted_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (11,2,'Sysadmin B','adminb@test.invalid',0,'active');
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(3,2,'General Practice','GP','active');
INSERT INTO rateb_eap_requests (public_uuid, company_id, branch_id, request_no, title, related_module, related_type, related_id, workflow_status, requester_user_id, notes)
VALUES
 ('11111111-1111-4111-8111-111111111111', 1, 10, 'APR-A', 'Company A supply request', 'his', 'his_org_unit', 1, 'pending', 7, 'Administrative restock'),
 ('22222222-2222-4222-8222-222222222222', 2, 20, 'APR-B', 'Company B supply request', 'his', 'his_org_unit', 2, 'pending', 11, 'Administrative restock');
SQL);
$erp->exec('ALTER TABLE rateb_companies ADD COLUMN modules TEXT NULL');
$erp->exec('UPDATE rateb_companies SET modules = \'["his"]\'');
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
$roleAuditHis = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $roleAuditDb . ';charset=utf8mb4', $user, $password, $options);
(new HisMigrationRunner($roleAuditHis, $roleAuditDb, $erpDb, $root . '/migrations-his'))->run();
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($roleAuditHis));
$templates = new HisRoleTemplateService($erp);
$templates->ensureForCompany(1);
$templates->ensureForCompany(2);
$roleId = static function (int $companyId) use ($erp): int {
    $stmt = $erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :c AND slug = :s');
    $stmt->execute(['c' => $companyId, 's' => HisPermissionCatalog::roleSlug('system_administrator')]);

    return (int) $stmt->fetchColumn();
};
$erp->prepare('INSERT INTO rateb_user_roles VALUES (7, :r)')->execute(['r' => $roleId(1)]);
$erp->prepare('INSERT INTO rateb_user_roles VALUES (11, :r)')->execute(['r' => $roleId(2)]);
$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (2, 20, 'department', 3, 'DEP-B')"
);
$his->exec(
    "INSERT INTO his_master_data (company_id, branch_id, category, code, name, status)
     VALUES (1, 10, 'visit_class', 'VA', 'Company A visit class', 'active'),
            (2, 20, 'visit_class', 'VB', 'Company B visit class', 'active')"
);
$his->exec(
    "INSERT INTO his_foundation_files
     (company_id, branch_id, owner_user_id, original_name, stored_name, mime_type, byte_size, sha256, classification)
     VALUES
     (1, 10, 7, 'company-a-policy.txt', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'text/plain', 12, '" . str_repeat('a', 64) . "', 'internal'),
     (2, 20, 11, 'company-b-policy.txt', 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'text/plain', 12, '" . str_repeat('b', 64) . "', 'internal'),
     (1, 10, 7, 'company-a-chart.txt', 'cccccccccccccccccccccccccccccccc', 'text/plain', 12, '" . str_repeat('c', 64) . "', 'clinical')"
);
$audit = new SensitiveAuditService($his);
$audit->append(1, 7, 'his_scope_company_a', 'his_master_data', '1', 10, 'internal', ['code' => 'VA']);
$audit->append(2, 11, 'his_scope_company_b', 'his_master_data', '2', 20, 'internal', ['code' => 'VB']);
$audit->append(1, 9999, 'his_scope_missing_user', 'his_master_data', '9', 10, 'internal', ['code' => 'MISS']);
$hashBefore = (string) $his->query("SELECT entry_hash FROM his_sensitive_audit_log WHERE company_id = 1 AND action = 'his_scope_company_a'")->fetchColumn();

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-platform-scope-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'scopecfg');
file_put_contents($configPath, json_encode([
    'erp_db' => $erpDb,
    'his_db' => $hisDb,
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
], JSON_UNESCAPED_SLASHES));
chmod($configPath, 0600);
$storage = sys_get_temp_dir() . '/his-scope-' . bin2hex(random_bytes(3));
$cmd = [PHP_BINARY, '-S', $listen, $router];
$descriptor = [1 => ['file', '/tmp/his-scope-http-server.log', 'w'], 2 => ['file', '/tmp/his-scope-http-server.log', 'a']];
$processEnv = [
    'RATEB_HIS_PLATFORM_SCOPE_HTTP_TEST' => '1',
    'RATEB_HIS_PLATFORM_SCOPE_HTTP_CONFIG' => $configPath,
    'RATEB_STORAGE_PATH' => $storage,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
];
$process = proc_open($cmd, $descriptor, $pipes, $root, $processEnv);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start platform scope HTTP server\n");
    exit(1);
}
$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/master-data');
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
$check('platform scope HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'scopeck');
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
    $response = $request('POST', '/__scope_test/login', ['user_id' => $userId]);
    $payload = json_decode($response['body'], true);

    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
};

$guest = $request('GET', '/admin/his/documents?company_id=1');
$check('guest document read is rejected', $guest['status'] === 404 && !str_contains($guest['body'], 'company-a-policy'));

$csrf = $login(4);
foreach ([
    'documents' => ['company-a-policy', 'company-b-policy'],
    'approvals' => ['Company A supply request', 'Company B supply request'],
    'master-data' => ['Company A visit class', 'Company B visit class'],
    'audit' => ['his_scope_company_a', 'his_scope_company_b'],
] as $screen => $markers) {
    $selector = $request('GET', '/admin/his/' . $screen);
    $check(
        'platform Super Admin ' . $screen . ' page lists companies and no tenant rows',
        $selector['status'] === 200
            && str_contains($selector['body'], 'Synthetic Hospital A')
            && str_contains($selector['body'], 'Synthetic Clinic B')
            && str_contains($selector['body'], 'name="company_id"')
            && !str_contains($selector['body'], $markers[0])
            && !str_contains($selector['body'], $markers[1])
    );
    $companyA = $request('GET', '/admin/his/' . $screen . '?company_id=1' . ($screen === 'documents' ? '&branch_id=10' : ''));
    $check(
        'platform Super Admin ' . $screen . ' for company A hides company B',
        $companyA['status'] === 200 && str_contains($companyA['body'], $markers[0]) && !str_contains($companyA['body'], $markers[1])
    );
    $companyB = $request('GET', '/admin/his/' . $screen . '?company_id=2' . ($screen === 'documents' ? '&branch_id=20' : ''));
    $check(
        'platform Super Admin ' . $screen . ' for company B hides company A',
        $companyB['status'] === 200 && str_contains($companyB['body'], $markers[1]) && !str_contains($companyB['body'], $markers[0])
    );
    $missing = $request('GET', '/admin/his/' . $screen . '?company_id=999');
    $check('platform Super Admin cannot open a missing company on ' . $screen, $missing['status'] === 404);
}

$docsA = $request('GET', '/admin/his/documents?company_id=1&branch_id=10');
$check('clinical document stays closed for the selected company', $docsA['status'] === 200 && !str_contains($docsA['body'], 'company-a-chart'));
$foreignFile = $request('GET', '/admin/his/documents/2/file?company_id=1');
$check('platform Super Admin cannot download another company document under the selected company', $foreignFile['status'] === 404);
$clinicalFile = $request('GET', '/admin/his/documents/3/file?company_id=1');
$check('clinical file download stays closed', $clinicalFile['status'] === 404);

$auditA = $request('GET', '/admin/his/audit?company_id=1');
$check('audit list shows the ERP user name instead of the internal id', $auditA['status'] === 200 && str_contains($auditA['body'], 'Sysadmin A') && str_contains($auditA['body'], 'Platform Admin'));
$check('audit list does not invent a name when the identity is missing', str_contains($auditA['body'], 'User name unavailable') || str_contains($auditA['body'], 'اسم المستخدم غير متاح'));
$hashAfter = (string) $his->query("SELECT entry_hash FROM his_sensitive_audit_log WHERE company_id = 1 AND action = 'his_scope_company_a'")->fetchColumn();
$check('displaying a user name does not rewrite the audit hash', $hashBefore !== '' && $hashBefore === $hashAfter);

$created = $request('POST', '/admin/his/master-data/save', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'category' => 'priority_level',
    'code' => 'PA',
    'name' => 'Company A priority',
    'branch_id' => 10,
]);
$afterCreate = $request('GET', '/admin/his/master-data?company_id=1');
$afterOther = $request('GET', '/admin/his/master-data?company_id=2');
$check(
    'platform Super Admin can add a master data row only for the selected company',
    $created['status'] === 302
        && str_contains($created['headers'], 'company_id=1')
        && str_contains($afterCreate['body'], 'Company A priority')
        && !str_contains($afterOther['body'], 'Company A priority')
);
$crossCreate = $request('POST', '/admin/his/master-data/save', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'category' => 'priority_level',
    'code' => 'PX',
    'name' => 'Foreign facility row',
    'branch_id' => 20,
]);
$check(
    'platform Super Admin cannot write master data on another company facility',
    $crossCreate['status'] === 302
        && (int) $his->query("SELECT COUNT(*) FROM his_master_data WHERE code = 'PX'")->fetchColumn() === 0
);
$missingWrite = $request('POST', '/admin/his/master-data/save', [
    '_csrf' => $csrf,
    'category' => 'priority_level',
    'code' => 'PN',
    'name' => 'No company',
    'branch_id' => 10,
]);
$check('platform Super Admin write without company_id is rejected', $missingWrite['status'] === 404 && (int) $his->query("SELECT COUNT(*) FROM his_master_data WHERE code = 'PN'")->fetchColumn() === 0);

$verified = $request('POST', '/admin/his/audit/verify', ['_csrf' => $csrf, 'company_id' => 1]);
$check('platform Super Admin can verify the selected company audit chain', $verified['status'] === 302 && str_contains($verified['headers'], 'company_id=1') && str_contains($verified['headers'], 'verified=1'));
$verifyOther = $request('POST', '/admin/his/audit/verify', ['_csrf' => $csrf, 'company_id' => 2]);
$companyBAudit = (int) $his->query("SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = 2 AND action = 'his_audit_chain_verified'")->fetchColumn();
$companyAAudit = (int) $his->query("SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = 1 AND action = 'his_audit_chain_verified'")->fetchColumn();
$check('audit verification is stored on the selected company chain only', $verifyOther['status'] === 302 && $companyAAudit === 1 && $companyBAudit === 1);

$csrfA = $login(7);
foreach (['documents', 'approvals', 'master-data', 'audit'] as $screen) {
    $own = $request('GET', '/admin/his/' . $screen . ($screen === 'documents' ? '?branch_id=10' : ''));
    $marker = [
        'documents' => 'company-a-policy',
        'approvals' => 'Company A supply request',
        'master-data' => 'Company A visit class',
        'audit' => 'his_scope_company_a',
    ][$screen];
    $foreignMarker = [
        'documents' => 'company-b-policy',
        'approvals' => 'Company B supply request',
        'master-data' => 'Company B visit class',
        'audit' => 'his_scope_company_b',
    ][$screen];
    $check(
        'company A user sees only company A ' . $screen,
        $own['status'] === 200 && str_contains($own['body'], $marker) && !str_contains($own['body'], $foreignMarker) && !str_contains($own['body'], 'his-platform-company')
    );
    $foreignGet = $request('GET', '/admin/his/' . $screen . '?company_id=2');
    $check('company A user cross-company ' . $screen . ' read is rejected', $foreignGet['status'] === 404 && !str_contains($foreignGet['body'], $foreignMarker));
}
$tenantWrite = $request('POST', '/admin/his/master-data/save', [
    '_csrf' => $csrfA,
    'company_id' => 2,
    'category' => 'priority_level',
    'code' => 'STEAL',
    'name' => 'Stolen row',
    'branch_id' => 20,
]);
$check('company A user cross-company master data write is rejected', $tenantWrite['status'] === 404 && (int) $his->query("SELECT COUNT(*) FROM his_master_data WHERE code = 'STEAL'")->fetchColumn() === 0);
$tenantVerify = $request('POST', '/admin/his/audit/verify', ['_csrf' => $csrfA, 'company_id' => 2]);
$check('company A user cannot verify another company audit chain', $tenantVerify['status'] === 404);
$tenantFile = $request('GET', '/admin/his/documents/2/file?company_id=2');
$check('company A user cannot download another company document', $tenantFile['status'] === 404);

$csrfPhys = $login(1);
$phys = $request('GET', '/admin/his/master-data');
$check('company user without foundation administration cannot open master data', $phys['status'] === 404);
$physAudit = $request('GET', '/admin/his/audit');
$check('company user without audit permission cannot open the audit trail', $physAudit['status'] === 404);

$check('clinical charts stay closed during platform scope checks', HisAccess::clinicalOpen() === false);
$help = (string) file_get_contents(dirname($root) . '/js/help-center/help-center-builtin-content.js');
$chat = (string) file_get_contents(dirname($root) . '/js/chat-widget.js');
$agent = (string) file_get_contents($root . '/config/agent.php');
$seed = (string) file_get_contents(dirname($root) . '/api/help-center/seed-tutorial-content.php');
$check(
    'Help Center, assistant, and Chat Board document the HIS company selector',
    str_contains($help, 'Documents, approvals, master data, and audit for one company')
        && str_contains($seed, 'healthcare-his-company-scope')
        && str_contains($chat, "id: 'his_company_scope'")
        && str_contains($agent, 'Documents, approvals, master data, and audit each ask the platform administrator to choose a company')
);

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
    foreach ([$erpDb, $hisDb, $roleAuditDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
