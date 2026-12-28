<?php
declare(strict_types=1);

/**
 * Service and HTTP checks for HIS cost allocation.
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
$erpDb = (string) (getenv('HIS_CCA_ERP_DB') ?: 'rateb_test_cca_erp');
$hisDb = (string) (getenv('HIS_CCA_HIS_DB') ?: 'rateb_test_cca_his');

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
use Rateb\App\Foundation\HisCostAllocationService;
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
INSERT INTO rateb_cost_centers (id, company_id, branch_id, code, name, name_ar) VALUES
 (100,1,10,'CC-ADMIN','Administration','الإدارة'),
 (101,1,10,'CC-MED','Medicine','الطب الباطني'),
 (102,1,10,'CC-LAB','Laboratory','المختبر'),
 (103,1,10,'CC-RAD','Radiology','الأشعة'),
 (104,1,NULL,'CC-HQ','Head office','المقر'),
 (110,1,11,'CC-N-ADMIN','North admin','إدارة الشمال'),
 (111,1,11,'CC-N-CLINIC','North clinic','عيادة الشمال'),
 (200,2,20,'CC-B-ADMIN','B admin','إدارة ب'),
 (201,2,20,'CC-B','B clinic','عيادة ب');
CREATE TABLE rateb_chart_of_accounts (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, code VARCHAR(20) NOT NULL, name VARCHAR(200) NOT NULL, name_ar VARCHAR(200) NULL, account_type ENUM('asset','liability','equity','revenue','expense') NOT NULL, parent_id INT UNSIGNED NULL, is_active TINYINT(1) NOT NULL DEFAULT 1) ENGINE=InnoDB;
CREATE TABLE rateb_fiscal_periods (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, status ENUM('open','closed') NOT NULL DEFAULT 'open') ENGINE=InnoDB;
CREATE TABLE rateb_journal_entries (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company_id INT UNSIGNED NULL, branch_id INT UNSIGNED NULL, entry_no VARCHAR(50) NOT NULL, entry_date DATE NOT NULL, description VARCHAR(500) NOT NULL, description_ar VARCHAR(500) NULL, source_type ENUM('manual','year_end_close') NOT NULL DEFAULT 'manual', source_id INT UNSIGNED NULL, status ENUM('draft','posted','void','rejected') NOT NULL DEFAULT 'draft', created_by INT UNSIGNED NULL, posted_at DATETIME NULL, submitted_for_approval_at DATETIME NULL, deleted_at DATETIME NULL, UNIQUE KEY uq_je (company_id, entry_no)) ENGINE=InnoDB;
CREATE TABLE rateb_journal_lines (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, journal_entry_id INT UNSIGNED NOT NULL, branch_id INT UNSIGNED NULL, account_id INT UNSIGNED NOT NULL, cost_center_id INT UNSIGNED NULL, debit DECIMAL(14,2) NOT NULL DEFAULT 0, credit DECIMAL(14,2) NOT NULL DEFAULT 0, memo VARCHAR(255) NULL) ENGINE=InnoDB;
INSERT INTO rateb_chart_of_accounts (id, company_id, code, name, name_ar, account_type) VALUES
 (1,1,'T4000','Services revenue','إيراد الخدمات','revenue'),
 (2,1,'T5000','Rent','الإيجار','expense'),
 (3,1,'T5100','Utilities','المرافق','expense'),
 (4,2,'T5000','B rent','إيجار ب','expense');
INSERT INTO rateb_fiscal_periods VALUES
 (1,1,'Jan 2026','2026-01-01','2026-01-31','closed'),(2,1,'Feb 2026','2026-02-01','2026-02-28','open'),(3,2,'B Feb','2026-02-01','2026-02-28','open'),(4,1,'Mar 2026','2026-03-01','2026-03-31','open');
SQL);
$erp->exec((string) file_get_contents($root . '/migrations/300_his_cost_center_mapping.sql'));
$migration = (string) file_get_contents($root . '/migrations/301_his_cost_allocation.sql');
$erp->exec($migration);
$erp->exec($migration);
$check('allocation migration is repeatable and stays in the ERP database', !str_contains($migration, 'REFERENCES his_') && $his->query("SHOW TABLES LIKE 'rateb_his_cost_alloc%'")->fetchColumn() === false);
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

$unit = static function (int $company, int $branch, string $type, string $code, ?int $parent = null, ?int $hr = null, ?string $name = null, ?string $ar = null) use ($his): int {
    $his->prepare('INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, hr_department_id, code, name, name_ar) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$company, $branch, $parent, $type, $hr, $code, $name, $ar]);

    return (int) $his->lastInsertId();
};
$depMed = $unit(1, 10, 'department', 'D-MED', null, 1);
$clinic = $unit(1, 10, 'clinic', 'CL-1', $depMed, null, 'Clinic One', 'العيادة الأولى');
$depDx = $unit(1, 10, 'department', 'D-DX', null, 2);
$lab = $unit(1, 10, 'laboratory', 'LAB-1', $depDx, null, 'Lab One', 'المختبر الأول');
$rad = $unit(1, 10, 'radiology', 'RAD-1', $depDx, null, 'Radiology', 'الأشعة');
$unmapped = $unit(1, 10, 'ward', 'W-1', $depMed, null, 'Ward', 'الجناح');
$depN = $unit(1, 11, 'department', 'D-N', null, 1);
$depB = $unit(2, 20, 'department', 'D-B', null, 3);
$map = $erp->prepare("INSERT INTO rateb_his_cost_center_maps (company_id, branch_id, facility_id, org_unit_id, cost_center_id, status) VALUES (?,?,?,?,?,'active')");
foreach ([[1, 10, $depMed, 101], [1, 10, $clinic, 101], [1, 10, $lab, 102], [1, 10, $rad, 103], [1, 11, $depN, 111], [2, 20, $depB, 201]] as [$c, $b, $u, $cc]) {
    $map->execute([$c, $b, $b, $u, $cc]);
}
$seq = 0;
$post = static function (int $company, string $date, int $account, int $cc, float $debit, float $credit, string $status = 'posted', ?int $branch = null) use ($erp, &$seq): void {
    $seq++;
    $erp->prepare('INSERT INTO rateb_journal_entries (company_id, branch_id, entry_no, entry_date, description, status) VALUES (?,?,?,?,?,?)')
        ->execute([$company, $branch, 'SRC-' . $seq, $date, 'Source ' . $seq, $status]);
    $erp->prepare('INSERT INTO rateb_journal_lines (journal_entry_id, account_id, cost_center_id, debit, credit) VALUES (?,?,?,?,?)')
        ->execute([(int) $erp->lastInsertId(), $account, $cc, $debit, $credit]);
};
$post(1, '2026-02-03', 2, 100, 1000, 0);
$post(1, '2026-02-04', 3, 100, 100.01, 0);
$post(1, '2026-02-05', 2, 100, 9999, 0, 'draft');
$post(1, '2026-01-05', 2, 100, 9999, 0);
$post(1, '2026-02-06', 1, 101, 0, 3000);
$post(1, '2026-02-06', 1, 102, 0, 1000);
$post(1, '2026-02-07', 2, 104, 50, 0);
$post(1, '2026-02-08', 2, 110, 200, 0);
$post(2, '2026-02-08', 4, 200, 400, 0);

Database::useConnectionOverride(['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password, 'db' => $erpDb]);
$svc = new HisCostAllocationService(Database::connection(), $his);
$err = static function (callable $fn): string {
    try {
        $fn();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};
$ruleInput = ['branch_id' => 10, 'name' => 'Admin overhead', 'source_cost_center_id' => 100, 'method' => 'proportional', 'basis' => 'percent', 'targets' => [$depMed => '60', $lab => '40']];
$save = static fn (array $over = [], ?array $allowed = null, int $id = 0): int => $svc->saveRule(1, 7, $id, $over + $ruleInput, $allowed);

$check('only mapped active units are allocation targets', array_keys($svc->units(1, 10)) === [$depMed, $clinic, $lab, $rad] && $svc->units(1, 10)[$lab]['department'] === 'Diagnostics');
$check('percentages must total 100', $err(static fn () => $save(['targets' => [$depMed => '60', $lab => '30']])) === 'percent_total');
$check('direct allocation needs one target', $err(static fn () => $save(['method' => 'direct'])) === 'direct_one_target');
$check('custom driver needs a description', $err(static fn () => $save(['basis' => 'driver'])) === 'basis_label_required');
$check('unmapped units cannot receive cost', $err(static fn () => $save(['targets' => [$unmapped => '100']])) === 'target_denied');
$check('units of another facility cannot receive cost', $err(static fn () => $save(['targets' => [$depN => '100']])) === 'target_denied');
$check('two units on one cost center are rejected', $err(static fn () => $save(['targets' => [$depMed => '50', $clinic => '50']])) === 'duplicate_target');
$check('source cannot be a target', $err(static fn () => $save(['source_cost_center_id' => 101])) === 'source_is_target');
$check('foreign source and account are rejected', $err(static fn () => $save(['source_cost_center_id' => 200])) === 'source_denied' && $err(static fn () => $save(['source_account_id' => 4])) === 'account_denied' && $err(static fn () => $save(['source_account_id' => 1])) === 'account_denied');
$check('foreign and restricted facilities are rejected', $err(static fn () => $save(['branch_id' => 20])) === 'facility_denied' && $err(static fn () => $save([], [11])) === 'facility_denied');
$check('invalid basis values are rejected', $err(static fn () => $save(['basis' => 'driver', 'basis_label' => 'Area', 'targets' => [$lab => '-1']])) === 'invalid_value');

$rule = $save();
$plan = $svc->preview(1, $rule, 2, null);
$check('preview uses posted expenses of the period only', $plan['total'] === 110001 && count($plan['sources']) === 2);
$check('percent allocation splits the total exactly', $plan['targets'][101]['amount'] + $plan['targets'][102]['amount'] === 110001 && $plan['targets'][101]['share'] === 60.0 && $plan['targets'][102]['share'] === 40.0);
$check('planned journal is balanced per account', array_sum(array_column($plan['journal'], 'debit')) === 110001 && array_sum(array_column($plan['journal'], 'credit')) === 110001 && count($plan['journal']) === 6);
$check('largest remainder split keeps every cent', array_sum(HisCostAllocationService::split(100, [1 => 1, 2 => 1, 3 => 1])) === 100 && array_sum(HisCostAllocationService::split(999999999999, [1 => 99999999999999, 2 => 3])) === 999999999999);
$check('closed and foreign periods are rejected', $err(static fn () => $svc->preview(1, $rule, 1, null)) === 'period_closed' && $err(static fn () => $svc->preview(1, $rule, 3, null)) === 'period_denied');
$check('empty period has nothing to allocate', $err(static fn () => $svc->preview(1, $rule, 4, null)) === 'no_source_cost');
$check('other companies and facilities cannot read the rule', $err(static fn () => $svc->rule(2, $rule, null)) === 'rule_denied' && $err(static fn () => $svc->preview(1, $rule, 2, [11])) === 'rule_denied');

$driver = $save(['name' => 'Driver', 'basis' => 'driver', 'basis_label' => 'Headcount', 'source_account_id' => 2, 'targets' => [$depMed => '30', $lab => '10']]);
$dplan = $svc->preview(1, $driver, 2, null);
$check('custom driver and single account allocation', $dplan['total'] === 100000 && $dplan['targets'][101]['amount'] === 75000 && $dplan['targets'][102]['amount'] === 25000);
$rev = $save(['name' => 'Revenue', 'basis' => 'revenue', 'targets' => [$depMed => '', $lab => '', $rad => '']]);
$rplan = $svc->preview(1, $rev, 2, null);
$check('revenue basis follows each unit revenue', $rplan['targets'][101]['share'] === 75.0 && $rplan['targets'][103]['amount'] === 0);
$eq = $save(['name' => 'Equal', 'basis' => 'equal', 'targets' => [$depMed => '', $lab => '', $rad => '']]);
$eplan = $svc->preview(1, $eq, 2, null);
$check('equal basis splits evenly', array_sum(array_column($eplan['targets'], 'amount')) === 110001 && max(array_column($eplan['targets'], 'amount')) - min(array_column($eplan['targets'], 'amount')) <= 2);
$direct = $save(['name' => 'Direct', 'method' => 'direct', 'targets' => [$rad => '']]);
$check('direct allocation assigns the full amount', $svc->preview(1, $direct, 2, null)['targets'][103]['amount'] === 110001);
$hq = $save(['name' => 'HQ', 'source_cost_center_id' => 104, 'method' => 'direct', 'targets' => [$rad => '']]);
$check('unbranched company-wide costs are only available with full facility access', $svc->preview(1, $hq, 2, null)['total'] === 5000 && $err(static fn () => $svc->preview(1, $hq, 2, [10])) === 'no_source_cost');

$check('execution requires the current preview', $err(static fn () => $svc->execute(1, 7, $rule, 2, 'stale', null)) === 'preview_changed');
$postedBalances = static function () use ($erp): array {
    return $erp->query("SELECT l.account_id, COALESCE(SUM(l.debit), 0) AS debit, COALESCE(SUM(l.credit), 0) AS credit
        FROM rateb_journal_lines l INNER JOIN rateb_journal_entries e ON e.id = l.journal_entry_id
        WHERE e.company_id = 1 AND e.status = 'posted' GROUP BY l.account_id ORDER BY l.account_id")->fetchAll();
};
$balancesBefore = $postedBalances();
$runId = $svc->execute(1, 7, $rule, 2, $plan['fingerprint'], null);
$run = $svc->run(1, $runId, null);
$check('execution creates a matching draft journal in the facility', $run['journal']['status'] === 'draft' && (int) $run['journal']['branch_id'] === 10 && $run['journal']['entry_date'] === '2026-02-28' && $run['matches'] && count($run['journal_lines']) === 6);
$check('a draft allocation leaves posted account balances unchanged', $postedBalances() === $balancesBefore);
$check('run records basis, shares, and source lines', count($run['lines']) === 2 && count($run['sources']) === 2 && (float) $run['lines'][0]['share_percent'] === 60.0 && (int) $run['created_by_user_id'] === 7);
$check('the same rule cannot run twice for a period', $err(static fn () => $svc->execute(1, 7, $rule, 2, $plan['fingerprint'], null)) === 'duplicate_run');
$check('another rule cannot reallocate the same source lines', $err(static fn () => $svc->preview(1, $direct, 2, null)) === 'no_source_cost');
$check('other companies and facilities cannot read the run', $err(static fn () => $svc->run(2, $runId, null)) === 'run_denied' && $err(static fn () => $svc->cancel(1, 9, $runId, [11])) === 'run_denied' && $svc->runs(1, [11]) === []);

$journalId = (int) $run['journal_entry_id'];
$erp->exec("UPDATE rateb_journal_entries SET submitted_for_approval_at = NOW() WHERE id = {$journalId}");
$check('a submitted journal locks the run', $err(static fn () => $svc->cancel(1, 7, $runId, null)) === 'run_locked');
$erp->exec("UPDATE rateb_journal_entries SET status = 'posted' WHERE id = {$journalId}");
$report = array_column((new HisCostCenterReportService(Database::connection(), $his))->build([1], ['period_id' => 2], null)['rows'], null, 'cost_center_id');
$check('posted allocation moves cost in the cost center report', $report[100]['expense'] === 0 && $report[101]['expense'] === $plan['targets'][101]['amount'] && $report[102]['expense'] === $plan['targets'][102]['amount']);
$again = $save(['name' => 'Reallocate', 'source_cost_center_id' => 101, 'method' => 'direct', 'targets' => [$lab => '']]);
$check('allocation journals are not allocated again', $err(static fn () => $svc->preview(1, $again, 2, null)) === 'no_source_cost');
$check('a posted run cannot be cancelled', $err(static fn () => $svc->cancel(1, 7, $runId, null)) === 'run_locked');
$erp->exec("UPDATE rateb_journal_lines SET debit = debit + 1 WHERE journal_entry_id = {$journalId} AND debit > 0 LIMIT 1");
$check('edits to the journal are flagged', $svc->run(1, $runId, null)['matches'] === false);
$erp->exec("UPDATE rateb_journal_entries SET status = 'draft', submitted_for_approval_at = NULL WHERE id = {$journalId}");
$svc->cancel(1, 7, $runId, null);
$cancelled = $svc->run(1, $runId, null);
$check('cancelling removes the draft and keeps the run history', $cancelled['status'] === 'cancelled' && $cancelled['journal'] === null && count($cancelled['lines']) === 2 && (int) $cancelled['cancelled_by_user_id'] === 7);
$check('cancelling a draft leaves posted account balances unchanged', $postedBalances() === $balancesBefore);
$check('cancelling releases the source lines', $svc->preview(1, $direct, 2, null)['total'] === 110001);

$erp->exec("UPDATE rateb_his_cost_center_maps SET cost_center_id = 103 WHERE org_unit_id = {$lab}");
$check('a changed mapping blocks execution', $err(static fn () => $svc->preview(1, $rule, 2, null)) === 'target_denied');
$erp->exec("UPDATE rateb_his_cost_center_maps SET cost_center_id = 102 WHERE org_unit_id = {$lab}");
$svc->setRuleStatus(1, 7, $eq, 'inactive', null);
$check('inactive rules cannot run', $err(static fn () => $svc->preview(1, $eq, 2, null)) === 'rule_inactive');
$save(['name' => 'Admin overhead v2'], null, $rule);
$check('editing a rule keeps past runs unchanged', $svc->rule(1, $rule, null)['name'] === 'Admin overhead v2' && $svc->run(1, $runId, null)['rule_name'] === 'Admin overhead');

$northRule = $save(['branch_id' => 11, 'name' => 'North overhead', 'source_cost_center_id' => 110, 'method' => 'direct', 'targets' => [$depN => '']], [11]);
$bRule = $svc->saveRule(2, 11, 0, ['branch_id' => 20, 'name' => 'B overhead', 'source_cost_center_id' => 200, 'method' => 'direct', 'targets' => [$depB => '']], null);
$en = require $root . '/config/lang/en.php';
$ar = require $root . '/config/lang/ar.php';
preg_match_all("/'(his_cca_[a-z_]+[a-z])'/", (string) file_get_contents($root . '/views/his/cost-allocation.php'), $keys);
$missing = array_filter(array_merge($keys[1], array_map(static fn (string $c): string => 'his_cca_error_' . $c, HisCostAllocationService::ERRORS)), static fn (string $k): bool => !isset($en[$k], $ar[$k]));
$check('allocation labels exist in Arabic and English', $missing === []);
$routes = (string) file_get_contents($root . '/routes/modules/ops.php');
$check('write routes require accounting manage', substr_count($routes, "rateb_erp_mw('accounting', 'accounting.manage', 'his-cost-allocation')") === 4 && str_contains($routes, "rateb_erp_mw('accounting', 'accounting.view', 'his-cost-allocation')"));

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
$descriptor = [1 => ['file', '/tmp/his-cca-http-server.log', 'w'], 2 => ['file', '/tmp/his-cca-http-server.log', 'a']];
$processEnv = $env;
$processEnv['PATH'] = (string) (getenv('PATH') ?: '/usr/bin:/bin');
$process = proc_open($cmd, $descriptor, $pipes, $root, $processEnv);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start allocation HTTP server\n");
    exit(1);
}

$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/accounting/his-cost-allocation');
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
$check('allocation HTTP server accepts loopback requests', $ready && !empty($status['running']));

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

$path = '/admin/accounting/his-cost-allocation';
$check('guest cannot open allocation', $request('GET', $path)['status'] === 404);
$login(4);
$picker = $request('GET', $path . '?company_id=0');
$check('platform admin chooses a company first', $picker['status'] === 200 && str_contains($picker['body'], 'his-cca-company') && !str_contains($picker['body'], 'Admin overhead'));
$adminA = $request('GET', $path . '?company_id=1');
$check('platform admin sees the selected company', str_contains($adminA['body'], 'Admin overhead v2') && !str_contains($adminA['body'], 'B overhead'));
$csrf = $login(4);
$adminB = $request('GET', $path . '?company_id=2&rule_id=' . $bRule . '&period_id=3');
preg_match('/name="fingerprint" value="([a-f0-9]+)"/', $adminB['body'], $fp);
$adminRun = $request('POST', $path . '/execute', ['_csrf' => $csrf, 'company_id' => 2, 'rule_id' => $bRule, 'period_id' => 3, 'fingerprint' => $fp[1] ?? '']);
$bRun = $erp->query('SELECT r.id, e.company_id, e.branch_id, e.status FROM rateb_his_cost_alloc_runs r JOIN rateb_journal_entries e ON e.id = r.journal_entry_id WHERE r.company_id = 2')->fetch();
$check('platform admin can execute for a selected company', $adminRun['status'] === 302 && str_contains($adminRun['headers'], 'saved=1') && is_array($bRun) && (int) $bRun['company_id'] === 2 && (int) $bRun['branch_id'] === 20 && $bRun['status'] === 'draft');
$check('platform writes need an explicit company', $request('POST', $path . '/execute', ['_csrf' => $csrf, 'rule_id' => $bRule])['status'] === 404);

$csrf = $login(7);
$page = $request('GET', $path . '?facility_id=10');
$check('company accountant sees rules and the rule form', $page['status'] === 200 && str_contains($page['body'], 'his-cca-rule-form') && !str_contains($page['body'], 'B overhead') && !str_contains($page['body'], 'his_cca_') && !str_contains($page['body'], 'Warning'));
$check('company user cannot open another company', $request('GET', $path . '?company_id=2')['status'] === 404 && $request('POST', $path . '/cancel', ['_csrf' => $csrf, 'company_id' => 2, 'run_id' => $bRun['id'] ?? 0])['status'] === 404);
$check('writes require CSRF', str_contains($request('POST', $path . '/rule-status', ['rule_id' => $rule, 'status' => 'inactive'])['headers'], 'error=csrf_invalid'));
$invalid = $request('POST', $path . '/rule', ['_csrf' => $csrf, 'facility_id' => 10, 'name' => 'Kept name', 'source_cost_center_id' => 100, 'method' => 'proportional', 'basis' => 'percent', 'targets' => [$depMed], 'values' => [$depMed => '90']]);
preg_match('/^Location: \S*?(\?\S+)/mi', $invalid['headers'], $m);
$invalid = $request('GET', $path . ($m[1] ?? ''));
$check('a rejected rule form keeps the entered values', str_contains($invalid['body'], 'his-cca-error') && str_contains($invalid['body'], 'value="Kept name"') && str_contains($invalid['body'], 'value="90"'));
$created = $request('POST', $path . '/rule', ['_csrf' => $csrf, 'facility_id' => 10, 'name' => 'HTTP rule', 'source_cost_center_id' => 100, 'method' => 'proportional', 'basis' => 'driver', 'basis_label' => 'Area', 'targets' => [$depMed, $lab], 'values' => [$depMed => '3', $lab => '1']]);
preg_match('/rule_id=(\d+)/', $created['headers'], $m);
$httpRule = (int) ($m[1] ?? 0);
$check('rule form saves a rule', $httpRule > 0 && str_contains($created['headers'], 'saved=1'));
$previewPage = $request('GET', $path . '?rule_id=' . $httpRule . '&period_id=2');
preg_match('/name="fingerprint" value="([a-f0-9]+)"/', $previewPage['body'], $fp);
$check('preview page shows basis, shares, and journal', str_contains($previewPage['body'], 'his-cca-preview-lines') && str_contains($previewPage['body'], '75%') && str_contains($previewPage['body'], 'his-cca-preview-journal') && !str_contains($previewPage['body'], 'his_cca_'));
$executed = $request('POST', $path . '/execute', ['_csrf' => $csrf, 'rule_id' => $httpRule, 'period_id' => 2, 'fingerprint' => $fp[1] ?? '']);
preg_match('/run_id=(\d+)/', $executed['headers'], $m);
$httpRun = (int) ($m[1] ?? 0);
$runPage = $request('GET', $path . '?run_id=' . $httpRun);
$check('run page shows the resulting journal', $httpRun > 0 && str_contains($runPage['body'], 'his-cca-journal-lines') && str_contains($runPage['body'], 'his-cca-cancel') && !str_contains($runPage['body'], 'his-cca-mismatch') && !str_contains($runPage['body'], 'his_cca_'));
$repeat = $request('POST', $path . '/execute', ['_csrf' => $csrf, 'rule_id' => $httpRule, 'period_id' => 2, 'fingerprint' => $fp[1] ?? '']);
$check('repeated submission is rejected', str_contains($repeat['headers'], 'error=duplicate_run'));
$foreign = $request('GET', $path . '?run_id=' . ($bRun['id'] ?? 0));
$check('foreign run is not shown', str_contains($foreign['body'], 'his-cca-error') && !str_contains($foreign['body'], 'B overhead'));

$viewerCsrf = $login(8);
$viewer = $request('GET', $path . '?run_id=' . $httpRun);
$check('viewer can read but not write', $viewer['status'] === 200 && str_contains($viewer['body'], 'his-cca-run') && !str_contains($viewer['body'], 'his-cca-cancel') && $request('POST', $path . '/cancel', ['_csrf' => $viewerCsrf, 'run_id' => $httpRun])['status'] === 404);
$northCsrf = $login(9);
$north = $request('GET', $path);
$check('facility user sees only their facility', str_contains($north['body'], 'North overhead') && !str_contains($north['body'], 'HTTP rule') && !str_contains($north['body'], 'A Main'));
$check('facility user cannot cancel another facility run', str_contains($request('POST', $path . '/cancel', ['_csrf' => $northCsrf, 'run_id' => $httpRun])['headers'], 'error=run_denied'));
$northPreview = $request('GET', $path . '?rule_id=' . $northRule . '&period_id=2');
preg_match('/name="fingerprint" value="([a-f0-9]+)"/', $northPreview['body'], $fp);
$northExec = $request('POST', $path . '/execute', ['_csrf' => $northCsrf, 'rule_id' => $northRule, 'period_id' => 2, 'fingerprint' => $fp[1] ?? '']);
$check('facility user can execute in their facility', str_contains($northExec['headers'], 'saved=1'));
$login(10);
$check('user without accounting access is rejected', $request('GET', $path)['status'] === 404);
$csrf = $login(7);
$check('cancelling over HTTP works', str_contains($request('POST', $path . '/cancel', ['_csrf' => $csrf, 'run_id' => $httpRun])['headers'], 'saved=1'));
$actions = $his->query("SELECT DISTINCT action FROM his_sensitive_audit_log WHERE resource_type = 'his_cost_allocation'")->fetchAll(PDO::FETCH_COLUMN);
$check('allocation actions are audited', array_diff(['his_cost_allocation_viewed', 'his_cost_allocation_rule_created', 'his_cost_allocation_executed', 'his_cost_allocation_cancelled'], $actions) === []);
$again = $svc->preview(1, $direct, 2, null);
$rerun = $svc->run(1, $svc->execute(1, 7, $direct, 2, $again['fingerprint'], null), null);
$check('a new run gets a free journal number after a cancellation', $rerun['journal'] !== null && $rerun['matches']);
$svc->cancel(1, 7, (int) $rerun['id'], null);
$dupes = $erp->query('SELECT entry_no FROM rateb_journal_entries GROUP BY company_id, entry_no HAVING COUNT(*) > 1')->fetchAll();
$check('allocation create and cancel leave journal numbers unique', $dupes === []);
$login(4);
$hqPage = $request('GET', $path . '?company_id=1&rule_id=' . $hq . '&period_id=2');
$check('platform admin can preview unbranched company-wide costs', str_contains($hqPage['body'], 'his-cca-preview-lines') && str_contains($hqPage['body'], '50.00'));
$login(7);
$companyHq = $request('GET', $path . '?rule_id=' . $hq . '&period_id=2');
$check('a company user with every facility can preview unbranched costs', str_contains($companyHq['body'], 'his-cca-preview-lines') && str_contains($companyHq['body'], '50.00'));
$login(9);
$northHq = $request('GET', $path . '?rule_id=' . $hq . '&period_id=2');
$check('a facility-restricted user cannot allocate unbranched costs', !str_contains($northHq['body'], 'his-cca-preview-lines'));
$login(7);
$report = $request('GET', '/admin/accounting/his-cost-center-report');
$check('the cost center report links to allocation after migration 301', str_contains($report['body'], 'his-ccr-allocation'));
$erp->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['rateb_his_cost_alloc_sources', 'rateb_his_cost_alloc_run_lines', 'rateb_his_cost_alloc_runs', 'rateb_his_cost_alloc_targets', 'rateb_his_cost_alloc_rules'] as $table) {
    $erp->exec('DROP TABLE IF EXISTS `' . $table . '`');
}
$erp->exec('SET FOREIGN_KEY_CHECKS = 1');
$beforeMigration = $request('GET', $path . '?facility_id=10');
$reportBefore = $request('GET', '/admin/accounting/his-cost-center-report');
$check('allocation stays unavailable before migration 301', str_contains($beforeMigration['body'], __('his_cca_error_unavailable')));
$nav = (string) file_get_contents($root . '/views/components/accounting-nav.php');
$check('accounting navigation shows allocation only after migration 301', str_contains($nav, 'HisCostAllocationService::installed') && str_contains($nav, 'if ($allocationReady)'));
$check('the unavailable page does not offer allocation actions', !str_contains($beforeMigration['body'], 'his-cca-rule-form') && !str_contains($beforeMigration['body'], 'his-cca-preview'));
$check('the cost center report hides allocation before migration 301', !str_contains($reportBefore['body'], 'his-ccr-allocation'));
$check('allocation tables are absent before migration 301', HisCostAllocationService::installed($erp) === false);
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
