<?php
declare(strict_types=1);

/*
 * Real MySQL/MariaDB integration test for campaign approval-based billing
 * (app/campaign/approval-billing.php). It uses REAL InnoDB transactions, REAL
 * SELECT ... FOR UPDATE row locks, and REAL parallel connections (one PHP process per
 * worker). It never uses a mocked PDO and never touches production code paths other than
 * the functions under test.
 *
 * It never loads app/bootstrap.php, db(), or config/ai.local.php credentials. It connects only
 * to the database named in RATEB_TEST_DB_NAME and refuses to run unless that database is a
 * disposable local test database containing only tables this test created.
 *
 * It calls no provider, makes no payment, and spends no real credits: every balance is a
 * synthetic number in a throwaway database.
 *
 * SETUP (local or throwaway server only, never production):
 *   CREATE DATABASE rateb_approval_billing_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
 *
 * RUN (PowerShell):
 *   $env:RATEB_TEST_DB_HOST = '127.0.0.1'
 *   $env:RATEB_TEST_DB_PORT = '3399'
 *   $env:RATEB_TEST_DB_NAME = 'rateb_approval_billing_test'
 *   $env:RATEB_TEST_DB_USER = 'root'
 *   $env:RATEB_TEST_DB_PASS = ''
 *   $env:RATEB_TEST_DB_CONFIRM = 'rateb_approval_billing_test'
 *   php tests/integration/campaign-approval-billing-mysql.php
 *
 * CLEANUP:
 *   php tests/integration/campaign-approval-billing-mysql.php --cleanup
 *
 * Exit codes: 0 every check passed, 1 a check failed, 2 refused or incomplete (nothing proven).
 */

// Deterministic pricing and FX so expected point totals are exact (set BEFORE plans.php caches them).
putenv('RATEB_POINTS_IDEA=0');
putenv('RATEB_POINTS_STRATEGY_COPY=5');
putenv('RATEB_POINTS_IMAGE=10');
putenv('RATEB_POINTS_STORYBOARD=20');
putenv('RATEB_POINTS_VOICE_PER_MINUTE=5');
putenv('RATEB_POINTS_VIDEO_PER_5S=30');
putenv('RATEB_USD_TO_SAR=3.75');
putenv('RATEB_OPERATIONAL_COST_PER_POINT_SAR');
putenv('RATEB_COST_TEXT_CALL_USD');
foreach (['OPENAI', 'DEEPSEEK', 'SAWTAK', 'HAMSA'] as $providerEnv) {
    putenv('RATEB_PROVIDER_COST_' . $providerEnv . '_USD');
}

require_once __DIR__ . '/../../app/plans.php';
require_once __DIR__ . '/../../app/campaign/approval-billing.php';
require_once __DIR__ . '/../../migrations/campaign_approval_billing_schema.php';

const AB_MARKER = 'rateb_ab_integration_marker';
const AB_TABLES = [
    'campaign_financial_settlements', 'operational_accounting_entries', 'campaign_preview_expenses',
    'video_jobs', 'campaign_media', 'campaign_outputs', 'usage_events', 'campaigns',
    'plans', 'users', AB_MARKER,
];
const POINTS_FULL = 100; // strategy 5 + image 10 + storyboard 20 + voice 5 + video(10s) 60

function ab_refuse(string $why): never
{
    fwrite(STDERR, 'REFUSED: ' . $why . PHP_EOL);
    exit(2);
}

/** @return array{host:string,port:int,name:string,user:string,pass:string} */
function ab_settings(): array
{
    $name = (string) getenv('RATEB_TEST_DB_NAME');
    $host = (string) (getenv('RATEB_TEST_DB_HOST') ?: '127.0.0.1');
    if ($name === '') {
        ab_refuse('RATEB_TEST_DB_NAME is not set.');
    }
    if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) !== 1 || preg_match('/(^|_)test(_|$)/i', $name) !== 1) {
        ab_refuse('the database name must contain "test" as its own word, for example rateb_approval_billing_test.');
    }
    if ((string) getenv('RATEB_TEST_DB_CONFIRM') !== $name) {
        ab_refuse('set RATEB_TEST_DB_CONFIRM to the exact test database name to confirm it may be emptied.');
    }
    if (!in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true)) {
        ab_refuse('the test host must be local (127.0.0.1, localhost or ::1).');
    }
    $production = @include __DIR__ . '/../../config/database.php';
    if (is_array($production) && strcasecmp((string) ($production['database'] ?? ''), $name) === 0) {
        ab_refuse('the test database name matches the production database name in config/database.php.');
    }
    return [
        'host' => $host,
        'port' => (int) (getenv('RATEB_TEST_DB_PORT') ?: 3306),
        'name' => $name,
        'user' => (string) getenv('RATEB_TEST_DB_USER'),
        'pass' => (string) getenv('RATEB_TEST_DB_PASS'),
    ];
}

/** Same PDO options as app/bootstrap.php (native prepares, exceptions). */
function ab_connect(array $s): PDO
{
    $pdo = new PDO(
        "mysql:host={$s['host']};port={$s['port']};dbname={$s['name']};charset=utf8mb4",
        $s['user'],
        $s['pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== $s['name']) {
        ab_refuse('connected to a different database than RATEB_TEST_DB_NAME.');
    }
    return $pdo;
}

function ab_guard_tables(PDO $pdo): void
{
    $tables = array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $unexpected = array_diff($tables, AB_TABLES);
    if ($unexpected !== []) {
        ab_refuse('the test database contains tables this test did not create: ' . implode(', ', $unexpected) . '. Use an empty dedicated database.');
    }
    if ($tables !== [] && !in_array(AB_MARKER, $tables, true)) {
        ab_refuse('tables exist without the integration marker table, so they may hold real data.');
    }
}

function ab_drop(PDO $pdo): void
{
    foreach (AB_TABLES as $table) {
        $pdo->exec('DROP TABLE IF EXISTS ' . $table);
    }
}

/** Pre-migration base schema, mirroring app/schema.php (campaigns keeps the legacy ENUM status on purpose). */
function ab_create_base(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE ' . AB_MARKER . ' (created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO ' . AB_MARKER . ' () VALUES ()');
    // Signed INT on purpose: an over-debit bug must show as a NEGATIVE balance, not an error.
    $pdo->exec('CREATE TABLE users (id BIGINT UNSIGNED NOT NULL, credits_balance INT NOT NULL DEFAULT 0, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("CREATE TABLE plans (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, code VARCHAR(32) NOT NULL, name_ar VARCHAR(80) NOT NULL, name_en VARCHAR(80) NOT NULL,
        price_sar DECIMAL(10,2) NOT NULL DEFAULT 0, video_limit INT UNSIGNED NOT NULL DEFAULT 0, video_max_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        image_limit INT UNSIGNED NOT NULL DEFAULT 0, watermark TINYINT(1) NOT NULL DEFAULT 1, is_active TINYINT(1) NOT NULL DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (id), UNIQUE KEY code (code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("INSERT INTO plans (code, name_ar, name_en, price_sar, video_limit, video_max_seconds, image_limit, watermark, is_active, sort_order) VALUES ('starter', 'a', 'Starter', 79.00, 10, 10, 100, 0, 1, 2)");
    $pdo->exec("CREATE TABLE campaigns (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id BIGINT UNSIGNED NOT NULL, title VARCHAR(255) NOT NULL DEFAULT '',
        product_name VARCHAR(255) NOT NULL DEFAULT '', description MEDIUMTEXT NULL,
        status ENUM('draft','in_progress','ready','completed') NOT NULL DEFAULT 'draft',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY user_id (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE usage_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id BIGINT UNSIGNED NOT NULL, campaign_id BIGINT UNSIGNED NULL,
        operation VARCHAR(32) NOT NULL, units INT UNSIGNED NOT NULL DEFAULT 1, seconds INT UNSIGNED NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'reserved', cost_sar DECIMAL(10,4) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, idempotency_key VARCHAR(64) NULL,
        event_type VARCHAR(32) NULL, credits_deducted INT NOT NULL DEFAULT 0,
        PRIMARY KEY (id), UNIQUE KEY idempotency_key (idempotency_key),
        KEY user_operation (user_id, operation, status, created_at), KEY campaign_id (campaign_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE campaign_outputs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, campaign_id BIGINT UNSIGNED NOT NULL, output_type VARCHAR(64) NOT NULL,
        content MEDIUMTEXT NOT NULL, approval_status VARCHAR(16) NOT NULL DEFAULT 'draft',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, publish_on DATE NULL, PRIMARY KEY (id), KEY campaign_id (campaign_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE campaign_media (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, user_id BIGINT UNSIGNED NOT NULL, campaign_id BIGINT UNSIGNED NOT NULL,
        kind VARCHAR(16) NOT NULL, source VARCHAR(16) NOT NULL DEFAULT 'ai', approval_status VARCHAR(16) NOT NULL DEFAULT 'draft',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id), KEY campaign_id (campaign_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE video_jobs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, campaign_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
        status VARCHAR(16) NOT NULL, provider VARCHAR(32) NOT NULL, storyboard MEDIUMTEXT NOT NULL, output_media_id BIGINT UNSIGNED NULL,
        usage_id BIGINT UNSIGNED NOT NULL DEFAULT 0, error_code VARCHAR(64) NOT NULL DEFAULT '', watermark TINYINT(1) NOT NULL DEFAULT 0,
        approval_status VARCHAR(16) NOT NULL DEFAULT 'draft', lock_token CHAR(32) NULL, locked_until DATETIME NULL,
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY campaign_user (campaign_id, user_id), KEY status_lock (status, locked_until)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

// ---------------------------------------------------------------- seed helpers

function ab_user(PDO $pdo, int $id, int $balance): void
{
    $pdo->prepare('INSERT INTO users (id, credits_balance) VALUES (?, ?)')->execute([$id, $balance]);
}

function ab_balance(PDO $pdo, int $userId): int
{
    $st = $pdo->prepare('SELECT credits_balance FROM users WHERE id = ?');
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

function ab_key(string $stage, int $campaignId): string
{
    return rateb_new_provider_attempt_id($stage, $campaignId);
}

/**
 * A complete, approvable preview campaign: idea + completed AI video job with output media,
 * plus succeeded strategy / image / voice attempts. Quote at approval = POINTS_FULL (100).
 */
function ab_campaign(PDO $pdo, int $userId, string $status = 'draft'): int
{
    $pdo->prepare("INSERT INTO campaigns (user_id, title, product_name, description, status) VALUES (?, 'T', 'Product', 'Desc', ?)")
        ->execute([$userId, $status]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE campaigns SET last_activity_at = NOW() WHERE id = ?")->execute([$id]);
    $pdo->prepare("INSERT INTO campaign_media (user_id, campaign_id, kind, source) VALUES (?, ?, 'video', 'ai')")->execute([$userId, $id]);
    $mediaId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard, output_media_id) VALUES (?, ?, 'completed', 'fal', ?, ?)")
        ->execute([$id, $userId, json_encode([['duration' => 10]]), $mediaId]);
    rateb_record_preview_expense($pdo, ['user_id' => $userId, 'campaign_id' => $id, 'stage' => 'strategy', 'provider' => 'deepseek', 'idempotency_key' => ab_key('strategy', $id)]);
    rateb_record_preview_expense($pdo, ['user_id' => $userId, 'campaign_id' => $id, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'idempotency_key' => ab_key('image', $id)]);
    rateb_record_preview_expense($pdo, ['user_id' => $userId, 'campaign_id' => $id, 'stage' => 'voice', 'provider' => 'sawtak', 'units' => 1, 'seconds' => 10, 'idempotency_key' => ab_key('voice', $id)]);
    return $id;
}

/** @return array<string,mixed> */
function ab_campaign_row(PDO $pdo, int $campaignId): array
{
    $st = $pdo->prepare('SELECT * FROM campaigns WHERE id = ?');
    $st->execute([$campaignId]);
    return (array) $st->fetch(PDO::FETCH_ASSOC);
}

function ab_count(PDO $pdo, string $sql, array $params = []): int
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int) $st->fetchColumn();
}

/** Per-campaign financial footprint: [usage approval events, settlements, operational entries]. */
function ab_footprint(PDO $pdo, int $campaignId): array
{
    return [
        ab_count($pdo, "SELECT COUNT(*) FROM usage_events WHERE campaign_id = ? AND operation = 'campaign_approval'", [$campaignId]),
        ab_count($pdo, 'SELECT COUNT(*) FROM campaign_financial_settlements WHERE campaign_id = ?', [$campaignId]),
        ab_count($pdo, 'SELECT COUNT(*) FROM operational_accounting_entries WHERE campaign_id = ?', [$campaignId]),
    ];
}

function ab_total_ledger_rows(PDO $pdo): int
{
    return ab_count($pdo, 'SELECT (SELECT COUNT(*) FROM campaign_financial_settlements) + (SELECT COUNT(*) FROM operational_accounting_entries) + (SELECT COUNT(*) FROM usage_events WHERE operation = \'campaign_approval\')');
}

// ---------------------------------------------------------------- parallel workers (one process each)

/** @param array<string,mixed> $job */
function ab_spawn(array $job, string $dir, string $name): array
{
    $job['ready'] = $dir . DIRECTORY_SEPARATOR . $name . '.ready';
    $job['go'] = $dir . DIRECTORY_SEPARATOR . 'go';
    $job['result'] = $dir . DIRECTORY_SEPARATOR . $name . '.json';
    $argsFile = $dir . DIRECTORY_SEPARATOR . $name . '.args';
    file_put_contents($argsFile, json_encode($job));
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--worker', $argsFile],
        [0 => ['pipe', 'r'], 1 => ['file', $dir . DIRECTORY_SEPARATOR . $name . '.out', 'w'], 2 => ['file', $dir . DIRECTORY_SEPARATOR . $name . '.err', 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        ab_refuse('could not start a worker process.');
    }
    fclose($pipes[0]);
    return ['proc' => $proc, 'job' => $job, 'name' => $name, 'dir' => $dir];
}

function ab_wait_ready(array $workers, float $timeout = 25.0): bool
{
    $deadline = microtime(true) + $timeout;
    while (microtime(true) < $deadline) {
        $all = true;
        foreach ($workers as $w) {
            if (!is_file($w['job']['ready'])) {
                $all = false;
                break;
            }
        }
        if ($all) {
            return true;
        }
        usleep(20000);
    }
    return false;
}

function ab_release(string $dir): float
{
    $t = microtime(true);
    file_put_contents($dir . DIRECTORY_SEPARATOR . 'go', (string) $t);
    return $t;
}

/** @return list<array<string,mixed>> */
function ab_join(array $workers, float $timeout = 40.0): array
{
    $out = [];
    $deadline = microtime(true) + $timeout;
    foreach ($workers as $w) {
        while (!is_file($w['job']['result']) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $raw = is_file($w['job']['result']) ? (string) file_get_contents($w['job']['result']) : '';
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            $decoded = ['harness_error' => 'no result from worker ' . $w['name'] . ' stderr=' . substr((string) @file_get_contents($w['dir'] . DIRECTORY_SEPARATOR . $w['name'] . '.err'), 0, 300)];
        }
        proc_close($w['proc']);
        if (isset($decoded['exception'])) {
            $sig = ($decoded['exception']['code'] ?? '?') . '/' . ($decoded['exception']['driver_code'] ?? 0);
            $GLOBALS['ab_errors'][$sig] = ($GLOBALS['ab_errors'][$sig] ?? 0) + 1;
        }
        $out[] = $decoded;
    }
    return $out;
}

function ab_tmpdir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb-ab-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    return $dir;
}

/** Spawn N workers, wait until all are connected, release them together, collect results. @return list<array<string,mixed>> */
function ab_race(array $jobs): array
{
    $dir = ab_tmpdir();
    $workers = [];
    foreach ($jobs as $i => $job) {
        $workers[] = ab_spawn($job, $dir, 'w' . $i);
    }
    if (!ab_wait_ready($workers)) {
        ab_refuse('workers did not become ready.');
    }
    ab_release($dir);
    return ab_join($workers);
}

function ab_worker_main(string $argsFile): never
{
    $job = json_decode((string) file_get_contents($argsFile), true);
    $pdo = ab_connect(ab_settings());
    if (isset($job['lock_wait_timeout'])) {
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = ' . (int) $job['lock_wait_timeout']);
    }
    file_put_contents($job['ready'], '1');
    $deadline = microtime(true) + 30;
    while (!is_file($job['go']) && microtime(true) < $deadline) {
        usleep(1000);
    }
    $res = ['t_start' => microtime(true)];
    try {
        switch ($job['action']) {
            case 'approve':
                $res['value'] = rateb_campaign_approve_settle($pdo, (int) $job['campaign_id'], (int) $job['user_id'], (string) ($job['key'] ?? ''));
                break;
            case 'cancel':
                $res['value'] = rateb_campaign_cancel_or_expire($pdo, (int) $job['campaign_id'], (int) $job['user_id'], (string) ($job['mode'] ?? 'cancelled'));
                break;
            case 'expense':
                $res['value'] = rateb_record_preview_expense($pdo, $job['entry']);
                break;
            case 'expire_batch':
                $res['value'] = rateb_campaign_expire_due_batch($pdo, 72, 500);
                break;
            default:
                throw new RuntimeException('unknown action');
        }
    } catch (Throwable $e) {
        $res['exception'] = [
            'class' => $e::class,
            'code' => (string) $e->getCode(),
            'driver_code' => $e instanceof PDOException && is_array($e->errorInfo ?? null) ? (int) ($e->errorInfo[1] ?? 0) : 0,
            'message' => substr($e->getMessage(), 0, 200),
        ];
        $res['in_transaction_after'] = $pdo->inTransaction();
    }
    $res['retries'] = rateb_campaign_approval_deadlock_retries();
    $res['t_end'] = microtime(true);
    file_put_contents($job['result'], json_encode($res));
    exit(0);
}

// ---------------------------------------------------------------- test harness

$GLOBALS['ab_pass'] = 0;
$GLOBALS['ab_fail'] = 0;
$GLOBALS['ab_failures'] = [];

function t(bool $ok, string $label, string $detail = ''): void
{
    if ($ok) {
        $GLOBALS['ab_pass']++;
        echo 'PASS ' . $label . PHP_EOL;
        return;
    }
    $GLOBALS['ab_fail']++;
    $GLOBALS['ab_failures'][] = $label;
    echo 'FAIL ' . $label . ($detail !== '' ? '  [' . $detail . ']' : '') . PHP_EOL;
}

function ab_val(array $res): array
{
    return array_merge(['code' => '', 'duplicate' => false], is_array($res['value'] ?? null) ? $res['value'] : []);
}

$GLOBALS['ab_retries'] = [];

/** Tally deadlock retries reported by workers for one test section. @param list<array<string,mixed>> $results */
function ab_note_retries(string $section, array $results): int
{
    $n = 0;
    foreach ($results as $r) {
        $n += (int) ($r['retries'] ?? 0);
    }
    $GLOBALS['ab_retries'][$section] = ($GLOBALS['ab_retries'][$section] ?? 0) + $n;
    return $n;
}

function ab_is_deadlock_result(array $r): bool
{
    $exc = $r['exception'] ?? null;
    if (!is_array($exc)) {
        return false;
    }
    return ($exc['code'] ?? '') === '40001' || str_contains((string) ($exc['message'] ?? ''), '1213') || stripos((string) ($exc['message'] ?? ''), 'deadlock') !== false;
}

// ================================================================ entry point

if (($argv[1] ?? '') === '--worker') {
    ab_worker_main((string) ($argv[2] ?? ''));
}

$settings = ab_settings();
$pdo = ab_connect($settings);
ab_guard_tables($pdo);
if (in_array('--cleanup', $argv, true)) {
    ab_drop($pdo);
    $pdo->exec('DROP DATABASE IF EXISTS `' . $settings['name'] . '_http`');
    echo 'CLEANED' . PHP_EOL;
    exit(0);
}
$server = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
echo 'SERVER ' . $server . ' engine=' . (string) $pdo->query("SELECT @@default_storage_engine")->fetchColumn() . ' isolation=' . (string) ($pdo->query("SHOW VARIABLES WHERE Variable_name IN ('tx_isolation', 'transaction_isolation')")->fetch(PDO::FETCH_NUM)[1] ?? '?') . ' innodb_snapshot_isolation=' . (string) ($pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM)[1] ?? 'n/a') . PHP_EOL;

ab_drop($pdo);
ab_create_base($pdo);
$GLOBALS['ab_errors'] = [];
$deadlocksAtStart = (int) ($pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetch(PDO::FETCH_NUM)[1] ?? -1);

// ------------------------------------------------------------ M0: migration on a pre-migration schema
ab_user($pdo, 9001, 75);
$pdo->exec("INSERT INTO campaigns (id, user_id, title, product_name, description, status) VALUES (9101, 9001, 'old', 'P', 'D', 'ready')");
$pdo->exec("INSERT INTO campaigns (id, user_id, title, product_name, description, status) VALUES (9102, 9001, 'old2', 'P', 'D', 'completed')");
$pdo->exec("INSERT INTO campaigns (id, user_id, title, product_name, description, status) VALUES (9103, 9001, 'legacy draft', 'P', 'D', 'draft')");
$pdo->exec("INSERT INTO usage_events (user_id, campaign_id, operation, units, status, credits_deducted) VALUES (9001, 9101, 'ai_image', 1, 'completed', 10)");
$balanceBefore = ab_balance($pdo, 9001);
$usageBefore = ab_count($pdo, 'SELECT COUNT(*) FROM usage_events');
$m1 = run_campaign_approval_billing_migration($pdo);
t(($m1['ok'] ?? false) === true && ($m1['initial_migration'] ?? false) === true && (int) $m1['historically_settled_campaigns'] === 2, 'M0.1 migration backfills 2 ready/completed campaigns as historically settled', json_encode($m1));
t(ab_balance($pdo, 9001) === $balanceBefore, 'M0.2 migration leaves the customer balance untouched');
t(ab_count($pdo, 'SELECT COUNT(*) FROM usage_events') === $usageBefore && ab_total_ledger_rows($pdo) === 0, 'M0.3 migration creates no charge, settlement, or accounting row');
$h = ab_campaign_row($pdo, 9101);
t($h['financial_status'] === 'historically_settled' && $h['approval_status'] === 'approved', 'M0.4 backfilled campaign is approved + historically_settled');
t(ab_campaign_row($pdo, 9103)['last_activity_at'] !== null && ab_campaign_row($pdo, 9103)['financial_status'] === 'unsettled', 'M0.5 legacy draft gets a grace last_activity_at and stays unsettled');
$m2 = run_campaign_approval_billing_migration($pdo);
t(($m2['initial_migration'] ?? true) === false && (int) $m2['campaigns_altered'] === 0 && (int) $m2['historically_settled_campaigns'] === 0, 'M0.6 migration is idempotent on the second run', json_encode($m2));
$type = strtolower((string) $pdo->query("SHOW COLUMNS FROM campaigns LIKE 'status'")->fetch()['Type']);
t(str_starts_with($type, 'varchar'), 'M0.7 campaigns.status is VARCHAR after migration (cancelled/expired storable)', $type);
t(rateb_campaign_approve_settle($pdo, 9101, 9001)['code'] === 'already_settled' && ab_balance($pdo, 9001) === 75, 'M0.8 approving a historically settled campaign never charges again');

// ------------------------------------------------------------ baseline quote sanity
ab_user($pdo, 1001, 500);
$base = ab_campaign($pdo, 1001);
$q = rateb_campaign_agreed_quote($pdo, $base, 1001);
t(($q['ok'] ?? false) && (int) $q['agreed_points'] === POINTS_FULL, 'Q0 deterministic quote is 100 points on the real database', json_encode($q['agreed_points'] ?? null));

// ------------------------------------------------------------ 1. double approval deducts once
$first = rateb_campaign_approve_settle($pdo, $base, 1001, 'client-key-1');
t(($first['ok'] ?? false) && $first['code'] === 'settled' && empty($first['duplicate']), 'A1.1 first approval settles');
t(ab_balance($pdo, 1001) === 400, 'A1.2 first approval deducts exactly 100 points (500 -> 400)', (string) ab_balance($pdo, 1001));
$second = rateb_campaign_approve_settle($pdo, $base, 1001, 'client-key-1');
$third = rateb_campaign_approve_settle($pdo, $base, 1001, 'a-different-client-key');
$fourth = rateb_campaign_approve_settle($pdo, $base, 1001);
t($second['code'] === 'already_settled' && !empty($second['duplicate']) && $third['code'] === 'already_settled' && $fourth['code'] === 'already_settled', 'A1.3 repeated approvals (same key, new key, no key) return already_settled');
t(ab_balance($pdo, 1001) === 400, 'A1.4 repeated approvals deduct nothing more');
t(ab_footprint($pdo, $base) === [1, 1, 1], 'A1.5 exactly one usage event, one settlement, one accounting entry', json_encode(ab_footprint($pdo, $base)));
$row = ab_campaign_row($pdo, $base);
t($row['financial_status'] === 'settled' && (int) $row['agreed_points'] === 100 && $row['status'] === 'ready', 'A1.6 campaign is settled at the agreed 100 points');

for ($round = 1; $round <= 3; $round++) {
    $uid = 1100 + $round;
    ab_user($pdo, $uid, 500);
    $cid = ab_campaign($pdo, $uid);
    $jobs = [];
    for ($i = 0; $i < 6; $i++) {
        $jobs[] = ['action' => 'approve', 'campaign_id' => $cid, 'user_id' => $uid, 'key' => 'race-' . $i];
    }
    $res = ab_race($jobs);
    ab_note_retries('A1 six approvals of one campaign', $res);
    $settled = 0;
    $dups = 0;
    $errors = 0;
    foreach ($res as $r) {
        if (isset($r['exception']) || isset($r['harness_error'])) {
            $errors++;
        } elseif (ab_val($r)['code'] === 'settled' && empty(ab_val($r)['duplicate'])) {
            $settled++;
        } elseif (ab_val($r)['code'] === 'already_settled') {
            $dups++;
        }
    }
    t($settled === 1 && $dups === 5 && $errors === 0, "A1.7.$round six parallel approvals of ONE campaign: 1 settles, 5 already_settled, 0 errors", "settled=$settled dups=$dups errors=$errors " . json_encode(array_map(static fn ($r) => $r['exception'] ?? $r['harness_error'] ?? null, array_filter($res, static fn ($r) => isset($r['exception']) || isset($r['harness_error'])))));
    t(ab_balance($pdo, $uid) === 400 && ab_footprint($pdo, $cid) === [1, 1, 1], "A1.8.$round parallel approvals deduct exactly once (balance 400, one footprint)", (string) ab_balance($pdo, $uid) . ' ' . json_encode(ab_footprint($pdo, $cid)));
}

// ------------------------------------------------------------ 2. two campaigns in parallel, balance for exactly one
$clean = 0;
$deadlocks = 0;
$bad = 0;
for ($round = 1; $round <= 6; $round++) {
    $uid = 1200 + $round;
    ab_user($pdo, $uid, 100);
    $x = ab_campaign($pdo, $uid);
    $y = ab_campaign($pdo, $uid);
    $res = ab_race([
        ['action' => 'approve', 'campaign_id' => $x, 'user_id' => $uid, 'key' => 'x'],
        ['action' => 'approve', 'campaign_id' => $y, 'user_id' => $uid, 'key' => 'y'],
    ]);
    ab_note_retries('A2 two campaigns, balance for one', $res);
    $ok = 0;
    $credits = 0;
    $exc = 0;
    foreach ($res as $r) {
        if (isset($r['exception']) || isset($r['harness_error'])) {
            $exc++;
            if (ab_is_deadlock_result($r)) {
                $deadlocks++;
            }
        } elseif (ab_val($r)['code'] === 'settled') {
            $ok++;
        } elseif (ab_val($r)['code'] === 'credits') {
            $credits++;
        }
    }
    $bal = ab_balance($pdo, $uid);
    $settledRows = ab_count($pdo, "SELECT COUNT(*) FROM campaign_financial_settlements WHERE user_id = ?", [$uid]);
    $debits = ab_count($pdo, "SELECT COALESCE(SUM(credits_deducted),0) FROM usage_events WHERE user_id = ? AND operation = 'campaign_approval'", [$uid]);
    $loser = $ok === 1 ? ($settledRows === 1 && ab_campaign_row($pdo, $x)['financial_status'] === 'settled' ? $y : $x) : 0;
    $loserClean = $loser > 0 && ab_footprint($pdo, $loser) === [0, 0, 0] && ab_campaign_row($pdo, $loser)['financial_status'] === 'unsettled';
    t($bal === 0 && $settledRows === 1 && $debits === 100 && $loserClean, "A2.$round parallel approvals, balance for ONE: money conserved (balance 0, 1 settlement, 100 debited, loser untouched)", "bal=$bal settlements=$settledRows debited=$debits loserClean=" . var_export($loserClean, true));
    if ($ok === 1 && $credits === 1 && $exc === 0) {
        $clean++;
    } else {
        $bad++;
    }
}
t($bad === 0, 'A2.7 the losing parallel approval gets a clean "credits" rejection (no exception) in all 6 rounds', "clean=$clean other=$bad deadlock_exceptions=$deadlocks");
if ($deadlocks > 0) {
    // Diagnostics only: show InnoDB's own account of the deadlock so the cause is evidence, not guesswork.
    $status = (string) ($pdo->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_NUM)[2] ?? '');
    if (preg_match('/LATEST DETECTED DEADLOCK.*?(?=WE ROLL BACK|------------\s*TRANSACTIONS)/s', $status, $dm) === 1) {
        echo 'DIAG ' . str_replace("\n", "\n     ", substr(trim($dm[0]), 0, 3500)) . PHP_EOL;
    }
}
ab_user($pdo, 1290, 250);
$three = [ab_campaign($pdo, 1290), ab_campaign($pdo, 1290), ab_campaign($pdo, 1290)];
$res = ab_race(array_map(static fn (int $c): array => ['action' => 'approve', 'campaign_id' => $c, 'user_id' => 1290, 'key' => 'k' . $c], $three));
ab_note_retries('A2.8 three campaigns, balance for two', $res);
$settledNow = ab_count($pdo, 'SELECT COUNT(*) FROM campaign_financial_settlements WHERE user_id = 1290');
t(ab_balance($pdo, 1290) === 50 && $settledNow === 2, 'A2.8 three parallel approvals, balance 250: exactly two settle, balance 50, never negative', 'bal=' . ab_balance($pdo, 1290) . ' settled=' . $settledNow);
$codes = array_map(static fn (array $r): string => isset($r['exception']) || isset($r['harness_error']) ? 'EXCEPTION' : (string) ab_val($r)['code'], $res);
sort($codes);
$third = null;
foreach ($res as $i => $r) {
    if (ab_val($r)['code'] === 'credits') {
        $third = $three[$i];
    }
}
t($codes === ['credits', 'settled', 'settled'] && $third !== null && ab_footprint($pdo, $third) === [0, 0, 0] && ab_campaign_row($pdo, $third)['financial_status'] === 'unsettled' && (int) ab_val($res[array_search($third, $three, true)])['balance'] === 50, 'A2.8b the third approval gets a clean "credits" rejection (balance 50 reported, no exception, campaign untouched)', json_encode($codes) . ' ' . json_encode(array_map(static fn ($r) => $r['exception'] ?? null, $res)));

// A2.9: both campaigns affordable: two parallel approvals for the same customer must BOTH settle.
$bothOk = 0;
$bothDetail = [];
for ($round = 1; $round <= 6; $round++) {
    $uid = 1270 + $round;
    ab_user($pdo, $uid, 200);
    $x = ab_campaign($pdo, $uid);
    $y = ab_campaign($pdo, $uid);
    $res = ab_race([
        ['action' => 'approve', 'campaign_id' => $x, 'user_id' => $uid, 'key' => 'x'],
        ['action' => 'approve', 'campaign_id' => $y, 'user_id' => $uid, 'key' => 'y'],
    ]);
    ab_note_retries('A2.9 two affordable campaigns', $res);
    $good = ab_val($res[0])['code'] === 'settled' && ab_val($res[1])['code'] === 'settled'
        && !isset($res[0]['exception']) && !isset($res[1]['exception'])
        && ab_balance($pdo, $uid) === 0 && ab_footprint($pdo, $x) === [1, 1, 1] && ab_footprint($pdo, $y) === [1, 1, 1];
    if ($good) {
        $bothOk++;
    } else {
        $bothDetail[] = "round$round bal=" . ab_balance($pdo, $uid) . ' ' . json_encode($res);
    }
}
t($bothOk === 6, 'A2.9 two parallel approvals with balance for both: both settle in all 6 rounds (balance 200 -> 0, one footprint each, no exception)', implode(' | ', $bothDetail));

// A2.10: six DIFFERENT customers approving at once (neighbouring index ranges in usage_events) all settle.
$crossUsers = [];
$crossJobs = [];
for ($i = 1; $i <= 6; $i++) {
    $uid = 1280 + $i;
    ab_user($pdo, $uid, 100);
    $crossUsers[$uid] = ab_campaign($pdo, $uid);
    $crossJobs[] = ['action' => 'approve', 'campaign_id' => $crossUsers[$uid], 'user_id' => $uid, 'key' => 'c'];
}
$res = ab_race($crossJobs);
if (ab_note_retries('A2.10 six customers in parallel', $res) > 0) {
    $status = (string) ($pdo->query('SHOW ENGINE INNODB STATUS')->fetch(PDO::FETCH_NUM)[2] ?? '');
    if (preg_match('/LATEST DETECTED DEADLOCK.*?(?=------------\s*TRANSACTIONS)/s', $status, $dm) === 1) {
        echo 'DIAG ' . str_replace("\n", "\n     ", substr(trim($dm[0]), 0, 4000)) . PHP_EOL;
    }
}
$crossOk = 0;
foreach ($res as $i => $r) {
    $uid = 1281 + $i;
    if (!isset($r['exception']) && ab_val($r)['code'] === 'settled' && ab_balance($pdo, $uid) === 0 && ab_footprint($pdo, $crossUsers[$uid]) === [1, 1, 1]) {
        $crossOk++;
    }
}
echo 'RETRIES A2.10 per approval = ' . json_encode(array_map(static fn ($r) => (int) ($r['retries'] ?? 0), $res)) . PHP_EOL;
t($crossOk === 6, 'A2.10 six different customers approving in parallel: all six settle exactly once, no exception', json_encode(array_map(static fn ($r) => $r['exception'] ?? ab_val($r)['code'], $res)));

// ------------------------------------------------------------ 3. insufficient balance: no deduction, no partial settlement
foreach ([40, 99] as $i => $lowBalance) {
    $uid = 1300 + $i;
    ab_user($pdo, $uid, $lowBalance);
    $cid = ab_campaign($pdo, $uid);
    $before = ab_campaign_row($pdo, $cid);
    $r = rateb_campaign_approve_settle($pdo, $cid, $uid);
    $after = ab_campaign_row($pdo, $cid);
    t($r['ok'] === false && $r['code'] === 'credits' && (int) $r['required_points'] === 100 && (int) $r['balance'] === $lowBalance, "A3.$i balance $lowBalance vs 100: rejected with code=credits and exact required/balance");
    t(ab_balance($pdo, $uid) === $lowBalance && ab_footprint($pdo, $cid) === [0, 0, 0], "A3.$i.b balance $lowBalance unchanged, zero usage / settlement / accounting rows");
    t($after['status'] === $before['status'] && $after['approval_status'] === 'preview' && $after['financial_status'] === 'unsettled' && $after['agreed_points'] === null && $after['approved_at'] === null, "A3.$i.c campaign still preview/unsettled with no agreed_points (no partial settlement)");
    t(ab_count($pdo, "SELECT approval_status = 'draft' FROM video_jobs WHERE campaign_id = ?", [$cid]) === 1, "A3.$i.d video job approval untouched");
}
$pdo->prepare('UPDATE users SET credits_balance = 100 WHERE id = 1301')->execute();
$retry = rateb_campaign_approve_settle($pdo, ab_count($pdo, 'SELECT id FROM campaigns WHERE user_id = 1301'), 1301);
t($retry['code'] === 'settled' && ab_balance($pdo, 1301) === 0, 'A3.4 exact balance 100 is enough: retry after top-up settles and leaves 0 (boundary)');

// ------------------------------------------------------------ 4. cancelled / expired campaigns cannot be approved
ab_user($pdo, 1401, 500);
$cancelled = ab_campaign($pdo, 1401);
$cr = rateb_campaign_cancel_or_expire($pdo, $cancelled, 1401, 'cancelled');
$ar = rateb_campaign_approve_settle($pdo, $cancelled, 1401);
t($cr['ok'] === true && $cr['code'] === 'cancelled' && $ar['ok'] === false && $ar['code'] === 'campaign_cancelled', 'A4.1 approving a cancelled campaign is rejected (campaign_cancelled)');
$expired = ab_campaign($pdo, 1401);
$er = rateb_campaign_cancel_or_expire($pdo, $expired, 1401, 'expired');
$ar2 = rateb_campaign_approve_settle($pdo, $expired, 1401);
t($er['ok'] === true && $er['code'] === 'expired' && $ar2['ok'] === false && $ar2['code'] === 'campaign_expired', 'A4.2 approving an expired campaign is rejected (campaign_expired)');
t(ab_balance($pdo, 1401) === 500 && ab_footprint($pdo, $cancelled) === [0, 0, 0] && ab_footprint($pdo, $expired) === [0, 0, 0], 'A4.3 rejected approvals deduct nothing and write no ledger rows');
t(ab_campaign_row($pdo, $cancelled)['financial_status'] === 'cancelled_unbilled' && ab_campaign_row($pdo, $expired)['financial_status'] === 'expired_unbilled', 'A4.4 campaigns stay cancelled_unbilled / expired_unbilled');
$res = ab_race([
    ['action' => 'approve', 'campaign_id' => $cancelled, 'user_id' => 1401],
    ['action' => 'approve', 'campaign_id' => $expired, 'user_id' => 1401],
    ['action' => 'approve', 'campaign_id' => $cancelled, 'user_id' => 1401],
]);
t(ab_balance($pdo, 1401) === 500 && ab_val($res[0])['code'] === 'campaign_cancelled' && ab_val($res[1])['code'] === 'campaign_expired', 'A4.5 parallel approvals of closed campaigns are all rejected, balance still 500');

// ------------------------------------------------------------ 5. cancelling an approved campaign never reverses or re-settles
ab_user($pdo, 1501, 500);
$approved = ab_campaign($pdo, 1501);
rateb_campaign_approve_settle($pdo, $approved, 1501);
$snapshot = [ab_balance($pdo, 1501), ab_footprint($pdo, $approved), ab_campaign_row($pdo, $approved)['agreed_points'], ab_count($pdo, 'SELECT COUNT(*) FROM usage_events WHERE user_id = 1501')];
foreach (['cancelled', 'expired', 'cancelled'] as $n => $mode) {
    $c = rateb_campaign_cancel_or_expire($pdo, $approved, 1501, $mode);
    t($c['ok'] === false && $c['code'] === 'already_settled', "A5.$n cancel/expire of an approved campaign ($mode) is refused with already_settled");
}
$afterSnapshot = [ab_balance($pdo, 1501), ab_footprint($pdo, $approved), ab_campaign_row($pdo, $approved)['agreed_points'], ab_count($pdo, 'SELECT COUNT(*) FROM usage_events WHERE user_id = 1501')];
t($snapshot === $afterSnapshot && $snapshot[0] === 400, 'A5.3 no automatic refund: balance stays 400, footprint stays [1,1,1], no new usage event', json_encode([$snapshot, $afterSnapshot]));
$row = ab_campaign_row($pdo, $approved);
t($row['financial_status'] === 'settled' && $row['approval_status'] === 'approved' && $row['status'] === 'ready' && $row['cancelled_at'] === null, 'A5.4 campaign remains settled/approved/ready with no cancelled_at');
$again = rateb_campaign_approve_settle($pdo, $approved, 1501);
t($again['code'] === 'already_settled' && ab_balance($pdo, 1501) === 400 && ab_footprint($pdo, $approved) === [1, 1, 1], 'A5.5 approving again after the refused cancel does not re-settle');
t(ab_count($pdo, "SELECT COUNT(*) FROM usage_events WHERE user_id = 1501 AND operation LIKE '%refund%'") === 0, 'A5.6 no refund usage event exists');
$batch = rateb_campaign_expire_due_batch($pdo, 1, 500);
t(!in_array($approved, $batch['campaign_ids'], true) && ab_campaign_row($pdo, $approved)['financial_status'] === 'settled', 'A5.7 the expiration batch ignores an approved campaign');

// ------------------------------------------------------------ 6. a normal campaign expires with zero points deducted
ab_user($pdo, 1601, 500);
$old = ab_campaign($pdo, 1601);
$recent = ab_campaign($pdo, 1601);
$busy = ab_campaign($pdo, 1601);
$reserved = ab_campaign($pdo, 1601);
$oldSettled = ab_campaign($pdo, 1601);
rateb_campaign_approve_settle($pdo, $oldSettled, 1601);
$balanceBeforeExpiry = ab_balance($pdo, 1601);
$pdo->exec("UPDATE campaigns SET last_activity_at = NOW() - INTERVAL 100 HOUR WHERE id IN ($old, $busy, $reserved, $oldSettled)");
$pdo->prepare("INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard) VALUES (?, 1601, 'processing', 'fal', '[]')")->execute([$busy]);
$pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status) VALUES (1601, ?, 'image', 'reserved')")->execute([$reserved]);
$expensesBefore = ab_count($pdo, 'SELECT COUNT(*) FROM campaign_preview_expenses WHERE campaign_id = ?', [$old]);
$ledgerBefore = ab_total_ledger_rows($pdo);
$batch = rateb_campaign_expire_due_batch($pdo, 72, 500);
t(in_array($old, $batch['campaign_ids'], true), 'A6.1 a stale normal campaign expires');
t(!in_array($recent, $batch['campaign_ids'], true) && !in_array($busy, $batch['campaign_ids'], true) && !in_array($reserved, $batch['campaign_ids'], true) && !in_array($oldSettled, $batch['campaign_ids'], true), 'A6.2 recent, active-video, open-reservation, and settled campaigns are NOT expired');
$orow = ab_campaign_row($pdo, $old);
t($orow['status'] === 'expired' && $orow['approval_status'] === 'expired' && $orow['financial_status'] === 'expired_unbilled' && $orow['expired_at'] !== null, 'A6.3 expired campaign is expired / expired_unbilled with expired_at set');
t(ab_balance($pdo, 1601) === $balanceBeforeExpiry && ab_footprint($pdo, $old) === [0, 0, 0] && ab_total_ledger_rows($pdo) === $ledgerBefore, 'A6.4 expiry deducted 0 points and wrote no usage / settlement / accounting row');
t(ab_count($pdo, 'SELECT COUNT(*) FROM campaign_preview_expenses WHERE campaign_id = ?', [$old]) === $expensesBefore && $expensesBefore === 3, 'A6.5 the provider expense history of the expired campaign is preserved');
t(rateb_campaign_expire_due_batch($pdo, 72, 500)['expired'] === 0, 'A6.6 running the batch again expires nothing more (idempotent)');
t(rateb_campaign_approve_settle($pdo, $old, 1601)['code'] === 'campaign_expired', 'A6.7 an expired campaign can no longer be approved');
t(ab_campaign_row($pdo, $busy)['status'] !== 'expired' && ab_count($pdo, "SELECT COUNT(*) FROM video_jobs WHERE campaign_id = ? AND status = 'processing'", [$busy]) === 1, 'A6.8 the active video job campaign is untouched');

ab_user($pdo, 1651, 500);
$legacyPaid = ab_campaign($pdo, 1651);
$dryCandidate = ab_campaign($pdo, 1651);
$lateActivity = ab_campaign($pdo, 1651);
$pdo->exec("UPDATE campaigns SET last_activity_at = NOW() - INTERVAL 100 HOUR WHERE id IN ($legacyPaid, $dryCandidate)");
$pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, units, status, credits_deducted) VALUES (1651, ?, 'ai_image', 1, 'completed', 10)")->execute([$legacyPaid]);
$ledgerBefore = ab_total_ledger_rows($pdo);
$dry = rateb_campaign_expire_due_batch($pdo, 72, 500, true);
t(($dry['dry_run'] ?? false) === true && in_array($dryCandidate, $dry['would_expire'], true) && $dry['expired'] === 0
    && ab_campaign_row($pdo, $dryCandidate)['financial_status'] === 'unsettled' && ab_total_ledger_rows($pdo) === $ledgerBefore, 'A6.9 dry run lists the stale campaign and writes nothing');
t(in_array($legacyPaid, $dry['skipped_legacy_paid'], true) && !in_array($legacyPaid, $dry['would_expire'], true), 'A6.10 a campaign already paid under the legacy model is reported as skipped');
$batch = rateb_campaign_expire_due_batch($pdo, 72, 500);
t(in_array($dryCandidate, $batch['campaign_ids'], true) && !in_array($legacyPaid, $batch['campaign_ids'], true)
    && ab_campaign_row($pdo, $legacyPaid)['financial_status'] === 'unsettled' && ab_balance($pdo, 1651) === 500, 'A6.11 the real batch expires the stale campaign but never the legacy-paid one');
t(rateb_campaign_cancel_or_expire($pdo, $legacyPaid, 1651, 'expired')['code'] === 'legacy_paid', 'A6.12 the expire path itself refuses a legacy-paid campaign');
t(rateb_campaign_cancel_or_expire($pdo, $lateActivity, 1651, 'expired', null, 72)['code'] === 'recent_activity'
    && ab_campaign_row($pdo, $lateActivity)['financial_status'] === 'unsettled', 'A6.13 inactivity is re-checked under the row lock: a recently active campaign is not expired');
t(rateb_campaign_cancel_or_expire($pdo, $legacyPaid, 1651, 'cancelled')['code'] === 'cancelled', 'A6.14 the customer can still cancel a legacy-paid campaign');

// ------------------------------------------------------------ 7. same attempt ID never doubles an expense
ab_user($pdo, 1701, 500);
$cid = ab_campaign($pdo, 1701);
$pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status) VALUES (1701, ?, 'image', 'reserved')")->execute([$cid]);
$usageId = (int) $pdo->lastInsertId();
$attempt = ab_key('image', $cid);
$entry = ['user_id' => 1701, 'campaign_id' => $cid, 'usage_id' => $usageId, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'cost_basis' => 'provider_reported', 'cost_sar' => 0.5, 'idempotency_key' => $attempt];
$id1 = rateb_record_preview_expense($pdo, $entry);
$id2 = rateb_record_preview_expense($pdo, $entry);
$id3 = rateb_record_preview_expense($pdo, $entry);
t($id1 > 0 && $id1 === $id2 && $id2 === $id3, 'A7.1 the same attempt ID returns the same expense id every time');
t(ab_count($pdo, 'SELECT COUNT(*) FROM campaign_preview_expenses WHERE idempotency_key = ?', [$attempt]) === 1, 'A7.2 exactly one expense row exists for that attempt ID');
t(abs((float) ab_count($pdo, 'SELECT COALESCE(SUM(cost_sar),0)*10000 FROM campaign_preview_expenses WHERE idempotency_key = ?', [$attempt]) - 5000.0) < 1, 'A7.3 expense cost is 0.5000, not multiplied by retries');
$usageCost = $pdo->prepare('SELECT cost_sar FROM usage_events WHERE id = ?');
$usageCost->execute([$usageId]);
t(abs((float) $usageCost->fetchColumn() - 0.5) < 0.00001, 'A7.4 usage_events.cost_sar got the confirmed 0.5000 once, not 1.5000');
$jobs = [];
$sharedKey = ab_key('image', $cid);
for ($i = 0; $i < 6; $i++) {
    $jobs[] = ['action' => 'expense', 'entry' => ['user_id' => 1701, 'campaign_id' => $cid, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'idempotency_key' => $sharedKey]];
}
$res = ab_race($jobs);
$ids = array_unique(array_map(static fn ($r) => (int) ($r['value'] ?? 0), $res));
$errs = count(array_filter($res, static fn ($r) => isset($r['exception']) || isset($r['harness_error'])));
t(count($ids) === 1 && $ids[0] > 0 && $errs === 0 && ab_count($pdo, 'SELECT COUNT(*) FROM campaign_preview_expenses WHERE idempotency_key = ?', [$sharedKey]) === 1, 'A7.5 six PARALLEL recordings of one attempt ID create exactly one row and no error', 'ids=' . json_encode($ids) . " errors=$errs");
$distinct = rateb_record_preview_expense($pdo, ['user_id' => 1701, 'campaign_id' => $cid, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'idempotency_key' => ab_key('image', $cid)]);
t($distinct > 0 && $distinct !== $id1, 'A7.6 a genuinely new attempt ID records a new expense');
t(rateb_record_preview_expense($pdo, array_merge($entry, ['user_id' => 1702])) === 0 && ab_count($pdo, 'SELECT COUNT(*) FROM campaign_preview_expenses WHERE idempotency_key = ?', [$attempt]) === 1, 'A7.7 a different tenant cannot reuse or write to the campaign');

// ------------------------------------------------------------ 8. failed / rejected / succeeded attempts, estimated vs confirmed
ab_user($pdo, 1801, 500);
$cid = ab_campaign($pdo, 1801);                 // already has strategy + image + voice (estimated, succeeded)
$baseQuote = rateb_campaign_agreed_quote($pdo, $cid, 1801);
$basePoints = (int) $baseQuote['agreed_points'];
$baseBreakdown = rateb_campaign_preview_expense_breakdown($pdo, $cid, 1801);
$openaiSar = round(0.04 * 3.75, 4); // 0.1500 estimated rate-card cost per openai image attempt
$pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status) VALUES (1801, ?, 'image', 'completed')")->execute([$cid]);
$uid8 = (int) $pdo->lastInsertId();
foreach (['failed', 'rejected'] as $status) {
    rateb_record_preview_expense($pdo, ['user_id' => 1801, 'campaign_id' => $cid, 'usage_id' => $uid8, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'attempt_status' => $status, 'idempotency_key' => ab_key('img_' . $status, $cid)]);
}
$pointsAfterFailures = (int) rateb_campaign_agreed_quote($pdo, $cid, 1801)['agreed_points'];
rateb_record_preview_expense($pdo, ['user_id' => 1801, 'campaign_id' => $cid, 'usage_id' => $uid8, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'attempt_status' => 'bogus-status', 'idempotency_key' => ab_key('img_bogus', $cid)]);
rateb_record_preview_expense($pdo, ['user_id' => 1801, 'campaign_id' => $cid, 'usage_id' => $uid8, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'attempt_status' => 'succeeded', 'cost_basis' => 'provider_reported', 'idempotency_key' => ab_key('img_noamount', $cid)]);
rateb_record_preview_expense($pdo, ['user_id' => 1801, 'campaign_id' => $cid, 'usage_id' => $uid8, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'attempt_status' => 'succeeded', 'cost_basis' => 'provider_reported', 'cost_sar' => 0.8, 'idempotency_key' => ab_key('img_confirmed', $cid)]);
$counts = [];
foreach ($pdo->query("SELECT attempt_status, cost_basis, COUNT(*) c FROM campaign_preview_expenses WHERE campaign_id = $cid AND stage = 'image' GROUP BY attempt_status, cost_basis")->fetchAll() as $r) {
    $counts[$r['attempt_status'] . '/' . $r['cost_basis']] = (int) $r['c'];
}
t(($counts['failed/estimated'] ?? 0) === 1 && ($counts['rejected/estimated'] ?? 0) === 1, 'A8.1 failed and rejected attempts are both recorded as expenses');
t(($counts['succeeded/estimated'] ?? 0) === 3 && ($counts['succeeded/provider_reported'] ?? 0) === 1, 'A8.2 an invalid attempt_status falls back to succeeded; provider_reported WITHOUT an explicit amount is downgraded to estimated', json_encode($counts));
$bd = rateb_campaign_preview_expense_breakdown($pdo, $cid, 1801);
$expectedEstimated = round($baseBreakdown['estimated_sar'] + 4 * $openaiSar, 4); // failed, rejected, bogus->succeeded, no-amount downgraded
t(abs($bd['confirmed_sar'] - 0.8) < 0.00001, 'A8.3 confirmed total is only the provider-reported 0.8000', json_encode($bd));
t(abs($bd['estimated_sar'] - $expectedEstimated) < 0.00011, 'A8.4 estimated total includes failed + rejected attempts (spend happened) and stays separate', 'got ' . $bd['estimated_sar'] . ' expected ' . $expectedEstimated);
t(abs($bd['total_sar'] - round($bd['confirmed_sar'] + $bd['estimated_sar'], 4)) < 0.00011 && $bd['cost_basis'] === 'mixed', 'A8.5 total = confirmed + estimated and the basis is reported as mixed');
$uc = $pdo->prepare('SELECT cost_sar FROM usage_events WHERE id = ?');
$uc->execute([$uid8]);
t(abs((float) $uc->fetchColumn() - 0.8) < 0.00001, 'A8.6 usage_events.cost_sar holds ONLY the confirmed 0.8000 (no estimate leaked in)');
$q8 = rateb_campaign_agreed_quote($pdo, $cid, 1801);
t($pointsAfterFailures === $basePoints, 'A8.7 failed and rejected attempts never raise the customer price (still ' . $basePoints . ' points)', "after_failures=$pointsAfterFailures");
// Business model: every SUCCEEDED image attempt is a delivered image billed at 10 points. Four succeeded images exist now (1 seed + bogus->succeeded + no-amount + confirmed).
t((int) $q8['agreed_points'] === $basePoints + 30, 'A8.7b each additional SUCCEEDED image attempt adds exactly 10 points (3 extra succeeded -> +30)', 'quote=' . $q8['agreed_points']);
t(abs($q8['confirmed_provider_cost_sar'] - $bd['confirmed_sar']) < 0.00011 && abs($q8['estimated_provider_cost_sar'] - $bd['estimated_sar']) < 0.00011, 'A8.8 the quote carries confirmed and estimated costs separately');
$s8 = rateb_campaign_approve_settle($pdo, $cid, 1801);
$settlement = $pdo->query("SELECT * FROM campaign_financial_settlements WHERE campaign_id = $cid")->fetch();
t($s8['code'] === 'settled' && abs((float) $settlement['confirmed_provider_cost_sar'] - 0.8) < 0.00011 && abs((float) $settlement['estimated_provider_cost_sar'] - $bd['estimated_sar']) < 0.00011 && $settlement['cost_basis'] === 'estimated', 'A8.9 the settlement freezes confirmed vs estimated separately');
$frozen = [$settlement['confirmed_provider_cost_sar'], $settlement['estimated_provider_cost_sar'], $settlement['provider_cost_sar']];
$late = rateb_record_preview_expense($pdo, ['user_id' => 1801, 'campaign_id' => $cid, 'usage_id' => $uid8, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'cost_basis' => 'provider_reported', 'cost_sar' => 9.0, 'idempotency_key' => ab_key('late', $cid)]);
$lateRow = $pdo->query("SELECT expense_category FROM campaign_preview_expenses WHERE id = $late")->fetch();
$after = $pdo->query("SELECT * FROM campaign_financial_settlements WHERE campaign_id = $cid")->fetch();
$uc->execute([$uid8]);
t($late > 0 && $lateRow['expense_category'] === 'late_post_close_expense', 'A8.10 an expense that arrives after settlement is categorised late_post_close_expense');
t($frozen === [$after['confirmed_provider_cost_sar'], $after['estimated_provider_cost_sar'], $after['provider_cost_sar']] && abs((float) $uc->fetchColumn() - 0.8) < 0.00001 && abs(rateb_campaign_preview_expense_breakdown($pdo, $cid, 1801)['confirmed_sar'] - 0.8) < 0.00001, 'A8.11 the late expense never alters the frozen settlement, usage cost, or preview breakdown');
t(ab_balance($pdo, 1801) === 500 - (int) $q8['agreed_points'] && (int) $s8['settlement']['agreed_points'] === (int) $q8['agreed_points'] && rateb_campaign_agreed_quote($pdo, $cid, 1801)['code'] === 'settled', 'A8.12 the wallet was debited exactly the quoted points and the settled quote is the frozen snapshot', 'balance=' . ab_balance($pdo, 1801));

// ------------------------------------------------------------ 9. REAL transactions, FOR UPDATE, and concurrency
// L1: approval must WAIT for a row lock on the campaign held by another connection.
ab_user($pdo, 1901, 500);
$cid = ab_campaign($pdo, 1901);
$holder = ab_connect($settings);
$holder->beginTransaction();
$holder->prepare('SELECT id FROM campaigns WHERE id = ? FOR UPDATE')->execute([$cid]);
$dir = ab_tmpdir();
$w = [ab_spawn(['action' => 'approve', 'campaign_id' => $cid, 'user_id' => 1901], $dir, 'lock1')];
ab_wait_ready($w);
$startedAt = ab_release($dir);
usleep(2200000);
$stillWaiting = !is_file($w[0]['job']['result']);
$balanceWhileBlocked = ab_balance($pdo, 1901);
$releaseAt = microtime(true);
$holder->rollBack();
$res = ab_join($w);
t($stillWaiting && $balanceWhileBlocked === 500, 'L1.1 approval blocks (2.2 s) while another transaction holds FOR UPDATE on the campaign row, and nothing is charged meanwhile');
t(ab_val($res[0])['code'] === 'settled' && ($res[0]['t_end'] ?? 0) >= $releaseAt - 0.05 && ab_balance($pdo, 1901) === 400, 'L1.2 approval completes only after the lock is released and then charges exactly 100');

// L2: approval must WAIT for the customer's wallet row lock.
ab_user($pdo, 1911, 500);
$cid = ab_campaign($pdo, 1911);
$holder->beginTransaction();
$holder->prepare('SELECT id FROM users WHERE id = 1911 FOR UPDATE')->execute();
$dir = ab_tmpdir();
$w = [ab_spawn(['action' => 'approve', 'campaign_id' => $cid, 'user_id' => 1911], $dir, 'lock2')];
ab_wait_ready($w);
ab_release($dir);
usleep(2200000);
$stillWaiting = !is_file($w[0]['job']['result']);
$releaseAt = microtime(true);
$holder->rollBack();
$res = ab_join($w);
t($stillWaiting && ab_val($res[0])['code'] === 'settled' && ($res[0]['t_end'] ?? 0) >= $releaseAt - 0.05 && ab_balance($pdo, 1911) === 400, 'L2.1 approval blocks on the wallet-row FOR UPDATE and charges once after release');

// L3: a wallet changed while approval waits is re-read under the lock (no stale-balance overdraft).
ab_user($pdo, 1921, 100);
$cid = ab_campaign($pdo, 1921);
$holder->beginTransaction();
$holder->prepare('UPDATE users SET credits_balance = 40 WHERE id = 1921')->execute();
$dir = ab_tmpdir();
$w = [ab_spawn(['action' => 'approve', 'campaign_id' => $cid, 'user_id' => 1921], $dir, 'lock3')];
ab_wait_ready($w);
ab_release($dir);
usleep(1500000);
$holder->commit();
$res = ab_join($w);
t(ab_val($res[0])['code'] === 'credits' && ab_balance($pdo, 1921) === 40 && ab_footprint($pdo, $cid) === [0, 0, 0], 'L3.1 a balance reduced while approval waited is honoured: rejected, not overdrawn (balance 40, no rows)');

// L4: atomic rollback. Force a failure AFTER the wallet debit; the debit must roll back.
ab_user($pdo, 1931, 500);
$cid = ab_campaign($pdo, 1931);
$pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status, idempotency_key) VALUES (1931, NULL, 'poison', 'completed', ?)")->execute(['campaign_settle:' . $cid]);
$ledgerBefore = ab_total_ledger_rows($pdo);
$threw = null;
try {
    rateb_campaign_approve_settle($pdo, $cid, 1931);
} catch (Throwable $e) {
    $threw = $e;
}
$row = ab_campaign_row($pdo, $cid);
t($threw instanceof PDOException && ab_balance($pdo, 1931) === 500, 'L4.1 failure after the wallet debit rolls the debit back (balance 500), real InnoDB rollback', $threw ? $threw->getMessage() : 'no exception');
t(ab_total_ledger_rows($pdo) === $ledgerBefore && ab_footprint($pdo, $cid)[1] === 0 && ab_footprint($pdo, $cid)[2] === 0 && $row['financial_status'] === 'unsettled' && $row['agreed_points'] === null, 'L4.2 no settlement / accounting row and the campaign stays unsettled after the rollback');
t(!$pdo->inTransaction(), 'L4.3 the connection is left outside any open transaction');
$pdo->prepare("DELETE FROM usage_events WHERE operation = 'poison'")->execute();
t(rateb_campaign_approve_settle($pdo, $cid, 1931)['code'] === 'settled' && ab_balance($pdo, 1931) === 400, 'L4.4 once the fault is removed the same campaign settles normally (100 charged once)');

// L5: approval vs cancellation race, 5 rounds. Exactly one outcome, money consistent.
$consistent = 0;
$incons = [];
for ($round = 1; $round <= 5; $round++) {
    $uid = 1950 + $round;
    ab_user($pdo, $uid, 500);
    $cid = ab_campaign($pdo, $uid);
    $res = ab_race([
        ['action' => 'approve', 'campaign_id' => $cid, 'user_id' => $uid, 'key' => 'a'],
        ['action' => 'cancel', 'campaign_id' => $cid, 'user_id' => $uid, 'mode' => 'cancelled'],
    ]);
    ab_note_retries('L5 approve vs cancel', $res);
    $a = ab_val($res[0]);
    $c = ab_val($res[1]);
    $row = ab_campaign_row($pdo, $cid);
    $bal = ab_balance($pdo, $uid);
    $approvedWon = ($a['code'] ?? '') === 'settled' && ($c['code'] ?? '') === 'already_settled' && $row['financial_status'] === 'settled' && $bal === 400 && ab_footprint($pdo, $cid) === [1, 1, 1];
    $cancelWon = ($c['code'] ?? '') === 'cancelled' && ($a['code'] ?? '') === 'campaign_cancelled' && $row['financial_status'] === 'cancelled_unbilled' && $bal === 500 && ab_footprint($pdo, $cid) === [0, 0, 0];
    if (($approvedWon xor $cancelWon) && !isset($res[0]['exception']) && !isset($res[1]['exception'])) {
        $consistent++;
    } else {
        $incons[] = "round$round a=" . json_encode($res[0]) . ' c=' . json_encode($res[1]) . " bal=$bal fin={$row['financial_status']}";
    }
}
t($consistent === 5, 'L5.1 approve-vs-cancel race: in all 5 rounds exactly one wins and the wallet matches (settled=-100, cancelled=0)', implode(' | ', $incons));

// L6: a late expense recorded while approval holds the lock cannot alter the frozen totals.
ab_user($pdo, 1961, 500);
$cid = ab_campaign($pdo, 1961);
$res = ab_race([
    ['action' => 'approve', 'campaign_id' => $cid, 'user_id' => 1961, 'key' => 'a'],
    ['action' => 'expense', 'entry' => ['user_id' => 1961, 'campaign_id' => $cid, 'stage' => 'image', 'provider' => 'openai', 'units' => 1, 'cost_basis' => 'provider_reported', 'cost_sar' => 7.0, 'idempotency_key' => ab_key('late_race', $cid)]],
]);
$st = $pdo->query("SELECT * FROM campaign_financial_settlements WHERE campaign_id = $cid")->fetch();
$late = $pdo->prepare("SELECT expense_category FROM campaign_preview_expenses WHERE idempotency_key LIKE 'late\\_race:%'");
$late->execute();
$cat = (string) $late->fetchColumn();
$confirmedFrozen = (float) $st['confirmed_provider_cost_sar'];
$preview = rateb_campaign_preview_expense_breakdown($pdo, $cid, 1961);
if ($cat === 'preview_marketing_expense') {
    // Expense legitimately landed BEFORE settlement: it must then be inside the frozen confirmed total.
    t(abs($confirmedFrozen - 7.0) < 0.0002, 'L6.1 expense that won the race is fully inside the frozen settlement (confirmed 7.0)', "frozen=$confirmedFrozen");
} else {
    t($cat === 'late_post_close_expense' && abs($confirmedFrozen) < 0.0002 && abs($preview['confirmed_sar']) < 0.0002, 'L6.1 expense that lost the race is late_post_close_expense and outside the frozen settlement', "cat=$cat frozen=$confirmedFrozen");
}
// A succeeded image that lands BEFORE settlement is a real extra image (+10 points); one that lands after is not billed.
$expectedPoints = $cat === 'preview_marketing_expense' ? POINTS_FULL + 10 : POINTS_FULL;
t((int) $st['agreed_points'] === $expectedPoints && ab_balance($pdo, 1961) === 500 - $expectedPoints && ab_footprint($pdo, $cid) === [1, 1, 1], 'L6.2 the approval charged exactly once, and exactly the points frozen in the settlement (110 if the expense won the race, else 100)', 'balance=' . ab_balance($pdo, 1961) . ' footprint=' . json_encode(ab_footprint($pdo, $cid)) . ' results=' . json_encode($res));

// L7: active-reservation protection with primary-key record locks.
ab_user($pdo, 1971, 500);
$cid = ab_campaign($pdo, 1971);
$pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status) VALUES (1971, ?, 'image', 'reserved')")->execute([$cid]);
$resv = (int) $pdo->lastInsertId();
$r7 = rateb_campaign_approve_settle($pdo, $cid, 1971);
t($r7['code'] === 'generation_in_progress' && ab_balance($pdo, 1971) === 500 && ab_footprint($pdo, $cid) === [0, 0, 0], 'L7.1 an open reservation still blocks approval (generation_in_progress, nothing charged)');
$uid = 1971;
foreach (['commit' => 'settled', 'rollback' => 'generation_in_progress'] as $end => $expected) {
    $holder->beginTransaction();
    $holder->prepare("UPDATE usage_events SET status = 'completed' WHERE id = ?")->execute([$resv]);
    $dir = ab_tmpdir();
    $w = [ab_spawn(['action' => 'approve', 'campaign_id' => $cid, 'user_id' => $uid], $dir, 'l7' . $end)];
    ab_wait_ready($w);
    ab_release($dir);
    usleep(1500000);
    $stillWaiting = !is_file($w[0]['job']['result']);
    $end === 'commit' ? $holder->commit() : $holder->rollBack();
    $res = ab_join($w);
    $expectedBalance = $expected === 'settled' ? 400 : 500;
    t($stillWaiting && ab_val($res[0])['code'] === $expected && !isset($res[0]['exception']) && ab_balance($pdo, $uid) === $expectedBalance, "L7.2.$end approval waits on a reservation being finalised by another transaction, then honours the outcome ($end -> $expected)", 'waited=' . var_export($stillWaiting, true) . ' ' . json_encode($res[0]));
    if ($end === 'commit') {
        $uid = 1972;
        ab_user($pdo, $uid, 500);
        $cid = ab_campaign($pdo, $uid);
        $pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status) VALUES (?, ?, 'image', 'reserved')")->execute([$uid, $cid]);
        $resv = (int) $pdo->lastInsertId();
    }
}

$mk = static function (string $sqlState, int $driverCode): PDOException {
    $e = new PDOException('synthetic');
    (new ReflectionProperty(Exception::class, 'code'))->setValue($e, $sqlState);
    $e->errorInfo = [$sqlState, $driverCode, 'synthetic'];
    return $e;
};
t(rateb_db_is_deadlock($mk('40001', 1213)) && rateb_db_is_deadlock($mk('HY000', 1213)), 'D0.1 SQLSTATE 40001 / error 1213 are classified as deadlocks');
t(!rateb_db_is_deadlock($mk('23000', 1062)) && !rateb_db_is_deadlock($mk('HY000', 1205)) && !rateb_db_is_deadlock(new RuntimeException('x', 1213)), 'D0.2 duplicate key, lock wait timeout and non-PDO errors are NOT retried as deadlocks');
t(rateb_db_is_lock_wait_timeout($mk('HY000', 1205)) && !rateb_db_is_lock_wait_timeout($mk('40001', 1213)) && !rateb_db_is_lock_wait_timeout($mk('23000', 1062)) && !rateb_db_is_lock_wait_timeout($mk('HY000', 2006)) && !rateb_db_is_lock_wait_timeout(new RuntimeException('x', 1205)), 'D0.3 only MySQL error 1205 is classified as a lock wait timeout (not 1213, 1062, 2006 or non-PDO errors)');

// D1: force a REAL InnoDB deadlock where approval is the victim (the holder carries far more undo,
// so InnoDB rolls the approval back). The approval must re-run as a whole new transaction and
// settle exactly once.
ab_user($pdo, 2001, 500);
$cid = ab_campaign($pdo, 2001);
$vj = ab_count($pdo, 'SELECT id FROM video_jobs WHERE campaign_id = ?', [$cid]);
$holder->beginTransaction();
$holder->exec('INSERT INTO ' . AB_MARKER . ' (created_at) SELECT NOW() FROM information_schema.COLLATIONS a, information_schema.COLLATIONS b LIMIT 3000');
$holder->prepare('SELECT id FROM video_jobs WHERE id = ? FOR UPDATE')->execute([$vj]);
$dir = ab_tmpdir();
$w = [ab_spawn(['action' => 'approve', 'campaign_id' => $cid, 'user_id' => 2001, 'key' => 'deadlock-victim'], $dir, 'dl1')];
ab_wait_ready($w);
ab_release($dir);
usleep(800000);
$workerBlocked = !is_file($w[0]['job']['result']);
$holderVictim = null;
try {
    // Approval holds the wallet row and waits for the video job: this closes the cycle.
    $holder->prepare('SELECT id FROM users WHERE id = 2001 FOR UPDATE')->execute();
    usleep(400000);
} catch (PDOException $e) {
    $holderVictim = $e->getMessage();
}
if ($holder->inTransaction()) {
    $holder->rollBack();
}
$res = ab_join($w);
ab_note_retries('D1 forced deadlock', $res);
$d = ab_val($res[0]);
t($workerBlocked && $holderVictim === null, 'D1.1 a real deadlock was formed and InnoDB chose the approval as the victim', 'blocked=' . var_export($workerBlocked, true) . ' holder_error=' . (string) $holderVictim);
t(!isset($res[0]['exception']) && $d['code'] === 'settled' && empty($d['duplicate']) && (int) ($res[0]['retries'] ?? 0) >= 1, 'D1.2 the deadlocked approval was retried as a whole transaction and settled (no exception surfaced)', json_encode($res[0]));
t(ab_balance($pdo, 2001) === 400 && ab_footprint($pdo, $cid) === [1, 1, 1] && ab_count($pdo, 'SELECT COUNT(*) FROM campaign_financial_settlements WHERE user_id = 2001') === 1, 'D1.3 the retry created no duplicate settlement: balance 400, exactly one usage / settlement / accounting row', 'balance=' . ab_balance($pdo, 2001) . ' footprint=' . json_encode(ab_footprint($pdo, $cid)));
$again = rateb_campaign_approve_settle($pdo, $cid, 2001, 'deadlock-victim');
t($again['code'] === 'already_settled' && ab_balance($pdo, 2001) === 400, 'D1.4 re-sending the same approval after the retried settlement deducts nothing more');
t(ab_count($pdo, 'SELECT COUNT(*) FROM ' . AB_MARKER) === 1, 'D1.5 the holder transaction (deadlock partner) was fully rolled back');

// ------------------------------------------------------------ 11. cancel / expire concurrency and lock wait timeouts
// C1: two campaigns of the SAME customer cancelled at the same moment (each with open reservations
// and a queued video job, so both cancellations write usage_events and video_jobs).
$c1ok = 0;
$c1detail = [];
for ($round = 1; $round <= 6; $round++) {
    $uid = 2100 + $round;
    ab_user($pdo, $uid, 500);
    $pair = [ab_campaign($pdo, $uid), ab_campaign($pdo, $uid)];
    foreach ($pair as $c) {
        for ($i = 0; $i < 2; $i++) {
            $pdo->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status) VALUES (?, ?, 'image', 'reserved')")->execute([$uid, $c]);
        }
        $pdo->prepare("INSERT INTO video_jobs (campaign_id, user_id, status, provider, storyboard) VALUES (?, ?, 'queued', 'fal', '[]')")->execute([$c, $uid]);
    }
    $res = ab_race(array_map(static fn (int $c): array => ['action' => 'cancel', 'campaign_id' => $c, 'user_id' => $uid, 'mode' => 'cancelled'], $pair));
    $good = !isset($res[0]['exception']) && !isset($res[1]['exception'])
        && ab_val($res[0])['code'] === 'cancelled' && ab_val($res[1])['code'] === 'cancelled'
        && ab_balance($pdo, $uid) === 500
        && ab_campaign_row($pdo, $pair[0])['financial_status'] === 'cancelled_unbilled' && ab_campaign_row($pdo, $pair[1])['financial_status'] === 'cancelled_unbilled'
        && ab_count($pdo, "SELECT COUNT(*) FROM usage_events WHERE user_id = ? AND status = 'reserved'", [$uid]) === 0
        && ab_count($pdo, "SELECT COUNT(*) FROM video_jobs WHERE user_id = ? AND status = 'queued'", [$uid]) === 0
        && ab_footprint($pdo, $pair[0]) === [0, 0, 0] && ab_footprint($pdo, $pair[1]) === [0, 0, 0];
    if ($good) {
        $c1ok++;
    } else {
        $c1detail[] = "round$round " . json_encode(array_map(static fn ($r) => $r['exception'] ?? ab_val($r)['code'], $res));
    }
}
t($c1ok === 6, 'C1 two concurrent cancellations of the same customer: both cancel cleanly in 6/6 rounds (0 points, reservations failed, jobs stopped, no exception)', implode(' | ', $c1detail));

// C2: expiry racing approval of the same campaign. Rounds 1-3 call the expire path directly,
// rounds 4-6 run the real expiration batch (cron path). Exactly one may win.
$c2ok = 0;
$c2detail = [];
for ($round = 1; $round <= 6; $round++) {
    $uid = 2200 + $round;
    ab_user($pdo, $uid, 500);
    $cid = ab_campaign($pdo, $uid);
    $pdo->prepare('UPDATE campaigns SET last_activity_at = DATE_SUB(NOW(), INTERVAL 100 HOUR), updated_at = DATE_SUB(NOW(), INTERVAL 100 HOUR) WHERE id = ?')->execute([$cid]);
    $expireJob = $round <= 3
        ? ['action' => 'cancel', 'campaign_id' => $cid, 'user_id' => $uid, 'mode' => 'expired']
        : ['action' => 'expire_batch'];
    $res = ab_race([['action' => 'approve', 'campaign_id' => $cid, 'user_id' => $uid, 'key' => 'a'], $expireJob]);
    ab_note_retries('C2 expire vs approve', $res);
    $a = ab_val($res[0]);
    $e = ab_val($res[1]);
    $row = ab_campaign_row($pdo, $cid);
    $bal = ab_balance($pdo, $uid);
    $expireClaimed = $round <= 3 ? ($e['code'] === 'expired') : in_array($cid, (array) ($e['campaign_ids'] ?? []), true);
    $approvedWon = $a['code'] === 'settled' && !$expireClaimed && $row['financial_status'] === 'settled' && $bal === 400 && ab_footprint($pdo, $cid) === [1, 1, 1];
    $expiredWon = $expireClaimed && $a['code'] === 'campaign_expired' && $row['financial_status'] === 'expired_unbilled' && $bal === 500 && ab_footprint($pdo, $cid) === [0, 0, 0];
    if (($approvedWon xor $expiredWon) && !isset($res[0]['exception']) && !isset($res[1]['exception'])) {
        $c2ok++;
        $c2detail[] = "round$round " . ($approvedWon ? 'approve' : 'expire');
    } else {
        $c2detail[] = "round$round INCONSISTENT a=" . json_encode($res[0]) . ' e=' . json_encode($res[1]) . " bal=$bal fin={$row['financial_status']}";
    }
}
t($c2ok === 6, 'C2 expiry racing approval: exactly one wins in 6/6 rounds and money matches (settled=-100, expired=0)', implode(' | ', $c2detail));

// T1: lock wait timeout BEFORE the debit (campaign row held elsewhere).
ab_user($pdo, 2301, 500);
$cid = ab_campaign($pdo, 2301);
$holder->beginTransaction();
$holder->prepare('SELECT id FROM campaigns WHERE id = ? FOR UPDATE')->execute([$cid]);
$res = ab_race([['action' => 'approve', 'campaign_id' => $cid, 'user_id' => 2301, 'lock_wait_timeout' => 2]]);
$holder->rollBack();
$x = $res[0]['exception'] ?? [];
$row = ab_campaign_row($pdo, $cid);
t(($x['driver_code'] ?? 0) === 1205 && ($res[0]['in_transaction_after'] ?? true) === false && ab_balance($pdo, 2301) === 500 && ab_footprint($pdo, $cid) === [0, 0, 0] && $row['financial_status'] === 'unsettled' && $row['agreed_points'] === null && (int) ($res[0]['retries'] ?? 0) === 0, 'T1 lock wait timeout before the debit: error 1205 surfaces (not retried as a deadlock), nothing charged, campaign unsettled, no open transaction', json_encode($res[0]));
t(rateb_campaign_approve_settle($pdo, $cid, 2301)['code'] === 'settled' && ab_balance($pdo, 2301) === 400 && ab_footprint($pdo, $cid) === [1, 1, 1], 'T1.b after the lock is released the approval settles once (100)');

// T2: lock wait timeout AFTER the debit: an uncommitted row holds the settlement usage key, so the
// approval's INSERT waits and times out while its wallet debit is already applied in-transaction.
ab_user($pdo, 2302, 500);
$cid = ab_campaign($pdo, 2302);
$holder->beginTransaction();
$holder->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status, idempotency_key) VALUES (2302, NULL, 'blocker', 'completed', ?)")->execute(['campaign_settle:' . $cid]);
$res = ab_race([['action' => 'approve', 'campaign_id' => $cid, 'user_id' => 2302, 'lock_wait_timeout' => 2]]);
$balanceBeforeRelease = ab_balance($pdo, 2302);
$holder->rollBack();
$x = $res[0]['exception'] ?? [];
$row = ab_campaign_row($pdo, $cid);
t(($x['driver_code'] ?? 0) === 1205 && ($res[0]['in_transaction_after'] ?? true) === false && $balanceBeforeRelease === 500 && ab_balance($pdo, 2302) === 500 && ab_footprint($pdo, $cid) === [0, 0, 0] && $row['financial_status'] === 'unsettled', 'T2 lock wait timeout AFTER the debit: the whole transaction rolls back (balance 500, no usage/settlement/accounting row, campaign unsettled)', json_encode($res[0]) . " bal_before_release=$balanceBeforeRelease");
t(rateb_campaign_approve_settle($pdo, $cid, 2302)['code'] === 'settled' && ab_balance($pdo, 2302) === 400 && ab_footprint($pdo, $cid) === [1, 1, 1], 'T2.b after the blocker is gone the approval settles once (100)');
$again1 = rateb_campaign_approve_settle($pdo, $cid, 2302);
$again2 = rateb_campaign_approve_settle($pdo, $cid, 2302, 'client-resend');
t($again1['code'] === 'already_settled' && $again2['code'] === 'already_settled' && ab_balance($pdo, 2302) === 400 && ab_footprint($pdo, $cid) === [1, 1, 1], 'T2.c resending the approval after the timeout-then-success never debits twice');

// ------------------------------------------------------------ 13. REAL HTTP endpoint (app/campaign/approve.php) under lock wait timeouts
// A separate throwaway database (<test db>_http) because the web bootstrap creates its own tables.
$httpSettings = array_merge($settings, ['name' => $settings['name'] . '_http']);
$pdo->exec('DROP DATABASE IF EXISTS `' . $httpSettings['name'] . '`');
$pdo->exec('CREATE DATABASE `' . $httpSettings['name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$hp = ab_connect($httpSettings);
ab_create_base($hp);
run_campaign_approval_billing_migration($hp);
ab_user($hp, 3001, 500);
$hcid = ab_campaign($hp, 3001);

$port = 18000 + random_int(0, 999);
$serverLog = ab_tmpdir() . DIRECTORY_SEPARATOR . 'php-server.log';
$serverEnv = array_merge(getenv(), [
    'RATEB_AI_DB_HOST' => $httpSettings['host'] . ';port=' . $httpSettings['port'],
    'RATEB_AI_DB_NAME' => $httpSettings['name'],
    'RATEB_AI_DB_USER' => $httpSettings['user'],
    'RATEB_AI_DB_PASSWORD' => $httpSettings['pass'],
    'RATEB_MAIL_ENABLED' => '0',
    'RATEB_AB_HTTP_TEST' => '1',
]);
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__, 2), __DIR__ . DIRECTORY_SEPARATOR . 'http-test-router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']],
    $serverPipes,
    dirname(__DIR__, 2),
    $serverEnv
);

/** @return array{status:int,body:string,headers:list<string>} */
function ab_http(string $method, string $url, array $post = [], string $cookie = '', string $accept = 'application/json'): array
{
    $headers = ['Accept: ' . $accept];
    if ($cookie !== '') {
        $headers[] = 'Cookie: ' . $cookie;
    }
    $opts = ['method' => $method, 'ignore_errors' => true, 'timeout' => 30, 'follow_location' => 0];
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $opts['content'] = http_build_query($post);
    }
    $opts['header'] = implode("\r\n", $headers);
    $body = @file_get_contents($url, false, stream_context_create(['http' => $opts]));
    $respHeaders = $http_response_header ?? [];
    $status = preg_match('#^HTTP/\S+\s+(\d{3})#', (string) ($respHeaders[0] ?? ''), $m) === 1 ? (int) $m[1] : 0;
    return ['status' => $status, 'body' => (string) $body, 'headers' => $respHeaders];
}

function ab_header(array $resp, string $name): string
{
    foreach ($resp['headers'] as $h) {
        if (stripos($h, $name . ':') === 0) {
            return trim(substr($h, strlen($name) + 1));
        }
    }
    return '';
}

$base = 'http://127.0.0.1:' . $port;
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    usleep(100000);
    $up = @fsockopen('127.0.0.1', $port) !== false;
}
$sess = ab_http('GET', $base . '/__ab_test_session?uid=3001');
$cookie = '';
foreach ($sess['headers'] as $h) {
    if (preg_match('/^Set-Cookie:\s*(rateb_ai_session=[^;]+)/i', $h, $cm) === 1) {
        $cookie = $cm[1];
    }
}
$csrf = trim($sess['body']);
$warm = ab_http('GET', $base . '/app/campaign/approve.php', [], $cookie);
t($up && $sess['status'] === 200 && $cookie !== '' && strlen($csrf) === 64 && $warm['status'] === 405, 'H0 local PHP server serves the real approve.php with a test session (GET -> 405)', "up=$up session={$sess['status']} warm={$warm['status']} " . substr($warm['body'], 0, 200));

$expectedBusy = ['ok' => false, 'error' => 'busy_retry', 'message' => 'النظام مشغول مؤقتاً، أعد المحاولة.'];
$approvePost = ['csrf_token' => $csrf, 'campaign_id' => $hcid, 'idempotency_key' => 'http-key-1', 'format' => 'json'];
$pdo->exec('SET GLOBAL innodb_lock_wait_timeout = 2');
try {
    $hh = ab_connect($httpSettings);

    // H1: 1205 BEFORE the debit (campaign row held by another transaction).
    $hh->beginTransaction();
    $hh->prepare('SELECT id FROM campaigns WHERE id = ? FOR UPDATE')->execute([$hcid]);
    $r1 = ab_http('POST', $base . '/app/campaign/approve.php', $approvePost, $cookie);
    $hh->rollBack();
    t($r1['status'] === 503 && json_decode($r1['body'], true) === $expectedBusy && ab_header($r1, 'Retry-After') === '2' && str_contains(ab_header($r1, 'Content-Type'), 'application/json'), 'H1 HTTP: lock wait timeout before the debit returns 503 with the exact busy_retry JSON', $r1['status'] . ' ' . substr($r1['body'], 0, 300));
    t(ab_balance($hp, 3001) === 500 && ab_footprint($hp, $hcid) === [0, 0, 0] && ab_campaign_row($hp, $hcid)['financial_status'] === 'unsettled', 'H1.b nothing charged and the campaign stays unsettled');

    // H2: 1205 AFTER the debit inside the transaction (settlement usage key held uncommitted).
    $hh->beginTransaction();
    $hh->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, status, idempotency_key) VALUES (3001, NULL, 'blocker', 'completed', ?)")->execute(['campaign_settle:' . $hcid]);
    $r2 = ab_http('POST', $base . '/app/campaign/approve.php', $approvePost, $cookie);
    $hh->rollBack();
    t($r2['status'] === 503 && json_decode($r2['body'], true) === $expectedBusy, 'H2 HTTP: lock wait timeout after the debit returns 503 busy_retry', $r2['status'] . ' ' . substr($r2['body'], 0, 300));
    t(ab_balance($hp, 3001) === 500 && ab_footprint($hp, $hcid) === [0, 0, 0] && ab_count($hp, 'SELECT COUNT(*) FROM operational_accounting_entries') === 0 && ab_count($hp, 'SELECT COUNT(*) FROM campaign_financial_settlements') === 0 && ab_campaign_row($hp, $hcid)['financial_status'] === 'unsettled', 'H2.b the debit was fully rolled back: balance 500, no settlement, no orphan accounting entry');

    // H3: the HTML form path also gets 503 with the same message.
    $hh->beginTransaction();
    $hh->prepare('SELECT id FROM campaigns WHERE id = ? FOR UPDATE')->execute([$hcid]);
    $r3 = ab_http('POST', $base . '/app/campaign/approve.php', ['csrf_token' => $csrf, 'campaign_id' => $hcid, 'idempotency_key' => 'http-key-1'], $cookie, 'text/html');
    $hh->rollBack();
    t($r3['status'] === 503 && str_contains(ab_header($r3, 'Content-Type'), 'text/html') && str_contains($r3['body'], 'النظام مشغول مؤقتاً، أعد المحاولة.') && ab_balance($hp, 3001) === 500, 'H3 HTTP form post: 503 page with the busy message, nothing charged', $r3['status'] . ' ' . substr($r3['body'], 0, 200));
} finally {
    $pdo->exec('SET GLOBAL innodb_lock_wait_timeout = 50');
}

// H4: the client resends the same approval after the 503s: it settles once, then stays idempotent.
$r4 = ab_http('POST', $base . '/app/campaign/approve.php', $approvePost, $cookie);
$r5 = ab_http('POST', $base . '/app/campaign/approve.php', $approvePost, $cookie);
$j4 = json_decode($r4['body'], true) ?: [];
$j5 = json_decode($r5['body'], true) ?: [];
t($r4['status'] === 200 && ($j4['code'] ?? '') === 'settled' && empty($j4['duplicate']), 'H4 HTTP: resending after 503 settles normally (200 settled)', $r4['status'] . ' ' . substr($r4['body'], 0, 300));
t($r5['status'] === 200 && ($j5['code'] ?? '') === 'already_settled' && !empty($j5['duplicate']) && ab_balance($hp, 3001) === 400 && ab_footprint($hp, $hcid) === [1, 1, 1] && ab_count($hp, 'SELECT COUNT(*) FROM campaign_financial_settlements') === 1 && ab_count($hp, 'SELECT COUNT(*) FROM operational_accounting_entries') === 1, 'H4.b a further resend is already_settled: exactly one debit (balance 400), one settlement, one accounting entry', $r5['status'] . ' bal=' . ab_balance($hp, 3001));

// ------------------------------------------------------------ 14. REAL HTTP campaign package download (app/campaign/package.php)
// Synthetic campaigns only: no media file exists on disk, so every archive holds just the generated manifest.
$hp->exec('ALTER TABLE campaign_media ADD COLUMN IF NOT EXISTS original_name VARCHAR(255) NULL, ADD COLUMN IF NOT EXISTS stored_name VARCHAR(255) NULL, ADD COLUMN IF NOT EXISTS bytes BIGINT UNSIGNED NULL, ADD COLUMN IF NOT EXISTS mime VARCHAR(100) NULL');
$hp->exec('ALTER TABLE campaigns ADD COLUMN IF NOT EXISTS target_customer VARCHAR(255) NULL, ADD COLUMN IF NOT EXISTS objective VARCHAR(500) NULL');
ab_user($hp, 3002, 500);
$hp->exec('UPDATE users SET credits_balance = 0 WHERE id = 3001');
$pkg = static fn (int $campaignId): array => ab_http('GET', $base . '/app/campaign/package.php?id=' . $campaignId, [], $cookie, '*/*');
$isZip = static fn (array $r): bool => $r['status'] === 200 && str_contains(ab_header($r, 'Content-Type'), 'application/zip') && str_starts_with($r['body'], "PK\x03\x04");
$p1 = $pkg($hcid);
t($isZip($p1) && ab_balance($hp, 3001) === 0, 'P1 a campaign approved and settled downloads its original package at a 0-point balance', $p1['status'] . ' ' . ab_header($p1, 'Content-Type') . ' ' . substr($p1['body'], 0, 200));
$unsettledCid = ab_campaign($hp, 3001);
$p2 = $pkg($unsettledCid);
t($p2['status'] === 302 && ab_header($p2, 'Location') === '/campaign.php?id=' . $unsettledCid . '#ready' && !str_contains($p2['body'], 'PK'), 'P2 an unapproved campaign never streams the original package (redirects to the watermarked preview page)', $p2['status'] . ' ' . ab_header($p2, 'Location'));
$hp->exec('UPDATE users SET credits_balance = 500 WHERE id = 3001');
$p2b = $pkg($unsettledCid);
t($p2b['status'] === 302 && !str_contains($p2b['body'], 'PK'), 'P2.b a high wallet balance does not unlock an unapproved campaign', (string) $p2b['status']);
$hp->exec('UPDATE users SET credits_balance = 0 WHERE id = 3001');
$foreignCid = ab_campaign($hp, 3002);
$hp->exec("UPDATE campaigns SET status = 'completed', financial_status = 'historically_settled' WHERE id = " . $foreignCid);
$p3 = $pkg($foreignCid);
t($p3['status'] === 404 && !str_contains($p3['body'], 'PK'), "P3 another customer's paid campaign returns 404: ownership cannot be bypassed", (string) $p3['status']);
$histCid = ab_campaign($hp, 3001);
$hp->exec("UPDATE campaigns SET status = 'completed', financial_status = 'historically_settled' WHERE id = " . $histCid);
$p4 = $pkg($histCid);
t($isZip($p4), 'P4 a historically paid campaign keeps its download right at 0 points', $p4['status'] . ' ' . substr($p4['body'], 0, 200));
$hp->prepare("INSERT INTO usage_events (user_id, campaign_id, operation, units, status, event_type, credits_deducted) VALUES (3001, ?, 'ai_image', 1, 'completed', 'ai_image', 10), (3001, ?, 'text_campaign', 1, 'completed', 'text_campaign', 5)")->execute([$histCid, $histCid]);
$p4b = $pkg($histCid);
t($isZip($p4b) && ab_balance($hp, 3001) === 0, 'P4.b a campaign paid under the legacy per-item model still downloads at 0 points (the old balance >= 1 gate is gone)', $p4b['status'] . ' ' . ab_header($p4b, 'Location'));
$cancelledCid = ab_campaign($hp, 3001);
t(rateb_campaign_cancel_or_expire($hp, $cancelledCid, 3001, 'cancelled')['code'] === 'cancelled', 'P5.a seed: a cancelled campaign');
$p5 = $pkg($cancelledCid);
t($p5['status'] === 302 && !str_contains($p5['body'], 'PK'), 'P5 a cancelled campaign never streams the original package', (string) $p5['status']);
t(ab_balance($hp, 3001) === 0 && ab_balance($hp, 3002) === 500 && ab_footprint($hp, $hcid) === [1, 1, 1], 'P6 downloading never charged or settled anything');

// ------------------------------------------------------------ 15. REAL HTTP retired legacy approval endpoints
$hp->exec('UPDATE users SET credits_balance = 500 WHERE id = 3001');
$legacyCid = ab_campaign($hp, 3001);
$hp->prepare("INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'strategy', ?, 'draft')")->execute([$legacyCid, json_encode(['summary' => 'S'])]);
$heldIds = [];
foreach ([$legacyCid, $hcid] as $cidForHold) {
    $hp->prepare("INSERT INTO campaign_media (user_id, campaign_id, kind, source, original_name, stored_name) VALUES (3001, ?, 'image', 'ai', 'hold-legacy.png', 'legacy.png')")->execute([$cidForHold]);
    $heldIds[$cidForHold] = (int) $hp->lastInsertId();
}
$hp->prepare("INSERT INTO campaign_media (user_id, campaign_id, kind, source, original_name, stored_name) VALUES (3002, ?, 'image', 'ai', 'hold-foreign.png', 'foreign.png')")->execute([$foreignCid]);
$foreignMediaId = (int) $hp->lastInsertId();
$usageBefore = ab_count($hp, 'SELECT COUNT(*) FROM usage_events');
$videoApprovedBefore = ab_count($hp, "SELECT COUNT(*) FROM video_jobs WHERE approval_status = 'approved'");
$ledgerBefore = ab_total_ledger_rows($hp);
$l1 = ab_http('POST', $base . '/app/campaign/approve-pending.php', ['csrf_token' => $csrf, 'campaign_id' => $legacyCid], $cookie, 'text/html');
$l2 = ab_http('POST', $base . '/app/media/approve-image.php', ['csrf_token' => $csrf, 'id' => $heldIds[$legacyCid]], $cookie, 'text/html');
t($l1['status'] === 302 && ab_header($l1, 'Location') === '/campaign.php?id=' . $legacyCid . '#ready' && $l2['status'] === 302, 'L1 both retired endpoints only redirect to the campaign approval page', $l1['status'] . ' ' . ab_header($l1, 'Location') . ' / ' . $l2['status']);
t(ab_balance($hp, 3001) === 500 && ab_count($hp, 'SELECT COUNT(*) FROM usage_events') === $usageBefore && ab_total_ledger_rows($hp) === $ledgerBefore, 'L2 the retired endpoints debit nothing and write no usage or ledger row on an unapproved campaign');
t(ab_count($hp, "SELECT COUNT(*) FROM campaign_media WHERE original_name LIKE 'hold-%'") === 3 && ab_count($hp, "SELECT COUNT(*) FROM campaign_outputs WHERE campaign_id = ? AND approval_status = 'approved'", [$legacyCid]) === 0
    && ab_count($hp, "SELECT COUNT(*) FROM video_jobs WHERE approval_status = 'approved'") === $videoApprovedBefore && ab_campaign_row($hp, $legacyCid)['financial_status'] === 'unsettled', 'L3 nothing is approved or unlocked without settlement: held media, outputs, and video jobs are untouched');
$l3 = ab_http('POST', $base . '/app/campaign/approve-pending.php', ['csrf_token' => $csrf, 'campaign_id' => $hcid], $cookie, 'text/html');
$l4 = ab_http('POST', $base . '/app/media/approve-image.php', ['csrf_token' => $csrf, 'id' => $heldIds[$hcid]], $cookie, 'text/html');
t($l3['status'] === 302 && $l4['status'] === 302 && ab_balance($hp, 3001) === 500 && ab_footprint($hp, $hcid) === [1, 1, 1]
    && ab_count($hp, "SELECT COUNT(*) FROM usage_events WHERE campaign_id = ? AND operation IN ('text_campaign','ai_image','saudi_voice','video_storyboard')", [$hcid]) === 0, 'L4 no double debit: the retired endpoints charge nothing on an already settled campaign');
$l5 = ab_http('POST', $base . '/app/media/approve-image.php', ['csrf_token' => $csrf, 'id' => $foreignMediaId], $cookie, 'text/html');
$l6 = ab_http('POST', $base . '/app/campaign/approve-pending.php', ['campaign_id' => $legacyCid], $cookie, 'text/html');
t($l5['status'] === 404 && $l6['status'] !== 302 && ab_balance($hp, 3002) === 500 && ab_balance($hp, 3001) === 500, "L5 another customer's media returns 404 and a post without CSRF is refused; nothing charged", $l5['status'] . ' / ' . $l6['status']);
$hp->prepare('UPDATE users SET credits_balance = 500 WHERE id = 3001')->execute();
$a1 = rateb_campaign_approve_settle($hp, $legacyCid, 3001);
t($a1['code'] === 'settled' && ab_balance($hp, 3001) === 500 - POINTS_FULL && ab_footprint($hp, $legacyCid) === [1, 1, 1], 'L6 after the retired endpoints, the new approval still charges exactly once at the full quote', json_encode($a1));

proc_terminate($server);
proc_close($server);
$hp = null;
$hh = null;
$pdo->exec('DROP DATABASE IF EXISTS `' . $httpSettings['name'] . '`');

// ------------------------------------------------------------ 12. global financial invariants over the whole run
t(ab_count($pdo, 'SELECT COUNT(*) FROM users WHERE credits_balance < 0') === 0, 'G1 no customer balance is negative anywhere');
t(ab_count($pdo, 'SELECT COUNT(*) FROM (SELECT campaign_id FROM campaign_financial_settlements GROUP BY campaign_id HAVING COUNT(*) > 1) d') === 0, 'G2 no campaign has more than one settlement');
t(ab_count($pdo, "SELECT COUNT(*) FROM (SELECT campaign_id FROM usage_events WHERE operation = 'campaign_approval' GROUP BY campaign_id HAVING COUNT(*) > 1) d") === 0, 'G3 no campaign was debited more than once (one campaign_approval usage event max)');
t(ab_count($pdo, "SELECT COUNT(*) FROM campaign_financial_settlements s LEFT JOIN usage_events u ON u.id = s.usage_id AND u.operation = 'campaign_approval' WHERE u.id IS NULL OR u.credits_deducted <> s.agreed_points") === 0, 'G4 every settlement has exactly its usage debit with the same points');
t(ab_count($pdo, "SELECT COUNT(*) FROM campaigns c LEFT JOIN campaign_financial_settlements s ON s.campaign_id = c.id WHERE (c.financial_status = 'settled') <> (s.id IS NOT NULL)") === 0, 'G5 campaign financial_status = settled exactly when a settlement row exists');
t(ab_count($pdo, "SELECT COUNT(*) FROM operational_accounting_entries o LEFT JOIN campaign_financial_settlements s ON s.accounting_entry_id = o.id WHERE s.id IS NULL") === 0, 'G6 no orphan accounting entry without a settlement');
t(ab_count($pdo, "SELECT COUNT(*) FROM campaigns WHERE financial_status IN ('cancelled_unbilled','expired_unbilled') AND id IN (SELECT campaign_id FROM usage_events WHERE operation = 'campaign_approval')") === 0, 'G7 no cancelled or expired campaign carries a debit');

$deadlocksAtEnd = (int) ($pdo->query("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")->fetch(PDO::FETCH_NUM)[1] ?? -1);
echo 'SERVER_DEADLOCKS_DURING_RUN=' . ($deadlocksAtEnd - $deadlocksAtStart) . PHP_EOL;
ksort($GLOBALS['ab_errors']);
echo 'WORKER_ERRORS(sqlstate/driver)=' . json_encode($GLOBALS['ab_errors']) . PHP_EOL;

// ------------------------------------------------------------ retry report
$totalRetries = array_sum($GLOBALS['ab_retries']) + rateb_campaign_approval_deadlock_retries();
foreach ($GLOBALS['ab_retries'] as $section => $n) {
    echo 'RETRIES ' . $section . ' = ' . $n . PHP_EOL;
}
echo 'RETRIES in-process (sequential calls) = ' . rateb_campaign_approval_deadlock_retries() . PHP_EOL;
echo 'RETRIES_TOTAL=' . $totalRetries . PHP_EOL;

// ------------------------------------------------------------ result
echo PHP_EOL . 'CHECKS_PASSED=' . $GLOBALS['ab_pass'] . ' CHECKS_FAILED=' . $GLOBALS['ab_fail'] . PHP_EOL;
if ($GLOBALS['ab_fail'] > 0) {
    echo 'FAILED: ' . implode('; ', $GLOBALS['ab_failures']) . PHP_EOL;
    exit(1);
}
echo 'RESULT=PASS' . PHP_EOL;
exit(0);
