<?php
declare(strict_types=1);

/**
 * HIS-in-ERP shell tests. No production DB. No table creation.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/app/His/HisDatabase.php';
require_once $root . '/app/His/HisModuleCatalog.php';
require_once $root . '/app/His/HisAccess.php';
require_once $root . '/app/His/FacilityWorkspaceCatalog.php';
require_once $root . '/app/His/HisNavigationCatalog.php';
require_once $root . '/app/His/HisLucideIcons.php';

use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisLucideIcons;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\His\HisNavigationCatalog;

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

$savedHisName = getenv('RATEB_HIS_DB_NAME');
putenv('RATEB_HIS_DB_NAME=admin_his');
$assert(HisDatabase::databaseName() === 'admin_his', 'HIS database name is admin_his when configured');
$assert(HisDatabase::erpDatabaseName() !== 'admin_his', 'ERP database name is not admin_his');
$assert(HisDatabase::isForbiddenName('admin_rateb-erp'), 'ERP production DB is forbidden for HIS');
$assert(HisDatabase::isRequiredName('admin_his'), 'admin_his is the required HIS DB name');
$assert(!HisDatabase::isRequiredName('rateb_test_his'), 'any other HIS database name is rejected');
$savedHisName === false ? putenv('RATEB_HIS_DB_NAME') : putenv('RATEB_HIS_DB_NAME=' . $savedHisName);
$assert(count(HisModuleCatalog::phases()) === 13, 'catalog lists the approved 13 phases');
$assert(HisModuleCatalog::module('patients') !== null, 'patient module is registered');
$assert(HisModuleCatalog::module('pharmacy')['reuses'] === 'inventory, warehouses', 'pharmacy reuses ERP inventory');
$assert(count(HisModuleCatalog::erpReuse()) >= 7, 'ERP master-data reuse map is present');

$sidebar = (string) file_get_contents($root . '/views/partials/sidebar-his-nav.php');
$assert(str_contains($sidebar, 'HisNavigationCatalog'), 'sidebar partial uses the HIS navigation catalog');
$assert(str_contains($sidebar, 'HisLucideIcons'), 'sidebar partial uses Lucide icons');
$assert(str_contains($sidebar, 'data-nav-group-toggle'), 'HIS groups stay collapsible');
$assert(str_contains($sidebar, 'data-rateb-nav-lazy'), 'collapsed HIS groups keep the lazy sidebar pattern');
$assert(str_contains($sidebar, 'rateb-nav-link--planned'), 'planned HIS modules are marked in the sidebar');
$assert(str_contains($sidebar, 'data-his-nav-planned'), 'planned HIS modules render as non-clickable items');
$assert(str_contains($sidebar, 'rateb_entity_perms'), 'HIS ERP links reuse existing entity permission checks');
$assert(str_contains($sidebar, 'facilityTypeForNav'), 'HIS navigation uses the tenant facility type');
$assert(!str_contains($sidebar, 'target="_blank"'), 'HIS sidebar stays in the current tab');
$assert(!str_contains($sidebar, 'his/blood-bank'), 'planned blood bank has no fabricated route');
$assert(HisNavigationCatalog::hrefFor(['status' => HisNavigationCatalog::PLANNED, 'href' => 'his/blood-bank'], true) === null, 'planned blood bank never resolves to a route');

$navCounts = HisNavigationCatalog::counts();
$assert($navCounts['groups'] === 21, 'HIS navigation has 21 groups');
$assert($navCounts['items'] >= 120, 'HIS navigation includes the approved submodules');
$assert($navCounts['existing'] > 0 && $navCounts['partial'] > 0 && $navCounts['planned'] > 0, 'HIS navigation separates existing, partial, and planned modules');
$assert(HisAccess::clinicalOpen() === false, 'clinical chart access stays closed');

$plannedHaveRoutes = false;
$partialUseShells = true;
$icons = HisLucideIcons::paths();
foreach (HisNavigationCatalog::groups() as $group) {
    $assert(isset($icons[$group['icon']]), 'group icon exists for ' . $group['id']);
    foreach ($group['items'] as $item) {
        $assert(isset($icons[$item['icon']]), 'item icon exists for ' . $item['id']);
        if (($item['status'] ?? '') === HisNavigationCatalog::PLANNED && !empty($item['href'])) {
            $plannedHaveRoutes = true;
        }
        if (($item['status'] ?? '') === HisNavigationCatalog::PARTIAL) {
            $href = (string) ($item['href'] ?? '');
            if ($href === '' || !str_starts_with($href, 'his/')) {
                $partialUseShells = false;
            }
            $slug = substr($href, 4);
            if (HisModuleCatalog::module($slug) === null) {
                $partialUseShells = false;
            }
        }
    }
}
$assert(!$plannedHaveRoutes, 'planned modules have no routes');
$assert($partialUseShells, 'partial modules reuse existing HIS shell routes');

$routeBlob = '';
$routeFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/routes'));
foreach ($routeFiles as $routeFile) {
    if ($routeFile->isFile() && str_ends_with($routeFile->getFilename(), '.php')) {
        $routeBlob .= (string) file_get_contents($routeFile->getPathname());
    }
}
$missingRoutes = [];
foreach (HisNavigationCatalog::linkedHrefs(true) as $href) {
    if ($href === 'his') {
        if (!str_contains($routeBlob, "his')") && !str_contains($routeBlob, "'his'")) {
            $missingRoutes[] = $href;
        }
        continue;
    }
    if (str_starts_with($href, 'his/')) {
        $slug = substr($href, 4);
        if (HisModuleCatalog::module($slug) === null || !str_contains($routeBlob, 'his/{slug}')) {
            $missingRoutes[] = $href;
        }
        continue;
    }
    $needle = $href;
    if (!str_contains($routeBlob, $needle) && !str_contains($routeBlob, "'" . $needle . "'") && !str_contains($routeBlob, '/' . $needle)) {
        $missingRoutes[] = $href;
    }
}
$assert($missingRoutes === [], 'every existing HIS navigation link maps to a registered route');
$bloodBank = null;
foreach (HisNavigationCatalog::groups() as $group) {
    foreach ($group['items'] as $item) {
        if (($item['id'] ?? '') === 'blood-bank') {
            $bloodBank = $item;
        }
    }
}
$assert(is_array($bloodBank) && ($bloodBank['status'] ?? '') === HisNavigationCatalog::PLANNED && empty($bloodBank['href']), 'blood bank stays a planned item with no route');
$clinicLab = [];
foreach (HisNavigationCatalog::visibleGroups('clinic') as $group) {
    foreach ($group['items'] as $item) {
        $clinicLab[] = (string) ($item['id'] ?? '');
    }
}
$assert(!in_array('blood-bank', $clinicLab, true), 'clinic facility type does not expose blood bank');

$hospitalGroups = HisNavigationCatalog::visibleGroups('hospital');
$clinicGroups = HisNavigationCatalog::visibleGroups('clinic');
$labGroups = HisNavigationCatalog::visibleGroups('laboratory');
$pharmacyGroups = HisNavigationCatalog::visibleGroups('pharmacy');
$groupIds = static fn (array $groups): array => array_map(static fn (array $group): string => (string) $group['id'], $groups);
$assert(count($hospitalGroups) === 21, 'hospital workspace shows all 21 HIS groups');
$assert(!in_array('inpatient', $groupIds($clinicGroups), true), 'clinic workspace hides inpatient care');
$assert(!in_array('surgery', $groupIds($clinicGroups), true), 'clinic workspace hides surgery');
$assert(!in_array('radiology', $groupIds($labGroups), true), 'laboratory workspace hides radiology');
$assert(!in_array('pharmacy', $groupIds($labGroups), true), 'laboratory workspace hides pharmacy');
$assert(in_array('pharmacy', $groupIds($pharmacyGroups), true), 'pharmacy workspace keeps pharmacy');
$assert(!in_array('laboratory', $groupIds($pharmacyGroups), true), 'pharmacy workspace hides laboratory');

$reuseHrefs = [];
foreach (HisNavigationCatalog::groups() as $group) {
    foreach ($group['items'] as $item) {
        if (!empty($item['erp'])) {
            $reuseHrefs[] = (string) $item['href'];
        }
    }
}
foreach (['inventory', 'warehouses', 'purchase-orders', 'suppliers', 'assets', 'hr/employees', 'payroll', 'accounting', 'cash-vouchers'] as $erpHref) {
    $assert(in_array($erpHref, $reuseHrefs, true), 'HIS navigation reuses ERP route ' . $erpHref);
}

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
$assert(str_contains($ar, "'website_portal_users' => 'مستخدمو البوابة'"), 'Arabic portal users nav label exists');
$assert(str_contains($en, "'website_portal_users' => 'Portal users'"), 'English portal users nav label exists');
$assert(str_contains($ar, "'barcode_validating' => 'جاري التحقق…'"), 'Arabic badge login status label exists');
$assert(str_contains($en, "'barcode_validating' => 'Processing…'"), 'English badge login status label exists');
$assert(str_contains($ar, "'attachments' => 'المرفقات'"), 'Arabic attachments label exists');
$assert(str_contains($en, "'attachments' => 'Attachments'"), 'English attachments label exists');
$assert(str_contains($ar, "'his_nav_laboratory' => 'المختبر'"), 'Arabic laboratory nav label exists');
$assert(str_contains($en, "'his_nav_pharmacy' => 'Pharmacy'"), 'English pharmacy nav label exists');
$enMap = include $root . '/config/lang/en.php';
$arMap = include $root . '/config/lang/ar.php';
$missingLabels = [];
foreach (HisNavigationCatalog::labelKeys() as $labelKey) {
    if (!isset($enMap[$labelKey]) || !isset($arMap[$labelKey])) {
        $missingLabels[] = $labelKey;
    }
}
$assert($missingLabels === [], 'every HIS navigation label has Arabic and English text');
$assert(($arMap['his_nav_group_overview'] ?? '') === 'النظرة العامة ولوحات المتابعة', 'Arabic overview group label is Arabic only');
$assert(($enMap['his_nav_group_overview'] ?? '') === 'Overview and dashboards', 'English overview group label is English only');
$assert(($arMap['his_nav_status_planned'] ?? '') === 'مخطط', 'Arabic planned status label exists');
$assert(($enMap['his_nav_status_partial'] ?? '') === 'Partial', 'English partial status label exists');
$assert(str_contains($ar, "'theme_sunset_dark' => 'غروب داكن'"), 'Arabic sunset dark palette label exists');
$assert(str_contains($en, "'theme_royal_light' => 'Royal Light'"), 'English royal light palette label exists');
$posEn = (string) file_get_contents($root . '/modules/pos/config/lang/en.php');
$posAr = (string) file_get_contents($root . '/modules/pos/config/lang/ar.php');
$assert(str_contains($posEn, "'pos_shifts' => 'Shifts'"), 'POS English shift label stays in the POS language pack');
$assert(str_contains($posAr, "'pos_shifts' => 'الورديات'"), 'POS Arabic shift label stays in the POS language pack');
$navInstant = (string) file_get_contents($root . '/public/assets/js/erp-nav-instant.js');
$assert(str_contains($navInstant, 'button.rateb-nav-link, [data-rateb-dashboard-nav]'), 'active nav restore includes the dashboard button');
$assert(str_contains($navInstant, ':scope > .rateb-nav-group-body'), 'lazy nav hydrate stays on the opened group body');

$manifest = (string) file_get_contents($root . '/routes/manifest.php');
$assert(str_contains($manifest, "routes/modules/his.php"), 'route manifest loads HIS module');
$hisDatabaseSource = (string) file_get_contents($root . '/app/His/HisDatabase.php');
$assert(str_contains($hisDatabaseSource, "'his_audit_chain_heads'")
    && str_contains($hisDatabaseSource, "'his_foundation_files'")
    && str_contains($hisDatabaseSource, "'his_master_data'")
    && str_contains($hisDatabaseSource, "'his_org_units'")
    && str_contains($hisDatabaseSource, "'his_practitioners'")
    && str_contains($hisDatabaseSource, "'his_practitioner_facilities'")
    && str_contains($hisDatabaseSource, "'his_practitioner_units'")
    && str_contains($hisDatabaseSource, "'his_sensitive_audit_log'")
    && str_contains($hisDatabaseSource, "'his_user_unit_assignments'")
    && str_contains($hisDatabaseSource, "'his_service_catalog'")
    && str_contains($hisDatabaseSource, "'his_price_list'")
    && str_contains($hisDatabaseSource, "'his_patients'")
    && str_contains($hisDatabaseSource, "'his_encounters'")
    && str_contains($hisDatabaseSource, "'his_charges'")
    && str_contains($hisDatabaseSource, "'his_mrn_sequences'"), 'probe operational table list names the foundation tables');
$assert(str_contains($hisDatabaseSource, 'TABLE_NAME IN'), 'probe counts the operational table names');
$assert(!str_contains($hisDatabaseSource, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema"), 'probe no longer counts every visible admin_his table');
$operationalBlock = '';
if (preg_match('/OPERATIONAL_TABLES = \[(.*?)\];/s', $hisDatabaseSource, $operationalMatch) === 1) {
    $operationalBlock = $operationalMatch[1];
}
$assert($operationalBlock !== '' && !str_contains($operationalBlock, 'his_schema_migrations'), 'operational table count excludes the migration ledger');
$hisIndex = (string) file_get_contents($root . '/views/his/index.php');
$assert(str_contains($hisIndex, "operational_table_target"), 'HIS status card shows the operational table count against the expected total');
$assert(($enMap['his_db_table_count'] ?? '') === 'Operational tables', 'English operational table label exists');
$assert(($arMap['his_db_table_count'] ?? '') === 'الجداول التشغيلية', 'Arabic operational table label exists');

$savedHisName = getenv('RATEB_HIS_DB_NAME');
putenv('RATEB_HIS_DB_NAME=admin_his');
$probe = HisDatabase::probe();
$assert(($probe['configured_name'] ?? '') === 'admin_his', 'probe reports configured HIS name');
$savedHisName === false ? putenv('RATEB_HIS_DB_NAME') : putenv('RATEB_HIS_DB_NAME=' . $savedHisName);
$assert(($probe['erp_database'] ?? '') !== 'admin_his', 'probe keeps ERP database separate');
$encoded = json_encode($probe);
$assert(is_string($encoded) && !str_contains(strtolower($encoded), 'pass'), 'probe payload has no password field');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
