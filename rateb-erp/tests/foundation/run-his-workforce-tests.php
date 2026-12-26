<?php
declare(strict_types=1);

/**
 * Clinical workforce overview across companies and facilities.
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
$erpDb = 'rateb_test_workforce_erp';
$hisDb = 'rateb_test_workforce_his';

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
use Rateb\App\Foundation\HisWorkforceOverviewService;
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
CREATE TABLE rateb_users (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, name VARCHAR(190) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, is_super_admin TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_employees (
  id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, employee_code VARCHAR(40) NOT NULL, name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NULL, phone VARCHAR(40) NULL, national_id VARCHAR(40) NULL, department_id INT UNSIGNED NULL,
  branch_id INT UNSIGNED NULL, job_title VARCHAR(150) NULL, salary_base DECIMAL(12,2) NULL, user_id INT UNSIGNED NULL,
  status ENUM('active','inactive','terminated') NOT NULL DEFAULT 'active', notes TEXT NULL
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','active'),(2,'Synthetic Clinic B','active'),(3,'Synthetic New Clinic','active');
INSERT INTO rateb_branches VALUES
 (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),
 (20,2,'B Main','B-MAIN','active'),
 (30,3,'C Main','C-MAIN','active');
INSERT INTO rateb_hr_departments VALUES (1,1,'Medicine','MED','active'),(2,2,'Clinic','CLN','active');
INSERT INTO rateb_users VALUES
 (1,1,'Doctor A','doca@test.invalid',0,'active'),
 (2,1,'Nurse A','nursea@test.invalid',0,'active'),
 (8,2,'Doctor B','docb@test.invalid',0,'active');
INSERT INTO rateb_employees VALUES
 (100,1,'E-100','Doctor A','secret-a@test.invalid','0500000001','NID-SECRET-A',1,10,'Physician',91000.50,1,'active','private note A'),
 (101,1,'E-101','Nurse A','secret-n@test.invalid','0500000002','NID-SECRET-N',1,11,'Nurse',42000.00,2,'active','private note N'),
 (102,1,'E-102','No user','secret-u@test.invalid','0500000003','NID-SECRET-U',1,10,'Clerk',30000.00,NULL,'active','private note U'),
 (200,2,'E-200','Doctor B','secret-b@test.invalid','0500000004','NID-SECRET-B',2,20,'Physician',88000.00,8,'active','private note B');
SQL);

$practitioners = new HisPractitionerService($erp, $his);
$practitioners->create(1, 1, [
    'employee_id' => 100,
    'license_no' => 'LIC-100',
    'specialty' => 'Internal medicine',
    'specialty_ar' => 'باطنة',
    'branch_ids' => [10, 11],
], null);
$practitioners->create(2, 8, [
    'employee_id' => 200,
    'license_no' => 'LIC-200',
    'specialty' => 'Family medicine',
    'branch_ids' => [20],
], null);
$before = (int) $his->query('SELECT COUNT(*) FROM his_practitioners')->fetchColumn();
$employeeBefore = (int) $erp->query('SELECT COUNT(*) FROM rateb_employees')->fetchColumn();

$overview = new HisWorkforceOverviewService($erp, $his);
$companyA = $overview->overview(1, null);
$companyB = $overview->overview(2, null);
$companyC = $overview->overview(3, null);
$north = $overview->overview(1, [11]);

$encoded = json_encode([$companyA, $north], JSON_UNESCAPED_UNICODE) ?: '';
$check('company A overview lists its employees and not company B', array_column($companyA['employees'], 'id') === [100, 102, 101] || (in_array(100, array_column($companyA['employees'], 'id'), true) && !in_array(200, array_column($companyA['employees'], 'id'), true)));
$check('company B overview stays inside company B', array_column($companyB['employees'], 'id') === [200] && array_column($companyB['practitioners'], 'employee_id') === [200]);
$check('newly created company with no employees starts empty', $companyC['employees'] === [] && $companyC['practitioners'] === [] && $companyC['assignments'] === [] && $companyC['counts'] === ['employees' => 0, 'practitioners' => 0, 'assignments' => 0]);
$check('registered practitioner is distinguished from an employee without a profile', ($companyA['employees'][0]['kind'] ?? '') === 'practitioner' || in_array('practitioner', array_column($companyA['employees'], 'kind'), true));
$kinds = [];
foreach ($companyA['employees'] as $row) {
    $kinds[(int) $row['id']] = (string) $row['kind'];
}
$check('employee without a practitioner profile stays an employee', ($kinds[101] ?? '') === 'employee' && ($kinds[100] ?? '') === 'practitioner');
$check('employee without a user account is listed and is not turned into a practitioner', ($kinds[102] ?? '') === 'employee' && !in_array(102, array_column($companyA['practitioners'], 'employee_id'), true));
$check('facility assignments are listed separately from employee rows', count($companyA['assignments']) === 2 && array_column($companyA['assignments'], 'branch_id') === [10, 11]);
$check('department and job title come from HR', ($companyA['employees'][0]['department_name'] ?? '') === 'Medicine' || in_array('Medicine', array_column($companyA['employees'], 'department_name'), true));
$check('overview omits national id, salary, email, phone, and notes', !str_contains($encoded, 'NID-SECRET') && !str_contains($encoded, '91000') && !str_contains($encoded, 'secret-a@') && !str_contains($encoded, '0500000001') && !str_contains($encoded, 'private note'));
$check('facility-limited overview hides the other facility employee and assignment', !in_array(102, array_column($north['employees'], 'id'), true) && in_array(101, array_column($north['employees'], 'id'), true) && array_column($north['assignments'], 'branch_id') === [11]);
$northDoctor = null;
foreach ($north['employees'] as $row) {
    if ((int) $row['id'] === 100) {
        $northDoctor = $row;
    }
}
$check('facility-limited overview keeps a practitioner assigned to that facility and hides the other facility name', is_array($northDoctor) && ($northDoctor['facility_ids'] ?? null) === [11] && ($northDoctor['branch_name'] ?? 'x') === '');
$check('overview does not create practitioners or employees', (int) $his->query('SELECT COUNT(*) FROM his_practitioners')->fetchColumn() === $before && (int) $erp->query('SELECT COUNT(*) FROM rateb_employees')->fetchColumn() === $employeeBefore);
$check('company B practitioner remains after company A overview', ($practitioners->findPractitioner(8, 2)['license_no'] ?? '') === 'LIC-200');

$check('workforce module is phase 5 and non-clinical', (HisModuleCatalog::module('workforce')['phase'] ?? 0) === 5 && (HisModuleCatalog::module('workforce')['clinical'] ?? true) === false);
$check('workforce requires foundation admin, not a chart permission', HisModuleCatalog::permissionFor('workforce') === 'his.foundation.admin');
$nav = null;
foreach (HisNavigationCatalog::groups() as $group) {
    foreach ($group['items'] as $item) {
        if (($item['id'] ?? '') === 'workforce') {
            $nav = $item;
        }
    }
}
$check('workforce navigation opens the implemented overview', is_array($nav) && ($nav['status'] ?? '') === HisNavigationCatalog::EXISTING && HisNavigationCatalog::hrefFor($nav, false) === 'his/workforce');
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$article = null;
foreach (HelpContentBuilder::articles() as $row) {
    if (($row['slug'] ?? '') === 'his-workforce') {
        $article = $row;
    }
}
$check('help center article describes the implemented workforce overview', is_array($article) && str_contains((string) ($article['sections']['what']['en'] ?? ''), 'Clinical workforce screen'));
$check('help center steps match the implemented overview', is_array($article) && str_contains(implode(' ', $article['sections']['steps']['en'] ?? []), 'Clinical workforce'));
$check('help center keeps visiting clinicians unavailable', is_array($article) && str_contains(implode(' ', $article['sections']['tips']['en'] ?? []), 'visiting clinician'));

$_SESSION = [];
$assistant = new HelpAssistantService();
$answer = $assistant->ask('How do I review the clinical workforce overview?', ['locale' => 'en', 'route' => 'admin/his/workforce']);
$check('intelligent assistant answers workforce overview from the help center', ($answer['has_answer'] ?? false) === true && (string) (($answer['article']['slug'] ?? '')) === 'his-workforce');
$boot = $assistant->bootstrap(['locale' => 'ar', 'route' => 'admin/his/workforce']);
$check('intelligent assistant instructions mention the workforce overview and closed charts', str_contains((string) ($boot['welcome'] ?? ''), 'الكادر الطبي') && str_contains((string) ($boot['welcome'] ?? ''), 'ملفات المرضى'));

$repo = dirname($root);
$chat = (string) file_get_contents($repo . '/js/help-center/help-center-builtin-content.js');
$widget = (string) file_get_contents($repo . '/js/chat-widget.js');
$seed = (string) file_get_contents($repo . '/api/help-center/seed-tutorial-content.php');
$agent = (string) file_get_contents($root . '/config/agent.php');
$check('chat board builtin guide describes the workforce overview', str_contains($chat, 'builtin-healthcare-practitioners-1') && str_contains($chat, 'Clinical workforce overview') && str_contains($chat, 'الكادر الطبي'));
$check('chat board workforce topic uses the existing healthcare category slug', str_contains($widget, "id: 'workforce'") && str_contains($widget, "categorySlugs: ['healthcare-practitioners']"));
$check('help center seed includes the workforce overview guide', str_contains($seed, 'healthcare-workforce-overview') && str_contains($seed, 'Clinical workforce overview in RATEB ERP'));
$check('RATEB AI instructions describe the workforce overview without opening charts', str_contains($agent, 'clinical workforce overview') && str_contains($agent, 'Do not open or describe patient charts'));
$check('workforce service source selects no national id or salary', !str_contains((string) file_get_contents($root . '/app/Foundation/HisWorkforceOverviewService.php'), 'national_id') && !str_contains((string) file_get_contents($root . '/app/Foundation/HisWorkforceOverviewService.php'), 'salary'));

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
    $admin->exec('DROP DATABASE IF EXISTS `' . $hisDb . '`');
}
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
