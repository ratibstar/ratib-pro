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

    public static function normalizeMigrationName(string $selected): string
    {
        $selected = trim($selected);
        if (preg_match('/^\d{4}$/', $selected) === 1) {
            $matches = [];
            foreach (glob(rtrim(self::defaultDirectory(), '/') . '/' . $selected . '_*.php') ?: [] as $file) {
                $base = basename($file);
                if (preg_match('/^\d{4}_[a-z0-9_]+\.php$/', $base) === 1) {
                    $matches[] = $base;
                }
            }
            if (count($matches) !== 1) {
                throw new RuntimeException('his_migration_selection_invalid');
            }

            return $matches[0];
        }
        if (preg_match('/^\d{4}_[a-z0-9_]+\.php$/', $selected) !== 1) {
            throw new RuntimeException('his_migration_selection_invalid');
        }

        return $selected;
    }

    /**
     * The selected file must be the next pending migration. Earlier files stay applied.
     * Later pending files are left untouched.
     */
    public function assertSelectedPending(string $selected): string
    {
        $selected = self::normalizeMigrationName($selected);
        if (!in_array($selected, $this->available(), true)) {
            throw new RuntimeException('his_migration_selection_unknown');
        }
        $pending = $this->pending();
        if ($pending === []) {
            throw new RuntimeException('his_migration_selection_not_pending');
        }
        if ($pending[0] !== $selected) {
            throw new RuntimeException('his_migration_selection_not_next');
        }

        return $selected;
    }

    /** @return list<string> Log lines. */
    public function run(bool $dryRun = false, ?string $only = null): array
    {
        $database = $this->assertTarget();
        $log = ['HIS migration target: ' . $database];
        $this->assertNoUnmanagedTables();
        $pending = $this->pending();
        if ($only !== null && trim($only) !== '') {
            $selected = $this->assertSelectedPending($only);
            $log[] = 'Selected: ' . $selected;
            $pending = [$selected];
        }
        if ($pending === []) {
            $log[] = 'Nothing to apply.';
            return $log;
        }
        $this->assertTriggerPrerequisites($pending);
        if (!$dryRun) {
            $this->ensureLedger();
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

    /** @return list<string> */
    public function verifyApplied(string $selected): array
    {
        $database = $this->assertTarget();
        $selected = self::normalizeMigrationName($selected);
        $applied = $this->appliedChecksums();
        if (!isset($applied[$selected])) {
            throw new RuntimeException('his_migration_ledger_missing: ' . $selected);
        }
        if (!hash_equals($applied[$selected], $this->checksum($selected))) {
            throw new RuntimeException('his_migration_checksum_mismatch: ' . $selected);
        }
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM ' . self::LEDGER_TABLE . ' WHERE version = :v');
        $count->execute(['v' => $selected]);
        if ((int) $count->fetchColumn() !== 1) {
            throw new RuntimeException('his_migration_ledger_duplicate: ' . $selected);
        }

        $log = [
            'HIS migration target: ' . $database,
            'Ledger: ' . $selected,
            'Checksum: match',
        ];
        if ($selected === '0005_his_specialized_unit_types.php') {
            $column = $this->pdo->query("SHOW COLUMNS FROM his_org_units LIKE 'unit_type'")->fetch(PDO::FETCH_ASSOC) ?: [];
            $type = strtolower((string) ($column['Type'] ?? ''));
            foreach (['clinic', 'unit', 'ward', 'laboratory', 'radiology', 'pharmacy', 'theatre', 'emergency'] as $needed) {
                if (!str_contains($type, "'" . $needed . "'")) {
                    throw new RuntimeException('his_migration_schema_mismatch: ' . $needed);
                }
            }
            $log[] = 'Schema: specialized unit types present';
        }
        if ($selected === '0006_his_service_catalog_price_list.php') {
            $this->assertTableIndexes('his_service_catalog', ['PRIMARY', 'uq_his_service_code', 'idx_his_service_list']);
            $this->assertTableIndexes('his_price_list', ['PRIMARY', 'uq_his_price', 'idx_his_price_facility']);
            $this->assertCheckConstraints('his_price_list', ['chk_his_price_branch', 'chk_his_price_currency']);
            $log[] = 'Schema: service catalog and price list present';
        }
        if ($selected === '0007_his_mpi_encounters.php') {
            $this->assertTableIndexes('his_mrn_sequences', ['PRIMARY']);
            $this->assertTableIndexes('his_patients', ['PRIMARY', 'uq_his_patient_mrn', 'uq_his_patient_national_id', 'uq_his_patient_iqama', 'uq_his_patient_passport', 'idx_his_patient_list', 'idx_his_patient_identity']);
            $this->assertTableIndexes('his_encounters', ['PRIMARY', 'idx_his_encounter_patient', 'idx_his_encounter_facility']);
            $this->assertCheckConstraints('his_encounters', ['chk_his_encounter_branch']);
            $log[] = 'Schema: master patient index and encounters present';
        }
        if ($selected === '0008_his_charge_capture.php') {
            $this->assertTableIndexes('his_charges', ['PRIMARY', 'idx_his_charge_encounter', 'idx_his_charge_facility']);
            $this->assertCheckConstraints('his_charges', ['chk_his_charge_branch', 'chk_his_charge_quantity', 'chk_his_charge_currency']);
            $log[] = 'Schema: cash charge capture present';
        }

        return $log;
    }

    /**
     * applied: ledger row and checksum match.
     * pending: selected file is the next migration and is not recorded yet.
     *
     * @return 'applied'|'pending'
     */
    public function selectionState(string $selected): string
    {
        $this->assertTarget();
        $selected = self::normalizeMigrationName($selected);
        if (!in_array($selected, $this->available(), true)) {
            throw new RuntimeException('his_migration_selection_unknown');
        }
        $applied = $this->appliedChecksums();
        if (isset($applied[$selected])) {
            if (!hash_equals($applied[$selected], $this->checksum($selected))) {
                throw new RuntimeException('his_migration_checksum_mismatch: ' . $selected);
            }

            return 'applied';
        }
        $this->assertSelectedPending($selected);

        return 'pending';
    }

    /** @param list<string> $needed */
    private function assertTableIndexes(string $table, array $needed): void
    {
        $exists = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
        );
        $exists->execute(['t' => $table]);
        if ((int) $exists->fetchColumn() !== 1) {
            throw new RuntimeException('his_migration_schema_mismatch: ' . $table);
        }
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t'
        );
        $stmt->execute(['t' => $table]);
        $present = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        foreach ($needed as $index) {
            if (!in_array($index, $present, true)) {
                throw new RuntimeException('his_migration_schema_mismatch: ' . $index);
            }
        }
    }

    /** @param list<string> $needed */
    private function assertCheckConstraints(string $table, array $needed): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND CONSTRAINT_TYPE = 'CHECK'"
        );
        $stmt->execute(['t' => $table]);
        $present = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        foreach ($needed as $constraint) {
            if (!in_array($constraint, $present, true)) {
                throw new RuntimeException('his_migration_schema_mismatch: ' . $constraint);
            }
        }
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
     * With binary logging on and log_bin_trust_function_creators=0, MariaDB/MySQL refuse
     * CREATE TRIGGER for accounts without SUPER (error 1419). Failing after the tables were
     * created would leave an unmanaged, half-built database, so check before any DDL runs.
     *
     * @param list<string> $pending
     */
    private function assertTriggerPrerequisites(array $pending): void
    {
        $needsTriggers = false;
        foreach ($pending as $name) {
            foreach ($this->load($name)['statements'] as $sql) {
                if (preg_match('/^\s*CREATE\s+(DEFINER\s*=\s*\S+\s+)?TRIGGER\b/i', (string) $sql)) {
                    $needsTriggers = true;
                    break 2;
                }
            }
        }
        if (!$needsTriggers) {
            return;
        }
        $vars = $this->pdo->query('SELECT @@GLOBAL.log_bin AS log_bin, @@GLOBAL.log_bin_trust_function_creators AS trust')->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int) ($vars['log_bin'] ?? 0) !== 1 || (int) ($vars['trust'] ?? 0) === 1) {
            return;
        }
        foreach ($this->pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN) ?: [] as $grant) {
            if (preg_match('/^GRANT\s+(ALL PRIVILEGES|.*\bSUPER\b).*\sON\s+\*\.\*\s/i', (string) $grant)) {
                return;
            }
        }
        throw new RuntimeException('his_migration_binlog_trigger_privilege: set log_bin_trust_function_creators=1 for this run');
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
