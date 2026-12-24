<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/** Tenant, facility, and department facts used by HIS authorization. */
interface HisScopeSource
{
    /** User is active and belongs to the tenant (or is a Super Admin operating it); tenant is active. */
    public function tenantMembership(int $userId, int $companyId): bool;

    public function facilityInTenant(int $companyId, int $branchId): bool;

    /** @return list<int>|null Assigned facility ids inside the tenant, or null when the user is not branch-restricted. */
    public function userFacilityIds(int $userId, int $companyId): ?array;

    /** @return array{id:int, branch_id:int, parent_id:?int}|null Active HIS unit inside the tenant. */
    public function unit(int $companyId, int $unitId): ?array;

    /** @return list<int> HIS unit ids assigned to the user inside the tenant. */
    public function userUnitIds(int $userId, int $companyId): array;
}
