<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuditTrailService;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * Read-only HIS audit trail. The existing hash chain stays the source of truth.
 * The platform Super Admin shell does not list tenant audit rows.
 */
final class HisAuditController extends Controller
{
    public function show(): void
    {
        if (!HisAccess::canOpenModule('audit')) {
            $this->notFound();
            return;
        }
        if (HisAccess::platformAdminShell()) {
            $this->view('his/audit', [
                'title' => __('his_nav_audit'),
                'platform' => true,
                'csrf' => Csrf::token(),
            ], 'main');
            return;
        }

        $ctx = HisAccess::context();
        if ($ctx === null || !$this->canView($ctx)) {
            $this->notFound();
            return;
        }
        if (!$this->auditView($ctx, 'his_audit_listed', 'his_audit', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $filters = $this->filters();
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $list = ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'page_size' => HisAuditTrailService::PAGE_SIZE];
        $chain = ['ok' => false, 'entries' => 0, 'reason' => 'unavailable'];
        $actions = [];
        $facilities = [];
        $units = [];
        $unitNames = [];
        $detail = null;
        $blocked = null;
        try {
            $allowed = $this->allowedBranches($ctx);
            $service = $this->service();
            $list = $service->list($ctx['company_id'], $filters, $allowed, $page);
            $chain = $service->verify($ctx['company_id']);
            $actions = $service->actions($ctx['company_id'], $allowed);
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $branchForUnits = (int) ($filters['branch_id'] ?? 0);
            if ($branchForUnits < 1 && $ctx['branch_id'] !== null) {
                $branchForUnits = $ctx['branch_id'];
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
                $detail = $service->detail($ctx['company_id'], $detailId, $allowed);
                if ($detail !== null && !$this->auditView($ctx, 'his_audit_event_viewed', 'his_sensitive_audit_log', (string) $detailId, $detail['branch_id'])) {
                    $this->unavailable();
                    return;
                }
            }
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/audit', [
            'title' => __('his_nav_audit'),
            'platform' => false,
            'filters' => $filters,
            'list' => $list,
            'chain' => $chain,
            'actions' => $actions,
            'facilities' => $facilities,
            'units' => $units,
            'unitNames' => $unitNames,
            'detail' => $detail,
            'blocked' => $blocked,
            'verified' => isset($_GET['verified']) && (string) $_GET['verified'] === '1',
            'error' => isset($_GET['error']) && (string) $_GET['error'] === 'csrf_invalid' ? 'csrf_invalid' : null,
            'csrf' => Csrf::token(),
        ], 'main');
    }

    public function verify(): void
    {
        if (!HisAccess::canOpenModule('audit') || HisAccess::platformAdminShell()) {
            $this->notFound();
            return;
        }
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
            return;
        }
        $ctx = HisAccess::context();
        if ($ctx === null || !$this->canView($ctx)) {
            $this->notFound();
            return;
        }
        try {
            $chain = $this->service()->verify($ctx['company_id']);
            if (!$this->auditView($ctx, 'his_audit_chain_verified', 'his_audit_chain', (string) $ctx['company_id'], $ctx['branch_id'], [
                'ok' => $chain['ok'],
                'entries' => $chain['entries'],
            ])) {
                $this->unavailable();
                return;
            }
        } catch (Throwable) {
            $this->back('unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisAuditTrailService
    {
        $his = HisDatabase::connection();

        return new HisAuditTrailService($his, new SensitiveAuditService($his));
    }

    /** @return array<string, string|int> */
    private function filters(): array
    {
        return [
            'date_from' => trim((string) ($_GET['date_from'] ?? '')),
            'date_to' => trim((string) ($_GET['date_to'] ?? '')),
            'user_id' => (int) ($_GET['user_id'] ?? 0),
            'action' => trim((string) ($_GET['action'] ?? '')),
            'branch_id' => (int) ($_GET['branch_id'] ?? 0),
            'org_unit_id' => (int) ($_GET['org_unit_id'] ?? 0),
            'result' => trim((string) ($_GET['result'] ?? '')),
        ];
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function canView(array $ctx): bool
    {
        try {
            return HisAuthorizationService::forRuntime()->can(
                $ctx['user_id'],
                $ctx['company_id'],
                'his.audit.view',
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
    private function auditView(array $ctx, string $action, string $resourceType, string $resourceId, ?int $branchId, ?array $payload = null): bool
    {
        try {
            SensitiveAuditService::forHis()->append(
                $ctx['company_id'],
                $ctx['user_id'],
                $action,
                $resourceType,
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

    private function back(?string $error, bool $verified = false): void
    {
        $query = [];
        if ($verified) {
            $query['verified'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/audit') : '/admin/his/audit';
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
}
