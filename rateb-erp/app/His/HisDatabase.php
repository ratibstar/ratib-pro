<?php
declare(strict_types=1);

namespace Rateb\App\His;

use PDO;
use PDOException;

/**
 * Separate HIS database connection.
 * Never reuses or replaces the ERP connection (admin_rateb-erp).
 * Does not create tables or run migrations.
 */
final class HisDatabase
{
    public const DEFAULT_NAME = 'admin_his';

    /** @var list<string> */
    private const FORBIDDEN_NAMES = [
        'admin_rateb-erp',
        'admin_rateb_erp',
        'admin_rateb_dev',
        'admin_rateb',
        'admin_control_panel_db',
    ];

    private static ?PDO $pdo = null;

    private static ?string $lastError = null;

    public static function databaseName(): string
    {
        $fromEnv = getenv('RATEB_HIS_DB_NAME');
        if ($fromEnv !== false && trim((string) $fromEnv) !== '') {
            return trim((string) $fromEnv);
        }
        if (defined('RATEB_HIS_DB_NAME') && trim((string) RATEB_HIS_DB_NAME) !== '') {
            return trim((string) RATEB_HIS_DB_NAME);
        }

        return self::DEFAULT_NAME;
    }

    public static function erpDatabaseName(): string
    {
        if (defined('RATEB_ERP_DB_NAME') && trim((string) RATEB_ERP_DB_NAME) !== '') {
            return trim((string) RATEB_ERP_DB_NAME);
        }
        if (defined('RATEB_DB_NAME') && trim((string) RATEB_DB_NAME) !== '') {
            return trim((string) RATEB_DB_NAME);
        }
        $fromEnv = getenv('RATEB_ERP_DB_NAME');
        if ($fromEnv !== false && trim((string) $fromEnv) !== '') {
            return trim((string) $fromEnv);
        }

        return 'admin_rateb-erp';
    }

    public static function isForbiddenName(string $name): bool
    {
        return in_array($name, self::FORBIDDEN_NAMES, true);
    }

    /**
     * Read-only probe. Returns status only — never credentials.
     *
     * @return array{
     *   configured_name:string,
     *   erp_database:string,
     *   connected:bool,
     *   verified_name:?string,
     *   table_count:?int,
     *   blocked_reason:?string
     * }
     */
    public static function probe(): array
    {
        $configured = self::databaseName();
        $erp = self::erpDatabaseName();
        $result = [
            'configured_name' => $configured,
            'erp_database' => $erp,
            'connected' => false,
            'verified_name' => null,
            'table_count' => null,
            'blocked_reason' => null,
        ];

        if (self::isForbiddenName($configured) || strcasecmp($configured, $erp) === 0) {
            $result['blocked_reason'] = 'his_db_must_not_be_erp';
            return $result;
        }

        try {
            $pdo = self::connection();
            $verified = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            $countStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema'
            );
            $countStmt->execute(['schema' => $verified]);
            $result['connected'] = $verified === $configured;
            $result['verified_name'] = $verified;
            $result['table_count'] = (int) $countStmt->fetchColumn();
            if (!$result['connected']) {
                $result['blocked_reason'] = 'connected_name_mismatch';
            }
        } catch (PDOException $e) {
            self::$lastError = 'connection_failed';
            $result['blocked_reason'] = 'connection_failed';
        }

        return $result;
    }

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $name = self::databaseName();
        if (self::isForbiddenName($name) || strcasecmp($name, self::erpDatabaseName()) === 0) {
            throw new PDOException('HIS database name is not allowed');
        }

        [$host, $port, $user, $pass] = self::credentials();
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
        self::$pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return self::$pdo;
    }

    /**
     * Schema-owner connection for bin/his-migrate.php only.
     * Uses RATEB_HIS_MIGRATOR_USER / RATEB_HIS_MIGRATOR_PASS from the operator's process
     * environment (the dotenv bridge never loads them) so the application account can stay
     * append-only. Falls back to the application credentials when no migrator is configured.
     */
    public static function migratorConnection(): PDO
    {
        $migratorUser = getenv('RATEB_HIS_MIGRATOR_USER');
        if ($migratorUser === false || trim($migratorUser) === '') {
            return self::connection();
        }
        $name = self::databaseName();
        if (self::isForbiddenName($name) || strcasecmp($name, self::erpDatabaseName()) === 0) {
            throw new PDOException('HIS database name is not allowed');
        }
        [$host, $port] = self::credentials();
        $migratorPass = getenv('RATEB_HIS_MIGRATOR_PASS');

        return new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name),
            trim($migratorUser),
            $migratorPass === false ? '' : $migratorPass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    public static function disconnect(): void
    {
        self::$pdo = null;
    }

    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    /** @return array{0:string,1:int,2:string,3:string} */
    private static function credentials(): array
    {
        $host = self::envOrDefined('RATEB_HIS_DB_HOST');
        if ($host === '') {
            $host = defined('RATEB_DB_HOST') ? (string) RATEB_DB_HOST : self::envOrDefined('DB_HOST');
        }
        if ($host === '') {
            $host = '127.0.0.1';
        }

        $portRaw = self::envOrDefined('RATEB_HIS_DB_PORT');
        $port = $portRaw !== '' ? (int) $portRaw : (defined('RATEB_DB_PORT') ? (int) RATEB_DB_PORT : 3306);

        $user = self::envOrDefined('RATEB_HIS_DB_USER');
        if ($user === '') {
            $user = defined('RATEB_DB_USER') ? (string) RATEB_DB_USER : self::envOrDefined('RATEB_ERP_DB_USER');
        }
        if ($user === '') {
            $user = self::envOrDefined('DB_USER');
        }

        $pass = self::envOrDefined('RATEB_HIS_DB_PASS');
        if ($pass === '') {
            $pass = defined('RATEB_DB_PASS') ? (string) RATEB_DB_PASS : self::envOrDefined('RATEB_ERP_DB_PASS');
        }
        if ($pass === '') {
            $pass = self::envOrDefined('DB_PASS');
        }

        return [$host, $port > 0 ? $port : 3306, $user, $pass];
    }

    private static function envOrDefined(string $key): string
    {
        if (defined($key) && trim((string) constant($key)) !== '') {
            return trim((string) constant($key));
        }
        $value = getenv($key);

        return ($value !== false && trim((string) $value) !== '') ? trim((string) $value) : '';
    }
}
