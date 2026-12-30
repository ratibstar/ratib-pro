<?php
declare(strict_types=1);

/**
 * HIS probe operational table count.
 * Uses a local admin_his database and a limited application account.
 * Does not touch production, and does not grant the application account
 * SELECT on his_schema_migrations.
 */

$root = dirname(__DIR__, 2);
require_once $root . '/app/His/HisDatabase.php';

use Rateb\App\His\HisDatabase;

$failed = 0;
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (string) (getenv('HIS_TEST_DB_PORT') ?: '3306');
$adminUser = (string) (getenv('HIS_TEST_GRANT_ADMIN_USER') ?: (getenv('HIS_TEST_DB_USER') ?: 'rateb'));
$adminPass = getenv('HIS_TEST_GRANT_ADMIN_PASS');
if ($adminPass === false) {
    $adminPass = getenv('HIS_TEST_DB_PASS');
}
$adminPass = $adminPass !== false ? (string) $adminPass : 'rateb';

$appUser = 'rateb_his_probe_app';
$appPass = 'rateb_his_probe_app';
$appHost = '127.0.0.1';
$createdHisDb = false;
$createdTables = false;
$createdUser = false;
$grantor = null;

$saved = [];
foreach (['RATEB_HIS_DB_NAME', 'RATEB_HIS_DB_HOST', 'RATEB_HIS_DB_PORT', 'RATEB_HIS_DB_USER', 'RATEB_HIS_DB_PASS', 'RATEB_ERP_DB_NAME'] as $key) {
    $saved[$key] = getenv($key);
}

$restoreEnv = static function () use ($saved): void {
    foreach ($saved as $key => $value) {
        if ($value === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $value);
        }
    }
    HisDatabase::disconnect();
};

$connectGrantor = static function () use ($host, $port, $adminUser, $adminPass): PDO {
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    $candidates = [];
    try {
        $candidates[] = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $adminUser, $adminPass, $options);
    } catch (Throwable $e) {
    }
    $socket = '/run/mysqld/mysqld.sock';
    if (is_readable($socket)) {
        try {
            $candidates[] = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', $options);
        } catch (Throwable $e) {
        }
    }
    foreach ($candidates as $candidate) {
        try {
            $candidate->query('SELECT 1 FROM mysql.user LIMIT 1');
            return $candidate;
        } catch (Throwable $e) {
        }
    }
    if ($candidates !== []) {
        return $candidates[0];
    }
    throw new RuntimeException('no local grantor connection is available');
};

try {
    if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new RuntimeException('probe table-count tests refuse a non-local database host');
    }

    putenv('RATEB_HIS_DB_NAME=admin_rateb-erp');
    putenv('RATEB_HIS_DB_USER=his_explicit_user');
    putenv('RATEB_HIS_DB_PASS=his_explicit_secret');
    HisDatabase::disconnect();
    $wrong = HisDatabase::probe();
    $assert(($wrong['connected'] ?? true) === false, 'wrong database configuration stays disconnected');
    $assert(($wrong['blocked_reason'] ?? '') === 'his_db_name_invalid', 'wrong database configuration is rejected');
    $assert(($wrong['table_count'] ?? null) === null, 'wrong database configuration does not report a table count');

    $grantor = $connectGrantor();
    $seenHost = (string) $grantor->query('SELECT SUBSTRING_INDEX(USER(), "@", -1)')->fetchColumn();
    if ($seenHost !== '') {
        $appHost = $seenHost;
    }
    $hisExists = (int) $grantor->query("SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'admin_his'")->fetchColumn() === 1;
    if ($hisExists) {
        $existing = (int) $grantor->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'admin_his'")->fetchColumn();
        if ($existing !== 0) {
            throw new RuntimeException('Refusing probe table-count test: local admin_his is not empty');
        }
    } else {
        $grantor->exec('CREATE DATABASE `admin_his` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $createdHisDb = true;
    }

    foreach (array_merge(HisDatabase::OPERATIONAL_TABLES, ['his_schema_migrations']) as $table) {
        $grantor->exec('CREATE TABLE `admin_his`.`' . $table . '` (id INT NOT NULL PRIMARY KEY)');
    }
    $createdTables = true;

    $grantor->exec("DROP USER IF EXISTS '{$appUser}'@'{$appHost}'");
    $grantor->exec("CREATE USER '{$appUser}'@'{$appHost}' IDENTIFIED BY " . $grantor->quote($appPass));
    $createdUser = true;
    foreach (HisDatabase::OPERATIONAL_TABLES as $table) {
        $grantSql = "GRANT SELECT ON `admin_his`.`{$table}` TO '{$appUser}'@'{$appHost}'";
        try {
            $grantor->exec($grantSql);
        } catch (Throwable $e) {
            if (!str_contains($e->getMessage(), 'GRANT command denied')) {
                throw $e;
            }
            $output = [];
            $code = 1;
            exec('sudo -n mysql -e ' . escapeshellarg($grantSql), $output, $code);
            if ($code !== 0) {
                throw $e;
            }
        }
    }

    $visibleToApp = $grantor->query(
        "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'admin_his'"
    )->fetchColumn();
    $operationalTarget = count(HisDatabase::OPERATIONAL_TABLES);
    $assert((int) $visibleToApp === $operationalTarget + 1, 'grantor sees every admin_his table, including the migration ledger');

    $app = new PDO(
        'mysql:host=' . $host . ';port=' . $port . ';dbname=admin_his;charset=utf8mb4',
        $appUser,
        $appPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $appVisible = $app->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    sort($appVisible);
    $expectedVisible = HisDatabase::OPERATIONAL_TABLES;
    sort($expectedVisible);
    $assert($appVisible === $expectedVisible, 'application account sees the operational tables and not the migration ledger');

    $ledgerDenied = false;
    try {
        $app->query('SELECT COUNT(*) FROM his_schema_migrations');
    } catch (Throwable $e) {
        $ledgerDenied = true;
    }
    $assert($ledgerDenied, 'application account has no SELECT privilege on his_schema_migrations');

    $erpName = HisDatabase::erpDatabaseName();
    $erpDenied = false;
    try {
        new PDO(
            'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpName . ';charset=utf8mb4',
            $appUser,
            $appPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    } catch (Throwable $e) {
        $erpDenied = true;
    }
    $assert($erpDenied, 'ERP database remains inaccessible to the HIS application account');

    putenv('RATEB_HIS_DB_NAME=admin_his');
    putenv('RATEB_HIS_DB_HOST=' . $host);
    putenv('RATEB_HIS_DB_PORT=' . $port);
    putenv('RATEB_HIS_DB_USER=' . $appUser);
    putenv('RATEB_HIS_DB_PASS=' . $appPass);
    HisDatabase::disconnect();
    $healthy = HisDatabase::probe();
    $assert(($healthy['connected'] ?? false) === true, 'healthy HIS connection is reported connected');
    $assert(($healthy['verified_name'] ?? '') === 'admin_his', 'healthy probe verifies admin_his');
    $assert(($healthy['table_count'] ?? null) === $operationalTarget, 'healthy connection reports every operational table');
    $assert(($healthy['operational_table_target'] ?? null) === $operationalTarget, 'operational table target matches the operational table list');
    $assert(($healthy['operational_tables_complete'] ?? false) === true, 'healthy connection reports the operational tables complete');
    $assert(($healthy['blocked_reason'] ?? null) === null, 'missing ledger visibility does not block the probe');
    $assert(($healthy['erp_database'] ?? '') !== 'admin_his', 'probe keeps the ERP database name separate');

    $grantor->exec('DROP TABLE `admin_his`.`his_org_units`');
    HisDatabase::disconnect();
    $missing = HisDatabase::probe();
    $assert(($missing['connected'] ?? false) === true, 'missing operational table does not masquerade as a connection failure');
    $assert(($missing['verified_name'] ?? '') === 'admin_his', 'missing operational table still verifies admin_his');
    $assert(($missing['table_count'] ?? null) === $operationalTarget - 1, 'missing operational table is detected against the operational table list');
    $assert(($missing['operational_tables_complete'] ?? true) === false, 'missing operational table is reported incomplete');
} catch (Throwable $e) {
    $assert(false, 'probe table-count setup: ' . $e->getMessage());
} finally {
    HisDatabase::disconnect();
    if ($grantor instanceof PDO) {
        if ($createdUser) {
            try {
                $grantor->exec("DROP USER IF EXISTS '{$appUser}'@'{$appHost}'");
            } catch (Throwable $e) {
            }
        }
        if ($createdHisDb) {
            try {
                $grantor->exec('DROP DATABASE IF EXISTS `admin_his`');
            } catch (Throwable $e) {
            }
        } elseif ($createdTables) {
            foreach (array_merge(HisDatabase::OPERATIONAL_TABLES, ['his_schema_migrations']) as $table) {
                try {
                    $grantor->exec('DROP TABLE IF EXISTS `admin_his`.`' . $table . '`');
                } catch (Throwable $e) {
                }
            }
        }
    }
    $restoreEnv();
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
