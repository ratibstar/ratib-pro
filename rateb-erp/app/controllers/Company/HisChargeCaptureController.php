<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuditedMutation;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisChargeCaptureService;
use Rateb\App\Foundation\HisFoundationHttpTestSeam;
use Rateb\App\Foundation\HisPlatformCompanyScope;
use Rateb\App\Foundation\HisServiceCatalogService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Throwable;

/**
 * Cash charge capture for one company. Platform Super Admin selects the company.
 * The screen shows encounter identity only. It does not open a chart or post an invoice.
 */
final class HisChargeCaptureController extends Controller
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
            $this->view('his/charge-capture', [
                'title' => __('his_nav_charge_capture'),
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
        if (empty($gate['platform']) && !$this->canCapture($ctx)) {
            $this->notFound();
            return;
        }
        if (!$this->audit($ctx, 'his_charge_listed', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $rows = [];
        $encounters = [];
        $services = [];
        $blocked = null;
        try {
            $allowed = $this->allowedBranches($ctx);
            $rows = $this->service()->list($ctx['company_id'], $allowed);
            $encounters = $this->service()->billableEncounters($ctx['company_id'], $allowed);
            $services = (new HisServiceCatalogService($this->erp(), $this->his()))->list($ctx['company_id'], ['status' => 'active']);
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/charge-capture', [
            'title' => __('his_nav_charge_capture'),
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $this->scope()->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'rows' => $rows,
            'encounters' => $encounters,
            'services' => $services,
            'canManage' => !empty($gate['platform']) || $this->canCapture($ctx),
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
        ], $this->pageLayout());
    }

    public function save(): void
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
        if (empty($gate['platform']) && !$this->canCapture($ctx)) {
            $this->notFound();
            return;
        }
        $allowed = $this->allowedBranches($ctx);
        try {
            HisAuditedMutation::run(
                $this->his(),
                function () use ($ctx, $allowed): array {
                    return $this->service()->capture($ctx['company_id'], $ctx['user_id'], [
                        'encounter_id' => (int) $this->input('encounter_id', 0),
                        'service_id' => (int) $this->input('service_id', 0),
                        'quantity' => (int) $this->input('quantity', 0),
                    ], $allowed);
                },
                function (array $row) use ($ctx): void {
                    $this->appendAudit($ctx, 'his_charge_captured', (string) $row['id'], (int) $row['branch_id'], [
                        'encounter_id' => (int) $row['encounter_id'],
                        'service_id' => (int) $row['service_id'],
                        'quantity' => (int) $row['quantity'],
                        'amount_cents' => (int) $row['amount_cents'],
                        'status' => (string) $row['status'],
                    ]);
                }
            );
        } catch (HisAuditFailure) {
            $this->unavailable();
            return;
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $allowedCodes = [
                'invalid_quantity', 'encounter_denied', 'encounter_not_billable',
                'patient_inactive', 'price_missing', 'charge_denied',
            ];
            $this->back(in_array($code, $allowedCodes, true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisChargeCaptureService
    {
        return new HisChargeCaptureService($this->erp(), $this->his());
    }

    private function scope(): HisPlatformCompanyScope
    {
        return $this->scope ??= new HisPlatformCompanyScope($this->erp(), 'charge-capture');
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
    private function canCapture(array $ctx): bool
    {
        try {
            return HisAuthorizationService::forRuntime()->can(
                $ctx['user_id'],
                $ctx['company_id'],
                'his.billing.finalize',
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
        if ((int) $ctx['company_id'] < 1) {
            return [];
        }
        if ($ctx['branch_id'] !== null) {
            return $this->facilityAllowed($ctx, (int) $ctx['branch_id']) ? [(int) $ctx['branch_id']] : [];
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
        if ($branchId < 1 || (int) $ctx['company_id'] < 1) {
            return false;
        }
        if (!empty($ctx['platform'])) {
            return $this->scope()->facilityAllowed($ctx, $branchId, static fn (): bool => false);
        }
        if ($ctx['branch_id'] !== null && (int) $ctx['branch_id'] !== $branchId) {
            return false;
        }
        try {
            return HisAuthorizationService::forRuntime()->canAccessFacility($ctx['user_id'], $ctx['company_id'], $branchId);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function audit(array $ctx, string $action, string $resourceId, ?int $branchId): bool
    {
        try {
            $this->appendAudit($ctx, $action, $resourceId, $branchId, null);
        } catch (HisAuditFailure) {
            return false;
        }

        return true;
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed>|null $payload
     */
    private function appendAudit(array $ctx, string $action, string $resourceId, ?int $branchId, ?array $payload): void
    {
        (new SensitiveAuditService($this->his()))->append(
            $ctx['company_id'],
            $ctx['user_id'],
            $action,
            'his_charge',
            $resourceId,
            $branchId,
            'sensitive',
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
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/charge-capture') : '/admin/his/charge-capture';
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
            'csrf_invalid', 'unavailable', 'invalid_quantity', 'encounter_denied',
            'encounter_not_billable', 'patient_inactive', 'price_missing', 'charge_denied',
        ];

        return in_array($code, $allowed, true) ? $code : null;
    }
}
