<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use PDOException;
use RuntimeException;

/**
 * ERP-owned map from an existing cost center to a HIS facility and organizational unit.
 * HIS facility id is the ERP branch id. Org unit ids are scalar references to admin_his.
 */
final class HisCostCenterMappingService
{
    public const UNIT_TYPES = ['department', 'clinic', 'unit', 'ward'];

    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<int>|null $allowedBranchIds null means every facility of the company
     * @return list<array<string, mixed>>
     */
    public function list(int $companyId, array $filters, ?array $allowedBranchIds): array
    {
        $where = ['m.company_id = :cid'];
        $params = ['cid' => $companyId];
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new RuntimeException('invalid_status');
            }
            $where[] = 'm.status = :st';
            $params['st'] = $status;
        }
        if ((int) ($filters['branch_id'] ?? 0) > 0) {
            $branchId = (int) $filters['branch_id'];
            if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
                return [];
            }
            $where[] = 'm.branch_id = :bid';
            $params['bid'] = $branchId;
        } elseif ($allowedBranchIds !== null) {
            if ($allowedBranchIds === []) {
                return [];
            }
            $parts = [];
            foreach (array_values($allowedBranchIds) as $i => $allowed) {
                $key = 'ab' . $i;
                $parts[] = ':' . $key;
                $params[$key] = $allowed;
            }
            $where[] = 'm.branch_id IN (' . implode(',', $parts) . ')';
        }

        $stmt = $this->erp->prepare(
            'SELECT m.id, m.company_id, m.branch_id, m.facility_id, m.org_unit_id, m.cost_center_id,
                    m.status, m.created_by_user_id, m.updated_by_user_id, m.created_at, m.updated_at,
                    cc.code AS cost_center_code, cc.name AS cost_center_name, cc.name_ar AS cost_center_name_ar,
                    b.name AS facility_name
             FROM rateb_his_cost_center_maps m
             INNER JOIN rateb_cost_centers cc ON cc.id = m.cost_center_id AND cc.company_id = m.company_id
             INNER JOIN rateb_branches b ON b.id = m.branch_id AND b.company_id = m.company_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY m.branch_id ASC, m.org_unit_id ASC, m.id ASC'
        );
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = $this->present($companyId, $row);
        }

        return $rows;
    }

    /** @param list<int>|null $allowedBranchIds */
    public function find(int $companyId, int $id, ?array $allowedBranchIds): ?array
    {
        $stmt = $this->erp->prepare(
            'SELECT m.id, m.company_id, m.branch_id, m.facility_id, m.org_unit_id, m.cost_center_id,
                    m.status, m.created_by_user_id, m.updated_by_user_id, m.created_at, m.updated_at,
                    cc.code AS cost_center_code, cc.name AS cost_center_name, cc.name_ar AS cost_center_name_ar,
                    b.name AS facility_name
             FROM rateb_his_cost_center_maps m
             INNER JOIN rateb_cost_centers cc ON cc.id = m.cost_center_id AND cc.company_id = m.company_id
             INNER JOIN rateb_branches b ON b.id = m.branch_id AND b.company_id = m.company_id
             WHERE m.id = :id AND m.company_id = :cid
             LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if ($allowedBranchIds !== null && !in_array((int) $row['branch_id'], $allowedBranchIds, true)) {
            return null;
        }

        return $this->present($companyId, $row);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    public function create(int $companyId, int $userId, array $input, ?array $allowedBranchIds): array
    {
        $data = $this->validated($companyId, $input, $allowedBranchIds, null);
        try {
            $stmt = $this->erp->prepare(
                'INSERT INTO rateb_his_cost_center_maps
                 (company_id, branch_id, facility_id, org_unit_id, cost_center_id, status, created_by_user_id, updated_by_user_id)
                 VALUES (:cid, :bid, :fid, :oid, :cc, \'active\', :uid, :uid2)'
            );
            $stmt->execute([
                'cid' => $companyId,
                'bid' => $data['branch_id'],
                'fid' => $data['facility_id'],
                'oid' => $data['org_unit_id'],
                'cc' => $data['cost_center_id'],
                'uid' => $userId > 0 ? $userId : null,
                'uid2' => $userId > 0 ? $userId : null,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new RuntimeException('duplicate_mapping', 0, $e);
            }
            throw $e;
        }

        $row = $this->find($companyId, (int) $this->erp->lastInsertId(), $allowedBranchIds);
        if ($row === null) {
            throw new RuntimeException('mapping_denied');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    public function update(int $companyId, int $userId, int $id, array $input, ?array $allowedBranchIds): array
    {
        $current = $this->find($companyId, $id, $allowedBranchIds);
        if ($current === null) {
            throw new RuntimeException('mapping_denied');
        }
        $input['branch_id'] = (int) $current['branch_id'];
        $input['facility_id'] = (int) $current['facility_id'];
        $input['org_unit_id'] = (int) ($input['org_unit_id'] ?? $current['org_unit_id']);
        $data = $this->validated($companyId, $input, $allowedBranchIds, $id);
        try {
            $stmt = $this->erp->prepare(
                'UPDATE rateb_his_cost_center_maps
                 SET org_unit_id = :oid, cost_center_id = :cc, updated_by_user_id = :uid
                 WHERE id = :id AND company_id = :cid'
            );
            $stmt->execute([
                'oid' => $data['org_unit_id'],
                'cc' => $data['cost_center_id'],
                'uid' => $userId > 0 ? $userId : null,
                'id' => $id,
                'cid' => $companyId,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new RuntimeException('duplicate_mapping', 0, $e);
            }
            throw $e;
        }

        $row = $this->find($companyId, $id, $allowedBranchIds);
        if ($row === null) {
            throw new RuntimeException('mapping_denied');
        }

        return $row;
    }

    /** @param list<int>|null $allowedBranchIds */
    public function setStatus(int $companyId, int $userId, int $id, string $status, ?array $allowedBranchIds): array
    {
        $status = strtolower(trim($status));
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('invalid_status');
        }
        $current = $this->find($companyId, $id, $allowedBranchIds);
        if ($current === null) {
            throw new RuntimeException('mapping_denied');
        }
        if ($status === 'active') {
            $this->validated($companyId, [
                'branch_id' => (int) $current['branch_id'],
                'facility_id' => (int) $current['facility_id'],
                'org_unit_id' => (int) $current['org_unit_id'],
                'cost_center_id' => (int) $current['cost_center_id'],
            ], $allowedBranchIds, $id);
        }
        try {
            $stmt = $this->erp->prepare(
                'UPDATE rateb_his_cost_center_maps
                 SET status = :st, updated_by_user_id = :uid
                 WHERE id = :id AND company_id = :cid'
            );
            $stmt->execute([
                'st' => $status,
                'uid' => $userId > 0 ? $userId : null,
                'id' => $id,
                'cid' => $companyId,
            ]);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new RuntimeException('duplicate_mapping', 0, $e);
            }
            throw $e;
        }

        $row = $this->find($companyId, $id, $allowedBranchIds);
        if ($row === null) {
            throw new RuntimeException('mapping_denied');
        }

        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function costCenters(int $companyId, ?array $allowedBranchIds): array
    {
        $sql = 'SELECT id, company_id, branch_id, code, name, name_ar
                FROM rateb_cost_centers
                WHERE company_id = :cid AND is_active = 1 AND deleted_at IS NULL';
        $params = ['cid' => $companyId];
        if ($allowedBranchIds !== null) {
            if ($allowedBranchIds === []) {
                return [];
            }
            $parts = ['branch_id IS NULL'];
            foreach (array_values($allowedBranchIds) as $i => $allowed) {
                $key = 'ab' . $i;
                $parts[] = 'branch_id = :' . $key;
                $params[$key] = $allowed;
            }
            $sql .= ' AND (' . implode(' OR ', $parts) . ')';
        }
        $sql .= ' ORDER BY code ASC, id ASC';
        $stmt = $this->erp->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int>|null $allowedBranchIds
     * @return array{branch_id:int, facility_id:int, org_unit_id:int, cost_center_id:int}
     */
    private function validated(int $companyId, array $input, ?array $allowedBranchIds, ?int $ignoreId): array
    {
        $branchId = (int) ($input['branch_id'] ?? 0);
        $facilityId = (int) ($input['facility_id'] ?? 0);
        if ($facilityId < 1) {
            $facilityId = $branchId;
        }
        if ($branchId < 1 || $facilityId !== $branchId) {
            throw new RuntimeException('facility_mismatch');
        }
        $this->assertBranch($companyId, $branchId);
        if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
            throw new RuntimeException('facility_denied');
        }
        $orgUnitId = (int) ($input['org_unit_id'] ?? 0);
        $this->assertOrgUnit($companyId, $branchId, $orgUnitId);
        $costCenterId = (int) ($input['cost_center_id'] ?? 0);
        $this->assertCostCenter($companyId, $branchId, $costCenterId);
        $this->assertNoActiveDuplicate($companyId, $orgUnitId, $ignoreId);

        return [
            'branch_id' => $branchId,
            'facility_id' => $facilityId,
            'org_unit_id' => $orgUnitId,
            'cost_center_id' => $costCenterId,
        ];
    }

    private function assertBranch(int $companyId, int $branchId): void
    {
        $stmt = $this->erp->prepare(
            "SELECT id FROM rateb_branches WHERE id = :bid AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['bid' => $branchId, 'cid' => $companyId]);
        if (!(int) $stmt->fetchColumn()) {
            throw new RuntimeException('facility_denied');
        }
    }

    private function assertOrgUnit(int $companyId, int $branchId, int $orgUnitId): void
    {
        if ($orgUnitId < 1) {
            throw new RuntimeException('unit_denied');
        }
        $stmt = $this->his->prepare(
            "SELECT unit_type FROM his_org_units
             WHERE id = :id AND company_id = :cid AND branch_id = :bid AND status = 'active'
             LIMIT 1"
        );
        $stmt->execute(['id' => $orgUnitId, 'cid' => $companyId, 'bid' => $branchId]);
        $type = (string) $stmt->fetchColumn();
        if (!in_array($type, self::UNIT_TYPES, true)) {
            throw new RuntimeException('unit_denied');
        }
    }

    private function assertCostCenter(int $companyId, int $branchId, int $costCenterId): void
    {
        if ($costCenterId < 1) {
            throw new RuntimeException('cost_center_denied');
        }
        $stmt = $this->erp->prepare(
            'SELECT branch_id FROM rateb_cost_centers
             WHERE id = :id AND company_id = :cid AND is_active = 1 AND deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['id' => $costCenterId, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('cost_center_denied');
        }
        $ccBranch = $row['branch_id'] ?? null;
        if ($ccBranch !== null && $ccBranch !== '' && (int) $ccBranch > 0 && (int) $ccBranch !== $branchId) {
            throw new RuntimeException('cost_center_branch_denied');
        }
    }

    private function assertNoActiveDuplicate(int $companyId, int $orgUnitId, ?int $ignoreId): void
    {
        $sql = "SELECT id FROM rateb_his_cost_center_maps
                WHERE company_id = :cid AND org_unit_id = :oid AND status = 'active'";
        $params = ['cid' => $companyId, 'oid' => $orgUnitId];
        if ($ignoreId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $ignoreId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->erp->prepare($sql);
        $stmt->execute($params);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new RuntimeException('duplicate_mapping');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(int $companyId, array $row): array
    {
        $orgUnitId = (int) ($row['org_unit_id'] ?? 0);
        $unit = $this->unitLabel($companyId, $orgUnitId);
        $row['id'] = (int) $row['id'];
        $row['company_id'] = (int) $row['company_id'];
        $row['branch_id'] = (int) $row['branch_id'];
        $row['facility_id'] = (int) $row['facility_id'];
        $row['org_unit_id'] = $orgUnitId;
        $row['cost_center_id'] = (int) $row['cost_center_id'];
        $row['unit_type'] = $unit['unit_type'];
        $row['unit_code'] = $unit['code'];
        $row['unit_name'] = $unit['name'];
        $row['unit_name_ar'] = $unit['name_ar'];

        return $row;
    }

    /** @return array{unit_type:?string, code:?string, name:?string, name_ar:?string} */
    private function unitLabel(int $companyId, int $orgUnitId): array
    {
        $empty = ['unit_type' => null, 'code' => null, 'name' => null, 'name_ar' => null];
        if ($orgUnitId < 1) {
            return $empty;
        }
        $stmt = $this->his->prepare(
            'SELECT unit_type, hr_department_id, code, name, name_ar
             FROM his_org_units WHERE id = :id AND company_id = :cid LIMIT 1'
        );
        $stmt->execute(['id' => $orgUnitId, 'cid' => $companyId]);
        $unit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($unit)) {
            return $empty;
        }
        $name = $unit['name'] ?? null;
        $hrId = (int) ($unit['hr_department_id'] ?? 0);
        if ($hrId > 0) {
            $hr = $this->erp->prepare(
                'SELECT name FROM rateb_hr_departments WHERE id = :id AND company_id = :cid LIMIT 1'
            );
            $hr->execute(['id' => $hrId, 'cid' => $companyId]);
            $hrName = $hr->fetchColumn();
            if (is_string($hrName) && $hrName !== '') {
                $name = $hrName;
            }
        }

        return [
            'unit_type' => (string) ($unit['unit_type'] ?? ''),
            'code' => (string) ($unit['code'] ?? ''),
            'name' => is_string($name) ? $name : null,
            'name_ar' => isset($unit['name_ar']) && is_string($unit['name_ar']) ? $unit['name_ar'] : null,
        ];
    }
}
