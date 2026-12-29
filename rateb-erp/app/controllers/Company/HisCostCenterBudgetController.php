<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use PDO;
use Rateb\App\Core\BranchContext;
use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Core\SessionManager;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\HisCostCenterBudgetService as Service;
use Rateb\App\Foundation\HisCostCenterMappingAccess;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use RuntimeException;
use Throwable;

/** Healthcare cost center budgets. Platform admins work in one selected company. */
final class HisCostCenterBudgetController extends Controller
{
    public const PATH = 'accounting/his-cost-center-budget';

    private static ?PDO $testHis = null;

    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::testSeam()) {
            throw new RuntimeException('cost center budget test seam disabled');
        }
        self::$testHis = $his;
    }

    public function show(): void
    {
        $scope = $this->scope(false);
        if ($scope === null) {
            $this->notFound();
            return;
        }
        $data = [
            'title' => __('his_ccb_title'),
            'platform' => $scope['platform'],
            'companies' => $scope['companies'],
            'selectedCompanyId' => $scope['company_id'],
            'canManage' => $scope['can_manage'],
            'canApprove' => $scope['platform'] || (function_exists('rateb_can') && rateb_can('accounting.post')),
            'csrf' => Csrf::token(),
            'basePath' => self::PATH,
            'showNav' => self::$testHis === null,
            'error' => in_array($_GET['error'] ?? null, Service::ERRORS, true) ? $_GET['error'] : null,
            'saved' => ($_GET['saved'] ?? '') === '1',
            'ready' => false,
            'periodId' => 0,
            'periods' => [],
            'facilityId' => 0,
            'facilities' => [],
            'centers' => [],
            'accounts' => [],
            'rows' => [],
            'document' => ['status' => 'draft', 'editable' => true],
            'compare' => ['facilities' => [], 'units' => [], 'centers' => []],
        ];
        $companyId = $scope['company_id'];
        if ($companyId > 0) {
            try {
                $service = $this->service();
                if ($service->ready()) {
                    $this->audit($scope, 'his_cost_center_budget_viewed', 'list', null);
                    $facilities = $service->facilities($companyId, $scope['allowed']);
                    $periods = $service->periods($companyId);
                    $data['facilities'] = $facilities;
                    $data['periods'] = $periods;
                    $data['accounts'] = $service->accounts($companyId);
                    $data['ready'] = true;
                    $periodId = self::int($_GET['period_id'] ?? '');
                    if ($periodId === 0 && $periods !== []) {
                        $periodId = (int) array_key_first($periods);
                    }
                    $data['periodId'] = isset($periods[$periodId]) ? $periodId : 0;
                    $branchId = self::int($_GET['facility_id'] ?? '');
                    if ($branchId === 0 && count($facilities) === 1) {
                        $branchId = (int) array_key_first($facilities);
                    }
                    $data['facilityId'] = isset($facilities[$branchId]) ? $branchId : 0;
                    if ($data['periodId'] > 0) {
                        try {
                            $data['compare'] = $service->compare($companyId, $data['periodId'], $scope['allowed'], $data['facilityId']);
                            if ($data['facilityId'] > 0) {
                                $data['centers'] = $service->centers($companyId, $data['facilityId']);
                                $data['document'] = $service->document($companyId, $data['facilityId'], $data['periodId'], $scope['allowed']);
                                $data['rows'] = $service->report($companyId, $data['facilityId'], $data['periodId'], $scope['allowed']);
                            }
                        } catch (RuntimeException $e) {
                            if (!in_array($e->getMessage(), Service::ERRORS, true)) {
                                throw $e;
                            }
                            $data['error'] = $e->getMessage();
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('HIS cost center budget unavailable: ' . $e->getMessage());
                $data['ready'] = false;
                $data['error'] = 'unavailable';
            }
        }
        $this->view('his/cost-center-budget', $data, self::$testHis !== null ? null : 'main');
    }

    public function save(): void
    {
        $scope = $this->scope(true);
        if ($scope === null || !$scope['can_manage']) {
            $this->notFound();
            return;
        }
        $branchId = self::int($_POST['facility_id'] ?? '');
        $periodId = self::int($_POST['period_id'] ?? '');
        $back = ['facility_id' => $branchId, 'period_id' => $periodId];
        if (!is_string($_POST['_csrf'] ?? null) || !$this->validateCsrf()) {
            $this->back($scope, $back + ['error' => 'csrf_invalid']);
            return;
        }
        try {
            $service = $this->service();
            if (!$service->ready()) {
                throw new RuntimeException('unavailable');
            }
            $centers = $_POST['budget_center_id'] ?? [];
            $accounts = $_POST['budget_account_id'] ?? [];
            $amounts = $_POST['budget_amount'] ?? [];
            if (!is_array($centers) || !is_array($accounts) || !is_array($amounts)) {
                throw new RuntimeException('invalid_amount');
            }
            $lines = [];
            foreach ($centers as $i => $centerId) {
                $accountId = $accounts[$i] ?? '';
                $amount = $amounts[$i] ?? '';
                if (!is_string($centerId) && !is_int($centerId)) {
                    continue;
                }
                if ((string) $centerId === '' && (string) $accountId === '' && trim((string) $amount) === '') {
                    continue;
                }
                $lines[] = [
                    'cost_center_id' => self::int((string) $centerId),
                    'account_id' => self::int((string) $accountId),
                    'amount' => is_string($amount) ? $amount : '',
                ];
            }
            $service->save($scope['company_id'], $scope['user_id'], $branchId, $periodId, $lines, $scope['allowed']);
            $this->audit($scope, 'his_cost_center_budget_saved', 'facility', $branchId, ['period_id' => $periodId, 'lines' => count($lines)]);
        } catch (Throwable $e) {
            $code = $e->getMessage();
            if (!in_array($code, Service::ERRORS, true)) {
                error_log('HIS cost center budget save failed: ' . $code);
                $code = 'unavailable';
            }
            $this->back($scope, $back + ['error' => $code]);
            return;
        }
        $this->back($scope, $back + ['saved' => '1']);
    }

    public function submit(): void
    {
        $this->decide('submit', true);
    }

    public function approve(): void
    {
        $this->decide('approve', false);
    }

    public function reject(): void
    {
        $this->decide('reject', false);
    }

    public function reopen(): void
    {
        $this->decide('reopen', false);
    }

    private function decide(string $action, bool $manage): void
    {
        $scope = $this->scope($manage);
        $canApprove = $scope !== null && ($scope['platform'] || (function_exists('rateb_can') && rateb_can('accounting.post')));
        if ($scope === null || ($manage && !$scope['can_manage']) || (!$manage && !$canApprove)) {
            $this->notFound();
            return;
        }
        $branchId = self::int($_POST['facility_id'] ?? '');
        $periodId = self::int($_POST['period_id'] ?? '');
        $back = ['facility_id' => $branchId, 'period_id' => $periodId];
        if (!is_string($_POST['_csrf'] ?? null) || !$this->validateCsrf()) {
            $this->back($scope, $back + ['error' => 'csrf_invalid']);
            return;
        }
        try {
            $service = $this->service();
            if (!$service->ready()) {
                throw new RuntimeException('unavailable');
            }
            $service->$action($scope['company_id'], $scope['user_id'], $branchId, $periodId, $scope['allowed']);
            $this->audit($scope, 'his_cost_center_budget_' . $action, 'facility', $branchId, ['period_id' => $periodId]);
        } catch (Throwable $e) {
            $code = $e->getMessage();
            if (!in_array($code, Service::ERRORS, true)) {
                error_log('HIS cost center budget decision failed: ' . $code);
                $code = 'unavailable';
            }
            $this->back($scope, $back + ['error' => $code]);
            return;
        }
        $this->back($scope, $back + ['saved' => '1']);
    }

    private function back(array $scope, array $query): void
    {
        if ($scope['platform']) {
            $query = ['company_id' => $scope['company_id']] + $query;
        }
        $this->redirect((string) strtok(rateb_app_url(self::PATH), '?') . '?' . http_build_query($query));
    }

    private function scope(bool $manage): ?array
    {
        if (HisAccess::disabledByOperator()) {
            return null;
        }
        try {
            $erp = Database::connection();
            $access = new HisCostCenterMappingAccess($erp);
            $requested = $access->requestedCompanyId();
            if ($requested === null && !$manage && $access->isPlatformSuperAdmin() && function_exists('rateb_resolve_ops_company_id')) {
                $requested = (int) rateb_resolve_ops_company_id();
            }
            $gate = $access->authorize($manage, $requested);
            if (empty($gate['ok'])) {
                return null;
            }
            $companyId = (int) $gate['company_id'];
            $scope = ['platform' => (bool) $gate['platform'], 'user_id' => (int) $gate['user_id'], 'company_id' => $companyId, 'can_manage' => (bool) $gate['can_manage'], 'companies' => [], 'allowed' => null];
            if ($scope['platform']) {
                $companies = $access->companies();
                if (function_exists('rateb_force_single_tenant_ops') && rateb_force_single_tenant_ops()) {
                    $primary = (int) rateb_resolve_ops_company_id();
                    $companies = array_values(array_filter($companies, static fn (array $c): bool => (int) $c['id'] === $primary));
                    if ($companyId > 0 && $companyId !== $primary) {
                        return null;
                    }
                }
                $scope['companies'] = $companies;

                return $scope;
            }
            if (function_exists('rateb_bootstrap_branch_context')) {
                rateb_bootstrap_branch_context($companyId);
            }
            $allowed = (new DatabaseHisScopeSource($erp, fn (): PDO => $this->his()))->userFacilityIds($scope['user_id'], $companyId);
            if (!BranchContext::accessAll()) {
                $context = array_map('intval', BranchContext::allowedIds());
                $allowed = $allowed === null ? $context : array_values(array_intersect($allowed, $context));
            }
            $active = $gate['branch_id'] ?? BranchContext::activeFilterBranchId();
            if ($active !== null && $active > 0) {
                $allowed = $allowed === null || in_array($active, $allowed, true) ? [$active] : [];
            }
            $scope['allowed'] = $allowed;

            return $scope;
        } catch (Throwable) {
            return null;
        }
    }

    private function audit(array $scope, string $action, string $resource, ?int $branchId, ?array $payload = null): void
    {
        $audit = self::$testHis !== null ? new SensitiveAuditService(self::$testHis) : SensitiveAuditService::forHis();
        $audit->append($scope['company_id'], $scope['user_id'], $action, 'his_cost_center_budget', $resource, $branchId, 'sensitive', $payload,
            isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
            isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null);
    }

    private function service(): Service
    {
        return new Service(Database::connection(), $this->his());
    }

    private function his(): PDO
    {
        return self::$testHis ?? HisDatabase::connection();
    }

    private static function int(mixed $value): int
    {
        return is_string($value) && ctype_digit($value) && strlen($value) < 11 ? (int) $value : 0;
    }

    protected function notFound(): void
    {
        if (self::$testHis !== null) {
            http_response_code(404);
            echo 'Not found';
            return;
        }
        parent::notFound();
    }

    private static function testSeam(): bool
    {
        return getenv('RATEB_HIS_MAPPING_HTTP_TEST') === '1'
            && in_array(PHP_SAPI, ['cli', 'cli-server'], true)
            && in_array((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), ['', '127.0.0.1', '::1'], true);
    }
}
