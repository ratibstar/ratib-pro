<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * Facility price list owned by HIS.
 * One active price per service, payer class, and branch.
 * Tax is resolved later by ERP posting. This service does not create invoices.
 */
final class HisPriceListService
{
    public const PAYER_CLASSES = ['cash', 'insurance'];

    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<int>|null $allowedBranchIds
     * @return list<array<string, mixed>>
     */
    public function list(int $companyId, array $filters, ?array $allowedBranchIds): array
    {
        $where = ['p.company_id = :cid'];
        $params = ['cid' => $companyId];
        $branchId = (int) ($filters['branch_id'] ?? 0);
        if ($branchId > 0) {
            if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
                return [];
            }
            $where[] = 'p.branch_id = :bid';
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
            $where[] = 'p.branch_id IN (' . implode(',', $parts) . ')';
        }
        $payer = trim((string) ($filters['payer_class'] ?? ''));
        if ($payer !== '') {
            if (!in_array($payer, self::PAYER_CLASSES, true)) {
                throw new RuntimeException('invalid_payer');
            }
            $where[] = 'p.payer_class = :payer';
            $params['payer'] = $payer;
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new RuntimeException('invalid_status');
            }
            $where[] = 'p.status = :st';
            $params['st'] = $status;
        }
        $stmt = $this->his->prepare(
            'SELECT p.id, p.company_id, p.branch_id, p.service_id, p.payer_class, p.amount_cents, p.currency, p.status,
                    s.code AS service_code, s.name AS service_name, s.name_ar AS service_name_ar, s.status AS service_status
             FROM his_price_list p
             INNER JOIN his_service_catalog s ON s.id = p.service_id AND s.company_id = p.company_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY p.branch_id ASC, s.code ASC, p.payer_class ASC, p.id ASC'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param list<int>|null $allowedBranchIds */
    public function find(int $companyId, int $id, ?array $allowedBranchIds): ?array
    {
        $stmt = $this->his->prepare(
            'SELECT p.id, p.company_id, p.branch_id, p.service_id, p.payer_class, p.amount_cents, p.currency, p.status,
                    s.code AS service_code, s.name AS service_name, s.name_ar AS service_name_ar, s.status AS service_status
             FROM his_price_list p
             INNER JOIN his_service_catalog s ON s.id = p.service_id AND s.company_id = p.company_id
             WHERE p.id = :id AND p.company_id = :cid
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

        return $row;
    }

    /**
     * Active price for a later charge. Inactive services and inactive prices return null.
     *
     * @return array<string, mixed>|null
     */
    public function resolve(int $companyId, int $branchId, int $serviceId, string $payerClass): ?array
    {
        if (!in_array($payerClass, self::PAYER_CLASSES, true) || $branchId < 1 || $serviceId < 1) {
            return null;
        }
        $stmt = $this->his->prepare(
            "SELECT p.id, p.company_id, p.branch_id, p.service_id, p.payer_class, p.amount_cents, p.currency, p.status
             FROM his_price_list p
             INNER JOIN his_service_catalog s ON s.id = p.service_id AND s.company_id = p.company_id
             WHERE p.company_id = :cid AND p.branch_id = :bid AND p.service_id = :sid AND p.payer_class = :payer
               AND p.status = 'active' AND s.status = 'active'
             LIMIT 1"
        );
        $stmt->execute([
            'cid' => $companyId,
            'bid' => $branchId,
            'sid' => $serviceId,
            'payer' => $payerClass,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    public function save(int $companyId, int $userId, array $input, ?array $allowedBranchIds): array
    {
        $branchId = (int) ($input['branch_id'] ?? 0);
        $serviceId = (int) ($input['service_id'] ?? 0);
        $payer = trim((string) ($input['payer_class'] ?? ''));
        if (!in_array($payer, self::PAYER_CLASSES, true)) {
            throw new RuntimeException('invalid_payer');
        }
        $this->assertBranch($companyId, $branchId, $allowedBranchIds);
        $service = (new HisServiceCatalogService($this->erp, $this->his))->find($companyId, $serviceId);
        if ($service === null || (string) $service['status'] !== 'active') {
            throw new RuntimeException('service_denied');
        }
        $cents = $this->cents((string) ($input['amount'] ?? ''));
        $existing = $this->his->prepare(
            'SELECT id FROM his_price_list
             WHERE company_id = :cid AND branch_id = :bid AND service_id = :sid AND payer_class = :payer
             LIMIT 1'
        );
        $existing->execute(['cid' => $companyId, 'bid' => $branchId, 'sid' => $serviceId, 'payer' => $payer]);
        $id = (int) $existing->fetchColumn();
        if ($id > 0) {
            $stmt = $this->his->prepare(
                "UPDATE his_price_list
                 SET amount_cents = :amt, status = 'active', updated_by_user_id = :user
                 WHERE id = :id AND company_id = :cid"
            );
            $stmt->execute(['amt' => $cents, 'user' => $userId, 'id' => $id, 'cid' => $companyId]);
        } else {
            $stmt = $this->his->prepare(
                "INSERT INTO his_price_list
                    (company_id, branch_id, service_id, payer_class, amount_cents, currency, status, created_by_user_id, updated_by_user_id)
                 VALUES
                    (:cid, :bid, :sid, :payer, :amt, 'SAR', 'active', :user, :user2)"
            );
            $stmt->execute([
                'cid' => $companyId,
                'bid' => $branchId,
                'sid' => $serviceId,
                'payer' => $payer,
                'amt' => $cents,
                'user' => $userId,
                'user2' => $userId,
            ]);
            $id = (int) $this->his->lastInsertId();
        }
        $saved = $this->find($companyId, $id, $allowedBranchIds);
        if ($saved === null) {
            throw new RuntimeException('unavailable');
        }

        return $saved;
    }

    /** @param list<int>|null $allowedBranchIds */
    public function setStatus(int $companyId, int $userId, int $id, string $status, ?array $allowedBranchIds): array
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('invalid_status');
        }
        $row = $this->find($companyId, $id, $allowedBranchIds);
        if ($row === null) {
            throw new RuntimeException('price_denied');
        }
        $stmt = $this->his->prepare(
            'UPDATE his_price_list SET status = :st, updated_by_user_id = :user WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute(['st' => $status, 'user' => $userId, 'id' => $id, 'cid' => $companyId]);
        $updated = $this->find($companyId, $id, $allowedBranchIds);
        if ($updated === null) {
            throw new RuntimeException('unavailable');
        }

        return $updated;
    }

    /** @param list<int>|null $allowedBranchIds */
    private function assertBranch(int $companyId, int $branchId, ?array $allowedBranchIds): void
    {
        if ($branchId < 1) {
            throw new RuntimeException('facility_denied');
        }
        $stmt = $this->erp->prepare(
            "SELECT id FROM rateb_branches WHERE id = :bid AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['bid' => $branchId, 'cid' => $companyId]);
        if (!(int) $stmt->fetchColumn()) {
            throw new RuntimeException('facility_denied');
        }
        if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
            throw new RuntimeException('facility_denied');
        }
    }

    private function cents(string $amount): int
    {
        $amount = trim($amount);
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $amount) !== 1) {
            throw new RuntimeException('invalid_amount');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '0');
        $cents = ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
        if ($cents < 1 || $cents > 1000000000) {
            throw new RuntimeException('invalid_amount');
        }

        return $cents;
    }
}
