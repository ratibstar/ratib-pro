<?php
declare(strict_types=1);

/**
 * Loopback-only router for cost-center mapping HTTP authorization tests.
 * Refuses to run unless the parent test enabled the seam and named throwaway databases.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
if (getenv('RATEB_HIS_MAPPING_HTTP_TEST') !== '1') {
    http_response_code(404);
    echo 'Not found';
    return true;
}

$root = dirname(__DIR__, 2);
$configPath = (string) getenv('RATEB_HIS_MAPPING_HTTP_CONFIG');
$config = is_file($configPath) ? json_decode((string) file_get_contents($configPath), true) : null;
if (!is_array($config)) {
    http_response_code(500);
    echo 'missing test config';
    return true;
}
$erpDb = (string) ($config['erp_db'] ?? '');
$hisDb = (string) ($config['his_db'] ?? '');
$host = (string) ($config['host'] ?? '127.0.0.1');
$port = (int) ($config['port'] ?? 3306);
$user = (string) ($config['user'] ?? '');
$password = (string) ($config['pass'] ?? '');
if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $erpDb) || !preg_match('/^rateb_test_[a-z0-9_]+$/', $hisDb)) {
    http_response_code(500);
    echo 'invalid test database';
    return true;
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Controllers\Company\HisCostCenterMappingController;
use Rateb\App\Core\Auth;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Core\SessionManager;

Database::useConnectionOverride([
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
    'db' => $erpDb,
]);
try {
    $his = new PDO(
        'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4',
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'his connect failed';
    return true;
}
HisCostCenterMappingController::enableHttpTestSeam($his);
SessionManager::start();
Auth::clearUserCache();
if (function_exists('rateb_ops_company_request_state_reset')) {
    rateb_ops_company_request_state_reset();
}

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($path === '/__mapping_test/login' && $method === 'POST') {
    $userId = (int) ($_POST['user_id'] ?? 0);
    $_SESSION = [];
    if ($userId > 0) {
        $stmt = Database::connection()->prepare('SELECT id, company_id, is_super_admin, status FROM rateb_users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (string) ($row['status'] ?? '') !== 'active') {
            http_response_code(404);
            echo 'Not found';
            return true;
        }
        SessionManager::set('rateb_user_id', (int) $row['id']);
        SessionManager::set('rateb_is_super_admin', (int) $row['is_super_admin'] === 1 ? 1 : 0);
        SessionManager::set('rateb_company_id', (int) ($row['company_id'] ?? 0));
    }
    Auth::clearUserCache();
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['csrf' => Csrf::token(), 'user_id' => $userId], JSON_UNESCAPED_SLASHES);
    return true;
}

if ($method === 'GET' && preg_match('#/accounting/his-cost-center-report(/export)?$#', $path, $reportMatch) === 1) {
    \Rateb\App\Controllers\Company\HisCostCenterReportController::enableHttpTestSeam($his);
    $report = new \Rateb\App\Controllers\Company\HisCostCenterReportController();
    empty($reportMatch[1]) ? $report->show() : $report->export();
    return true;
}

if (preg_match('#/accounting/his-cost-center-budget(?:/(save|submit|approve|reject|reopen))?$#', $path, $budgetMatch) === 1) {
    \Rateb\App\Controllers\Company\HisCostCenterBudgetController::enableHttpTestSeam($his);
    $budget = new \Rateb\App\Controllers\Company\HisCostCenterBudgetController();
    $action = $budgetMatch[1] ?? '';
    if ($action === '' && $method === 'GET') {
        $budget->show();
        return true;
    }
    if ($action !== '' && $method === 'POST') {
        $budget->$action();
        return true;
    }
}

if (preg_match('#/accounting/his-interdepartment(?:/(create|submit|cancel|reverse))?$#', $path, $ideMatch) === 1) {
    \Rateb\App\Controllers\Company\HisInterdepartmentController::enableHttpTestSeam($his);
    $ide = new \Rateb\App\Controllers\Company\HisInterdepartmentController();
    $action = ['create' => 'create', 'submit' => 'submit', 'cancel' => 'cancel', 'reverse' => 'reverse'][$ideMatch[1] ?? ''] ?? null;
    if ($action === null && $method === 'GET') {
        $ide->show();
        return true;
    }
    if ($action !== null && $method === 'POST') {
        $ide->$action();
        return true;
    }
}

if (preg_match('#/accounting/his-cost-allocation(?:/(rule|rule-status|execute|cancel))?$#', $path, $allocMatch) === 1) {
    \Rateb\App\Controllers\Company\HisCostAllocationController::enableHttpTestSeam($his);
    $alloc = new \Rateb\App\Controllers\Company\HisCostAllocationController();
    $action = ['rule' => 'saveRule', 'rule-status' => 'ruleStatus', 'execute' => 'execute', 'cancel' => 'cancel'][$allocMatch[1] ?? ''] ?? null;
    if ($action === null && $method === 'GET') {
        $alloc->show();
        return true;
    }
    if ($action !== null && $method === 'POST') {
        $alloc->$action();
        return true;
    }
}

$controller = new HisCostCenterMappingController();
$showPaths = [
    '/admin/his/cost-center-mapping',
    '/admin/accounting/cost-center-mapping',
];
$unitPaths = [
    '/admin/his/cost-center-mapping/units',
    '/admin/accounting/cost-center-mapping/units',
];
$savePaths = [
    '/admin/his/cost-center-mapping/save',
    '/admin/accounting/cost-center-mapping/save',
];
$statusPaths = [
    '/admin/his/cost-center-mapping/status',
    '/admin/accounting/cost-center-mapping/status',
];
if ($method === 'GET' && in_array($path, $showPaths, true)) {
    $controller->show();
    return true;
}
if ($method === 'GET' && in_array($path, $unitPaths, true)) {
    $controller->units();
    return true;
}
if ($method === 'POST' && in_array($path, $savePaths, true)) {
    $controller->save();
    return true;
}
if ($method === 'POST' && in_array($path, $statusPaths, true)) {
    $controller->status();
    return true;
}

http_response_code(404);
echo 'Not found';
return true;
