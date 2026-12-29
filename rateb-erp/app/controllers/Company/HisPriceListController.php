<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuditedMutation;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisFoundationHttpTestSeam;
use Rateb\App\Foundation\HisPlatformCompanyScope;
use Rateb\App\Foundation\HisPriceListService;
use Rateb\App\Foundation\HisServiceCatalogService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Throwable;

/**
 * Facility price list by service, payer class, and branch.
 * Viewing is allowed for foundation administration or billing finalize.
 * Saving requires foundation administration. No invoice is created here.
 */
final class HisPriceListController extends Controller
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
            $this->view('his/price-list', [
                'title' => __('his_nav_price_list'),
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
        if (empty($gate['platform']) && !$this->canView($ctx)) {
            $this->notFound();
            return;
        }
        if (!$this->audit($ctx, 'his_price_list_listed', 'list', $ctx['branch_id'])) {
            $this->unavailable();
            return;
        }

        $filters = [
            'branch_id' => (int) ($_GET['branch_id'] ?? 0),
            'payer_class' => trim((string) ($_GET['payer_class'] ?? '')),
            'status' => trim((string) ($_GET['status'] ?? '')),
        ];
        if ($filters['branch_id'] > 0 && !$this->scope()->branchBelongs($ctx['company_id'], $filters['branch_id'])) {
            $this->notFound();
            return;
        }
        $rows = [];
        $services = [];
        $facilities = [];
        $blocked = null;
        try {
            $allowed = $this->allowedBranches($ctx);
            $rows = $this->service()->list($ctx['company_id'], $filters, $allowed);
            $services = (new HisServiceCatalogService($this->erp(), $this->his()))->list($ctx['company_id'], ['status' => 'active']);
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/price-list', [
            'title' => __('his_nav_price_list'),
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $this->scope()->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'filters' => $filters,
            'rows' => $rows,
            'services' => $services,
            'facilities' => $facilities,
            'payerClasses' => HisPriceListService::PAYER_CLASSES,
            'canManage' => !empty($gate['platform']) || $this->canManage($ctx),
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
        ], $this->pageLayout());
    }

    public function save(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPriceListService $service): array {
            $row = $service->save($ctx['company_id'], $ctx['user_id'], [
                'branch_id' => (int) $this->input('branch_id', 0),
                'service_id' => (int) $this->input('service_id', 0),
                'payer_class' => (string) $this->input('payer_class', ''),
                'amount' => (string) $this->input('amount', ''),
            ], $allowed);

            return ['his_price_list_saved', $row];
        });
    }

    public function status(): void
    {
        $this->write(function (array $ctx, ?array $allowed, HisPriceListService $service): array {
            $status = trim((string) $this->input('status', ''));
            $row = $service->setStatus(
                $ctx['company_id'],
                $ctx['user_id'],
                (int) $this->input('id', 0),
                $status,
                $allowed
            );
            $action = $status === 'inactive' ? 'his_price_list_deactivated' : 'his_price_list_activated';

            return [$action, $row];
        });
    }

    /** @param callable(array{user_id:int, company_id:int, branch_id:?int, platform?:bool}, ?array, HisPriceListService): array{0:string,1:array<string,mixed>} $work */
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
        try {
            $allowed = $this->allowedBranches($ctx);
            HisAuditedMutation::run(
                $this->his(),
                function () use ($work, $ctx, $allowed): array {
                    return $work($ctx, $allowed, $this->service());
                },
                function (array $result) use ($ctx): void {
                    [$action, $row] = $result;
                    $this->appendAudit($ctx, $action, (string) $row['id'], (int) $row['branch_id'], [
                        'service_id' => $row['service_id'],
                        'payer_class' => $row['payer_class'],
                        'amount_cents' => $row['amount_cents'],
                        'status' => $row['status'],
                    ]);
                }
            );
        } catch (HisAuditFailure) {
            $this->unavailable();
            return;
        } catch (Throwable $e) {
            $code = $e->getMessage();
            $allowedCodes = ['invalid_payer', 'invalid_amount', 'invalid_status', 'facility_denied', 'service_denied', 'price_denied'];
            $this->back(in_array($code, $allowedCodes, true) ? $code : 'unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisPriceListService
    {
        return new HisPriceListService($this->erp(), $this->his());
    }

    private function scope(): HisPlatformCompanyScope
    {
        return $this->scope ??= new HisPlatformCompanyScope($this->erp(), 'price-list');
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
    private function canView(array $ctx): bool
    {
        return $this->canManage($ctx) || $this->hasPermission($ctx, 'his.billing.finalize');
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function canManage(array $ctx): bool
    {
        return $this->hasPermission($ctx, 'his.foundation.admin');
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function hasPermission(array $ctx, string $permission): bool
    {
        try {
            return HisAuthorizationService::forRuntime()->can(
                $ctx['user_id'],
                $ctx['company_id'],
                $permission,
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
            'his_price_list',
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
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/price-list') : '/admin/his/price-list';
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
            'csrf_invalid', 'unavailable', 'invalid_payer', 'invalid_amount', 'invalid_status',
            'facility_denied', 'service_denied', 'price_denied',
        ];

        return in_array($code, $allowed, true) ? $code : null;
    }
}
