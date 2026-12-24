<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;

/**
 * Reads HIS grants from the shared ERP RBAC tables (admin_rateb-erp).
 * Only roles owned by the requested tenant count. Global roles (company_id NULL)
 * and the ERP Super Admin flag never grant HIS permissions.
 */
final class ErpRbacHisPermissionSource implements HisPermissionSource
{
    public function __construct(private PDO $erp)
    {
    }

    public function slugsFor(int $userId, int $companyId): array
    {
        if ($userId < 1 || $companyId < 1) {
            return [];
        }
        $stmt = $this->erp->prepare(
            "SELECT DISTINCT p.slug
             FROM rateb_user_roles ur
             JOIN rateb_roles r ON r.id = ur.role_id
             JOIN rateb_role_permissions rp ON rp.role_id = r.id
             JOIN rateb_permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = :uid
               AND r.company_id = :cid
               AND p.slug LIKE 'his.%'"
        );
        $stmt->execute(['uid' => $userId, 'cid' => $companyId]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }
}
