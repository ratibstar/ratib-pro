<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use Rateb\App\Core\Database;
use Rateb\App\Models\User;

/**
 * HIS authorization is deny-by-default.
 * Super Admin does not receive silent clinical access.
 */
final class HisAuthorizationService
{
    public function __construct()
    {
    }

    /**
     * @param list<string> $grantedSlugs Optional in-memory grants for unit tests.
     */
    public function can(int $userId, string $permissionSlug, array $grantedSlugs = [], bool $isSuperAdmin = false): bool
    {
        if ($permissionSlug === '' || !HisPermissionCatalog::isHisPermission($permissionSlug)) {
            return false;
        }

        // Break-glass is a separate audited path. Super Admin has no silent HIS grant.
        unset($isSuperAdmin);

        if ($grantedSlugs !== []) {
            return in_array($permissionSlug, $grantedSlugs, true);
        }

        if ($userId < 1) {
            return false;
        }

        $user = (new User())->find($userId);
        if (!$user) {
            return false;
        }

        // Super Admin must hold an explicit HIS permission row. Silent ERP bypass is not used.
        $row = Database::fetchOne(
            'SELECT p.id FROM rateb_permissions p
             JOIN rateb_role_permissions rp ON rp.permission_id = p.id
             JOIN rateb_user_roles ur ON ur.role_id = rp.role_id
             WHERE ur.user_id = :uid AND p.slug = :slug
             LIMIT 1',
            ['uid' => $userId, 'slug' => $permissionSlug]
        );

        return $row !== null;
    }

    public function assertClinicalAccessAllowed(): void
    {
        if (!HealthcareMode::enabled()) {
            throw new \RuntimeException('clinical_access_blocked_healthcare_mode_off');
        }
    }
}
