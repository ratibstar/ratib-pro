<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Read-only clinical workforce overview for every company and facility.
 * Employees stay in ERP HR. Practitioner profiles and facility assignments stay in HIS.
 * This service does not create records, assign facilities, or open clinical charts.
 * It does not return national IDs, salaries, emails, phones, or notes.
 */
final class HisWorkforceOverviewService
{
    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param list<int>|null $allowedBranchIds null means every facility of the company
     * @return array{
     *   employees:list<array<string, mixed>>,
     *   practitioners:list<array<string, mixed>>,
     *   assignments:list<array<string, mixed>>,
     *   counts:array{employees:int, practitioners:int, assignments:int}
     * }
     */
    public function overview(int $companyId, ?array $allowedBranchIds): array
    {
        if ($companyId < 1) {
            throw new RuntimeException('company_required');
        }

        $departments = $this->departmentNames($companyId);
        $facilities = $this->facilityNames($companyId);
        $practitioners = (new HisPractitionerService($this->erp, $this->his))->list($companyId, $allowedBranchIds);
        $byEmployee = [];
        foreach ($practitioners as $practitioner) {
            $byEmployee[(int) ($practitioner['employee_id'] ?? 0)] = $practitioner;
        }

        $employees = [];
        $seen = [];
        foreach ($this->employeeRows($companyId) as $row) {
            $employeeId = (int) ($row['id'] ?? 0);
            $branchId = (int) ($row['branch_id'] ?? 0);
            $practitioner = $byEmployee[$employeeId] ?? null;
            if (!$this->employeeVisible($branchId, $practitioner !== null, $allowedBranchIds)) {
                continue;
            }
            $seen[$employeeId] = true;
            $employees[] = $this->presentEmployee($row, $practitioner, $departments, $facilities, $allowedBranchIds);
        }

        foreach ($practitioners as $practitioner) {
            $employeeId = (int) ($practitioner['employee_id'] ?? 0);
            if ($employeeId < 1 || isset($seen[$employeeId])) {
                continue;
            }
            $employees[] = $this->presentEmployee([
                'id' => $employeeId,
                'employee_code' => (string) ($practitioner['employee_code'] ?? ''),
                'name' => (string) ($practitioner['employee_name'] ?? ''),
                'status' => '',
                'department_id' => 0,
                'branch_id' => 0,
                'job_title' => '',
                'user_id' => (int) ($practitioner['user_id'] ?? 0),
            ], $practitioner, $departments, $facilities, $allowedBranchIds);
        }

        $assignments = [];
        foreach ($practitioners as $practitioner) {
            foreach (array_map('intval', (array) ($practitioner['branch_ids'] ?? [])) as $branchId) {
                if ($branchId < 1) {
                    continue;
                }
                $assignments[] = [
                    'practitioner_id' => (int) ($practitioner['id'] ?? 0),
                    'employee_id' => (int) ($practitioner['employee_id'] ?? 0),
                    'employee_code' => (string) ($practitioner['employee_code'] ?? ''),
                    'employee_name' => (string) ($practitioner['employee_name'] ?? ''),
                    'license_no' => (string) ($practitioner['license_no'] ?? ''),
                    'branch_id' => $branchId,
                    'branch_name' => (string) ($facilities[$branchId] ?? ''),
                    'practitioner_status' => (string) ($practitioner['status'] ?? ''),
                ];
            }
        }

        return [
            'employees' => $employees,
            'practitioners' => $practitioners,
            'assignments' => $assignments,
            'counts' => [
                'employees' => count($employees),
                'practitioners' => count($practitioners),
                'assignments' => count($assignments),
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function employeeRows(int $companyId): array
    {
        $stmt = $this->erp->prepare(
            'SELECT id, employee_code, name, status, department_id, branch_id, job_title, user_id
             FROM rateb_employees
             WHERE company_id = :cid
             ORDER BY name ASC, id ASC'
        );
        $stmt->execute(['cid' => $companyId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<int, string> */
    private function departmentNames(int $companyId): array
    {
        try {
            $names = [];
            foreach ((new OrganizationStructureService($this->erp, $this->his))->hrDepartments($companyId) as $department) {
                $names[(int) ($department['id'] ?? 0)] = (string) ($department['name'] ?? '');
            }

            return $names;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<int, string> */
    private function facilityNames(int $companyId): array
    {
        $names = [];
        foreach ((new OrganizationStructureService($this->erp, $this->his))->facilities($companyId) as $facility) {
            $names[(int) ($facility['id'] ?? 0)] = (string) ($facility['name'] ?? '');
        }

        return $names;
    }

    /** @param list<int>|null $allowedBranchIds */
    private function employeeVisible(int $branchId, bool $hasVisiblePractitioner, ?array $allowedBranchIds): bool
    {
        if ($allowedBranchIds === null) {
            return true;
        }
        if ($hasVisiblePractitioner) {
            return true;
        }

        return $branchId > 0 && in_array($branchId, $allowedBranchIds, true);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $practitioner
     * @param array<int, string> $departments
     * @param array<int, string> $facilities
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>
     */
    private function presentEmployee(
        array $row,
        ?array $practitioner,
        array $departments,
        array $facilities,
        ?array $allowedBranchIds
    ): array {
        $branchId = (int) ($row['branch_id'] ?? 0);
        $homeVisible = $allowedBranchIds === null || ($branchId > 0 && in_array($branchId, $allowedBranchIds, true));
        $departmentId = (int) ($row['department_id'] ?? 0);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'employee_code' => (string) ($row['employee_code'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'job_title' => (string) ($row['job_title'] ?? ''),
            'department_name' => (string) ($departments[$departmentId] ?? ''),
            'branch_id' => $homeVisible ? $branchId : 0,
            'branch_name' => $homeVisible && $branchId > 0 ? (string) ($facilities[$branchId] ?? '') : '',
            'linked_user' => (int) ($row['user_id'] ?? 0) > 0,
            'kind' => $practitioner === null ? 'employee' : 'practitioner',
            'practitioner_status' => $practitioner === null ? '' : (string) ($practitioner['status'] ?? ''),
            'license_no' => $practitioner === null ? '' : (string) ($practitioner['license_no'] ?? ''),
            'specialty' => $practitioner === null ? '' : (string) ($practitioner['specialty'] ?? ''),
            'specialty_ar' => $practitioner === null ? '' : (string) ($practitioner['specialty_ar'] ?? ''),
            'facility_ids' => $practitioner === null ? [] : array_map('intval', (array) ($practitioner['branch_ids'] ?? [])),
        ];
    }
}
