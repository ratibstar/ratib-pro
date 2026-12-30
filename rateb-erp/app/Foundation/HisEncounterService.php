<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * Encounter creation and lifecycle for one company and facility.
 * An encounter is the required reference for a later charge. This service does
 * not open a chart, write orders, capture charges, or post ERP invoices.
 */
final class HisEncounterService
{
    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        'planned' => ['arrived', 'cancelled'],
        'arrived' => ['in_progress', 'cancelled'],
        'in_progress' => ['finished', 'cancelled'],
        'finished' => [],
        'cancelled' => [],
    ];

    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param list<int>|null $allowedBranchIds null means every facility in the company
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function list(int $companyId, ?array $allowedBranchIds, array $filters = []): array
    {
        $where = ['e.company_id = :cid'];
        $params = ['cid' => $companyId];
        if ($allowedBranchIds !== null) {
            if ($allowedBranchIds === []) {
                return [];
            }
            $marks = [];
            foreach (array_values($allowedBranchIds) as $i => $branchId) {
                $key = 'b' . $i;
                $marks[] = ':' . $key;
                $params[$key] = $branchId;
            }
            $where[] = 'e.branch_id IN (' . implode(',', $marks) . ')';
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            if (!isset(self::TRANSITIONS[$status])) {
                throw new RuntimeException('invalid_status');
            }
            $where[] = 'e.status = :st';
            $params['st'] = $status;
        }
        $patientId = (int) ($filters['patient_id'] ?? 0);
        if ($patientId > 0) {
            $where[] = 'e.patient_id = :pid';
            $params['pid'] = $patientId;
        }
        $stmt = $this->his->prepare(
            'SELECT e.id, e.company_id, e.branch_id, e.patient_id, e.org_unit_id, e.encounter_type,
                    e.status, e.opened_at, e.closed_at, p.mrn, p.name_en, p.name_ar
             FROM his_encounters e
             INNER JOIN his_patients p ON p.id = e.patient_id AND p.company_id = e.company_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY e.id DESC
             LIMIT 200'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function find(int $companyId, int $id, ?array $allowedBranchIds = null): ?array
    {
        $stmt = $this->his->prepare(
            'SELECT e.id, e.company_id, e.branch_id, e.patient_id, e.org_unit_id, e.encounter_type,
                    e.status, e.opened_at, e.closed_at, p.mrn, p.name_en, p.name_ar, p.status AS patient_status
             FROM his_encounters e
             INNER JOIN his_patients p ON p.id = e.patient_id AND p.company_id = e.company_id
             WHERE e.id = :id AND e.company_id = :cid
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
     * Stable encounter reference for a later charge document.
     *
     * @return array{id:int,company_id:int,branch_id:int,patient_id:int,status:string,encounter_type:string}|null
     */
    public function chargeReference(int $companyId, int $encounterId): ?array
    {
        $row = $this->find($companyId, $encounterId);
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'company_id' => (int) $row['company_id'],
            'branch_id' => (int) $row['branch_id'],
            'patient_id' => (int) $row['patient_id'],
            'status' => (string) $row['status'],
            'encounter_type' => (string) $row['encounter_type'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $companyId, int $userId, array $input, ?array $allowedBranchIds = null): array
    {
        $branchId = (int) ($input['branch_id'] ?? 0);
        $patientId = (int) ($input['patient_id'] ?? 0);
        $type = trim((string) ($input['encounter_type'] ?? ''));
        $unitId = (int) ($input['org_unit_id'] ?? 0);
        if (!in_array($type, ['outpatient', 'emergency', 'inpatient', 'diagnostic'], true)) {
            throw new RuntimeException('invalid_type');
        }
        $this->assertFacility($companyId, $branchId, $allowedBranchIds);
        $patient = (new HisPatientService($this->erp, $this->his))->find($companyId, $patientId);
        if ($patient === null) {
            throw new RuntimeException('patient_denied');
        }
        if ((string) ($patient['status'] ?? '') !== 'active') {
            throw new RuntimeException('patient_inactive');
        }
        $unit = $unitId > 0 ? $unitId : null;
        if ($unit !== null) {
            $this->assertUnit($companyId, $branchId, $unit);
        }
        $stmt = $this->his->prepare(
            'INSERT INTO his_encounters
                (company_id, branch_id, patient_id, org_unit_id, encounter_type, status,
                 created_by_user_id, updated_by_user_id)
             VALUES
                (:cid, :bid, :pid, :uid, :type, \'planned\', :user, :user2)'
        );
        $stmt->execute([
            'cid' => $companyId,
            'bid' => $branchId,
            'pid' => $patientId,
            'uid' => $unit,
            'type' => $type,
            'user' => $userId,
            'user2' => $userId,
        ]);
        $created = $this->find($companyId, (int) $this->his->lastInsertId(), $allowedBranchIds);
        if ($created === null) {
            throw new RuntimeException('unavailable');
        }

        return $created;
    }

    public function transition(int $companyId, int $userId, int $id, string $status, ?array $allowedBranchIds = null): array
    {
        $existing = $this->find($companyId, $id, $allowedBranchIds);
        if ($existing === null) {
            throw new RuntimeException('encounter_denied');
        }
        $current = (string) $existing['status'];
        if (!in_array($status, self::TRANSITIONS[$current] ?? [], true)) {
            throw new RuntimeException('invalid_transition');
        }
        $closed = in_array($status, ['finished', 'cancelled'], true) ? date('Y-m-d H:i:s') : null;
        $stmt = $this->his->prepare(
            'UPDATE his_encounters
             SET status = :st, closed_at = :closed, updated_by_user_id = :user
             WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute([
            'st' => $status,
            'closed' => $closed,
            'user' => $userId,
            'id' => $id,
            'cid' => $companyId,
        ]);
        $updated = $this->find($companyId, $id, $allowedBranchIds);
        if ($updated === null) {
            throw new RuntimeException('unavailable');
        }

        return $updated;
    }

    /** @return list<array{id:int,name:string}> */
    public function facilities(int $companyId, ?array $allowedBranchIds): array
    {
        $sql = "SELECT id, name FROM rateb_branches WHERE company_id = :cid AND status = 'active'";
        $params = ['cid' => $companyId];
        if ($allowedBranchIds !== null) {
            if ($allowedBranchIds === []) {
                return [];
            }
            $marks = [];
            foreach (array_values($allowedBranchIds) as $i => $branchId) {
                $key = 'b' . $i;
                $marks[] = ':' . $key;
                $params[$key] = $branchId;
            }
            $sql .= ' AND id IN (' . implode(',', $marks) . ')';
        }
        $sql .= ' ORDER BY name ASC, id ASC';
        $stmt = $this->erp->prepare($sql);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
        }

        return $rows;
    }

    /** @param list<int>|null $allowedBranchIds */
    private function assertFacility(int $companyId, int $branchId, ?array $allowedBranchIds): void
    {
        if ($branchId < 1) {
            throw new RuntimeException('facility_denied');
        }
        $stmt = $this->erp->prepare(
            "SELECT id FROM rateb_branches WHERE id = :id AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['id' => $branchId, 'cid' => $companyId]);
        if ((int) $stmt->fetchColumn() !== $branchId) {
            throw new RuntimeException('facility_denied');
        }
        if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
            throw new RuntimeException('facility_denied');
        }
    }

    private function assertUnit(int $companyId, int $branchId, int $unitId): void
    {
        $stmt = $this->his->prepare(
            "SELECT id FROM his_org_units
             WHERE id = :id AND company_id = :cid AND branch_id = :bid AND status = 'active'
             LIMIT 1"
        );
        $stmt->execute(['id' => $unitId, 'cid' => $companyId, 'bid' => $branchId]);
        if ((int) $stmt->fetchColumn() !== $unitId) {
            throw new RuntimeException('unit_denied');
        }
    }
}
