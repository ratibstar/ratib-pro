<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use PDO;
use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\ErpRbacHisPermissionSource;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\Foundation\HisOrganizationAccess;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use RuntimeException;
use Throwable;

/**
 * Facility, branch, and department management for every HIS company.
 * Companies and branches stay in the ERP. Departments and locations are stored in admin_his
 * and reference existing ERP HR departments. Platform Super Admin selects a company.
 * Tenant users stay in their own company. This page does not open clinical charts
 * and does not create organizational units automatically.
 */
final class HisFacilityController extends Controller
{
    private static ?PDO $testHis = null;

    private static bool $httpTest = false;

    private int $redirectCompanyId = 0;

    private bool $redirectPlatform = false;

    /**
     * Local HTTP tests only. Production never sets RATEB_HIS_FACILITY_HTTP_TEST.
     */
    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::httpTestSeamAllowed()) {
            throw new RuntimeException('facility test seam disabled');
        }
        self::$testHis = $his;
        self::$httpTest = true;
    }

    public function show(): void
    {
        $gate = $this->gate(false);
        if ($gate === null) {
            $this->notFound();
            return;
        }
        $this->rememberRedirect($gate);
        $access = $this->access();
        $error = self::noticeCode($_GET['error'] ?? null);
        $saved = isset($_GET['saved']) && (string) $_GET['saved'] === '1';

        if (!empty($gate['needs_company'])) {
            $this->view('his/facility', [
                'title' => __('his_nav_facility'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $access->companies(),
                'selectedCompanyId' => 0,
                'blocked' => null,
                'csrf' => Csrf::token(),
                'saved' => false,
                'error' => $error,
                'canWrite' => false,
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
        $blocked = null;
        $facilities = [];
        $selected = null;
        $units = [];
        $hrDepartments = [];
        $users = [];
        $assignments = [];
        $organization = null;
        $unitTypeFilter = strtolower(trim((string) ($_GET['unit_type'] ?? '')));
        if ($unitTypeFilter !== '' && !OrganizationStructureService::isUnitType($unitTypeFilter)) {
            $unitTypeFilter = '';
        }
        try {
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $organization = $org->organization($ctx['company_id']);
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityVisible($gate, (int) $facility['id'])
            ));
            $requested = (int) ($_GET['branch_id'] ?? 0);
            if ($requested > 0 && !$access->branchBelongsToCompany($ctx['company_id'], $requested)) {
                $this->notFound();
                return;
            }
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
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $access->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'organization' => $organization,
            'facilities' => $facilities,
            'selected' => $selected,
            'units' => $units,
            'unitTypeFilter' => $unitTypeFilter,
            'locationTypes' => OrganizationStructureService::LOCATION_TYPES,
            'unitTypes' => OrganizationStructureService::UNIT_TYPES,
            'hrDepartments' => $hrDepartments,
            'users' => $users,
            'assignments' => $assignments,
            'blocked' => $blocked,
            'csrf' => Csrf::token(),
            'saved' => $saved,
            'error' => $error,
            'canWrite' => !empty($gate['can_manage']),
        ], $this->pageLayout());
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
            $org = new OrganizationStructureService($this->erp(), $this->his());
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
            $org = new OrganizationStructureService($this->erp(), $this->his());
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
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $unit = $org->unit($ctx['company_id'], $unitId);
            if ($unit === null || (int) $unit['branch_id'] !== $branchId) {
                throw new RuntimeException('org_unit_tenant_mismatch');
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
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $unit = $org->unit($ctx['company_id'], $unitId);
            if ($unit === null || (int) $unit['branch_id'] !== $branchId) {
                throw new RuntimeException('org_unit_tenant_mismatch');
            }
            $org->assignUserToUnit($ctx['company_id'], $userId, $unitId);
            if (!$this->audit($ctx, 'his_user_unit_assigned', (string) $unitId, $branchId, ['user_id' => $userId])) {
                try {
                    $org->revokeUserFromUnit($ctx['company_id'], $userId, $unitId);
                } catch (Throwable) {
                }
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

    public function updateAssignment(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        $userId = (int) $this->input('user_id', 0);
        $fromUnitId = (int) $this->input('from_unit_id', 0);
        $toUnitId = (int) $this->input('unit_id', 0);
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        try {
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $from = $org->unit($ctx['company_id'], $fromUnitId);
            $to = $org->unit($ctx['company_id'], $toUnitId);
            if ($from === null || $to === null || (int) $from['branch_id'] !== $branchId || (int) $to['branch_id'] !== $branchId) {
                throw new RuntimeException('org_unit_tenant_mismatch');
            }
            $org->reassignUserUnit($ctx['company_id'], $userId, $fromUnitId, $toUnitId);
            if (!$this->audit($ctx, 'his_user_unit_reassigned', (string) $toUnitId, $branchId, [
                'user_id' => $userId,
                'from_unit_id' => $fromUnitId,
            ])) {
                try {
                    $org->revokeUserFromUnit($ctx['company_id'], $userId, $toUnitId);
                } catch (Throwable) {
                }
                $org->restoreUserUnitAssignment($ctx['company_id'], $userId, $fromUnitId);
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                'his_facility_assign',
                'his_org_unit',
                $toUnitId,
                __('his_notif_facility_assign_title'),
                __('his_notif_facility_assign_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    public function revokeAssignment(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        $userId = (int) $this->input('user_id', 0);
        $unitId = (int) $this->input('unit_id', 0);
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        try {
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $unit = $org->unit($ctx['company_id'], $unitId);
            if ($unit === null || (int) $unit['branch_id'] !== $branchId) {
                throw new RuntimeException('org_unit_tenant_mismatch');
            }
            $org->revokeUserFromUnit($ctx['company_id'], $userId, $unitId);
            if (!$this->audit($ctx, 'his_user_unit_revoked', (string) $unitId, $branchId, ['user_id' => $userId])) {
                $org->restoreUserUnitAssignment($ctx['company_id'], $userId, $unitId);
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

    public function updateLocation(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        $unitId = (int) $this->input('unit_id', 0);
        $name = trim((string) $this->input('name', ''));
        $nameAr = trim((string) $this->input('name_ar', ''));
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        try {
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $unit = $org->unit($ctx['company_id'], $unitId);
            if ($unit === null || (int) $unit['branch_id'] !== $branchId) {
                throw new RuntimeException('org_unit_tenant_mismatch');
            }
            $previousName = (string) ($unit['name'] ?? '');
            $previousNameAr = isset($unit['name_ar']) ? (string) $unit['name_ar'] : null;
            $org->updateLocationNames($ctx['company_id'], $unitId, $name, $nameAr !== '' ? $nameAr : null);
            if (!$this->audit($ctx, 'his_org_location_renamed', (string) $unitId, $branchId, ['name' => $name])) {
                $org->updateLocationNames($ctx['company_id'], $unitId, $previousName, $previousNameAr);
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                'his_facility_location',
                'his_org_unit',
                $unitId,
                __('his_notif_facility_location_title'),
                __('his_notif_facility_location_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    /**
     * @return array{ok:bool, platform:bool, needs_company:bool, can_manage:bool, user_id:int, company_id:int, branch_id:?int}|null
     */
    private function gate(bool $manage): ?array
    {
        if (HisAccess::disabledByOperator()) {
            return null;
        }
        try {
            $access = $this->access();
            $decision = $access->authorize($manage, $access->requestedCompanyId());
        } catch (Throwable) {
            return null;
        }

        return !empty($decision['ok']) ? $decision : null;
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int, platform:bool}|null */
    private function writer(): ?array
    {
        $gate = $this->gate(true);
        if ($gate === null || !empty($gate['needs_company'])) {
            $this->notFound();
            return null;
        }
        $this->rememberRedirect($gate);
        $branchId = (int) $this->input('branch_id', 0);
        if (!$this->validateCsrf()) {
            $this->back($branchId, 'csrf_invalid');
            return null;
        }
        if ($branchId > 0 && !$this->access()->branchBelongsToCompany((int) $gate['company_id'], $branchId)) {
            $this->back($branchId, 'facility_denied');
            return null;
        }

        return $this->contextFromGate($gate);
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $gate */
    private function rememberRedirect(array $gate): void
    {
        $this->redirectPlatform = !empty($gate['platform']);
        $this->redirectCompanyId = (int) $gate['company_id'];
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $gate
     * @return array{user_id:int, company_id:int, branch_id:?int, platform:bool}
     */
    private function contextFromGate(array $gate): array
    {
        return [
            'user_id' => (int) $gate['user_id'],
            'company_id' => (int) $gate['company_id'],
            'branch_id' => $gate['branch_id'],
            'platform' => !empty($gate['platform']),
        ];
    }

    private function access(): HisOrganizationAccess
    {
        return new HisOrganizationAccess($this->erp());
    }

    /** @param array{platform:bool, company_id:int, user_id:int, branch_id:?int} $gate */
    private function facilityVisible(array $gate, int $branchId): bool
    {
        if ($branchId < 1 || !$this->access()->branchBelongsToCompany((int) $gate['company_id'], $branchId)) {
            return false;
        }
        if (!empty($gate['platform'])) {
            return true;
        }

        return $this->tenantFacilityAllowed($this->contextFromGate($gate), $branchId, true);
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $ctx */
    private function facilityAllowed(array $ctx, int $branchId): bool
    {
        if ($branchId < 1 || !$this->access()->branchBelongsToCompany($ctx['company_id'], $branchId)) {
            return false;
        }
        if (!empty($ctx['platform'])) {
            $stmt = $this->erp()->prepare(
                "SELECT id FROM rateb_branches WHERE id = :id AND company_id = :cid AND status = 'active' LIMIT 1"
            );
            $stmt->execute(['id' => $branchId, 'cid' => $ctx['company_id']]);

            return (int) $stmt->fetchColumn() === $branchId;
        }

        return $this->tenantFacilityAllowed($ctx, $branchId, true);
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function tenantFacilityAllowed(array $ctx, int $branchId, bool $requireActive): bool
    {
        if ($ctx['branch_id'] !== null && $ctx['branch_id'] !== $branchId) {
            return false;
        }
        if (function_exists('rateb_can_access_branch') && !rateb_can_access_branch($branchId)) {
            return false;
        }
        try {
            $erp = $this->erp();
            $authz = new HisAuthorizationService(
                new ErpRbacHisPermissionSource($erp),
                new DatabaseHisScopeSource($erp, fn (): PDO => $this->his())
            );
            if ($requireActive) {
                return $authz->canAccessFacility($ctx['user_id'], $ctx['company_id'], $branchId);
            }

            return $authz->can($ctx['user_id'], $ctx['company_id'], 'his.foundation.admin')
                && ($ctx['branch_id'] === null || $ctx['branch_id'] === $branchId);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function audit(array $ctx, string $action, string $resourceId, int $branchId, array $payload): bool
    {
        try {
            $audit = self::$testHis instanceof PDO && self::httpTestSeamAllowed()
                ? new SensitiveAuditService($this->his())
                : SensitiveAuditService::forHis();
            $audit->append(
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

    private function erp(): PDO
    {
        return Database::connection();
    }

    private function his(): PDO
    {
        if (self::$testHis instanceof PDO && self::httpTestSeamAllowed()) {
            return self::$testHis;
        }

        return HisDatabase::connection();
    }

    private function back(int $branchId, ?string $error, bool $saved = false): void
    {
        $query = [];
        if ($this->redirectPlatform && $this->redirectCompanyId > 0) {
            $query['company_id'] = $this->redirectCompanyId;
        }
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

    private function pageLayout(): ?string
    {
        return self::$httpTest && self::httpTestSeamAllowed() ? null : 'main';
    }

    protected function notFound(): void
    {
        if (self::$httpTest && self::httpTestSeamAllowed()) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Not found';
            exit;
        }
        parent::notFound();
    }

    private function unavailable(): void
    {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo __('his_audit_unavailable');
    }

    private static function httpTestSeamAllowed(): bool
    {
        if (getenv('RATEB_HIS_FACILITY_HTTP_TEST') !== '1') {
            return false;
        }
        if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return $remote === '' || in_array($remote, ['127.0.0.1', '::1'], true);
    }

    private static function noticeCode(mixed $value): ?string
    {
        $code = is_string($value) ? $value : '';
        $allowed = [
            'csrf_invalid', 'facility_denied', 'code_required', 'name_required', 'invalid_unit_type',
            'invalid_status', 'org_unit_duplicate', 'hr_department_tenant_mismatch', 'facility_tenant_mismatch',
            'parent_unit_mismatch', 'user_tenant_mismatch', 'org_unit_tenant_mismatch', 'org_unit_inactive',
            'assignment_not_found', 'assignment_unchanged', 'assignment_facility_mismatch',
            'department_name_from_hr', 'save_failed',
        ];

        return in_array($code, $allowed, true) ? $code : ($code !== '' ? 'save_failed' : null);
    }

    private static function safeError(string $message): string
    {
        return self::noticeCode($message) ?? 'save_failed';
    }
}
