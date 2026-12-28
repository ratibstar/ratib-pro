<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use PDO;
use Rateb\App\Core\BranchContext;
use Rateb\App\Core\Controller;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\DatabaseHisScopeSource;
use Rateb\App\Foundation\HisCostCenterMappingAccess;
use Rateb\App\Foundation\HisCostCenterReportExport;
use Rateb\App\Foundation\HisCostAllocationService;
use Rateb\App\Foundation\HisCostCenterReportService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use RuntimeException;
use Throwable;

/**
 * Read-only healthcare cost center report.
 * Platform Super Admin may read one company or all companies. Tenant users stay in their company.
 */
final class HisCostCenterReportController extends Controller
{
    public const PATH = 'accounting/his-cost-center-report';

    private const FILTER_ERRORS = ['facility_denied', 'department_denied', 'cost_center_denied', 'period_denied', 'invalid_range', 'detail_denied'];

    private static ?PDO $testHis = null;

    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::testSeam()) {
            throw new RuntimeException('report test seam disabled');
        }
        self::$testHis = $his;
    }

    public function show(): void
    {
        $scope = $this->scope();
        if ($scope === null) {
            $this->notFound();
            return;
        }
        $filters = $this->filters();
        $report = null;
        $error = null;
        try {
            $service = new HisCostCenterReportService(Database::connection(), $this->his());
            try {
                $report = $service->build($scope['company_ids'], $filters, $scope['allowed']);
            } catch (RuntimeException $e) {
                if (!in_array($e->getMessage(), self::FILTER_ERRORS, true)) {
                    throw $e;
                }
                $error = $e->getMessage();
                $filters = [];
                $report = $service->build($scope['company_ids'], [], $scope['allowed']);
            }
            $this->audit($scope, 'his_cost_center_report_viewed', $filters);
        } catch (Throwable) {
            $report = null;
            $error = 'unavailable';
        }

        $this->view('his/cost-center-report', [
            'title' => __('his_ccr_title'),
            'platform' => $scope['platform'],
            'companies' => $scope['companies'],
            'selectedCompanyId' => $scope['company_id'],
            'multi' => count($scope['company_ids']) > 1,
            'report' => $report,
            'filters' => $filters,
            'error' => $error,
            'canExport' => $this->canExport($scope),
            'allocationReady' => HisCostAllocationService::installed(Database::connection()),
            'basePath' => self::PATH,
            'showNav' => !(self::testSeam() && self::$testHis !== null),
        ], self::testSeam() && self::$testHis !== null ? null : 'main');
    }

    public function export(): void
    {
        $scope = $this->scope();
        if ($scope === null) {
            $this->notFound();
            return;
        }
        if (!$this->canExport($scope)) {
            http_response_code(403);
            echo 'Forbidden';
            return;
        }
        $format = (string) ($_GET['format'] ?? '');
        if (!in_array($format, ['xlsx', 'pdf'], true)) {
            http_response_code(400);
            echo 'Unsupported export format';
            return;
        }
        $filters = $this->filters();
        try {
            $report = (new HisCostCenterReportService(Database::connection(), $this->his()))
                ->build($scope['company_ids'], $filters, $scope['allowed']);
            $this->audit($scope, 'his_cost_center_report_exported', $filters + ['format' => $format]);
        } catch (Throwable $e) {
            $invalid = in_array($e->getMessage(), self::FILTER_ERRORS, true);
            http_response_code($invalid ? 400 : 503);
            echo __($invalid ? 'his_ccr_error_filter' : 'his_ccr_unavailable');
            return;
        }
        $multi = count($scope['company_ids']) > 1;
        $company = $multi ? __('his_ccr_all_companies') : $this->companyName((int) $scope['company_ids'][0]);
        $title = __('his_ccr_title');
        $subtitle = $company . ' | ' . HisCostCenterReportExport::rangeLabel($report['range']);
        $sections = HisCostCenterReportExport::sections($report, $multi);
        $body = $format === 'xlsx'
            ? HisCostCenterReportExport::xlsx($title, $subtitle, $sections)
            : HisCostCenterReportExport::pdf($title, $subtitle, $sections);
        header('Content-Type: ' . ($format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/pdf'));
        header('Content-Disposition: attachment; filename="his-cost-center-report-' . date('Y-m-d') . '.' . $format . '"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: private, no-store');
        echo $body;
    }

    /** @return array{platform:bool, user_id:int, company_id:int, company_ids:list<int>, companies:list<array<string, mixed>>, allowed:?list<int>}|null */
    private function scope(): ?array
    {
        if (HisAccess::disabledByOperator()) {
            return null;
        }
        try {
            $erp = Database::connection();
            $access = new HisCostCenterMappingAccess($erp);
            $requested = $access->requestedCompanyId();
            if ($requested === null && $access->isPlatformSuperAdmin() && function_exists('rateb_resolve_ops_company_id')) {
                $requested = (int) rateb_resolve_ops_company_id();
            }
            $gate = $access->authorize(false, $requested);
            if (empty($gate['ok'])) {
                return null;
            }
            if (!empty($gate['platform'])) {
                $companies = $access->companies();
                if (function_exists('rateb_force_single_tenant_ops') && rateb_force_single_tenant_ops()) {
                    $primary = (int) rateb_resolve_ops_company_id();
                    $companies = array_values(array_filter($companies, static fn (array $c): bool => (int) $c['id'] === $primary));
                }
                $ids = array_map(static fn (array $c): int => (int) $c['id'], $companies);
                $selected = (int) $gate['company_id'];
                if ($selected > 0 && !in_array($selected, $ids, true)) {
                    return null;
                }
                $ids = $selected > 0 ? [$selected] : $ids;
                if ($ids === []) {
                    return null;
                }

                return ['platform' => true, 'user_id' => (int) $gate['user_id'], 'company_id' => $selected, 'company_ids' => $ids, 'companies' => $companies, 'allowed' => null];
            }
            $companyId = (int) $gate['company_id'];

            return [
                'platform' => false,
                'user_id' => (int) $gate['user_id'],
                'company_id' => $companyId,
                'company_ids' => [$companyId],
                'companies' => [],
                'allowed' => $this->allowedBranches($erp, (int) $gate['user_id'], $companyId, $gate['branch_id']),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<int>|null */
    private function allowedBranches(PDO $erp, int $userId, int $companyId, ?int $activeBranch): ?array
    {
        if (function_exists('rateb_bootstrap_branch_context')) {
            rateb_bootstrap_branch_context($companyId);
        }
        $allowed = (new DatabaseHisScopeSource($erp, fn (): PDO => $this->his()))->userFacilityIds($userId, $companyId);
        if (!BranchContext::accessAll()) {
            $context = array_map('intval', BranchContext::allowedIds());
            $allowed = $allowed === null ? $context : array_values(array_intersect($allowed, $context));
        }
        $active = $activeBranch ?? BranchContext::activeFilterBranchId();
        if ($active !== null && $active > 0) {
            $allowed = $allowed === null || in_array($active, $allowed, true) ? [$active] : [];
        }

        return $allowed;
    }

    private function canExport(array $scope): bool
    {
        if ($scope['platform']) {
            return true;
        }

        return function_exists('rateb_can') && rateb_can('reports.export')
            && (!function_exists('rateb_can_export_entity') || rateb_can_export_entity('accounting'));
    }

    /** @return array<string, int|string> */
    private function filters(): array
    {
        $filters = [];
        foreach (['period_id', 'facility_id', 'department_id', 'cost_center_id'] as $key) {
            $value = $_GET[$key] ?? '';
            if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
                $filters[$key] = (int) $value;
            }
        }
        foreach (['from', 'to', 'detail'] as $key) {
            $value = $_GET[$key] ?? '';
            if (is_string($value) && trim($value) !== '') {
                $filters[$key] = substr(trim($value), 0, 40);
            }
        }

        return $filters;
    }

    private function audit(array $scope, string $action, array $filters): void
    {
        $audit = self::$testHis !== null && self::testSeam() ? new SensitiveAuditService(self::$testHis) : SensitiveAuditService::forHis();
        foreach ($scope['company_ids'] as $companyId) {
            $audit->append(
                $companyId,
                $scope['user_id'],
                $action,
                'his_cost_center_report',
                'report',
                isset($filters['facility_id']) ? (int) $filters['facility_id'] : null,
                'sensitive',
                $filters,
                isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
                isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null
            );
        }
    }

    private function companyName(int $companyId): string
    {
        $stmt = Database::connection()->prepare('SELECT name FROM rateb_companies WHERE id = :id');
        $stmt->execute(['id' => $companyId]);

        return (string) $stmt->fetchColumn();
    }

    private function his(): PDO
    {
        return self::$testHis !== null && self::testSeam() ? self::$testHis : HisDatabase::connection();
    }

    protected function notFound(): void
    {
        if (self::$testHis !== null && self::testSeam()) {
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
