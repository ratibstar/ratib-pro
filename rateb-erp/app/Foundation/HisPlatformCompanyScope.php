<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\His\HisAccess;
use Throwable;

/**
 * Company selection for platform administration of one HIS module.
 * Platform Super Admin chooses a company. Tenant users stay in their own company.
 * A requested company that does not match the tenant is rejected on the server.
 * This scope does not open clinical charts.
 */
final class HisPlatformCompanyScope
{
    private int $redirectCompanyId = 0;

    private bool $redirectPlatform = false;

    public function __construct(private PDO $erp, private string $module)
    {
    }

    /**
     * @return array{
     *   ok:bool,
     *   platform:bool,
     *   needs_company:bool,
     *   can_manage:bool,
     *   user_id:int,
     *   company_id:int,
     *   branch_id:?int
     * }|null
     */
    public function gate(bool $manage): ?array
    {
        if (HisAccess::disabledByOperator()) {
            return null;
        }
        try {
            $access = $this->access();
            $decision = $access->authorize($manage, $access->requestedCompanyId(), $this->module);
        } catch (Throwable) {
            return null;
        }

        return !empty($decision['ok']) ? $decision : null;
    }

    /** @param array{platform?:bool, company_id?:int} $gate */
    public function remember(array $gate): void
    {
        $this->redirectPlatform = !empty($gate['platform']);
        $this->redirectCompanyId = (int) ($gate['company_id'] ?? 0);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function query(array $query): array
    {
        if ($this->redirectPlatform && $this->redirectCompanyId > 0) {
            $query['company_id'] = $this->redirectCompanyId;
        }

        return $query;
    }

    public function access(): HisOrganizationAccess
    {
        return new HisOrganizationAccess($this->erp);
    }

    /** @return list<array{id:int, name:string, status:string}> */
    public function companies(): array
    {
        return $this->access()->companies();
    }

    public function branchBelongs(int $companyId, int $branchId): bool
    {
        return $this->access()->branchBelongsToCompany($companyId, $branchId);
    }

    /**
     * @param array{platform:bool, company_id:int, branch_id:?int, user_id:int} $gate
     */
    public function facilityAllowed(array $gate, int $branchId, callable $tenantCheck): bool
    {
        if ($branchId < 1 || !$this->branchBelongs((int) $gate['company_id'], $branchId)) {
            return false;
        }
        if (!empty($gate['platform'])) {
            $stmt = $this->erp->prepare(
                "SELECT id FROM rateb_branches WHERE id = :id AND company_id = :cid AND status = 'active' LIMIT 1"
            );
            $stmt->execute(['id' => $branchId, 'cid' => (int) $gate['company_id']]);

            return (int) $stmt->fetchColumn() === $branchId;
        }

        return (bool) $tenantCheck($branchId);
    }

    /**
     * @param list<int> $userIds
     * @return array<int, string>
     */
    public function userNames(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->erp->prepare("SELECT id, name FROM rateb_users WHERE id IN ({$marks})");
        $stmt->execute($ids);
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name !== '') {
                $names[(int) $row['id']] = $name;
            }
        }

        return $names;
    }
}
