<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * Practitioner profiles for every company and facility.
 * The ERP remains the source of employee and user identity.
 * This service does not open clinical charts and does not create employees.
 */
final class HisPractitionerService
{
    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param list<int>|null $allowedBranchIds null means every facility of the company
     * @return list<array<string, mixed>>
     */
    public function list(int $companyId, ?array $allowedBranchIds): array
    {
        $this->requireCompany($companyId);
        $stmt = $this->his->prepare(
            'SELECT id, company_id, employee_id, user_id, license_no, specialty, specialty_ar, status
             FROM his_practitioners WHERE company_id = :cid ORDER BY license_no ASC, id ASC'
        );
        $stmt->execute(['cid' => $companyId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $facilities = $this->facilityIds((int) $row['id'], $companyId);
            if (!$this->visible($facilities, $allowedBranchIds)) {
                continue;
            }
            $rows[] = $this->present($row, $this->visibleFacilities($facilities, $allowedBranchIds));
        }

        return $rows;
    }

    /** @return list<array{id:int, employee_code:string, name:string, user_id:int}> */
    public function eligibleEmployees(int $companyId): array
    {
        $this->requireCompany($companyId);
        $stmt = $this->erp->prepare(
            "SELECT e.id, e.employee_code, e.name, e.user_id
             FROM rateb_employees e
             INNER JOIN rateb_users u ON u.id = e.user_id AND u.company_id = e.company_id
             WHERE e.company_id = :cid AND e.status = 'active'
               AND u.status = 'active' AND COALESCE(u.is_super_admin, 0) = 0
             ORDER BY e.name ASC, e.id ASC"
        );
        $stmt->execute(['cid' => $companyId]);
        $taken = $this->his->prepare('SELECT employee_id FROM his_practitioners WHERE company_id = :cid');
        $taken->execute(['cid' => $companyId]);
        $used = array_map('intval', $taken->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (in_array((int) $row['id'], $used, true)) {
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'employee_code' => (string) $row['employee_code'],
                'name' => (string) $row['name'],
                'user_id' => (int) $row['user_id'],
            ];
        }

        return $out;
    }

    /**
     * @param list<int> $branchIds
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    public function create(int $companyId, int $actorUserId, array $input, ?array $allowedBranchIds): array
    {
        $employee = $this->requireEligibleEmployee($companyId, (int) ($input['employee_id'] ?? 0));
        $license = $this->license((string) ($input['license_no'] ?? ''));
        $specialty = $this->specialty((string) ($input['specialty'] ?? ''));
        $specialtyAr = $this->optionalSpecialty((string) ($input['specialty_ar'] ?? ''));
        $branches = $this->requireFacilities($companyId, $input['branch_ids'] ?? [], $allowedBranchIds);
        $this->assertLicenseFree($companyId, $license, 0);

        $this->his->beginTransaction();
        try {
            $stmt = $this->his->prepare(
                'INSERT INTO his_practitioners
                    (company_id, employee_id, user_id, license_no, specialty, specialty_ar, status, created_by_user_id)
                 VALUES (:cid, :eid, :uid, :lic, :spec, :spec_ar, \'active\', :actor)'
            );
            $stmt->execute([
                'cid' => $companyId,
                'eid' => $employee['id'],
                'uid' => $employee['user_id'],
                'lic' => $license,
                'spec' => $specialty,
                'spec_ar' => $specialtyAr,
                'actor' => $actorUserId > 0 ? $actorUserId : null,
            ]);
            $id = (int) $this->his->lastInsertId();
            $this->replaceFacilities($id, $companyId, $branches);
            $this->his->commit();
        } catch (\Throwable $e) {
            if ($this->his->inTransaction()) {
                $this->his->rollBack();
            }
            throw $e;
        }

        return $this->requireOwned($companyId, $id, $allowedBranchIds);
    }

    /**
     * @param list<int> $branchIds
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    public function update(int $companyId, int $actorUserId, int $id, array $input, ?array $allowedBranchIds): array
    {
        $current = $this->requireOwned($companyId, $id, $allowedBranchIds);
        $license = $this->license((string) ($input['license_no'] ?? $current['license_no']));
        $specialty = $this->specialty((string) ($input['specialty'] ?? $current['specialty']));
        $specialtyAr = $this->optionalSpecialty((string) ($input['specialty_ar'] ?? ''));
        $branches = $this->requireFacilities($companyId, $input['branch_ids'] ?? [], $allowedBranchIds);
        if ($allowedBranchIds !== null) {
            foreach ($this->facilityIds($id, $companyId) as $existingBranchId) {
                if (!in_array($existingBranchId, $allowedBranchIds, true)) {
                    $branches[] = $existingBranchId;
                }
            }
            $branches = array_values(array_unique($branches));
            sort($branches);
        }
        $this->assertLicenseFree($companyId, $license, $id);

        $this->his->beginTransaction();
        try {
            $stmt = $this->his->prepare(
                'UPDATE his_practitioners
                 SET license_no = :lic, specialty = :spec, specialty_ar = :spec_ar, updated_by_user_id = :actor
                 WHERE id = :id AND company_id = :cid'
            );
            $stmt->execute([
                'lic' => $license,
                'spec' => $specialty,
                'spec_ar' => $specialtyAr,
                'actor' => $actorUserId > 0 ? $actorUserId : null,
                'id' => $id,
                'cid' => $companyId,
            ]);
            $this->replaceFacilities($id, $companyId, $branches);
            $this->his->commit();
        } catch (\Throwable $e) {
            if ($this->his->inTransaction()) {
                $this->his->rollBack();
            }
            throw $e;
        }

        return $this->requireOwned($companyId, $id, $allowedBranchIds);
    }

    /** @param list<int>|null $allowedBranchIds */
    public function setStatus(int $companyId, int $actorUserId, int $id, string $status, ?array $allowedBranchIds): array
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('invalid_status');
        }
        $this->requireOwned($companyId, $id, $allowedBranchIds);
        if ($allowedBranchIds !== null) {
            foreach ($this->facilityIds($id, $companyId) as $branchId) {
                if (!in_array($branchId, $allowedBranchIds, true)) {
                    throw new RuntimeException('practitioner_denied');
                }
            }
        }
        $stmt = $this->his->prepare(
            'UPDATE his_practitioners SET status = :st, updated_by_user_id = :actor WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute([
            'st' => $status,
            'actor' => $actorUserId > 0 ? $actorUserId : null,
            'id' => $id,
            'cid' => $companyId,
        ]);

        return $this->requireOwned($companyId, $id, $allowedBranchIds);
    }

    public function findPractitioner(int $userId, int $companyId): ?array
    {
        if ($userId < 1 || $companyId < 1) {
            return null;
        }
        $stmt = $this->his->prepare(
            "SELECT id, company_id, employee_id, user_id, license_no, specialty, specialty_ar, status
             FROM his_practitioners
             WHERE company_id = :cid AND user_id = :uid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['cid' => $companyId, 'uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $user = $this->erp->prepare(
            "SELECT id FROM rateb_users
             WHERE id = :id AND company_id = :cid AND status = 'active' AND COALESCE(is_super_admin, 0) = 0 LIMIT 1"
        );
        $user->execute(['id' => $userId, 'cid' => $companyId]);
        if ((int) $user->fetchColumn() !== $userId) {
            return null;
        }

        return $this->present($row, $this->facilityIds((int) $row['id'], $companyId));
    }

    /** @param array<string, mixed> $row @param list<int> $facilities @return array<string, mixed> */
    private function present(array $row, array $facilities): array
    {
        $employee = $this->erp->prepare(
            'SELECT employee_code, name FROM rateb_employees WHERE id = :id AND company_id = :cid LIMIT 1'
        );
        $employee->execute(['id' => (int) $row['employee_id'], 'cid' => (int) $row['company_id']]);
        $emp = $employee->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'id' => (int) $row['id'],
            'company_id' => (int) $row['company_id'],
            'employee_id' => (int) $row['employee_id'],
            'user_id' => (int) $row['user_id'],
            'employee_code' => (string) ($emp['employee_code'] ?? ''),
            'employee_name' => (string) ($emp['name'] ?? ''),
            'license_no' => (string) $row['license_no'],
            'specialty' => (string) $row['specialty'],
            'specialty_ar' => $row['specialty_ar'] !== null ? (string) $row['specialty_ar'] : '',
            'status' => (string) $row['status'],
            'branch_ids' => $facilities,
        ];
    }

    /** @return array{id:int, user_id:int} */
    private function requireEligibleEmployee(int $companyId, int $employeeId): array
    {
        if ($employeeId < 1) {
            throw new RuntimeException('employee_required');
        }
        $stmt = $this->erp->prepare(
            'SELECT id, company_id, user_id, status FROM rateb_employees WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $employeeId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) $row['company_id'] !== $companyId) {
            throw new RuntimeException('employee_denied');
        }
        if ((string) $row['status'] !== 'active') {
            throw new RuntimeException('employee_inactive');
        }
        $userId = (int) ($row['user_id'] ?? 0);
        if ($userId < 1) {
            throw new RuntimeException('employee_user_required');
        }
        $user = $this->erp->prepare(
            "SELECT id FROM rateb_users
             WHERE id = :id AND company_id = :cid AND status = 'active' AND COALESCE(is_super_admin, 0) = 0 LIMIT 1"
        );
        $user->execute(['id' => $userId, 'cid' => $companyId]);
        if ((int) $user->fetchColumn() !== $userId) {
            throw new RuntimeException('employee_user_required');
        }
        $exists = $this->his->prepare(
            'SELECT id FROM his_practitioners WHERE company_id = :cid AND employee_id = :eid LIMIT 1'
        );
        $exists->execute(['cid' => $companyId, 'eid' => $employeeId]);
        if ((int) $exists->fetchColumn() > 0) {
            throw new RuntimeException('duplicate_employee');
        }

        return ['id' => $employeeId, 'user_id' => $userId];
    }

    /**
     * @param mixed $raw
     * @param list<int>|null $allowedBranchIds
     * @return list<int>
     */
    private function requireFacilities(int $companyId, mixed $raw, ?array $allowedBranchIds): array
    {
        $ids = [];
        foreach (is_array($raw) ? $raw : [] as $value) {
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        if ($ids === []) {
            throw new RuntimeException('facility_required');
        }
        foreach ($ids as $branchId) {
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

        return $ids;
    }

    /** @param list<int> $branchIds */
    private function replaceFacilities(int $practitionerId, int $companyId, array $branchIds): void
    {
        $this->his->prepare('DELETE FROM his_practitioner_facilities WHERE practitioner_id = :id AND company_id = :cid')
            ->execute(['id' => $practitionerId, 'cid' => $companyId]);
        $ins = $this->his->prepare(
            'INSERT INTO his_practitioner_facilities (practitioner_id, company_id, branch_id) VALUES (:pid, :cid, :bid)'
        );
        foreach ($branchIds as $branchId) {
            $ins->execute(['pid' => $practitionerId, 'cid' => $companyId, 'bid' => $branchId]);
        }
    }

    /** @return list<int> */
    private function facilityIds(int $practitionerId, int $companyId): array
    {
        $stmt = $this->his->prepare(
            'SELECT branch_id FROM his_practitioner_facilities WHERE practitioner_id = :id AND company_id = :cid ORDER BY branch_id'
        );
        $stmt->execute(['id' => $practitionerId, 'cid' => $companyId]);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** @param list<int> $facilities @param list<int>|null $allowedBranchIds */
    private function visible(array $facilities, ?array $allowedBranchIds): bool
    {
        if ($allowedBranchIds === null) {
            return true;
        }
        foreach ($facilities as $branchId) {
            if (in_array($branchId, $allowedBranchIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<int> $facilities
     * @param list<int>|null $allowedBranchIds
     * @return list<int>
     */
    private function visibleFacilities(array $facilities, ?array $allowedBranchIds): array
    {
        if ($allowedBranchIds === null) {
            return $facilities;
        }
        $visible = [];
        foreach ($facilities as $branchId) {
            if (in_array($branchId, $allowedBranchIds, true)) {
                $visible[] = $branchId;
            }
        }

        return $visible;
    }

    /** @param list<int>|null $allowedBranchIds @return array<string, mixed> */
    private function requireOwned(int $companyId, int $id, ?array $allowedBranchIds): array
    {
        $stmt = $this->his->prepare(
            'SELECT id, company_id, employee_id, user_id, license_no, specialty, specialty_ar, status
             FROM his_practitioners WHERE id = :id AND company_id = :cid LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('practitioner_denied');
        }
        $facilities = $this->facilityIds($id, $companyId);
        if (!$this->visible($facilities, $allowedBranchIds)) {
            throw new RuntimeException('practitioner_denied');
        }

        return $this->present($row, $facilities);
    }

    private function assertLicenseFree(int $companyId, string $license, int $exceptId): void
    {
        $stmt = $this->his->prepare(
            'SELECT id FROM his_practitioners WHERE company_id = :cid AND license_no = :lic AND id <> :id LIMIT 1'
        );
        $stmt->execute(['cid' => $companyId, 'lic' => $license, 'id' => $exceptId]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new RuntimeException('duplicate_license');
        }
    }

    private function license(string $value): string
    {
        $value = strtoupper(trim($value));
        if (!preg_match('/^[A-Z0-9][A-Z0-9\-]{1,39}$/', $value)) {
            throw new RuntimeException('invalid_license');
        }

        return $value;
    }

    private function specialty(string $value): string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > 120) {
            throw new RuntimeException('invalid_specialty');
        }

        return $value;
    }

    private function optionalSpecialty(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > 120) {
            throw new RuntimeException('invalid_specialty');
        }

        return $value;
    }

    private function requireCompany(int $companyId): void
    {
        if ($companyId < 1) {
            throw new RuntimeException('company_required');
        }
    }
}
