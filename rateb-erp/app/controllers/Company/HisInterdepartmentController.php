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
use Rateb\App\Foundation\HisCostCenterMappingAccess;
use Rateb\App\Foundation\HisInterdepartmentService as Service;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use RuntimeException;
use Throwable;

/** Interdepartmental healthcare entries. Platform admins work in one selected company. */
final class HisInterdepartmentController extends Controller
{
    public const PATH = 'accounting/his-interdepartment';

    private static ?PDO $testHis = null;

    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::testSeam()) {
            throw new RuntimeException('interdepartment test seam disabled');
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
            'title' => __('his_ide_title'),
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
                    $this->audit($scope, 'his_interdepartment_viewed', 'list', null);
                    $facilities = $service->facilities($companyId, $allowed);
                    $data += [
                        'facilities' => $facilities,
                        'entries' => $service->entries($companyId, $allowed),
                        'centerNames' => $service->centerNames($companyId),
                        'accounts' => $service->accounts($companyId),
                        'entry' => null,
                        'unitNames' => [],
                        'units' => [],
                    ];
                    $data['ready'] = true;
                    $branchId = self::int($_GET['facility_id'] ?? '');
                    $entryId = self::int($_GET['entry_id'] ?? '');
                    try {
                        if ($entryId > 0) {
                            $data['entry'] = $service->entry($companyId, $entryId, $allowed);
                            $branchId = (int) $data['entry']['branch_id'];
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
                    if ($data['facilityId'] > 0) {
                        $data['unitNames'] = $service->unitNames($companyId, $branchId);
                        $data['units'] = $service->units($companyId, $branchId);
                    }
                    $old = SessionManager::get('his_ide_old');
                    if (is_array($old) && $data['error'] !== null && (int) $old['company_id'] === $companyId) {
                        $data['old'] = $old['input'];
                    }
                }
            } catch (Throwable $e) {
                error_log('HIS interdepartmental entries unavailable: ' . $e->getMessage());
                $data['ready'] = false;
                $data['error'] = 'unavailable';
            }
        }
        SessionManager::forget('his_ide_old');
        $this->view('his/interdepartment', $data, self::$testHis !== null ? null : 'main');
    }

    public function create(): void
    {
        $this->write(function (array $scope, Service $service): array {
            $text = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
            $input = [
                'branch_id' => self::int($_POST['facility_id'] ?? ''),
                'from_org_unit_id' => self::int($_POST['from_org_unit_id'] ?? ''),
                'to_org_unit_id' => self::int($_POST['to_org_unit_id'] ?? ''),
                'account_id' => self::int($_POST['account_id'] ?? ''),
                'amount' => $text('amount'),
                'entry_date' => $text('entry_date'),
                'description' => $text('description'),
            ];
            try {
                $id = $service->create($scope['company_id'], $scope['user_id'], $input, $scope['allowed']);
            } catch (RuntimeException $e) {
                SessionManager::set('his_ide_old', ['company_id' => $scope['company_id'], 'input' => array_map(static fn (mixed $v): mixed => is_string($v) ? mb_substr($v, 0, 200) : $v, $input)]);
                throw $e;
            }
            $entry = $service->entry($scope['company_id'], $id, $scope['allowed']);

            return ['his_interdepartment_created', 'entry:' . $id, (int) $entry['branch_id'],
                ['journal_entry_id' => (int) $entry['journal_entry_id'], 'amount' => $entry['amount'], 'account_id' => (int) $entry['account_id']],
                ['entry_id' => $id, 'facility_id' => (int) $entry['branch_id']]];
        });
    }

    public function submit(): void
    {
        $this->write(static function (array $scope, Service $service): array {
            $id = self::int($_POST['entry_id'] ?? '');
            $entry = $service->submit($scope['company_id'], $id, $scope['allowed']);

            return ['his_interdepartment_submitted', 'entry:' . $id, (int) $entry['branch_id'],
                ['journal_entry_id' => (int) $entry['journal_entry_id']], ['entry_id' => $id]];
        });
    }

    public function cancel(): void
    {
        $this->write(static function (array $scope, Service $service): array {
            $id = self::int($_POST['entry_id'] ?? '');
            $entry = $service->cancel($scope['company_id'], $scope['user_id'], $id, $scope['allowed']);

            return ['his_interdepartment_cancelled', 'entry:' . $id, (int) $entry['branch_id'],
                ['journal_entry_id' => (int) $entry['journal_entry_id']], ['entry_id' => $id]];
        });
    }

    public function reverse(): void
    {
        $this->write(static function (array $scope, Service $service): array {
            $id = self::int($_POST['entry_id'] ?? '');
            $date = is_string($_POST['entry_date'] ?? null) ? $_POST['entry_date'] : '';
            $reversalId = $service->reverse($scope['company_id'], $scope['user_id'], $id, $date, $scope['allowed']);
            $entry = $service->entry($scope['company_id'], $reversalId, $scope['allowed']);

            return ['his_interdepartment_reversed', 'entry:' . $reversalId, (int) $entry['branch_id'],
                ['reverses_id' => $id, 'journal_entry_id' => (int) $entry['journal_entry_id']], ['entry_id' => $reversalId]];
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
            'entry_id' => self::int($_POST['entry_id'] ?? ''),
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
                error_log('HIS interdepartmental write failed: ' . $code);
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
        $audit->append($scope['company_id'], $scope['user_id'], $action, 'his_interdepartment', $resource, $branchId, 'sensitive', $payload,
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
