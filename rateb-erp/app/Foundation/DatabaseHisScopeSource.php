<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use Closure;
use PDO;

/**
 * ERP facts come from admin_rateb-erp; department facts come from admin_his.
 * The HIS connection is opened lazily so ERP-only checks never touch admin_his.
 */
final class DatabaseHisScopeSource implements HisScopeSource
{
    private ?PDO $his = null;

    /** @param Closure(): PDO $hisFactory */
    public function __construct(private PDO $erp, private Closure $hisFactory)
    {
    }

    public function tenantMembership(int $userId, int $companyId): bool
    {
        if ($userId < 1 || $companyId < 1) {
            return false;
        }
        $stmt = $this->erp->prepare(
            "SELECT 1
             FROM rateb_users u
             JOIN rateb_companies c ON c.id = :cid AND c.status = 'active'
             WHERE u.id = :uid
               AND u.status = 'active'
               AND u.company_id = :cid2
               AND COALESCE(u.is_super_admin, 0) = 0
             LIMIT 1"
        );
        $stmt->execute(['cid' => $companyId, 'uid' => $userId, 'cid2' => $companyId]);

        return (bool) $stmt->fetchColumn();
    }

    public function facilityInTenant(int $companyId, int $branchId): bool
    {
        $stmt = $this->erp->prepare(
            "SELECT 1 FROM rateb_branches WHERE id = :bid AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['bid' => $branchId, 'cid' => $companyId]);

        return (bool) $stmt->fetchColumn();
    }

    public function userFacilityIds(int $userId, int $companyId): ?array
    {
        $stmt = $this->erp->prepare(
            'SELECT ub.branch_id
             FROM rateb_user_branches ub
             JOIN rateb_branches b ON b.id = ub.branch_id AND b.company_id = :cid
             WHERE ub.user_id = :uid'
        );
        $stmt->execute(['cid' => $companyId, 'uid' => $userId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);

        return $ids === [] ? null : array_values(array_unique($ids));
    }

    public function unit(int $companyId, int $unitId): ?array
    {
        $stmt = $this->his()->prepare(
            "SELECT id, branch_id, parent_id FROM his_org_units
             WHERE id = :id AND company_id = :cid AND status = 'active' LIMIT 1"
        );
        $stmt->execute(['id' => $unitId, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'branch_id' => (int) $row['branch_id'],
            'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
        ];
    }

    public function userUnitIds(int $userId, int $companyId): array
    {
        $stmt = $this->his()->prepare(
            'SELECT org_unit_id FROM his_user_unit_assignments WHERE user_id = :uid AND company_id = :cid'
        );
        $stmt->execute(['uid' => $userId, 'cid' => $companyId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    private function his(): PDO
    {
        if ($this->his === null) {
            $this->his = ($this->hisFactory)();
        }

        return $this->his;
    }
}
