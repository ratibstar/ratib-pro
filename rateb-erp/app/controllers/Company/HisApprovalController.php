<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\HisApprovalService;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisFoundationHttpTestSeam;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\Foundation\HisPlatformCompanyScope;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Throwable;

/**
 * HIS approval inbox for one company.
 * Platform Super Admin selects a company. Tenant users stay in their own company.
 */
final class HisApprovalController extends Controller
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
            $this->view('his/approvals', [
                'title' => __('his_nav_approvals'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $this->scope()->companies(),
                'selectedCompanyId' => 0,
                'csrf' => Csrf::token(),
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
        if (empty($gate['platform']) && !$this->canManage($ctx)) {
            $this->notFound();
            return;
        }
        if (!$this->audit($ctx, 'his_approval_listed', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $filters = [
            'status' => trim((string) ($_GET['status'] ?? '')),
            'branch_id' => (int) ($_GET['branch_id'] ?? 0),
            'org_unit_id' => (int) ($_GET['org_unit_id'] ?? 0),
        ];
        if ($filters['branch_id'] > 0 && !$this->scope()->branchBelongs($ctx['company_id'], $filters['branch_id'])) {
            $this->notFound();
            return;
        }
        $list = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        $detail = null;
        $facilities = [];
        $units = [];
        $unitNames = [];
        $blocked = null;
        try {
            $allowed = $this->allowedBranches($ctx);
            $service = $this->service();
            $list = $service->list($ctx['company_id'], $filters, $allowed, max(1, (int) ($_GET['page'] ?? 1)));
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $units = $this->departmentsForFacilities($org, $ctx, $facilities);
            $unitNames = $org->unitNameIndex($ctx['company_id']);
            $detailId = (int) ($_GET['id'] ?? 0);
            if ($detailId > 0) {
                $detail = $service->find($ctx['company_id'], $detailId, $allowed);
            }
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/approvals', [
            'title' => __('his_nav_approvals'),
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $this->scope()->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'filters' => $filters,
            'list' => $list,
            'detail' => $detail,
            'facilities' => $facilities,
            'units' => $units,
            'unitNames' => $unitNames,
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
            'userId' => $ctx['user_id'],
        ], $this->pageLayout());
    }

    public function act(): void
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
        $action = trim((string) $this->input('action', ''));
        try {
            $allowed = $this->allowedBranches($ctx);
            $service = $this->service();
            if ($action === 'submit') {
                $branchId = (int) $this->input('branch_id', 0);
                $unitId = (int) $this->input('org_unit_id', 0);
                if (!$this->facilityAllowed($ctx, $branchId)) {
                    $this->back('denied');
                    return;
                }
                $created = $service->submit(
                    $ctx['company_id'],
                    $ctx['user_id'],
                    $branchId,
                    $unitId,
                    (string) $this->input('title', ''),
                    (string) $this->input('notes', '')
                );
                if (!$this->audit($ctx, 'his_approval_submitted', (string) $created['id'], $branchId, [
                    'request_no' => $created['request_no'],
                    'org_unit_id' => $unitId,
                ])) {
                    $this->unavailable();
                    return;
                }
                $this->notify($ctx, $branchId, $unitId, 'his_approval_submitted', (int) $created['id']);
            } else {
                $id = (int) $this->input('id', 0);
                $row = $service->act(
                    $ctx['company_id'],
                    $ctx['user_id'],
                    $id,
                    $action,
                    (string) $this->input('reason', ''),
                    $allowed
                );
                $auditAction = match ($action) {
                    'approve' => 'his_approval_approved',
                    'reject' => 'his_approval_rejected',
                    'return' => 'his_approval_returned',
                    'resubmit' => 'his_approval_resubmitted',
                    default => '',
                };
                if ($auditAction === '' || !$this->audit($ctx, $auditAction, (string) $id, $row['branch_id'] ?? $ctx['branch_id'], [
                    'status' => $row['workflow_status'],
                ])) {
                    $this->unavailable();
                    return;
                }
                $this->notify($ctx, (int) ($row['branch_id'] ?? 0), (int) ($row['org_unit_id'] ?? 0), $auditAction, $id);
            }
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $this->back(in_array($code, ['sensitive_text', 'title_required', 'department_required', 'department_denied', 'approval_denied'], true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisApprovalService
    {
        return new HisApprovalService($this->erp(), $this->his());
    }

    private function scope(): HisPlatformCompanyScope
    {
        return $this->scope ??= new HisPlatformCompanyScope($this->erp(), 'approvals');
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
                'his_approval',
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

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function notify(array $ctx, int $branchId, int $unitId, string $trigger, int $requestId): void
    {
        if ($branchId < 1 || $unitId < 1) {
            return;
        }
        HisNotificationService::publishBestEffort(
            $ctx['company_id'],
            $branchId,
            $ctx['user_id'],
            $trigger,
            'his_org_unit',
            $unitId,
            function_exists('__') ? (string) __('his_approvals_notify_title') : 'HIS approval updated',
            function_exists('__') ? (string) __('his_approvals_notify_body') : 'An administrative approval request changed for a facility you can access.'
        );
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx
     * @param list<array<string, mixed>> $facilities
     * @return list<array<string, mixed>>
     */
    private function departmentsForFacilities(OrganizationStructureService $org, array $ctx, array $facilities): array
    {
        $units = [];
        foreach ($facilities as $facility) {
            $branchId = (int) ($facility['id'] ?? 0);
            if ($branchId < 1 || !$this->facilityAllowed($ctx, $branchId)) {
                continue;
            }
            foreach ($org->unitsForFacility($ctx['company_id'], $branchId) as $unit) {
                if (($unit['unit_type'] ?? '') !== 'department') {
                    continue;
                }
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
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/approvals') : '/admin/his/approvals';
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
        $allowed = ['csrf_invalid', 'denied', 'unavailable', 'sensitive_text', 'title_required', 'department_required', 'department_denied', 'approval_denied'];

        return in_array($code, $allowed, true) ? $code : null;
    }
}
