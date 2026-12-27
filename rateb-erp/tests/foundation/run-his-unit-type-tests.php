<?php
declare(strict_types=1);

/**
 * FAC-02 specialized unit types and OA-05 multi-branch isolation.
 * Throwaway rateb_test_* databases only. No production SQL. No sample tenant rows outside the fixture.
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
$erpDb = (string) (getenv('HIS_UNITTYPE_ERP_DB') ?: 'rateb_test_unittype_erp');
$hisDb = (string) (getenv('HIS_UNITTYPE_HIS_DB') ?: 'rateb_test_unittype_his');
$legacyHisDb = (string) (getenv('HIS_UNITTYPE_LEGACY_HIS_DB') ?: 'rateb_test_unittype_legacy_his');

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
foreach ([$erpDb, $hisDb, $legacyHisDb] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\OrganizationStructureService;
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
$throws = static function (callable $fn, string $message): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() === $message;
    }

    return false;
};

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
foreach ([$erpDb, $hisDb, $legacyHisDb] as $name) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpDb . ';charset=utf8mb4', $user, $password, $options);
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);
$legacyHis = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $legacyHisDb . ';charset=utf8mb4', $user, $password, $options);

$erp->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, slug VARCHAR(190) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_users (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (7,1,'Facility Admin A','u7@test.invalid',0,'active'),
 (8,1,'North Admin A','u8@test.invalid',0,'active'),
 (11,2,'Facility Admin B','u11@test.invalid',0,'active');
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Surgery','SUR','active'),(3,2,'General Practice','GP','active');
SQL);

$legacyDir = sys_get_temp_dir() . '/rateb_his_unittype_' . bin2hex(random_bytes(4));
mkdir($legacyDir, 0700, true);
foreach (['0001_his_foundation_schema.php', '0002_his_master_data.php', '0003_his_practitioners.php', '0004_his_practitioner_units.php'] as $file) {
    copy($root . '/migrations-his/' . $file, $legacyDir . '/' . $file);
}
(new HisMigrationRunner($legacyHis, $legacyHisDb, $erpDb, $legacyDir))->run();
$legacyHis->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-LEGACY')"
);
$legacyDept = (int) $legacyHis->query("SELECT id FROM his_org_units WHERE code = 'DEP-LEGACY'")->fetchColumn();
$legacyHis->exec(
    "INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, code, name, status)
     VALUES (1, 10, {$legacyDept}, 'clinic', 'CL-LEGACY', 'Legacy clinic', 'active'),
            (1, 10, {$legacyDept}, 'ward', 'WD-LEGACY', 'Legacy ward', 'active'),
            (1, 10, {$legacyDept}, 'unit', 'UN-LEGACY', 'Legacy unit', 'active')"
);
$legacyRejected = false;
try {
    $legacyHis->exec(
        "INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, code, name, status)
         VALUES (1, 10, {$legacyDept}, 'laboratory', 'LAB-OLD', 'Old lab', 'active')"
    );
} catch (Throwable) {
    $legacyRejected = true;
}
$check('legacy schema keeps clinic, ward, and unit and rejects laboratory before 0005', $legacyRejected
    && (int) $legacyHis->query("SELECT COUNT(*) FROM his_org_units WHERE unit_type IN ('clinic','ward','unit')")->fetchColumn() === 3);

(new HisMigrationRunner($legacyHis, $legacyHisDb, $erpDb, $root . '/migrations-his'))->run();
$legacyTypes = $legacyHis->query("SELECT unit_type, code, name FROM his_org_units WHERE code IN ('CL-LEGACY','WD-LEGACY','UN-LEGACY') ORDER BY code")->fetchAll() ?: [];
$check('0005 preserves existing clinic, ward, and unit rows', count($legacyTypes) === 3
    && $legacyTypes[0]['code'] === 'CL-LEGACY' && $legacyTypes[0]['unit_type'] === 'clinic'
    && $legacyTypes[1]['code'] === 'UN-LEGACY' && $legacyTypes[1]['unit_type'] === 'unit'
    && $legacyTypes[2]['code'] === 'WD-LEGACY' && $legacyTypes[2]['unit_type'] === 'ward');
$legacyHis->exec(
    "INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, code, name, status)
     VALUES (1, 10, {$legacyDept}, 'laboratory', 'LAB-NEW', 'Main laboratory', 'active')"
);
$check('0005 accepts a laboratory after the legacy rows remain', (string) $legacyHis->query("SELECT unit_type FROM his_org_units WHERE code = 'LAB-NEW'")->fetchColumn() === 'laboratory');
$enum = (string) $legacyHis->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'his_org_units' AND COLUMN_NAME = 'unit_type'")->fetchColumn();
$check('unit_type enum keeps the original values and adds the specialized types', str_contains($enum, "'department'") && str_contains($enum, "'clinic'") && str_contains($enum, "'unit'") && str_contains($enum, "'ward'") && str_contains($enum, "'laboratory'") && str_contains($enum, "'radiology'") && str_contains($enum, "'pharmacy'") && str_contains($enum, "'theatre'") && str_contains($enum, "'emergency'"));

(new HisMigrationRunner($his, $hisDb, $erpDb, $root . '/migrations-his'))->run();
$org = new OrganizationStructureService($erp, $his);
$deptMain = $org->createDepartment(1, 10, 1, 'IM', 7);
$deptNorth = $org->createDepartment(1, 11, 2, 'SUR', 8);
$deptB = $org->createDepartment(2, 20, 3, 'GP', 11);
$clinic = $org->createLocation(1, 10, $deptMain, 'clinic', 'CL-A', 'Main clinic', 'عيادة', 7);
$ward = $org->createLocation(1, 10, $deptMain, 'ward', 'WD-A', 'Main ward', null, 7);
$unit = $org->createLocation(1, 10, $deptMain, 'unit', 'UN-A', 'Main unit', null, 7);
$check('legacy clinic, ward, and unit still create under a department', $clinic > 0 && $ward > 0 && $unit > 0);

$created = [];
foreach (['laboratory' => 'LAB-A', 'radiology' => 'RAD-A', 'pharmacy' => 'PH-A', 'theatre' => 'OT-A', 'emergency' => 'ED-A'] as $type => $code) {
    $created[$type] = $org->createLocation(1, 10, $deptMain, $type, $code, ucfirst($type) . ' A', null, 7);
}
$check('each specialized type creates under the facility department', min($created) > 0 && count($created) === 5);
$check('unknown location type is rejected', $throws(static fn () => $org->createLocation(1, 10, $deptMain, 'icu', 'ICU-A', 'ICU', null, 7), 'invalid_unit_type'));
$check('department cannot be created as a location type', $throws(static fn () => $org->createLocation(1, 10, $deptMain, 'department', 'DEP-X', 'X', null, 7), 'invalid_unit_type'));
$check('specialized location parent must stay in the same facility', $throws(static fn () => $org->createLocation(1, 11, $deptMain, 'laboratory', 'LAB-N', 'North lab', null, 8), 'parent_unit_mismatch'));
$check('specialized location cannot use another company facility', $throws(static fn () => $org->createLocation(1, 20, $deptMain, 'pharmacy', 'PH-X', 'X', null, 7), 'facility_tenant_mismatch'));
$check('other company cannot read the main facility units', $throws(static fn () => $org->unitsForFacility(2, 10), 'facility_tenant_mismatch'));

$mainUnits = $org->unitsForFacility(1, 10);
$northUnits = $org->unitsForFacility(1, 11);
$check('main facility list includes specialized types and stays on that branch', count(array_filter($mainUnits, static fn (array $row): bool => ($row['unit_type'] ?? '') === 'laboratory')) === 1
    && array_values(array_unique(array_map(static fn (array $row): int => (int) $row['branch_id'], $mainUnits))) === [10]);
$check('north facility does not list main facility specialized units', array_filter($northUnits, static fn (array $row): bool => in_array((string) ($row['unit_type'] ?? ''), OrganizationStructureService::LOCATION_TYPES, true)) === []);
$filtered = $org->unitsForFacility(1, 10, 'pharmacy');
$check('type filter returns only the pharmacy in that facility', count($filtered) === 1 && ($filtered[0]['unit_type'] ?? '') === 'pharmacy' && (int) ($filtered[0]['branch_id'] ?? 0) === 10);

$org->assignUserToUnit(1, 7, $created['laboratory']);
$assigned = $org->assignmentsForFacility(1, 10);
$check('user assignment to a laboratory stays in the same company facility', $assigned !== [] && (int) $assigned[0]['org_unit_id'] === $created['laboratory'] && (int) $assigned[0]['branch_id'] === 10);
$check('assignment cannot move a laboratory user to another facility', $throws(static fn () => $org->reassignUserUnit(1, 7, $created['laboratory'], $deptNorth), 'assignment_facility_mismatch'));
$check('other company user cannot be assigned to a specialized unit', $throws(static fn () => $org->assignUserToUnit(1, 11, $created['emergency']), 'user_tenant_mismatch'));
$check('other company cannot change a specialized unit status', $throws(static fn () => $org->setUnitStatus(2, $created['radiology'], 'inactive'), 'org_unit_tenant_mismatch'));
$org->updateLocationNames(1, $created['theatre'], 'Main theatre', 'غرفة العمليات');
$renamed = $org->unit(1, $created['theatre']);
$check('specialized location names can be edited', is_array($renamed) && ($renamed['name'] ?? '') === 'Main theatre' && ($renamed['name_ar'] ?? '') === 'غرفة العمليات');

$check('permission catalog stays at 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
$check('catalog has no wildcard permission groups', array_filter(HisPermissionCatalog::slugs(), static fn (string $slug): bool => str_contains($slug, '*')) === []);
$check('foundation administration stays separate from clinical chart permissions', HisPermissionCatalog::isClinicalChartPermission('his.foundation.admin') === false);
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$source0001 = (string) file_get_contents($root . '/migrations-his/0001_his_foundation_schema.php');
$source0005 = (string) file_get_contents($root . '/migrations-his/0005_his_specialized_unit_types.php');
$check('0001 checksum source still declares the original four unit types', str_contains($source0001, "ENUM('department','clinic','unit','ward')"));
$check('0005 adds specialized types and inserts no sample organization rows', str_contains($source0005, "'laboratory'") && !preg_match('/INSERT\s+INTO\s+his_org_units/i', $source0005));

$view = (string) file_get_contents($root . '/views/his/facility.php');
$controller = (string) file_get_contents($root . '/app/controllers/Company/HisFacilityController.php');
$en = (string) file_get_contents($root . '/config/lang/en.php');
$ar = (string) file_get_contents($root . '/config/lang/ar.php');
$check('facility screen lists specialized types and a type filter', str_contains($view, 'locationTypes') && str_contains($view, 'unitTypeFilter') && str_contains($controller, 'OrganizationStructureService::LOCATION_TYPES'));
$check('English and Arabic labels exist for every specialized type', str_contains($en, 'his_facility_type_laboratory') && str_contains($en, 'his_facility_type_emergency') && str_contains($ar, 'his_facility_type_laboratory') && str_contains($ar, 'قسم الطوارئ'));

$help = (string) file_get_contents(dirname($root) . '/js/help-center/help-center-builtin-content.js');
$seed = (string) file_get_contents(dirname($root) . '/api/help-center/seed-tutorial-content.php');
$agent = (string) file_get_contents($root . '/config/agent.php');
$faq = (string) file_get_contents($root . '/config/help-center/faq.php');
$check('Help Center, assistant catalog, and Chat Board document specialized unit types', str_contains($help, 'laboratory, radiology, pharmacy, operating theatre, or emergency department') && str_contains($seed, 'laboratory, radiology, pharmacy, operating theatre, or emergency department') && str_contains($faq, 'faq-his-unit-types') && str_contains($agent, 'laboratories, radiology, pharmacies, operating theatres, and emergency departments'));
$check('OA-05 multi-branch wording is documented without opening charts', str_contains($agent, 'each branch is an independently scoped facility') && str_contains($en, 'Each ERP branch is an independently scoped facility') && HisAccess::clinicalOpen() === false);

array_map('unlink', glob($legacyDir . '/*') ?: []);
@rmdir($legacyDir);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb, $legacyHisDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
