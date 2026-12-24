<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Throwable;

/**
 * Records every HIS role grant, change and revocation made through ERP RBAC in the tenant's
 * append-only HIS audit chain.
 *
 * track() snapshots HIS role holdings and HIS permission sets for a scope (users, roles or
 * companies), runs the ERP mutation inside an ERP transaction, snapshots again, and appends one
 * audit entry per difference before the ERP transaction commits. If any audit write fails, the
 * ERP transaction is rolled back and HisAuditFailure is thrown, so no HIS role change survives
 * without its audit record. ERP and HIS are separate databases: the audit entries are committed
 * before the ERP commit, and if that commit itself fails a compensating
 * `his_role_change_aborted` entry is appended (best effort).
 *
 * Mutations that touch no HIS-carrying role produce no events and never open the HIS database.
 */
final class HisRoleChangeAudit
{
    public const ACTION_GRANTED = 'his_role_granted';
    public const ACTION_REVOKED = 'his_role_revoked';
    public const ACTION_CHANGED = 'his_role_permissions_changed';
    public const ACTION_DENIED = 'his_role_grant_denied';
    public const ACTION_ABORTED = 'his_role_change_aborted';

    /** Role slugs that are seeded in bulk and must never carry HIS permissions. */
    public const BULK_ROLE_SLUGS = ['company-full-access'];

    private const CHUNK = 500;

    /** @var (callable(): SensitiveAuditService)|null */
    private static $auditFactory = null;

    /** @var (callable(): ?int)|null */
    private static $actorResolver = null;

    private static int $depth = 0;

    /** @var list<array{user_id:int, role_id:int, reason:string}> */
    private static array $denied = [];

    public function __construct(private PDO $erp)
    {
    }

    /** Test seam: supply the HIS audit service (null restores SensitiveAuditService::forHis()). */
    public static function useAuditFactory(?callable $factory): void
    {
        self::$auditFactory = $factory;
    }

    /** Test seam: supply the acting ERP user id (null restores the session user). */
    public static function useActorResolver(?callable $resolver): void
    {
        self::$actorResolver = $resolver;
    }

    /** Record a refused HIS role grant; written with the enclosing track() or not at all. */
    public static function noteDenied(int $userId, int $roleId, string $reason): void
    {
        if (self::$depth > 0) {
            self::$denied[] = ['user_id' => $userId, 'role_id' => $roleId, 'reason' => $reason];
        }
    }

    /**
     * @template T
     * @param array{users?:list<int>, roles?:list<int>, companies?:list<int>} $scope
     * @param callable(): T $mutation
     * @return T
     */
    public function track(array $scope, string $source, callable $mutation): mixed
    {
        if (self::$depth > 0) {
            return $mutation();
        }
        $scope = $this->normalizeScope($scope);
        $ownTransaction = !$this->erp->inTransaction();
        if ($ownTransaction) {
            $this->erp->beginTransaction();
        }
        self::$depth++;
        self::$denied = [];
        $appended = [];
        $events = [];
        try {
            $this->lockScope($scope);
            $before = $this->snapshot($scope, []);
            $result = $mutation();
            $after = $this->snapshot($scope, array_keys($before['roles']));
            $events = $this->diff($scope, $before, $after);
            foreach (self::$denied as $denial) {
                $events[] = $this->deniedEvent($denial);
            }
            $events = array_values(array_filter($events));
            $this->assertNoForbiddenHolders($after);
            if ($events !== []) {
                $appended = $this->append($events, $source);
            }
        } catch (Throwable $e) {
            self::$depth--;
            self::$denied = [];
            if ($ownTransaction && $this->erp->inTransaction()) {
                $this->erp->rollBack();
            }
            throw $e;
        }
        self::$depth--;
        self::$denied = [];

        if ($ownTransaction) {
            try {
                $this->erp->commit();
            } catch (Throwable $e) {
                $this->compensate($appended, $source, $e);
                throw $e;
            }
        }

        return $result;
    }

    /** Companies that currently have at least one HIS-carrying role. */
    public function hisCompanyIds(): array
    {
        $rows = $this->erp->query(
            "SELECT DISTINCT r.company_id FROM rateb_roles r
             LEFT JOIN rateb_role_permissions rp ON rp.role_id = r.id
             LEFT JOIN rateb_permissions p ON p.id = rp.permission_id AND p.slug LIKE 'his.%'
             WHERE r.company_id IS NOT NULL AND r.company_id > 0
               AND (p.id IS NOT NULL OR r.slug LIKE 'his-%')"
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];

        return array_values(array_map('intval', $rows));
    }

    /**
     * @param array<string, mixed> $scope
     * @return array{users:list<int>, roles:list<int>, companies:list<int>}
     */
    private function normalizeScope(array $scope): array
    {
        $clean = static fn (mixed $ids): array => array_values(array_unique(array_filter(
            array_map('intval', (array) $ids),
            static fn (int $id): bool => $id > 0
        )));

        return [
            'users' => $clean($scope['users'] ?? []),
            'roles' => $clean($scope['roles'] ?? []),
            'companies' => $clean($scope['companies'] ?? []),
        ];
    }

    /** @param array{users:list<int>, roles:list<int>, companies:list<int>} $scope */
    private function lockScope(array $scope): void
    {
        if ($this->erp->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return;
        }
        foreach (['users' => 'rateb_users', 'roles' => 'rateb_roles', 'companies' => 'rateb_companies'] as $key => $table) {
            foreach (array_chunk($scope[$key], self::CHUNK) as $chunk) {
                $this->select("SELECT id FROM {$table} WHERE id IN (%s) ORDER BY id FOR UPDATE", $chunk);
            }
        }
    }

    /**
     * @param array{users:list<int>, roles:list<int>, companies:list<int>} $scope
     * @param list<int> $extraRoleIds
     * @return array{roles: array<int, array{company_id:int, slug:string, his:list<string>}>, holdings: array<string, array{user_id:int, role_id:int}>, users: array<int, array{company_id:int, is_super_admin:int}>}
     */
    private function snapshot(array $scope, array $extraRoleIds): array
    {
        // Holders are tracked only for roles in scope; $extraRoleIds only contributes role info.
        $holderRoleIds = $scope['roles'];
        foreach (array_chunk($scope['companies'], self::CHUNK) as $chunk) {
            foreach ($this->select('SELECT id FROM rateb_roles WHERE company_id IN (%s)', $chunk) as $row) {
                $holderRoleIds[] = (int) $row['id'];
            }
        }
        if ($scope['roles'] !== [] || $scope['companies'] !== []) {
            $holderRoleIds = array_merge($holderRoleIds, $extraRoleIds);
        }
        $holderRoleIds = array_values(array_unique($holderRoleIds));
        $roleIds = array_merge($holderRoleIds, $extraRoleIds);

        $holdings = [];
        $addHolding = static function (array $row) use (&$holdings): void {
            $uid = (int) $row['user_id'];
            $rid = (int) $row['role_id'];
            $holdings[$uid . ':' . $rid] = ['user_id' => $uid, 'role_id' => $rid];
        };
        foreach (array_chunk($scope['users'], self::CHUNK) as $chunk) {
            foreach ($this->select('SELECT user_id, role_id FROM rateb_user_roles WHERE user_id IN (%s)', $chunk) as $row) {
                $addHolding($row);
            }
        }
        foreach (array_chunk($holderRoleIds, self::CHUNK) as $chunk) {
            foreach ($this->select('SELECT user_id, role_id FROM rateb_user_roles WHERE role_id IN (%s)', $chunk) as $row) {
                $addHolding($row);
            }
        }
        foreach ($holdings as $holding) {
            $roleIds[] = $holding['role_id'];
        }
        $roleIds = array_values(array_unique($roleIds));

        $roles = [];
        foreach (array_chunk($roleIds, self::CHUNK) as $chunk) {
            foreach ($this->select('SELECT id, company_id, slug FROM rateb_roles WHERE id IN (%s)', $chunk) as $row) {
                $roles[(int) $row['id']] = [
                    'company_id' => (int) ($row['company_id'] ?? 0),
                    'slug' => (string) ($row['slug'] ?? ''),
                    'his' => [],
                ];
            }
            foreach ($this->select(
                "SELECT rp.role_id, p.slug FROM rateb_role_permissions rp
                 JOIN rateb_permissions p ON p.id = rp.permission_id
                 WHERE rp.role_id IN (%s) AND p.slug LIKE 'his.%%'",
                $chunk
            ) as $row) {
                $rid = (int) $row['role_id'];
                if (isset($roles[$rid])) {
                    $roles[$rid]['his'][] = (string) $row['slug'];
                }
            }
        }
        foreach ($roles as &$role) {
            sort($role['his']);
        }
        unset($role);

        $userIds = array_values(array_unique(array_merge(
            $scope['users'],
            array_map(static fn (array $h): int => $h['user_id'], array_values($holdings))
        )));
        $users = [];
        foreach (array_chunk($userIds, self::CHUNK) as $chunk) {
            foreach ($this->select('SELECT id, company_id, is_super_admin FROM rateb_users WHERE id IN (%s)', $chunk) as $row) {
                $users[(int) $row['id']] = [
                    'company_id' => (int) ($row['company_id'] ?? 0),
                    'is_super_admin' => (int) ($row['is_super_admin'] ?? 0),
                ];
            }
        }

        return ['roles' => $roles, 'holdings' => $holdings, 'users' => $users];
    }

    /** @param array{company_id:int, slug:string, his:list<string>}|null $role */
    private static function carriesHis(?array $role): bool
    {
        return $role !== null && ($role['his'] !== [] || HisRoleAssignmentPolicy::isHisTemplateSlug($role['slug']));
    }

    /**
     * @param array{users:list<int>, roles:list<int>, companies:list<int>} $scope
     * @return list<array<string, mixed>>
     */
    private function diff(array $scope, array $before, array $after): array
    {
        $events = [];
        foreach (array_diff_key($after['holdings'], $before['holdings']) as $holding) {
            $role = $after['roles'][$holding['role_id']] ?? null;
            if (self::carriesHis($role)) {
                $events[] = $this->holdingEvent('grant', $holding, $role, $after['users'][$holding['user_id']] ?? $before['users'][$holding['user_id']] ?? null);
            }
        }
        foreach (array_diff_key($before['holdings'], $after['holdings']) as $holding) {
            $role = $before['roles'][$holding['role_id']] ?? null;
            if (self::carriesHis($role)) {
                $events[] = $this->holdingEvent('revoke', $holding, $role, $before['users'][$holding['user_id']] ?? $after['users'][$holding['user_id']] ?? null);
            }
        }

        // Permission-set changes are only observable when roles themselves are in scope.
        if ($scope['roles'] !== [] || $scope['companies'] !== []) {
            $roleIds = array_unique(array_merge(array_keys($before['roles']), array_keys($after['roles'])));
            sort($roleIds);
            foreach ($roleIds as $rid) {
                $old = $before['roles'][$rid] ?? null;
                $new = $after['roles'][$rid] ?? null;
                if (!self::carriesHis($old) && !self::carriesHis($new)) {
                    continue;
                }
                $oldHis = $old['his'] ?? [];
                $newHis = $new['his'] ?? [];
                if ($oldHis === $newHis && ($old === null) === ($new === null)) {
                    continue;
                }
                $holders = [];
                foreach ([$before, $after] as $snap) {
                    foreach ($snap['holdings'] as $holding) {
                        if ($holding['role_id'] === $rid) {
                            $holders[$holding['user_id']] = true;
                        }
                    }
                }
                $holderIds = array_keys($holders);
                sort($holderIds);
                $role = $new ?? $old;
                $events[] = [
                    'company_id' => $role['company_id'],
                    'action' => self::ACTION_CHANGED,
                    'resource_type' => 'erp_role',
                    'resource_id' => (string) $rid,
                    'payload' => [
                        'operation' => 'change',
                        'role_id' => $rid,
                        'role_slug' => $role['slug'],
                        'role_deleted' => $new === null,
                        'permissions_added' => array_values(array_diff($newHis, $oldHis)),
                        'permissions_removed' => array_values(array_diff($oldHis, $newHis)),
                        'permissions_after' => $newHis,
                        'target_user_ids' => $holderIds,
                        'outcome' => 'success',
                    ],
                ];
            }
        }

        usort($events, static fn (array $a, array $b): int => [$a['company_id'], $a['action'], $a['resource_id']] <=> [$b['company_id'], $b['action'], $b['resource_id']]);

        return $events;
    }

    /**
     * @param array{user_id:int, role_id:int} $holding
     * @param array{company_id:int, slug:string, his:list<string>} $role
     * @param array{company_id:int, is_super_admin:int}|null $user
     * @return array<string, mixed>
     */
    private function holdingEvent(string $operation, array $holding, array $role, ?array $user): array
    {
        return [
            'company_id' => $role['company_id'],
            'action' => $operation === 'grant' ? self::ACTION_GRANTED : self::ACTION_REVOKED,
            'resource_type' => 'erp_user',
            'resource_id' => (string) $holding['user_id'],
            'payload' => [
                'operation' => $operation,
                'target_user_id' => $holding['user_id'],
                'target_user_company_id' => $user['company_id'] ?? null,
                'role_id' => $holding['role_id'],
                'role_slug' => $role['slug'],
                'permissions' => $role['his'],
                'outcome' => 'success',
            ],
        ];
    }

    /**
     * @param array{user_id:int, role_id:int, reason:string} $denial
     * @return array<string, mixed>|null
     */
    private function deniedEvent(array $denial): ?array
    {
        $role = $this->select('SELECT id, company_id, slug FROM rateb_roles WHERE id IN (%s)', [$denial['role_id']])[0] ?? null;
        $companyId = (int) ($role['company_id'] ?? 0);
        if ($role === null || $companyId < 1) {
            return null;
        }
        $user = $this->select('SELECT id, company_id FROM rateb_users WHERE id IN (%s)', [$denial['user_id']])[0] ?? null;
        $perms = $this->select(
            "SELECT p.slug FROM rateb_role_permissions rp JOIN rateb_permissions p ON p.id = rp.permission_id
             WHERE rp.role_id IN (%s) AND p.slug LIKE 'his.%%' ORDER BY p.slug",
            [$denial['role_id']]
        );

        return [
            'company_id' => $companyId,
            'action' => self::ACTION_DENIED,
            'resource_type' => 'erp_user',
            'resource_id' => (string) $denial['user_id'],
            'payload' => [
                'operation' => 'grant',
                'target_user_id' => $denial['user_id'],
                'target_user_company_id' => $user !== null ? (int) ($user['company_id'] ?? 0) : null,
                'role_id' => $denial['role_id'],
                'role_slug' => (string) $role['slug'],
                'permissions' => array_map(static fn (array $r): string => (string) $r['slug'], $perms),
                'outcome' => 'denied',
                'reason' => $denial['reason'],
            ],
        ];
    }

    /** HIS permissions must never sit on a global role or a bulk-seeded role. */
    private function assertNoForbiddenHolders(array $after): void
    {
        foreach ($after['roles'] as $role) {
            if ($role['his'] === []) {
                continue;
            }
            if ($role['company_id'] < 1) {
                throw new HisAuditFailure('his_permissions_on_global_role');
            }
            if (in_array($role['slug'], self::BULK_ROLE_SLUGS, true)) {
                throw new HisAuditFailure('his_permissions_on_bulk_role');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return list<array{company_id:int, chain_seq:int}>
     */
    private function append(array $events, string $source): array
    {
        $actor = $this->actorId();
        $channel = PHP_SAPI === 'cli' ? 'cli' : 'web';
        $ip = $channel === 'web' ? substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) : null;
        $agent = $channel === 'web' ? substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) : null;
        $occurredAt = gmdate('Y-m-d\TH:i:s\Z');

        try {
            $audit = self::$auditFactory !== null ? (self::$auditFactory)() : SensitiveAuditService::forHis();
        } catch (Throwable $e) {
            throw $e instanceof HisAuditFailure ? $e : new HisAuditFailure('sensitive_audit_unavailable', 0, $e);
        }

        $appended = [];
        foreach ($events as $event) {
            if ((int) $event['company_id'] < 1) {
                throw new HisAuditFailure('his_permissions_on_global_role');
            }
            $payload = $event['payload'] + [
                'actor_user_id' => $actor,
                'company_id' => (int) $event['company_id'],
                'source' => $source,
                'channel' => $channel,
                'occurred_at' => $occurredAt,
            ];
            $entry = $audit->append(
                (int) $event['company_id'],
                $actor,
                (string) $event['action'],
                (string) $event['resource_type'],
                (string) $event['resource_id'],
                null,
                'sensitive',
                $payload,
                $ip !== '' ? $ip : null,
                $agent !== '' ? $agent : null
            );
            $appended[] = ['company_id' => (int) $event['company_id'], 'chain_seq' => (int) $entry['chain_seq']];
        }

        return $appended;
    }

    /** @param list<array{company_id:int, chain_seq:int}> $appended */
    private function compensate(array $appended, string $source, Throwable $cause): void
    {
        $byCompany = [];
        foreach ($appended as $entry) {
            $byCompany[$entry['company_id']][] = $entry['chain_seq'];
        }
        try {
            $audit = self::$auditFactory !== null ? (self::$auditFactory)() : SensitiveAuditService::forHis();
            foreach ($byCompany as $companyId => $seqs) {
                $audit->append($companyId, $this->actorId(), self::ACTION_ABORTED, 'erp_rbac', null, null, 'sensitive', [
                    'operation' => 'abort',
                    'superseded_chain_seqs' => $seqs,
                    'outcome' => 'failure',
                    'reason' => 'erp_commit_failed',
                    'source' => $source,
                    'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
                ]);
            }
        } catch (Throwable $e) {
            error_log('HIS role audit compensation failed after ERP commit error: ' . $cause->getMessage() . ' / ' . $e->getMessage());
        }
    }

    private function actorId(): ?int
    {
        if (self::$actorResolver !== null) {
            $id = (self::$actorResolver)();

            return $id !== null && (int) $id > 0 ? (int) $id : null;
        }
        if (PHP_SAPI === 'cli' || !class_exists(\Rateb\App\Core\Auth::class)) {
            return null;
        }
        try {
            $user = \Rateb\App\Core\Auth::user();
        } catch (Throwable) {
            return null;
        }
        $id = (int) ($user['id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function select(string $sqlWithPlaceholder, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->erp->prepare(sprintf($sqlWithPlaceholder, $marks));
        $stmt->execute(array_values($ids));

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
