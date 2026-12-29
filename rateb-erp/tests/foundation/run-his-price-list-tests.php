<?php
declare(strict_types=1);

/**
 * HIS service catalog and facility price list.
 * Throwaway rateb_test_* databases only. No production host and no ERP invoices.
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
$erpDb = (string) (getenv('HIS_PRICE_ERP_DB') ?: 'rateb_test_price_erp');
$hisDb = (string) (getenv('HIS_PRICE_HIS_DB') ?: 'rateb_test_price_his');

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
use Rateb\App\Foundation\HisMasterDataService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisPriceListService;
use Rateb\App\Foundation\HisRoleChangeAudit;
use Rateb\App\Foundation\HisRoleTemplateService;
use Rateb\App\Foundation\HisServiceCatalogService;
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
 (7,1,'Sysadmin A','admin@test.invalid',0,'active'),
 (8,1,'Accountant A','acct@test.invalid',0,'active'),
 (9,1,'Restricted A','rest@test.invalid',0,'active'),
 (11,2,'Sysadmin B','adminb@test.invalid',0,'active');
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
$assign(7, $roleId(1, 'system_administrator'));
$assign(8, $roleId(1, 'accountant'));
$assign(9, $roleId(1, 'system_administrator'));
$assign(11, $roleId(2, 'system_administrator'));

$migration = (string) file_get_contents($root . '/migrations-his/0006_his_service_catalog_price_list.php');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$catalogView = (string) file_get_contents($root . '/views/his/service-catalog.php');
$priceView = (string) file_get_contents($root . '/views/his/price-list.php');

$check('service catalog and price list stay in the HIS database', str_contains($migration, 'his_service_catalog') && str_contains($migration, 'his_price_list') && !str_contains($migration, 'rateb_') && !str_contains($migration, 'rateb_invoices'));
$check('HIS migration created the catalog and price tables', $his->query("SHOW TABLES LIKE 'his_service_catalog'")->fetchColumn() === 'his_service_catalog' && $his->query("SHOW TABLES LIKE 'his_price_list'")->fetchColumn() === 'his_price_list');
$check('ERP test database has no HIS price tables', $erp->query("SHOW TABLES LIKE 'his_price_list'")->fetchColumn() === false);
$check('catalog stays at 14 HIS permissions', count(HisPermissionCatalog::slugs()) === 14);
$check('service catalog requires foundation administration', HisModuleCatalog::permissionFor('service-catalog') === 'his.foundation.admin');
$check('price list module is registered', HisModuleCatalog::module('price-list') !== null);
$check('navigation links the catalog and the price list', in_array('his/service-catalog', HisNavigationCatalog::linkedHrefs(), true) && in_array('his/price-list', HisNavigationCatalog::linkedHrefs(), true));
$check('routes expose save and status and no delete', str_contains($routes, 'service-catalog/save') && str_contains($routes, 'price-list/save') && !str_contains($routes, 'price-list/delete') && !str_contains($routes, 'service-catalog/delete'));
$check('screens ask the platform administrator for one company', str_contains($catalogView, 'platform-company.php') && str_contains($priceView, 'platform-company.php'));
$check('catalog screen can correct a service name without changing the code', str_contains($catalogView, 'his_catalog_edit') && str_contains($catalogView, 'name="id"') && str_contains($catalogView, 'his_catalog_code_locked'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource($erp),
    new DatabaseHisScopeSource($erp, static fn () => $his)
);
$check('physician cannot manage the catalog or finalize billing', $authz->can(1, 1, 'his.foundation.admin') === false && $authz->can(1, 1, 'his.billing.finalize') === false);
$check('accountant can finalize billing and cannot manage foundation setup', $authz->can(8, 1, 'his.billing.finalize') === true && $authz->can(8, 1, 'his.foundation.admin') === false);
$check('tenant administrator can manage foundation setup', $authz->can(7, 1, 'his.foundation.admin') === true);
$check('other tenant administrator cannot manage this company', $authz->can(11, 1, 'his.foundation.admin') === false);

HisAccess::configure($authz, static fn (): array => ['user_id' => 8, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('accountant can open the price list and cannot open the catalog', HisAccess::canOpenModule('price-list') === true && HisAccess::canOpenModule('service-catalog') === false);
HisAccess::configure($authz, static fn (): array => ['user_id' => 1, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('physician cannot open the price list', HisAccess::canOpenModule('price-list') === false);
HisAccess::configure($authz, static fn (): array => ['user_id' => 7, 'company_id' => 1, 'branch_id' => null], static fn (): bool => false);
$check('administrator can open the catalog and the price list', HisAccess::canOpenModule('service-catalog') === true && HisAccess::canOpenModule('price-list') === true);
HisAccess::configure(null, null, null);

$master = new HisMasterDataService($erp, $his);
$master->create(1, 7, [
    'category' => 'service_category',
    'code' => 'CONS',
    'name' => 'Consultation',
    'name_ar' => 'استشارة',
    'branch_id' => 0,
    'org_unit_id' => 0,
], null);

$catalog = new HisServiceCatalogService($erp, $his);
$prices = new HisPriceListService($erp, $his);
$service = $catalog->create(1, 7, [
    'code' => 'consult',
    'name' => 'Consultation',
    'name_ar' => 'استشارة',
    'category_code' => 'CONS',
]);
$check('catalog stores the service code in uppercase', ($service['code'] ?? '') === 'CONSULT' && (int) ($service['company_id'] ?? 0) === 1);
$check('duplicate service code is rejected', $throws(static fn () => $catalog->create(1, 7, ['code' => 'CONSULT', 'name' => 'Again']), 'duplicate_code'));
$check('sensitive service name is rejected', $throws(static fn () => $catalog->create(1, 7, ['code' => 'SECRET1', 'name' => 'patient chart']), 'sensitive_text'));
$outpatient = $catalog->create(1, 7, ['code' => 'OPD1', 'name' => 'Outpatient consultation']);
$check('a service name may contain outpatient', ($outpatient['name'] ?? '') === 'Outpatient consultation');
$check('unknown category is rejected', $throws(static fn () => $catalog->create(1, 7, ['code' => 'LAB1', 'name' => 'Lab', 'category_code' => 'MISSING']), 'invalid_category'));
$check('other company cannot read this service', $catalog->find(2, (int) $service['id']) === null);

$cash = $prices->save(1, 7, [
    'branch_id' => 10,
    'service_id' => (int) $service['id'],
    'payer_class' => 'cash',
    'amount' => '150.00',
], null);
$insurance = $prices->save(1, 7, [
    'branch_id' => 10,
    'service_id' => (int) $service['id'],
    'payer_class' => 'insurance',
    'amount' => '120.5',
], null);
$north = $prices->save(1, 7, [
    'branch_id' => 11,
    'service_id' => (int) $service['id'],
    'payer_class' => 'cash',
    'amount' => '90',
], null);
$check('cash price is stored in cents', (int) ($cash['amount_cents'] ?? 0) === 15000 && ($cash['currency'] ?? '') === 'SAR');
$check('insurance price can differ from the cash price', (int) ($insurance['amount_cents'] ?? 0) === 12050);
$check('another facility keeps its own cash price', (int) ($north['amount_cents'] ?? 0) === 9000 && (int) ($north['branch_id'] ?? 0) === 11);
$resolved = $prices->resolve(1, 10, (int) $service['id'], 'cash');
$check('resolve returns the active facility cash price', is_array($resolved) && (int) $resolved['amount_cents'] === 15000);
$updated = $prices->save(1, 7, [
    'branch_id' => 10,
    'service_id' => (int) $service['id'],
    'payer_class' => 'cash',
    'amount' => '155.25',
], null);
$check('saving the same price updates the amount', (int) ($updated['id'] ?? 0) === (int) $cash['id'] && (int) $updated['amount_cents'] === 15525);
$check('invalid amount is rejected', $throws(static fn () => $prices->save(1, 7, ['branch_id' => 10, 'service_id' => (int) $service['id'], 'payer_class' => 'cash', 'amount' => '0'], null), 'invalid_amount'));
$check('unknown payer class is rejected', $throws(static fn () => $prices->save(1, 7, ['branch_id' => 10, 'service_id' => (int) $service['id'], 'payer_class' => 'package', 'amount' => '10'], null), 'invalid_payer'));
$check('price cannot use another company facility', $throws(static fn () => $prices->save(1, 7, ['branch_id' => 20, 'service_id' => (int) $service['id'], 'payer_class' => 'cash', 'amount' => '10'], null), 'facility_denied'));
$check('restricted administrator cannot price an unassigned facility', $throws(static fn () => $prices->save(1, 9, ['branch_id' => 11, 'service_id' => (int) $service['id'], 'payer_class' => 'cash', 'amount' => '10'], [10]), 'facility_denied'));
$check('restricted list hides the other facility', $prices->list(1, ['branch_id' => 11], [10]) === []);
$check('other company cannot resolve this price', $prices->resolve(2, 10, (int) $service['id'], 'cash') === null);

$catalog->setStatus(1, 7, (int) $service['id'], 'inactive');
$check('inactive service has no resolvable price', $prices->resolve(1, 10, (int) $service['id'], 'cash') === null);
$check('inactive service cannot receive a new price', $throws(static fn () => $prices->save(1, 7, ['branch_id' => 10, 'service_id' => (int) $service['id'], 'payer_class' => 'cash', 'amount' => '10'], null), 'service_denied'));
$catalog->setStatus(1, 7, (int) $service['id'], 'active');
$prices->setStatus(1, 7, (int) $cash['id'], 'inactive', null);
$check('inactive price is not resolved', $prices->resolve(1, 10, (int) $service['id'], 'cash') === null);

$catalogController = (string) file_get_contents($root . '/app/controllers/Company/HisServiceCatalogController.php');
$priceController = (string) file_get_contents($root . '/app/controllers/Company/HisPriceListController.php');
$check(
    'catalog and price writes commit with the HIS audit in one transaction',
    str_contains($catalogController, 'HisAuditedMutation::run')
    && str_contains($priceController, 'HisAuditedMutation::run')
    && str_contains($catalogController, 'catch (HisAuditFailure)')
    && str_contains($priceController, 'catch (HisAuditFailure)')
);

$goodAudit = new SensitiveAuditService($his);
$failingAudit = new SensitiveAuditService($erp);
$serviceCount = static fn (): int => (int) $his->query('SELECT COUNT(*) FROM his_service_catalog WHERE company_id = 1')->fetchColumn();
$priceCount = static fn (): int => (int) $his->query('SELECT COUNT(*) FROM his_price_list WHERE company_id = 1')->fetchColumn();
$auditCount = static fn (): int => (int) $his->query('SELECT COUNT(*) FROM his_sensitive_audit_log WHERE company_id = 1')->fetchColumn();
$findCode = static function (string $code) use ($his): ?array {
    $stmt = $his->prepare('SELECT id, name, status FROM his_service_catalog WHERE company_id = 1 AND code = :code LIMIT 1');
    $stmt->execute(['code' => $code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
};

$beforeServices = $serviceCount();
$beforeAudit = $auditCount();
$catalogAuditFailed = false;
try {
    HisAuditedMutation::run(
        $his,
        static fn (): array => $catalog->create(1, 7, ['code' => 'AUDITFAIL', 'name' => 'Audit fail']),
        static function () use ($failingAudit): void {
            $failingAudit->append(1, 7, 'his_service_catalog_created', 'his_service_catalog', '0');
        }
    );
} catch (HisAuditFailure) {
    $catalogAuditFailed = true;
}
$check(
    'failed catalog create audit leaves no undocumented service',
    $catalogAuditFailed && $findCode('AUDITFAIL') === null && $serviceCount() === $beforeServices && $auditCount() === $beforeAudit
);

$auditedService = HisAuditedMutation::run(
    $his,
    static fn (): array => $catalog->create(1, 7, ['code' => 'AUDITOK', 'name' => 'Audited service']),
    static function (array $row) use ($goodAudit): void {
        $goodAudit->append(1, 7, 'his_service_catalog_created', 'his_service_catalog', (string) $row['id'], null, 'sensitive', [
            'code' => $row['code'],
            'status' => $row['status'],
        ]);
    }
);
$check(
    'successful catalog create keeps the service and its audit row',
    ($auditedService['code'] ?? '') === 'AUDITOK'
    && $findCode('AUDITOK') !== null
    && $auditCount() === $beforeAudit + 1
    && $goodAudit->verifyChain(1)['ok'] === true
);

$beforeName = (string) ($catalog->find(1, (int) $auditedService['id'])['name'] ?? '');
$updateAuditFailed = false;
try {
    HisAuditedMutation::run(
        $his,
        static fn (): array => $catalog->update(1, 7, (int) $auditedService['id'], ['name' => 'Changed without audit']),
        static function () use ($failingAudit): void {
            $failingAudit->append(1, 7, 'his_service_catalog_updated', 'his_service_catalog', '0');
        }
    );
} catch (HisAuditFailure) {
    $updateAuditFailed = true;
}
$check(
    'failed catalog update audit restores the previous name',
    $updateAuditFailed && (string) ($catalog->find(1, (int) $auditedService['id'])['name'] ?? '') === $beforeName
);

$statusAuditFailed = false;
try {
    HisAuditedMutation::run(
        $his,
        static fn (): array => $catalog->setStatus(1, 7, (int) $auditedService['id'], 'inactive'),
        static function () use ($failingAudit): void {
            $failingAudit->append(1, 7, 'his_service_catalog_deactivated', 'his_service_catalog', '0');
        }
    );
} catch (HisAuditFailure) {
    $statusAuditFailed = true;
}
$check(
    'failed catalog status audit keeps the service active',
    $statusAuditFailed && (string) ($catalog->find(1, (int) $auditedService['id'])['status'] ?? '') === 'active'
);

$beforePrices = $priceCount();
$priceAuditFailed = false;
try {
    HisAuditedMutation::run(
        $his,
        static fn (): array => $prices->save(1, 7, [
            'branch_id' => 10,
            'service_id' => (int) $auditedService['id'],
            'payer_class' => 'cash',
            'amount' => '77.00',
        ], null),
        static function () use ($failingAudit): void {
            $failingAudit->append(1, 7, 'his_price_list_saved', 'his_price_list', '0', 10);
        }
    );
} catch (HisAuditFailure) {
    $priceAuditFailed = true;
}
$check(
    'failed price save audit leaves no undocumented price',
    $priceAuditFailed && $priceCount() === $beforePrices && $prices->resolve(1, 10, (int) $auditedService['id'], 'cash') === null
);

$auditedPrice = HisAuditedMutation::run(
    $his,
    static fn (): array => $prices->save(1, 7, [
        'branch_id' => 10,
        'service_id' => (int) $auditedService['id'],
        'payer_class' => 'cash',
        'amount' => '77.00',
    ], null),
    static function (array $row) use ($goodAudit): void {
        $goodAudit->append(1, 7, 'his_price_list_saved', 'his_price_list', (string) $row['id'], (int) $row['branch_id'], 'sensitive', [
            'service_id' => $row['service_id'],
            'payer_class' => $row['payer_class'],
            'amount_cents' => $row['amount_cents'],
            'status' => $row['status'],
        ]);
    }
);
$check(
    'successful price save keeps the price and its audit row',
    (int) ($auditedPrice['amount_cents'] ?? 0) === 7700
    && $prices->resolve(1, 10, (int) $auditedService['id'], 'cash') !== null
    && $goodAudit->verifyChain(1)['ok'] === true
);

$priceUpdateFailed = false;
try {
    HisAuditedMutation::run(
        $his,
        static fn (): array => $prices->save(1, 7, [
            'branch_id' => 10,
            'service_id' => (int) $auditedService['id'],
            'payer_class' => 'cash',
            'amount' => '88.00',
        ], null),
        static function () use ($failingAudit): void {
            $failingAudit->append(1, 7, 'his_price_list_saved', 'his_price_list', '0', 10);
        }
    );
} catch (HisAuditFailure) {
    $priceUpdateFailed = true;
}
$keptPrice = $prices->find(1, (int) $auditedPrice['id'], null);
$check(
    'failed price update audit restores the previous amount',
    $priceUpdateFailed && is_array($keptPrice) && (int) $keptPrice['amount_cents'] === 7700
);

$priceStatusFailed = false;
try {
    HisAuditedMutation::run(
        $his,
        static fn (): array => $prices->setStatus(1, 7, (int) $auditedPrice['id'], 'inactive', null),
        static function () use ($failingAudit): void {
            $failingAudit->append(1, 7, 'his_price_list_deactivated', 'his_price_list', '0', 10);
        }
    );
} catch (HisAuditFailure) {
    $priceStatusFailed = true;
}
$keptStatus = $prices->find(1, (int) $auditedPrice['id'], null);
$check(
    'failed price status audit keeps the price active',
    $priceStatusFailed && is_array($keptStatus) && (string) $keptStatus['status'] === 'active'
);

$check('no ERP invoice was created', (int) $erp->query('SELECT COUNT(*) FROM rateb_invoices')->fetchColumn() === 0);
$check('Arabic and English catalog strings exist', str_contains((string) file_get_contents($root . '/config/lang/ar.php'), 'his_catalog_intro') && str_contains((string) file_get_contents($root . '/config/lang/en.php'), 'his_price_intro'));

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
