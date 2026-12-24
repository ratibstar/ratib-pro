<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use Rateb\App\Core\Database;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * HIS authorization is deny-by-default.
 * - Only catalog `his.*` slugs are grantable; ERP slugs never satisfy a HIS check.
 * - Grants come from tenant-owned roles only. Super Admin has no silent HIS access.
 * - Facility scope follows ERP branch assignment; department scope follows admin_his unit assignment.
 * - Any lookup failure denies.
 */
final class HisAuthorizationService
{
    private const MAX_UNIT_DEPTH = 16;

    /** @var array<string, list<string>> */
    private array $permissionCache = [];

    public function __construct(
        private HisPermissionSource $permissions,
        private HisScopeSource $scope
    ) {
    }

    public static function forRuntime(): self
    {
        $erp = Database::connection();

        return new self(
            new ErpRbacHisPermissionSource($erp),
            new DatabaseHisScopeSource($erp, static fn () => HisDatabase::connection())
        );
    }

    /** @return list<string> */
    public function permissionsFor(int $userId, int $companyId): array
    {
        if ($userId < 1 || $companyId < 1) {
            return [];
        }
        $key = $userId . ':' . $companyId;
        if (isset($this->permissionCache[$key])) {
            return $this->permissionCache[$key];
        }
        try {
            $granted = $this->scope->tenantMembership($userId, $companyId)
                ? array_values(array_intersect(HisPermissionCatalog::slugs(), $this->permissions->slugsFor($userId, $companyId)))
                : [];
        } catch (Throwable) {
            $granted = [];
        }

        return $this->permissionCache[$key] = $granted;
    }

    public function hasAnyHisPermission(int $userId, int $companyId): bool
    {
        return $this->permissionsFor($userId, $companyId) !== [];
    }

    public function can(
        int $userId,
        int $companyId,
        string $permissionSlug,
        ?int $branchId = null,
        ?int $unitId = null
    ): bool {
        if (!HisPermissionCatalog::isHisPermission($permissionSlug)) {
            return false;
        }
        if (!in_array($permissionSlug, $this->permissionsFor($userId, $companyId), true)) {
            return false;
        }
        if ($branchId !== null && !$this->canAccessFacility($userId, $companyId, $branchId)) {
            return false;
        }
        if ($unitId !== null && !$this->canAccessUnit($userId, $companyId, $unitId, $branchId)) {
            return false;
        }

        return true;
    }

    public function canAccessFacility(int $userId, int $companyId, int $branchId): bool
    {
        if ($userId < 1 || $companyId < 1 || $branchId < 1) {
            return false;
        }
        try {
            if (!$this->scope->tenantMembership($userId, $companyId)
                || !$this->scope->facilityInTenant($companyId, $branchId)) {
                return false;
            }
            $allowed = $this->scope->userFacilityIds($userId, $companyId);
        } catch (Throwable) {
            return false;
        }

        return $allowed === null || in_array($branchId, $allowed, true);
    }

    /** User must be assigned to the unit or one of its parent units, inside an accessible facility. */
    public function canAccessUnit(int $userId, int $companyId, int $unitId, ?int $branchId = null): bool
    {
        if ($unitId < 1) {
            return false;
        }
        try {
            $unit = $this->scope->unit($companyId, $unitId);
            if ($unit === null) {
                return false;
            }
            if ($branchId !== null && $unit['branch_id'] !== $branchId) {
                return false;
            }
            if (!$this->canAccessFacility($userId, $companyId, $unit['branch_id'])) {
                return false;
            }
            $assigned = $this->scope->userUnitIds($userId, $companyId);
            if ($assigned === []) {
                return false;
            }
            $current = $unit;
            for ($depth = 0; $current !== null && $depth < self::MAX_UNIT_DEPTH; $depth++) {
                if (in_array($current['id'], $assigned, true)) {
                    return true;
                }
                $current = $current['parent_id'] !== null
                    ? $this->scope->unit($companyId, $current['parent_id'])
                    : null;
                if ($current !== null && $current['branch_id'] !== $unit['branch_id']) {
                    return false;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    public function assertClinicalAccessAllowed(): void
    {
        if (!HealthcareMode::enabled()) {
            throw new \RuntimeException('clinical_access_blocked_healthcare_mode_off');
        }
    }
}
