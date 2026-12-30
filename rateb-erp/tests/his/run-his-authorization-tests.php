<?php
declare(strict_types=1);

/**
 * HIS route + sidebar authorization (P0). No database: HisAccess is composed with
 * in-memory permission/scope sources that implement the production interfaces, so the
 * real HisAuthorizationService rules are what is exercised.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
if (!defined('RATEB_ROOT')) {
    define('RATEB_ROOT', $root);
}
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Rateb\\App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $root . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
if (!function_exists('__')) {
    function __(string $key): string
    {
        return $key;
    }
}

use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisPermissionCatalog;
use Rateb\App\Foundation\HisPermissionSource;
use Rateb\App\Foundation\HisScopeSource;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\His\HisNavigationCatalog;

$pass = 0;
$fail = 0;
$assert = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "PASS: {$label}\n";
    } else {
        $fail++;
        echo "FAIL: {$label}\n";
    }
};

/** Tenant 1 has branches 1,2; tenant 2 has branch 3. */
final class FakeHisPermissions implements HisPermissionSource
{
    /** @param array<string, list<string>> $grants keyed "user:company" */
    public function __construct(private array $grants)
    {
    }

    public function slugsFor(int $userId, int $companyId): array
    {
        return $this->grants[$userId . ':' . $companyId] ?? [];
    }
}

final class FakeHisScope implements HisScopeSource
{
    /**
     * @param array<int, int> $members user => company
     * @param array<int, list<int>|null> $branchLimits user => allowed branches (null = all)
     */
    public function __construct(private array $members, private array $branchLimits = [])
    {
    }

    public function tenantMembership(int $userId, int $companyId): bool
    {
        return ($this->members[$userId] ?? 0) === $companyId;
    }

    public function facilityInTenant(int $companyId, int $branchId): bool
    {
        return in_array($branchId, [1 => [1, 2], 2 => [3]][$companyId] ?? [], true);
    }

    public function userFacilityIds(int $userId, int $companyId): ?array
    {
        return $this->branchLimits[$userId] ?? null;
    }

    public function unit(int $companyId, int $unitId): ?array
    {
        return null;
    }

    public function userUnitIds(int $userId, int $companyId): array
    {
        return [];
    }
}

$hooks = HisPermissionCatalog::roleHooks();
$authz = new HisAuthorizationService(
    new FakeHisPermissions([
        '1:1' => $hooks['physician'],
        '2:1' => [],
        '3:2' => $hooks['system_administrator'],
        '4:1' => $hooks['physician'],
        '5:1' => ['inventory.manage', 'his.not-real'],
        '6:1' => $hooks['physician'],
        '9:1' => $hooks['physician'],
    ]),
    new FakeHisScope([1 => 1, 2 => 1, 3 => 2, 4 => 1, 5 => 1, 6 => 1], [6 => [2]])
);

$context = null;
HisAccess::configure($authz, static function () use (&$context): ?array {
    return $context;
});
$as = static function (?int $user, ?int $company, ?int $branch = null) use (&$context): void {
    $context = $user === null ? null : ['user_id' => $user, 'company_id' => (int) $company, 'branch_id' => $branch];
};

$renderSidebar = static function (): string {
    ob_start();
    (static function (): void {
        $navActive = static fn (string $route): bool => false;
        include RATEB_ROOT . '/views/partials/sidebar-his-nav.php';
    })();

    return (string) ob_get_clean();
};

// ------------------------------------------------------------- module → permission map
$unmapped = array_filter(
    array_map(static fn (array $m): string => (string) $m['slug'], HisModuleCatalog::modules()),
    static fn (string $slug): bool => HisModuleCatalog::permissionFor($slug) === null
);
$assert(array_values($unmapped) === ['notifications'], 'only the personal HIS inbox opens without a new catalog permission');
$mappedValid = true;
foreach (HisModuleCatalog::modules() as $m) {
    $permission = HisModuleCatalog::permissionFor((string) $m['slug']);
    $mappedValid = $mappedValid && ($m['slug'] === 'notifications'
        ? $permission === null
        : HisPermissionCatalog::isHisPermission((string) $permission));
}
$assert($mappedValid, 'module permissions are catalog permissions');
$assert(HisModuleCatalog::permissionFor('not-a-module') === null, 'unknown module has no permission (denied)');
$navLinks = [];
foreach (HisNavigationCatalog::groups() as $group) {
    foreach ($group['items'] as $item) {
        $href = (string) ($item['href'] ?? '');
        if (empty($item['erp']) && str_starts_with($href, 'his/') && ($item['status'] ?? '') !== HisNavigationCatalog::PLANNED) {
            $navLinks[] = substr($href, 4);
        }
    }
}
$assert($navLinks !== [] && array_values(array_filter($navLinks, static fn ($s) => HisModuleCatalog::permissionFor($s) === null)) === ['notifications'],
    'every linked HIS sidebar item has a module permission except the personal inbox');

// ------------------------------------------------------------- unauthorized
$as(null, null);
$assert(HisAccess::canOpenShell() === false, 'guest cannot open HIS shell');
$assert($renderSidebar() === '', 'guest sees no HIS sidebar');

$as(2, 1);
$assert(HisAccess::canOpenShell() === false, 'tenant user without HIS role cannot open shell');
$assert(HisAccess::canOpenModule('patients') === false, 'tenant user without HIS role cannot open modules');
$assert($renderSidebar() === '', 'tenant user without HIS role sees no HIS sidebar');

HisAccess::configureCompanyAdminShell(static fn (): bool => true);
HisAccess::configureCompanyEntitlement(static fn (int $companyId, ?string $slug): bool => $companyId === 1);
$assert(HisAccess::canOpenShell() && HisAccess::canOpenModule('patients') && HisAccess::canOpenModule('facility'), 'company administrator opens enabled medical sections without a his grant');
$assert(HisAccess::clinicalOpen() === false, 'company administrator shell keeps clinical charts closed');
$adminSidebar = $renderSidebar();
$assert(str_contains($adminSidebar, 'data-his-nav-group="patients"') && str_contains($adminSidebar, 'href="his/patients"'), 'company administrator sees the enabled medical sidebar');
HisAccess::configureCompanyEntitlement(static fn (int $companyId, ?string $slug): bool => false);
$assert(HisAccess::canOpenShell() === false && $renderSidebar() === '', 'company administrator sees no medical system when company permissions disable it');
HisAccess::configureCompanyAdminShell(null);
HisAccess::configureCompanyEntitlement(null);
$as(2, 1);
$assert(HisAccess::canOpenShell() === false, 'staff without a his grant stay closed after the company administrator check');

$as(5, 1);
$assert(HisAccess::canOpenShell() === false, 'non-catalog grants do not open the shell');

$as(9, 1);
$assert(HisAccess::canOpenShell() === false, 'HIS role without tenant membership is denied');

$as(1, 2);
$assert(HisAccess::canOpenShell() === false && $renderSidebar() === '', 'role from tenant 1 does not open tenant 2');

$as(1, 0);
$assert(HisAccess::context() === null && HisAccess::canOpenShell() === false, 'missing tenant context denies access');

// ------------------------------------------------------------- platform Super Admin shell
HisAccess::configure($authz, static function () use (&$context): ?array {
    return $context;
}, static fn (): bool => true);
$as(4, 0);
$assert(HisAccess::platformAdminShell() && HisAccess::canOpenShell(), 'platform Super Admin opens HIS shell without a company');
$assert(HisAccess::canOpenModule('patients') && HisAccess::canOpenModule('audit'), 'platform Super Admin opens HIS module shells');
$assert(HisAccess::clinicalOpen() === false, 'platform Super Admin shell keeps clinical charts closed');
$platformSidebar = $renderSidebar();
$assert(str_contains($platformSidebar, 'data-his-nav-group="overview"'), 'platform Super Admin sees HIS sidebar');
$assert(str_contains($platformSidebar, 'href="his"') || str_contains($platformSidebar, 'his_nav_home'), 'platform Super Admin sidebar includes HIS home');
putenv('RATEB_HIS_ACCESS_DISABLED=1');
$assert(HisAccess::canOpenShell() === false && $renderSidebar() === '', 'kill switch hides HIS from the platform Super Admin');
putenv('RATEB_HIS_ACCESS_DISABLED');
HisAccess::configure($authz, static function () use (&$context): ?array {
    return $context;
});

$as(1, 1, 3);
$assert(HisAccess::canOpenShell() === false, 'active facility from another tenant denies shell');
$assert($renderSidebar() === '', 'foreign facility hides HIS sidebar');

$as(6, 1, 1);
$assert(HisAccess::canOpenShell() === false, 'branch-restricted user denied outside assigned facility');
$as(6, 1, 2);
$assert(HisAccess::canOpenShell() && HisAccess::canOpenModule('patients'), 'branch-restricted user allowed in assigned facility');

// ------------------------------------------------------------- authorized physician
$as(1, 1, 1);
$assert(HisAccess::canOpenShell(), 'physician opens shell in own tenant');
$assert(HisAccess::canOpenModule('notifications'), 'physician opens the personal HIS inbox');
foreach (['patients', 'encounters', 'orders', 'inpatient', 'specialty'] as $slug) {
    $assert(HisAccess::canOpenModule($slug), "physician opens {$slug}");
}
foreach (['audit', 'billing', 'pharmacy', 'laboratory', 'radiology', 'foundation', 'facility', 'integrations', 'appointments', 'practitioners', 'workforce'] as $slug) {
    $assert(HisAccess::canOpenModule($slug) === false, "physician denied {$slug}");
}
$assert(HisAccess::canOpenModule('not-a-module') === false, 'unknown module slug denied');
$assert(HisAccess::clinicalOpen() === false, 'clinical charts stay closed');

$html = $renderSidebar();
$assert(str_contains($html, 'data-his-nav-group="overview"'), 'authorized physician sees HIS sidebar');
$assert(str_contains($html, 'href="his/patients"'), 'sidebar links permitted module');
$assert(str_contains($html, 'href="his/notifications"'), 'sidebar links the personal HIS inbox');
$assert(!str_contains($html, 'href="his/audit"'), 'sidebar hides audit link without his.audit.view');
$assert(!str_contains($html, 'href="his/billing"'), 'sidebar hides billing link without his.billing.finalize');
$assert(!str_contains($html, 'href="his/foundation"'), 'sidebar hides foundation link without his.foundation.admin');
$assert(!str_contains($html, 'href="his/facility"'), 'sidebar hides clinic and facility setup without his.foundation.admin');
$assert(str_contains($html, 'data-his-nav-planned='), 'planned items stay labels');
$assert(!preg_match('/<a [^>]*href="his\/(audit|billing|foundation|facility|integrations|pharmacy|laboratory|radiology|appointments|practitioners|workforce)"/', $html), 'no denied module rendered as a link');
$assert(!str_contains($html, 'href="his/practitioners"'), 'sidebar hides practitioners without his.foundation.admin');
$assert(!str_contains($html, 'href="his/workforce"'), 'sidebar hides workforce without his.foundation.admin');

putenv('RATEB_HIS_ACCESS_DISABLED=1');
$assert(HisAccess::canOpenShell() === false && HisAccess::canOpenModule('patients') === false && $renderSidebar() === '',
    'operator kill switch hides HIS from an authorized user');
putenv('RATEB_HIS_ACCESS_DISABLED=0');
$assert(HisAccess::canOpenShell(), 'kill switch off restores normal authorization');
putenv('RATEB_HIS_ACCESS_DISABLED');

// ------------------------------------------------------------- tenant 2 system administrator
$as(3, 2, 3);
$assert(HisAccess::canOpenModule('audit') && HisAccess::canOpenModule('foundation') && HisAccess::canOpenModule('facility'), 'sysadmin opens audit, foundation, and facility setup');
$assert(HisModuleCatalog::permissionFor('facility') === 'his.foundation.admin' && HisModuleCatalog::permissionFor('foundation') === 'his.foundation.admin', 'facility and foundation use administration permission');
$assert(HisModuleCatalog::permissionFor('patients') === 'his.patient.read' && HisPermissionCatalog::isClinicalChartPermission('his.patient.read'), 'patient records stay on a clinical permission');
$assert(!HisPermissionCatalog::isClinicalChartPermission('his.foundation.admin'), 'foundation administration is not a clinical chart permission');
$assert(HisAccess::canOpenModule('practitioners'), 'sysadmin opens practitioners with foundation administration');
$assert(HisAccess::canOpenModule('workforce'), 'sysadmin opens workforce with foundation administration');
$assert(HisAccess::canOpenModule('patients') === false, 'sysadmin denied patients (no his.patient.read)');
$html = $renderSidebar();
$assert(str_contains($html, 'href="his/audit"') && str_contains($html, 'href="his/practitioners"') && str_contains($html, 'href="his/workforce"') && !str_contains($html, 'href="his/patients"'), 'sysadmin sidebar mirrors module permissions');

// ------------------------------------------------------------- authorizer unavailable
HisAccess::configure(new HisAuthorizationService(
    new class implements HisPermissionSource {
        public function slugsFor(int $userId, int $companyId): array
        {
            throw new RuntimeException('erp db down');
        }
    },
    new FakeHisScope([1 => 1])
), static fn (): array => ['user_id' => 1, 'company_id' => 1, 'branch_id' => null]);
$assert(HisAccess::canOpenShell() === false && $renderSidebar() === '', 'RBAC outage fails closed for shell and sidebar');
HisAccess::configure(null, null);

// ------------------------------------------------------------- wiring (source)
$controller = (string) file_get_contents($root . '/app/controllers/Company/HisController.php');
$assert(str_contains($controller, 'if (!HisAccess::canOpenShell())'), 'HIS index route gated by canOpenShell');
$assert(str_contains($controller, 'HisAccess::platformAdminShell() && HisAccess::context() === null'), 'platform Super Admin audit shell does not require a tenant company');
$assert(str_contains($controller, '!HisAccess::canOpenModule($slug)'), 'HIS module route gated by canOpenModule');
$assert(str_contains($controller, "HisAccess::canOpenModule((string) \$module['slug'])"), 'HIS home lists only permitted modules');
$assert(str_contains($controller, 'catch (HisAuditFailure)') && str_contains($controller, 'http_response_code(503)'), 'audited module fails closed when audit write fails');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$assert(substr_count($routes, '$hisMw);') === 40 && str_contains($routes, '$hisMw = rateb_erp_mw();') && str_contains($routes, 'charge-capture/save'), 'ERP auth/company middleware still wraps every HIS route');
$assert(str_contains($routes, 'patients/save') && str_contains($routes, 'encounters/save') && str_contains($routes, 'HisPatientController') && str_contains($routes, 'HisEncounterController'), 'patient and encounter writes are registered on the HIS routes');
$assert(str_contains($routes, 'service-catalog/save') && str_contains($routes, 'price-list/save') && str_contains($routes, 'HisPriceListController'), 'service catalog and price list writes are registered on the HIS routes');
$assert(str_contains($routes, 'facility/assign/update') && str_contains($routes, 'facility/assign/revoke') && str_contains($routes, 'facility/location/update'), 'facility assignment and location edits are registered on the HIS routes');
$assert(str_contains($routes, 'practitioners/save') && str_contains($routes, 'practitioners/assign-unit') && str_contains($routes, 'HisPractitionerController'), 'practitioner writes are registered on the HIS routes');
$assert(str_contains($routes, 'master-data/save') && str_contains($routes, 'HisMasterDataController'), 'master data writes are registered on the HIS routes');
$assert(str_contains($routes, 'approvals/act') && str_contains($routes, 'HisApprovalController'), 'approval actions are registered on the HIS routes');
$assert(str_contains($routes, 'audit/verify') && str_contains($routes, 'HisAuditController'), 'audit verification is registered on the HIS routes');
$assert(str_contains($routes, 'notifications/read') && str_contains($routes, 'HisNotificationController'), 'notification writes are registered on the HIS routes');
$assert(str_contains($routes, 'facility/department') && str_contains($routes, 'HisFacilityController'), 'facility writes are registered on the HIS routes');
$assert(str_contains($routes, 'documents/upload') && str_contains($routes, 'HisDocumentController'), 'document writes are registered on the HIS routes');
$access = (string) file_get_contents($root . '/app/His/HisAccess.php');
$assert(str_contains($access, 'function platformAdminShell'), 'HisAccess exposes an explicit platform Super Admin shell');
$assert(str_contains($access, 'rateb_is_platform_oversight_host'), 'platform HIS shell is limited to the main platform host');
$assert(!str_contains($access, 'hasAnyHisPermission') || str_contains($access, 'platformAdminShell'), 'tenant HIS grants stay separate from the platform shell');
$authzSrc = (string) file_get_contents($root . '/app/Foundation/HisAuthorizationService.php');
$assert(str_contains($authzSrc, 'Super Admin has no silent HIS access'), 'tenant HIS authorization still denies silent Super Admin grants');
$scopeSrc = (string) file_get_contents($root . '/app/Foundation/DatabaseHisScopeSource.php');
$assert(str_contains($scopeSrc, 'COALESCE(u.is_super_admin, 0) = 0'), 'Super Admin is still excluded from tenant HIS membership');
$assert(str_contains($access, 'HisAuthorizationService::forRuntime()'), 'HisAccess uses the runtime authorization service');
$sidebar = (string) file_get_contents($root . '/views/partials/sidebar-his-nav.php');
$assert(str_contains($sidebar, '\\Rateb\\App\\His\\HisAccess::canOpenShell()') && str_contains($sidebar, '\\Rateb\\App\\His\\HisAccess::canOpenModule('), 'sidebar uses the same shell + module rules');
$assert(str_contains($sidebar, 'rateb_nav_can(') && str_contains($sidebar, 'rateb_entity_perms('), 'ERP-linked sidebar items keep ERP permission checks');

echo "\nHIS authorization: {$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
