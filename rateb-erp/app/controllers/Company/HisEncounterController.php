<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuditedMutation;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisEncounterService;
use Rateb\App\Foundation\HisFoundationHttpTestSeam;
use Rateb\App\Foundation\HisPatientService;
use Rateb\App\Foundation\HisPlatformCompanyScope;
use Rateb\App\Foundation\SensitiveAuditService;
use Throwable;

/**
 * Encounter creation and lifecycle. Platform Super Admin selects one company.
 * This screen does not open a clinical chart, write orders, or capture charges.
 */
final class HisEncounterController extends Controller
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
            $this->view('his/encounters', [
                'title' => __('his_nav_encounters'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $this->scope()->companies(),
                'selectedCompanyId' => 0,
                'canManage' => false,
                'csrf' => Csrf::token(),
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
        if (empty($gate['platform']) && !$this->canManage($ctx)) {
            $this->notFound();
            return;
        }
        if (!$this->audit($ctx, 'his_encounter_listed', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $allowed = !empty($gate['platform']) ? null : $this->allowedBranches($ctx);
        $filters = [
            'status' => trim((string) ($_GET['status'] ?? '')),
            'patient_id' => (int) ($_GET['patient_id'] ?? 0),
        ];
        $rows = [];
        $patients = [];
        $facilities = [];
        $detail = null;
        $blocked = null;
        try {
            $service = $this->service();
            $rows = $service->list($ctx['company_id'], $allowed, $filters);
            $facilities = $service->facilities($ctx['company_id'], $allowed);
            $patients = (new HisPatientService($this->erp(), $this->his()))->search($ctx['company_id'], ['status' => 'active']);
            $detailId = (int) ($_GET['id'] ?? 0);
            if ($detailId > 0) {
                $detail = $service->find($ctx['company_id'], $detailId, $allowed);
                if ($detail === null) {
                    $this->notFound();
                    return;
                }
                if (!$this->audit($ctx, 'his_encounter_viewed', (string) $detailId, (int) $detail['branch_id'])) {
                    $this->unavailable();
                    return;
                }
            }
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/encounters', [
            'title' => __('his_nav_encounters'),
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $this->scope()->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'filters' => $filters,
            'rows' => $rows,
            'patients' => $patients,
            'facilities' => $facilities,
            'detail' => $detail,
            'canManage' => !empty($gate['platform']) || $this->canManage($ctx),
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
        ], $this->pageLayout());
    }

    public function save(): void
    {
        $this->write(function (array $ctx, HisEncounterService $service, ?array $allowed): array {
            return ['his_encounter_created', $service->create($ctx['company_id'], $ctx['user_id'], [
                'patient_id' => (int) $this->input('patient_id', 0),
                'branch_id' => (int) $this->input('branch_id', 0),
                'org_unit_id' => (int) $this->input('org_unit_id', 0),
                'encounter_type' => (string) $this->input('encounter_type', ''),
            ], $allowed)];
        });
    }

    public function status(): void
    {
        $this->write(function (array $ctx, HisEncounterService $service, ?array $allowed): array {
            $row = $service->transition(
                $ctx['company_id'],
                $ctx['user_id'],
                (int) $this->input('id', 0),
                trim((string) $this->input('status', '')),
                $allowed
            );

            return ['his_encounter_status', $row];
        });
    }

    /** @param callable(array{user_id:int, company_id:int, branch_id:?int, platform?:bool}, HisEncounterService, ?list<int>): array{0:string,1:array<string,mixed>} $work */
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
        $allowed = !empty($gate['platform']) ? null : $this->allowedBranches($ctx);
        try {
            HisAuditedMutation::run(
                $this->his(),
                function () use ($work, $ctx, $allowed): array {
                    return $work($ctx, $this->service(), $allowed);
                },
                function (array $result) use ($ctx): void {
                    [$action, $row] = $result;
                    $this->appendAudit($ctx, $action, (string) $row['id'], (int) $row['branch_id'], [
                        'patient_id' => (int) $row['patient_id'],
                        'status' => $row['status'],
                        'encounter_type' => $row['encounter_type'],
                    ]);
                }
            );
        } catch (HisAuditFailure) {
            $this->unavailable();
            return;
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $allowedCodes = [
                'invalid_type', 'invalid_status', 'invalid_transition', 'facility_denied',
                'patient_denied', 'patient_inactive', 'unit_denied', 'encounter_denied',
            ];
            $this->back(in_array($code, $allowedCodes, true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisEncounterService
    {
        return new HisEncounterService($this->erp(), $this->his());
    }

    private function scope(): HisPlatformCompanyScope
    {
        return $this->scope ??= new HisPlatformCompanyScope($this->erp(), 'encounters');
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

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function canManage(array $ctx): bool
    {
        try {
            return HisAuthorizationService::forRuntime()->can(
                $ctx['user_id'],
                $ctx['company_id'],
                'his.encounter.manage',
                $ctx['branch_id']
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @return list<int>|null
     */
    private function allowedBranches(array $ctx): ?array
    {
        if ($ctx['branch_id'] !== null && (int) $ctx['branch_id'] > 0) {
            return [(int) $ctx['branch_id']];
        }
        try {
            $authz = HisAuthorizationService::forRuntime();
            $stmt = $this->erp()->prepare(
                "SELECT id FROM rateb_branches WHERE company_id = :cid AND status = 'active'"
            );
            $stmt->execute(['cid' => $ctx['company_id']]);
            $allowed = [];
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) ?: [] as $branchId) {
                $id = (int) $branchId;
                if ($authz->canAccessFacility($ctx['user_id'], $ctx['company_id'], $id)) {
                    $allowed[] = $id;
                }
            }

            return $allowed;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed>|null $payload
     */
    private function audit(array $ctx, string $action, string $resourceId, ?int $branchId, ?array $payload = null): bool
    {
        try {
            $this->appendAudit($ctx, $action, $resourceId, $branchId, $payload);
        } catch (HisAuditFailure) {
            return false;
        }

        return true;
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed>|null $payload
     */
    private function appendAudit(array $ctx, string $action, string $resourceId, ?int $branchId, ?array $payload = null): void
    {
        (new SensitiveAuditService($this->his()))->append(
            $ctx['company_id'],
            $ctx['user_id'],
            $action,
            'his_encounter',
            $resourceId,
            $branchId,
            'clinical',
            $payload,
            isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
            isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null
        );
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
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/encounters') : '/admin/his/encounters';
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
            'csrf_invalid', 'unavailable', 'invalid_type', 'invalid_status', 'invalid_transition',
            'facility_denied', 'patient_denied', 'patient_inactive', 'unit_denied', 'encounter_denied',
        ];

        return in_array($code, $allowed, true) ? $code : null;
    }
}
