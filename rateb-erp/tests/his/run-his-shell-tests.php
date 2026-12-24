<?php
declare(strict_types=1);

/**
 * HIS-in-ERP shell tests. No production DB. No table creation.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/app/His/HisDatabase.php';
require_once $root . '/app/His/HisModuleCatalog.php';
require_once $root . '/app/His/HisAccess.php';

use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisModuleCatalog;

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

$assert(HisDatabase::databaseName() === 'admin_his', 'HIS database name defaults to admin_his');
$assert(HisDatabase::erpDatabaseName() !== 'admin_his', 'ERP database name is not admin_his');
$assert(HisDatabase::isForbiddenName('admin_rateb-erp'), 'ERP production DB is forbidden for HIS');
$assert(!HisDatabase::isForbiddenName('admin_his'), 'admin_his is allowed as HIS DB name');
$assert(count(HisModuleCatalog::phases()) === 13, 'catalog lists the approved 13 phases');
$assert(HisModuleCatalog::module('patients') !== null, 'patient module is registered');
$assert(HisModuleCatalog::module('pharmacy')['reuses'] === 'inventory, warehouses', 'pharmacy reuses ERP inventory');
$assert(count(HisModuleCatalog::erpReuse()) >= 7, 'ERP master-data reuse map is present');

$sidebar = (string) file_get_contents($root . '/views/partials/sidebar-his-nav.php');
$assert(str_contains($sidebar, 'his_nav_home'), 'sidebar partial uses HIS home label');
$assert(str_contains($sidebar, 'fa-hospital'), 'sidebar partial uses HIS icon');
$assert(str_contains($sidebar, 'his/laboratory'), 'sidebar includes laboratory');
$assert(str_contains($sidebar, 'his/radiology'), 'sidebar includes radiology');
$assert(!str_contains($sidebar, 'target="_blank"'), 'HIS sidebar stays in the current tab');

$ops = (string) file_get_contents($root . '/views/partials/sidebar-ops-nav.php');
$assert(str_contains($ops, 'sidebar-his-nav.php'), 'ops sidebar includes HIS nav');
$assert(str_contains($ops, 'nav_group_operations'), 'ops sidebar uses the operations cluster');
$assert(str_contains($ops, 'nav_group_sales'), 'ops sidebar uses the sales cluster');
$assert(str_contains($ops, 'nav_group_finance'), 'ops sidebar uses the finance cluster');

$ar = (string) file_get_contents($root . '/config/lang/ar.php');
$en = (string) file_get_contents($root . '/config/lang/en.php');
$assert(str_contains($ar, "'his_nav' => 'النظام الطبي'"), 'Arabic HIS nav label is Arabic only');
$assert(str_contains($en, "'his_nav' => 'Medical system'"), 'English HIS nav label is English only');
$assert(str_contains($ar, "'nav_group_home' => 'الرئيسية'"), 'Arabic home cluster label exists');
$assert(str_contains($en, "'marketing_section' => 'Marketing'"), 'English marketing nav label exists');
$assert(str_contains($en, "'marketing_newsletter' => 'Bulk newsletter'"), 'English marketing newsletter label exists');
$assert(str_contains($ar, "'low_stock' => 'مخزون منخفض'"), 'Arabic low stock label exists');
$assert(str_contains($en, "'low_stock' => 'Low stock'"), 'English low stock label exists');

$manifest = (string) file_get_contents($root . '/routes/manifest.php');
$assert(str_contains($manifest, "routes/modules/his.php"), 'route manifest loads HIS module');

$probe = HisDatabase::probe();
$assert(($probe['configured_name'] ?? '') === 'admin_his', 'probe reports configured HIS name');
$assert(($probe['erp_database'] ?? '') !== 'admin_his', 'probe keeps ERP database separate');
$encoded = json_encode($probe);
$assert(is_string($encoded) && !str_contains(strtolower($encoded), 'pass'), 'probe payload has no password field');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
