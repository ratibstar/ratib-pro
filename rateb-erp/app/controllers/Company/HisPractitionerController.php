<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use PDO;
use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisOrganizationAccess;
use Rateb\App\Foundation\HisPractitionerService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * Practitioner profiles for every company.
 * Platform Super Admin selects a company. Tenant users stay in their own company.
 * Employee and user identity stay in the ERP. This page does not open clinical charts.
 */
final class HisPractitionerController extends Controller
{
    private static ?PDO $testHis = null;

    private static bool $httpTest = false;

    private int $redirectCompanyId = 0;

    private bool $redirectPlatform = false;

    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::httpTestSeamAllowed()) {
            throw new \RuntimeException('practitioner test seam disabled');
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
            $this->view('his/practitioners', [
                'title' => __('his_nav_practitioners'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $access->companies(),
                'selectedCompanyId' => 0,
                'practitioners' => [],
                'employees' => [],
                'facilities' => [],
                'units' => [],
                'filters' => $this->emptyFilters(),
                'blocked' => null,
                'csrf' => Csrf::token(),
                'saved' => false,
                'error' => $error,
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
        $practitioners = [];
        $employees = [];
        $facilities = [];
        $units = [];
        $filters = $this->filtersFromRequest();
        $blocked = null;
        try {
            $allowed = !empty($gate['platform']) ? null : $this->allowedBranches($ctx);
            $org = new OrganizationStructureService($this->erp(), $this->his());
            foreach ($org->facilities($ctx['company_id']) as $facility) {
                if ((string) ($facility['status'] ?? '') !== 'active') {
                    continue;
                }
                $id = (int) ($facility['id'] ?? 0);
                if ($allowed !== null && !in_array($id, $allowed, true)) {
                    continue;
                }
                $facilities[] = $facility;
                foreach ($org->unitsForFacility($ctx['company_id'], $id) as $unit) {
                    $units[] = $unit;
                }
            }
            $service = $this->service();
            $practitioners = $service->list($ctx['company_id'], $allowed, $filters);
            $employees = $service->eligibleEmployees($ctx['company_id']);
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/practitioners', [
            'title' => __('his_nav_practitioners'),
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $access->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'practitioners' => $practitioners,
            'employees' => $employees,
            'facilities' => $facilities,
            'units' => $units,
            'filters' => $filters,
            'blocked' => $blocked,
            'csrf' => Csrf::token(),
            'saved' => $saved,
            'error' => $error,
        ], $this->pageLayout());
    }

    public function save(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPractitionerService $service): array {
            $id = (int) $this->input('id', 0);
            $payload = [
                'employee_id' => (int) $this->input('employee_id', 0),
                'license_no' => (string) $this->input('license_no', ''),
                'specialty' => (string) $this->input('specialty', ''),
                'specialty_ar' => (string) $this->input('specialty_ar', ''),
                'branch_ids' => $this->input('branch_ids', []),
            ];
            if (array_key_exists('org_unit_ids', $_POST)) {
                $payload['org_unit_ids'] = $this->input('org_unit_ids', []);
            }
            if ($id > 0) {
                return ['his_practitioner_updated', $service->update($ctx['company_id'], $ctx['user_id'], $id, $payload, $allowed)];
            }

            return ['his_practitioner_created', $service->create($ctx['company_id'], $ctx['user_id'], $payload, $allowed)];
        });
    }

    public function status(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPractitionerService $service): array {
            $status = trim((string) $this->input('status', ''));
            $row = $service->setStatus(
                $ctx['company_id'],
                $ctx['user_id'],
                (int) $this->input('id', 0),
                $status,
                $allowed
            );
            $action = $status === 'inactive' ? 'his_practitioner_deactivated' : 'his_practitioner_activated';

            return [$action, $row];
        });
    }

    public function assignFacility(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPractitionerService $service): array {
            return ['his_practitioner_facility_assigned', $service->assignFacility(
                $ctx['company_id'],
                (int) $this->input('id', 0),
                (int) $this->input('branch_id', 0),
                $allowed
            )];
        });
    }

    public function revokeFacility(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPractitionerService $service): array {
            return ['his_practitioner_facility_revoked', $service->revokeFacility(
                $ctx['company_id'],
                (int) $this->input('id', 0),
                (int) $this->input('branch_id', 0),
                $allowed
            )];
        });
    }

    public function assignUnit(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPractitionerService $service): array {
            return ['his_practitioner_unit_assigned', $service->assignUnit(
                $ctx['company_id'],
                (int) $this->input('id', 0),
                (int) $this->input('org_unit_id', 0),
                $allowed
            )];
        });
    }

    public function revokeUnit(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPractitionerService $service): array {
            return ['his_practitioner_unit_revoked', $service->revokeUnit(
                $ctx['company_id'],
                (int) $this->input('id', 0),
                (int) $this->input('org_unit_id', 0),
                $allowed
            )];
        });
    }

    /** @param callable(array{user_id:int, company_id:int, branch_id:?int, platform:bool}, ?array, HisPractitionerService): array{0:string,1:array<string,mixed>} $work */
    private function write(callable $work): void
    {
        $gate = $this->gate(true);
        if ($gate === null || !empty($gate['needs_company'])) {
            $this->notFound();
            return;
        }
        $this->rememberRedirect($gate);
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $ctx = $this->contextFromGate($gate);
        try {
            $allowed = !empty($gate['platform']) ? null : $this->allowedBranches($ctx);
            [$action, $row] = $work($ctx, $allowed, $this->service());
            $branchId = (int) (($row['branch_ids'][0] ?? 0));
            if (!$this->audit($ctx, $action, (string) $row['id'], $branchId > 0 ? $branchId : null, [
                'license_no' => $row['license_no'],
                'status' => $row['status'],
                'employee_id' => $row['employee_id'],
            ])) {
                $this->unavailable();
                return;
            }
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $allowedCodes = [
                'employee_required', 'employee_denied', 'employee_inactive', 'employee_user_required',
                'duplicate_employee', 'duplicate_license', 'invalid_license', 'invalid_specialty',
                'facility_required', 'facility_denied', 'facility_already_assigned', 'invalid_status',
                'practitioner_denied', 'unit_denied', 'unit_facility_mismatch', 'unit_already_assigned',
            ];
            $this->back(in_array($code, $allowedCodes, true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    /** @return array<string, mixed>|null */
    private function gate(bool $manage): ?array
    {
        if (HisAccess::disabledByOperator()) {
            return null;
        }
        try {
            $decision = $this->access()->authorize($manage, $this->access()->requestedCompanyId(), 'practitioners');
        } catch (Throwable) {
            return null;
        }

        return !empty($decision['ok']) ? $decision : null;
    }

    private function access(): HisOrganizationAccess
    {
        return new HisOrganizationAccess($this->erp());
    }

    /** @param array<string, mixed> $gate */
    private function rememberRedirect(array $gate): void
    {
        $this->redirectPlatform = !empty($gate['platform']);
        $this->redirectCompanyId = (int) ($gate['company_id'] ?? 0);
    }

    /**
     * @param array<string, mixed> $gate
     * @return array{user_id:int, company_id:int, branch_id:?int, platform:bool}
     */
    private function contextFromGate(array $gate): array
    {
        return [
            'user_id' => (int) $gate['user_id'],
            'company_id' => (int) $gate['company_id'],
            'branch_id' => isset($gate['branch_id']) ? ($gate['branch_id'] !== null ? (int) $gate['branch_id'] : null) : null,
            'platform' => !empty($gate['platform']),
        ];
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $ctx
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
                if ($id > 0 && (string) ($facility['status'] ?? '') === 'active' && $this->facilityAllowed($ctx, $id)) {
                    $ids[] = $id;
                }
            }

            return $ids;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $ctx */
    private function facilityAllowed(array $ctx, int $branchId): bool
    {
        if ($branchId < 1) {
            return false;
        }
        if (function_exists('rateb_can_access_branch') && !rateb_can_access_branch($branchId)) {
            return false;
        }
        try {
            $authz = new HisAuthorizationService(
                new \Rateb\App\Foundation\ErpRbacHisPermissionSource($this->erp()),
                new \Rateb\App\Foundation\DatabaseHisScopeSource($this->erp(), fn (): PDO => $this->his())
            );

            return $authz->canAccessFacility($ctx['user_id'], $ctx['company_id'], $branchId);
        } catch (Throwable) {
            return false;
        }
    }

    private function service(): HisPractitionerService
    {
        return new HisPractitionerService($this->erp(), $this->his());
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $ctx */
    private function audit(array $ctx, string $action, string $resourceId, ?int $branchId, array $payload): bool
    {
        try {
            $audit = self::$testHis instanceof PDO && self::httpTestSeamAllowed()
                ? new SensitiveAuditService($this->his())
                : SensitiveAuditService::forHis();
            $audit->append(
                $ctx['company_id'],
                $ctx['user_id'],
                $action,
                'his_practitioner',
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

    private function back(?string $error, bool $saved = false): void
    {
        $query = [];
        if ($this->redirectPlatform && $this->redirectCompanyId > 0) {
            $query['company_id'] = $this->redirectCompanyId;
        }
        if ($saved) {
            $query['saved'] = '1';
        } elseif ($error !== null) {
            $query['error'] = $error;
        }
        $url = rateb_app_url('his/practitioners');
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $this->redirect($url);
    }

    private function unavailable(): void
    {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo __('his_practitioner_unavailable');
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

    /** @return array{q:string, status:string, branch_id:int, org_unit_id:int, specialty:string} */
    private function emptyFilters(): array
    {
        return ['q' => '', 'status' => '', 'branch_id' => 0, 'org_unit_id' => 0, 'specialty' => ''];
    }

    /** @return array{q:string, status:string, branch_id:int, org_unit_id:int, specialty:string} */
    private function filtersFromRequest(): array
    {
        $status = strtolower(trim((string) ($_GET['status'] ?? '')));

        return [
            'q' => trim((string) ($_GET['q'] ?? '')),
            'status' => in_array($status, ['active', 'inactive'], true) ? $status : '',
            'branch_id' => max(0, (int) ($_GET['branch_id'] ?? 0)),
            'org_unit_id' => max(0, (int) ($_GET['org_unit_id'] ?? 0)),
            'specialty' => trim((string) ($_GET['specialty'] ?? '')),
        ];
    }

    private static function noticeCode(mixed $raw): ?string
    {
        $code = is_string($raw) ? $raw : '';

        return preg_match('/^[a-z_]{2,40}$/', $code) === 1 ? $code : null;
    }

    private static function httpTestSeamAllowed(): bool
    {
        if (getenv('RATEB_HIS_PRACTITIONER_HTTP_TEST') !== '1') {
            return false;
        }
        if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return $remote === '' || in_array($remote, ['127.0.0.1', '::1'], true);
    }
}
