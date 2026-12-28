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
use Rateb\App\Foundation\HisCostAllocationService as Service;
use Rateb\App\Foundation\HisCostCenterMappingAccess;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use RuntimeException;
use Throwable;

/** Healthcare cost allocation. Platform admins work in one selected company. */
final class HisCostAllocationController extends Controller
{
    public const PATH = 'accounting/his-cost-allocation';

    private static ?PDO $testHis = null;

    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::testSeam()) {
            throw new RuntimeException('allocation test seam disabled');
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
            'title' => __('his_cca_title'),
            'platform' => $scope['platform'],
            'companies' => $scope['companies'],
            'selectedCompanyId' => $scope['company_id'],
            'canManage' => $scope['can_manage'],
            'csrf' => Csrf::token(),
            'basePath' => self::PATH,
            'showNav' => self::$testHis === null,
            'error' => in_array($_GET['error'] ?? null, Service::ERRORS, true) ? $_GET['error'] : null,
            'saved' => ($_GET['saved'] ?? '') === '1',
            'ready' => false,
        ];
        $companyId = $scope['company_id'];
        if ($companyId > 0) {
            try {
                $service = $this->service();
                $allowed = $scope['allowed'];
                if ($service->ready()) {
                    $this->audit($scope, 'his_cost_allocation_viewed', 'list', null);
                    $facilities = $service->facilities($companyId, $allowed);
                    $data += [
                        'facilities' => $facilities,
                        'periods' => $service->periods($companyId),
                        'rules' => $service->rules($companyId, $allowed),
                        'runs' => $service->runs($companyId, $allowed),
                        'centerNames' => $service->centerNames($companyId),
                        'rule' => null,
                        'preview' => null,
                        'run' => null,
                        'unitNames' => [],
                    ];
                    $data['ready'] = true;
                    $branchId = self::int($_GET['facility_id'] ?? '');
                    $ruleId = self::int($_GET['rule_id'] ?? '');
                    $runId = self::int($_GET['run_id'] ?? '');
                    try {
                        if ($runId > 0) {
                            $data['run'] = $service->run($companyId, $runId, $allowed);
                            $branchId = (int) $data['run']['branch_id'];
                        } elseif ($ruleId > 0) {
                            $data['rule'] = $service->rule($companyId, $ruleId, $allowed);
                            $branchId = (int) $data['rule']['branch_id'];
                            $periodId = self::int($_GET['period_id'] ?? '');
                            if ($periodId > 0) {
                                $data['preview'] = $service->preview($companyId, $ruleId, $periodId, $allowed);
                            }
                        }
                    } catch (RuntimeException $e) {
                        if (!in_array($e->getMessage(), Service::ERRORS, true)) {
                            throw $e;
                        }
                        $data['error'] = $e->getMessage();
                    }
                    if ($branchId === 0 && count($facilities) === 1) {
                        $branchId = (int) array_key_first($facilities);
                    }
                    $data['facilityId'] = isset($facilities[$branchId]) ? $branchId : 0;
                    if ($branchId > 0 && ($allowed === null || in_array($branchId, $allowed, true))) {
                        $data['unitNames'] = $service->unitNames($companyId, $branchId);
                    }
                    if ($data['facilityId'] > 0 && $scope['can_manage']) {
                        $data['centers'] = $service->centers($companyId, $branchId);
                        $data['units'] = $service->units($companyId, $branchId);
                        $data['accounts'] = $service->expenseAccounts($companyId);
                        $old = SessionManager::get('his_cca_old');
                        if (is_array($old) && $data['error'] !== null && (int) $old['company_id'] === $companyId && (int) $old['rule_id'] === (int) ($data['rule']['id'] ?? 0)) {
                            $data['old'] = $old['input'];
                        }
                    }
                }
            } catch (Throwable $e) {
                error_log('HIS cost allocation unavailable: ' . $e->getMessage());
                $data['ready'] = false;
                $data['error'] = 'unavailable';
            }
        }
        SessionManager::forget('his_cca_old');
        $this->view('his/cost-allocation', $data, self::$testHis !== null ? null : 'main');
    }

    public function saveRule(): void
    {
        $this->write(function (array $scope, Service $service): array {
            $ruleId = self::int($_POST['rule_id'] ?? '');
            $selected = is_array($_POST['targets'] ?? null) ? $_POST['targets'] : [];
            $values = is_array($_POST['values'] ?? null) ? $_POST['values'] : [];
            $targets = [];
            foreach ($selected as $unitId) {
                $id = self::int($unitId);
                if ($id > 0) {
                    $targets[$id] = $values[$id] ?? '';
                }
            }
            $text = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
            $input = [
                'branch_id' => self::int($_POST['facility_id'] ?? ''),
                'name' => $text('name'),
                'method' => $text('method'),
                'basis' => $text('basis'),
                'basis_label' => $text('basis_label'),
                'source_cost_center_id' => self::int($_POST['source_cost_center_id'] ?? ''),
                'source_account_id' => self::int($_POST['source_account_id'] ?? ''),
                'targets' => $targets,
            ];
            try {
                $id = $service->saveRule($scope['company_id'], $scope['user_id'], $ruleId, $input, $scope['allowed']);
            } catch (RuntimeException $e) {
                $input['targets'] = array_map(static fn (mixed $v): string => is_string($v) ? substr($v, 0, 20) : '', array_slice($targets, 0, 200, true));
                SessionManager::set('his_cca_old', ['company_id' => $scope['company_id'], 'rule_id' => $ruleId, 'input' => array_map(static fn (mixed $v): mixed => is_string($v) ? mb_substr($v, 0, 160) : $v, $input)]);
                throw $e;
            }
            $rule = $service->rule($scope['company_id'], $id, $scope['allowed']);

            return [$ruleId > 0 ? 'his_cost_allocation_rule_updated' : 'his_cost_allocation_rule_created', 'rule:' . $id, (int) $rule['branch_id'],
                ['method' => $rule['method'], 'basis' => $rule['basis'], 'source_cost_center_id' => (int) $rule['source_cost_center_id'], 'targets' => $rule['targets']],
                ['rule_id' => $id]];
        });
    }

    public function ruleStatus(): void
    {
        $this->write(static function (array $scope, Service $service): array {
            $id = self::int($_POST['rule_id'] ?? '');
            $status = is_string($_POST['status'] ?? null) ? $_POST['status'] : '';
            $rule = $service->setRuleStatus($scope['company_id'], $scope['user_id'], $id, $status, $scope['allowed']);

            return ['his_cost_allocation_rule_' . $status, 'rule:' . $id, (int) $rule['branch_id'], ['status' => $status], ['rule_id' => $id]];
        });
    }

    public function execute(): void
    {
        $this->write(static function (array $scope, Service $service): array {
            $fingerprint = is_string($_POST['fingerprint'] ?? null) ? $_POST['fingerprint'] : '';
            $id = $service->execute($scope['company_id'], $scope['user_id'], self::int($_POST['rule_id'] ?? ''), self::int($_POST['period_id'] ?? ''), $fingerprint, $scope['allowed']);
            $run = $service->run($scope['company_id'], $id, $scope['allowed']);

            return ['his_cost_allocation_executed', 'run:' . $id, (int) $run['branch_id'],
                ['rule_id' => (int) $run['rule_id'], 'fiscal_period_id' => (int) $run['fiscal_period_id'], 'journal_entry_id' => (int) $run['journal_entry_id'], 'fingerprint' => $run['fingerprint']],
                ['run_id' => $id]];
        });
    }

    public function cancel(): void
    {
        $this->write(static function (array $scope, Service $service): array {
            $id = self::int($_POST['run_id'] ?? '');
            $run = $service->cancel($scope['company_id'], $scope['user_id'], $id, $scope['allowed']);

            return ['his_cost_allocation_cancelled', 'run:' . $id, (int) $run['branch_id'],
                ['journal_entry_id' => (int) $run['journal_entry_id'], 'entry_no' => $run['journal']['entry_no'] ?? null], ['run_id' => $id]];
        });
    }

    private function write(callable $work): void
    {
        $scope = $this->scope(true);
        if ($scope === null || $scope['company_id'] < 1) {
            $this->notFound();
            return;
        }
        $back = array_filter([
            'facility_id' => self::int($_POST['facility_id'] ?? ''),
            'rule_id' => self::int($_POST['rule_id'] ?? ''),
            'run_id' => self::int($_POST['run_id'] ?? ''),
        ]);
        if (!is_string($_POST['_csrf'] ?? null) || !$this->validateCsrf()) {
            $this->back($scope, $back + ['error' => 'csrf_invalid']);
            return;
        }
        try {
            $service = $this->service();
            if (!$service->ready()) {
                throw new RuntimeException('unavailable');
            }
            [$action, $resource, $branchId, $payload, $next] = $work($scope, $service);
            $this->audit($scope, $action, $resource, $branchId, $payload);
        } catch (Throwable $e) {
            $code = $e->getMessage();
            if (!in_array($code, Service::ERRORS, true)) {
                error_log('HIS cost allocation write failed: ' . $code);
                $code = 'unavailable';
            }
            $this->back($scope, $back + ['error' => $code]);
            return;
        }
        $this->back($scope, $next + ['saved' => '1']);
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
        $audit->append($scope['company_id'], $scope['user_id'], $action, 'his_cost_allocation', $resource, $branchId, 'sensitive', $payload,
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
