<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;

/**
 * Read-only clinical inventory readiness from existing ERP stock.
 * Items, warehouses, and batches stay in rateb_inventory, rateb_warehouses,
 * and rateb_inventory_batches. This service does not write stock, dispense,
 * or open a patient chart.
 */
final class HisClinicalInventoryService
{
    public const NEAR_EXPIRY_DAYS = 30;

    public function __construct(private PDO $erp)
    {
    }

    /**
     * @param list<int>|null $allowedBranchIds Null means every facility in the company.
     * @return array{
     *   items:list<array<string,mixed>>,
     *   batches:list<array<string,mixed>>,
     *   counts:array{items:int,batches:int,expired:int,near_expiry:int}
     * }
     */
    public function overview(int $companyId, ?array $allowedBranchIds, ?string $today = null): array
    {
        $empty = [
            'items' => [],
            'batches' => [],
            'counts' => ['items' => 0, 'batches' => 0, 'expired' => 0, 'near_expiry' => 0],
        ];
        if ($companyId < 1) {
            return $empty;
        }
        if (is_array($allowedBranchIds) && $allowedBranchIds === []) {
            return $empty;
        }

        $today = $this->normalizeDay($today ?? date('Y-m-d'));
        $items = $this->items($companyId, $allowedBranchIds, $today);
        $batches = $this->batches($companyId, $allowedBranchIds, $today);
        $expired = 0;
        $near = 0;
        foreach (array_merge($items, $batches) as $row) {
            $state = (string) ($row['expiry_state'] ?? '');
            if ($state === 'expired') {
                $expired++;
            } elseif ($state === 'near_expiry') {
                $near++;
            }
        }

        return [
            'items' => $items,
            'batches' => $batches,
            'counts' => [
                'items' => count($items),
                'batches' => count($batches),
                'expired' => $expired,
                'near_expiry' => $near,
            ],
        ];
    }

    public static function expiryState(?string $expiryDate, string $status, string $today, int $nearDays = self::NEAR_EXPIRY_DAYS): string
    {
        if (strtolower($status) === 'expired') {
            return 'expired';
        }
        $day = self::dayOrNull($expiryDate);
        if ($day === null) {
            return 'none';
        }
        if ($day < $today) {
            return 'expired';
        }
        $limit = date('Y-m-d', strtotime($today . ' +' . max(1, $nearDays) . ' days'));

        return $day <= $limit ? 'near_expiry' : 'ok';
    }

    /**
     * @param list<int>|null $allowedBranchIds
     * @return list<array<string,mixed>>
     */
    private function items(int $companyId, ?array $allowedBranchIds, string $today): array
    {
        $sql = 'SELECT i.id, i.item_code, i.item_name, i.sku, i.quantity, i.unit, i.expiry_date, i.status,
                       i.branch_id, i.warehouse_id, w.name AS warehouse_name, w.branch_id AS warehouse_branch_id,
                       b.name AS branch_name
                FROM rateb_inventory i
                LEFT JOIN rateb_warehouses w ON w.id = i.warehouse_id AND w.company_id = i.company_id
                LEFT JOIN rateb_branches b ON b.id = COALESCE(NULLIF(i.branch_id, 0), w.branch_id) AND b.company_id = i.company_id
                WHERE i.company_id = :cid
                ORDER BY i.item_name ASC, i.id ASC';
        $stmt = $this->erp->prepare($sql);
        $stmt->execute(['cid' => $companyId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $facilityId = $this->facilityId($row['branch_id'] ?? null, $row['warehouse_branch_id'] ?? null);
            if (!$this->visible($facilityId, $allowedBranchIds)) {
                continue;
            }
            $status = (string) ($row['status'] ?? '');
            $expiry = self::dayOrNull(isset($row['expiry_date']) ? (string) $row['expiry_date'] : null);
            $rows[] = [
                'id' => (int) $row['id'],
                'item_code' => (string) ($row['item_code'] ?? ''),
                'item_name' => (string) ($row['item_name'] ?? ''),
                'sku' => (string) ($row['sku'] ?? ''),
                'quantity' => (string) ($row['quantity'] ?? '0'),
                'unit' => (string) ($row['unit'] ?? ''),
                'expiry_date' => $expiry ?? '',
                'expiry_state' => self::expiryState($expiry, $status, $today),
                'status' => $status,
                'warehouse_name' => (string) ($row['warehouse_name'] ?? ''),
                'branch_id' => $facilityId,
                'branch_name' => (string) ($row['branch_name'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * @param list<int>|null $allowedBranchIds
     * @return list<array<string,mixed>>
     */
    private function batches(int $companyId, ?array $allowedBranchIds, string $today): array
    {
        $sql = 'SELECT bt.id, bt.batch_no, bt.quantity, bt.expiry_date, bt.inventory_id, bt.warehouse_id, bt.branch_id,
                       i.item_name, i.item_code, i.status AS item_status, i.branch_id AS item_branch_id,
                       w.name AS warehouse_name, w.branch_id AS warehouse_branch_id,
                       b.name AS branch_name
                FROM rateb_inventory_batches bt
                INNER JOIN rateb_inventory i ON i.id = bt.inventory_id AND i.company_id = bt.company_id
                LEFT JOIN rateb_warehouses w ON w.id = COALESCE(bt.warehouse_id, i.warehouse_id) AND w.company_id = bt.company_id
                LEFT JOIN rateb_branches b ON b.id = COALESCE(NULLIF(bt.branch_id, 0), NULLIF(i.branch_id, 0), w.branch_id)
                    AND b.company_id = bt.company_id
                WHERE bt.company_id = :cid
                ORDER BY bt.expiry_date IS NULL, bt.expiry_date ASC, bt.batch_no ASC, bt.id ASC';
        $stmt = $this->erp->prepare($sql);
        $stmt->execute(['cid' => $companyId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $facilityId = $this->facilityId(
                $row['branch_id'] ?? null,
                $row['item_branch_id'] ?? null,
                $row['warehouse_branch_id'] ?? null
            );
            if (!$this->visible($facilityId, $allowedBranchIds)) {
                continue;
            }
            $expiry = self::dayOrNull(isset($row['expiry_date']) ? (string) $row['expiry_date'] : null);
            $rows[] = [
                'id' => (int) $row['id'],
                'batch_no' => (string) ($row['batch_no'] ?? ''),
                'item_name' => (string) ($row['item_name'] ?? ''),
                'item_code' => (string) ($row['item_code'] ?? ''),
                'quantity' => (string) ($row['quantity'] ?? '0'),
                'expiry_date' => $expiry ?? '',
                'expiry_state' => self::expiryState($expiry, (string) ($row['item_status'] ?? ''), $today),
                'warehouse_name' => (string) ($row['warehouse_name'] ?? ''),
                'branch_id' => $facilityId,
                'branch_name' => (string) ($row['branch_name'] ?? ''),
            ];
        }

        return $rows;
    }

    private function facilityId(mixed ...$candidates): ?int
    {
        foreach ($candidates as $candidate) {
            $id = (int) $candidate;
            if ($id > 0) {
                return $id;
            }
        }

        return null;
    }

    /** @param list<int>|null $allowedBranchIds */
    private function visible(?int $facilityId, ?array $allowedBranchIds): bool
    {
        if ($allowedBranchIds === null) {
            return true;
        }
        if ($facilityId === null) {
            return false;
        }

        return in_array($facilityId, $allowedBranchIds, true);
    }

    private function normalizeDay(string $day): string
    {
        return self::dayOrNull($day) ?? date('Y-m-d');
    }

    private static function dayOrNull(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        return $value;
    }
}
