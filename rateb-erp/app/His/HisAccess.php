<?php
declare(strict_types=1);

namespace Rateb\App\His;

use Closure;
use Rateb\App\Core\Auth;
use Rateb\App\Core\BranchContext;
use Rateb\App\Foundation\HisAuthorizationService;
use Throwable;

/**
 * Request-level HIS access built on HisAuthorizationService.
 * Tenant users need an authenticated ERP session, a resolved company, and an explicit
 * tenant-scoped `his.*` grant. The active facility (ERP branch filter) must be accessible.
 * The platform Super Admin on the main platform host may open the HIS shell and module
 * pages so the medical system is present on the company-registration platform.
 * A company administrator may open the HIS shell and the sections enabled for that company,
 * so company permissions control what the company sees. Staff still need a `his.*` grant.
 * Neither shell grants tenant `his.*` permissions or opens clinical charts.
 */
final class HisAccess
{
    private static ?HisAuthorizationService $authorizer = null;

    /** @var (Closure(): ?array{user_id:int, company_id:int, branch_id:?int})|null */
    private static ?Closure $contextResolver = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $platformShellResolver = null;

    /** @var (Closure(): bool)|null */
    private static ?Closure $companyAdminShellResolver = null;

    /** @var (Closure(int, ?string): bool)|null */
    private static ?Closure $companyEntitlementResolver = null;

    /**
     * Composition seam. The authorizer still evaluates every rule; nothing here grants access.
     *
     * @param (Closure(): ?array{user_id:int, company_id:int, branch_id:?int})|null $contextResolver
     * @param (Closure(): bool)|null $platformShellResolver
     */
    public static function configure(
        ?HisAuthorizationService $authorizer,
        ?Closure $contextResolver = null,
        ?Closure $platformShellResolver = null
    ): void {
        self::$authorizer = $authorizer;
        self::$contextResolver = $contextResolver;
        self::$platformShellResolver = $platformShellResolver;
        self::$companyAdminShellResolver = null;
        self::$companyEntitlementResolver = null;
    }

    /** @param (Closure(): bool)|null $resolver */
    public static function configureCompanyAdminShell(?Closure $resolver): void
    {
        self::$companyAdminShellResolver = $resolver;
    }

    /** @param (Closure(int, ?string): bool)|null $resolver */
    public static function configureCompanyEntitlement(?Closure $resolver): void
    {
        self::$companyEntitlementResolver = $resolver;
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int}|null */
    public static function context(): ?array
    {
        if (self::$contextResolver !== null) {
            $ctx = (self::$contextResolver)();
        } else {
            $ctx = self::requestContext();
        }
        if (!is_array($ctx) || (int) ($ctx['user_id'] ?? 0) < 1 || (int) ($ctx['company_id'] ?? 0) < 1) {
            return null;
        }
        $branch = $ctx['branch_id'] ?? null;

        return [
            'user_id' => (int) $ctx['user_id'],
            'company_id' => (int) $ctx['company_id'],
            'branch_id' => $branch !== null && (int) $branch > 0 ? (int) $branch : null,
        ];
    }

    /**
     * Rollback switch: RATEB_HIS_ACCESS_DISABLED (define() in config/env/* or process env) hides
     * HIS for everyone without touching any data. It can only deny, never grant.
     */
    public static function disabledByOperator(): bool
    {
        if (defined('RATEB_HIS_ACCESS_DISABLED')) {
            return (bool) constant('RATEB_HIS_ACCESS_DISABLED');
        }
        $flag = getenv('RATEB_HIS_ACCESS_DISABLED');

        return $flag !== false && in_array(strtolower(trim($flag)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function canOpenShell(): bool
    {
        if (self::disabledByOperator()) {
            return false;
        }
        if (self::platformAdminShell()) {
            return true;
        }
        $ctx = self::context();
        if ($ctx === null) {
            return false;
        }
        if (!self::companyAllows($ctx['company_id'], null)) {
            return false;
        }
        if (self::companyAdminShell()) {
            return self::facilityAllowed($ctx);
        }
        $authz = self::authorizer();
        if ($authz === null || !$authz->hasAnyHisPermission($ctx['user_id'], $ctx['company_id'])) {
            return false;
        }

        return self::facilityAllowed($ctx);
    }

    public static function canOpenModule(string $slug): bool
    {
        if ($slug === 'notifications') {
            return self::canOpenShell() && self::sectionAllowed($slug);
        }
        if ($slug === 'price-list') {
            if (!self::canOpenShell() || !self::sectionAllowed($slug)) {
                return false;
            }
            if (self::platformAdminShell() || self::companyAdminShell()) {
                return true;
            }
            $ctx = self::context();
            $authz = self::authorizer();

            return $ctx !== null && $authz !== null && (
                $authz->can($ctx['user_id'], $ctx['company_id'], 'his.foundation.admin', $ctx['branch_id'])
                || $authz->can($ctx['user_id'], $ctx['company_id'], 'his.billing.finalize', $ctx['branch_id'])
            );
        }
        $permission = HisModuleCatalog::permissionFor($slug);
        if ($permission === null || !self::canOpenShell() || !self::sectionAllowed($slug)) {
            return false;
        }
        if (self::platformAdminShell() || self::companyAdminShell()) {
            return true;
        }
        $ctx = self::context();
        $authz = self::authorizer();

        return $ctx !== null && $authz !== null
            && $authz->can($ctx['user_id'], $ctx['company_id'], $permission, $ctx['branch_id']);
    }

    public static function canOpenNavItem(string $itemId): bool
    {
        if (!self::canOpenShell()) {
            return false;
        }
        if (self::platformAdminShell() || self::companyAdminShell()) {
            $module = HisCompanyEntitlement::moduleForNavItem($itemId);

            return self::sectionAllowed($module !== '' ? $module : $itemId) || self::navItemAllowed($itemId);
        }
        $ctx = self::context();
        if ($ctx === null) {
            return false;
        }
        if (self::$companyEntitlementResolver !== null) {
            $module = HisCompanyEntitlement::moduleForNavItem($itemId);

            return (bool) (self::$companyEntitlementResolver)($ctx['company_id'], $module !== '' ? $module : $itemId);
        }
        if (self::$contextResolver !== null) {
            return true;
        }

        return HisCompanyEntitlement::runtimeCompanyHasNavItem($ctx['company_id'], $itemId);
    }

    private static function sectionAllowed(string $slug): bool
    {
        if (self::platformAdminShell()) {
            return true;
        }
        $ctx = self::context();

        return $ctx !== null && self::companyAllows($ctx['company_id'], $slug);
    }

    private static function companyAllows(int $companyId, ?string $slug): bool
    {
        if (self::$companyEntitlementResolver !== null) {
            return (bool) (self::$companyEntitlementResolver)($companyId, $slug);
        }
        // Composed authorization tests keep the previous grant rules unless a ceiling is injected.
        if (self::$contextResolver !== null) {
            return true;
        }
        if ($slug === null) {
            return HisCompanyEntitlement::runtimeCompanyHasHis($companyId);
        }

        return HisCompanyEntitlement::runtimeCompanyHasSection($companyId, $slug);
    }

    /**
     * Company administrator shell. Opens the medical system for the company that enabled it.
     * This is not a `his.*` grant and does not open clinical charts.
     */
    public static function companyAdminShell(): bool
    {
        if (self::disabledByOperator() || self::platformAdminShell()) {
            return false;
        }
        if (self::$companyAdminShellResolver !== null) {
            return (bool) (self::$companyAdminShellResolver)();
        }
        // Composed authorization tests keep staff grant rules unless a company-admin shell is injected.
        if (self::$contextResolver !== null) {
            return false;
        }
        if (!class_exists(Auth::class) || !Auth::check()) {
            return false;
        }
        $ctx = self::context();
        if ($ctx === null) {
            return false;
        }

        return self::userAdministersCompany($ctx['user_id'], $ctx['company_id']);
    }

    /**
     * Main-platform Super Admin shell. This is not a tenant HIS grant and does not open charts.
     */
    public static function platformAdminShell(): bool
    {
        if (self::disabledByOperator()) {
            return false;
        }
        if (self::$platformShellResolver !== null) {
            return (bool) (self::$platformShellResolver)();
        }
        if (!class_exists(Auth::class) || !Auth::check()) {
            return false;
        }
        if (!function_exists('rateb_is_super_admin') || !rateb_is_super_admin()) {
            return false;
        }

        return function_exists('rateb_is_platform_oversight_host') && rateb_is_platform_oversight_host();
    }

    public static function clinicalOpen(): bool
    {
        return false;
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private static function facilityAllowed(array $ctx): bool
    {
        if ($ctx['branch_id'] === null) {
            return true;
        }
        $authz = self::authorizer();

        return $authz !== null && $authz->canAccessFacility($ctx['user_id'], $ctx['company_id'], $ctx['branch_id']);
    }

    private static function navItemAllowed(string $itemId): bool
    {
        $ctx = self::context();
        if ($ctx === null) {
            return false;
        }
        if (self::$companyEntitlementResolver !== null) {
            $module = HisCompanyEntitlement::moduleForNavItem($itemId);

            return (bool) (self::$companyEntitlementResolver)($ctx['company_id'], $module !== '' ? $module : $itemId);
        }
        if (self::$contextResolver !== null) {
            return true;
        }

        return HisCompanyEntitlement::runtimeCompanyHasNavItem($ctx['company_id'], $itemId);
    }

    private static function userAdministersCompany(int $userId, int $companyId): bool
    {
        if ($userId < 1 || $companyId < 1) {
            return false;
        }
        if (function_exists('rateb_is_super_admin') && rateb_is_super_admin()) {
            return true;
        }
        try {
            $authz = new \Rateb\App\Services\AuthorizationService();
            if ($authz->userHasPermission($userId, 'access.manage')) {
                return true;
            }
            $role = $authz->findRoleBySlug('company-full-access', $companyId);
            if ($role === null) {
                return false;
            }

            return in_array((int) ($role['id'] ?? 0), $authz->getUserRoleIds($userId), true);
        } catch (Throwable) {
            return false;
        }
    }

    private static function authorizer(): ?HisAuthorizationService
    {
        if (self::$authorizer === null) {
            try {
                self::$authorizer = HisAuthorizationService::forRuntime();
            } catch (Throwable) {
                return null;
            }
        }

        return self::$authorizer;
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int}|null */
    private static function requestContext(): ?array
    {
        if (!class_exists(Auth::class) || !Auth::check()) {
            return null;
        }
        $user = Auth::user();
        $userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
        $companyId = function_exists('rateb_resolve_ops_company_id')
            ? (int) rateb_resolve_ops_company_id()
            : (int) ($_SESSION['rateb_company_id'] ?? 0);
        $branchId = class_exists(BranchContext::class) ? BranchContext::activeFilterBranchId() : null;

        return ['user_id' => $userId, 'company_id' => $companyId, 'branch_id' => $branchId];
    }
}
