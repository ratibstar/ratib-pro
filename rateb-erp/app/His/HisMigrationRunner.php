<?php
declare(strict_types=1);

namespace Rateb\App\His;

use PDO;
use RuntimeException;

/**
 * Versioned migrations for the HIS database only (admin_his by default).
 *
 * Migration files live in rateb-erp/migrations-his/NNNN_name.php and return
 * ['description' => string, 'statements' => list<string>]. Each file is applied once and
 * recorded with its checksum in his_schema_migrations inside the HIS database.
 * The runner refuses any connection whose current database is not the expected HIS
 * database, is an ERP/platform database, or equals the configured ERP database.
 */
final class HisMigrationRunner
{
    public const LEDGER_TABLE = 'his_schema_migrations';

    public function __construct(
        private PDO $pdo,
        private string $expectedDatabase,
        private string $erpDatabase,
        private string $directory
    ) {
    }

    public static function defaultDirectory(): string
    {
        return dirname(__DIR__, 2) . '/migrations-his';
    }

    public function assertTarget(): string
    {
        $expected = trim($this->expectedDatabase);
        if ($expected === '' || HisDatabase::isForbiddenName($expected) || strcasecmp($expected, trim($this->erpDatabase)) === 0) {
            throw new RuntimeException('his_migration_target_forbidden');
        }
        $actual = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($actual !== $expected) {
            throw new RuntimeException('his_migration_target_mismatch');
        }
        if (HisDatabase::isForbiddenName($actual) || strcasecmp($actual, trim($this->erpDatabase)) === 0) {
            throw new RuntimeException('his_migration_target_forbidden');
        }

        return $actual;
    }

    /** @return list<string> Migration file basenames in apply order. */
    public function available(): array
    {
        $files = glob(rtrim($this->directory, '/') . '/*.php') ?: [];
        $names = [];
        foreach ($files as $file) {
            $base = basename($file);
            if (preg_match('/^\d{4}_[a-z0-9_]+\.php$/', $base)) {
                $names[] = $base;
            }
        }
        sort($names, SORT_STRING);

        return $names;
    }

    /** @return list<string> */
    public function pending(): array
    {
        $this->assertTarget();
        $applied = $this->appliedChecksums();
        $pending = [];
        foreach ($this->available() as $name) {
            $checksum = $this->checksum($name);
            if (isset($applied[$name])) {
                if (!hash_equals($applied[$name], $checksum)) {
                    throw new RuntimeException('his_migration_checksum_mismatch: ' . $name);
                }
                continue;
            }
            $pending[] = $name;
        }

        return $pending;
    }

    /** @return list<string> Log lines. */
    public function run(bool $dryRun = false): array
    {
        $database = $this->assertTarget();
        $log = ['HIS migration target: ' . $database];
        $this->assertNoUnmanagedTables();
        if (!$dryRun) {
            $this->ensureLedger();
        }
        $pending = $this->pending();
        if ($pending === []) {
            $log[] = 'Nothing to apply.';
            return $log;
        }
        foreach ($pending as $name) {
            if ($dryRun) {
                $log[] = 'Pending: ' . $name;
                continue;
            }
            $migration = $this->load($name);
            foreach ($migration['statements'] as $sql) {
                $this->pdo->exec($sql);
            }
            $record = $this->pdo->prepare(
                'INSERT INTO ' . self::LEDGER_TABLE . ' (version, checksum, description) VALUES (:v, :c, :d)'
            );
            $record->execute(['v' => $name, 'c' => $this->checksum($name), 'd' => $migration['description']]);
            $log[] = 'Applied: ' . $name;
        }

        return $log;
    }

    /** @return array<string, string> */
    private function appliedChecksums(): array
    {
        $exists = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
        );
        $exists->execute(['t' => self::LEDGER_TABLE]);
        if ((int) $exists->fetchColumn() === 0) {
            return [];
        }
        $rows = $this->pdo->query('SELECT version, checksum FROM ' . self::LEDGER_TABLE)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['version']] = (string) $row['checksum'];
        }

        return $out;
    }

    /**
     * Migrations use CREATE TABLE IF NOT EXISTS, so tables created outside this runner would be
     * kept with whatever shape they have. A database without a ledger must therefore be empty.
     */
    private function assertNoUnmanagedTables(): void
    {
        if ($this->appliedChecksums() !== []) {
            return;
        }
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME <> :ledger'
        );
        $stmt->execute(['ledger' => self::LEDGER_TABLE]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new RuntimeException('his_migration_target_not_empty');
        }
    }

    private function ensureLedger(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . self::LEDGER_TABLE . ' (
                version VARCHAR(190) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                description VARCHAR(255) NULL,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function checksum(string $name): string
    {
        $hash = hash_file('sha256', rtrim($this->directory, '/') . '/' . $name);
        if ($hash === false) {
            throw new RuntimeException('his_migration_unreadable: ' . $name);
        }

        return $hash;
    }

    /** @return array{description:string, statements:list<string>} */
    private function load(string $name): array
    {
        $migration = require rtrim($this->directory, '/') . '/' . $name;
        if (!is_array($migration) || !isset($migration['statements']) || !is_array($migration['statements'])) {
            throw new RuntimeException('his_migration_invalid: ' . $name);
        }
        $statements = [];
        foreach ($migration['statements'] as $sql) {
            if (!is_string($sql) || trim($sql) === '') {
                throw new RuntimeException('his_migration_invalid_statement: ' . $name);
            }
            if (preg_match('/admin_rateb|REFERENCES\s+`?rateb_|REFERENCES\s+`?[A-Za-z0-9_\-]+`?\s*\./i', $sql)) {
                throw new RuntimeException('his_migration_cross_database_reference: ' . $name);
            }
            $statements[] = $sql;
        }

        return ['description' => (string) ($migration['description'] ?? ''), 'statements' => $statements];
    }
}
