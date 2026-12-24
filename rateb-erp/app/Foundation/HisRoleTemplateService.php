<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;

/**
 * Applies the approved HIS role templates to one tenant inside the shared ERP RBAC tables.
 * Every template creation or permission change is recorded in the tenant's HIS audit chain.
 * Roles are tenant-owned (company_id set). Only `his.*` grants on these roles are managed;
 * any other permission an admin adds to a template role is left untouched.
 */
final class HisRoleTemplateService
{
    public function __construct(private PDO $erp)
    {
    }

    /** @return array<string, array{role_id:int, created:bool, permissions:list<string>}> */
    public function ensureForCompany(int $companyId): array
    {
        if ($companyId < 1) {
            throw new \InvalidArgumentException('company_required');
        }
        $company = $this->erp->prepare('SELECT id FROM rateb_companies WHERE id = :id LIMIT 1');
        $company->execute(['id' => $companyId]);
        if (!$company->fetchColumn()) {
            throw new \RuntimeException('company_not_found');
        }

        $permissionIds = $this->permissionIds();
        $missing = array_diff(HisPermissionCatalog::slugs(), array_keys($permissionIds));
        if ($missing !== []) {
            throw new \RuntimeException('his_permissions_not_seeded: ' . implode(',', $missing));
        }

        return (new HisRoleChangeAudit($this->erp))->track(
            ['companies' => [$companyId]],
            'cli:his-role-templates',
            function () use ($companyId, $permissionIds): array {
                $result = [];
                foreach (HisPermissionCatalog::roleHooks() as $key => $slugs) {
                    [$roleId, $created] = $this->ensureRole($companyId, $key);
                    $this->syncHisGrants($roleId, $slugs, $permissionIds);
                    $result[$key] = ['role_id' => $roleId, 'created' => $created, 'permissions' => $slugs];
                }

                return $result;
            }
        );
    }

    /** @return array<string, int> */
    private function permissionIds(): array
    {
        $slugs = HisPermissionCatalog::slugs();
        $marks = implode(',', array_fill(0, count($slugs), '?'));
        $stmt = $this->erp->prepare("SELECT id, slug FROM rateb_permissions WHERE slug IN ({$marks})");
        $stmt->execute($slugs);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string) $row['slug']] = (int) $row['id'];
        }

        return $out;
    }

    /** @return array{0:int, 1:bool} */
    private function ensureRole(int $companyId, string $key): array
    {
        $slug = HisPermissionCatalog::roleSlug($key);
        $find = $this->erp->prepare('SELECT id FROM rateb_roles WHERE company_id = :cid AND slug = :slug LIMIT 1');
        $find->execute(['cid' => $companyId, 'slug' => $slug]);
        $id = (int) $find->fetchColumn();
        if ($id > 0) {
            return [$id, false];
        }
        $insert = $this->erp->prepare(
            'INSERT INTO rateb_roles (company_id, name, slug, description, is_system)
             VALUES (:cid, :name, :slug, :description, 1)'
        );
        $insert->execute([
            'cid' => $companyId,
            'name' => HisPermissionCatalog::roleName($key),
            'slug' => $slug,
            'description' => 'Approved HIS role template',
        ]);

        return [(int) $this->erp->lastInsertId(), true];
    }

    /**
     * @param list<string> $slugs
     * @param array<string, int> $permissionIds
     */
    private function syncHisGrants(int $roleId, array $slugs, array $permissionIds): void
    {
        $wanted = array_map(static fn (string $slug): int => $permissionIds[$slug], $slugs);
        $hisIds = array_values($permissionIds);

        $current = $this->erp->prepare('SELECT permission_id FROM rateb_role_permissions WHERE role_id = :rid');
        $current->execute(['rid' => $roleId]);
        $have = array_map('intval', $current->fetchAll(PDO::FETCH_COLUMN) ?: []);

        $delete = $this->erp->prepare('DELETE FROM rateb_role_permissions WHERE role_id = :rid AND permission_id = :pid');
        foreach (array_diff(array_intersect($have, $hisIds), $wanted) as $pid) {
            $delete->execute(['rid' => $roleId, 'pid' => $pid]);
        }
        $insert = $this->erp->prepare('INSERT INTO rateb_role_permissions (role_id, permission_id) VALUES (:rid, :pid)');
        foreach (array_diff($wanted, $have) as $pid) {
            $insert->execute(['rid' => $roleId, 'pid' => $pid]);
        }
    }
}
