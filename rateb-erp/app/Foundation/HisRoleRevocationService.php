<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\Services\AuthorizationService;

/**
 * Rollback helper: removes, and later restores, a tenant's HIS role links in ERP RBAC.
 * Both directions run through HisRoleChangeAudit, so every revoke and re-grant is written to the
 * tenant's HIS audit chain; restores also pass the normal HIS role assignment policy.
 */
final class HisRoleRevocationService
{
    public function __construct(private PDO $erp)
    {
    }

    /** @return list<array{user_id:int, role_id:int}> The links removed (keep them to restore). */
    public function revoke(int $companyId, ?int $userId, string $operator): array
    {
        $this->assertArguments($companyId, $operator);

        return (new HisRoleChangeAudit($this->erp))->track(
            ['companies' => [$companyId]],
            $this->source('cli:his-revoke-roles', $operator),
            function () use ($companyId, $userId): array {
                $sql = "SELECT ur.user_id, ur.role_id FROM rateb_user_roles ur
                        JOIN rateb_roles r ON r.id = ur.role_id
                        WHERE r.company_id = :cid
                          AND (r.slug LIKE 'his-%' OR EXISTS (
                                SELECT 1 FROM rateb_role_permissions rp
                                JOIN rateb_permissions p ON p.id = rp.permission_id
                                WHERE rp.role_id = r.id AND p.slug LIKE 'his.%'))";
                $params = ['cid' => $companyId];
                if ($userId !== null && $userId > 0) {
                    $sql .= ' AND ur.user_id = :uid';
                    $params['uid'] = $userId;
                }
                $stmt = $this->erp->prepare($sql . ' ORDER BY ur.user_id, ur.role_id');
                $stmt->execute($params);
                $links = array_map(
                    static fn (array $row): array => ['user_id' => (int) $row['user_id'], 'role_id' => (int) $row['role_id']],
                    $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
                );
                $delete = $this->erp->prepare('DELETE FROM rateb_user_roles WHERE user_id = :uid AND role_id = :rid');
                foreach ($links as $link) {
                    $delete->execute(['uid' => $link['user_id'], 'rid' => $link['role_id']]);
                }

                return $links;
            }
        );
    }

    /**
     * @param list<array{user_id:int|string, role_id:int|string}> $links
     * @return int Links restored (refused ones are recorded as denied grants).
     */
    public function restore(int $companyId, array $links, string $operator): int
    {
        $this->assertArguments($companyId, $operator);
        $authz = new AuthorizationService();

        return (new HisRoleChangeAudit($this->erp))->track(
            ['companies' => [$companyId]],
            $this->source('cli:his-restore-roles', $operator),
            function () use ($companyId, $links, $authz): int {
                $roleCompany = $this->erp->prepare('SELECT company_id FROM rateb_roles WHERE id = :rid');
                $insert = $this->erp->prepare('INSERT IGNORE INTO rateb_user_roles (user_id, role_id) VALUES (:uid, :rid)');
                $restored = 0;
                foreach ($links as $link) {
                    $uid = (int) ($link['user_id'] ?? 0);
                    $rid = (int) ($link['role_id'] ?? 0);
                    $roleCompany->execute(['rid' => $rid]);
                    if ($uid < 1 || $rid < 1 || (int) $roleCompany->fetchColumn() !== $companyId) {
                        throw new \RuntimeException('his_restore_link_outside_company');
                    }
                    if (!$authz->roleAssignableToUser($uid, $rid)) {
                        HisRoleChangeAudit::noteDenied($uid, $rid, 'restore_policy');
                        continue;
                    }
                    $insert->execute(['uid' => $uid, 'rid' => $rid]);
                    $restored += $insert->rowCount();
                }

                return $restored;
            }
        );
    }

    private function assertArguments(int $companyId, string $operator): void
    {
        if ($companyId < 1 || trim($operator) === '') {
            throw new \InvalidArgumentException('his_revoke_invalid_arguments');
        }
    }

    private function source(string $tool, string $operator): string
    {
        return $tool . ' operator=' . mb_substr(trim($operator), 0, 120);
    }
}
