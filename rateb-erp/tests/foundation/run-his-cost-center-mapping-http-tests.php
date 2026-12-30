<?php
declare(strict_types=1);

/**
 * Direct HTTP checks for cost-center mapping authorization.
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
$erpDb = (string) (getenv('HIS_MAP_HTTP_ERP_DB') ?: 'rateb_test_ccmap_http_erp');
$hisDb = (string) (getenv('HIS_MAP_HTTP_HIS_DB') ?: 'rateb_test_ccmap_http_his');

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
INSERT INTO rateb_companies VALUES (1,'Synthetic Hospital A','syn-a','active'),(2,'Synthetic Clinic B','syn-b','active'),(3,'Synthetic Clinic C','syn-c','active');
INSERT INTO rateb_branches VALUES (10,1,'A Main','A-MAIN','active'),(11,1,'A North','A-NORTH','active'),(20,2,'B Main','B-MAIN','active'),(30,3,'C Main','C-MAIN','active'),(31,3,'C Closed','C-CLOSED','inactive');
INSERT INTO rateb_users VALUES
 (4,NULL,'Platform Admin','platform@test.invalid',1,'active'),
 (7,1,'Accountant A','acct@test.invalid',0,'active'),
 (8,1,'Viewer A','view@test.invalid',0,'active'),
 (11,2,'Accountant B','acctb@test.invalid',0,'active'),
 (13,3,'Accountant C','acctc@test.invalid',0,'active');
INSERT INTO rateb_hr_departments VALUES (1,1,'Internal Medicine','IM','active'),(3,2,'General Practice','GP','active'),(5,3,'Family Medicine','FM','active');
INSERT INTO rateb_cost_centers (id, company_id, branch_id, code, name, name_ar, is_active, deleted_at) VALUES
 (100,1,10,'CC-A','Main clinic cost','تكلفة العيادة',1,NULL),
 (101,1,NULL,'CC-A-ALL','A company-wide cost','تكلفة أ العامة',1,NULL),
 (102,1,11,'CC-A-NORTH','A north cost','تكلفة أ الشمال',1,NULL),
 (200,2,20,'CC-B','Clinic B cost','تكلفة ب',1,NULL),
 (300,3,10,'CC-C-FOREIGN','C cost on A facility','تكلفة ج على منشأة أ',1,NULL),
 (301,3,30,'CC-C-OFF','C deactivated cost','تكلفة ج موقوفة',0,NULL),
 (302,3,30,'CC-C-DEL','C deleted cost','تكلفة ج محذوفة',1,'2026-01-01 00:00:00'),
 (303,3,31,'CC-C-CLOSED','C closed facility cost','تكلفة ج منشأة مغلقة',1,NULL);
SQL);
$erp->exec('ALTER TABLE rateb_companies ADD COLUMN modules TEXT NULL');
$erp->exec('UPDATE rateb_companies SET modules = \'["his"]\'');
$erp->exec((string) file_get_contents($root . '/migrations/300_his_cost_center_mapping.sql'));
$erp->exec("INSERT INTO rateb_permissions (name, slug, module, description) VALUES
 ('View Accounting','accounting.view','accounting','View accounting'),
 ('Manage Accounting','accounting.manage','accounting','Manage accounting')");
$erp->exec("INSERT INTO rateb_roles (id, company_id, name, slug) VALUES (1,1,'acct-a','acct-a'),(2,1,'view-a','view-a'),(3,2,'acct-b','acct-b'),(4,3,'acct-c','acct-c')");
$erp->exec('INSERT INTO rateb_user_roles VALUES (7,1),(8,2),(11,3),(13,4)');
$viewPerm = (int) $erp->query("SELECT id FROM rateb_permissions WHERE slug = 'accounting.view'")->fetchColumn();
$managePerm = (int) $erp->query("SELECT id FROM rateb_permissions WHERE slug = 'accounting.manage'")->fetchColumn();
$erp->exec("INSERT INTO rateb_role_permissions VALUES (1, {$viewPerm}), (1, {$managePerm}), (2, {$viewPerm}), (3, {$viewPerm}), (3, {$managePerm}), (4, {$viewPerm}), (4, {$managePerm})");

$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (2, 20, 'department', 3, 'DEP-C')"
);
$deptA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-A'")->fetchColumn();
$deptC = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-C'")->fetchColumn();
$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, code, name, status)
     VALUES (1, 10, {$deptA}, 'clinic', 'CL-A', 'Clinic A', 'active')"
);
$clinicA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'CL-A'")->fetchColumn();
$his->exec("INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code) VALUES (3, 30, 'department', 5, 'DEP-C3')");
$deptC3 = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-C3'")->fetchColumn();
$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, parent_id, unit_type, code, name, status)
     VALUES (3, 30, {$deptC3}, 'clinic', 'CL-C', 'Clinic C', 'active')"
);
$clinicC = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'CL-C'")->fetchColumn();
$erp->exec(
    "INSERT INTO rateb_his_cost_center_maps (company_id, branch_id, facility_id, org_unit_id, cost_center_id, status)
     VALUES (1, 10, 10, {$deptA}, 100, 'active')"
);
$mapA = (int) $erp->query('SELECT id FROM rateb_his_cost_center_maps WHERE company_id = 1')->fetchColumn();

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
$descriptor = [1 => ['file', '/tmp/his-ccmap-http-server.log', 'w'], 2 => ['file', '/tmp/his-ccmap-http-server.log', 'a']];
$processEnv = $env;
$processEnv['PATH'] = (string) (getenv('PATH') ?: '/usr/bin:/bin');
$process = proc_open($cmd, $descriptor, $pipes, $root, $processEnv);
if (!is_resource($process)) {
    fwrite(STDERR, "Unable to start mapping HTTP server\n");
    exit(1);
}

$base = 'http://' . $listen;
$ready = false;
for ($i = 0; $i < 40; $i++) {
    $ch = curl_init($base . '/admin/his/cost-center-mapping');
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
$check('mapping HTTP server accepts loopback requests', $ready && !empty($status['running']));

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
$mapCount = static function () use ($erp): int {
    return (int) $erp->query('SELECT COUNT(*) FROM rateb_his_cost_center_maps')->fetchColumn();
};

$guest = $request('GET', '/admin/his/cost-center-mapping?company_id=1');
$check('guest HTTP read is rejected', $guest['status'] === 404 && !str_contains($guest['body'], 'Main clinic cost'));
$guestWrite = $request('POST', '/admin/his/cost-center-mapping/save', [
    'company_id' => 1,
    'branch_id' => 10,
    'org_unit_id' => $deptA,
    'cost_center_id' => 100,
]);
$check('guest HTTP write is rejected', $guestWrite['status'] === 404 && $mapCount() === 1);

$csrf = $login(4);
$selector = $request('GET', '/admin/his/cost-center-mapping');
$check('platform Super Admin HTTP page lists companies', $selector['status'] === 200 && str_contains($selector['body'], 'Synthetic Hospital A') && str_contains($selector['body'], 'Synthetic Clinic B') && str_contains($selector['body'], 'name="company_id"'));
$check('platform Super Admin selector does not dump tenant mappings', !str_contains($selector['body'], 'تكلفة العيادة') && !str_contains($selector['body'], 'تكلفة ب'));
$companyA = $request('GET', '/admin/his/cost-center-mapping?company_id=1');
$check('platform Super Admin HTTP read shows company A mapping', $companyA['status'] === 200 && str_contains($companyA['body'], 'تكلفة العيادة') && str_contains($companyA['body'], 'A Main') && str_contains($companyA['body'], 'A North') && !str_contains($companyA['body'], 'تكلفة ب') && !str_contains($companyA['body'], 'B Main'));
$check('mapping page loads units from the selected facility endpoint', str_contains($companyA['body'], 'his-cc-map-facility') && str_contains($companyA['body'], 'cost-center-mapping/units'));
$unitsA = $request('GET', '/admin/his/cost-center-mapping/units?company_id=1&branch_id=10');
$unitsAJson = json_decode($unitsA['body'], true);
$unitIdsA = array_map(static fn (array $unit): int => (int) ($unit['id'] ?? 0), is_array($unitsAJson['units'] ?? null) ? $unitsAJson['units'] : []);
$check('platform Super Admin loads company A facility units', $unitsA['status'] === 200 && is_array($unitsAJson) && ($unitsAJson['ok'] ?? false) === true && (int) ($unitsAJson['company_id'] ?? 0) === 1 && (int) ($unitsAJson['branch_id'] ?? 0) === 10 && in_array($deptA, $unitIdsA, true) && in_array($clinicA, $unitIdsA, true));
preg_match('/data-units-url="([^"]*)"/', $companyA['body'], $unitsUrlMatch);
$renderedUnitsUrl = html_entity_decode((string) ($unitsUrlMatch[1] ?? ''), ENT_QUOTES, 'UTF-8');
$check('platform Super Admin units URL already includes the selected company', str_contains($renderedUnitsUrl, 'company_id=1'));
$joinedUnitsUrl = $renderedUnitsUrl . (str_contains($renderedUnitsUrl, '?') ? '&' : '?') . 'branch_id=10';
$joinedQuery = (string) parse_url($joinedUnitsUrl, PHP_URL_QUERY);
parse_str($joinedQuery, $joinedParams);
$check('facility change request keeps company_id and branch_id', (string) ($joinedParams['company_id'] ?? '') === '1' && (string) ($joinedParams['branch_id'] ?? '') === '10');
$joinedUnits = $request('GET', '/admin/his/cost-center-mapping/units?' . $joinedQuery);
$joinedUnitsJson = json_decode($joinedUnits['body'], true);
$joinedIds = array_map(static fn (array $unit): int => (int) ($unit['id'] ?? 0), is_array($joinedUnitsJson['units'] ?? null) ? $joinedUnitsJson['units'] : []);
$check('facility change request returns the saved department and clinic', $joinedUnits['status'] === 200 && is_array($joinedUnitsJson) && ($joinedUnitsJson['ok'] ?? false) === true && in_array($deptA, $joinedIds, true) && in_array($clinicA, $joinedIds, true));
$brokenJoin = $request('GET', '/admin/his/cost-center-mapping/units?company_id=1?branch_id=10&company_id=1');
$check('a second question mark drops branch_id and the units endpoint rejects the request', $brokenJoin['status'] === 404);
$check('mapping page still renders company A cost centers independently of the units request', str_contains($companyA['body'], 'تكلفة العيادة') || str_contains($companyA['body'], 'Main clinic cost'));
$check('platform Super Admin company with cost centers hides the cost-center empty state', str_contains($companyA['body'], 'value="100"') && str_contains($companyA['body'], 'id="his-cc-map-cost-center-empty" hidden'));
$check('cost-center options carry their facility for every branch of the company', str_contains($companyA['body'], 'value="100" data-branch-id="10"') && str_contains($companyA['body'], 'value="101" data-branch-id="0"') && str_contains($companyA['body'], 'value="102" data-branch-id="11"'));
$check('without a facility every company cost center is selectable', !str_contains($companyA['body'], 'data-branch-id="10" hidden') && !str_contains($companyA['body'], 'data-branch-id="11" hidden'));
$check('facility change filters cost centers to company-wide and that facility', str_contains($companyA['body'], 'filterCenters(branchId)') && str_contains($companyA['body'], "owner === '0' || owner === String(branchId)"));
$companyAMain = $request('GET', '/admin/his/cost-center-mapping?company_id=1&branch_id=10');
$check('main facility lists its own and company-wide cost centers only', str_contains($companyAMain['body'], 'value="100" data-branch-id="10">') && str_contains($companyAMain['body'], 'value="101" data-branch-id="0">') && str_contains($companyAMain['body'], 'value="102" data-branch-id="11" hidden disabled'));
$northCc = $request('GET', '/admin/his/cost-center-mapping?company_id=1&branch_id=11');
$check('second facility lists its own and company-wide cost centers only', str_contains($northCc['body'], 'value="102" data-branch-id="11">') && str_contains($northCc['body'], 'value="101" data-branch-id="0">') && str_contains($northCc['body'], 'value="100" data-branch-id="10" hidden disabled') && str_contains($northCc['body'], 'id="his-cc-map-cost-center-empty" hidden'));
$check('platform Super Admin company A does not list another company cost center on its facility', !str_contains($companyA['body'], 'CC-C-FOREIGN') && !str_contains($companyA['body'], 'value="300"'));
$companyC = $request('GET', '/admin/his/cost-center-mapping?company_id=3');
$check('platform Super Admin opens a company whose cost centers are all unusable', $companyC['status'] === 200 && str_contains($companyC['body'], 'C Main'));
$check('platform Super Admin cost-center list excludes foreign-facility, deactivated, deleted, and closed-facility rows', !str_contains($companyC['body'], 'CC-C-FOREIGN') && !str_contains($companyC['body'], 'CC-C-OFF') && !str_contains($companyC['body'], 'CC-C-DEL') && !str_contains($companyC['body'], 'CC-C-CLOSED'));
preg_match('/id="his-cc-map-cost-center-setup-link" href="([^"]*)"/', $companyC['body'], $ccSetupMatch);
$ccSetupUrl = html_entity_decode((string) ($ccSetupMatch[1] ?? ''), ENT_QUOTES, 'UTF-8');
parse_str((string) parse_url($ccSetupUrl, PHP_URL_QUERY), $ccSetupParams);
$check('platform Super Admin empty cost-center state links to cost centers for the selected company', str_contains($companyC['body'], 'id="his-cc-map-cost-center-empty">') && str_contains((string) parse_url($ccSetupUrl, PHP_URL_PATH), 'cost-centers') && (string) ($ccSetupParams['company_id'] ?? '') === '3' && substr_count($ccSetupUrl, 'company_id=') === 1);
$cantUseForeign = $request('POST', '/admin/his/cost-center-mapping/save', [
    '_csrf' => $csrf,
    'company_id' => 3,
    'branch_id' => 30,
    'org_unit_id' => $clinicC,
    'cost_center_id' => 300,
]);
$check('platform Super Admin cannot map a cost center linked to another company facility', $cantUseForeign['status'] === 302 && str_contains($cantUseForeign['headers'], 'error=') && $mapCount() === 1);
$emptyNorth = $request('GET', '/admin/accounting/cost-center-mapping/units?company_id=1&branch_id=11');
$emptyNorthJson = json_decode($emptyNorth['body'], true);
$check('empty facility returns no organizational units', $emptyNorth['status'] === 200 && is_array($emptyNorthJson) && ($emptyNorthJson['units'] ?? null) === []);
$foreignUnits = $request('GET', '/admin/his/cost-center-mapping/units?company_id=1&branch_id=20');
$check('platform Super Admin cannot load another company facility units', $foreignUnits['status'] === 404);
$companyANorth = $request('GET', '/admin/his/cost-center-mapping?company_id=1&branch_id=11');
$check('empty facility shows the organizational-unit setup guidance', $companyANorth['status'] === 200 && str_contains($companyANorth['body'], 'id="his-cc-map-unit-empty"') && !str_contains($companyANorth['body'], 'id="his-cc-map-unit-empty" hidden') && str_contains($companyANorth['body'], 'his/facility'));
$companyB = $request('GET', '/admin/accounting/cost-center-mapping?company_id=2');
$check('platform Super Admin HTTP read shows company B facilities and cost centers', $companyB['status'] === 200 && str_contains($companyB['body'], 'B Main') && str_contains($companyB['body'], 'تكلفة ب') && !str_contains($companyB['body'], 'تكلفة العيادة') && !str_contains($companyB['body'], 'A Main'));
$created = $request('POST', '/admin/his/cost-center-mapping/save', [
    '_csrf' => $csrf,
    'company_id' => 2,
    'branch_id' => 20,
    'org_unit_id' => $deptC,
    'cost_center_id' => 200,
]);
$mapB = (int) $erp->query('SELECT id FROM rateb_his_cost_center_maps WHERE company_id = 2')->fetchColumn();
$check('platform Super Admin HTTP create writes the selected company', $created['status'] === 302 && $mapB > 0 && str_contains($created['headers'], 'company_id=2'));
$updated = $request('POST', '/admin/accounting/cost-center-mapping/save', [
    '_csrf' => $csrf,
    'company_id' => 2,
    'id' => $mapB,
    'branch_id' => 20,
    'facility_id' => 20,
    'org_unit_id' => $deptC,
    'cost_center_id' => 200,
]);
$check('platform Super Admin HTTP edit stays on the selected company', $updated['status'] === 302 && (int) $erp->query('SELECT company_id FROM rateb_his_cost_center_maps WHERE id = ' . $mapB)->fetchColumn() === 2);
$deactivated = $request('POST', '/admin/his/cost-center-mapping/status', [
    '_csrf' => $csrf,
    'company_id' => 2,
    'id' => $mapB,
    'status' => 'inactive',
]);
$check('platform Super Admin HTTP deactivate uses the selected company', $deactivated['status'] === 302 && (string) $erp->query('SELECT status FROM rateb_his_cost_center_maps WHERE id = ' . $mapB)->fetchColumn() === 'inactive');
$activated = $request('POST', '/admin/his/cost-center-mapping/status', [
    '_csrf' => $csrf,
    'company_id' => 2,
    'id' => $mapB,
    'status' => 'active',
]);
$check('platform Super Admin HTTP activate uses the selected company', $activated['status'] === 302 && (string) $erp->query('SELECT status FROM rateb_his_cost_center_maps WHERE id = ' . $mapB)->fetchColumn() === 'active');
$crossWrite = $request('POST', '/admin/his/cost-center-mapping/save', [
    '_csrf' => $csrf,
    'company_id' => 1,
    'branch_id' => 20,
    'org_unit_id' => $deptC,
    'cost_center_id' => 200,
]);
$check('platform Super Admin cannot attach another company facility to the selected company', $crossWrite['status'] === 302 && str_contains($crossWrite['headers'], 'error=') && $mapCount() === 2);
$missingCompany = $request('POST', '/admin/his/cost-center-mapping/save', [
    '_csrf' => $csrf,
    'branch_id' => 10,
    'org_unit_id' => $deptA,
    'cost_center_id' => 100,
]);
$check('platform Super Admin HTTP write without company_id is rejected', $missingCompany['status'] === 404 && $mapCount() === 2);

$csrfA = $login(7);
$own = $request('GET', '/admin/his/cost-center-mapping');
$check('tenant accountant HTTP read shows only the authorized company', $own['status'] === 200 && str_contains($own['body'], 'تكلفة العيادة') && !str_contains($own['body'], 'تكلفة ب') && !str_contains($own['body'], 'Synthetic Clinic B') && !str_contains($own['body'], 'his-cc-map-company'));
$tenantUnits = $request('GET', '/admin/his/cost-center-mapping/units?branch_id=10');
$tenantUnitsJson = json_decode($tenantUnits['body'], true);
$tenantUnitIds = array_map(static fn (array $unit): int => (int) ($unit['id'] ?? 0), is_array($tenantUnitsJson['units'] ?? null) ? $tenantUnitsJson['units'] : []);
$check('tenant accountant loads own facility units', $tenantUnits['status'] === 200 && is_array($tenantUnitsJson) && (int) ($tenantUnitsJson['company_id'] ?? 0) === 1 && in_array($deptA, $tenantUnitIds, true) && in_array($clinicA, $tenantUnitIds, true));
$tenantForeignUnits = $request('GET', '/admin/his/cost-center-mapping/units?company_id=2&branch_id=20');
$check('tenant accountant cannot load another company units', $tenantForeignUnits['status'] === 404);
$tenantForeignBranch = $request('GET', '/admin/accounting/cost-center-mapping/units?branch_id=20');
$check('tenant accountant cannot load another company facility by branch id', $tenantForeignBranch['status'] === 404);
$foreignGet = $request('GET', '/admin/his/cost-center-mapping?company_id=2');
$check('tenant accountant HTTP cross-tenant read is rejected', $foreignGet['status'] === 404 && !str_contains($foreignGet['body'], 'Clinic B cost'));
$foreignSave = $request('POST', '/admin/accounting/cost-center-mapping/save', [
    '_csrf' => $csrfA,
    'company_id' => 2,
    'branch_id' => 20,
    'org_unit_id' => $deptC,
    'cost_center_id' => 200,
]);
$check('tenant accountant HTTP cross-tenant write is rejected', $foreignSave['status'] === 404 && $mapCount() === 2);
$foreignStatus = $request('POST', '/admin/his/cost-center-mapping/status', [
    '_csrf' => $csrfA,
    'company_id' => 1,
    'id' => $mapB,
    'status' => 'inactive',
]);
$check('tenant accountant cannot change another company mapping by id', $foreignStatus['status'] === 302 && (string) $erp->query('SELECT status FROM rateb_his_cost_center_maps WHERE id = ' . $mapB)->fetchColumn() === 'active');
$ownEdit = $request('GET', '/admin/his/cost-center-mapping?id=' . $mapA);
$check('tenant accountant HTTP edit stays on the own mapping', $ownEdit['status'] === 200 && str_contains($ownEdit['body'], 'تكلفة العيادة'));

$csrfView = $login(8);
$viewer = $request('GET', '/admin/his/cost-center-mapping');
$check('tenant viewer HTTP read shows own company mappings', $viewer['status'] === 200 && str_contains($viewer['body'], 'تكلفة العيادة') && !str_contains($viewer['body'], 'تكلفة ب'));
$viewerWrite = $request('POST', '/admin/his/cost-center-mapping/save', [
    '_csrf' => $csrfView,
    'company_id' => 1,
    'id' => $mapA,
    'branch_id' => 10,
    'org_unit_id' => $deptA,
    'cost_center_id' => 100,
]);
$check('tenant viewer HTTP write is rejected', $viewerWrite['status'] === 404);

$csrfB = $login(11);
$other = $request('GET', '/admin/his/cost-center-mapping');
$check('other tenant accountant HTTP read stays inside company B', $other['status'] === 200 && str_contains($other['body'], 'تكلفة ب') && !str_contains($other['body'], 'تكلفة العيادة'));
$check('tenant with cost centers hides the cost-center empty state', str_contains($other['body'], 'id="his-cc-map-cost-center-empty" hidden'));
$check('tenant never sees another company cost centers', !str_contains($other['body'], 'CC-A') && !str_contains($other['body'], 'CC-C-') && !str_contains($other['body'], 'CC-NEW'));

$login(13);
$tenantC = $request('GET', '/admin/his/cost-center-mapping');
$check('tenant without usable cost centers sees the cost-center empty state', $tenantC['status'] === 200 && str_contains($tenantC['body'], 'C Main') && str_contains($tenantC['body'], 'id="his-cc-map-cost-center-empty">') && str_contains($tenantC['body'], 'cost-centers'));
$check('tenant cost-center list excludes foreign-facility, deactivated, deleted, and closed-facility rows', !str_contains($tenantC['body'], 'CC-C-') && !str_contains($tenantC['body'], 'تكلفة العيادة') && !str_contains($tenantC['body'], 'his-cc-map-company'));
$erp->exec("INSERT INTO rateb_companies (id, name, slug, status, modules) VALUES (5,'Synthetic New Clinic','syn-new','active','[\"his\"]')");
$erp->exec("INSERT INTO rateb_branches VALUES (50,5,'New Main','NEW-MAIN','active'),(51,5,'New East','NEW-EAST','active')");
$erp->exec("INSERT INTO rateb_hr_departments VALUES (7,5,'Pediatrics','PED','active')");
$his->exec("INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code) VALUES (5, 51, 'department', 7, 'DEP-NEW')");
$deptNew = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-NEW'")->fetchColumn();
$csrf = $login(4);
$newSelector = $request('GET', '/admin/his/cost-center-mapping');
$check('newly created company appears for Platform Super Admin', str_contains($newSelector['body'], 'Synthetic New Clinic'));
$newEmpty = $request('GET', '/admin/his/cost-center-mapping?company_id=5');
$check('newly created company starts with no cost centers and shows the empty state', $newEmpty['status'] === 200 && str_contains($newEmpty['body'], 'New Main') && str_contains($newEmpty['body'], 'New East') && str_contains($newEmpty['body'], 'id="his-cc-map-cost-center-empty">') && !str_contains($newEmpty['body'], 'data-branch-id='));
$check('no cost center was fabricated for the new company', (int) $erp->query('SELECT COUNT(*) FROM rateb_cost_centers WHERE company_id = 5')->fetchColumn() === 0);
$newBranch = \Rateb\App\Services\CostCenterOwnership::branchForCompany($erp, 5, 51);
$erp->exec("INSERT INTO rateb_cost_centers (id, company_id, branch_id, code, name, name_ar, is_active) VALUES (500, 5, {$newBranch}, 'CC-NEW', 'New east cost', 'تكلفة الشرق', 1)");
$newEast = $request('GET', '/admin/his/cost-center-mapping?company_id=5&branch_id=51');
$check('cost center created for the new company second facility is listed there', $newBranch === 51 && str_contains($newEast['body'], 'value="500" data-branch-id="51">') && str_contains($newEast['body'], 'id="his-cc-map-cost-center-empty" hidden'));
$newMain = $request('GET', '/admin/his/cost-center-mapping?company_id=5&branch_id=50');
$check('new company main facility does not offer the second facility cost center', str_contains($newMain['body'], 'value="500" data-branch-id="51" hidden disabled') && str_contains($newMain['body'], 'id="his-cc-map-cost-center-empty">'));
$newSave = $request('POST', '/admin/his/cost-center-mapping/save', [
    '_csrf' => $csrf,
    'company_id' => 5,
    'branch_id' => 51,
    'org_unit_id' => $deptNew,
    'cost_center_id' => 500,
]);
$check('Platform Super Admin maps the new company facility unit to its cost center', $newSave['status'] === 302 && !str_contains($newSave['headers'], 'error=') && (int) $erp->query('SELECT COUNT(*) FROM rateb_his_cost_center_maps WHERE company_id = 5 AND branch_id = 51 AND cost_center_id = 500')->fetchColumn() === 1);
$check('existing mappings of other companies are preserved', (int) $erp->query('SELECT COUNT(*) FROM rateb_his_cost_center_maps WHERE company_id IN (1, 2)')->fetchColumn() === 2 && (int) $erp->query('SELECT cost_center_id FROM rateb_his_cost_center_maps WHERE id = ' . $mapA)->fetchColumn() === 100);
$check('existing cost centers are preserved', (int) $erp->query('SELECT COUNT(*) FROM rateb_cost_centers WHERE company_id IN (1, 2, 3)')->fetchColumn() === 8);
$login(7);
$tenantAfterNew = $request('GET', '/admin/his/cost-center-mapping');
$tenantNewUnits = $request('GET', '/admin/his/cost-center-mapping/units?branch_id=51');
$check('tenant cannot see or load the new company cost centers or facilities', !str_contains($tenantAfterNew['body'], 'CC-NEW') && !str_contains($tenantAfterNew['body'], 'New East') && $tenantNewUnits['status'] === 404);
$org = new \Rateb\App\Foundation\OrganizationStructureService($erp, $his);
$labA = $org->createLocation(1, 10, $deptA, 'laboratory', 'LAB-A', 'Main laboratory', 'المختبر الرئيسي', 7);
$radA = $org->createLocation(1, 10, $deptA, 'radiology', 'RAD-A', 'Main radiology', 'الأشعة الرئيسية', 7);
$specialized = [$labA => 'المختبر الرئيسي', $radA => 'الأشعة الرئيسية'];
$csrfA = $login(7);
$specialUnits = json_decode($request('GET', '/admin/his/cost-center-mapping/units?branch_id=10')['body'], true);
$specialLabels = array_column(is_array($specialUnits['units'] ?? null) ? $specialUnits['units'] : [], 'label', 'id');
$specialMaps = [];
foreach ($specialized as $unitId => $arabicName) {
    $check("{$arabicName} is offered with its Arabic name", ($specialLabels[$unitId] ?? '') === $arabicName);
    $saved = $request('POST', '/admin/his/cost-center-mapping/save', [
        '_csrf' => $csrfA, 'company_id' => 1, 'branch_id' => 10, 'org_unit_id' => $unitId, 'cost_center_id' => 100,
    ]);
    $mapId = (int) $erp->query('SELECT id FROM rateb_his_cost_center_maps WHERE company_id = 1 AND org_unit_id = ' . $unitId)->fetchColumn();
    $specialMaps[$unitId] = $mapId;
    $list = $request('GET', '/admin/his/cost-center-mapping?branch_id=10');
    $check("{$arabicName} mapping is saved and listed", $saved['status'] === 302 && str_contains($saved['headers'], 'saved=1') && $mapId > 0 && str_contains($list['body'], '<td>' . $arabicName . '</td>'));
    $edited = $request('POST', '/admin/accounting/cost-center-mapping/save', [
        '_csrf' => $csrfA, 'company_id' => 1, 'id' => $mapId, 'branch_id' => 10, 'facility_id' => 10, 'org_unit_id' => $unitId, 'cost_center_id' => 101,
    ]);
    $check("{$arabicName} mapping is edited", str_contains($edited['headers'], 'saved=1') && (int) $erp->query('SELECT cost_center_id FROM rateb_his_cost_center_maps WHERE id = ' . $mapId)->fetchColumn() === 101);
    $request('POST', '/admin/his/cost-center-mapping/status', ['_csrf' => $csrfA, 'company_id' => 1, 'id' => $mapId, 'status' => 'inactive']);
    $off = (string) $erp->query('SELECT status FROM rateb_his_cost_center_maps WHERE id = ' . $mapId)->fetchColumn();
    $on = $request('POST', '/admin/his/cost-center-mapping/status', ['_csrf' => $csrfA, 'company_id' => 1, 'id' => $mapId, 'status' => 'active']);
    $check("{$arabicName} mapping is deactivated and reactivated", $off === 'inactive' && str_contains($on['headers'], 'saved=1') && (string) $erp->query('SELECT status FROM rateb_his_cost_center_maps WHERE id = ' . $mapId)->fetchColumn() === 'active');
}
$labMap = $specialMaps[$labA];
$wrongFacility = $request('POST', '/admin/his/cost-center-mapping/save', [
    '_csrf' => $csrfA, 'company_id' => 1, 'branch_id' => 11, 'org_unit_id' => $labA, 'cost_center_id' => 102,
]);
$check('laboratory cannot be mapped under another facility', str_contains($wrongFacility['headers'], 'error=unit_denied'));
$org->setUnitStatus(1, $radA, 'inactive');
$staleEdit = $request('GET', '/admin/his/cost-center-mapping?id=' . $specialMaps[$radA]);
preg_match('/id="his-cc-map-edit-unit"[^>]*>(.*?)<\/select>/s', $staleEdit['body'], $staleSelect);
$check('edit form does not silently pick another unit when the mapped unit is inactive', isset($staleSelect[1]) && str_contains($staleSelect[1], '<option value="">') && !str_contains($staleSelect[1], ' selected'));
$org->setUnitStatus(1, $radA, 'active');

$csrfView = $login(8);
$viewerStatus = $request('POST', '/admin/his/cost-center-mapping/status', ['_csrf' => $csrfView, 'company_id' => 1, 'id' => $labMap, 'status' => 'inactive']);
$csrfB = $login(11);
$foreignLab = $request('POST', '/admin/his/cost-center-mapping/save', ['_csrf' => $csrfB, 'company_id' => 2, 'branch_id' => 20, 'org_unit_id' => $labA, 'cost_center_id' => 200]);
$foreignLabEdit = $request('POST', '/admin/his/cost-center-mapping/save', ['_csrf' => $csrfB, 'company_id' => 2, 'id' => $labMap, 'branch_id' => 20, 'org_unit_id' => $deptC, 'cost_center_id' => 200]);
$check('viewer and other company cannot change the laboratory mapping', $viewerStatus['status'] === 404 && str_contains($foreignLab['headers'], 'error=unit_denied') && str_contains($foreignLabEdit['headers'], 'error=mapping_denied') && (int) $erp->query('SELECT cost_center_id FROM rateb_his_cost_center_maps WHERE id = ' . $labMap)->fetchColumn() === 101);

$erp->exec('INSERT INTO rateb_user_branches VALUES (7, 11)');
$csrfA = $login(7);
$restricted = $request('GET', '/admin/his/cost-center-mapping');
$restrictedUnits = $request('GET', '/admin/his/cost-center-mapping/units?branch_id=10');
$restrictedStatus = $request('POST', '/admin/his/cost-center-mapping/status', ['_csrf' => $csrfA, 'company_id' => 1, 'id' => $labMap, 'status' => 'inactive']);
$check('facility-restricted accountant cannot see or change another facility laboratory mapping', $restricted['status'] === 200 && !str_contains($restricted['body'], 'المختبر الرئيسي') && $restrictedUnits['status'] === 404 && str_contains($restrictedStatus['headers'], 'error=mapping_denied'));
$erp->exec('DELETE FROM rateb_user_branches WHERE user_id = 7');

$login(4);
$platformList = $request('GET', '/admin/his/cost-center-mapping?company_id=1');
preg_match_all('/<a href="([^"]*cost-center-mapping[^"]*)"/', $platformList['body'], $editLinks);
$editHref = '';
foreach ($editLinks[1] as $href) {
    $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
    parse_str((string) parse_url($href, PHP_URL_QUERY), $params);
    if ((int) ($params['id'] ?? 0) === $labMap && (string) ($params['company_id'] ?? '') === '1' && substr_count($href, '?') === 1) {
        $editHref = $href;
    }
}
$platformEdit = $editHref !== '' ? $request('GET', '/admin/his/cost-center-mapping?' . parse_url($editHref, PHP_URL_QUERY)) : ['status' => 0, 'body' => ''];
$check('platform Super Admin edit link opens the laboratory mapping and its status action', $platformEdit['status'] === 200 && str_contains($platformEdit['body'], '<option value="' . $labA . '" selected>المختبر الرئيسي</option>') && str_contains($platformEdit['body'], 'cost-center-mapping/status'));
preg_match('/^Location: (.*)$/mi', $created['headers'], $createdLocation);
$check('platform Super Admin save redirect carries company_id once', substr_count((string) ($createdLocation[1] ?? ''), 'company_id=') === 1);
$check('tenant viewer is not offered mapping edit links', !str_contains($viewer['body'], 'id=' . $mapA . '"'));
$check('clinical charts stay closed during mapping HTTP checks', HisAccess::clinicalOpen() === false);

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
