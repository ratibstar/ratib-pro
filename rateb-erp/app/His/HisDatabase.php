<?php
declare(strict_types=1);

namespace Rateb\App\His;

use PDO;
use PDOException;

/**
 * Separate HIS database connection.
 * Uses only explicit HIS credentials and connects only to admin_his.
 * Never falls back to ERP database credentials.
 * Does not create tables or run migrations.
 */
final class HisDatabase
{
    public const REQUIRED_NAME = 'admin_his';

    /** @deprecated Use REQUIRED_NAME. Kept so existing callers still see the HIS database name. */
    public const DEFAULT_NAME = self::REQUIRED_NAME;

    /** @var list<string> */
    private const FORBIDDEN_NAMES = [
        'admin_rateb-erp',
        'admin_rateb_erp',
        'admin_rateb_dev',
        'admin_rateb',
        'admin_control_panel_db',
    ];

    /**
     * Operational foundation tables the HIS application account is granted.
     * his_schema_migrations is the migration ledger and is intentionally excluded:
     * the application account has no SELECT privilege on it.
     *
     * @var list<string>
     */
    public const OPERATIONAL_TABLES = [
        'his_audit_chain_heads',
        'his_charges',
        'his_encounters',
        'his_foundation_files',
        'his_master_data',
        'his_mrn_sequences',
        'his_org_units',
        'his_patients',
        'his_practitioner_facilities',
        'his_practitioner_units',
        'his_practitioners',
        'his_price_list',
        'his_sensitive_audit_log',
        'his_service_catalog',
        'his_user_unit_assignments',
    ];

    private static ?PDO $pdo = null;

    private static ?string $lastError = null;

    public static function databaseName(): string
    {
        return self::configuredValue('RATEB_HIS_DB_NAME');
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

    public static function isRequiredName(string $name): bool
    {
        return $name === self::REQUIRED_NAME;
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
     *   operational_table_target:int,
     *   operational_tables_complete:?bool,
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
            'operational_table_target' => count(self::OPERATIONAL_TABLES),
            'operational_tables_complete' => null,
            'blocked_reason' => null,
        ];

        $configError = self::applicationConfigError();
        if ($configError !== null) {
            $result['blocked_reason'] = $configError;
            self::$lastError = $configError;
            return $result;
        }

        try {
            $pdo = self::connection();
            $verified = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            $placeholders = implode(', ', array_fill(0, count(self::OPERATIONAL_TABLES), '?'));
            $countStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = ?
                   AND TABLE_TYPE = ?
                   AND TABLE_NAME IN (' . $placeholders . ')'
            );
            $countStmt->execute(array_merge([$verified, 'BASE TABLE'], self::OPERATIONAL_TABLES));
            $tableCount = (int) $countStmt->fetchColumn();
            $result['connected'] = $verified === self::REQUIRED_NAME;
            $result['verified_name'] = $verified;
            $result['table_count'] = $tableCount;
            $result['operational_tables_complete'] = $tableCount === count(self::OPERATIONAL_TABLES);
            if (!$result['connected']) {
                $result['blocked_reason'] = 'connected_name_mismatch';
            }
        } catch (PDOException $e) {
            $reason = self::safeReason($e->getMessage());
            self::$lastError = $reason;
            $result['blocked_reason'] = $reason;
        }

        return $result;
    }

    public static function connection(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        self::assertApplicationConfig();
        [$host, $port, $user, $pass] = self::applicationCredentials();
        self::$pdo = self::open(self::REQUIRED_NAME, $host, $port, $user, $pass);

        return self::$pdo;
    }

    /**
     * Schema-owner connection for bin/his-migrate.php only.
     * Uses RATEB_HIS_MIGRATOR_USER / RATEB_HIS_MIGRATOR_PASS from the operator's process
     * environment. The dotenv bridge never loads them. Missing migrator credentials fail
     * closed and never fall back to the HIS application account or ERP credentials.
     */
    public static function migratorConnection(): PDO
    {
        $nameError = self::databaseNameError();
        if ($nameError !== null) {
            throw new PDOException($nameError);
        }

        $migratorUser = self::processValue('RATEB_HIS_MIGRATOR_USER');
        if ($migratorUser === '') {
            throw new PDOException('his_migrator_user_required');
        }
        $appUser = self::configuredValue('RATEB_HIS_DB_USER');
        if ($appUser !== '' && $migratorUser === $appUser) {
            throw new PDOException('his_migrator_matches_application_user');
        }
        $migratorPass = self::processValue('RATEB_HIS_MIGRATOR_PASS');
        if ($migratorPass === '') {
            throw new PDOException('his_migrator_password_required');
        }

        [$host, $port] = self::hostAndPort();

        return self::open(self::REQUIRED_NAME, $host, $port, $migratorUser, $migratorPass);
    }

    /**
     * Presence check for the operator shell. Reports no credential values.
     *
     * @return array{
     *   database_name_ok:bool,
     *   application_user_present:bool,
     *   migrator_user_present:bool,
     *   migrator_password_present:bool,
     *   migrator_matches_application_user:bool,
     *   ready:bool,
     *   blocked_reason:?string
     * }
     */
    public static function migratorPreflight(): array
    {
        $nameError = self::databaseNameError();
        $appUser = self::configuredValue('RATEB_HIS_DB_USER');
        $migratorUser = self::processValue('RATEB_HIS_MIGRATOR_USER');
        $migratorPass = self::processValue('RATEB_HIS_MIGRATOR_PASS');
        $matches = $appUser !== '' && $migratorUser !== '' && $migratorUser === $appUser;

        $reason = $nameError;
        if ($reason === null && $migratorUser === '') {
            $reason = 'his_migrator_user_required';
        }
        if ($reason === null && $matches) {
            $reason = 'his_migrator_matches_application_user';
        }
        if ($reason === null && $migratorPass === '') {
            $reason = 'his_migrator_password_required';
        }

        return [
            'database_name_ok' => $nameError === null,
            'application_user_present' => $appUser !== '',
            'migrator_user_present' => $migratorUser !== '',
            'migrator_password_present' => $migratorPass !== '',
            'migrator_matches_application_user' => $matches,
            'ready' => $reason === null,
            'blocked_reason' => $reason,
        ];
    }

    public static function disconnect(): void
    {
        self::$pdo = null;
    }

    public static function lastError(): ?string
    {
        return self::$lastError;
    }

    private static function assertApplicationConfig(): void
    {
        $error = self::applicationConfigError();
        if ($error !== null) {
            self::$lastError = $error;
            throw new PDOException($error);
        }
    }

    private static function applicationConfigError(): ?string
    {
        $nameError = self::databaseNameError();
        if ($nameError !== null) {
            return $nameError;
        }
        if (self::configuredValue('RATEB_HIS_DB_USER') === '') {
            return 'his_db_user_required';
        }
        if (self::configuredValue('RATEB_HIS_DB_PASS') === '') {
            return 'his_db_password_required';
        }

        return null;
    }

    private static function databaseNameError(): ?string
    {
        $name = self::databaseName();
        if ($name === '') {
            return 'his_db_name_required';
        }
        if (!self::isRequiredName($name) || self::isForbiddenName($name) || strcasecmp($name, self::erpDatabaseName()) === 0) {
            return 'his_db_name_invalid';
        }

        return null;
    }

    /** @return array{0:string,1:int,2:string,3:string} */
    private static function applicationCredentials(): array
    {
        [$host, $port] = self::hostAndPort();

        return [
            $host,
            $port,
            self::configuredValue('RATEB_HIS_DB_USER'),
            self::configuredValue('RATEB_HIS_DB_PASS'),
        ];
    }

    /** @return array{0:string,1:int} */
    private static function hostAndPort(): array
    {
        $host = self::configuredValue('RATEB_HIS_DB_HOST');
        if ($host === '') {
            $host = defined('RATEB_DB_HOST') ? (string) RATEB_DB_HOST : self::configuredValue('DB_HOST');
        }
        if ($host === '') {
            $host = '127.0.0.1';
        }

        $portRaw = self::configuredValue('RATEB_HIS_DB_PORT');
        $port = $portRaw !== '' ? (int) $portRaw : (defined('RATEB_DB_PORT') ? (int) RATEB_DB_PORT : 3306);

        return [$host, $port > 0 ? $port : 3306];
    }

    private static function open(string $name, string $host, int $port, string $user, string $pass): PDO
    {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name),
            $user,
            $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $verified = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($verified !== self::REQUIRED_NAME) {
            throw new PDOException('connected_name_mismatch');
        }

        return $pdo;
    }

    private static function configuredValue(string $key): string
    {
        if (defined($key) && trim((string) constant($key)) !== '') {
            return trim((string) constant($key));
        }

        return self::processValue($key);
    }

    private static function processValue(string $key): string
    {
        $value = getenv($key);

        return ($value !== false && trim((string) $value) !== '') ? trim((string) $value) : '';
    }

    private static function safeReason(string $message): string
    {
        $allowed = [
            'his_db_name_required',
            'his_db_name_invalid',
            'his_db_user_required',
            'his_db_password_required',
            'his_migrator_user_required',
            'his_migrator_password_required',
            'his_migrator_matches_application_user',
            'connected_name_mismatch',
        ];

        return in_array($message, $allowed, true) ? $message : 'connection_failed';
    }
}
