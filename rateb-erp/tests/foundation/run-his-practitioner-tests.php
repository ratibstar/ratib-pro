<?php
declare(strict_types=1);

/**
 * HIS practitioner profiles across companies and facilities.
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
$erpDb = 'rateb_test_pract_erp';
$hisDb = 'rateb_test_pract_his';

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

use Rateb\App\Foundation\HisPractitionerService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\His\HisNavigationCatalog;
use Rateb\App\Services\Help\HelpAssistantService;
use Rateb\App\Services\Help\HelpContentBuilder;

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
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Nursing','NUR','active'),(3,2,'General Practice','GP','active');
CREATE TABLE rateb_users (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_employees (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, employee_code VARCHAR(40) NOT NULL, name VARCHAR(150) NOT NULL,
  user_id INT UNSIGNED NULL, status ENUM('active','inactive','terminated') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','active'),(2,'Synthetic Clinic B','active'),(3,'Synthetic New Clinic','active');
INSERT INTO rateb_branches VALUES
 (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(12,1,'A Closed','A-CLOSED','inactive'),
 (20,2,'B Main','B-MAIN','active'),
 (30,3,'C Main','C-MAIN','active'),(31,3,'C East','C-EAST','active');
INSERT INTO rateb_users VALUES
 (1,1,'Doctor A','doca@test.invalid',0,'active'),
 (2,1,'Nurse A','nursea@test.invalid',0,'active'),
 (3,1,'Inactive user','off@test.invalid',0,'inactive'),
 (4,NULL,'Platform','platform@test.invalid',1,'active'),
 (5,1,'Doctor A2','doca2@test.invalid',0,'active'),
 (8,2,'Doctor B','docb@test.invalid',0,'active'),
 (9,3,'Doctor C','docc@test.invalid',0,'active');
INSERT INTO rateb_employees VALUES
 (100,1,'E-100','Doctor A',1,'active'),
 (101,1,'E-101','No user',NULL,'active'),
 (102,1,'E-102','Inactive employee',2,'inactive'),
 (103,1,'E-103','Inactive user link',3,'active'),
 (104,1,'E-104','Doctor A2',5,'active'),
 (200,2,'E-200','Doctor B',8,'active'),
 (300,3,'E-300','Doctor C',9,'active');
SQL);

$his->exec("INSERT INTO his_org_units (id, company_id, branch_id, parent_id, unit_type, hr_department_id, code, name, status) VALUES
 (1,1,10,NULL,'department',1,'IM',NULL,'active'),
 (2,1,10,1,'clinic',NULL,'CL-A','Clinic A','active'),
 (3,1,11,NULL,'department',2,'NUR',NULL,'active'),
 (4,1,11,3,'ward',NULL,'W-N','North ward','active'),
 (5,2,20,NULL,'department',3,'GP',NULL,'active'),
 (6,2,20,5,'clinic',NULL,'CL-B','Clinic B','active'),
 (7,1,10,1,'unit',NULL,'OFF','Closed unit','inactive')");

$service = new HisPractitionerService($erp, $his);
$check('new company starts with no practitioners', $service->list(3, null) === []);
$check('eligible list excludes employees without users, inactive employees, and inactive users', array_column($service->eligibleEmployees(1), 'id') === [100, 104]);

$created = $service->create(1, 1, [
    'employee_id' => 100,
    'license_no' => 'lic-100',
    'specialty' => 'Internal medicine',
    'specialty_ar' => 'باطنة',
    'branch_ids' => [10, 11],
], null);
$check('practitioner is stored for the employee company and both facilities', $created['company_id'] === 1 && $created['employee_id'] === 100 && $created['user_id'] === 1 && $created['license_no'] === 'LIC-100' && $created['branch_ids'] === [10, 11]);
$check('employee name is read from HR and not stored as a copied HIS identity field', $created['employee_name'] === 'Doctor A' && !array_key_exists('national_id', $created));
$check('lookup returns the active practitioner for that user and company', ($service->findPractitioner(1, 1)['id'] ?? 0) === $created['id']);
$check('lookup does not return the practitioner for another company', $service->findPractitioner(1, 2) === null);

$denied = static function (callable $fn): string {
    try {
        $fn();
        return '';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
};
$check('employee without a user cannot be registered', $denied(static fn () => $service->create(1, 1, ['employee_id' => 101, 'license_no' => 'LIC-101', 'specialty' => 'GP', 'branch_ids' => [10]], null)) === 'employee_user_required');
$check('inactive employee cannot be registered', $denied(static fn () => $service->create(1, 1, ['employee_id' => 102, 'license_no' => 'LIC-102', 'specialty' => 'GP', 'branch_ids' => [10]], null)) === 'employee_inactive');
$check('employee linked to an inactive user cannot be registered', $denied(static fn () => $service->create(1, 1, ['employee_id' => 103, 'license_no' => 'LIC-103', 'specialty' => 'GP', 'branch_ids' => [10]], null)) === 'employee_user_required');
$check('employee of another company cannot be registered', $denied(static fn () => $service->create(1, 1, ['employee_id' => 200, 'license_no' => 'LIC-200', 'specialty' => 'GP', 'branch_ids' => [10]], null)) === 'employee_denied');
$check('facility of another company cannot be assigned', $denied(static fn () => $service->create(2, 8, ['employee_id' => 200, 'license_no' => 'LIC-200', 'specialty' => 'GP', 'branch_ids' => [10]], null)) === 'facility_denied');
$check('inactive facility cannot be assigned', $denied(static fn () => $service->create(2, 8, ['employee_id' => 200, 'license_no' => 'LIC-200', 'specialty' => 'GP', 'branch_ids' => [12]], null)) === 'facility_denied');
$check('duplicate employee profile is rejected', $denied(static fn () => $service->create(1, 1, ['employee_id' => 100, 'license_no' => 'LIC-999', 'specialty' => 'GP', 'branch_ids' => [10]], null)) === 'duplicate_employee');
$other = $service->create(2, 8, ['employee_id' => 200, 'license_no' => 'LIC-100', 'specialty' => 'Family medicine', 'branch_ids' => [20]], null);
$check('same license number is allowed in a different company', $other['company_id'] === 2 && $other['license_no'] === 'LIC-100');
$check('company B list does not include company A practitioners', array_column($service->list(2, null), 'employee_id') === [200]);
$check('facility-limited list shows only practitioners assigned to that facility', array_column($service->list(1, [11]), 'id') === [$created['id']] && $service->list(1, [12]) === []);
$check('facility-limited list hides facilities outside the user access', ($service->list(1, [11])[0]['branch_ids'] ?? null) === [11]);
$check('facility-limited user cannot assign an unallowed facility', $denied(static fn () => $service->update(1, 1, $created['id'], ['license_no' => 'LIC-100', 'specialty' => 'Internal medicine', 'branch_ids' => [10]], [11])) === 'facility_denied');
$kept = $service->update(1, 1, $created['id'], ['license_no' => 'LIC-100', 'specialty' => 'Internal medicine', 'specialty_ar' => 'باطنة', 'branch_ids' => [11]], [11]);
$check('facility-limited update keeps facilities outside the user access', $kept['branch_ids'] === [10, 11] && $kept['specialty'] === 'Internal medicine');
$check('facility-limited user cannot deactivate a practitioner assigned outside that access', $denied(static fn () => $service->setStatus(1, 1, $created['id'], 'inactive', [11])) === 'practitioner_denied');
$check('another company cannot update this practitioner', $denied(static fn () => $service->update(2, 8, $created['id'], ['license_no' => 'LIC-100', 'specialty' => 'Internal medicine', 'branch_ids' => [20]], null)) === 'practitioner_denied');
$check('duplicate license in the same company is rejected', $denied(static fn () => $service->create(1, 1, ['employee_id' => 104, 'license_no' => 'LIC-100', 'specialty' => 'GP', 'branch_ids' => [10]], null)) === 'duplicate_license');

$updated = $service->update(1, 1, $created['id'], ['license_no' => 'LIC-101', 'specialty' => 'Cardiology', 'specialty_ar' => 'قلب', 'branch_ids' => [11]], null);
$check('update changes license, specialty, and facilities without changing the employee', $updated['license_no'] === 'LIC-101' && $updated['specialty'] === 'Cardiology' && $updated['branch_ids'] === [11] && $updated['employee_id'] === 100);
$inactive = $service->setStatus(1, 1, $created['id'], 'inactive', null);
$check('deactivate keeps the profile and removes it from active lookup', $inactive['status'] === 'inactive' && $service->findPractitioner(1, 1) === null && count($service->list(1, null)) === 1);
$check('other company practitioner remains active', ($service->findPractitioner(8, 2)['status'] ?? '') === 'active');

$new = $service->create(3, 9, ['employee_id' => 300, 'license_no' => 'LIC-300', 'specialty' => 'Pediatrics', 'branch_ids' => [31]], null);
$check('newly created company can register a practitioner on its second facility', $new['company_id'] === 3 && $new['branch_ids'] === [31]);
$check('existing company records are preserved', count($service->list(1, null)) === 1 && count($service->list(2, null)) === 1 && ($service->list(1, null)[0]['license_no'] ?? '') === 'LIC-101');
$check('no practitioner was fabricated for a company that was not registered', (int) $his->query('SELECT COUNT(*) FROM his_practitioners')->fetchColumn() === 3);

$searched = $service->create(1, 1, [
    'employee_id' => 104,
    'license_no' => 'LIC-104',
    'specialty' => 'Nursing',
    'branch_ids' => [10],
    'org_unit_ids' => [2],
], null);
$check('create stores a unit that belongs to an assigned facility of the same company', $searched['org_unit_ids'] === [2] && $searched['branch_ids'] === [10]);
$check('search by license returns only the matching practitioner', array_column($service->list(1, null, ['q' => 'LIC-104']), 'id') === [$searched['id']]);
$check('search by employee name returns the matching practitioner', array_column($service->list(1, null, ['q' => 'Doctor A2']), 'employee_id') === [104]);
$check('status filter returns inactive profiles only', array_column($service->list(1, null, ['status' => 'inactive']), 'id') === [$created['id']]);
$check('facility filter returns practitioners assigned to that facility', array_column($service->list(1, null, ['branch_id' => 10]), 'id') === [$searched['id']]);
$check('unit filter returns practitioners assigned to that unit', array_column($service->list(1, null, ['org_unit_id' => 2]), 'id') === [$searched['id']]);
$check('specialty filter matches the stored specialty', array_column($service->list(1, null, ['specialty' => 'nurs']), 'id') === [$searched['id']]);
$check('unit of another company cannot be assigned', $denied(static fn () => $service->assignUnit(1, $searched['id'], 6, null)) === 'unit_denied');
$check('unit of a facility that is not assigned is rejected', $denied(static fn () => $service->assignUnit(1, $searched['id'], 4, null)) === 'unit_facility_mismatch');
$check('inactive unit cannot be assigned', $denied(static fn () => $service->assignUnit(1, $searched['id'], 7, null)) === 'unit_denied');
$withNorth = $service->assignFacility(1, $searched['id'], 11, null);
$check('facility assignment adds a second facility of the same company', $withNorth['branch_ids'] === [10, 11]);
$withWard = $service->assignUnit(1, $searched['id'], 4, null);
$check('unit assignment is stored after the facility is assigned', $withWard['org_unit_ids'] === [2, 4]);
$check('another company cannot assign a unit on this practitioner', $denied(static fn () => $service->assignUnit(2, $searched['id'], 6, null)) === 'practitioner_denied');
$check('facility-limited user cannot assign a unit outside that facility', $denied(static fn () => $service->assignUnit(1, $searched['id'], 4, [10])) === 'unit_denied');
$revokedUnit = $service->revokeUnit(1, $searched['id'], 4, null);
$check('unit assignment can be removed', $revokedUnit['org_unit_ids'] === [2]);
$revokedFacility = $service->revokeFacility(1, $searched['id'], 11, null);
$check('removing a facility keeps the remaining facility assignment', $revokedFacility['branch_ids'] === [10] && $revokedFacility['org_unit_ids'] === [2]);
$check('the last facility assignment cannot be removed', $denied(static fn () => $service->revokeFacility(1, $searched['id'], 10, null)) === 'facility_required');
$trimmed = $service->update(1, 1, $searched['id'], ['license_no' => 'LIC-104', 'specialty' => 'Nursing', 'branch_ids' => [11]], null);
$check('changing facilities drops units that belonged to the removed facility', $trimmed['branch_ids'] === [11] && $trimmed['org_unit_ids'] === []);

$check('practitioners module is phase 5 and non-clinical', (HisModuleCatalog::module('practitioners')['phase'] ?? 0) === 5 && (HisModuleCatalog::module('practitioners')['clinical'] ?? true) === false);
$check('practitioners require foundation admin, not a chart permission', HisModuleCatalog::permissionFor('practitioners') === 'his.foundation.admin');
$navHref = null;
foreach (HisNavigationCatalog::groups() as $group) {
    foreach ($group['items'] as $item) {
        if (($item['id'] ?? '') === 'practitioners') {
            $navHref = HisNavigationCatalog::hrefFor($item, false);
        }
    }
}
$check('practitioners navigation opens the implemented screen', $navHref === 'his/practitioners');
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$article = null;
foreach (HelpContentBuilder::articles() as $row) {
    if (($row['slug'] ?? '') === 'his-practitioners') {
        $article = $row;
    }
}
$check('help center article describes the implemented practitioner screen', is_array($article) && str_contains((string) ($article['sections']['what']['en'] ?? ''), 'Practitioners screen'));
$check('help center steps match the implemented form fields', is_array($article) && str_contains(implode(' ', $article['sections']['steps']['en'] ?? []), 'license number') && str_contains(implode(' ', $article['sections']['steps']['en'] ?? []), 'Search the list'));
$check('help center does not describe visiting-clinician registration as available', is_array($article) && str_contains(implode(' ', $article['sections']['mistakes']['en'] ?? []), 'visiting clinician'));

$_SESSION = [];
$assistant = new HelpAssistantService();
$answer = $assistant->ask('How do I register a practitioner?', ['locale' => 'en', 'route' => 'admin/his/practitioners']);
$check('intelligent assistant answers practitioner setup from the help center', ($answer['has_answer'] ?? false) === true && (string) (($answer['article']['slug'] ?? '')) === 'his-practitioners' && (str_contains((string) ($answer['answer'] ?? ''), 'Practitioners') || str_contains((string) ($answer['answer'] ?? ''), 'الممارسين')));
$boot = $assistant->bootstrap(['locale' => 'ar', 'route' => 'admin/his/practitioners']);
$check('intelligent assistant instructions mention practitioner setup and closed charts', str_contains((string) ($boot['welcome'] ?? ''), 'الممارسين') && str_contains((string) ($boot['welcome'] ?? ''), 'ملفات المرضى'));

$repo = dirname($root);
$chat = (string) file_get_contents($repo . '/js/help-center/help-center-builtin-content.js');
$widget = (string) file_get_contents($repo . '/js/chat-widget.js');
$seed = (string) file_get_contents($repo . '/api/help-center/seed-tutorial-content.php');
$agent = (string) file_get_contents($root . '/config/agent.php');
$check('chat board builtin guide describes practitioner registration', str_contains($chat, 'builtin-healthcare-practitioners-0') && str_contains($chat, 'healthcare-practitioners') && str_contains($chat, 'Practitioners') && str_contains($chat, 'الممارسين') && str_contains($chat, 'Search by name'));
$check('chat board quick topic opens the practitioner guide', str_contains($widget, "id: 'practitioners'") && str_contains($widget, "categorySlugs: ['healthcare-practitioners']"));
$check('help center seed includes the practitioner guide', str_contains($seed, 'Healthcare practitioners'));
$check('RATEB AI instructions describe practitioner setup without opening charts', str_contains($agent, 'healthcare practitioner setup') && str_contains($agent, 'filtered by status, facility, or unit') && str_contains($agent, 'Do not open or describe patient charts'));
$check('practitioner migration stores no national id or salary', !str_contains((string) file_get_contents($root . '/migrations-his/0003_his_practitioners.php'), 'national_id') && !str_contains((string) file_get_contents($root . '/migrations-his/0003_his_practitioners.php'), 'salary'));

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
    $admin->exec('DROP DATABASE IF EXISTS `' . $hisDb . '`');
}
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
