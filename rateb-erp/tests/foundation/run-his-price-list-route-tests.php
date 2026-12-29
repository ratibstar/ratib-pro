<?php
declare(strict_types=1);

/**
 * Service catalog and price list routes stay on the HIS module loader.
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
    '/admin/his/service-catalog',
    '/admin/his/service-catalog/save',
    '/admin/his/price-list',
    '/admin/his/price-list/save',
    '/admin/ops/his/price-list',
];
foreach ($paths as $path) {
    $ids = \Rateb\App\Core\RouteModuleLoader::selectModuleIds($path);
    $assert($ids === ['auth', 'his'], "{$path} selects auth+his");
    $router = new \Rateb\App\Core\Router();
    \Rateb\App\Core\RouteModuleLoader::loadForPath($router, $path);
    $assert($router->hasMatch('GET', '/admin/his/service-catalog'), "{$path} registers the service catalog");
    $assert($router->hasMatch('POST', '/admin/his/service-catalog/save'), "{$path} registers catalog save");
    $assert($router->hasMatch('POST', '/admin/his/service-catalog/status'), "{$path} registers catalog status");
    $assert($router->hasMatch('GET', '/admin/his/price-list'), "{$path} registers the price list");
    $assert($router->hasMatch('POST', '/admin/his/price-list/save'), "{$path} registers price save");
    $assert($router->hasMatch('POST', '/admin/his/price-list/status'), "{$path} registers price status");
    $assert(!$router->hasMatch('GET', '/admin/ops/inventory'), "{$path} does not register ops inventory");
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
