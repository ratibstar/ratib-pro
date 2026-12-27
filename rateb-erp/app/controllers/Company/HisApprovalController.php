<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisApprovalService;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * HIS approval inbox on the existing ERP approval platform.
 * The platform Super Admin shell does not list tenant approval requests.
 */
final class HisApprovalController extends Controller
{
    public function show(): void
    {
        if (!HisAccess::canOpenModule('approvals')) {
            $this->notFound();
            return;
        }
        if (HisAccess::platformAdminShell()) {
            $this->view('his/approvals', [
                'title' => __('his_nav_approvals'),
                'platform' => true,
                'csrf' => Csrf::token(),
            ], 'main');
            return;
        }
        $ctx = HisAccess::context();
        if ($ctx === null || !$this->canManage($ctx)) {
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
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $branchForUnits = (int) ($filters['branch_id'] ?? 0);
            if ($branchForUnits < 1 && $ctx['branch_id'] !== null) {
                $branchForUnits = $ctx['branch_id'];
            }
            if ($branchForUnits < 1 && count($facilities) === 1) {
                $branchForUnits = (int) $facilities[0]['id'];
            }
            if ($branchForUnits > 0 && $this->facilityAllowed($ctx, $branchForUnits)) {
                $units = array_values(array_filter(
                    $org->unitsForFacility($ctx['company_id'], $branchForUnits),
                    static fn (array $unit): bool => ($unit['unit_type'] ?? '') === 'department'
                ));
            }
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
            'platform' => false,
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
        ], 'main');
    }

    public function act(): void
    {
        if (!HisAccess::canOpenModule('approvals') || HisAccess::platformAdminShell()) {
            $this->notFound();
            return;
        }
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $ctx = HisAccess::context();
        if ($ctx === null || !$this->canManage($ctx)) {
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
        return new HisApprovalService(Database::connection(), HisDatabase::connection());
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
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
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @return list<int>
     */
    private function allowedBranches(array $ctx): array
    {
        if ($ctx['branch_id'] !== null) {
            return $this->facilityAllowed($ctx, $ctx['branch_id']) ? [$ctx['branch_id']] : [];
        }
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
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

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function facilityAllowed(array $ctx, int $branchId): bool
    {
        if ($branchId < 1) {
            return false;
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
            SensitiveAuditService::forHis()->append(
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
            'HIS approval updated',
            'An administrative approval request changed for a facility you can access.'
        );
    }

    private function back(?string $error, bool $saved = false): void
    {
        $query = [];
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
