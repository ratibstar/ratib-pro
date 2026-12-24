<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;

/**
 * Who may hold an ERP role that carries `his.*` permissions.
 *
 * Applied by the ERP AuthorizationService to every user-role assignment (users screen,
 * registration, seeding) and by the HIS bootstrap. HIS roles are tenant-owned: only
 * non-super-admin users of the role's own company may hold them. Platform staff, super
 * admins and global roles never carry HIS access.
 */
final class HisRoleAssignmentPolicy
{
    public const PERMISSION_PREFIX = 'his.';

    /**
     * @param array{company_id?:mixed, is_super_admin?:mixed} $user
     * @param array{company_id?:mixed} $role
     */
    public static function userMayHold(array $user, array $role): bool
    {
        $roleCompanyId = (int) ($role['company_id'] ?? 0);
        if ($roleCompanyId < 1 || !empty($user['is_super_admin'])) {
            return false;
        }

        return (int) ($user['company_id'] ?? 0) === $roleCompanyId;
    }

    /** True when a role-permission row would carry a HIS grant. */
    public static function isHisSlug(string $slug): bool
    {
        return str_starts_with($slug, self::PERMISSION_PREFIX);
    }

    public static function roleGrantsHis(PDO $erp, int $roleId): bool
    {
        if ($roleId < 1) {
            return false;
        }
        $stmt = $erp->prepare(
            "SELECT 1 FROM rateb_role_permissions rp
             JOIN rateb_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = :rid AND p.slug LIKE 'his.%' LIMIT 1"
        );
        $stmt->execute(['rid' => $roleId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Template roles are HIS roles even before their grants are synced. */
    public static function isHisTemplateSlug(string $slug): bool
    {
        foreach (array_keys(HisPermissionCatalog::roleHooks()) as $key) {
            if (HisPermissionCatalog::roleSlug($key) === $slug) {
                return true;
            }
        }

        return false;
    }
}
