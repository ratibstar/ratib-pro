<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisFoundationHttpTestSeam;
use Rateb\App\Foundation\HisMasterDataService;
use Rateb\App\Foundation\HisPlatformCompanyScope;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Throwable;

/**
 * HIS master data for one company.
 * Platform Super Admin selects a company. Tenant users stay in their own company.
 */
final class HisMasterDataController extends Controller
{
    use HisFoundationHttpTestSeam;

    private ?HisPlatformCompanyScope $scope = null;

    public function show(): void
    {
        $gate = $this->scope()->gate(false);
        if ($gate === null) {
            $this->notFound();
            return;
        }
        $this->scope()->remember($gate);
        if (!empty($gate['needs_company'])) {
            $this->view('his/master-data', [
                'title' => __('his_nav_master_data'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $this->scope()->companies(),
                'selectedCompanyId' => 0,
                'categories' => HisMasterDataService::CATEGORIES,
                'csrf' => Csrf::token(),
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
        if (empty($gate['platform']) && !$this->canManage($ctx)) {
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
        if ($filters['branch_id'] > 0 && !$this->scope()->branchBelongs($ctx['company_id'], $filters['branch_id'])) {
            $this->notFound();
            return;
        }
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
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $units = $this->unitsForFacilities($org, $ctx, $facilities);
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
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $this->scope()->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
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
        ], $this->pageLayout());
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

    /** @param callable(array{user_id:int, company_id:int, branch_id:?int, platform?:bool}, ?array, HisMasterDataService): array{0:string,1:array<string,mixed>} $work */
    private function write(callable $work): void
    {
        $gate = $this->scope()->gate(true);
        if ($gate === null || !empty($gate['needs_company'])) {
            $this->notFound();
            return;
        }
        $this->scope()->remember($gate);
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $ctx = $this->contextFromGate($gate);
        if (empty($gate['platform']) && !$this->canManage($ctx)) {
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
        return new HisMasterDataService($this->erp(), $this->his());
    }

    private function scope(): HisPlatformCompanyScope
    {
        return $this->scope ??= new HisPlatformCompanyScope($this->erp(), 'master-data');
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $gate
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

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx */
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
     * @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx
     * @return list<int>
     */
    private function allowedBranches(array $ctx): array
    {
        if ($ctx['branch_id'] !== null) {
            return $this->facilityAllowed($ctx, $ctx['branch_id']) ? [$ctx['branch_id']] : [];
        }
        try {
            $org = new OrganizationStructureService($this->erp(), $this->his());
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

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx */
    private function facilityAllowed(array $ctx, int $branchId): bool
    {
        if ($branchId < 1) {
            return false;
        }
        if (!empty($ctx['platform'])) {
            return $this->scope()->facilityAllowed($ctx, $branchId, static fn (): bool => false);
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
            (new SensitiveAuditService($this->his()))->append(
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

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx
     * @param list<array<string, mixed>> $facilities
     * @return list<array<string, mixed>>
     */
    private function unitsForFacilities(OrganizationStructureService $org, array $ctx, array $facilities): array
    {
        $units = [];
        foreach ($facilities as $facility) {
            $branchId = (int) ($facility['id'] ?? 0);
            if ($branchId < 1 || !$this->facilityAllowed($ctx, $branchId)) {
                continue;
            }
            foreach ($org->unitsForFacility($ctx['company_id'], $branchId) as $unit) {
                $unit['facility_name'] = (string) ($facility['name'] ?? '');
                $units[] = $unit;
            }
        }

        return $units;
    }

    private function back(?string $error, bool $saved = false): void
    {
        $query = $this->scope()->query([]);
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
