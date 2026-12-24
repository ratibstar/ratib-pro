<?php
declare(strict_types=1);

/**
 * Theme foundation and facility workspace shells.
 * No clinical records. No schema changes.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/app/His/HisAccess.php';
require_once $root . '/app/His/HisDatabase.php';
require_once $root . '/app/His/FacilityWorkspaceCatalog.php';
require_once $root . '/config/tenant-branding.php';

use Rateb\App\His\FacilityWorkspaceCatalog;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;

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

$variables = (string) file_get_contents($root . '/public/assets/css/variables.css');
$dark = (string) file_get_contents($root . '/public/assets/css/dark.css');
$light = (string) file_get_contents($root . '/public/assets/css/light.css');
$themeJs = (string) file_get_contents($root . '/public/assets/js/theme.js');
$main = (string) file_get_contents($root . '/views/layouts/main.php');
$auth = (string) file_get_contents($root . '/views/layouts/auth.php');
$hisIndex = (string) file_get_contents($root . '/views/his/index.php');
$ar = (string) file_get_contents($root . '/config/lang/ar.php');
$en = (string) file_get_contents($root . '/config/lang/en.php');

$assert(str_contains($variables, '--rateb-dropdown-bg'), 'theme tokens include dropdown surfaces');
$assert(str_contains($variables, '--rateb-modal-bg'), 'theme tokens include modal surfaces');
$assert(str_contains($variables, '[data-theme="light"]'), 'light theme tokens exist');
$assert(str_contains($variables, '[data-theme="dark"]') || str_contains($variables, ':root'), 'dark theme tokens exist');
$assert(str_contains($dark, '.dropdown-menu'), 'dark theme styles dropdown menus');
$assert(str_contains($light, '.dropdown-menu'), 'light theme styles dropdown menus');
$assert(str_contains($light, '.rateb-help-nav-btn'), 'light theme keeps help and install labels readable');
$assert(str_contains($light, '.rateb-connection-indicator.is-online'), 'light theme keeps the online indicator readable');
$assert(str_contains($themeJs, "localStorage.setItem(storageKey()"), 'theme preference is persisted');
$assert(str_contains($themeJs, 'theme-color'), 'theme script updates the browser theme color');
$assert(str_contains($main, 'data-theme-choice="light"'), 'ERP shell exposes a visible light theme toggle');
$assert(str_contains($main, 'data-theme-choice="dark"'), 'ERP shell exposes a visible dark theme toggle');
$assert(str_contains($auth, 'data-theme-choice="light"'), 'login page exposes a visible light theme toggle');
$assert(str_contains($auth, 'css/light.css'), 'login page can load the light stylesheet');
$assert(str_contains($auth, "mode === 'auto'"), 'login page resolves automatic theme before paint');
$assert(str_contains($main, 'dir="<?php echo $dir; ?>"'), 'ERP shell keeps locale direction');
$assert(str_contains($auth, 'dir="<?php echo $dir; ?>"'), 'login page keeps locale direction');

$assert(HisAccess::clinicalOpen() === false, 'clinical chart access stays closed');
$assert(HisDatabase::databaseName() === 'admin_his', 'HIS database remains admin_his');
$assert(HisDatabase::erpDatabaseName() !== 'admin_his', 'ERP database stays separate from HIS');

$platform = FacilityWorkspaceCatalog::resolve(0, true, '');
$assert(($platform['type'] ?? '') === 'platform', 'super admin without a company stays in the platform workspace');
$assert(($platform['clinical_open'] ?? true) === false, 'platform workspace does not open clinical records');
$assert(($platform['company_id'] ?? -1) === 0, 'platform workspace does not inherit a leftover company');

$hospital = FacilityWorkspaceCatalog::workspace('hospital', 12);
$clinic = FacilityWorkspaceCatalog::workspace('clinic', 12);
$lab = FacilityWorkspaceCatalog::workspace('laboratory', 12);
$pharmacy = FacilityWorkspaceCatalog::workspace('pharmacy', 12);
$assert(($hospital['type'] ?? '') === 'hospital' && count($hospital['cards']) >= 6, 'hospital workspace layout is defined');
$assert(($clinic['type'] ?? '') === 'clinic' && count($clinic['cards']) >= 5, 'clinic workspace layout is defined');
$assert(($lab['type'] ?? '') === 'laboratory', 'laboratory workspace layout is defined');
$assert(($pharmacy['type'] ?? '') === 'pharmacy', 'pharmacy workspace layout is defined');
$assert(FacilityWorkspaceCatalog::normalizeType('lab') === 'laboratory', 'lab alias maps to the laboratory workspace');
$assert(count(FacilityWorkspaceCatalog::layoutIndex()) === 4, 'four facility layouts share one application');

$_GET['workspace'] = 'hospital';
$assert(FacilityWorkspaceCatalog::requestedPreviewType() === 'hospital', 'hospital layout preview is accepted');
$previewHospital = FacilityWorkspaceCatalog::resolve(0, true, FacilityWorkspaceCatalog::requestedPreviewType());
$assert(($previewHospital['type'] ?? '') === 'hospital', 'platform admin can preview the hospital shell');
$assert(($previewHospital['clinical_open'] ?? true) === false, 'hospital preview keeps clinical records closed');
$_GET['workspace'] = 'clinic';
$assert(FacilityWorkspaceCatalog::resolve(0, true)['type'] === 'clinic', 'clinic layout preview is accepted');
$_GET['workspace'] = 'laboratory';
$assert(FacilityWorkspaceCatalog::resolve(0, true)['type'] === 'laboratory', 'laboratory layout preview is accepted');
$_GET['workspace'] = 'pharmacy';
$assert(FacilityWorkspaceCatalog::resolve(0, true)['type'] === 'pharmacy', 'pharmacy layout preview is accepted');
$_GET['workspace'] = 'not-a-facility';
$assert(FacilityWorkspaceCatalog::requestedPreviewType() === '', 'unknown workspace preview values are ignored');
$assert(FacilityWorkspaceCatalog::resolve(0, true)['type'] === 'platform', 'unknown preview keeps the platform workspace');
unset($_GET['workspace']);

$catalogSrc = (string) file_get_contents($root . '/app/His/FacilityWorkspaceCatalog.php');
$assert(str_contains($catalogSrc, 'return max(0, (int) rateb_resolve_ops_company_id());'), 'workspace company resolution keeps a platform Super Admin at company 0');

$assert(str_contains($hisIndex, 'rateb-his-workspace'), 'HIS home renders the workspace shell');
$assert(str_contains($hisIndex, 'his_workspace_closed'), 'HIS home states that clinical records stay closed');
$assert(str_contains($hisIndex, "'workspace' => \$layoutType"), 'HIS home links to the facility layout shells');
$assert(str_contains($ar, "'his_workspace_title' => 'مساحة العمل'"), 'Arabic workspace label is Arabic only');
$assert(str_contains($en, "'his_workspace_title' => 'Workspace'"), 'English workspace label is English only');
$assert(!str_contains($ar, "'his_workspace_title' => 'Workspace'"), 'Arabic file does not carry the English workspace title');

$assert(rateb_erp_brand_hex('#1A2B44') === '#1A2B44', 'brand colors accept hex values');
$assert(rateb_erp_brand_hex('red') === '', 'brand colors reject unsafe values');
$brandCss = rateb_erp_brand_css();
$assert($brandCss === '' || (str_contains($brandCss, '--rateb-brand-') && !str_contains($brandCss, '--rateb-text')), 'facility branding does not override theme text tokens');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
