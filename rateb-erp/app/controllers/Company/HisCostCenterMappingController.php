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
use Rateb\App\Foundation\HisCostCenterMappingAccess;
use Rateb\App\Foundation\HisCostCenterMappingService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use RuntimeException;
use Throwable;

/**
 * Healthcare cost-center mapping.
 * Financial rows stay in the ERP database.
 * Platform Super Admin administers a selected company. Tenant users stay in their own company.
 * This module does not open clinical charts.
 */
final class HisCostCenterMappingController extends Controller
{
    private static ?PDO $testHis = null;

    private static bool $httpTest = false;

    private int $redirectCompanyId = 0;

    private bool $redirectPlatform = false;

    /**
     * Local HTTP tests only. Production never sets RATEB_HIS_MAPPING_HTTP_TEST.
     */
    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::httpTestSeamAllowed()) {
            throw new RuntimeException('mapping test seam disabled');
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
        if ($gate['needs_company']) {
            $this->view('his/cost-center-mapping', [
                'title' => __('his_nav_cost_center_mapping'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $access->companies(),
                'selectedCompanyId' => 0,
                'csrf' => Csrf::token(),
                'basePath' => $this->basePath(),
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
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
        $selectedBranchId = 0;
        try {
            $allowed = $this->allowedBranches($gate);
            $service = $this->service();
            $rows = $service->list($ctx['company_id'], $filters, $allowed);
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($gate, (int) $facility['id'])
            ));
            $detailId = (int) ($_GET['id'] ?? 0);
            if ($detailId > 0) {
                $detail = $service->find($ctx['company_id'], $detailId, $allowed);
            }
            $selectedBranchId = (int) ($filters['branch_id'] ?? 0);
            if ($detail !== null) {
                $selectedBranchId = (int) $detail['branch_id'];
            } elseif ($selectedBranchId < 1 && $ctx['branch_id'] !== null) {
                $selectedBranchId = $ctx['branch_id'];
            }
            if ($selectedBranchId > 0 && $this->facilityAllowed($gate, $selectedBranchId)
                && $this->access()->branchBelongsToCompany($ctx['company_id'], $selectedBranchId)
            ) {
                $units = $this->activeUnits($ctx['company_id'], $selectedBranchId);
            } else {
                $selectedBranchId = 0;
            }
            $costCenters = $service->costCenters($ctx['company_id'], $allowed);
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/cost-center-mapping', [
            'title' => __('his_nav_cost_center_mapping'),
            'platform' => $gate['platform'],
            'needsCompany' => false,
            'companies' => $gate['platform'] ? $access->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'selectedBranchId' => $selectedBranchId,
            'filters' => $filters,
            'rows' => $rows,
            'detail' => $detail,
            'facilities' => $facilities,
            'units' => $units,
            'costCenters' => $costCenters,
            'canManage' => $gate['can_manage'],
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
            'basePath' => $this->basePath(),
            'setupPath' => 'his/facility',
        ], $this->pageLayout());
    }

    public function units(): void
    {
        $gate = $this->gate(false);
        if ($gate === null || !empty($gate['needs_company'])) {
            $this->notFound();
            return;
        }
        $companyId = (int) $gate['company_id'];
        $branchId = (int) ($_GET['branch_id'] ?? 0);
        if ($companyId < 1 || $branchId < 1
            || !$this->access()->branchBelongsToCompany($companyId, $branchId)
            || !$this->facilityAllowed($gate, $branchId)
        ) {
            $this->notFound();
            return;
        }
        try {
            $units = [];
            foreach ($this->activeUnits($companyId, $branchId) as $unit) {
                $label = trim((string) ($unit['display_name'] ?? ''));
                if ($label === '') {
                    $label = trim((string) ($unit['code'] ?? ''));
                }
                if ($label === '') {
                    $label = (string) (int) $unit['id'];
                }
                $units[] = [
                    'id' => (int) $unit['id'],
                    'branch_id' => (int) $unit['branch_id'],
                    'label' => $label,
                ];
            }
        } catch (Throwable) {
            $this->json(['ok' => false, 'units' => []], 503);
            return;
        }
        $this->json([
            'ok' => true,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'units' => $units,
        ]);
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
        $gate = $this->gate(true);
        if ($gate === null) {
            $this->notFound();
            return;
        }
        $this->rememberRedirect($gate);
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $postedBranch = (int) $this->input('branch_id', 0);
        if ($postedBranch > 0 && (
            !$this->access()->branchBelongsToCompany((int) $gate['company_id'], $postedBranch)
            || !$this->facilityAllowed($gate, $postedBranch)
        )) {
            $this->back('facility_denied');
            return;
        }
        $ctx = $this->contextFromGate($gate);
        try {
            $allowed = $this->allowedBranches($gate);
            [$action, $row] = $work($ctx, $allowed, $this->service());
            if ((int) ($row['company_id'] ?? 0) !== $ctx['company_id']) {
                $this->notFound();
                return;
            }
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

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $gate */
    private function rememberRedirect(array $gate): void
    {
        $this->redirectPlatform = !empty($gate['platform']);
        $this->redirectCompanyId = (int) $gate['company_id'];
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $gate
     * @return array{user_id:int, company_id:int, branch_id:?int}
     */
    private function contextFromGate(array $gate): array
    {
        return [
            'user_id' => (int) $gate['user_id'],
            'company_id' => (int) $gate['company_id'],
            'branch_id' => $gate['branch_id'],
        ];
    }

    private function access(): HisCostCenterMappingAccess
    {
        return new HisCostCenterMappingAccess($this->erp());
    }

    /** @return list<array<string, mixed>> */
    private function activeUnits(int $companyId, int $branchId): array
    {
        $org = new OrganizationStructureService($this->erp(), $this->his());
        $units = [];
        $isAr = str_starts_with(strtolower(function_exists('rateb_locale') ? (string) rateb_locale() : 'ar'), 'ar');
        foreach ($org->unitsForFacility($companyId, $branchId) as $unit) {
            if ((int) ($unit['company_id'] ?? 0) !== $companyId || (int) ($unit['branch_id'] ?? 0) !== $branchId) {
                continue;
            }
            if ((string) ($unit['status'] ?? '') !== 'active') {
                continue;
            }
            $arabic = trim((string) ($unit['name_ar'] ?? ''));
            if ($isAr && $arabic !== '') {
                $unit['display_name'] = $arabic;
            }
            $units[] = $unit;
        }

        return $units;
    }

    private function service(): HisCostCenterMappingService
    {
        return new HisCostCenterMappingService($this->erp(), $this->his());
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

    /**
     * @param array{platform:bool, company_id:int, user_id:int, branch_id:?int} $gate
     * @return list<int>
     */
    private function allowedBranches(array $gate): array
    {
        if (!empty($gate['platform'])) {
            return $this->access()->activeFacilityIds((int) $gate['company_id']);
        }
        $ctx = $this->contextFromGate($gate);
        if ($ctx['branch_id'] !== null) {
            return $this->facilityAllowed($gate, $ctx['branch_id']) ? [$ctx['branch_id']] : [];
        }
        try {
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $ids = [];
            foreach ($org->facilities($ctx['company_id']) as $facility) {
                $id = (int) ($facility['id'] ?? 0);
                if ($id > 0 && $this->facilityAllowed($gate, $id)) {
                    $ids[] = $id;
                }
            }

            return $ids;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array{platform:bool, company_id:int, user_id:int, branch_id:?int} $gate */
    private function facilityAllowed(array $gate, int $branchId): bool
    {
        if ($branchId < 1) {
            return false;
        }
        if (!empty($gate['platform'])) {
            return in_array($branchId, $this->access()->activeFacilityIds((int) $gate['company_id']), true);
        }
        $ctx = $this->contextFromGate($gate);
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

            return $authz->canAccessFacility($ctx['user_id'], $ctx['company_id'], $branchId);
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
            $audit = self::$testHis instanceof PDO && self::httpTestSeamAllowed()
                ? new SensitiveAuditService($this->his())
                : SensitiveAuditService::forHis();
            $audit->append(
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
        $url = function_exists('rateb_app_url') ? rateb_app_url($this->basePath()) : '/admin/accounting/cost-center-mapping';
        $query = [];
        if ($this->redirectPlatform && $this->redirectCompanyId > 0) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $existing);
            if ((int) ($existing['company_id'] ?? 0) !== $this->redirectCompanyId) {
                $query['company_id'] = $this->redirectCompanyId;
            }
        }
        if ($saved) {
            $query['saved'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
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
        if (getenv('RATEB_HIS_MAPPING_HTTP_TEST') !== '1') {
            return false;
        }
        if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return $remote === '' || in_array($remote, ['127.0.0.1', '::1'], true);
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
