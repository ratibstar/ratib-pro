<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\Core\Auth;
use Rateb\App\His\HisAccess;

/**
 * Server-side authorization for HIS cost-center mapping.
 * Platform Super Admin may administer any existing company after an explicit company selection.
 * Tenant users stay inside their own company. This gate does not open clinical charts.
 */
final class HisCostCenterMappingAccess
{
    public function __construct(private PDO $erp)
    {
    }

    public function actorUserId(): int
    {
        if (class_exists(Auth::class) && Auth::check()) {
            $user = Auth::user();

            return is_array($user) ? (int) ($user['id'] ?? 0) : 0;
        }

        return (int) ($_SESSION['rateb_user_id'] ?? 0);
    }

    public function requestedCompanyId(): ?int
    {
        $raw = null;
        if (array_key_exists('company_id', $_POST)) {
            $raw = $_POST['company_id'];
        } elseif (array_key_exists('company_id', $_GET)) {
            $raw = $_GET['company_id'];
        }
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw) || !preg_match('/^-?\d+$/', trim((string) $raw))) {
            return -1;
        }

        return (int) $raw;
    }

    public function isPlatformSuperAdmin(): bool
    {
        $userId = $this->actorUserId();
        if ($userId < 1 || !function_exists('rateb_is_super_admin') || !rateb_is_super_admin()) {
            return false;
        }
        $stmt = $this->erp->prepare(
            "SELECT is_super_admin, status FROM rateb_users WHERE id = :id LIMIT 1"
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            && (int) ($row['is_super_admin'] ?? 0) === 1
            && (string) ($row['status'] ?? '') === 'active';
    }

    /** @return list<array{id:int, name:string, status:string}> */
    public function companies(): array
    {
        if (!$this->isPlatformSuperAdmin()) {
            return [];
        }
        $rows = $this->erp->query(
            'SELECT id, name, status FROM rateb_companies ORDER BY name ASC, id ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $companies = [];
        foreach ($rows as $row) {
            $companies[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'status' => (string) ($row['status'] ?? ''),
            ];
        }

        return $companies;
    }

    public function companyExists(int $companyId): bool
    {
        if ($companyId < 1) {
            return false;
        }
        $stmt = $this->erp->prepare('SELECT id FROM rateb_companies WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $companyId]);

        return (int) $stmt->fetchColumn() === $companyId;
    }

    public function branchBelongsToCompany(int $companyId, int $branchId): bool
    {
        if ($companyId < 1 || $branchId < 1) {
            return false;
        }
        $stmt = $this->erp->prepare(
            'SELECT id FROM rateb_branches WHERE id = :bid AND company_id = :cid LIMIT 1'
        );
        $stmt->execute(['bid' => $branchId, 'cid' => $companyId]);

        return (int) $stmt->fetchColumn() === $branchId;
    }

    /** @return list<int> */
    public function activeFacilityIds(int $companyId): array
    {
        if ($companyId < 1) {
            return [];
        }
        $stmt = $this->erp->prepare(
            "SELECT id FROM rateb_branches WHERE company_id = :cid AND status = 'active' ORDER BY id"
        );
        $stmt->execute(['cid' => $companyId]);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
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
     * }
     */
    public function authorize(bool $manage, ?int $requestedCompanyId): array
    {
        $denied = [
            'ok' => false,
            'platform' => false,
            'needs_company' => false,
            'can_manage' => false,
            'user_id' => 0,
            'company_id' => 0,
            'branch_id' => null,
        ];
        $userId = $this->actorUserId();
        if ($userId < 1) {
            return $denied;
        }

        if ($this->isPlatformSuperAdmin()) {
            if ($requestedCompanyId === null || $requestedCompanyId === 0) {
                if ($manage) {
                    return $denied;
                }

                return [
                    'ok' => true,
                    'platform' => true,
                    'needs_company' => true,
                    'can_manage' => true,
                    'user_id' => $userId,
                    'company_id' => 0,
                    'branch_id' => null,
                ];
            }
            if ($requestedCompanyId < 1 || !$this->companyExists($requestedCompanyId)) {
                return $denied;
            }

            return [
                'ok' => true,
                'platform' => true,
                'needs_company' => false,
                'can_manage' => true,
                'user_id' => $userId,
                'company_id' => $requestedCompanyId,
                'branch_id' => null,
            ];
        }

        $ctx = HisAccess::context();
        if ($ctx === null || (int) $ctx['user_id'] !== $userId) {
            return $denied;
        }
        if (!$this->tenantUser((int) $ctx['user_id'], (int) $ctx['company_id'])) {
            return $denied;
        }
        if ($requestedCompanyId !== null && $requestedCompanyId !== (int) $ctx['company_id']) {
            return $denied;
        }
        $canView = function_exists('rateb_can') && rateb_can('accounting.view');
        $canManage = function_exists('rateb_can') && rateb_can('accounting.manage');
        if ($manage ? !$canManage : !$canView) {
            return $denied;
        }

        return [
            'ok' => true,
            'platform' => false,
            'needs_company' => false,
            'can_manage' => $canManage,
            'user_id' => (int) $ctx['user_id'],
            'company_id' => (int) $ctx['company_id'],
            'branch_id' => $ctx['branch_id'],
        ];
    }

    private function tenantUser(int $userId, int $companyId): bool
    {
        if ($userId < 1 || $companyId < 1) {
            return false;
        }
        $stmt = $this->erp->prepare(
            "SELECT 1 FROM rateb_users
             WHERE id = :id AND company_id = :cid AND status = 'active' AND COALESCE(is_super_admin, 0) = 0
             LIMIT 1"
        );
        $stmt->execute(['id' => $userId, 'cid' => $companyId]);

        return (bool) $stmt->fetchColumn();
    }
}
