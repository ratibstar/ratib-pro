<?php
declare(strict_types=1);

/**
 * Explicit schema migration & historical backfill for RATEB AI campaign approval-based billing.
 *
 * IMPORTANT:
 * - Never invoked automatically during customer web bootstrap.
 * - Execute explicitly via cli/migrate-campaign-approval-billing.php after deployment approval.
 * - Preserves all existing customer balances, historical transactions, plans, and prices.
 * - Backfills pre-existing ready/completed campaigns as historically_settled (0 new charges).
 * - Distinguishes 'estimated' vs 'provider_reported' costs via cost_basis.
 *
 * @return array<string,mixed>
 */
function run_campaign_approval_billing_migration(PDO $pdo): array
{
    if ($pdo->inTransaction()) {
        throw new RuntimeException('Cannot run DDL migration inside an active transaction.');
    }

    $campaignColumns = [];
    $colStmt = $pdo->query('SHOW COLUMNS FROM campaigns');
    foreach ($colStmt ? $colStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $campaignColumns[(string) $row['Field']] = strtolower((string) ($row['Type'] ?? ''));
    }

    $hadFinancialStatus = isset($campaignColumns['financial_status']);
    $alterClauses = [];

    if (isset($campaignColumns['status']) && str_starts_with($campaignColumns['status'], 'enum(')) {
        $alterClauses[] = "MODIFY COLUMN status VARCHAR(32) NOT NULL DEFAULT 'draft'";
    }

    $campaignAdd = [
        'approval_status' => "ADD COLUMN approval_status VARCHAR(24) NOT NULL DEFAULT 'preview'",
        'financial_status' => "ADD COLUMN financial_status VARCHAR(24) NOT NULL DEFAULT 'unsettled'",
        'agreed_points' => 'ADD COLUMN agreed_points INT UNSIGNED NULL',
        'approved_at' => 'ADD COLUMN approved_at DATETIME NULL',
        'cancelled_at' => 'ADD COLUMN cancelled_at DATETIME NULL',
        'expired_at' => 'ADD COLUMN expired_at DATETIME NULL',
        'settled_usage_id' => 'ADD COLUMN settled_usage_id BIGINT UNSIGNED NULL',
        'last_activity_at' => 'ADD COLUMN last_activity_at DATETIME NULL',
    ];
    foreach ($campaignAdd as $col => $clause) {
        if (!isset($campaignColumns[$col])) {
            $alterClauses[] = $clause;
        }
    }

    // Single combined ALTER TABLE on campaigns to minimize metadata lock duration.
    if ($alterClauses !== []) {
        $pdo->exec('ALTER TABLE campaigns ' . implode(', ', $alterClauses));
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS campaign_preview_expenses (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        campaign_id BIGINT UNSIGNED NOT NULL,
        usage_id BIGINT UNSIGNED NULL,
        video_job_id BIGINT UNSIGNED NULL,
        stage VARCHAR(32) NOT NULL,
        provider VARCHAR(32) NOT NULL,
        model VARCHAR(64) NULL,
        units INT UNSIGNED NOT NULL DEFAULT 1,
        seconds INT UNSIGNED NULL,
        cost_usd DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        cost_basis VARCHAR(20) NOT NULL DEFAULT 'estimated',
        attempt_status VARCHAR(20) NOT NULL DEFAULT 'succeeded',
        expense_category VARCHAR(32) NOT NULL DEFAULT 'preview_marketing_expense',
        idempotency_key VARCHAR(96) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_preview_expense_key (idempotency_key),
        KEY campaign_user (campaign_id, user_id),
        KEY usage_id (usage_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $expCols = [];
    $expStmt = $pdo->query('SHOW COLUMNS FROM campaign_preview_expenses');
    foreach ($expStmt ? $expStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $expCols[(string) $row['Field']] = true;
    }
    $expAlter = [];
    if (!isset($expCols['cost_basis'])) {
        $expAlter[] = "ADD COLUMN cost_basis VARCHAR(20) NOT NULL DEFAULT 'estimated'";
    }
    if (!isset($expCols['attempt_status'])) {
        $expAlter[] = "ADD COLUMN attempt_status VARCHAR(20) NOT NULL DEFAULT 'succeeded'";
    }
    if ($expAlter !== []) {
        $pdo->exec('ALTER TABLE campaign_preview_expenses ' . implode(', ', $expAlter));
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS operational_accounting_entries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        campaign_id BIGINT UNSIGNED NOT NULL,
        usage_id BIGINT UNSIGNED NOT NULL,
        entry_type VARCHAR(40) NOT NULL,
        agreed_points INT UNSIGNED NOT NULL,
        operational_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        revenue_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        provider_preview_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        confirmed_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        estimated_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        cost_basis VARCHAR(20) NOT NULL DEFAULT 'estimated',
        profit_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        idempotency_key VARCHAR(96) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_op_entry_key (idempotency_key),
        UNIQUE KEY uniq_campaign_entry (campaign_id, entry_type),
        KEY user_campaign (user_id, campaign_id),
        KEY usage_id (usage_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $opCols = [];
    $opStmt = $pdo->query('SHOW COLUMNS FROM operational_accounting_entries');
    foreach ($opStmt ? $opStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $opCols[(string) $row['Field']] = true;
    }
    $opAlter = [];
    if (!isset($opCols['confirmed_provider_cost_sar'])) {
        $opAlter[] = 'ADD COLUMN confirmed_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000';
    }
    if (!isset($opCols['estimated_provider_cost_sar'])) {
        $opAlter[] = 'ADD COLUMN estimated_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000';
    }
    if (!isset($opCols['cost_basis'])) {
        $opAlter[] = "ADD COLUMN cost_basis VARCHAR(20) NOT NULL DEFAULT 'estimated'";
    }
    if ($opAlter !== []) {
        $pdo->exec('ALTER TABLE operational_accounting_entries ' . implode(', ', $opAlter));
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS campaign_financial_settlements (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        campaign_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        usage_id BIGINT UNSIGNED NOT NULL,
        accounting_entry_id BIGINT UNSIGNED NOT NULL,
        approved_video_job_id BIGINT UNSIGNED NULL,
        agreed_points INT UNSIGNED NOT NULL,
        revenue_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        confirmed_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        estimated_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        cost_basis VARCHAR(20) NOT NULL DEFAULT 'estimated',
        operational_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        profit_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
        status VARCHAR(24) NOT NULL DEFAULT 'settled',
        idempotency_key VARCHAR(96) NOT NULL,
        settled_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_settlement_campaign (campaign_id),
        UNIQUE KEY uniq_settlement_key (idempotency_key),
        KEY user_settled (user_id, settled_at),
        KEY usage_id (usage_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $stCols = [];
    $stStmt = $pdo->query('SHOW COLUMNS FROM campaign_financial_settlements');
    foreach ($stStmt ? $stStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
        $stCols[(string) $row['Field']] = true;
    }
    $stAlter = [];
    if (!isset($stCols['confirmed_provider_cost_sar'])) {
        $stAlter[] = 'ADD COLUMN confirmed_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000';
    }
    if (!isset($stCols['estimated_provider_cost_sar'])) {
        $stAlter[] = 'ADD COLUMN estimated_provider_cost_sar DECIMAL(10,4) NOT NULL DEFAULT 0.0000';
    }
    if (!isset($stCols['cost_basis'])) {
        $stAlter[] = "ADD COLUMN cost_basis VARCHAR(20) NOT NULL DEFAULT 'estimated'";
    }
    if ($stAlter !== []) {
        $pdo->exec('ALTER TABLE campaign_financial_settlements ' . implode(', ', $stAlter));
    }

    // Keeps historical "last modified" timestamps intact despite ON UPDATE CURRENT_TIMESTAMP.
    $keepUpdatedAt = isset($campaignColumns['updated_at']) ? ', updated_at = updated_at' : '';

    // Backfill historically ready/completed campaigns so existing customers keep full access with 0 re-billing.
    $backfillReady = $pdo->prepare(
        "UPDATE campaigns
         SET approval_status = 'approved',
             financial_status = 'historically_settled',
             approved_at = COALESCE(approved_at, updated_at, created_at, NOW()),
             last_activity_at = COALESCE(last_activity_at, updated_at, created_at, NOW())" . $keepUpdatedAt . "
         WHERE status IN ('ready', 'completed')
           AND financial_status = 'unsettled'"
    );
    $backfillReady->execute();
    $historicallySettledCount = $backfillReady->rowCount();

    // Give pre-existing draft/in_progress campaigns a safe grace timestamp from migration time so they are not mass-expired.
    $graceDrafts = $pdo->prepare(
        "UPDATE campaigns
         SET last_activity_at = NOW()" . $keepUpdatedAt . "
         WHERE status IN ('draft', 'in_progress')
           AND last_activity_at IS NULL"
    );
    $graceDrafts->execute();
    $graceDraftsCount = $graceDrafts->rowCount();

    return [
        'ok' => true,
        'initial_migration' => !$hadFinancialStatus,
        'campaigns_altered' => count($alterClauses),
        'historically_settled_campaigns' => $historicallySettledCount,
        'legacy_drafts_graced' => $graceDraftsCount,
    ];
}

function ensure_campaign_approval_billing_schema(PDO $pdo): void
{
    static $doneByConn = [];
    $connId = spl_object_id($pdo);
    if (!empty($doneByConn[$connId]) || $pdo->inTransaction()) {
        return;
    }
    $doneByConn[$connId] = true;
    run_campaign_approval_billing_migration($pdo);
}
