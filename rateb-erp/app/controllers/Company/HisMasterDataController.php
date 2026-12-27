<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisMasterDataService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * HIS master data for reference lists ERP does not own.
 * The platform Super Admin shell does not list tenant reference rows.
 */
final class HisMasterDataController extends Controller
{
    public function show(): void
    {
        if (!HisAccess::canOpenModule('master-data')) {
            $this->notFound();
            return;
        }
        if (HisAccess::platformAdminShell()) {
            $this->view('his/master-data', [
                'title' => __('his_nav_master_data'),
                'platform' => true,
                'csrf' => Csrf::token(),
            ], 'main');
            return;
        }
        $ctx = HisAccess::context();
        if ($ctx === null || !$this->canManage($ctx)) {
            $this->notFound();
            return;
        }
        if (!$this->audit($ctx, 'his_master_data_listed', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $filters = [
            'category' => trim((string) ($_GET['category'] ?? '')),
            'status' => trim((string) ($_GET['status'] ?? '')),
            'branch_id' => (int) ($_GET['branch_id'] ?? 0),
            'scope' => trim((string) ($_GET['scope'] ?? '')),
        ];
        $rows = [];
        $detail = null;
        $facilities = [];
        $units = [];
        $unitNames = [];
        $blocked = null;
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
            if ($branchForUnits < 1 && count($facilities) === 1) {
                $branchForUnits = (int) $facilities[0]['id'];
            }
            if ($branchForUnits > 0 && $this->facilityAllowed($ctx, $branchForUnits)) {
                $units = $org->unitsForFacility($ctx['company_id'], $branchForUnits);
            }
            $unitNames = $org->unitNameIndex($ctx['company_id']);
            $detailId = (int) ($_GET['id'] ?? 0);
            if ($detailId > 0) {
                $detail = $service->find($ctx['company_id'], $detailId, $allowed);
            }
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/master-data', [
            'title' => __('his_nav_master_data'),
            'platform' => false,
            'filters' => $filters,
            'rows' => $rows,
            'detail' => $detail,
            'facilities' => $facilities,
            'units' => $units,
            'unitNames' => $unitNames,
            'categories' => HisMasterDataService::CATEGORIES,
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
        ], 'main');
    }

    public function save(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisMasterDataService $service): array {
            $id = (int) $this->input('id', 0);
            if ($id > 0) {
                $row = $service->update($ctx['company_id'], $ctx['user_id'], $id, [
                    'name' => (string) $this->input('name', ''),
                    'name_ar' => (string) $this->input('name_ar', ''),
                    'org_unit_id' => (int) $this->input('org_unit_id', 0),
                ], $allowed);

                return ['his_master_data_updated', $row];
            }
            $row = $service->create($ctx['company_id'], $ctx['user_id'], [
                'category' => (string) $this->input('category', ''),
                'code' => (string) $this->input('code', ''),
                'name' => (string) $this->input('name', ''),
                'name_ar' => (string) $this->input('name_ar', ''),
                'branch_id' => (int) $this->input('branch_id', 0),
                'org_unit_id' => (int) $this->input('org_unit_id', 0),
            ], $allowed);

            return ['his_master_data_created', $row];
        });
    }

    public function status(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisMasterDataService $service): array {
            $status = trim((string) $this->input('status', ''));
            $row = $service->setStatus(
                $ctx['company_id'],
                $ctx['user_id'],
                (int) $this->input('id', 0),
                $status,
                $allowed
            );
            $action = $status === 'inactive' ? 'his_master_data_deactivated' : 'his_master_data_activated';

            return [$action, $row];
        });
    }

    /** @param callable(array{user_id:int, company_id:int, branch_id:?int}, ?array, HisMasterDataService): array{0:string,1:array<string,mixed>} $work */
    private function write(callable $work): void
    {
        if (!HisAccess::canOpenModule('master-data') || HisAccess::platformAdminShell()) {
            $this->notFound();
            return;
        }
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $ctx = HisAccess::context();
        if ($ctx === null || !$this->canManage($ctx)) {
            $this->notFound();
            return;
        }
        try {
            $allowed = $this->allowedBranches($ctx);
            [$action, $row] = $work($ctx, $allowed, $this->service());
            if (!$this->audit($ctx, $action, (string) $row['id'], $row['branch_id'] !== null ? (int) $row['branch_id'] : $ctx['branch_id'], [
                'category' => $row['category'],
                'code' => $row['code'],
                'status' => $row['status'],
            ])) {
                $this->unavailable();
                return;
            }
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $allowedCodes = [
                'invalid_category', 'invalid_code', 'invalid_name', 'invalid_status', 'duplicate_code',
                'facility_denied', 'unit_denied', 'unit_requires_facility', 'sensitive_text', 'master_data_denied',
            ];
            $this->back(in_array($code, $allowedCodes, true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisMasterDataService
    {
        return new HisMasterDataService(Database::connection(), HisDatabase::connection());
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function canManage(array $ctx): bool
    {
        try {
            return HisAuthorizationService::forRuntime()->can(
                $ctx['user_id'],
                $ctx['company_id'],
                'his.foundation.admin',
                $ctx['branch_id']
            );
        } catch (Throwable) {
            return false;
        }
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
                'his_master_data',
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

    private function back(?string $error, bool $saved = false): void
    {
        $query = [];
        if ($saved) {
            $query['saved'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/master-data') : '/admin/his/master-data';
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
            'csrf_invalid', 'unavailable', 'invalid_category', 'invalid_code', 'invalid_name', 'invalid_status',
            'duplicate_code', 'facility_denied', 'unit_denied', 'unit_requires_facility', 'sensitive_text', 'master_data_denied',
        ];

        return in_array($code, $allowed, true) ? $code : null;
    }
}
