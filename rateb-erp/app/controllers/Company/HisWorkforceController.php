<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use PDO;
use Rateb\App\Core\Controller;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisOrganizationAccess;
use Rateb\App\Foundation\HisWorkforceOverviewService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * Clinical workforce overview for every company.
 * Platform Super Admin selects a company. Tenant users stay in their own company.
 * The page reads ERP employees and FAC-03 practitioner profiles. It does not write them.
 */
final class HisWorkforceController extends Controller
{
    private static ?PDO $testHis = null;

    private static bool $httpTest = false;

    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::httpTestSeamAllowed()) {
            throw new \RuntimeException('workforce test seam disabled');
        }
        self::$testHis = $his;
        self::$httpTest = true;
    }

    public function show(): void
    {
        $gate = $this->gate();
        if ($gate === null) {
            $this->notFound();
            return;
        }
        $access = $this->access();

        if (!empty($gate['needs_company'])) {
            $this->view('his/workforce', [
                'title' => __('his_nav_workforce'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $access->companies(),
                'selectedCompanyId' => 0,
                'overview' => $this->emptyOverview(),
                'blocked' => null,
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
        $overview = $this->emptyOverview();
        $blocked = null;
        try {
            $allowed = !empty($gate['platform']) ? null : $this->allowedBranches($ctx);
            $overview = (new HisWorkforceOverviewService($this->erp(), $this->his()))
                ->overview($ctx['company_id'], $allowed);
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/workforce', [
            'title' => __('his_nav_workforce'),
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $access->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
            'overview' => $overview,
            'blocked' => $blocked,
        ], $this->pageLayout());
    }

    /** @return array<string, mixed>|null */
    private function gate(): ?array
    {
        if (HisAccess::disabledByOperator()) {
            return null;
        }
        try {
            $decision = $this->access()->authorize(false, $this->access()->requestedCompanyId(), 'workforce');
        } catch (Throwable) {
            return null;
        }

        return !empty($decision['ok']) ? $decision : null;
    }

    private function access(): HisOrganizationAccess
    {
        return new HisOrganizationAccess($this->erp());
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

    /** @return array{employees:list<array<string,mixed>>, practitioners:list<array<string,mixed>>, assignments:list<array<string,mixed>>, counts:array{employees:int, practitioners:int, assignments:int}} */
    private function emptyOverview(): array
    {
        return [
            'employees' => [],
            'practitioners' => [],
            'assignments' => [],
            'counts' => ['employees' => 0, 'practitioners' => 0, 'assignments' => 0],
        ];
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

    private static function httpTestSeamAllowed(): bool
    {
        if (getenv('RATEB_HIS_WORKFORCE_HTTP_TEST') !== '1') {
            return false;
        }
        if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return $remote === '' || in_array($remote, ['127.0.0.1', '::1'], true);
    }
}
