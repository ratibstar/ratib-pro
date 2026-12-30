<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * Cash charge capture against an existing encounter.
 * The unit price comes from the active facility cash price.
 * This service does not finalize charges, post ERP invoices, or open a chart.
 */
final class HisChargeCaptureService
{
    public const BILLABLE_STATUSES = ['arrived', 'in_progress', 'finished'];

    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param list<int>|null $allowedBranchIds
     * @return list<array<string, mixed>>
     */
    public function list(int $companyId, ?array $allowedBranchIds): array
    {
        $where = ['c.company_id = :cid'];
        $params = ['cid' => $companyId];
        $this->applyBranches($where, $params, 'c.branch_id', $allowedBranchIds);
        if ($where === null) {
            return [];
        }
        $stmt = $this->his->prepare(
            'SELECT c.id, c.company_id, c.branch_id, c.encounter_id, c.patient_id, c.service_id,
                    c.quantity, c.unit_amount_cents, c.amount_cents, c.currency, c.status, c.created_at,
                    e.status AS encounter_status, p.mrn, p.name_en, p.name_ar,
                    s.code AS service_code, s.name AS service_name, s.name_ar AS service_name_ar
             FROM his_charges c
             INNER JOIN his_encounters e ON e.id = c.encounter_id AND e.company_id = c.company_id
             INNER JOIN his_patients p ON p.id = c.patient_id AND p.company_id = c.company_id
             INNER JOIN his_service_catalog s ON s.id = c.service_id AND s.company_id = c.company_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY c.id DESC
             LIMIT 200'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Encounters that can receive a cash charge. Identity only: MRN and name.
     *
     * @param list<int>|null $allowedBranchIds
     * @return list<array<string, mixed>>
     */
    public function billableEncounters(int $companyId, ?array $allowedBranchIds): array
    {
        $where = ["e.company_id = :cid", "e.status IN ('arrived','in_progress','finished')", "p.status = 'active'"];
        $params = ['cid' => $companyId];
        $this->applyBranches($where, $params, 'e.branch_id', $allowedBranchIds);
        if ($where === null) {
            return [];
        }
        $stmt = $this->his->prepare(
            'SELECT e.id, e.branch_id, e.patient_id, e.status, e.encounter_type, p.mrn, p.name_en, p.name_ar
             FROM his_encounters e
             INNER JOIN his_patients p ON p.id = e.patient_id AND p.company_id = e.company_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY e.id DESC
             LIMIT 200'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    public function capture(int $companyId, int $userId, array $input, ?array $allowedBranchIds): array
    {
        $encounterId = (int) ($input['encounter_id'] ?? 0);
        $serviceId = (int) ($input['service_id'] ?? 0);
        $quantity = (int) ($input['quantity'] ?? 0);
        if ($quantity < 1 || $quantity > 20) {
            throw new RuntimeException('invalid_quantity');
        }
        $encounter = (new HisEncounterService($this->erp, $this->his))->find($companyId, $encounterId, $allowedBranchIds);
        if ($encounter === null) {
            throw new RuntimeException('encounter_denied');
        }
        if (!in_array((string) $encounter['status'], self::BILLABLE_STATUSES, true)) {
            throw new RuntimeException('encounter_not_billable');
        }
        if ((string) ($encounter['patient_status'] ?? '') !== 'active') {
            throw new RuntimeException('patient_inactive');
        }
        $branchId = (int) $encounter['branch_id'];
        $price = (new HisPriceListService($this->erp, $this->his))->resolve($companyId, $branchId, $serviceId, 'cash');
        if ($price === null) {
            throw new RuntimeException('price_missing');
        }
        $unit = (int) $price['amount_cents'];
        $amount = $unit * $quantity;
        $stmt = $this->his->prepare(
            "INSERT INTO his_charges
                (company_id, branch_id, encounter_id, patient_id, service_id, price_list_id, payer_class,
                 quantity, unit_amount_cents, amount_cents, currency, status, created_by_user_id)
             VALUES
                (:cid, :bid, :eid, :pid, :sid, :price, 'cash', :qty, :unit, :amt, 'SAR', 'captured', :user)"
        );
        $stmt->execute([
            'cid' => $companyId,
            'bid' => $branchId,
            'eid' => $encounterId,
            'pid' => (int) $encounter['patient_id'],
            'sid' => $serviceId,
            'price' => (int) $price['id'],
            'qty' => $quantity,
            'unit' => $unit,
            'amt' => $amount,
            'user' => $userId,
        ]);
        $id = (int) $this->his->lastInsertId();
        $row = $this->find($companyId, $id, $allowedBranchIds);
        if ($row === null) {
            throw new RuntimeException('charge_denied');
        }

        return $row;
    }

    /** @param list<int>|null $allowedBranchIds */
    public function find(int $companyId, int $id, ?array $allowedBranchIds): ?array
    {
        $stmt = $this->his->prepare(
            'SELECT c.id, c.company_id, c.branch_id, c.encounter_id, c.patient_id, c.service_id,
                    c.quantity, c.unit_amount_cents, c.amount_cents, c.currency, c.status
             FROM his_charges c
             WHERE c.id = :id AND c.company_id = :cid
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
     * @param list<string>|null $where
     * @param array<string, int> $params
     * @param list<int>|null $allowedBranchIds
     */
    private function applyBranches(?array &$where, array &$params, string $column, ?array $allowedBranchIds): void
    {
        if ($allowedBranchIds === null) {
            return;
        }
        if ($allowedBranchIds === []) {
            $where = null;
            return;
        }
        $marks = [];
        foreach (array_values($allowedBranchIds) as $i => $branchId) {
            $key = 'b' . $i;
            $marks[] = ':' . $key;
            $params[$key] = $branchId;
        }
        $where[] = $column . ' IN (' . implode(',', $marks) . ')';
    }
}
