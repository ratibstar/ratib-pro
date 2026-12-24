<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Throwable;

/**
 * One-time, per-tenant assignment of the first HIS administrator.
 *
 * Run by a platform operator from the server shell (bin/his-bootstrap-admin.php), never from
 * the web. It only assigns the tenant's own `his-system-administrator` template role to an
 * active, non-super-admin user of that tenant whose e-mail the operator confirms, and only
 * while nobody in the tenant holds any HIS grant. Every later assignment goes through the
 * ERP users screen under the tenant's normal ERP access administration.
 *
 * The HIS audit entry is written before the ERP assignment commits; if the audit write
 * fails, the assignment is rolled back.
 */
final class HisBootstrapService
{
    public const ROLE_KEY = 'system_administrator';

    public function __construct(private PDO $erp, private SensitiveAuditService $audit)
    {
    }

    public function tenantHasHisHolder(int $companyId): bool
    {
        $stmt = $this->erp->prepare(
            "SELECT 1
             FROM rateb_user_roles ur
             JOIN rateb_users u ON u.id = ur.user_id AND u.company_id = :cid
             JOIN rateb_roles r ON r.id = ur.role_id AND r.company_id = :cid2
             JOIN rateb_role_permissions rp ON rp.role_id = r.id
             JOIN rateb_permissions p ON p.id = rp.permission_id AND p.slug LIKE 'his.%'
             LIMIT 1"
        );
        $stmt->execute(['cid' => $companyId, 'cid2' => $companyId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array{role_id:int, user_id:int, audit_seq:int} */
    public function bootstrap(int $companyId, int $userId, string $confirmEmail, string $operator): array
    {
        $operator = trim($operator);
        if ($companyId < 1 || $userId < 1 || $operator === '') {
            throw new \InvalidArgumentException('his_bootstrap_invalid_arguments');
        }

        $company = $this->erp->prepare("SELECT 1 FROM rateb_companies WHERE id = :cid AND status = 'active' LIMIT 1");
        $company->execute(['cid' => $companyId]);
        if ($company->fetchColumn() === false) {
            throw new \RuntimeException('his_bootstrap_company_inactive');
        }

        $roleSlug = HisPermissionCatalog::roleSlug(self::ROLE_KEY);
        $role = $this->erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :cid AND slug = :slug LIMIT 1');
        $role->execute(['cid' => $companyId, 'slug' => $roleSlug]);
        $roleId = (int) ($role->fetchColumn() ?: 0);
        if ($roleId < 1 || !$this->roleHoldsExactly($roleId, HisPermissionCatalog::roleHooks()[self::ROLE_KEY])) {
            throw new \RuntimeException('his_bootstrap_templates_missing');
        }

        $user = $this->erp->prepare(
            'SELECT id, company_id, email, status, is_super_admin FROM rateb_users WHERE id = :uid LIMIT 1'
        );
        $user->execute(['uid' => $userId]);
        $userRow = $user->fetch(PDO::FETCH_ASSOC);
        if (!is_array($userRow)
            || (string) ($userRow['status'] ?? '') !== 'active'
            || !HisRoleAssignmentPolicy::userMayHold($userRow, ['company_id' => $companyId])) {
            throw new \RuntimeException('his_bootstrap_user_not_tenant_member');
        }
        $expected = strtolower(trim((string) ($userRow['email'] ?? '')));
        if ($expected === '' || !hash_equals($expected, strtolower(trim($confirmEmail)))) {
            throw new \RuntimeException('his_bootstrap_email_mismatch');
        }

        try {
            $this->erp->beginTransaction();
            // Serializes concurrent bootstrap runs for this tenant.
            $this->erp->prepare('SELECT id FROM rateb_roles WHERE id = :rid FOR UPDATE')->execute(['rid' => $roleId]);
            if ($this->tenantHasHisHolder($companyId)) {
                throw new \RuntimeException('his_bootstrap_already_completed');
            }
            $this->erp->prepare('INSERT INTO rateb_user_roles (user_id, role_id) VALUES (:uid, :rid)')
                ->execute(['uid' => $userId, 'rid' => $roleId]);
            $entry = $this->audit->append(
                $companyId,
                null,
                'his_bootstrap_role_assigned',
                'erp_user',
                (string) $userId,
                null,
                'sensitive',
                ['role_slug' => $roleSlug, 'role_id' => $roleId, 'operator' => $operator, 'channel' => 'cli']
            );
            $this->erp->commit();
        } catch (Throwable $e) {
            if ($this->erp->inTransaction()) {
                $this->erp->rollBack();
            }
            throw $e;
        }

        return ['role_id' => $roleId, 'user_id' => $userId, 'audit_seq' => $entry['chain_seq']];
    }

    /** @param list<string> $slugs */
    private function roleHoldsExactly(int $roleId, array $slugs): bool
    {
        $stmt = $this->erp->prepare(
            "SELECT p.slug FROM rateb_role_permissions rp
             JOIN rateb_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = :rid AND p.slug LIKE 'his.%'"
        );
        $stmt->execute(['rid' => $roleId]);
        $held = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        sort($held);
        sort($slugs);

        return $held === $slugs;
    }
}
