<?php
declare(strict_types=1);

/**
 * Service, export, and HTTP checks for the HIS cost center report.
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
$erpDb = (string) (getenv('HIS_CCR_ERP_DB') ?: 'rateb_test_ccr_erp');
$hisDb = (string) (getenv('HIS_CCR_HIS_DB') ?: 'rateb_test_ccr_his');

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

use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisAccess;
use Rateb\App\Foundation\HisCostCenterReportService;
use Rateb\App\Foundation\HisCostCenterReportExport;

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
CREATE TABLE rateb_hr_departments (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_cost_centers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NULL,
    code VARCHAR(20) NOT NULL,
    name VARCHAR(200) NOT NULL,
    name_ar VARCHAR(200) NULL,
    parent_id INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    deleted_at DATETIME NULL
) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Accountant A','acct@test.invalid',0,'active'),
 (8,1,'Viewer A','view@test.invalid',0,'active'),
 (9,1,'North A','north@test.invalid',0,'active'),
 (10,1,'No Access A','none@test.invalid',0,'active'),
 (11,2,'Accountant B','acctb@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,11);
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Diagnostics','DX','active'),(3,2,'General Practice','GP','active');
INSERT INTO rateb_cost_centers (id, company_id, branch_id, code, name, name_ar, is_active) VALUES
 (100,1,10,'CC-MED','Medicine','الطب الباطني',1),
 (101,1,11,'CC-LAB','Laboratory','المختبر',1),
 (102,1,NULL,'CC-HQ','Head office','الإدارة',1),
 (103,1,10,'CC-SHARED','Shared','مشترك',1),
 (104,1,10,'CC-IDLE','Idle','خامل',1),
 (200,2,20,'CC-B','Clinic B','عيادة ب',1);
CREATE TABLE rateb_chart_of_accounts (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NULL, code VARCHAR(20) NOT NULL, name VARCHAR(200) NOT NULL, name_ar VARCHAR(200) NULL, account_type ENUM('asset','liability','equity','revenue','expense') NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB;
CREATE TABLE rateb_fiscal_periods (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, status ENUM('open','closed') NOT NULL DEFAULT 'open') ENGINE=InnoDB;
CREATE TABLE rateb_journal_entries (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL, entry_no VARCHAR(50) NOT NULL, entry_date DATE NOT NULL, description VARCHAR(500) NOT NULL, description_ar VARCHAR(500) NULL, source_type ENUM('manual','year_end_close') NOT NULL DEFAULT 'manual', status ENUM('draft','posted','void','rejected') NOT NULL DEFAULT 'draft', deleted_at DATETIME NULL) ENGINE=InnoDB;
CREATE TABLE rateb_journal_lines (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, journal_entry_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NULL, account_id INT UNSIGNED NOT NULL, cost_center_id INT UNSIGNED NULL, debit DECIMAL(14,2) NOT NULL DEFAULT 0, credit DECIMAL(14,2) NOT NULL DEFAULT 0, memo VARCHAR(255) NULL) ENGINE=InnoDB;
INSERT INTO rateb_chart_of_accounts (id, company_id, code, name, name_ar, account_type) VALUES
 (1,1,'4000','Services revenue','إيراد الخدمات','revenue'),
 (2,1,'5000','Supplies','المستلزمات','expense'),
 (3,1,'1000','Cash','النقد','asset'),
 (4,NULL,'5100','Shared expense','مصروف مشترك','expense'),
 (5,2,'4000','B revenue','إيراد ب','revenue');
INSERT INTO rateb_fiscal_periods (id, company_id, name, start_date, end_date) VALUES
 (1,1,'Jan 2026','2026-01-01','2026-01-31'),(2,1,'Feb 2026','2026-02-01','2026-02-28'),(3,2,'B Feb','2026-02-01','2026-02-28');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/300_his_cost_center_mapping.sql'));
$erp->exec("INSERT INTO rateb_permissions (id, name, slug, module) VALUES (1,'View','accounting.view','accounting'),(2,'Export','reports.export','reports')");
$erp->exec("INSERT INTO rateb_roles (id, company_id, name, slug) VALUES (1,1,'acct-a','acct-a'),(2,1,'view-a','view-a'),(3,2,'acct-b','acct-b')");
$erp->exec('INSERT INTO rateb_user_roles VALUES (7,1),(8,2),(9,2),(11,3)');
$erp->exec('INSERT INTO rateb_role_permissions VALUES (1,1),(1,2),(2,1),(3,1),(3,2)');

$unit = static function (int $company, int $branch, string $type, string $code, ?int $parent = null, ?int $hr = null, ?string $name = null, ?string $ar = null) use ($his): int {
    $his->prepare('INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, hr_department_id, code, name, name_ar) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$company, $branch, $parent, $type, $hr, $code, $name, $ar]);

    return (int) $his->lastInsertId();
};
$depMed = $unit(1, 10, 'department', 'D-MED', null, 1);
$clinic = $unit(1, 10, 'clinic', 'CL-1', $depMed, null, 'Clinic One', 'العيادة الأولى');
$depDx = $unit(1, 11, 'department', 'D-DX', null, 2);
$lab = $unit(1, 11, 'laboratory', 'LAB-1', $depDx, null, 'Lab One', 'المختبر الأول');
$depDxMain = $unit(1, 10, 'department', 'D-DXM', null, 2);
$rad = $unit(1, 10, 'radiology', 'RAD-1', $depDxMain, null, 'Radiology', 'الأشعة');
$ward = $unit(1, 10, 'ward', 'W-1', $depMed, null, 'Ward', 'الجناح');
$idle = $unit(1, 10, 'pharmacy', 'PH-1', $depMed, null, 'Pharmacy', 'الصيدلية');
$depB = $unit(2, 20, 'department', 'D-B', null, 3);
$map = $erp->prepare('INSERT INTO rateb_his_cost_center_maps (company_id, branch_id, facility_id, org_unit_id, cost_center_id, status) VALUES (?,?,?,?,?,?)');
foreach ([[1, 10, $clinic, 100, 'active'], [1, 11, $lab, 101, 'active'], [1, 10, $rad, 103, 'active'], [1, 10, $ward, 103, 'active'], [1, 10, $idle, 104, 'active'], [1, 10, $depMed, 102, 'inactive'], [2, 20, $depB, 200, 'active']] as [$c, $b, $u, $cc, $st]) {
    $map->execute([$c, $b, $b, $u, $cc, $st]);
}

$seq = 0;
$post = static function (int $company, string $date, int $account, ?int $cc, float $debit, float $credit, string $status = 'posted', string $source = 'manual', ?int $branch = null, ?string $deleted = null) use ($erp, &$seq): void {
    $seq++;
    $erp->prepare('INSERT INTO rateb_journal_entries (company_id, branch_id, entry_no, entry_date, description, source_type, status, deleted_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$company, $branch, 'JE-' . $seq, $date, 'Entry ' . $seq, $source, $status, $deleted]);
    $erp->prepare('INSERT INTO rateb_journal_lines (journal_entry_id, account_id, cost_center_id, debit, credit) VALUES (?,?,?,?,?)')
        ->execute([(int) $erp->lastInsertId(), $account, $cc, $debit, $credit]);
};
$post(1, '2026-01-15', 1, 100, 0, 400);
$post(1, '2026-02-05', 1, 100, 0, 1000);
$post(1, '2026-02-06', 2, 100, 250.50, 0);
$post(1, '2026-02-07', 1, 101, 0, 500);
$post(1, '2026-02-08', 4, 101, 700, 0);
$post(1, '2026-02-09', 2, 102, 100, 0);
$post(1, '2026-02-10', 1, 103, 0, 300);
$post(1, '2026-02-11', 3, 100, 9999, 0);
$post(1, '2026-02-12', 1, 100, 0, 9999, 'draft');
$post(1, '2026-02-12', 1, 100, 0, 9999, 'void');
$post(1, '2026-02-13', 1, 100, 9999, 0, 'posted', 'year_end_close');
$post(1, '2026-02-14', 1, 100, 0, 9999, 'posted', 'manual', null, '2026-02-15 00:00:00');
$post(1, '2026-02-15', 5, 100, 0, 9999);
$post(2, '2026-02-15', 5, 100, 0, 9999);
$post(1, '2026-02-15', 1, null, 0, 9999);
$post(2, '2026-02-16', 5, 200, 0, 800);

$service = new HisCostCenterReportService($erp, $his);
$denied = static function (array $filters, ?array $allowed = null) use ($service): string {
    try {
        $service->build([1], $filters, $allowed);
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};
$feb = $service->build([1], ['period_id' => 2], null);
$by = array_column($feb['rows'], null, 'cost_center_id');
$check('fiscal period sets the date range', $feb['range'] === ['period_id' => 2, 'from' => '2026-02-01', 'to' => '2026-02-28']);
$check('revenue and expense are separated per cost center', $by[100]['revenue'] === 100000 && $by[100]['expense'] === 25050 && $by[100]['net'] === 74950);
$check('shared chart accounts and losses are included', $by[101]['revenue'] === 50000 && $by[101]['expense'] === 70000 && $by[101]['net'] === -20000);
$check('totals ignore draft, void, deleted, closing, asset, unassigned, and foreign lines', $feb['totals'] === ['revenue' => 180000, 'expense' => 105050, 'net' => 74950]);
$check('row carries company, facility, branch, department, and unit', $by[100]['company_name'] === 'Synthetic Hospital A' && $by[100]['facility_name'] === 'A Main' && $by[100]['branch_code'] === 'A-MAIN' && $by[100]['department_name'] === 'Internal Medicine' && $by[100]['unit_id'] === $clinic && $by[100]['unit_type'] === 'clinic');
$check('specialized units resolve to their parent department', $by[101]['department_id'] === 2 && $by[101]['unit_type'] === 'laboratory');
$check('a cost center shared by two units is counted once', $by[103]['shared_units'] === 2 && $by[103]['department_id'] === 0 && $by[103]['revenue'] === 30000);
$check('inactive mappings are ignored and company-wide centers stay company-wide', $by[102]['facility_id'] === 0 && $by[102]['unit_id'] === 0);
$check('mapped centers without activity appear with zero', $by[104]['net'] === 0 && $by[104]['line_count'] === 0);
$check('previous fiscal period is compared', $feb['previous']['net'] === 40000 && $by[100]['previous_net'] === 40000);
$facilities = array_column($feb['by_facility'], null, 'id');
$departments = array_column($feb['by_department'], null, 'id');
$check('facility comparison adds up to the total', array_sum(array_column($facilities, 'net')) === 74950 && $facilities[10]['revenue'] === 130000 && $facilities[11]['margin'] === -40.0);
$check('department comparison adds up to the total', array_sum(array_column($departments, 'revenue')) === 180000 && $departments[1]['net'] === 74950 && $departments[2]['net'] === -20000);
$check('facility filter', $service->build([1], ['period_id' => 2, 'facility_id' => 11], null)['totals']['net'] === -20000);
$check('department filter', $service->build([1], ['period_id' => 2, 'department_id' => 1], null)['totals']['net'] === 74950);
$check('cost center filter', count($service->build([1], ['cost_center_id' => 100], null)['rows']) === 1);
$custom = $service->build([1], ['from' => '2026-02-01', 'to' => '2026-02-06'], null);
$check('custom date range', $custom['totals']['net'] === 74950 && $custom['previous']['from'] === '2026-01-26');
$detail = $service->build([1], ['period_id' => 2, 'detail' => '1-100-10'], null)['detail'];
$check('detail lists the journal lines behind a row', count($detail['lines']) === 2 && $detail['lines'][0]['revenue'] === 100000 && $detail['lines'][1]['expense'] === 25050 && $detail['truncated'] === false);
$check('foreign facility filter is denied', $denied(['facility_id' => 20]) === 'facility_denied');
$check('foreign department filter is denied', $denied(['department_id' => 3]) === 'department_denied');
$check('foreign cost center filter is denied', $denied(['cost_center_id' => 200]) === 'cost_center_denied');
$check('foreign period filter is denied', $denied(['period_id' => 3]) === 'period_denied');
$check('foreign detail is denied', $denied(['detail' => '2-200-20']) === 'detail_denied');
$check('invalid dates are denied', $denied(['from' => '2026-02-30']) === 'invalid_range' && $denied(['from' => '2026-03-01', 'to' => '2026-02-01']) === 'invalid_range');
$north = $service->build([1], [], [11]);
$check('branch-restricted users see only their facility', array_column($north['rows'], 'cost_center_id') === [101] && array_keys($north['options']['facilities']) === [11] && !isset($north['options']['cost_centers'][100]));
$check('branch-restricted users cannot filter another facility', $denied(['facility_id' => 10], [11]) === 'facility_denied');
$check('no allowed facilities returns nothing', $service->build([1], [], [])['rows'] === []);
$all = $service->build([1, 2], ['from' => '2026-02-01', 'to' => '2026-02-28'], null);
$check('multi-company report compares companies', count($all['by_company']) === 2 && $all['totals']['revenue'] === 260000);

$sections = HisCostCenterReportExport::sections($feb, false);
$check('export includes results and both comparisons', count($sections) === 3 && count($sections[0]['rows']) === count($feb['rows']) + 1);
$xlsx = HisCostCenterReportExport::xlsx('Report', 'Feb', $sections);
$sheet = '';
$offset = 0;
while (substr($xlsx, $offset, 4) === "PK\x03\x04") {
    $h = unpack('vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen', substr($xlsx, $offset + 4, 26));
    $name = substr($xlsx, $offset + 30, $h['nlen']);
    $data = (string) gzinflate(substr($xlsx, $offset + 30 + $h['nlen'], $h['csize']));
    if ($name === 'xl/worksheets/sheet1.xml' && crc32($data) === $h['crc']) {
        $sheet = $data;
    }
    $offset += 30 + $h['nlen'] + $h['csize'];
}
$check('xlsx is a valid workbook with numeric amounts', $sheet !== '' && simplexml_load_string($sheet) !== false && str_contains($sheet, '<v>749.50</v>') && str_contains($sheet, 'CC-MED'));
$pdf = HisCostCenterReportExport::pdf('تقرير مراكز التكلفة', 'Feb', $sections);
$check('pdf is generated', str_starts_with($pdf, '%PDF-1.4') && str_ends_with($pdf, '%%EOF') && str_contains($pdf, '/Count 1'));
$long = $sections;
$long[0]['rows'] = array_merge(...array_fill(0, 12, $sections[0]['rows']));
$check('pdf paginates long reports', preg_match('#/Count (\d+)#', HisCostCenterReportExport::pdf('Report', 'Feb', $long), $m) === 1 && (int) $m[1] > 1);
$check('Arabic text is shaped and reversed for pdf', HisCostCenterReportExport::visual('لا') === "\u{FEFB}" && HisCostCenterReportExport::visual('بب') === "\u{FE90}\u{FE91}");
$check('Latin runs keep their order inside Arabic', str_contains(HisCostCenterReportExport::visual('مركز (Main Clinic 1)'), '(Main Clinic 1)'));
$check('detail export contains only the detail lines', count(HisCostCenterReportExport::sections(['detail' => $detail] + $feb, false)) === 1);

$routes = (string) file_get_contents($root . '/routes/modules/ops.php');
$check('report routes require accounting view and export permission', str_contains($routes, "'accounting/his-cost-center-report'), [CompanyHisCostCenterReportController::class, 'show'], rateb_erp_mw('accounting', 'accounting.view'") && str_contains($routes, "'accounting/his-cost-center-report/export'), [CompanyHisCostCenterReportController::class, 'export'], rateb_erp_mw('accounting', 'reports.export'"));
$check('report is listed in the accounting reports hub', str_contains((string) file_get_contents($root . '/config/accounting-reports.php'), 'his-cost-center-report'));
$en = require $root . '/config/lang/en.php';
$ar = require $root . '/config/lang/ar.php';
$missing = [];
foreach (['app/Foundation/HisCostCenterReportExport.php', 'app/controllers/Company/HisCostCenterReportController.php', 'views/his/cost-center-report.php'] as $file) {
    preg_match_all("/'(his_ccr_[a-z_]+[a-z])'/", (string) file_get_contents($root . '/' . $file), $keys);
    foreach ($keys[1] as $key) {
        if (!isset($en[$key], $ar[$key])) {
            $missing[] = $key;
        }
    }
}
$check('report labels exist in Arabic and English', $missing === []);

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-cost-center-mapping-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'ccmapcfg');
file_put_contents($configPath, json_encode([
    'erp_db' => $erpDb,
    'his_db' => $hisDb,
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
], JSON_UNESCAPED_SLASHES));
chmod($configPath, 0600);
$env = [
    'RATEB_HIS_MAPPING_HTTP_TEST' => '1',
    'RATEB_HIS_MAPPING_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
];
$cmd = [PHP_BINARY, '-S', $listen, $router];
$descriptor = [1 => ['file', '/tmp/his-ccr-http-server.log', 'w'], 2 => ['file', '/tmp/his-ccr-http-server.log', 'a']];
$processEnv = $env;
$processEnv['PATH'] = (string) (getenv('PATH') ?: '/usr/bin:/bin');
$process = proc_open($cmd, $descriptor, $pipes, $root, $processEnv);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start report HTTP server\n");
    exit(1);
}

$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/accounting/his-cost-center-report');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_NOBODY => false]);
    $probe = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($probe !== false && $code > 0) {
        $ready = true;
        break;
    }
    usleep(100000);
}
$status = proc_get_status($process);
$check('report HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'ccmap');
$request = static function (string $method, string $path, array $fields = [], bool $follow = false) use ($base, $cookie): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => $follow,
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
    $response = $request('POST', '/__mapping_test/login', ['user_id' => $userId]);
    $payload = json_decode($response['body'], true);

    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
};

$path = '/admin/accounting/his-cost-center-report';
$lineCount = (int) $erp->query('SELECT COUNT(*) FROM rateb_journal_lines')->fetchColumn();
$check('guest cannot open the report', $request('GET', $path)['status'] === 404 && $request('GET', $path . '/export?format=xlsx')['status'] === 404);

$login(4);
$platform = $request('GET', $path . '?company_id=0');
$check('platform admin sees every company together', $platform['status'] === 200 && str_contains($platform['body'], 'CC-MED') && str_contains($platform['body'], 'CC-B') && str_contains($platform['body'], 'his-ccr-compare-company'));
$check('platform export links keep the all-companies scope', str_contains($platform['body'], 'his-cost-center-report/export?company_id=0&amp;format=xlsx'));
$one = $request('GET', $path . '?company_id=2');
$check('platform admin can open a single company', $one['status'] === 200 && str_contains($one['body'], 'CC-B') && !str_contains($one['body'], 'CC-MED'));
$check('platform admin can export', str_starts_with($request('GET', $path . '/export?company_id=0&format=pdf')['body'], '%PDF'));
$check('unknown company is rejected', $request('GET', $path . '?company_id=99')['status'] === 404);

$login(7);
$page = $request('GET', $path . '?period_id=2');
$check('company user sees their own report', $page['status'] === 200 && str_contains($page['body'], 'CC-MED') && str_contains($page['body'], '749.50') && !str_contains($page['body'], 'CC-B'));
$check('company user has no company selector', !str_contains($page['body'], 'name="company_id"') && !str_contains($page['body'], 'Synthetic Clinic B'));
$check('report page renders filters and comparisons', str_contains($page['body'], 'name="period_id"') && str_contains($page['body'], 'name="facility_id"') && str_contains($page['body'], 'name="department_id"') && str_contains($page['body'], 'name="cost_center_id"') && str_contains($page['body'], 'his-ccr-compare-facility') && str_contains($page['body'], 'his-ccr-compare-department'));
$check('report page has no untranslated labels', !str_contains($page['body'], 'his_ccr_') && !str_contains($page['body'], 'Warning'));
$check('company user cannot open another company', $request('GET', $path . '?company_id=2')['status'] === 404 && $request('GET', $path . '?company_id=0')['status'] === 404);
$check('company user cannot export another company', $request('GET', $path . '/export?company_id=2&format=xlsx')['status'] === 404);
$bad = $request('GET', $path . '?facility_id=20');
$check('foreign facility filter shows a warning without leaking data', $bad['status'] === 200 && str_contains($bad['body'], 'alert-warning') && !str_contains($bad['body'], 'B Main'));
$check('foreign filter export is rejected', $request('GET', $path . '/export?facility_id=20&format=xlsx')['status'] === 400);
$detailPage = $request('GET', $path . '?period_id=2&detail=1-100-10');
$check('detail view renders journal lines', str_contains($detailPage['body'], 'id="his-ccr-detail"') && str_contains($detailPage['body'], 'JE-2'));
$export = $request('GET', $path . '/export?period_id=2&format=xlsx');
$check('xlsx export downloads', $export['status'] === 200 && str_starts_with($export['body'], 'PK') && str_contains($export['headers'], '.xlsx'));
$check('unsupported export format is rejected', $request('GET', $path . '/export?format=csv')['status'] === 400);
$check('mapping page links to the report', str_contains($request('GET', '/admin/accounting/cost-center-mapping')['body'], 'his-cc-map-report'));

$login(8);
$viewer = $request('GET', $path);
$check('viewer without export permission sees the report only', $viewer['status'] === 200 && !str_contains($viewer['body'], 'his-ccr-xlsx') && $request('GET', $path . '/export?format=xlsx')['status'] === 403);
$login(9);
$restricted = $request('GET', $path);
$check('branch-restricted user sees only their facility', $restricted['status'] === 200 && str_contains($restricted['body'], 'CC-LAB') && !str_contains($restricted['body'], 'CC-MED') && !str_contains($restricted['body'], 'A Main'));
$login(10);
$check('user without accounting permission is rejected', $request('GET', $path)['status'] === 404);
$login(11);
$other = $request('GET', $path);
$check('second company sees only its own data', $other['status'] === 200 && str_contains($other['body'], 'CC-B') && !str_contains($other['body'], 'CC-MED'));
$check('report views and exports are audited', (int) $his->query("SELECT COUNT(*) FROM his_sensitive_audit_log WHERE action IN ('his_cost_center_report_viewed','his_cost_center_report_exported')")->fetchColumn() > 5);
$check('report leaves journal lines untouched', (int) $erp->query('SELECT COUNT(*) FROM rateb_journal_lines')->fetchColumn() === $lineCount);
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$status = proc_get_status($process);
if (!empty($status['pid'])) {
    posix_kill((int) $status['pid'], SIGTERM);
}
proc_terminate($process);
proc_close($process);
@unlink($cookie);
@unlink($configPath);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
