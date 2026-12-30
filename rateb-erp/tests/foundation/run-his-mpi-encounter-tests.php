<?php
declare(strict_types=1);

/**
 * HIS master patient index and encounter lifecycle.
 * Throwaway rateb_test_* databases only. No charts, charges, or ERP invoices.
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
$erpDb = (string) (getenv('HIS_MPI_ERP_DB') ?: 'rateb_test_mpi_erp');
$hisDb = (string) (getenv('HIS_MPI_HIS_DB') ?: 'rateb_test_mpi_his');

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

use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuditedMutation;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisEncounterService;
use Rateb\App\Foundation\HisPatientService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\His\HisNavigationCatalog;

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
$throws = static function (callable $work, string $code): bool {
    try {
        $work();
    } catch (Throwable $e) {
        return $e->getMessage() === $code;
    }

    return false;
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
CREATE TABLE rateb_invoices (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, invoice_no VARCHAR(50) NOT NULL) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Physician A','phys@test.invalid',0,'active'),
 (2,1,'Reception A','recv@test.invalid',0,'active'),
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (8,1,'Accountant A','acct@test.invalid',0,'active'),
 (9,1,'Restricted A','rest@test.invalid',0,'active'),
 (11,2,'Reception B','recvb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,10);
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
$assign(2, $roleId(1, 'receptionist'));
$assign(7, $roleId(1, 'system_administrator'));
$assign(8, $roleId(1, 'accountant'));
$assign(9, $roleId(1, 'nurse'));
$assign(11, $roleId(2, 'receptionist'));

$migration = (string) file_get_contents($root . '/migrations-his/0007_his_mpi_encounters.php');
$check('MPI and encounters stay in the HIS database', str_contains($migration, 'his_patients') && str_contains($migration, 'his_encounters') && str_contains($migration, 'last_issued') && !str_contains($migration, 'last_value') && !str_contains($migration, 'rateb_') && !str_contains($migration, 'rateb_invoices'));
$check('HIS migration created the patient and encounter tables', $his->query("SHOW TABLES LIKE 'his_patients'")->fetchColumn() === 'his_patients' && $his->query("SHOW TABLES LIKE 'his_encounters'")->fetchColumn() === 'his_encounters');
$check('ERP test database has no HIS patient tables', $erp->query("SHOW TABLES LIKE 'his_patients'")->fetchColumn() === false);
$check('catalog stays at 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
$check('patients require patient read', HisModuleCatalog::permissionFor('patients') === 'his.patient.read');
$check('encounters require encounter manage', HisModuleCatalog::permissionFor('encounters') === 'his.encounter.manage');
$check('navigation links patients and encounters', in_array('his/patients', HisNavigationCatalog::linkedHrefs(), true) && in_array('his/encounters', HisNavigationCatalog::linkedHrefs(), true));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);
$check('orders module stays a closed clinical shell permission', HisModuleCatalog::permissionFor('orders') === 'his.order.write');

$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn () => $his)
);
$check('receptionist can write patients and cannot manage encounters', $authz->can(2, 1, 'his.patient.write') && !$authz->can(2, 1, 'his.encounter.manage'));
$check('physician can read patients and manage encounters and cannot write patients', $authz->can(1, 1, 'his.patient.read') && $authz->can(1, 1, 'his.encounter.manage') && !$authz->can(1, 1, 'his.patient.write'));
$check('foundation administrator cannot read patients', !$authz->can(7, 1, 'his.patient.read'));
$check('accountant cannot read patients', !$authz->can(8, 1, 'his.patient.read'));
$check('other company receptionist cannot read this company', !$authz->can(11, 1, 'his.patient.read'));
$check('restricted nurse can access only the assigned facility', $authz->canAccessFacility(9, 1, 10) && !$authz->canAccessFacility(9, 1, 11));

HisAccess::configure($authz, static fn (): array => ['user_id' => 2, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('receptionist can open patients and cannot open encounters', HisAccess::canOpenModule('patients') && !HisAccess::canOpenModule('encounters'));
HisAccess::configure($authz, static fn (): array => ['user_id' => 1, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('physician can open patients and encounters', HisAccess::canOpenModule('patients') && HisAccess::canOpenModule('encounters'));
HisAccess::configure($authz, static fn (): array => ['user_id' => 7, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('foundation administrator cannot open patients or encounters', !HisAccess::canOpenModule('patients') && !HisAccess::canOpenModule('encounters'));
HisAccess::configure(null, null, null);

$patients = new HisPatientService($erp, $his);
$encounters = new HisEncounterService($erp, $his);
$identity = [
    'name_en' => 'Amina Saleh',
    'name_ar' => 'أمينة صالح',
    'sex' => 'female',
    'date_of_birth' => '1990-04-12',
    'nationality' => 'SA',
    'national_id' => '1000000001',
    'iqama' => '',
    'passport' => '',
    'mobile' => '0500000001',
    'address' => 'Riyadh',
    'preferred_language' => 'ar',
];
$created = $patients->create(1, 2, $identity);
$check('create issues a company MRN and stores identity', ($created['mrn'] ?? '') === 'MRN-000001' && ($created['national_id'] ?? '') === '1000000001' && (int) ($created['company_id'] ?? 0) === 1);
$check('duplicate National ID is rejected', $throws(static fn () => $patients->create(1, 2, $identity), 'duplicate_patient'));
$check('duplicate name date of birth and mobile is rejected', $throws(static fn () => $patients->create(1, 2, array_merge($identity, ['national_id' => ''])), 'duplicate_patient'));
$other = $patients->create(2, 11, array_merge($identity, ['name_en' => 'Amina Saleh', 'national_id' => '1000000001', 'mobile' => '0500000001']));
$check('the same identity may exist in another company', ($other['mrn'] ?? '') === 'MRN-000001' && (int) ($other['company_id'] ?? 0) === 2);
$check('other company cannot read this patient', $patients->find(2, (int) $created['id']) === null);
$updated = $patients->update(1, 2, (int) $created['id'], array_merge($identity, ['address' => 'Jeddah']));
$check('update keeps the MRN', ($updated['mrn'] ?? '') === 'MRN-000001' && ($updated['address'] ?? '') === 'Jeddah');
$found = $patients->search(1, ['q' => 'MRN-000001']);
$check('search finds the patient inside the company', count($found) === 1 && (int) $found[0]['id'] === (int) $created['id']);
$check('search in the other company does not return this patient id', $patients->search(2, ['q' => 'MRN-000001'])[0]['id'] !== $created['id']);

$visit = $encounters->create(1, 1, [
    'patient_id' => (int) $created['id'],
    'branch_id' => 10,
    'encounter_type' => 'outpatient',
], null);
$check('encounter starts planned and belongs to the patient and facility', ($visit['status'] ?? '') === 'planned' && (int) ($visit['patient_id'] ?? 0) === (int) $created['id'] && (int) ($visit['branch_id'] ?? 0) === 10);
$ref = $encounters->chargeReference(1, (int) $visit['id']);
$check('charge reference returns the encounter without creating a charge', is_array($ref) && (int) $ref['id'] === (int) $visit['id'] && (int) $ref['patient_id'] === (int) $created['id'] && (int) $erp->query('SELECT COUNT(*) FROM rateb_invoices')->fetchColumn() === 0);
$check('other company cannot read the encounter reference', $encounters->chargeReference(2, (int) $visit['id']) === null);
$check('facility-limited list hides another facility encounter', $encounters->list(1, [11]) === []);
$arrived = $encounters->transition(1, 1, (int) $visit['id'], 'arrived', [10]);
$check('planned encounter can arrive', ($arrived['status'] ?? '') === 'arrived');
$check('arrived encounter cannot jump to finished', $throws(static fn () => $encounters->transition(1, 1, (int) $visit['id'], 'finished', [10]), 'invalid_transition'));
$progress = $encounters->transition(1, 1, (int) $visit['id'], 'in_progress', [10]);
$finished = $encounters->transition(1, 1, (int) $visit['id'], 'finished', [10]);
$check('encounter lifecycle reaches finished', ($progress['status'] ?? '') === 'in_progress' && ($finished['status'] ?? '') === 'finished' && ($finished['closed_at'] ?? '') !== '');
$check('finished encounter cannot be cancelled', $throws(static fn () => $encounters->transition(1, 1, (int) $visit['id'], 'cancelled', [10]), 'invalid_transition'));
$check('encounter cannot be opened at another company facility', $throws(static fn () => $encounters->create(1, 1, ['patient_id' => (int) $created['id'], 'branch_id' => 20, 'encounter_type' => 'outpatient'], null), 'facility_denied'));
$check('facility-limited create cannot use another facility', $throws(static fn () => $encounters->create(1, 9, ['patient_id' => (int) $created['id'], 'branch_id' => 11, 'encounter_type' => 'outpatient'], [10]), 'facility_denied'));
$patients->setStatus(1, 2, (int) $created['id'], 'inactive');
$check('inactive patient cannot open a new encounter', $throws(static fn () => $encounters->create(1, 1, ['patient_id' => (int) $created['id'], 'branch_id' => 10, 'encounter_type' => 'emergency'], null), 'patient_inactive'));
$second = $patients->create(1, 2, array_merge($identity, ['name_en' => 'Omar Nasser', 'national_id' => '1000000002', 'mobile' => '0500000002', 'date_of_birth' => '1988-01-01']));
$check('deactivated MRN is not reused', ($second['mrn'] ?? '') === 'MRN-000002');

$audit = new SensitiveAuditService($his);
$before = (int) $his->query('SELECT COUNT(*) FROM his_patients WHERE company_id = 1')->fetchColumn();
$rolled = false;
try {
    HisAuditedMutation::run(
        $his,
        static function () use ($patients, $identity): array {
            return $patients->create(1, 2, array_merge($identity, ['name_en' => 'Rollback Case', 'national_id' => '1000000003', 'mobile' => '0500000003', 'date_of_birth' => '1991-02-02']));
        },
        static function () use ($audit): void {
            throw new HisAuditFailure('audit failed');
        }
    );
} catch (HisAuditFailure) {
    $rolled = true;
}
$check('failed audit rolls the patient create back', $rolled && (int) $his->query('SELECT COUNT(*) FROM his_patients WHERE company_id = 1')->fetchColumn() === $before);

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
