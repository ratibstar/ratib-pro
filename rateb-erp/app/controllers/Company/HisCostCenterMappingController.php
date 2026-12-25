<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisCostCenterMappingService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * Healthcare cost-center mapping.
 * Financial rows stay in the ERP database. Super Admin does not receive tenant mapping records.
 */
final class HisCostCenterMappingController extends Controller
{
    public function show(): void
    {
        if ($this->platformBoundary()) {
            $this->view('his/cost-center-mapping', [
                'title' => __('his_nav_cost_center_mapping'),
                'platform' => true,
                'csrf' => Csrf::token(),
            ], 'main');
            return;
        }
        $ctx = $this->tenantContext(false);
        if ($ctx === null) {
            $this->notFound();
            return;
        }
        if (!$this->audit($ctx, 'his_cost_center_mapping_listed', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $filters = [
            'status' => trim((string) ($_GET['status'] ?? '')),
            'branch_id' => (int) ($_GET['branch_id'] ?? 0),
        ];
        $rows = [];
        $detail = null;
        $facilities = [];
        $units = [];
        $costCenters = [];
        $blocked = null;
        $canManage = $this->canManage();
        try {
            $allowed = $this->allowedBranches($ctx);
            $service = $this->service();
            $rows = $service->list($ctx['company_id'], $filters, $allowed);
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $branchForUnits = (int) ($filters['branch_id'] ?? 0);
            if ($branchForUnits < 1 && $ctx['branch_id'] !== null) {
                $branchForUnits = $ctx['branch_id'];
            }
            $unitFacilities = $branchForUnits > 0 ? [$branchForUnits] : array_map(
                static fn (array $facility): int => (int) $facility['id'],
                $facilities
            );
            foreach ($unitFacilities as $facilityId) {
                if ($facilityId > 0 && $this->facilityAllowed($ctx, $facilityId)) {
                    foreach ($org->unitsForFacility($ctx['company_id'], $facilityId) as $unit) {
                        $units[] = $unit;
                    }
                }
            }
            $costCenters = $service->costCenters($ctx['company_id'], $allowed);
            $detailId = (int) ($_GET['id'] ?? 0);
            if ($detailId > 0) {
                $detail = $service->find($ctx['company_id'], $detailId, $allowed);
            }
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/cost-center-mapping', [
            'title' => __('his_nav_cost_center_mapping'),
            'platform' => false,
            'filters' => $filters,
            'rows' => $rows,
            'detail' => $detail,
            'facilities' => $facilities,
            'units' => $units,
            'costCenters' => $costCenters,
            'canManage' => $canManage,
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
            'basePath' => $this->basePath(),
        ], 'main');
    }

    public function save(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisCostCenterMappingService $service): array {
            $id = (int) $this->input('id', 0);
            $payload = [
                'branch_id' => (int) $this->input('branch_id', 0),
                'facility_id' => (int) $this->input('facility_id', 0),
                'org_unit_id' => (int) $this->input('org_unit_id', 0),
                'cost_center_id' => (int) $this->input('cost_center_id', 0),
            ];
            if ($id > 0) {
                $row = $service->update($ctx['company_id'], $ctx['user_id'], $id, $payload, $allowed);

                return ['his_cost_center_mapping_updated', $row];
            }
            $row = $service->create($ctx['company_id'], $ctx['user_id'], $payload, $allowed);

            return ['his_cost_center_mapping_created', $row];
        });
    }

    public function status(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisCostCenterMappingService $service): array {
            $status = trim((string) $this->input('status', ''));
            $row = $service->setStatus(
                $ctx['company_id'],
                $ctx['user_id'],
                (int) $this->input('id', 0),
                $status,
                $allowed
            );
            $action = $status === 'inactive' ? 'his_cost_center_mapping_deactivated' : 'his_cost_center_mapping_activated';

            return [$action, $row];
        });
    }

    /** @param callable(array{user_id:int, company_id:int, branch_id:?int}, ?array, HisCostCenterMappingService): array{0:string,1:array<string,mixed>} $work */
    private function write(callable $work): void
    {
        if ($this->platformBoundary() || $this->tenantContext(true) === null) {
            $this->notFound();
            return;
        }
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $ctx = $this->tenantContext(true);
        if ($ctx === null) {
            $this->notFound();
            return;
        }
        try {
            $allowed = $this->allowedBranches($ctx);
            [$action, $row] = $work($ctx, $allowed, $this->service());
            if (!$this->audit($ctx, $action, (string) $row['id'], (int) $row['branch_id'], [
                'org_unit_id' => (int) $row['org_unit_id'],
                'cost_center_id' => (int) $row['cost_center_id'],
                'status' => (string) $row['status'],
            ])) {
                $this->unavailable();
                return;
            }
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $this->back(in_array($code, self::errorCodes(), true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisCostCenterMappingService
    {
        return new HisCostCenterMappingService(Database::connection(), HisDatabase::connection());
    }

    private function platformBoundary(): bool
    {
        if (HisAccess::platformAdminShell()) {
            return true;
        }

        return function_exists('rateb_is_super_admin') && rateb_is_super_admin();
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int}|null */
    private function tenantContext(bool $manage): ?array
    {
        if ($this->platformBoundary()) {
            return null;
        }
        $ctx = HisAccess::context();
        if ($ctx === null) {
            return null;
        }
        if ($manage ? !$this->canManage() : !$this->canView()) {
            return null;
        }

        return $ctx;
    }

    private function canView(): bool
    {
        return function_exists('rateb_can') && rateb_can('accounting.view');
    }

    private function canManage(): bool
    {
        return function_exists('rateb_can') && rateb_can('accounting.manage');
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @return list<int>
     */
    private function allowedBranches(array $ctx): array
    {
        if ($ctx['branch_id'] !== null) {
            return $this->facilityAllowed($ctx, $ctx['branch_id']) ? [$ctx['branch_id']] : [];
        }
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $ids = [];
            foreach ($org->facilities($ctx['company_id']) as $facility) {
                $id = (int) ($facility['id'] ?? 0);
                if ($id > 0 && $this->facilityAllowed($ctx, $id)) {
                    $ids[] = $id;
                }
            }

            return $ids;
        } catch (Throwable) {
            return [];
        }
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
        if (function_exists('rateb_can_access_branch') && !rateb_can_access_branch($branchId)) {
            return false;
        }
        try {
            return HisAuthorizationService::forRuntime()->canAccessFacility($ctx['user_id'], $ctx['company_id'], $branchId);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed>|null $payload
     */
    private function audit(array $ctx, string $action, string $resourceId, ?int $branchId, ?array $payload = null): bool
    {
        try {
            SensitiveAuditService::forHis()->append(
                $ctx['company_id'],
                $ctx['user_id'],
                $action,
                'rateb_his_cost_center_maps',
                $resourceId,
                $branchId,
                'sensitive',
                $payload,
                isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
                isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null
            );
        } catch (HisAuditFailure) {
            return false;
        }

        return true;
    }

    private function basePath(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if (str_contains($uri, 'accounting/cost-center-mapping')) {
            return 'accounting/cost-center-mapping';
        }

        return 'his/cost-center-mapping';
    }

    private function back(?string $error, bool $saved = false): void
    {
        $query = [];
        if ($saved) {
            $query['saved'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
        $url = function_exists('rateb_app_url') ? rateb_app_url($this->basePath()) : '/admin/accounting/cost-center-mapping';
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

    /** @return list<string> */
    private static function errorCodes(): array
    {
        return [
            'csrf_invalid', 'unavailable', 'invalid_status', 'duplicate_mapping', 'facility_denied',
            'facility_mismatch', 'unit_denied', 'cost_center_denied', 'cost_center_branch_denied', 'mapping_denied',
        ];
    }

    private static function noticeCode(mixed $value): ?string
    {
        $code = is_string($value) ? $value : '';

        return in_array($code, self::errorCodes(), true) ? $code : null;
    }
}
