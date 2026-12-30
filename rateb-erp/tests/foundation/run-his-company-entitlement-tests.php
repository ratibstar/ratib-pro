<?php
declare(strict_types=1);

/**
 * Company HIS entitlements and platform username login.
 * Uses a throwaway rateb_test_* database. Does not touch production.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$pass = (string) (getenv('HIS_TEST_DB_PASS') !== false ? getenv('HIS_TEST_DB_PASS') : 'rateb');
$dbName = 'rateb_test_his_entitle';

if (!defined('RATEB_ROOT')) {
    define('RATEB_ROOT', $root);
}
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Rateb\\App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    foreach ([$root . '/app/' . $relative . '.php', $root . '/app/' . lcfirst($relative) . '.php'] as $file) {
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
    $services = $root . '/app/services/' . basename(str_replace('\\', '/', $relative)) . '.php';
    if (str_starts_with($relative, 'Services/') && is_file($services)) {
        require_once $services;
    }
});

use Rateb\App\Core\Database;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisCompanyEntitlement;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\Models\User;
use Rateb\App\Services\PlanLimitService;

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

$catalog = PlanLimitService::moduleCatalog();
$check('company module catalog includes the medical system', isset($catalog['his']));
$check('HIS section keys stay outside the flat company catalog', !isset($catalog['his:patients']));

$full = HisCompanyEntitlement::normalizeSavedModules(['dashboard', 'his']);
$check('enabling the medical system stores every HIS section', HisCompanyEntitlement::companyHasHis($full) && HisCompanyEntitlement::companyHasSection($full, 'patients') && HisCompanyEntitlement::companyHasSection($full, 'inventory'));
$partial = HisCompanyEntitlement::normalizeSavedModules(['his', 'his:patients', 'his:encounters', 'his:unknown']);
$check('partial save keeps only the chosen HIS sections', HisCompanyEntitlement::companyHasSection($partial, 'patients') && HisCompanyEntitlement::companyHasSection($partial, 'encounters') && !HisCompanyEntitlement::companyHasSection($partial, 'pharmacy'));
$closed = HisCompanyEntitlement::normalizeSavedModules(['dashboard', 'his:patients']);
$check('turning the medical system off drops HIS sections', !HisCompanyEntitlement::companyHasHis($closed) && !HisCompanyEntitlement::companyHasSection($closed, 'patients'));
$legacy = ['his'];
$check('a company with HIS and no section keys keeps every section', HisCompanyEntitlement::companyHasSection($legacy, 'billing'));
$check('every catalog HIS module has a section key', count(array_intersect(
    array_map(static fn (array $module): string => (string) $module['slug'], HisModuleCatalog::modules()),
    HisCompanyEntitlement::sectionSlugs()
)) === count(HisModuleCatalog::modules()));
$hisNavIds = HisCompanyEntitlement::navItemIds();
$check('company permissions include every HIS sidebar item', count($hisNavIds) >= 100 && in_array('ed-registration', $hisNavIds, true) && in_array('nursing-notes', $hisNavIds, true) && in_array('theatre-schedule', $hisNavIds, true));
$check('a full legacy module grant opens planned HIS sections', HisCompanyEntitlement::companyHasNavItem(HisCompanyEntitlement::normalizeSavedModules(['his']), 'ed-registration'));
$legacyPartial = HisCompanyEntitlement::normalizeSavedModules(['his', 'his:patients']);
$check('a partial legacy grant keeps the linked patient screen and hides unrelated planned sections', HisCompanyEntitlement::companyHasNavItem($legacyPartial, 'patients') && !HisCompanyEntitlement::companyHasNavItem($legacyPartial, 'ed-registration'));

$filtered = PlanLimitService::filterKnownModules(['inventory', 'his', 'his:patients', 'not-a-module']);
$check('known-module filter keeps HIS and HIS sections', in_array('his', $filtered, true) && in_array('his:patients', $filtered, true) && !in_array('not-a-module', $filtered, true));

HisAccess::configure(null, static fn (): array => ['user_id' => 8, 'company_id' => 3, 'branch_id' => null], static fn (): bool => false);
HisAccess::configureCompanyEntitlement(static function (int $companyId, ?string $slug): bool {
    return $companyId === 3 && ($slug === null || $slug === 'patients');
});
$check('company ceiling source can allow the medical system', HisAccess::canOpenShell() === false);
HisAccess::configureCompanyAdminShell(static fn (): bool => true);
$check('company administrator opens the medical system when the company ceiling allows it', HisAccess::canOpenShell() && HisAccess::canOpenModule('patients') && !HisAccess::canOpenModule('pharmacy'));
HisAccess::configureCompanyAdminShell(null);
HisAccess::configure(null, null, static fn (): bool => true);
$check('platform Super Admin shell stays independent of the company ceiling', HisAccess::canOpenShell() === true && HisAccess::canOpenModule('patients') === true);
HisAccess::configure(null);

$edit = (string) file_get_contents($root . '/views/admin/company-permissions/edit.php');
$check('company permissions page has one medical-system control', str_contains($edit, 'rateb-cp-his') && str_contains($edit, 'his:') && str_contains($edit, 'cp_mod_his'));
$check('company permissions page lists HIS navigation groups', str_contains($edit, 'permissionGroups') && str_contains($edit, 'rateb-cp-his-group'));
$check('medical-system sections button opens without waiting for cached script', str_contains($edit, 'rateb-cp-his-toggle') && str_contains($edit, 'rateb-cp-his-sections') && str_contains($edit, 'onclick='));
$form = (string) file_get_contents($root . '/views/admin/users/form.php');
$usersController = (string) file_get_contents($root . '/app/controllers/Admin/AdminControllers.php');
$check('platform super admin form includes a username field', str_contains($form, 'name="username"') && str_contains($form, 'platformUserForm') && str_contains($form, 'usernameColumnReady'));
$check('user create does not call the protected username column check', !str_contains($usersController, '->tableHasColumn(') && str_contains($usersController, 'hasUsernameColumn()'));
$login = (string) file_get_contents($root . '/views/shared/auth/login.php');
$check('login field accepts a username or email', str_contains($login, 'name="email"') && str_contains($login, 'login_email'));
$migration = (string) file_get_contents($root . '/migrations/305_platform_username.sql');
$check('username migration stays on the ERP users table', str_contains($migration, 'rateb_users') && str_contains($migration, 'username') && !str_contains($migration, 'admin_his'));

$dsn = 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4';
$admin = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
$admin->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo = new PDO($dsn . ';dbname=' . $dbName, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE rateb_companies (
    id INT UNSIGNED PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    plan_id INT UNSIGNED NULL,
    modules TEXT NULL,
    user_limit INT UNSIGNED NULL,
    storage_limit_mb INT UNSIGNED NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE rateb_plans (
    id INT UNSIGNED PRIMARY KEY,
    name VARCHAR(190) NOT NULL,
    slug VARCHAR(80) NULL,
    modules TEXT NULL,
    max_users INT UNSIGNED NULL,
    max_storage_mb INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB");
$pdo->exec("INSERT INTO rateb_companies (id, name, status, modules) VALUES
    (1, 'Hospital A', 'active', '[\"dashboard\",\"his\",\"his:patients\"]'),
    (2, 'Clinic B', 'active', '[\"dashboard\",\"inventory\"]')");
$pdo->exec("CREATE TABLE rateb_users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NULL,
    name VARCHAR(150) NOT NULL,
    username VARCHAR(80) NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    is_super_admin TINYINT(1) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    UNIQUE KEY uq_users_username (username)
) ENGINE=InnoDB");
$hash = password_hash('secret-pass', PASSWORD_DEFAULT);
$pdo->prepare('INSERT INTO rateb_users (name, username, email, password, is_super_admin, status) VALUES (?,?,?,?,1,?)')
    ->execute(['Platform Admin', 'platform.admin', 'sa@rateb.test', $hash, 'active']);

Database::useConnectionOverride([
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $pass,
    'db' => $dbName,
]);
$users = new User();
$byUsername = $users->authenticate('platform.admin', 'secret-pass');
$byEmail = $users->authenticate('sa@rateb.test', 'secret-pass');
$bad = $users->authenticate('platform.admin', 'wrong');
$check('platform super admin can sign in with username and password', is_array($byUsername) && (int) ($byUsername['is_super_admin'] ?? 0) === 1);
$pdo->exec('ALTER TABLE rateb_users DROP INDEX uq_users_username, DROP COLUMN username');
$usersMissing = new User();
$check('platform form can add the username column when it is missing', $usersMissing->ensureUsernameColumn() && $usersMissing->hasUsernameColumn());
$check('platform super admin can still sign in with email', is_array($byEmail) && is_array($byUsername) && (int) $byEmail['id'] === (int) $byUsername['id']);
$check('wrong password is refused for username login', $bad === null);
PlanLimitService::forgetCompanyLimits();
$check('company with a partial HIS ceiling opens only the allowed section', HisCompanyEntitlement::runtimeCompanyHasHis(1) && HisCompanyEntitlement::runtimeCompanyHasSection(1, 'patients') && !HisCompanyEntitlement::runtimeCompanyHasSection(1, 'pharmacy'));
$check('company without the medical system stays closed', !HisCompanyEntitlement::runtimeCompanyHasHis(2) && !HisCompanyEntitlement::runtimeCompanyHasSection(2, 'patients'));

Database::clearConnectionOverride();
$admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
