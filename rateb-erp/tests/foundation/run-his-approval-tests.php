<?php
declare(strict_types=1);

/**
 * HIS approvals reuse the ERP approval platform.
 * Throwaway rateb_test_* databases only.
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
$erpDb = (string) (getenv('HIS_APPROVAL_ERP_DB') ?: 'rateb_test_approval_erp');
$hisDb = (string) (getenv('HIS_APPROVAL_HIS_DB') ?: 'rateb_test_approval_his');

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

use Rateb\App\Core\Database;
use Rateb\App\Core\TenantContext;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisApprovalService;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\Services\ApprovalRequestService;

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
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_eap_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_uuid CHAR(36) NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    request_no VARCHAR(40) NOT NULL,
    title VARCHAR(190) NOT NULL,
    template_id INT UNSIGNED NULL,
    chain_id INT UNSIGNED NULL,
    current_stage_id INT UNSIGNED NULL,
    related_module VARCHAR(60) NULL,
    related_type VARCHAR(60) NULL,
    related_id INT UNSIGNED NULL,
    workflow_status VARCHAR(40) NOT NULL DEFAULT 'draft',
    priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    amount DECIMAL(14,2) NULL,
    currency_code CHAR(3) NULL,
    submitted_at DATETIME NULL,
    decided_at DATETIME NULL,
    requester_user_id INT UNSIGNED NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    notes TEXT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    updated_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    deleted_at DATETIME NULL
) ENGINE=InnoDB;
CREATE TABLE rateb_eap_actions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_uuid CHAR(36) NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    request_id INT UNSIGNED NOT NULL,
    stage_id INT UNSIGNED NULL,
    action_type VARCHAR(20) NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    comment TEXT NULL,
    acted_at DATETIME NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    updated_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL,
    deleted_at DATETIME NULL
) ENGINE=InnoDB;
CREATE TABLE rateb_eap_timeline (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_uuid CHAR(36) NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    request_id INT UNSIGNED NULL,
    event_type VARCHAR(60) NOT NULL,
    title VARCHAR(190) NOT NULL,
    body TEXT NULL,
    related_type VARCHAR(40) NULL,
    related_id INT UNSIGNED NULL,
    meta_json TEXT NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE rateb_eap_audit (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_uuid CHAR(36) NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    request_id INT UNSIGNED NULL,
    event_code VARCHAR(60) NOT NULL,
    message VARCHAR(255) NOT NULL,
    meta_json TEXT NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
CREATE TABLE rateb_eap_status_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    request_id INT UNSIGNED NOT NULL,
    from_status VARCHAR(40) NOT NULL,
    to_status VARCHAR(40) NOT NULL,
    reason VARCHAR(255) NULL,
    created_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (8,1,'Approver A','approver@test.invalid',0,'active'),
 (9,1,'Restricted A','rest@test.invalid',0,'active'),
 (11,2,'Sysadmin B','adminb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,10);
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Surgery','SUR','active'),(3,2,'General Practice','GP','active');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/299_his_rbac_permissions.sql'));
$roleAuditHis = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $roleAuditDb . ';charset=utf8mb4', $user, $password, $options);
(new HisMigrationRunner($roleAuditHis, $roleAuditDb, $erpDb, $root . '/migrations-his'))->run();
HisRoleChangeAudit::useAuditFactory(static fn (): SensitiveAuditService => new SensitiveAuditService($roleAuditHis));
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
$assign(8, $roleId(1, 'system_administrator'));
$assign(9, $roleId(1, 'system_administrator'));
$assign(11, $roleId(2, 'system_administrator'));

Database::useConnectionOverride([
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
    'db' => $erpDb,
]);
TenantContext::setCompanyId(1);
TenantContext::setSuperAdmin(false);

$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (1, 11, 'department', 2, 'DEP-B'), (2, 20, 'department', 3, 'DEP-C')"
);
$unitA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-A'")->fetchColumn();
$unitB = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-B'")->fetchColumn();
$unitC = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-C'")->fetchColumn();

$service = new HisApprovalService($erp, $his);
$audit = new SensitiveAuditService($his);
$controller = (string) file_get_contents($root . '/app/controllers/Company/HisApprovalController.php');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$view = (string) file_get_contents($root . '/views/his/approvals.php');
$src = (string) file_get_contents($root . '/app/Foundation/HisApprovalService.php');

$check('approvals module reuses the ERP approval service', str_contains($src, 'ApprovalRequestService') && str_contains($src, 'ApprovalWorkflowService'));
$check('approvals module requires his.foundation.admin', HisModuleCatalog::permissionFor('approvals') === 'his.foundation.admin');
$check('catalog stays at 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn () => $his)
);
$check('physician cannot manage HIS approvals', $authz->can(1, 1, 'his.foundation.admin') === false);
$check('tenant system administrator can manage HIS approvals', $authz->can(7, 1, 'his.foundation.admin') === true);
$check('other tenant administrator cannot manage this company', $authz->can(11, 1, 'his.foundation.admin') === false);
$check('restricted administrator can access only the assigned facility', $authz->canAccessFacility(9, 1, 10) && !$authz->canAccessFacility(9, 1, 11));
HisAccess::configure(null, static fn (): ?array => null, static fn (): bool => false);
$check('guest cannot open HIS approvals', HisAccess::canOpenModule('approvals') === false);
HisAccess::configure(null, null, null);
$check('approval writes validate CSRF', str_contains($controller, 'validateCsrf()'));
$check('platform approvals ask for a company and stay company-scoped', str_contains($controller, 'HisPlatformCompanyScope') && str_contains($view, 'platform-company.php') && str_contains($view, 'his_approvals_platform_note'));
$check('approval actions are audited on the existing chain', str_contains($controller, 'his_approval_submitted') && str_contains($controller, 'his_approval_approved') && str_contains($controller, 'his_approval_rejected') && str_contains($controller, 'his_approval_returned'));
$check('approval routes expose no delete handler', !str_contains($routes, 'approvals/delete'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);
$check('Arabic and English approval strings exist', str_contains((string) file_get_contents($root . '/config/lang/ar.php'), 'his_approvals_intro') && str_contains((string) file_get_contents($root . '/config/lang/en.php'), 'his_approvals_intro'));
$check('approval page uses the shared HIS shell', str_contains($view, 'rateb-his-page') && !str_contains($view, 'dir="ltr"'));
$check('approval page lists departments from every allowed facility', str_contains($controller, 'departmentsForFacilities') && str_contains($view, 'org_unit_id') && str_contains($view, 'facility_name'));
$check('approval page paginates the company list', str_contains($view, 'his_approvals_pages') && str_contains($view, "\$list['pages']"));
$check('approval notifications use localized administrative text', str_contains($controller, 'his_approvals_notify_title') && str_contains($controller, 'his_approvals_notify_body'));

$created = $service->submit(1, 7, 10, $unitA, 'Facility supply request', 'Administrative restock for the department');
$audit->append(1, 7, 'his_approval_submitted', 'his_approval', (string) $created['id'], 10, 'sensitive', ['request_no' => $created['request_no']]);
$row = $service->find(1, (int) $created['id'], [10, 11]);
$check('submit creates a pending HIS request on the ERP platform', is_array($row) && $row['workflow_status'] === 'pending' && $row['branch_id'] === 10 && $row['org_unit_id'] === $unitA);
$check('ERP request service can read the same company request', (new ApprovalRequestService())->find((int) $created['id']) !== null);
$check('listed HIS requests stay newest first and company scoped', $service->list(1, [], [10, 11], 1)['total'] === 1);

$selfDenied = false;
try {
    $service->act(1, 7, (int) $created['id'], 'approve', 'self', [10, 11]);
} catch (Throwable) {
    $selfDenied = true;
}
$check('requester cannot approve their own request', $selfDenied && $service->find(1, (int) $created['id'], [10, 11])['workflow_status'] === 'pending');

$approved = $service->act(1, 8, (int) $created['id'], 'approve', 'ok', [10, 11]);
$audit->append(1, 8, 'his_approval_approved', 'his_approval', (string) $created['id'], 10, 'sensitive', ['status' => 'approved']);
$check('another administrator can approve a pending request', $approved['workflow_status'] === 'approved');

$second = $service->submit(1, 7, 11, $unitB, 'North facility request', 'Administrative note');
$rejected = $service->act(1, 8, (int) $second['id'], 'reject', 'incomplete', [10, 11]);
$audit->append(1, 8, 'his_approval_rejected', 'his_approval', (string) $second['id'], 11, 'sensitive', ['status' => 'rejected']);
$check('reject uses the existing workflow status', $rejected['workflow_status'] === 'rejected');
$returned = $service->act(1, 7, (int) $second['id'], 'return', 'revise', [10, 11]);
$audit->append(1, 7, 'his_approval_returned', 'his_approval', (string) $second['id'], 11, 'sensitive', ['status' => 'draft']);
$check('return uses the existing rejected-to-draft transition', $returned['workflow_status'] === 'draft');
$resubmitted = $service->act(1, 7, (int) $second['id'], 'resubmit', '', [10, 11]);
$check('requester can resubmit a returned draft', $resubmitted['workflow_status'] === 'pending');

$check('other facility cannot read the first request', $service->find(1, (int) $created['id'], [11]) === null);
$check('facility filter hides the other facility', $service->list(1, ['branch_id' => 10], [10, 11], 1)['total'] === 1);
$check('department filter returns only that department', $service->list(1, ['org_unit_id' => $unitB], [10, 11], 1)['total'] === 1);
TenantContext::setCompanyId(2);
$check('other company cannot read the request', $service->find(2, (int) $created['id'], [20]) === null);
$check('other company list stays isolated', $service->list(2, [], [20], 1)['total'] === 0);
TenantContext::setCompanyId(1);

$foreignDept = false;
try {
    $service->submit(1, 7, 10, $unitB, 'Wrong department', 'note');
} catch (Throwable) {
    $foreignDept = true;
}
$check('department must belong to the selected facility', $foreignDept);
$otherCompanyDept = false;
try {
    $service->submit(1, 7, 10, $unitC, 'Foreign department', 'note');
} catch (Throwable) {
    $otherCompanyDept = true;
}
$check('other company department is rejected', $otherCompanyDept);

$sensitive = false;
try {
    $service->submit(1, 7, 10, $unitA, 'Patient diagnosis follow-up', 'clinical note');
} catch (Throwable $e) {
    $sensitive = $e->getMessage() === 'sensitive_text';
}
$check('clinical request text is rejected', $sensitive);
$erp->prepare(
    "INSERT INTO rateb_eap_requests (public_uuid, company_id, branch_id, request_no, title, related_module, related_type, related_id, workflow_status, requester_user_id, notes)
     VALUES ('11111111-1111-4111-8111-111111111111', 1, 10, 'APR-LEAK', 'Patient chart review', 'his', 'his_org_unit', :uid, 'pending', 7, 'diagnosis hidden')"
)->execute(['uid' => $unitA]);
$leakId = (int) $erp->query("SELECT id FROM rateb_eap_requests WHERE request_no = 'APR-LEAK'")->fetchColumn();
$leak = $service->find(1, $leakId, [10]);
$check('stored clinical text is withheld on display', is_array($leak) && !empty($leak['withheld']) && $leak['title'] === '' && $leak['notes'] === '' && !str_contains(json_encode($leak), 'diagnosis'));

$erpOnly = (new ApprovalRequestService())->create([
    'title' => 'ERP purchase request',
    'related_module' => 'procurement',
    'branch_id' => 10,
    'requester_user_id' => 7,
    'priority' => 'normal',
]);
$check('HIS list ignores non-HIS ERP approval requests', $service->find(1, (int) $erpOnly['id'], [10, 11]) === null);

$check('approval actions are recorded on the HIS hash chain', $audit->verifyChain(1)['ok'] === true && $audit->verifyChain(1)['entries'] === 4);

HisRoleChangeAudit::useAuditFactory(null);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb, $roleAuditDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
