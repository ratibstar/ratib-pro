<?php
declare(strict_types=1);

namespace Rateb\App\His;

use PDO;
use RuntimeException;

/**
 * Production HIS migration identity and privilege checks.
 * Prints no credential values. Never falls back to root, DBA, or the application account.
 */
final class HisMigrationGuard
{
    public const REQUIRED_MIGRATOR = 'admin_rateb_his_mig';
    public const APPLICATION_USER = 'admin_rateb_his_app';

    /** @return list<string> */
    public static function inspect(PDO $pdo): array
    {
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($database !== HisDatabase::REQUIRED_NAME) {
            throw new RuntimeException('his_migration_target_mismatch');
        }
        if (HisDatabase::isForbiddenName($database)) {
            throw new RuntimeException('his_migration_target_forbidden');
        }

        $current = (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        $account = self::accountName($current);
        if ($account === '' || $account === 'root' || $account === self::APPLICATION_USER) {
            throw new RuntimeException('his_migrator_identity_rejected');
        }
        $requireDedicated = getenv('RATEB_HIS_MIGRATE_REQUIRE_DEDICATED_ACCOUNT') === '1'
            || in_array(strtolower(trim((string) (getenv('RATEB_ENV') ?: getenv('APP_ENV') ?: ''))), ['production'], true);
        if ($requireDedicated && $account !== self::REQUIRED_MIGRATOR) {
            throw new RuntimeException('his_migrator_identity_mismatch');
        }

        $configured = trim((string) getenv('RATEB_HIS_MIGRATOR_USER'));
        if ($requireDedicated && $configured !== '' && $configured !== self::REQUIRED_MIGRATOR) {
            throw new RuntimeException('his_migrator_identity_mismatch');
        }
        if ($configured !== '' && self::accountName($configured) !== $account && $configured !== $account) {
            throw new RuntimeException('his_migrator_identity_mismatch');
        }
        $appUser = trim((string) (getenv('RATEB_HIS_DB_USER') ?: ''));
        if ($appUser !== '' && ($appUser === $configured || $appUser === $account)) {
            throw new RuntimeException('his_migrator_matches_application_user');
        }

        $grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        self::assertGrants(array_map('strval', $grants));

        return [
            'HIS migration database: ' . $database,
            'HIS migrator account: ' . $account,
            'HIS migrator identity: match',
            'HIS migrator ERP grants: none',
        ];
    }

    /**
     * Inspect GRANT ... ON <scope> only. The TO clause holds the account name and must
     * not be treated as a database grant. admin_rateb_his_mig contains admin_rateb.
     *
     * @param list<string> $grants
     */
    public static function assertGrants(array $grants): void
    {
        $hasHisSchema = false;
        $privileges = [];
        foreach ($grants as $grant) {
            $grant = (string) $grant;
            $scope = self::grantScope($grant);
            $rowPrivileges = self::grantPrivileges($grant);
            if ($scope === '' || $rowPrivileges === []) {
                continue;
            }
            if (preg_match('/^\*\.\*$/', $scope) === 1) {
                throw new RuntimeException('his_migrator_privilege_too_broad');
            }
            if (preg_match('/admin_rateb|admin_control_panel/i', $scope) === 1) {
                throw new RuntimeException('his_migrator_erp_privilege_forbidden');
            }
            if (preg_match('/^`?admin_his`?\./i', $scope) === 1) {
                $hasHisSchema = true;
                foreach (self::grantPrivileges($grant) as $privilege) {
                    $privileges[$privilege] = true;
                }
            }
        }
        if (!$hasHisSchema) {
            throw new RuntimeException('his_migrator_privilege_insufficient');
        }
        if (isset($privileges['ALL PRIVILEGES'])) {
            return;
        }
        foreach (['CREATE', 'ALTER', 'INDEX', 'SELECT', 'INSERT', 'UPDATE', 'TRIGGER'] as $needed) {
            if (!isset($privileges[$needed])) {
                throw new RuntimeException('his_migrator_privilege_insufficient');
            }
        }
        foreach (['SUPER', 'FILE', 'SHUTDOWN', 'GRANT OPTION', 'CREATE USER'] as $forbidden) {
            if (isset($privileges[$forbidden])) {
                throw new RuntimeException('his_migrator_privilege_too_broad');
            }
        }
    }

    public static function grantScope(string $grant): string
    {
        if (preg_match('/\sON\s+(.+?)\s+TO\s+/i', $grant, $match) !== 1) {
            return '';
        }

        $scope = trim(str_replace('`', '', $match[1]));

        // MariaDB SHOW GRANTS escapes "_" and "%" because GRANT treats them as wildcards.
        // Production admin_his is therefore reported as admin\_his, which must still match.
        return preg_replace_callback(
            '/\\\\(.)/s',
            static fn (array $escaped): string => $escaped[1],
            $scope
        ) ?? $scope;
    }

    /** @return list<string> */
    public static function grantPrivileges(string $grant): array
    {
        if (preg_match('/^GRANT\s+(.+?)\s+ON\s+/i', $grant, $match) !== 1) {
            return [];
        }
        $out = [];
        foreach (explode(',', $match[1]) as $privilege) {
            $privilege = strtoupper(trim($privilege));
            if ($privilege !== '' && $privilege !== 'USAGE') {
                $out[] = $privilege;
            }
        }

        return $out;
    }

    public static function accountName(string $currentUser): string
    {
        $currentUser = trim($currentUser);
        if ($currentUser === '') {
            return '';
        }
        $parts = explode('@', $currentUser, 2);

        return strtolower(trim($parts[0], " `'\""));
    }
}
