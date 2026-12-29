<?php
declare(strict_types=1);

/**
 * Real router checks for the healthcare cost center budget.
 * The company page is registered under /admin/ops. /admin/accounting loads the platform module.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$_SERVER['HTTP_HOST'] = 'rateb.sa';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
require $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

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

$canonical = '/admin/ops/accounting/his-cost-center-budget';
$legacy = '/admin/accounting/his-cost-center-budget';
$check('company accounting links use the ops prefix', rateb_app_route('accounting/his-cost-center-budget') === 'admin/ops/accounting/his-cost-center-budget');

$opsRouter = new \Rateb\App\Core\Router();
\Rateb\App\Core\RouteModuleLoader::loadForPath($opsRouter, $canonical);
$check('the canonical path loads the ops module', \Rateb\App\Core\RouteModuleLoader::selectModuleIds($canonical) === ['auth', 'ops']);
$check('the real router registers the canonical page', $opsRouter->hasMatch('GET', $canonical));
$check('the real router registers save', $opsRouter->hasMatch('POST', $canonical . '/save'));
foreach (['submit', 'approve', 'reject', 'reopen'] as $action) {
    $check("the real router registers {$action}", $opsRouter->hasMatch('POST', $canonical . '/' . $action));
}
$check('the canonical load does not register the platform accounting dashboard path as the company page', !$opsRouter->hasMatch('GET', $legacy));

$platformRouter = new \Rateb\App\Core\Router();
\Rateb\App\Core\RouteModuleLoader::loadForPath($platformRouter, $legacy);
$check('the short accounting path loads the platform module', \Rateb\App\Core\RouteModuleLoader::selectModuleIds($legacy) === ['auth', 'platform', 'payment']);
$check('the short accounting path redirects to the canonical page', $platformRouter->hasMatch('GET', $legacy));
$check('the short save path redirects as well', $platformRouter->hasMatch('POST', $legacy . '/save') && $platformRouter->hasMatch('POST', $legacy . '/approve'));
$check('the platform accounting dashboard stays registered', $platformRouter->hasMatch('GET', '/admin/accounting'));
$check('the short path does not load the company page handler', !$platformRouter->hasMatch('GET', $canonical));

$platform = (string) file_get_contents($root . '/routes/modules/platform.php');
$check('the short path redirect keeps the query string and uses the ops route', str_contains($platform, "rateb_app_route('accounting/his-cost-center-budget')") && str_contains($platform, 'QUERY_STRING'));
$ops = (string) file_get_contents($root . '/routes/modules/ops.php');
$check('the company page stays on the ops accounting route', str_contains($ops, "\$app('accounting/his-cost-center-budget')") && !str_contains($ops, "'/admin/accounting/his-cost-center-budget'"));
$rewrite = (string) file_get_contents($root . '/public/.htaccess');
$check('production rewrite sends unmatched paths to the front controller', str_contains($rewrite, 'RewriteRule ^ index.php [L,QSA]'));

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
