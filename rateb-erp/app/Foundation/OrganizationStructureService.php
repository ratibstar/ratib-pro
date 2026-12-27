<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use PDOException;

/**
 * Shared organization model:
 * company = healthcare organization / tenant (ERP, admin_rateb-erp)
 * branch = facility (ERP, admin_rateb-erp)
 * HIS unit = department / clinic / unit / ward / laboratory / radiology / pharmacy /
 * theatre / emergency placed under a facility (HIS, admin_his)
 *
 * A HIS department is a placement of an existing ERP HR department (rateb_hr_departments)
 * in one facility. Its name stays in ERP; admin_his stores only the scalar reference.
 * Clinics, units, wards, and specialized locations are HIS-only rows under a department.
 *
 * OA-05: a medical complex is one company. Each ERP branch is an independently scoped
 * healthcare facility. Departments and locations belong to that facility.
 */
final class OrganizationStructureService
{
    public const LOCATION_TYPES = [
        'clinic',
        'unit',
        'ward',
        'laboratory',
        'radiology',
        'pharmacy',
        'theatre',
        'emergency',
    ];

    public const UNIT_TYPES = [
        'department',
        'clinic',
        'unit',
        'ward',
        'laboratory',
        'radiology',
        'pharmacy',
        'theatre',
        'emergency',
    ];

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

    public static function isUnitType(string $unitType): bool
    {
        return in_array(strtolower(trim($unitType)), self::UNIT_TYPES, true);
    }

    public static function isLocationType(string $unitType): bool
    {
        return in_array(strtolower(trim($unitType)), self::LOCATION_TYPES, true);
    }

    /** @return list<array<string, mixed>> Units with display names resolved from ERP for departments. */
    public function unitsForFacility(int $companyId, int $branchId, ?string $unitType = null): array
    {
        $this->assertFacilityOwned($companyId, $branchId);
        $stmt = $this->his->prepare(
            'SELECT * FROM his_org_units WHERE company_id = :cid AND branch_id = :bid ORDER BY id'
        );
        $stmt->execute(['cid' => $companyId, 'bid' => $branchId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $filter = $unitType !== null ? strtolower(trim($unitType)) : '';
        if ($filter !== '' && self::isUnitType($filter)) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => (string) ($row['unit_type'] ?? '') === $filter
            ));
        }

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
        $unitNames = $this->unitNameIndex($companyId);
        $facilityName = $this->facilityNameIndex($companyId)[$branchId] ?? '';
        foreach ($rows as &$row) {
            $unitId = (int) $row['org_unit_id'];
            $row['user_name'] = $names[(int) $row['user_id']] ?? null;
            $row['unit_name'] = $unitNames[$unitId] ?? '';
            $row['facility_name'] = $facilityName;
        }
        unset($row);

        return $rows;
    }

    public function assignUserToUnit(int $companyId, int $userId, int $orgUnitId): void
    {
        $this->assertAssignableUser($companyId, $userId);
        $unit = $this->activeUnit($companyId, $orgUnitId);
        $stmt = $this->his->prepare(
            'INSERT IGNORE INTO his_user_unit_assignments (company_id, branch_id, user_id, org_unit_id)
             VALUES (:cid, :bid, :uid, :oid)'
        );
        $stmt->execute(['cid' => $companyId, 'bid' => (int) $unit['branch_id'], 'uid' => $userId, 'oid' => $orgUnitId]);
    }

    public function reassignUserUnit(int $companyId, int $userId, int $fromUnitId, int $toUnitId): void
    {
        if ($fromUnitId === $toUnitId) {
            throw new \InvalidArgumentException('assignment_unchanged');
        }
        $this->assertAssignableUser($companyId, $userId);
        $from = $this->unit($companyId, $fromUnitId);
        $to = $this->activeUnit($companyId, $toUnitId);
        if ($from === null) {
            throw new \RuntimeException('org_unit_tenant_mismatch');
        }
        if ((int) $from['branch_id'] !== (int) $to['branch_id']) {
            throw new \RuntimeException('assignment_facility_mismatch');
        }
        $existing = $this->his->prepare(
            'SELECT 1 FROM his_user_unit_assignments
             WHERE company_id = :cid AND user_id = :uid AND org_unit_id = :oid LIMIT 1'
        );
        $existing->execute(['cid' => $companyId, 'uid' => $userId, 'oid' => $fromUnitId]);
        if (!$existing->fetchColumn()) {
            throw new \RuntimeException('assignment_not_found');
        }
        $this->his->beginTransaction();
        try {
            $delete = $this->his->prepare(
                'DELETE FROM his_user_unit_assignments
                 WHERE company_id = :cid AND user_id = :uid AND org_unit_id = :oid'
            );
            $delete->execute(['cid' => $companyId, 'uid' => $userId, 'oid' => $fromUnitId]);
            $insert = $this->his->prepare(
                'INSERT INTO his_user_unit_assignments (company_id, branch_id, user_id, org_unit_id)
                 VALUES (:cid, :bid, :uid, :oid)'
            );
            $insert->execute([
                'cid' => $companyId,
                'bid' => (int) $to['branch_id'],
                'uid' => $userId,
                'oid' => $toUnitId,
            ]);
            $this->his->commit();
        } catch (\Throwable $e) {
            if ($this->his->inTransaction()) {
                $this->his->rollBack();
            }
            throw $e;
        }
    }

    /** Restores an assignment after an audit write fails. Does not require the unit to stay active. */
    public function restoreUserUnitAssignment(int $companyId, int $userId, int $orgUnitId): void
    {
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

    public function revokeUserFromUnit(int $companyId, int $userId, int $orgUnitId): void
    {
        $unit = $this->unit($companyId, $orgUnitId);
        if ($unit === null) {
            throw new \RuntimeException('org_unit_tenant_mismatch');
        }
        $stmt = $this->his->prepare(
            'DELETE FROM his_user_unit_assignments
             WHERE company_id = :cid AND user_id = :uid AND org_unit_id = :oid'
        );
        $stmt->execute(['cid' => $companyId, 'uid' => $userId, 'oid' => $orgUnitId]);
        if ($stmt->rowCount() < 1) {
            throw new \RuntimeException('assignment_not_found');
        }
    }

    public function updateLocationNames(int $companyId, int $orgUnitId, string $name, ?string $nameAr): void
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException('name_required');
        }
        $unit = $this->unit($companyId, $orgUnitId);
        if ($unit === null) {
            throw new \RuntimeException('org_unit_tenant_mismatch');
        }
        if ((string) ($unit['unit_type'] ?? '') === 'department') {
            throw new \RuntimeException('department_name_from_hr');
        }
        $arabic = $nameAr !== null ? trim($nameAr) : '';
        $stmt = $this->his->prepare(
            "UPDATE his_org_units SET name = :name, name_ar = :name_ar
             WHERE id = :id AND company_id = :cid AND unit_type <> 'department'"
        );
        $stmt->execute([
            'name' => $name,
            'name_ar' => $arabic !== '' ? $arabic : null,
            'id' => $orgUnitId,
            'cid' => $companyId,
        ]);
    }

    /** @return array<int, string> */
    public function facilityNameIndex(int $companyId): array
    {
        $names = [];
        foreach ($this->facilities($companyId) as $facility) {
            $names[(int) $facility['id']] = (string) ($facility['name'] ?? '');
        }

        return $names;
    }

    /** @return array<int, string> */
    public function unitNameIndex(int $companyId): array
    {
        $stmt = $this->his->prepare(
            'SELECT id, branch_id, unit_type, hr_department_id, name, name_ar, code
             FROM his_org_units WHERE company_id = :cid ORDER BY id'
        );
        $stmt->execute(['cid' => $companyId]);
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
        $names = [];
        foreach ($rows as $row) {
            $hrId = (int) ($row['hr_department_id'] ?? 0);
            $display = $hrId > 0 ? (string) ($hrNames[$hrId] ?? '') : trim((string) ($row['name'] ?? ''));
            if ($display === '') {
                $display = (string) ($row['code'] ?? '');
            }
            $names[(int) $row['id']] = $display;
        }

        return $names;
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

    private function assertAssignableUser(int $companyId, int $userId): void
    {
        $user = $this->erp->prepare(
            "SELECT 1 FROM rateb_users WHERE id = :uid AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $user->execute(['uid' => $userId, 'cid' => $companyId]);
        if (!$user->fetchColumn()) {
            throw new \RuntimeException('user_tenant_mismatch');
        }
    }

    /** @return array<string, mixed> */
    private function activeUnit(int $companyId, int $orgUnitId): array
    {
        $unit = $this->unit($companyId, $orgUnitId);
        if ($unit === null) {
            throw new \RuntimeException('org_unit_tenant_mismatch');
        }
        if ((string) ($unit['status'] ?? '') !== 'active') {
            throw new \RuntimeException('org_unit_inactive');
        }

        return $unit;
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
