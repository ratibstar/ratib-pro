<?php
declare(strict_types=1);

/**
 * Clinical inventory route registration, permission binding, and platform rewrite.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$_SERVER['HTTP_HOST'] = 'rateb.sa';
$_SERVER['HTTPS'] = 'on';
require $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

$failed = 0;
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$paths = [
    '/admin/his/inventory',
    '/admin/ops/his/inventory',
];
foreach ($paths as $path) {
    $ids = \Rateb\App\Core\RouteModuleLoader::selectModuleIds($path);
    $assert($ids === ['auth', 'his'], "{$path} selects auth+his");
    $router = new \Rateb\App\Core\Router();
    \Rateb\App\Core\RouteModuleLoader::loadForPath($router, $path);
    $assert($router->hasMatch('GET', '/admin/his/inventory'), "{$path} registers /admin/his/inventory");
    $assert($router->hasMatch('GET', '/admin/ops/his/inventory'), "{$path} registers /admin/ops/his/inventory");
    $assert(!$router->hasMatch('POST', '/admin/his/inventory'), "{$path} has no inventory write route");
    $assert(!$router->hasMatch('POST', '/admin/ops/his/inventory'), "{$path} has no ops inventory write route");
    $assert(!$router->hasMatch('GET', '/admin/ops/inventory'), "{$path} does not register ERP ops inventory");

    $routes = (new ReflectionClass($router))->getProperty('routes');
    $routes->setAccessible(true);
    $registered = $routes->getValue($router);
    $inventoryRoute = null;
    foreach ($registered as $route) {
        if (($route['method'] ?? '') === 'GET' && ($route['pattern'] ?? '') === '/admin/ops/his/{slug}') {
            $inventoryRoute = $route;
            break;
        }
    }
    $middleware = is_array($inventoryRoute) ? ($inventoryRoute['middleware'] ?? []) : [];
    $assert(in_array(\Rateb\App\Core\Middleware\ErpAuthMiddleware::class, $middleware, true), "{$path} requires ERP login before the HIS page");
    $handler = is_array($inventoryRoute) ? ($inventoryRoute['handler'] ?? null) : null;
    $assert(
        is_array($handler) && ($handler[0] ?? '') === \Rateb\App\Controllers\Company\HisController::class && ($handler[1] ?? '') === 'module',
        "{$path} dispatches the HIS module handler"
    );
}

$assert(
    \Rateb\App\His\HisModuleCatalog::permissionFor('inventory') === 'his.foundation.admin',
    'inventory is bound to his.foundation.admin'
);
$assert(
    \Rateb\App\Core\RouteModuleLoader::selectModuleIds('/admin/ops/inventory') === ['auth', 'ops'],
    'ERP inventory stays outside the HIS loader'
);
$assert(
    \Rateb\App\Core\RouteModuleLoader::selectModuleIds('/admin/history') !== ['auth', 'his'],
    '/admin/history stays outside HIS selection'
);

$hisRoutes = (string) file_get_contents($root . '/routes/modules/his.php');
$assert(str_contains($hisRoutes, "\$router->get('/admin/ops/his/{slug}', [HisController::class, 'module'], \$hisMw);"), 'ops inventory slug uses the HIS auth middleware stack');
$assert(str_contains($hisRoutes, '$hisMw = rateb_erp_mw();'), 'HIS routes use rateb_erp_mw');

$rewrite = (string) file_get_contents(dirname($root) . '/.htaccess');
$assert(str_contains($rewrite, 'RewriteRule ^admin/ops/his/(.+)$ rateb-erp/public/index.php?route=admin/ops/his/$1 [L,QSA]'), 'platform rewrite sends /admin/ops/his/* to the ERP front controller');
$assert(str_contains($rewrite, 'RewriteRule ^admin/his/(.+)$ rateb-erp/public/index.php?route=admin/his/$1 [L,QSA]'), 'platform rewrite sends /admin/his/* to the ERP front controller');
$assert(str_contains($rewrite, 'RewriteRule ^admin/ops/?$') === false, 'platform rewrite leaves /admin/ops on the control-panel page');

$controller = (string) file_get_contents($root . '/app/controllers/Company/HisController.php');
$assert(str_contains($controller, "'inventory'"), 'platform administration modules include inventory');
$access = (string) file_get_contents($root . '/app/His/HisAccess.php');
$assert(str_contains($access, 'platformAdminShell'), 'platform Super Admin shell stays separate from tenant HIS grants');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
