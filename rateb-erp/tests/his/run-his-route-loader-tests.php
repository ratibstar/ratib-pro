<?php
declare(strict_types=1);

/**
 * HIS route-module selection regression.
 * Live HIS URLs must load auth + his and must not require ops.
 */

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

$hisPaths = [
    '/admin/his',
    '/admin/his/foundation',
    '/admin/ops/his',
    '/admin/ops/his/audit',
    '/admin/his/facility',
    '/admin/his/facility/department',
    '/admin/his/facility/assign',
    '/admin/his/facility/assign/update',
    '/admin/his/facility/assign/revoke',
    '/admin/his/facility/location/update',
    '/admin/his/documents',
    '/admin/his/documents/upload',
    '/admin/his/documents/12/file',
    '/admin/his/notifications',
    '/admin/his/notifications/read',
    '/admin/his/audit',
    '/admin/his/audit/verify',
    '/admin/his/approvals',
    '/admin/his/approvals/act',
    '/admin/his/master-data',
    '/admin/his/master-data/save',
    '/admin/his/cost-center-mapping',
    '/admin/his/cost-center-mapping/units',
    '/admin/his/cost-center-mapping/save',
    '/admin/his/practitioners',
    '/admin/his/practitioners/save',
    '/admin/his/practitioners/assign-unit',
    '/admin/his/workforce',
    '/admin/his/service-catalog',
    '/admin/his/service-catalog/save',
    '/admin/his/price-list',
    '/admin/his/price-list/save',
    '/admin/his/inventory',
    '/admin/ops/his/inventory',
    '/admin/his/patients',
    '/admin/his/patients/save',
    '/admin/his/encounters',
    '/admin/his/encounters/save',
    '/admin/ops/his/patients',
    '/admin/ops/his/encounters',
    '/admin/his/charge-capture',
    '/admin/his/charge-capture/save',
    '/admin/ops/his/charge-capture',
];

foreach ($hisPaths as $path) {
    $ids = \Rateb\App\Core\RouteModuleLoader::selectModuleIds($path);
    $assert($ids === ['auth', 'his'], "GET {$path} selects auth+his");
    $assert(is_array($ids) && in_array('his', $ids, true), "GET {$path} selects his");
    $assert(is_array($ids) && !in_array('ops', $ids, true), "GET {$path} does not require ops");

    $router = new \Rateb\App\Core\Router();
    \Rateb\App\Core\RouteModuleLoader::loadForPath($router, $path);
    $assert(\Rateb\App\Core\RouteModuleLoader::lastMode() === 'selective', "GET {$path} loads selectively");
    $assert(\Rateb\App\Core\RouteModuleLoader::lastLoadedIds() === ['auth', 'his'], "GET {$path} loads auth+his only");
    $assert($router->hasMatch('GET', '/admin/his'), "GET {$path} registers /admin/his");
    $assert($router->hasMatch('GET', '/admin/ops/his'), "GET {$path} registers /admin/ops/his");
    $assert($router->hasMatch('GET', '/admin/his/foundation'), "GET {$path} registers /admin/his/{slug}");
    $assert($router->hasMatch('GET', '/admin/his/documents'), "GET {$path} registers /admin/his/documents");
    $assert($router->hasMatch('POST', '/admin/his/documents/upload'), "GET {$path} registers document upload");
    $assert($router->hasMatch('GET', '/admin/his/documents/12/file'), "GET {$path} registers document download");
    $assert($router->hasMatch('GET', '/admin/his/notifications'), "GET {$path} registers /admin/his/notifications");
    $assert($router->hasMatch('POST', '/admin/his/notifications/read'), "GET {$path} registers notification read");
    $assert($router->hasMatch('POST', '/admin/his/notifications/read-all'), "GET {$path} registers notification read-all");
    $assert($router->hasMatch('GET', '/admin/his/audit'), "GET {$path} registers /admin/his/audit");
    $assert($router->hasMatch('POST', '/admin/his/audit/verify'), "GET {$path} registers audit verification");
    $assert($router->hasMatch('GET', '/admin/his/approvals'), "GET {$path} registers /admin/his/approvals");
    $assert($router->hasMatch('POST', '/admin/his/approvals/act'), "GET {$path} registers approval actions");
    $assert($router->hasMatch('GET', '/admin/his/master-data'), "GET {$path} registers /admin/his/master-data");
    $assert($router->hasMatch('POST', '/admin/his/master-data/save'), "GET {$path} registers master data save");
    $assert($router->hasMatch('POST', '/admin/his/master-data/status'), "GET {$path} registers master data status");
    $assert($router->hasMatch('GET', '/admin/his/cost-center-mapping'), "GET {$path} registers /admin/his/cost-center-mapping");
    $assert($router->hasMatch('GET', '/admin/his/cost-center-mapping/units'), "GET {$path} registers cost center mapping units");
    $assert($router->hasMatch('POST', '/admin/his/cost-center-mapping/save'), "GET {$path} registers cost center mapping save");
    $assert($router->hasMatch('POST', '/admin/his/cost-center-mapping/status'), "GET {$path} registers cost center mapping status");
    $assert($router->hasMatch('POST', '/admin/his/facility/assign/revoke'), "GET {$path} registers facility assignment revoke");
    $assert($router->hasMatch('POST', '/admin/his/facility/location/update'), "GET {$path} registers facility location update");
    $assert($router->hasMatch('GET', '/admin/his/practitioners'), "GET {$path} registers /admin/his/practitioners");
    $assert($router->hasMatch('GET', '/admin/his/workforce'), "GET {$path} registers /admin/his/workforce");
    $assert($router->hasMatch('GET', '/admin/his/service-catalog'), "GET {$path} registers /admin/his/service-catalog");
    $assert($router->hasMatch('POST', '/admin/his/service-catalog/save'), "GET {$path} registers service catalog save");
    $assert($router->hasMatch('GET', '/admin/his/price-list'), "GET {$path} registers /admin/his/price-list");
    $assert($router->hasMatch('POST', '/admin/his/price-list/save'), "GET {$path} registers price list save");
    $assert($router->hasMatch('GET', '/admin/his/charge-capture'), "GET {$path} registers /admin/his/charge-capture");
    $assert($router->hasMatch('POST', '/admin/his/charge-capture/save'), "GET {$path} registers charge capture save");
    $assert($router->hasMatch('POST', '/admin/his/practitioners/save'), "GET {$path} registers practitioner save");
    $assert($router->hasMatch('POST', '/admin/his/practitioners/status'), "GET {$path} registers practitioner status");
    $assert($router->hasMatch('POST', '/admin/his/practitioners/assign-facility'), "GET {$path} registers practitioner facility assignment");
    $assert($router->hasMatch('POST', '/admin/his/practitioners/revoke-facility'), "GET {$path} registers practitioner facility revoke");
    $assert($router->hasMatch('POST', '/admin/his/practitioners/assign-unit'), "GET {$path} registers practitioner unit assignment");
    $assert($router->hasMatch('POST', '/admin/his/practitioners/revoke-unit'), "GET {$path} registers practitioner unit revoke");
    $assert($router->hasMatch('GET', '/admin/ops/his/audit'), "GET {$path} registers /admin/ops/his/{slug}");
    $assert($router->hasMatch('GET', '/admin/ops/his/inventory'), "GET {$path} registers /admin/ops/his/inventory");
    $assert($router->hasMatch('GET', '/admin/his/patients'), "GET {$path} registers /admin/his/patients");
    $assert($router->hasMatch('POST', '/admin/his/patients/save'), "GET {$path} registers patient save");
    $assert($router->hasMatch('POST', '/admin/his/patients/status'), "GET {$path} registers patient status");
    $assert($router->hasMatch('GET', '/admin/his/encounters'), "GET {$path} registers /admin/his/encounters");
    $assert($router->hasMatch('POST', '/admin/his/encounters/save'), "GET {$path} registers encounter save");
    $assert($router->hasMatch('POST', '/admin/his/encounters/status'), "GET {$path} registers encounter status");
    $assert($router->hasMatch('GET', '/admin/ops/his/patients'), "GET {$path} registers /admin/ops/his/patients");
    $assert($router->hasMatch('GET', '/admin/ops/his/encounters'), "GET {$path} registers /admin/ops/his/encounters");
    $assert($router->hasMatch('GET', '/admin/his/inventory'), "GET {$path} registers /admin/his/inventory");
    $assert(!$router->hasMatch('GET', '/admin/ops/inventory'), "GET {$path} does not register ops inventory");
}

$assert(
    \Rateb\App\Core\RouteModuleLoader::selectModuleIds('/admin/history') !== ['auth', 'his'],
    '/admin/history stays outside HIS selection'
);
$assert(
    \Rateb\App\Core\RouteModuleLoader::selectModuleIds('/admin/ops/history') === ['auth', 'ops'],
    '/admin/ops/history stays on ops selection'
);
$assert(
    \Rateb\App\Core\RouteModuleLoader::selectModuleIds('/admin/ops/inventory') === ['auth', 'ops'],
    '/admin/ops/inventory stays on ops selection'
);
$assert(
    \Rateb\App\Core\RouteModuleLoader::selectModuleIds('/admin') === ['auth', 'dashboard'],
    '/admin stays on dashboard selection'
);

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
