<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * Facility, branch, and department management for Phase 4.
 * Companies and branches stay in the ERP. Departments and locations are stored in admin_his
 * and reference ERP HR departments. The platform Super Admin shell is read-only.
 */
final class HisFacilityController extends Controller
{
    public function show(): void
    {
        if (!HisAccess::canOpenModule('facility')) {
            $this->notFound();
            return;
        }

        $platform = HisAccess::platformAdminShell();
        $error = self::noticeCode($_GET['error'] ?? null);
        $saved = isset($_GET['saved']) && (string) $_GET['saved'] === '1';

        if ($platform) {
            $companies = [];
            $blocked = null;
            try {
                $companies = (new OrganizationStructureService(Database::connection(), Database::connection()))->platformFacilities();
            } catch (Throwable) {
                $blocked = 'erp_unavailable';
            }
            $this->view('his/facility', [
                'title' => __('his_nav_facility'),
                'platform' => true,
                'companies' => $companies,
                'blocked' => $blocked,
                'csrf' => Csrf::token(),
                'saved' => false,
                'error' => $error,
            ], 'main');
            return;
        }

        $ctx = HisAccess::context();
        if ($ctx === null) {
            $this->notFound();
            return;
        }

        $blocked = null;
        $facilities = [];
        $selected = null;
        $units = [];
        $hrDepartments = [];
        $users = [];
        $assignments = [];
        $organization = null;
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $organization = $org->organization($ctx['company_id']);
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $requested = (int) ($_GET['branch_id'] ?? 0);
            if ($requested < 1 && $ctx['branch_id'] !== null) {
                $requested = $ctx['branch_id'];
            }
            if ($requested < 1 && $facilities !== []) {
                $requested = (int) $facilities[0]['id'];
            }
            foreach ($facilities as $facility) {
                if ((int) $facility['id'] === $requested) {
                    $selected = $facility;
                    break;
                }
            }
            if ($selected !== null && (string) ($selected['status'] ?? '') === 'active') {
                $units = $org->unitsForFacility($ctx['company_id'], (int) $selected['id']);
                $assignments = $org->assignmentsForFacility($ctx['company_id'], (int) $selected['id']);
            }
            $hrDepartments = $org->hrDepartments($ctx['company_id']);
            $users = $org->tenantUsers($ctx['company_id']);
        } catch (Throwable) {
            $blocked = 'his_unavailable';
        }

        $this->view('his/facility', [
            'title' => __('his_nav_facility'),
            'platform' => false,
            'organization' => $organization,
            'facilities' => $facilities,
            'selected' => $selected,
            'units' => $units,
            'hrDepartments' => $hrDepartments,
            'users' => $users,
            'assignments' => $assignments,
            'blocked' => $blocked,
            'csrf' => Csrf::token(),
            'saved' => $saved,
            'error' => $error,
            'canWrite' => !HisAccess::platformAdminShell(),
        ], 'main');
    }

    public function storeDepartment(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        $hrId = (int) $this->input('hr_department_id', 0);
        $code = trim((string) $this->input('code', ''));
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $id = $org->createDepartment($ctx['company_id'], $branchId, $hrId, $code, $ctx['user_id']);
            if (!$this->audit($ctx, 'his_org_department_placed', (string) $id, $branchId, ['code' => $code, 'hr_department_id' => $hrId])) {
                $org->setUnitStatus($ctx['company_id'], $id, 'inactive');
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                'his_facility_department',
                'his_org_unit',
                $id,
                __('his_notif_facility_department_title'),
                __('his_notif_facility_department_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    public function storeLocation(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        $name = trim((string) $this->input('name', ''));
        $nameAr = trim((string) $this->input('name_ar', ''));
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $id = $org->createLocation(
                $ctx['company_id'],
                $branchId,
                (int) $this->input('parent_id', 0),
                (string) $this->input('unit_type', ''),
                trim((string) $this->input('code', '')),
                $name,
                $nameAr !== '' ? $nameAr : null,
                $ctx['user_id']
            );
            if (!$this->audit($ctx, 'his_org_location_created', (string) $id, $branchId, ['name' => $name])) {
                $org->setUnitStatus($ctx['company_id'], $id, 'inactive');
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                'his_facility_location',
                'his_org_unit',
                $id,
                __('his_notif_facility_location_title'),
                __('his_notif_facility_location_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    public function updateStatus(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        $unitId = (int) $this->input('unit_id', 0);
        $status = (string) $this->input('status', '');
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $unit = $org->unit($ctx['company_id'], $unitId);
            if ($unit === null || (int) $unit['branch_id'] !== $branchId) {
                throw new \RuntimeException('org_unit_tenant_mismatch');
            }
            $org->setUnitStatus($ctx['company_id'], $unitId, $status);
            if (!$this->audit($ctx, 'his_org_unit_status_changed', (string) $unitId, $branchId, ['status' => $status])) {
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                'his_facility_status',
                'his_org_unit',
                $unitId,
                __('his_notif_facility_status_title'),
                __('his_notif_facility_status_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    public function assignUser(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        $unitId = (int) $this->input('unit_id', 0);
        $userId = (int) $this->input('user_id', 0);
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $unit = $org->unit($ctx['company_id'], $unitId);
            if ($unit === null || (int) $unit['branch_id'] !== $branchId) {
                throw new \RuntimeException('org_unit_tenant_mismatch');
            }
            $org->assignUserToUnit($ctx['company_id'], $userId, $unitId);
            if (!$this->audit($ctx, 'his_user_unit_assigned', (string) $unitId, $branchId, ['user_id' => $userId])) {
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                'his_facility_assign',
                'his_org_unit',
                $unitId,
                __('his_notif_facility_assign_title'),
                __('his_notif_facility_assign_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int}|null */
    private function writer(): ?array
    {
        if (!HisAccess::canOpenModule('facility') || HisAccess::platformAdminShell()) {
            $this->notFound();
            return null;
        }
        if (!$this->validateCsrf()) {
            $this->back((int) $this->input('branch_id', 0), 'csrf_invalid');
            return null;
        }
        $ctx = HisAccess::context();
        if ($ctx === null) {
            $this->notFound();
            return null;
        }

        return $ctx;
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function facilityAllowed(array $ctx, int $branchId): bool
    {
        if ($branchId < 1) {
            return false;
        }
        if ($ctx['branch_id'] !== null && $ctx['branch_id'] !== $branchId) {
            return false;
        }
        try {
            return HisAuthorizationService::forRuntime()->canAccessFacility($ctx['user_id'], $ctx['company_id'], $branchId);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function audit(array $ctx, string $action, string $resourceId, int $branchId, array $payload): bool
    {
        try {
            SensitiveAuditService::forHis()->append(
                $ctx['company_id'],
                $ctx['user_id'],
                $action,
                'his_org_unit',
                $resourceId,
                $branchId,
                'internal',
                $payload,
                isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
                isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null
            );
        } catch (HisAuditFailure) {
            return false;
        }

        return true;
    }

    private function back(int $branchId, ?string $error, bool $saved = false): void
    {
        $query = [];
        if ($branchId > 0) {
            $query['branch_id'] = $branchId;
        }
        if ($saved) {
            $query['saved'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/facility') : '/admin/his/facility';
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $this->redirect($url);
    }

    private function unavailable(): void
    {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo __('his_audit_unavailable');
    }

    private static function noticeCode(mixed $value): ?string
    {
        $code = is_string($value) ? $value : '';
        $allowed = [
            'csrf_invalid', 'facility_denied', 'code_required', 'name_required', 'invalid_unit_type',
            'invalid_status', 'org_unit_duplicate', 'hr_department_tenant_mismatch', 'facility_tenant_mismatch',
            'parent_unit_mismatch', 'user_tenant_mismatch', 'org_unit_tenant_mismatch', 'save_failed',
        ];

        return in_array($code, $allowed, true) ? $code : ($code !== '' ? 'save_failed' : null);
    }

    private static function safeError(string $message): string
    {
        return self::noticeCode($message) ?? 'save_failed';
    }
}
