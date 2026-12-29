<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * HIS reference lists that ERP does not own.
 * Companies, branches, users, and departments stay in ERP and are referenced by id.
 */
final class HisMasterDataService
{
    public const CATEGORIES = [
        'service_category',
        'visit_class',
        'priority_level',
        'referral_source',
        'blood_group',
        'allergy_category',
    ];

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
        $where = ['company_id = :cid'];
        $params = ['cid' => $companyId];
        $category = trim((string) ($filters['category'] ?? ''));
        if ($category !== '') {
            if (!in_array($category, self::CATEGORIES, true)) {
                throw new RuntimeException('invalid_category');
            }
            $where[] = 'category = :cat';
            $params['cat'] = $category;
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new RuntimeException('invalid_status');
            }
            $where[] = 'status = :st';
            $params['st'] = $status;
        }
        $scope = (string) ($filters['scope'] ?? '');
        if ($scope === 'tenant') {
            $where[] = 'branch_id = 0';
        } elseif ((int) ($filters['branch_id'] ?? 0) > 0) {
            $branchId = (int) $filters['branch_id'];
            if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
                return [];
            }
            $where[] = 'branch_id = :bid';
            $params['bid'] = $branchId;
        } elseif ($allowedBranchIds !== null) {
            if ($allowedBranchIds === []) {
                $where[] = 'branch_id = 0';
            } else {
                $parts = [];
                foreach (array_values($allowedBranchIds) as $i => $allowed) {
                    $key = 'ab' . $i;
                    $parts[] = ':' . $key;
                    $params[$key] = $allowed;
                }
                $where[] = '(branch_id = 0 OR branch_id IN (' . implode(',', $parts) . '))';
            }
        }

        $stmt = $this->his->prepare(
            'SELECT id, company_id, branch_id, org_unit_id, category, code, name, name_ar, status, created_at, updated_at
             FROM his_master_data
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY category ASC, code ASC, id ASC'
        );
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = $this->present($row);
        }

        return $rows;
    }

    /** @param list<int>|null $allowedBranchIds */
    public function find(int $companyId, int $id, ?array $allowedBranchIds): ?array
    {
        $stmt = $this->his->prepare(
            'SELECT id, company_id, branch_id, org_unit_id, category, code, name, name_ar, status, created_at, updated_at
             FROM his_master_data
             WHERE id = :id AND company_id = :cid
             LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if (!$this->visible($row['branch_id'] ?? 0, $allowedBranchIds)) {
            return null;
        }

        return $this->present($row);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    public function create(int $companyId, int $userId, array $input, ?array $allowedBranchIds): array
    {
        $row = $this->validated($companyId, $input, $allowedBranchIds, true);
        $dup = $this->his->prepare(
            'SELECT id FROM his_master_data
             WHERE company_id = :cid AND branch_id = :bk AND category = :cat AND code = :code
             LIMIT 1'
        );
        $dup->execute([
            'cid' => $companyId,
            'bk' => $row['branch_id'] ?? 0,
            'cat' => $row['category'],
            'code' => $row['code'],
        ]);
        if ((int) $dup->fetchColumn() > 0) {
            throw new RuntimeException('duplicate_code');
        }
        $stmt = $this->his->prepare(
            'INSERT INTO his_master_data
                (company_id, branch_id, org_unit_id, category, code, name, name_ar, status, created_by_user_id, updated_by_user_id)
             VALUES
                (:cid, :bid, :uid, :cat, :code, :name, :name_ar, \'active\', :user, :user2)'
        );
        $stmt->execute([
            'cid' => $companyId,
            'bid' => $row['branch_id'] ?? 0,
            'uid' => $row['org_unit_id'],
            'cat' => $row['category'],
            'code' => $row['code'],
            'name' => $row['name'],
            'name_ar' => $row['name_ar'],
            'user' => $userId,
            'user2' => $userId,
        ]);
        $id = (int) $this->his->lastInsertId();
        $created = $this->find($companyId, $id, $allowedBranchIds);
        if ($created === null) {
            throw new RuntimeException('master_data_unavailable');
        }

        return $created;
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
            throw new RuntimeException('master_data_denied');
        }
        $name = $this->safeName((string) ($input['name'] ?? ''));
        $nameAr = $this->safeOptionalName((string) ($input['name_ar'] ?? ''));
        $orgUnitId = $this->orgUnit($companyId, $current['branch_id'] !== null ? (int) $current['branch_id'] : null, (int) ($input['org_unit_id'] ?? 0));
        $stmt = $this->his->prepare(
            'UPDATE his_master_data
             SET name = :name, name_ar = :name_ar, org_unit_id = :uid, updated_by_user_id = :user
             WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute([
            'name' => $name,
            'name_ar' => $nameAr,
            'uid' => $orgUnitId,
            'user' => $userId,
            'id' => $id,
            'cid' => $companyId,
        ]);
        $updated = $this->find($companyId, $id, $allowedBranchIds);
        if ($updated === null) {
            throw new RuntimeException('master_data_denied');
        }

        return $updated;
    }

    /** @param list<int>|null $allowedBranchIds */
    public function setStatus(int $companyId, int $userId, int $id, string $status, ?array $allowedBranchIds): array
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('invalid_status');
        }
        $current = $this->find($companyId, $id, $allowedBranchIds);
        if ($current === null) {
            throw new RuntimeException('master_data_denied');
        }
        $stmt = $this->his->prepare(
            'UPDATE his_master_data
             SET status = :st, updated_by_user_id = :user
             WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute(['st' => $status, 'user' => $userId, 'id' => $id, 'cid' => $companyId]);
        $updated = $this->find($companyId, $id, $allowedBranchIds);
        if ($updated === null) {
            throw new RuntimeException('master_data_denied');
        }

        return $updated;
    }

    public static function containsSensitive(string $text): bool
    {
        return preg_match('/\b(?:patients?|diagnos(?:e|ed|es|is|tic|tics)?|mrn|passwords?|tokens?|secrets?|credentials?|clinical|charts?)\b/i', $text) === 1;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int>|null $allowedBranchIds
     * @return array{branch_id:?int, org_unit_id:?int, category:string, code:string, name:string, name_ar:?string}
     */
    private function validated(int $companyId, array $input, ?array $allowedBranchIds, bool $creating): array
    {
        $category = trim((string) ($input['category'] ?? ''));
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new RuntimeException('invalid_category');
        }
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        if (preg_match('/^[A-Z0-9][A-Z0-9_-]{1,39}$/', $code) !== 1) {
            throw new RuntimeException('invalid_code');
        }
        $branchRaw = $input['branch_id'] ?? null;
        $branchId = $branchRaw === null || $branchRaw === '' || (int) $branchRaw < 1 ? null : (int) $branchRaw;
        if ($branchId !== null) {
            $this->assertBranch($companyId, $branchId);
            if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
                throw new RuntimeException('facility_denied');
            }
        } elseif ($allowedBranchIds !== null && $creating) {
            // A facility-restricted user may add tenant-wide reference rows for their company.
        }
        $orgUnitId = $this->orgUnit($companyId, $branchId, (int) ($input['org_unit_id'] ?? 0));

        return [
            'branch_id' => $branchId,
            'org_unit_id' => $orgUnitId,
            'category' => $category,
            'code' => $code,
            'name' => $this->safeName((string) ($input['name'] ?? '')),
            'name_ar' => $this->safeOptionalName((string) ($input['name_ar'] ?? '')),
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

    private function orgUnit(int $companyId, ?int $branchId, int $orgUnitId): ?int
    {
        if ($orgUnitId < 1) {
            return null;
        }
        if ($branchId === null) {
            throw new RuntimeException('unit_requires_facility');
        }
        $stmt = $this->his->prepare(
            "SELECT id FROM his_org_units
             WHERE id = :id AND company_id = :cid AND branch_id = :bid AND status = 'active'
             LIMIT 1"
        );
        $stmt->execute(['id' => $orgUnitId, 'cid' => $companyId, 'bid' => $branchId]);
        if (!(int) $stmt->fetchColumn()) {
            throw new RuntimeException('unit_denied');
        }

        return $orgUnitId;
    }

    /** @param list<int>|null $allowedBranchIds */
    private function visible(mixed $branchId, ?array $allowedBranchIds): bool
    {
        if ($branchId === null || $branchId === '' || (int) $branchId === 0) {
            return true;
        }
        if ($allowedBranchIds === null) {
            return true;
        }

        return in_array((int) $branchId, $allowedBranchIds, true);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $branchId = (int) ($row['branch_id'] ?? 0);
        $row['branch_id'] = $branchId > 0 ? $branchId : null;
        $row['org_unit_id'] = isset($row['org_unit_id']) && $row['org_unit_id'] !== null && (int) $row['org_unit_id'] > 0
            ? (int) $row['org_unit_id']
            : null;

        return $row;
    }

    private function safeName(string $text): string
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 150) {
            throw new RuntimeException('invalid_name');
        }
        if (self::containsSensitive($text)) {
            throw new RuntimeException('sensitive_text');
        }

        return $text;
    }

    private function safeOptionalName(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        return $this->safeName($text);
    }
}
