<?php
declare(strict_types=1);

/**
 * Loopback-only router for HIS service catalog and price list HTTP tests.
 * Refuses to run unless the parent test enabled the seam and named throwaway databases.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
if (getenv('RATEB_HIS_PLATFORM_SCOPE_HTTP_TEST') !== '1') {
    http_response_code(404);
    echo 'Not found';
    return true;
}

$root = dirname(__DIR__, 2);
$configPath = (string) getenv('RATEB_HIS_PRICE_HTTP_CONFIG');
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

use Rateb\App\Controllers\Company\HisPriceListController;
use Rateb\App\Controllers\Company\HisServiceCatalogController;
use Rateb\App\Core\Auth;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Core\SessionManager;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\His\HisAccess;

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
HisServiceCatalogController::enableHttpTestSeam($his);
HisPriceListController::enableHttpTestSeam($his);
$authz = new HisAuthorizationService(
    new ErpRbacHisPermissionSource(Database::connection()),
    new DatabaseHisScopeSource(Database::connection(), static fn (): PDO => $his)
);
HisAccess::configure($authz, null, static fn (): bool => false);
SessionManager::start();
Auth::clearUserCache();
if (function_exists('rateb_ops_company_request_state_reset')) {
    rateb_ops_company_request_state_reset();
}

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($path === '/__price_test/login' && $method === 'POST') {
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

if ($method === 'GET' && $path === '/admin/his/service-catalog') {
    (new HisServiceCatalogController())->show();
    return true;
}
if ($method === 'POST' && $path === '/admin/his/service-catalog/save') {
    (new HisServiceCatalogController())->save();
    return true;
}
if ($method === 'POST' && $path === '/admin/his/service-catalog/status') {
    (new HisServiceCatalogController())->status();
    return true;
}
if ($method === 'GET' && $path === '/admin/his/price-list') {
    (new HisPriceListController())->show();
    return true;
}
if ($method === 'POST' && $path === '/admin/his/price-list/save') {
    (new HisPriceListController())->save();
    return true;
}
if ($method === 'POST' && $path === '/admin/his/price-list/status') {
    (new HisPriceListController())->status();
    return true;
}

http_response_code(404);
echo 'Not found';
return true;
