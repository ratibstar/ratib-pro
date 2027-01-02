<?php
declare(strict_types=1);

/**
 * Charge capture routes stay on the HIS module loader.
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
    '/admin/his/charge-capture',
    '/admin/his/charge-capture/save',
    '/admin/ops/his/charge-capture',
];
foreach ($paths as $path) {
    $ids = \Rateb\App\Core\RouteModuleLoader::selectModuleIds($path);
    $assert($ids === ['auth', 'his'], "{$path} selects auth+his");
    $router = new \Rateb\App\Core\Router();
    \Rateb\App\Core\RouteModuleLoader::loadForPath($router, $path);
    $assert($router->hasMatch('GET', '/admin/his/charge-capture'), "{$path} registers charge capture page");
    $assert($router->hasMatch('POST', '/admin/his/charge-capture/save'), "{$path} registers charge capture save");
    $assert($router->hasMatch('GET', '/admin/ops/his/charge-capture'), "{$path} registers ops charge capture page");
}

$assert(\Rateb\App\His\HisModuleCatalog::permissionFor('charge-capture') === 'his.billing.finalize', 'charge capture stays on billing finalize');
$assert(\Rateb\App\His\HisAccess::clinicalOpen() === false, 'clinical charts stay closed');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$assert(str_contains($routes, 'charge-capture/save') && !str_contains($routes, 'charge-capture/invoice'), 'routes expose capture and no invoice post');
$controller = (string) file_get_contents($root . '/app/controllers/Company/HisController.php');
$assert(str_contains($controller, "slug === 'charge-capture'"), 'HIS module handler opens the charge capture screen');
$capture = (string) file_get_contents($root . '/app/controllers/Company/HisChargeCaptureController.php');
$view = (string) file_get_contents($root . '/views/his/charge-capture.php');
$assert(!str_contains($capture, "? null : \$this->allowedBranches"), 'platform charge capture does not treat facility scope as unrestricted');
$assert(substr_count($capture, '$allowed = $this->allowedBranches($ctx);') === 2, 'charge list and save both apply the facility scope');
$assert(str_contains($capture, 'scope()->facilityAllowed'), 'platform facility scope follows the selected company');
$assert(str_contains($view, "his_charge_read_unavailable") && !str_contains($view, 'his_audit_unavailable'), 'charge read failure does not use the audit unavailable message');
$assert(str_contains($capture, "his_audit_unavailable"), 'a failed audit write still reports the audit log as unavailable');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
