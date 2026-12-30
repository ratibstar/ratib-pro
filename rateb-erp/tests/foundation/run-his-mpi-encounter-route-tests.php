<?php
declare(strict_types=1);

/**
 * Patient and encounter routes stay on the HIS module loader.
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
    '/admin/his/patients',
    '/admin/his/patients/save',
    '/admin/his/encounters',
    '/admin/his/encounters/save',
    '/admin/ops/his/patients',
    '/admin/ops/his/encounters',
];
foreach ($paths as $path) {
    $ids = \Rateb\App\Core\RouteModuleLoader::selectModuleIds($path);
    $assert($ids === ['auth', 'his'], "{$path} selects auth+his");
    $router = new \Rateb\App\Core\Router();
    \Rateb\App\Core\RouteModuleLoader::loadForPath($router, $path);
    $assert($router->hasMatch('GET', '/admin/his/patients'), "{$path} registers patient page");
    $assert($router->hasMatch('POST', '/admin/his/patients/save'), "{$path} registers patient save");
    $assert($router->hasMatch('POST', '/admin/his/encounters/status'), "{$path} registers encounter status");
    $assert($router->hasMatch('GET', '/admin/ops/his/encounters'), "{$path} registers ops encounter page");
}

$assert(\Rateb\App\His\HisModuleCatalog::permissionFor('patients') === 'his.patient.read', 'patients stay on patient read');
$assert(\Rateb\App\His\HisModuleCatalog::permissionFor('encounters') === 'his.encounter.manage', 'encounters stay on encounter manage');
$assert(\Rateb\App\His\HisAccess::clinicalOpen() === false, 'clinical charts stay closed');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$assert(str_contains($routes, 'patients/save') && str_contains($routes, 'encounters/save') && !str_contains($routes, 'patients/delete'), 'routes expose save and no delete');
$controller = (string) file_get_contents($root . '/app/controllers/Company/HisController.php');
$assert(str_contains($controller, "slug === 'patients'") && str_contains($controller, "slug === 'encounters'"), 'HIS module handler opens the patient and encounter screens');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
