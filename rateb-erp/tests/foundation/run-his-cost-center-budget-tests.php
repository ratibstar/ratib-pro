<?php
declare(strict_types=1);

/**
 * Service and HTTP checks for healthcare cost center budgets.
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
$erpDb = (string) (getenv('HIS_CCB_ERP_DB') ?: 'rateb_test_ccb_erp');
$hisDb = (string) (getenv('HIS_CCB_HIS_DB') ?: 'rateb_test_ccb_his');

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
use Rateb\App\Foundation\HisCostCenterBudgetService;
use Rateb\App\Core\Database;
use Rateb\App\Services\MigrationService;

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
CREATE TABLE rateb_chart_of_accounts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, code VARCHAR(20) NOT NULL, name VARCHAR(200) NOT NULL, name_ar VARCHAR(200) NULL, account_type ENUM('asset','liability','equity','revenue','expense') NOT NULL, parent_id INT UNSIGNED NULL, is_active TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB;
CREATE TABLE rateb_fiscal_periods (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, status ENUM('open','closed') NOT NULL DEFAULT 'open') ENGINE=InnoDB;
CREATE TABLE rateb_journal_entries (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL, entry_no VARCHAR(50) NOT NULL, entry_date DATE NOT NULL, description VARCHAR(500) NOT NULL, source_type ENUM('manual','year_end_close') NOT NULL DEFAULT 'manual', status ENUM('draft','posted','void','rejected') NOT NULL DEFAULT 'draft', deleted_at DATETIME NULL) ENGINE=InnoDB;
CREATE TABLE rateb_journal_lines (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, journal_entry_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NULL, account_id INT UNSIGNED NOT NULL, cost_center_id INT UNSIGNED NULL, debit DECIMAL(14,2) NOT NULL DEFAULT 0, credit DECIMAL(14,2) NOT NULL DEFAULT 0) ENGINE=InnoDB;
CREATE TABLE rateb_budget_lines (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NOT NULL, fiscal_year SMALLINT UNSIGNED NOT NULL, account_id INT UNSIGNED NOT NULL, amount DECIMAL(14,2) NOT NULL DEFAULT 0, UNIQUE KEY uq_budget (company_id, fiscal_year, account_id)) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active');
INSERT INTO rateb_users VALUES
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Accountant A','acct@test.invalid',0,'active'),
 (8,1,'Viewer A','view@test.invalid',0,'active'),
 (9,1,'North A','north@test.invalid',0,'active'),
 (10,1,'No Access A','none@test.invalid',0,'active'),
 (11,2,'Accountant B','acctb@test.invalid',0,'active'),
 (12,1,'Poster A','post@test.invalid',0,'active');
INSERT INTO rateb_user_branches VALUES (9,11);
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(2,1,'Diagnostics','DX','active'),(3,2,'General Practice','GP','active');
INSERT INTO rateb_cost_centers (id, company_id, branch_id, code, name, name_ar) VALUES
 (101,1,10,'CC-MED','Medicine','الطب الباطني'),
 (102,1,10,'CC-LAB','Laboratory','المختبر'),
 (111,1,11,'CC-N-CLINIC','North clinic','عيادة الشمال'),
 (201,2,20,'CC-B','B clinic','عيادة ب');
INSERT INTO rateb_chart_of_accounts (id, company_id, code, name, name_ar, account_type) VALUES
 (1,1,'T4000','Services revenue','إيراد الخدمات','revenue'),
 (2,1,'T5000','Shared expense','مصروف مشترك','expense'),
 (4,2,'T5000','B expense','مصروف ب','expense'),
 (5,1,'T1000','Cash','النقد','asset');
INSERT INTO rateb_budget_lines (company_id, fiscal_year, account_id, amount) VALUES (1, 2026, 2, 9000.00);
INSERT INTO rateb_fiscal_periods VALUES (2,1,'Mar 2026','2026-03-01','2026-03-31','open'),(3,2,'B Mar','2026-03-01','2026-03-31','open'),(4,1,'Apr 2026','2026-04-01','2026-04-30','open');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/300_his_cost_center_mapping.sql'));
$migration = (string) file_get_contents($root . '/migrations/303_his_cost_center_budgets.sql');
$approval = (string) file_get_contents($root . '/migrations/304_his_cost_center_budget_approval.sql');
$approvalSql = preg_replace('/^\s*--.*$/m', '', $approval) ?? $approval;
$check(
    'approval migration avoids MariaDB-only IF EXISTS syntax',
    stripos($approvalSql, 'ADD COLUMN IF NOT EXISTS') === false
        && stripos($approvalSql, 'DROP INDEX IF EXISTS') === false
);
require_once $root . '/app/services/MigrationService.php';
$migrator = new MigrationService();
$applySql = new ReflectionMethod($migrator, 'execSqlFile');
$applySql->setAccessible(true);
$applySql->invoke($migrator, $erp, $migration);
$applySql->invoke($migrator, $erp, $migration);
$applySql->invoke($migrator, $erp, $approval);
$applySql->invoke($migrator, $erp, $approval);
$check('cost center budget migrations stay in the ERP database', !str_contains($migration . $approval, 'REFERENCES his_') && $his->query("SHOW TABLES LIKE 'rateb_his_cost_center_budget%'")->fetchColumn() === false);
$check(
    'approval migration adds the fiscal period and document columns',
    (int) $erp->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_center_budgets' AND COLUMN_NAME IN ('fiscal_period_id','doc_id')")->fetchColumn() === 2
);
$erp->exec("INSERT INTO rateb_permissions (id, name, slug, module) VALUES (1,'View','accounting.view','accounting'),(2,'Manage','accounting.manage','accounting'),(3,'Post','accounting.post','accounting')");
$erp->exec("INSERT INTO rateb_roles (id, company_id, name, slug) VALUES (1,1,'acct-a','acct-a'),(2,1,'view-a','view-a'),(3,2,'acct-b','acct-b'),(4,1,'post-a','post-a')");
$erp->exec('INSERT INTO rateb_user_roles VALUES (7,1),(8,2),(9,1),(11,3),(12,4)');
$erp->exec('INSERT INTO rateb_role_permissions VALUES (1,1),(1,2),(2,1),(3,1),(3,2),(4,1),(4,3)');

$unit = static function (int $company, int $branch, string $type, string $code, ?int $parent = null, ?int $hr = null, ?string $name = null) use ($his): int {
    $his->prepare('INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, hr_department_id, code, name, name_ar) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$company, $branch, $parent, $type, $hr, $code, $name, $name]);

    return (int) $his->lastInsertId();
};
$depMed = $unit(1, 10, 'department', 'D-MED', null, 1);
$depDx = $unit(1, 10, 'department', 'D-DX', null, 2);
$lab = $unit(1, 10, 'laboratory', 'LAB-1', $depDx, null, 'Lab One');
$depN = $unit(1, 11, 'department', 'D-N', null, 1);
$depB = $unit(2, 20, 'department', 'D-B', null, 3);
$map = $erp->prepare("INSERT INTO rateb_his_cost_center_maps (company_id, branch_id, facility_id, org_unit_id, cost_center_id, status) VALUES (?,?,?,?,?,'active')");
foreach ([[1, 10, $depMed, 101], [1, 10, $lab, 102], [1, 11, $depN, 111], [2, 20, $depB, 201]] as [$c, $b, $u, $cc]) {
    $map->execute([$c, $b, $b, $u, $cc]);
}

$post = static function (int $company, int $branch, string $status, string $date, int $account, int $center, string $debit, string $credit) use ($erp): void {
    $erp->prepare('INSERT INTO rateb_journal_entries (company_id, branch_id, entry_no, entry_date, description, status) VALUES (?,?,?,?,?,?)')
        ->execute([$company, $branch, 'JE-' . bin2hex(random_bytes(3)), $date, 'Synthetic', $status]);
    $id = (int) $erp->lastInsertId();
    $erp->prepare('INSERT INTO rateb_journal_lines (journal_entry_id, branch_id, account_id, cost_center_id, debit, credit) VALUES (?,?,?,?,?,?)')
        ->execute([$id, $branch, $account, $center, $debit, $credit]);
};
$post(1, 10, 'posted', '2026-03-02', 2, 102, '400.00', '0.00');
$post(1, 10, 'draft', '2026-03-03', 2, 102, '50.00', '0.00');
$post(1, 10, 'posted', '2026-03-04', 1, 101, '0.00', '80.00');
$post(1, 11, 'posted', '2026-03-05', 2, 111, '25.00', '0.00');
$post(2, 20, 'posted', '2026-03-06', 4, 201, '15.00', '0.00');

Database::useConnectionOverride(['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password, 'db' => $erpDb]);
$svc = new HisCostCenterBudgetService(Database::connection(), $his);
$err = static function (callable $fn): string {
    try {
        $fn();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};
$save = static fn (array $lines, ?array $allowed = null, int $company = 1, int $branch = 10, int $period = 2): array => $svc->save($company, 7, $branch, $period, $lines, $allowed);

$check('unmapped, foreign, and restricted centers are rejected', $err(static fn () => $save([['cost_center_id' => 111, 'account_id' => 2, 'amount' => '10']])) === 'center_denied' && $err(static fn () => $save([['cost_center_id' => 201, 'account_id' => 2, 'amount' => '10']])) === 'center_denied');
$check('foreign accounts, asset accounts, and bad amounts are rejected', $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 4, 'amount' => '10']])) === 'account_denied' && $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 5, 'amount' => '10']])) === 'account_denied' && $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 2, 'amount' => '1.234']])) === 'invalid_amount' && $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 2, 'amount' => '-1']])) === 'invalid_amount');
$check('foreign facilities, restricted facilities, and foreign periods are rejected', $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 2, 'amount' => '10']], null, 1, 20)) === 'facility_denied' && $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 2, 'amount' => '10']], [11])) === 'facility_denied' && $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 2, 'amount' => '10']], null, 1, 10, 3)) === 'period_denied');

$draftRows = $save([
    ['cost_center_id' => 102, 'account_id' => 2, 'amount' => '1000.00'],
    ['cost_center_id' => 101, 'account_id' => 1, 'amount' => '50'],
]);
$check('a draft budget is not treated as an approved amount', ($draftRows[0]['budget'] ?? null) === 0 && $svc->document(1, 10, 2, null)['status'] === 'draft');
$svc->submit(1, 7, 10, 2, null);
$check('a submitted budget stays locked', $err(static fn () => $save([['cost_center_id' => 102, 'account_id' => 2, 'amount' => '10']])) === 'budget_locked' && $svc->document(1, 10, 2, null)['status'] === 'submitted');
$svc->approve(1, 12, 10, 2, null);
$rows = $svc->report(1, 10, 2, null);
$byKey = [];
foreach ($rows as $row) {
    $byKey[$row['cost_center_id'] . ':' . $row['account_id']] = $row;
}
$check('approved expense variance is budget minus posted actual', ($byKey['102:2']['budget'] ?? null) === 100000 && ($byKey['102:2']['actual'] ?? null) === 40000 && ($byKey['102:2']['variance'] ?? null) === 60000);
$check('approved revenue variance is actual minus budget', ($byKey['101:1']['budget'] ?? null) === 5000 && ($byKey['101:1']['actual'] ?? null) === 8000 && ($byKey['101:1']['variance'] ?? null) === 3000);
$check('draft journals are excluded from actuals', ($byKey['102:2']['actual'] ?? null) === 40000);
$check('saving a facility budget leaves the account budget unchanged', $svc->accountBudgetUntouched(1, 2026) === 1 && (string) $erp->query('SELECT amount FROM rateb_budget_lines WHERE company_id = 1 AND fiscal_year = 2026')->fetchColumn() === '9000.00');
$compare = $svc->compare(1, 2, null, 10);
$check('comparison covers the facility, cost center, and medical unit', ($compare['facilities'][0]['budget'] ?? null) === 105000 && count($compare['centers']) === 2 && count($compare['units']) >= 2);

$svc->save(1, 7, 11, 2, [['cost_center_id' => 111, 'account_id' => 2, 'amount' => '70']], null);
$svc->submit(1, 7, 11, 2, null);
$svc->approve(1, 12, 11, 2, null);
$check('another facility keeps its own approved budget', ($svc->report(1, 11, 2, null)[0]['budget'] ?? null) === 7000 && ($svc->report(1, 10, 2, null)[0]['budget'] ?? null) > 0);
$check('a restricted user cannot read another facility budget', $err(static fn () => $svc->report(1, 10, 2, [11])) === 'facility_denied');
$check('company B cannot read company A facilities', $err(static fn () => $svc->report(2, 10, 3, null)) === 'facility_denied');
$svc->save(2, 11, 20, 3, [['cost_center_id' => 201, 'account_id' => 4, 'amount' => '20']], null);
$svc->submit(2, 11, 20, 3, null);
$svc->approve(2, 11, 20, 3, null);
$bRows = $svc->report(2, 20, 3, null);
$check('company B budget stays inside company B', count($bRows) === 1 && $bRows[0]['budget'] === 2000 && $bRows[0]['actual'] === 1500);
$svc->reopen(2, 11, 20, 3, null);

$svc->reopen(1, 12, 10, 2, null);
$cleared = $save([['cost_center_id' => 102, 'account_id' => 2, 'amount' => '0']]);
$check('a zero amount removes the budget line and keeps the posted actual', count(array_filter($cleared, static fn (array $row): bool => $row['draft'] > 0)) === 0 && count(array_filter($cleared, static fn (array $row): bool => $row['actual'] > 0)) === 2);

$en = require $root . '/config/lang/en.php';
$ar = require $root . '/config/lang/ar.php';
preg_match_all("/'(his_ccb_[a-z_]+[a-z])'/", (string) file_get_contents($root . '/views/his/cost-center-budget.php'), $keys);
$missing = array_filter(array_merge($keys[1], array_map(static fn (string $c): string => 'his_ccb_error_' . $c, HisCostCenterBudgetService::ERRORS)), static fn (string $k): bool => !isset($en[$k], $ar[$k]));
$check('cost center budget labels exist in Arabic and English', $missing === []);
$routes = (string) file_get_contents($root . '/routes/modules/ops.php');
$check('save requires manage and approval requires post', str_contains($routes, "rateb_erp_mw('accounting', 'accounting.manage', 'his-cost-center-budget')") && str_contains($routes, "rateb_erp_mw('accounting', 'accounting.post', 'his-cost-center-budget')") && str_contains($routes, "rateb_erp_mw('accounting', 'accounting.view', 'his-cost-center-budget')"));

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    fwrite(STDERR, "Unable to reserve a loopback port\n");
    exit(1);
}
$listen = (string) stream_socket_get_name($probe, false);
fclose($probe);
$router = $root . '/tests/foundation/his-cost-center-mapping-http-router.php';
$configPath = tempnam(sys_get_temp_dir(), 'ccbcfg');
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
$descriptor = [1 => ['file', '/tmp/his-ccb-http-server.log', 'w'], 2 => ['file', '/tmp/his-ccb-http-server.log', 'a']];
$process = proc_open($cmd, $descriptor, $pipes, $root, [
    'RATEB_HIS_MAPPING_HTTP_TEST' => '1',
    'RATEB_HIS_MAPPING_HTTP_CONFIG' => $configPath,
    'RATEB_ENV' => 'testing',
    'APP_ENV' => 'testing',
    'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
]);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start cost center budget HTTP server\n");
    exit(1);
}

$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/ops/accounting/his-cost-center-budget');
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
$check('cost center budget HTTP server accepts loopback requests', $ready && !empty($status['running']));

$cookie = tempnam(sys_get_temp_dir(), 'ccbcookie');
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

    return ['status' => $status, 'headers' => substr($raw, 0, $headerSize), 'body' => substr($raw, $headerSize)];
};
$login = static function (int $userId) use ($request): string {
    $response = $request('POST', '/__mapping_test/login', ['user_id' => $userId]);
    $payload = json_decode($response['body'], true);

    return is_array($payload) ? (string) ($payload['csrf'] ?? '') : '';
};

$path = '/admin/ops/accounting/his-cost-center-budget';
$check('guest cannot open the cost center budget', $request('GET', $path)['status'] === 404);
$login(4);
$picker = $request('GET', $path . '?company_id=0');
$check('platform admin chooses a company first', $picker['status'] === 200 && str_contains($picker['body'], 'his-ccb-company') && !str_contains($picker['body'], '70.00'));
$adminA = $request('GET', $path . '?company_id=1&facility_id=11&period_id=2');
$check('platform admin sees the selected company facility', str_contains($adminA['body'], '70.00') && !str_contains($adminA['body'], '20.00') && !str_contains($adminA['body'], 'B Main') && str_contains($adminA['body'], 'his-ccb-compare'));
$csrf = $login(4);
$adminSave = $request('POST', $path . '/save', ['_csrf' => $csrf, 'company_id' => 2, 'facility_id' => 20, 'period_id' => 3, 'budget_center_id' => ['201'], 'budget_account_id' => ['4'], 'budget_amount' => ['22.00']]);
$check('platform admin can save a budget for a selected company', str_contains($adminSave['headers'], 'saved=1') && $request('POST', $path . '/save', ['_csrf' => $csrf, 'facility_id' => 20, 'period_id' => 3, 'budget_center_id' => ['201'], 'budget_account_id' => ['4'], 'budget_amount' => ['22.00']])['status'] === 404);

$csrf = $login(7);
$page = $request('GET', $path . '?facility_id=10&period_id=2');
$check('company accountant sees the budget form', $page['status'] === 200 && str_contains($page['body'], 'his-ccb-form') && !str_contains($page['body'], 'his_ccb_') && !str_contains($page['body'], 'Warning') && !str_contains($page['body'], 'B clinic'));
$check('company user cannot open another company', $request('GET', $path . '?company_id=2')['status'] === 404);
$check('writes require CSRF', str_contains($request('POST', $path . '/save', ['facility_id' => 10, 'period_id' => 2, 'budget_center_id' => ['102'], 'budget_account_id' => ['2'], 'budget_amount' => ['100.00']])['headers'], 'error=csrf_invalid'));
$saved = $request('POST', $path . '/save', ['_csrf' => $csrf, 'facility_id' => 10, 'period_id' => 2, 'budget_center_id' => ['102'], 'budget_account_id' => ['2'], 'budget_amount' => ['100.00']]);
$savedPage = $request('GET', $path . '?facility_id=10&period_id=2');
$check('saved draft appears with posted actual and is not approved yet', str_contains($saved['headers'], 'saved=1') && str_contains($savedPage['body'], '100.00') && str_contains($savedPage['body'], '400.00') && str_contains($savedPage['body'], 'his-ccb-submit') && !str_contains($savedPage['body'], 'his-ccb-approve'));
$submitted = $request('POST', $path . '/submit', ['_csrf' => $csrf, 'facility_id' => 10, 'period_id' => 2]);
$check('accountant can submit but cannot approve', str_contains($submitted['headers'], 'saved=1') && $request('POST', $path . '/approve', ['_csrf' => $csrf, 'facility_id' => 10, 'period_id' => 2])['status'] === 404);
$posterCsrf = $login(12);
$approved = $request('POST', $path . '/approve', ['_csrf' => $posterCsrf, 'facility_id' => 10, 'period_id' => 2]);
$approvedPage = $request('GET', $path . '?facility_id=10&period_id=2');
$check('poster can approve the submitted budget', str_contains($approved['headers'], 'saved=1') && str_contains($approvedPage['body'], 'his-ccb-reopen') && str_contains($approvedPage['body'], '100.00'));

$viewerCsrf = $login(8);
$viewer = $request('GET', $path . '?facility_id=10&period_id=2');
$check('viewer can read but not write', $viewer['status'] === 200 && str_contains($viewer['body'], 'his-ccb-report') && !str_contains($viewer['body'], 'his-ccb-form') && $request('POST', $path . '/save', ['_csrf' => $viewerCsrf, 'facility_id' => 10, 'period_id' => 2, 'budget_center_id' => ['102'], 'budget_account_id' => ['2'], 'budget_amount' => ['1.00']])['status'] === 404);
$login(9);
$north = $request('GET', $path . '?period_id=2');
$check('facility user sees only the allowed facility', str_contains($north['body'], 'A North') && !str_contains($north['body'], 'A Main') && !str_contains($north['body'], '100.00'));
$northCsrf = $login(9);
$check('facility user cannot save another facility budget', str_contains($request('POST', $path . '/save', ['_csrf' => $northCsrf, 'facility_id' => 10, 'period_id' => 2, 'budget_center_id' => ['102'], 'budget_account_id' => ['2'], 'budget_amount' => ['5.00']])['headers'], 'error=facility_denied'));
$login(10);
$check('user without accounting access is rejected', $request('GET', $path)['status'] === 404);
$actions = $his->query("SELECT DISTINCT action FROM his_sensitive_audit_log WHERE resource_type = 'his_cost_center_budget'")->fetchAll(PDO::FETCH_COLUMN);
$check('cost center budget actions are audited', array_diff(['his_cost_center_budget_viewed', 'his_cost_center_budget_saved', 'his_cost_center_budget_submit', 'his_cost_center_budget_approve'], $actions) === []);
$nav = (string) file_get_contents($root . '/views/components/accounting-nav.php');
$check('accounting navigation shows the cost center budget only after the approval migration', str_contains($nav, 'HisCostCenterBudgetService::installed') && str_contains($nav, 'if ($costCenterBudgetReady)'));
$erp->exec('DROP TABLE IF EXISTS rateb_his_cost_center_budgets');
$login(7);
$before = $request('GET', $path . '?facility_id=10&period_id=2');
$check('the cost center budget stays unavailable before migration 303', str_contains($before['body'], __('his_ccb_error_unavailable')) && !str_contains($before['body'], 'his-ccb-form'));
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
