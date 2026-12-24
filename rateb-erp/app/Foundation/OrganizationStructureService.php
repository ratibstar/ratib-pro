<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;

/**
 * Shared organization model:
 * company = healthcare organization / tenant
 * branch = facility / hospital / clinic / lab / radiology site
 * org unit = department, clinic, unit, or ward under a facility
 *
 * OA-05 is unresolved: both multi-branch and multi-department complexes are supported.
 */
final class OrganizationStructureService
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array<string, mixed>|null */
    public function organization(int $companyId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, slug, status FROM rateb_companies WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function facilities(int $companyId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, company_id, name, code, status FROM rateb_branches WHERE company_id = :cid ORDER BY id'
        );
        $stmt->execute(['cid' => $companyId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function createUnit(
        int $companyId,
        int $branchId,
        string $unitType,
        string $code,
        string $name,
        ?int $parentId = null,
        ?string $nameAr = null
    ): int {
        $this->assertFacilityOwned($companyId, $branchId);
        $unitType = strtolower(trim($unitType));
        if (!in_array($unitType, ['department', 'clinic', 'unit', 'ward'], true)) {
            throw new \InvalidArgumentException('invalid_unit_type');
        }
        if ($parentId !== null) {
            $this->assertUnitOwned($companyId, $branchId, $parentId);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO rateb_org_units (company_id, branch_id, parent_id, unit_type, code, name, name_ar, status)
             VALUES (:cid, :bid, :pid, :typ, :code, :name, :name_ar, \'active\')'
        );
        $stmt->execute([
            'cid' => $companyId,
            'bid' => $branchId,
            'pid' => $parentId,
            'typ' => $unitType,
            'code' => trim($code),
            'name' => trim($name),
            'name_ar' => $nameAr,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function unitsForFacility(int $companyId, int $branchId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM rateb_org_units WHERE company_id = :cid AND branch_id = :bid ORDER BY id'
        );
        $stmt->execute(['cid' => $companyId, 'bid' => $branchId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function assignUserToUnit(int $companyId, int $userId, int $orgUnitId): void
    {
        $unit = $this->unit($orgUnitId);
        if ($unit === null || (int) $unit['company_id'] !== $companyId) {
            throw new \RuntimeException('org_unit_tenant_mismatch');
        }
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO rateb_user_org_units (user_id, org_unit_id, company_id) VALUES (:uid, :oid, :cid)'
        );
        $stmt->execute(['uid' => $userId, 'oid' => $orgUnitId, 'cid' => $companyId]);
    }

    public function userCanAccessFacility(int $companyId, int $userId, int $branchId, bool $accessAllBranches): bool
    {
        $this->assertFacilityOwned($companyId, $branchId);
        if ($accessAllBranches) {
            return true;
        }
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM rateb_user_org_units uou
             JOIN rateb_org_units ou ON ou.id = uou.org_unit_id
             WHERE uou.company_id = :cid AND uou.user_id = :uid AND ou.branch_id = :bid
             LIMIT 1'
        );
        $stmt->execute(['cid' => $companyId, 'uid' => $userId, 'bid' => $branchId]);

        return (bool) $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function unit(int $orgUnitId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM rateb_org_units WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $orgUnitId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private function assertFacilityOwned(int $companyId, int $branchId): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM rateb_branches WHERE id = :bid AND company_id = :cid LIMIT 1'
        );
        $stmt->execute(['bid' => $branchId, 'cid' => $companyId]);
        if (!$stmt->fetchColumn()) {
            throw new \RuntimeException('facility_tenant_mismatch');
        }
    }

    private function assertUnitOwned(int $companyId, int $branchId, int $unitId): void
    {
        $unit = $this->unit($unitId);
        if ($unit === null || (int) $unit['company_id'] !== $companyId || (int) $unit['branch_id'] !== $branchId) {
            throw new \RuntimeException('parent_unit_mismatch');
        }
    }
}
