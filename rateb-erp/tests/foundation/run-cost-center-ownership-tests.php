<?php
declare(strict_types=1);

/**
 * Cost-center ownership across companies and branches.
 * Uses a throwaway rateb_test_* database. Never touches the configured ERP database.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Core\BranchContext;
use Rateb\App\Core\Database;
use Rateb\App\Services\BranchAccessService;
use Rateb\App\Services\CostCenterOwnership;

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$name}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$name}\n";
};

$host = (string) (getenv('HIS_TEST_DB_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: getenv('DB_USER') ?: 'root');
$password = (string) (getenv('HIS_TEST_DB_PASS') ?: getenv('DB_PASS') ?: '');
$dbName = 'rateb_test_cc_ownership';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
$admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
$admin->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $dbName . ';charset=utf8mb4', $user, $password, $options);
$erp->exec(<<<'SQL'
CREATE TABLE rateb_companies (id INT UNSIGNED PRIMARY KEY, name VARCHAR(190) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active') ENGINE=InnoDB;
CREATE TABLE rateb_branches (id INT UNSIGNED PRIMARY KEY, company_id INT UNSIGNED NOT NULL, name VARCHAR(190) NOT NULL, code VARCHAR(40) NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', is_main TINYINT(1) NOT NULL DEFAULT 0) ENGINE=InnoDB;
INSERT INTO rateb_companies VALUES (1,'Synthetic Multi Branch','active'),(2,'Synthetic Single Branch','active'),(3,'Synthetic No Branch','active'),(4,'Synthetic Closed Branch','active');
INSERT INTO rateb_branches VALUES
 (11,1,'One North','N','active',0),
 (12,1,'One Main','M','active',1),
 (13,1,'One Closed','C','inactive',0),
 (20,2,'Two Main','M2','active',1),
 (40,4,'Four Closed','C4','inactive',1);
SQL);

Database::useConnectionOverride([
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
    'db' => $dbName,
]);

$check('candidate branch of the same company is kept', CostCenterOwnership::branchForCompany($erp, 1, 11) === 11);
$check('candidate branch of another company falls back to the company main branch', CostCenterOwnership::branchForCompany($erp, 1, 20) === 12);
$check('inactive candidate branch falls back to the company main branch', CostCenterOwnership::branchForCompany($erp, 1, 13) === 12);
$check('no candidate uses the company main branch', CostCenterOwnership::branchForCompany($erp, 1, 0) === 12);
$check('single-branch company keeps its only branch', CostCenterOwnership::branchForCompany($erp, 2, 11) === 20);
$check('company without branches never receives another company branch', CostCenterOwnership::branchForCompany($erp, 3, 20) === 0);
$check('company with only inactive branches receives no branch', CostCenterOwnership::branchForCompany($erp, 4, 40) === 0);
$check('unknown company receives no branch', CostCenterOwnership::branchForCompany($erp, 0, 11) === 0);

$bootAs = static function (int $companyId, int $filter): void {
    $_SESSION = [
        'rateb_user_id' => 4,
        'rateb_is_super_admin' => 1,
        'rateb_active_branch_filter' => $filter,
    ];
    BranchContext::reset();
    (new BranchAccessService())->bootstrap($companyId);
};

$bootAs(1, 20);
$check('Super Admin branch filter from another company is not applied', BranchContext::activeFilterBranchId() === null);
$check('Super Admin create branch stays inside the operated company', rateb_resolve_create_branch_id() === 12);
$check('Super Admin cannot select another company branch as filter', (new BranchAccessService())->setActiveBranchFilter(20) === false);
$check('Super Admin can select a branch of the operated company', (new BranchAccessService())->setActiveBranchFilter(11) === true && BranchContext::activeFilterBranchId() === 11);

$bootAs(1, 11);
$check('Super Admin branch filter of the operated company is applied', BranchContext::activeFilterBranchId() === 11);
$check('Super Admin create branch follows a same-company filter', rateb_resolve_create_branch_id() === 11);

$bootAs(2, 11);
$check('switching company drops the previous company branch filter', BranchContext::activeFilterBranchId() === null && rateb_resolve_create_branch_id() === 20);

$bootAs(3, 20);
$check('company without branches gets no create branch from another company', BranchContext::activeFilterBranchId() === null && rateb_resolve_create_branch_id() === 0);

$_SESSION = [];
BranchContext::reset();
$check('cost-center controller validates the branch against the owning company', str_contains(
    (string) file_get_contents($root . '/app/controllers/Company/AccountingControllers.php'),
    'CostCenterOwnership::branchForCompany('
));
$check('cost-center edit keeps the stored branch', (bool) preg_match(
    '/if \(\$this->updating\) \{\s*return \$data;/',
    (string) file_get_contents($root . '/app/controllers/Company/AccountingControllers.php')
));

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
}
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
