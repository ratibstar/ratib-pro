<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use PDOException;

/**
 * Shared organization model:
 * company = healthcare organization / tenant (ERP, admin_rateb-erp)
 * branch = facility (ERP, admin_rateb-erp)
 * HIS unit = department / clinic / unit / ward placed under a facility (HIS, admin_his)
 *
 * A HIS department is a placement of an existing ERP HR department (rateb_hr_departments)
 * in one facility. Its name stays in ERP; admin_his stores only the scalar reference.
 * Clinics, units, and wards are HIS-only locations under a department.
 *
 * OA-05 is unresolved: both multi-branch and multi-department complexes are supported.
 */
final class OrganizationStructureService
{
    public const LOCATION_TYPES = ['clinic', 'unit', 'ward'];

    public function __construct(private PDO $erp, private PDO $his)
    {
    }

    /** @return array<string, mixed>|null */
    public function organization(int $companyId): ?array
    {
        $stmt = $this->erp->prepare('SELECT id, name, slug, status FROM rateb_companies WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return list<array<string, mixed>> */
    public function facilities(int $companyId): array
    {
        $stmt = $this->erp->prepare(
            'SELECT id, company_id, name, code, status FROM rateb_branches WHERE company_id = :cid ORDER BY id'
        );
        $stmt->execute(['cid' => $companyId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> Active ERP HR departments for this tenant. Names stay in the ERP. */
    public function hrDepartments(int $companyId): array
    {
        $stmt = $this->erp->prepare(
            "SELECT id, name, code FROM rateb_hr_departments
             WHERE company_id = :cid AND status = 'active' ORDER BY name, id"
        );
        $stmt->execute(['cid' => $companyId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string, mixed>> Active non-super-admin users of this tenant. */
    public function tenantUsers(int $companyId): array
    {
        $stmt = $this->erp->prepare(
            "SELECT id, name FROM rateb_users
             WHERE company_id = :cid AND status = 'active' AND COALESCE(is_super_admin, 0) = 0
             ORDER BY name, id"
        );
        $stmt->execute(['cid' => $companyId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Platform oversight list. Read-only ERP companies and their branch counts.
     * Does not read HIS org units and does not grant tenant HIS access.
     *
     * @return list<array<string, mixed>>
     */
    public function platformFacilities(): array
    {
        $stmt = $this->erp->query(
            "SELECT c.id, c.name, c.status,
                    (SELECT COUNT(*) FROM rateb_branches b WHERE b.company_id = c.id) AS facility_count
             FROM rateb_companies c
             ORDER BY c.id
             LIMIT 200"
        );

        return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }

    public function createDepartment(
        int $companyId,
        int $branchId,
        int $hrDepartmentId,
        string $code,
        ?int $actorUserId = null
    ): int {
        $this->assertFacilityOwned($companyId, $branchId);
        $this->assertHrDepartmentOwned($companyId, $hrDepartmentId);

        return $this->insertUnit($companyId, $branchId, null, 'department', $hrDepartmentId, $code, null, null, $actorUserId);
    }

    public function createLocation(
        int $companyId,
        int $branchId,
        int $parentUnitId,
        string $unitType,
        string $code,
        string $name,
        ?string $nameAr = null,
        ?int $actorUserId = null
    ): int {
        $unitType = strtolower(trim($unitType));
        if (!in_array($unitType, self::LOCATION_TYPES, true)) {
            throw new \InvalidArgumentException('invalid_unit_type');
        }
        if (trim($name) === '') {
            throw new \InvalidArgumentException('name_required');
        }
        $this->assertFacilityOwned($companyId, $branchId);
        $parent = $this->unit($companyId, $parentUnitId);
        if ($parent === null || (int) $parent['branch_id'] !== $branchId) {
            throw new \RuntimeException('parent_unit_mismatch');
        }

        return $this->insertUnit($companyId, $branchId, $parentUnitId, $unitType, null, $code, $name, $nameAr, $actorUserId);
    }

    /** @return list<array<string, mixed>> Units with display names resolved from ERP for departments. */
    public function unitsForFacility(int $companyId, int $branchId): array
    {
        $this->assertFacilityOwned($companyId, $branchId);
        $stmt = $this->his->prepare(
            'SELECT * FROM his_org_units WHERE company_id = :cid AND branch_id = :bid ORDER BY id'
        );
        $stmt->execute(['cid' => $companyId, 'bid' => $branchId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $hrIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) ($row['hr_department_id'] ?? 0),
            $rows
        ))));
        $hrNames = [];
        if ($hrIds !== []) {
            $marks = implode(',', array_fill(0, count($hrIds), '?'));
            $hr = $this->erp->prepare(
                "SELECT id, name FROM rateb_hr_departments WHERE company_id = ? AND id IN ({$marks})"
            );
            $hr->execute(array_merge([$companyId], $hrIds));
            foreach ($hr->fetchAll(PDO::FETCH_ASSOC) ?: [] as $dept) {
                $hrNames[(int) $dept['id']] = (string) $dept['name'];
            }
        }

        foreach ($rows as &$row) {
            $hrId = (int) ($row['hr_department_id'] ?? 0);
            $row['display_name'] = $hrId > 0 ? ($hrNames[$hrId] ?? null) : $row['name'];
        }
        unset($row);

        return $rows;
    }

    public function setUnitStatus(int $companyId, int $orgUnitId, string $status): void
    {
        $status = strtolower(trim($status));
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new \InvalidArgumentException('invalid_status');
        }
        $unit = $this->unit($companyId, $orgUnitId);
        if ($unit === null) {
            throw new \RuntimeException('org_unit_tenant_mismatch');
        }
        $stmt = $this->his->prepare(
            'UPDATE his_org_units SET status = :st WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute(['st' => $status, 'id' => $orgUnitId, 'cid' => $companyId]);
    }

    /** @return list<array<string, mixed>> */
    public function assignmentsForFacility(int $companyId, int $branchId): array
    {
        $this->assertFacilityOwned($companyId, $branchId);
        $stmt = $this->his->prepare(
            'SELECT user_id, org_unit_id, branch_id FROM his_user_unit_assignments
             WHERE company_id = :cid AND branch_id = :bid ORDER BY org_unit_id, user_id'
        );
        $stmt->execute(['cid' => $companyId, 'bid' => $branchId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $names = [];
        foreach ($this->tenantUsers($companyId) as $user) {
            $names[(int) $user['id']] = (string) $user['name'];
        }
        foreach ($rows as &$row) {
            $row['user_name'] = $names[(int) $row['user_id']] ?? null;
        }
        unset($row);

        return $rows;
    }

    public function assignUserToUnit(int $companyId, int $userId, int $orgUnitId): void
    {
        $user = $this->erp->prepare(
            "SELECT 1 FROM rateb_users WHERE id = :uid AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $user->execute(['uid' => $userId, 'cid' => $companyId]);
        if (!$user->fetchColumn()) {
            throw new \RuntimeException('user_tenant_mismatch');
        }
        $unit = $this->unit($companyId, $orgUnitId);
        if ($unit === null) {
            throw new \RuntimeException('org_unit_tenant_mismatch');
        }
        $stmt = $this->his->prepare(
            'INSERT IGNORE INTO his_user_unit_assignments (company_id, branch_id, user_id, org_unit_id)
             VALUES (:cid, :bid, :uid, :oid)'
        );
        $stmt->execute(['cid' => $companyId, 'bid' => (int) $unit['branch_id'], 'uid' => $userId, 'oid' => $orgUnitId]);
    }

    /** @return array<string, mixed>|null */
    public function unit(int $companyId, int $orgUnitId): ?array
    {
        $stmt = $this->his->prepare('SELECT * FROM his_org_units WHERE id = :id AND company_id = :cid LIMIT 1');
        $stmt->execute(['id' => $orgUnitId, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private function insertUnit(
        int $companyId,
        int $branchId,
        ?int $parentId,
        string $unitType,
        ?int $hrDepartmentId,
        string $code,
        ?string $name,
        ?string $nameAr,
        ?int $actorUserId
    ): int {
        $code = trim($code);
        if ($code === '') {
            throw new \InvalidArgumentException('code_required');
        }
        $stmt = $this->his->prepare(
            "INSERT INTO his_org_units
             (company_id, branch_id, parent_id, unit_type, hr_department_id, code, name, name_ar, status, created_by_user_id)
             VALUES (:cid, :bid, :pid, :typ, :hr, :code, :name, :name_ar, 'active', :actor)"
        );
        try {
            $stmt->execute([
                'cid' => $companyId,
                'bid' => $branchId,
                'pid' => $parentId,
                'typ' => $unitType,
                'hr' => $hrDepartmentId,
                'code' => $code,
                'name' => $name !== null ? trim($name) : null,
                'name_ar' => $nameAr,
                'actor' => $actorUserId,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new \RuntimeException('org_unit_duplicate', 0, $e);
            }
            throw $e;
        }

        return (int) $this->his->lastInsertId();
    }

    private function assertFacilityOwned(int $companyId, int $branchId): void
    {
        $stmt = $this->erp->prepare(
            "SELECT id FROM rateb_branches WHERE id = :bid AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['bid' => $branchId, 'cid' => $companyId]);
        if (!$stmt->fetchColumn()) {
            throw new \RuntimeException('facility_tenant_mismatch');
        }
    }

    private function assertHrDepartmentOwned(int $companyId, int $hrDepartmentId): void
    {
        $stmt = $this->erp->prepare(
            "SELECT id FROM rateb_hr_departments WHERE id = :id AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['id' => $hrDepartmentId, 'cid' => $companyId]);
        if (!$stmt->fetchColumn()) {
            throw new \RuntimeException('hr_department_tenant_mismatch');
        }
    }
}
