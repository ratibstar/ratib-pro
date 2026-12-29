<?php
declare(strict_types=1);

/**
 * Service and HTTP checks for HIS interdepartmental entries.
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
$erpDb = (string) (getenv('HIS_IDE_ERP_DB') ?: 'rateb_test_ide_erp');
$hisDb = (string) (getenv('HIS_IDE_HIS_DB') ?: 'rateb_test_ide_his');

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
use Rateb\App\Foundation\HisInterdepartmentService;
use Rateb\App\Core\Database;
use Rateb\App\Services\AccountingService;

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
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NULL,
    code VARCHAR(20) NOT NULL, name VARCHAR(200) NOT NULL, name_ar VARCHAR(200) NULL, parent_id INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1, deleted_at DATETIME NULL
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
INSERT INTO rateb_cost_centers (id, company_id, branch_id, code, name, name_ar) VALUES
 (101,1,10,'CC-MED','Medicine','الطب الباطني'),
 (102,1,10,'CC-LAB','Laboratory','المختبر'),
 (103,1,10,'CC-RAD','Radiology','الأشعة'),
 (111,1,11,'CC-N-CLINIC','North clinic','عيادة الشمال'),
 (201,2,20,'CC-B','B clinic','عيادة ب'),
 (202,2,20,'CC-B2','B lab','مختبر ب');
CREATE TABLE rateb_chart_of_accounts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, code VARCHAR(20) NOT NULL, name VARCHAR(200) NOT NULL, name_ar VARCHAR(200) NULL, account_type ENUM('asset','liability','equity','revenue','expense') NOT NULL, parent_id INT UNSIGNED NULL, is_active TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB;
CREATE TABLE rateb_fiscal_periods (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, status ENUM('open','closed') NOT NULL DEFAULT 'open') ENGINE=InnoDB;
CREATE TABLE rateb_journal_entries (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL, entry_no VARCHAR(50) NOT NULL, entry_date DATE NOT NULL, description VARCHAR(500) NOT NULL, description_ar VARCHAR(500) NULL, source_type ENUM('manual','year_end_close') NOT NULL DEFAULT 'manual', source_id INT UNSIGNED NULL, status ENUM('draft','posted','void','rejected') NOT NULL DEFAULT 'draft', created_by INT UNSIGNED NULL, posted_at DATETIME NULL, submitted_for_approval_at DATETIME NULL, deleted_at DATETIME NULL, UNIQUE KEY uq_je (company_id, entry_no)) ENGINE=InnoDB;
CREATE TABLE rateb_journal_lines (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, journal_entry_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NULL, account_id INT UNSIGNED NOT NULL, cost_center_id INT UNSIGNED NULL, debit DECIMAL(14,2) NOT NULL DEFAULT 0, credit DECIMAL(14,2) NOT NULL DEFAULT 0, memo VARCHAR(255) NULL) ENGINE=InnoDB;
CREATE TABLE rateb_cash_vouchers (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, submitted_for_approval_at DATETIME NULL) ENGINE=InnoDB;
INSERT INTO rateb_chart_of_accounts (id, company_id, code, name, name_ar, account_type) VALUES
 (1,1,'T4000','Services revenue','إيراد الخدمات','revenue'),
 (2,1,'T5000','Shared expense','مصروف مشترك','expense'),
 (4,2,'T5000','B expense','مصروف ب','expense'),
 (5,1,'T1000','Cash','النقد','asset');
INSERT INTO rateb_fiscal_periods VALUES
 (1,1,'Jan 2026','2026-01-01','2026-01-31','closed'),(2,1,'Feb 2026','2026-02-01','2026-02-28','open'),(3,2,'B Feb','2026-02-01','2026-02-28','open');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/300_his_cost_center_mapping.sql'));
$migration = (string) file_get_contents($root . '/migrations/302_his_interdepartment_entries.sql');
$erp->exec($migration);
$erp->exec($migration);
$check('interdepartment migration is repeatable and stays in the ERP database', !str_contains($migration, 'REFERENCES his_') && $his->query("SHOW TABLES LIKE 'rateb_his_interdept%'")->fetchColumn() === false);
$defaults = (new ReflectionClassConstant(AccountingService::class, 'DEFAULT_ACCOUNTS'))->getValue();
$seedAccount = $erp->prepare('INSERT INTO rateb_chart_of_accounts (company_id, code, name, account_type) VALUES (?, ?, ?, ?)');
foreach ([1, 2] as $company) {
    foreach ($defaults as $def) {
        $seedAccount->execute([$company, $def['code'], $def['name'], $def['type']]);
    }
}
$erp->exec("INSERT INTO rateb_permissions (id, name, slug, module) VALUES (1,'View','accounting.view','accounting'),(2,'Manage','accounting.manage','accounting')");
$erp->exec("INSERT INTO rateb_roles (id, company_id, name, slug) VALUES (1,1,'acct-a','acct-a'),(2,1,'view-a','view-a'),(3,2,'acct-b','acct-b')");
$erp->exec('INSERT INTO rateb_user_roles VALUES (7,1),(8,2),(9,1),(11,3)');
$erp->exec('INSERT INTO rateb_role_permissions VALUES (1,1),(1,2),(2,1),(3,1),(3,2)');

$unit = static function (int $company, int $branch, string $type, string $code, ?int $parent = null, ?int $hr = null, ?string $name = null) use ($his): int {
    $his->prepare('INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, hr_department_id, code, name, name_ar) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$company, $branch, $parent, $type, $hr, $code, $name, $name]);

    return (int) $his->lastInsertId();
};
$depMed = $unit(1, 10, 'department', 'D-MED', null, 1);
$clinic = $unit(1, 10, 'clinic', 'CL-1', $depMed, null, 'Clinic One');
$depDx = $unit(1, 10, 'department', 'D-DX', null, 2);
$lab = $unit(1, 10, 'laboratory', 'LAB-1', $depDx, null, 'Lab One');
$rad = $unit(1, 10, 'radiology', 'RAD-1', $depDx, null, 'Radiology');
$unmapped = $unit(1, 10, 'ward', 'W-1', $depMed, null, 'Ward');
$depN = $unit(1, 11, 'department', 'D-N', null, 1);
$depB = $unit(2, 20, 'department', 'D-B', null, 3);
$labB = $unit(2, 20, 'laboratory', 'LAB-B', $depB, null, 'B lab');
$map = $erp->prepare("INSERT INTO rateb_his_cost_center_maps (company_id, branch_id, facility_id, org_unit_id, cost_center_id, status) VALUES (?,?,?,?,?,'active')");
foreach ([[1, 10, $depMed, 101], [1, 10, $clinic, 101], [1, 10, $lab, 102], [1, 10, $rad, 103], [1, 11, $depN, 111], [2, 20, $depB, 201], [2, 20, $labB, 202]] as [$c, $b, $u, $cc]) {
    $map->execute([$c, $b, $b, $u, $cc]);
}

Database::useConnectionOverride(['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password, 'db' => $erpDb]);
$svc = new HisInterdepartmentService(Database::connection(), $his);
$err = static function (callable $fn): string {
    try {
        $fn();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};
$input = ['branch_id' => 10, 'from_org_unit_id' => $lab, 'to_org_unit_id' => $rad, 'account_id' => 2, 'amount' => '250.50', 'entry_date' => '2026-02-10', 'description' => 'Lab support'];
$create = static fn (array $over = [], ?array $allowed = null, int $company = 1, int $userId = 7): int => $svc->create($company, $userId, $over + $input, $allowed);

$check('unmapped and foreign units are rejected', $err(static fn () => $create(['to_org_unit_id' => $unmapped])) === 'unit_denied' && $err(static fn () => $create(['to_org_unit_id' => $depN])) === 'unit_denied');
$check('the same unit or the same cost center is rejected', $err(static fn () => $create(['to_org_unit_id' => $lab])) === 'same_unit' && $err(static fn () => $create(['from_org_unit_id' => $depMed, 'to_org_unit_id' => $clinic])) === 'same_center');
$check('foreign accounts, closed dates, and bad amounts are rejected', $err(static fn () => $create(['account_id' => 4])) === 'account_denied' && $err(static fn () => $create(['account_id' => 5])) === 'account_denied' && $err(static fn () => $create(['entry_date' => '2026-01-10'])) === 'period_closed' && $err(static fn () => $create(['amount' => '0'])) === 'invalid_amount' && $err(static fn () => $create(['amount' => '1.234'])) === 'invalid_amount');
$check('foreign and restricted facilities are rejected', $err(static fn () => $create(['branch_id' => 20])) === 'facility_denied' && $err(static fn () => $create([], [11])) === 'facility_denied');
$check('a description is required', $err(static fn () => $create(['description' => '  '])) === 'description_required');

$entryId = $create();
$entry = $svc->entry(1, $entryId, null);
$check('an expense entry creates a balanced draft journal', $entry['journal']['status'] === 'draft' && $entry['matches'] && count($entry['journal_lines']) === 2 && (int) $entry['journal']['branch_id'] === 10);
$lines = array_column($entry['journal_lines'], null, 'cost_center_id');
$check('expense credits the sending cost center and debits the receiving one', HisCostCenterReportService::cents($lines[102]['credit']) === 25050 && HisCostCenterReportService::cents($lines[103]['debit']) === 25050 && HisCostCenterReportService::cents($lines[102]['debit']) === 0);
$check('other companies and facilities cannot read the entry', $err(static fn () => $svc->entry(2, $entryId, null)) === 'entry_denied' && $err(static fn () => $svc->entry(1, $entryId, [11])) === 'entry_denied');
$check('a draft cannot be reversed', $err(static fn () => $svc->reverse(1, 7, $entryId, '2026-02-12', null)) === 'not_posted');

$svc->submit(1, $entryId, null);
$submitted = $svc->entry(1, $entryId, null);
$check('submitting sends the draft into the existing approval flow', !empty($submitted['journal']['submitted_for_approval_at']) && $submitted['cancellable'] === false && $submitted['submittable'] === false);
$check('a submitted draft cannot be cancelled', $err(static fn () => $svc->cancel(1, 7, $entryId, null)) === 'entry_locked');
$erp->exec('UPDATE rateb_journal_entries SET status = \'posted\', posted_at = NOW() WHERE id = ' . (int) $entry['journal_entry_id']);
$posted = $svc->entry(1, $entryId, null);
$check('a posted entry can be reversed and cannot be cancelled', $posted['reversible'] === true && $posted['cancellable'] === false);
$report = array_column((new HisCostCenterReportService(Database::connection(), $his))->build([1], ['period_id' => 2], null)['rows'], null, 'cost_center_id');
$check('posted interdepartmental expense appears on both cost centers', ($report[102]['expense'] ?? null) === -25050 && ($report[103]['expense'] ?? null) === 25050);

$reversalId = $svc->reverse(1, 7, $entryId, '2026-02-15', null);
$reversal = $svc->entry(1, $reversalId, null);
$check('reversal creates a draft that swaps the two cost centers', (int) $reversal['reverses_id'] === $entryId && $reversal['matches'] && (int) $reversal['from_cost_center_id'] === 103 && (int) $reversal['to_cost_center_id'] === 102 && $reversal['journal']['status'] === 'draft');
$check('a second reversal is rejected while the first reversal is active', $err(static fn () => $svc->reverse(1, 7, $entryId, '2026-02-16', null)) === 'already_reversed');
$svc->cancel(1, 7, $reversalId, null);
$check('cancelling a reversal draft allows the posted entry to be reversed again', $svc->entry(1, $entryId, null)['reversible'] === true && $svc->entry(1, $reversalId, null)['status'] === 'cancelled');

$revenueId = $create(['account_id' => 1, 'amount' => '40', 'description' => 'Shared revenue']);
$revenue = $svc->entry(1, $revenueId, null);
$revenueLines = array_column($revenue['journal_lines'], null, 'cost_center_id');
$check('revenue debits the sending cost center and credits the receiving one', $revenue['matches'] && HisCostCenterReportService::cents($revenueLines[102]['debit']) === 4000 && HisCostCenterReportService::cents($revenueLines[103]['credit']) === 4000);
$svc->cancel(1, 7, $revenueId, null);
$check('cancelling a draft removes its journal and keeps the entry history', $svc->entry(1, $revenueId, null)['journal'] === null && $svc->entry(1, $revenueId, null)['status'] === 'cancelled');

$bId = $svc->create(2, 11, ['branch_id' => 20, 'from_org_unit_id' => $depB, 'to_org_unit_id' => $labB, 'account_id' => 4, 'amount' => '15', 'entry_date' => '2026-02-11', 'description' => 'B only'], null);
$check('company B can create its own entry and cannot use company A units', $svc->entry(2, $bId, null)['matches'] && $err(static fn () => $svc->create(2, 11, ['branch_id' => 20, 'from_org_unit_id' => $lab, 'to_org_unit_id' => $depB, 'account_id' => 4, 'amount' => '15', 'entry_date' => '2026-02-11', 'description' => 'Cross'], null)) === 'unit_denied');

$en = require $root . '/config/lang/en.php';
$ar = require $root . '/config/lang/ar.php';
preg_match_all("/'(his_ide_[a-z_]+[a-z])'/", (string) file_get_contents($root . '/views/his/interdepartment.php'), $keys);
$missing = array_filter(array_merge($keys[1], array_map(static fn (string $c): string => 'his_ide_error_' . $c, HisInterdepartmentService::ERRORS)), static fn (string $k): bool => !isset($en[$k], $ar[$k]));
$check('interdepartment labels exist in Arabic and English', $missing === []);
$routes = (string) file_get_contents($root . '/routes/modules/ops.php');
$check('write routes require accounting manage', substr_count($routes, "rateb_erp_mw('accounting', 'accounting.manage', 'his-interdepartment')") === 4 && str_contains($routes, "rateb_erp_mw('accounting', 'accounting.view', 'his-interdepartment')"));

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-cost-center-mapping-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'idecfg');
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
$descriptor = [1 => ['file', '/tmp/his-ide-http-server.log', 'w'], 2 => ['file', '/tmp/his-ide-http-server.log', 'a']];
$processEnv = $env;
$processEnv['PATH'] = (string) (getenv('PATH') ?: '/usr/bin:/bin');
$process = proc_open($cmd, $descriptor, $pipes, $root, $processEnv);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start interdepartment HTTP server\n");
    exit(1);
}

$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/ops/accounting/his-interdepartment');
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
$check('interdepartment HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'idecookie');
$request = static function (string $method, string $path, array $fields = []) use ($base, $cookie): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_FOLLOWLOCATION => false,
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

$path = '/admin/ops/accounting/his-interdepartment';
$check('guest cannot open interdepartmental entries', $request('GET', $path)['status'] === 404);
$login(4);
$picker = $request('GET', $path . '?company_id=0');
$check('platform admin chooses a company first', $picker['status'] === 200 && str_contains($picker['body'], 'his-ide-company') && !str_contains($picker['body'], 'Lab support'));
$adminA = $request('GET', $path . '?company_id=1');
$check('platform admin sees the selected company', str_contains($adminA['body'], '250.50') && !str_contains($adminA['body'], '15.00') && !str_contains($adminA['body'], 'B Main'));
$csrf = $login(4);
$adminCreate = $request('POST', $path . '/create', ['_csrf' => $csrf, 'company_id' => 2, 'facility_id' => 20, 'from_org_unit_id' => $depB, 'to_org_unit_id' => $labB, 'account_id' => 4, 'amount' => '5', 'entry_date' => '2026-02-12', 'description' => 'Admin B']);
$check('platform admin can create an entry for a selected company', str_contains($adminCreate['headers'], 'saved=1') && $request('POST', $path . '/create', ['_csrf' => $csrf, 'facility_id' => 20, 'from_org_unit_id' => $depB, 'to_org_unit_id' => $labB, 'account_id' => 4, 'amount' => '5', 'entry_date' => '2026-02-12', 'description' => 'No company'])['status'] === 404);

$csrf = $login(7);
$page = $request('GET', $path . '?facility_id=10');
$check('company accountant sees the entry form', $page['status'] === 200 && str_contains($page['body'], 'his-ide-form') && !str_contains($page['body'], 'B only') && !str_contains($page['body'], 'his_ide_') && !str_contains($page['body'], 'Warning'));
$check('company user cannot open another company', $request('GET', $path . '?company_id=2')['status'] === 404);
$check('writes require CSRF', str_contains($request('POST', $path . '/create', ['facility_id' => 10, 'from_org_unit_id' => $lab, 'to_org_unit_id' => $rad, 'account_id' => 2, 'amount' => '12', 'entry_date' => '2026-02-18', 'description' => 'HTTP entry'])['headers'], 'error=csrf_invalid'));
$invalid = $request('POST', $path . '/create', ['_csrf' => $csrf, 'facility_id' => 10, 'from_org_unit_id' => $lab, 'to_org_unit_id' => $rad, 'account_id' => 2, 'amount' => '0', 'entry_date' => '2026-02-18', 'description' => 'Kept description']);
preg_match('/^Location: \S*?(\?\S+)/mi', $invalid['headers'], $m);
$invalidPage = $request('GET', $path . ($m[1] ?? ''));
$check('a rejected form keeps the entered values', str_contains($invalidPage['body'], 'his-ide-error') && str_contains($invalidPage['body'], 'value="Kept description"'));
$created = $request('POST', $path . '/create', ['_csrf' => $csrf, 'facility_id' => 10, 'from_org_unit_id' => $lab, 'to_org_unit_id' => $rad, 'account_id' => 2, 'amount' => '12.25', 'entry_date' => '2026-02-18', 'description' => 'HTTP entry']);
preg_match('/entry_id=(\d+)/', $created['headers'], $m);
$httpId = (int) ($m[1] ?? 0);
$entryPage = $request('GET', $path . '?entry_id=' . $httpId);
$check('entry page shows the draft journal', $httpId > 0 && str_contains($created['headers'], 'saved=1') && str_contains($entryPage['body'], 'his-ide-journal-lines') && str_contains($entryPage['body'], 'his-ide-submit') && str_contains($entryPage['body'], 'his-ide-cancel') && !str_contains($entryPage['body'], 'his_ide_'));
$submittedHttp = $request('POST', $path . '/submit', ['_csrf' => $csrf, 'entry_id' => $httpId, 'facility_id' => 10]);
$submittedPage = $request('GET', $path . '?entry_id=' . $httpId);
$check('HTTP submit marks the journal for approval', str_contains($submittedHttp['headers'], 'saved=1') && str_contains($submittedPage['body'], __('his_ide_submitted')) && !str_contains($submittedPage['body'], 'his-ide-cancel'));

$viewerCsrf = $login(8);
$viewer = $request('GET', $path . '?entry_id=' . $httpId);
$check('viewer can read but not write', $viewer['status'] === 200 && str_contains($viewer['body'], 'his-ide-entry') && !str_contains($viewer['body'], 'his-ide-form') && $request('POST', $path . '/cancel', ['_csrf' => $viewerCsrf, 'entry_id' => $httpId])['status'] === 404);
$northCsrf = $login(9);
$north = $request('GET', $path);
$check('facility user does not see another facility entry', !str_contains($north['body'], 'HTTP entry') && !str_contains($north['body'], 'Lab support') && !str_contains($north['body'], 'A Main'));
$check('facility user cannot cancel another facility entry', str_contains($request('POST', $path . '/cancel', ['_csrf' => $northCsrf, 'entry_id' => $httpId])['headers'], 'error=entry_denied'));
$login(10);
$check('user without accounting access is rejected', $request('GET', $path)['status'] === 404);
$login(7);
$foreign = $request('GET', $path . '?entry_id=' . $bId);
$check('foreign entry is not shown', str_contains($foreign['body'], 'his-ide-error') && !str_contains($foreign['body'], 'B only'));
$actions = $his->query("SELECT DISTINCT action FROM his_sensitive_audit_log WHERE resource_type = 'his_interdepartment'")->fetchAll(PDO::FETCH_COLUMN);
$check('interdepartmental actions are audited', array_diff(['his_interdepartment_viewed', 'his_interdepartment_created', 'his_interdepartment_submitted'], $actions) === []);
$nav = (string) file_get_contents($root . '/views/components/accounting-nav.php');
$check('accounting navigation shows interdepartmental entries only after migration 302', str_contains($nav, 'HisInterdepartmentService::installed') && str_contains($nav, 'if ($interdepartmentReady)'));
$erp->exec('DROP TABLE IF EXISTS rateb_his_interdept_entries');
$before = $request('GET', $path . '?facility_id=10');
$check('interdepartmental entries stay unavailable before migration 302', str_contains($before['body'], __('his_ide_error_unavailable')) && !str_contains($before['body'], 'his-ide-form'));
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

