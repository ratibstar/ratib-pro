<?php
declare(strict_types=1);

/**
 * Phase 4 shared foundation tests. Synthetic data only. Local MariaDB only.
 * Usage: php rateb-erp/tests/foundation/run-phase4-foundation-tests.php
 */

$root = dirname(__DIR__, 2);
require_once $root . '/app/Foundation/HealthcareMode.php';
require_once $root . '/app/Foundation/HisPermissionCatalog.php';
require_once $root . '/app/Foundation/HisAuthorizationService.php';
require_once $root . '/app/Foundation/OrganizationStructureService.php';
require_once $root . '/app/Foundation/SensitiveAuditService.php';
require_once $root . '/app/Foundation/FoundationFileService.php';
require_once $root . '/app/Foundation/ApiCredentialVerifier.php';
require_once $root . '/app/Foundation/PostingContracts.php';
require_once $root . '/app/Foundation/HealthcareCsrf.php';
require_once $root . '/app/Foundation/SharedFoundationServices.php';

use Rateb\App\Foundation\ApiCredentialVerifier;
use Rateb\App\Foundation\FoundationFileService;
use Rateb\App\Foundation\HealthcareMode;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\Foundation\SharedFoundationServices;

$failed = 0;
$passed = 0;
$check = static function (string $name, bool $ok) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$name}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$name}\n";
};

$check('healthcare mode defaults off', HealthcareMode::enabled() === false);
$check('HIS catalog includes chart hooks without enabling charts', HisPermissionCatalog::isClinicalChartPermission('his.chart.view'));
$check('empty HIS permission is denied', (new HisAuthorizationService())->can(1, '', ['his.chart.view']) === false);
$check('unknown permission is denied', (new HisAuthorizationService())->can(1, 'inventory.manage', ['inventory.manage']) === false);
$check('explicit HIS grant is allowed in memory', (new HisAuthorizationService())->can(1, 'his.audit.view', ['his.audit.view']) === true);
$check('super admin flag does not grant HIS access', (new HisAuthorizationService())->can(1, 'his.chart.view', ['his.audit.view'], true) === false);
$check('clinical access blocked while healthcare mode off', (static function (): bool {
    try {
        (new HisAuthorizationService())->assertClinicalAccessAllowed();
        return false;
    } catch (RuntimeException $e) {
        return $e->getMessage() === 'clinical_access_blocked_healthcare_mode_off';
    }
})());

$hash = password_hash('synthetic-pass', PASSWORD_DEFAULT);
$check('API verifier accepts password column', ApiCredentialVerifier::passwordMatches(['password' => $hash], 'synthetic-pass'));
$check('API verifier accepts password_hash column', ApiCredentialVerifier::passwordMatches(['password' => '', 'password_hash' => $hash], 'synthetic-pass'));
$check('API verifier rejects wrong password', ApiCredentialVerifier::passwordMatches(['password' => $hash], 'nope') === false);
$check('healthcare token gate open when mode off', ApiCredentialVerifier::healthcareTokenAllowed(['two_factor_enabled' => 0]));

putenv('RATEB_HEALTHCARE_MODE=1');
$check('healthcare mode can be enabled', HealthcareMode::enabled() === true);
$check('healthcare token requires 2FA', ApiCredentialVerifier::healthcareTokenAllowed(['two_factor_enabled' => 0]) === false);
$check('healthcare token allows enrolled 2FA', ApiCredentialVerifier::healthcareTokenAllowed(['two_factor_enabled' => 1]) === true);
putenv('RATEB_HEALTHCARE_MODE');

$reuse = (new SharedFoundationServices())->reusedModules();
$check('reuses ERP document service', $reuse['documents'] === 'Rateb\\App\\Services\\DocumentService');
$check('reuses ERP notification service', $reuse['notifications'] === 'Rateb\\App\\Services\\NotificationService');
$check('reuses ERP approval service', $reuse['approvals'] === 'Rateb\\App\\Services\\ApprovalService');
$check('posting contracts exist for later phases', interface_exists('Rateb\\App\\Foundation\\ChargePostingContract'));

$dsnHost = getenv('DB_HOST') ?: '127.0.0.1';
$pdo = new PDO(
    'mysql:host=' . $dsnHost . ';dbname=rateb_phase4_foundation;charset=utf8mb4',
    getenv('DB_USER') ?: 'rateb',
    getenv('DB_PASS') ?: 'rateb',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ([
    'rateb_foundation_files',
    'rateb_sensitive_audit_log',
    'rateb_user_org_units',
    'rateb_org_units',
    'rateb_permissions',
    'rateb_users',
    'rateb_branches',
    'rateb_companies',
    'rateb_plans',
] as $table) {
    $pdo->exec('DROP TABLE IF EXISTS ' . $table);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

$pdo->exec("CREATE TABLE rateb_plans (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE rateb_companies (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(200) NOT NULL,
    slug VARCHAR(120) NOT NULL UNIQUE,
    email VARCHAR(190) NOT NULL,
    status ENUM('active','suspended','pending') NOT NULL DEFAULT 'pending',
    plan_id INT UNSIGNED NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE rateb_users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NULL,
    name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    is_super_admin TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('active','inactive','suspended') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE rateb_branches (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL,
    code VARCHAR(50) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    CONSTRAINT fk_branch_company FOREIGN KEY (company_id) REFERENCES rateb_companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE rateb_permissions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(120) NOT NULL UNIQUE,
    module VARCHAR(80) NOT NULL,
    description VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$sql = file_get_contents($root . '/migrations/299_his_shared_foundation.sql');
if ($sql === false) {
    fwrite(STDERR, "Missing foundation migration\n");
    exit(1);
}
$pdo->exec($sql);

$pdo->exec("INSERT INTO rateb_companies (name, slug, email, status) VALUES
    ('Synthetic Org A', 'synth-a', 'a@example.test', 'active'),
    ('Synthetic Org B', 'synth-b', 'b@example.test', 'active')");
$pdo->exec("INSERT INTO rateb_branches (company_id, name, code, status) VALUES
    (1, 'Synthetic Facility A1', 'A1', 'active'),
    (2, 'Synthetic Facility B1', 'B1', 'active')");
$pdo->exec("INSERT INTO rateb_users (company_id, name, email, password, is_super_admin, status) VALUES
    (1, 'Synthetic Nurse', 'nurse@example.test', 'x', 0, 'active')");

$org = new OrganizationStructureService($pdo);
$check('organization lookup is tenant scoped', ($org->organization(1)['slug'] ?? '') === 'synth-a');
$deptId = $org->createUnit(1, 1, 'department', 'OPD', 'Outpatient', null, 'العيادات');
$clinicId = $org->createUnit(1, 1, 'clinic', 'OPD-1', 'Clinic 1', $deptId);
$check('department and clinic created under facility', $deptId > 0 && $clinicId > 0);
$units = $org->unitsForFacility(1, 1);
$check('facility lists two synthetic units', count($units) === 2);

$crossTenantBlocked = false;
try {
    $org->createUnit(1, 2, 'department', 'X', 'Wrong tenant');
} catch (RuntimeException $e) {
    $crossTenantBlocked = $e->getMessage() === 'facility_tenant_mismatch';
}
$check('cannot attach a unit to another tenant facility', $crossTenantBlocked);

$org->assignUserToUnit(1, 1, $clinicId);
$check('assigned user can access own facility', $org->userCanAccessFacility(1, 1, 1, false));
$otherFacilityBlocked = false;
try {
    $org->userCanAccessFacility(1, 1, 2, false);
} catch (RuntimeException $e) {
    $otherFacilityBlocked = $e->getMessage() === 'facility_tenant_mismatch';
}
$check('user cannot access another tenant facility', $otherFacilityBlocked);

$audit = new SensitiveAuditService($pdo);
$audit->append(1, 1, 'login', 'session', '1', 1, 'internal', ['synthetic' => true]);
$audit->recordSensitiveAccess(1, 1, 'foundation_probe', 'synthetic-1', 1);
$check('sensitive audit hash chain verifies', $audit->verifyChain(1));
$pdo->exec("UPDATE rateb_sensitive_audit_log SET action = 'tampered' WHERE company_id = 1 ORDER BY id ASC LIMIT 1");
$check('tampered audit chain fails verification', $audit->verifyChain(1) === false);

$files = new FoundationFileService($pdo, sys_get_temp_dir() . '/rateb-phase4-files');
$stored = $files->storeSynthetic(1, 'synthetic-note.txt', 'synthetic foundation fixture', 'text/plain', 'internal', 1, 1);
$check('synthetic file stored with hash', $stored['id'] > 0 && strlen($stored['sha256']) === 64);
$clinicalBlocked = false;
try {
    $files->storeSynthetic(1, 'clinical.txt', 'no-phi', 'text/plain', 'clinical', 1, 1);
} catch (RuntimeException $e) {
    $clinicalBlocked = $e->getMessage() === 'clinical_file_blocked_healthcare_mode_off';
}
$check('clinical file classification blocked while healthcare mode off', $clinicalBlocked);

$permCount = (int) $pdo->query("SELECT COUNT(*) FROM rateb_permissions WHERE slug LIKE 'his.%'")->fetchColumn();
$check('HIS permission catalog seeded', $permCount >= 6);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
