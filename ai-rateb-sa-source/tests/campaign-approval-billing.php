<?php
declare(strict_types=1);

/**
 * Offline security & transactional test suite for RATEB AI Campaign Approval-Based Billing.
 * Executes 100% in-memory with zero external API calls, zero spending, and zero DB mutations.
 */

require_once __DIR__ . '/../app/campaign/approval-billing.php';
require_once __DIR__ . '/../app/watermark.php';

final class ApprovalBillingMemoryPdo extends PDO
{
    /** @var array<int,array<string,mixed>> */
    public array $users = [];
    /** @var array<int,array<string,mixed>> */
    public array $plans = [];
    /** @var array<int,array<string,mixed>> */
    public array $subscriptions = [];
    /** @var array<int,array<string,mixed>> */
    public array $campaigns = [];
    /** @var array<int,array<string,mixed>> */
    public array $campaignOutputs = [];
    /** @var array<int,array<string,mixed>> */
    public array $campaignMedia = [];
    /** @var array<int,array<string,mixed>> */
    public array $videoJobs = [];
    /** @var array<int,array<string,mixed>> */
    public array $usageEvents = [];
    /** @var array<int,array<string,mixed>> */
    public array $previewExpenses = [];
    /** @var array<int,array<string,mixed>> */
    public array $accountingEntries = [];
    /** @var array<int,array<string,mixed>> */
    public array $settlements = [];

    public int $seq = 100;
    public string $injectFailureOn = '';
    private ?array $txSnapshot = null;
    private int $lastId = 0;

    public function __construct()
    {
    }

    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return 'mysql';
        }
        return null;
    }

    public function beginTransaction(): bool
    {
        if ($this->txSnapshot !== null) {
            throw new PDOException('Nested transaction not allowed');
        }
        $this->txSnapshot = [
            $this->users,
            $this->campaigns,
            $this->campaignOutputs,
            $this->campaignMedia,
            $this->videoJobs,
            $this->usageEvents,
            $this->previewExpenses,
            $this->accountingEntries,
            $this->settlements,
            $this->seq,
            $this->lastId,
        ];
        return true;
    }

    public function commit(): bool
    {
        $this->txSnapshot = null;
        return true;
    }

    public function rollBack(): bool
    {
        if ($this->txSnapshot !== null) {
            [
                $this->users,
                $this->campaigns,
                $this->campaignOutputs,
                $this->campaignMedia,
                $this->videoJobs,
                $this->usageEvents,
                $this->previewExpenses,
                $this->accountingEntries,
                $this->settlements,
                $this->seq,
                $this->lastId,
            ] = $this->txSnapshot;
        }
        $this->txSnapshot = null;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->txSnapshot !== null;
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->lastId;
    }

    public function setLastId(int $id): void
    {
        $this->lastId = $id;
    }

    public function exec(string $statement): int|false
    {
        return 0;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = $this->prepare($query);
        $stmt->execute();
        return $stmt;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $norm = preg_replace('/\s+/', ' ', trim($query)) ?? '';
        return new ApprovalBillingMemoryStmt($this, $norm);
    }
}

final class ApprovalBillingMemoryStmt extends PDOStatement
{
    /** @var list<array<string,mixed>> */
    private array $rows = [];
    private int $cursor = 0;
    private int $affected = 0;

    public function __construct(private ApprovalBillingMemoryPdo $db, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $p = array_values($params ?? []);
        $db = $this->db;
        $this->rows = [];
        $this->cursor = 0;
        $this->affected = 0;

        if ($db->injectFailureOn !== '' && str_contains($this->sql, $db->injectFailureOn)) {
            throw new PDOException('Injected DB failure on ' . $db->injectFailureOn);
        }

        // Plan lock & pricing lookup.
        if (str_starts_with($this->sql, 'SELECT s.id AS subscription_id, s.plan_id')) {
            $uid = (int) $p[0];
            foreach (array_reverse($db->subscriptions) as $sub) {
                if ((int) $sub['user_id'] === $uid && (string) $sub['status'] === 'active') {
                    $plan = $db->plans[(int) $sub['plan_id']] ?? null;
                    if ($plan) {
                        $this->rows = [array_merge($plan, [
                            'subscription_id' => $sub['id'],
                            'plan_id' => $sub['plan_id'],
                            'period_end' => $sub['period_end'],
                        ])];
                        break;
                    }
                }
            }
            return true;
        }

        if ($this->sql === 'SELECT code, price_sar, is_active, name_ar, name_en FROM plans WHERE code = ? LIMIT 1') {
            foreach ($db->plans as $pl) {
                if ((string) $pl['code'] === (string) $p[0]) {
                    $this->rows = [[
                        'code' => $pl['code'],
                        'price_sar' => $pl['price_sar'],
                        'is_active' => $pl['is_active'],
                        'name_ar' => $pl['name_ar'],
                        'name_en' => $pl['name_en'],
                    ]];
                    break;
                }
            }
            return true;
        }

        if ($this->sql === "SELECT price_sar FROM plans WHERE code = 'starter' LIMIT 1") {
            foreach ($db->plans as $pl) {
                if ((string) $pl['code'] === 'starter') {
                    $this->rows = [['price_sar' => $pl['price_sar']]];
                    break;
                }
            }
            return true;
        }

        // Preview reservation open & close.
        if ($this->sql === "INSERT INTO usage_events (user_id, campaign_id, operation, units, seconds, status) VALUES (?, ?, ?, 1, ?, 'reserved')") {
            $id = ++$db->seq;
            $db->usageEvents[$id] = [
                'id' => $id,
                'user_id' => (int) $p[0],
                'campaign_id' => $p[1] !== null ? (int) $p[1] : null,
                'operation' => (string) $p[2],
                'units' => 1,
                'seconds' => $p[3] !== null ? (int) $p[3] : null,
                'status' => 'reserved',
                'cost_sar' => null,
                'idempotency_key' => null,
                'event_type' => null,
                'credits_deducted' => 0,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
            $db->setLastId($id);
            $this->affected = 1;
            return true;
        }

        if ($this->sql === "UPDATE usage_events SET status = ? WHERE id = ? AND status = 'reserved'") {
            $id = (int) $p[1];
            if (isset($db->usageEvents[$id]) && $db->usageEvents[$id]['status'] === 'reserved') {
                $db->usageEvents[$id]['status'] = (string) $p[0];
                $this->affected = 1;
            }
            return true;
        }

        if ($this->sql === "UPDATE usage_events SET status = 'failed' WHERE campaign_id = ? AND user_id = ? AND status = 'reserved' AND credits_deducted = 0") {
            foreach ($db->usageEvents as $id => $ev) {
                if ((int) ($ev['campaign_id'] ?? 0) === (int) $p[0]
                    && (int) $ev['user_id'] === (int) $p[1]
                    && $ev['status'] === 'reserved'
                    && (int) $ev['credits_deducted'] === 0) {
                    $db->usageEvents[$id]['status'] = 'failed';
                    $this->affected++;
                }
            }
            return true;
        }

        // Active generation checks.
        if (str_starts_with($this->sql, "SELECT id FROM video_jobs WHERE campaign_id = ? AND user_id = ? AND status IN ('queued', 'processing')")) {
            foreach ($db->videoJobs as $vj) {
                if ((int) $vj['campaign_id'] === (int) $p[0]
                    && (int) $vj['user_id'] === (int) $p[1]
                    && in_array((string) $vj['status'], ['queued', 'processing'], true)) {
                    $this->rows = [['id' => $vj['id']]];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($this->sql, "SELECT id FROM usage_events WHERE campaign_id = ? AND user_id = ? AND status = 'reserved'")) {
            foreach ($db->usageEvents as $ev) {
                if ((int) ($ev['campaign_id'] ?? 0) === (int) $p[0]
                    && (int) $ev['user_id'] === (int) $p[1]
                    && (string) $ev['status'] === 'reserved') {
                    $this->rows = [['id' => $ev['id']]];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($this->sql, "SELECT id FROM usage_events WHERE id IN (")) {
            foreach ($db->usageEvents as $ev) {
                if (in_array((int) $ev['id'], array_map('intval', $p), true) && (string) $ev['status'] === 'reserved') {
                    $this->rows = [['id' => $ev['id']]];
                    break;
                }
            }
            return true;
        }

        // Campaign lookups & activity touch.
        if (in_array($this->sql, [
            'SELECT * FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1',
            'SELECT * FROM campaigns WHERE id = ? AND user_id = ? LIMIT 1 FOR UPDATE',
            'SELECT * FROM campaigns WHERE id = ? AND user_id = ?',
            'SELECT * FROM campaigns WHERE id = ? AND user_id = ? FOR UPDATE',
        ], true)) {
            $camp = $db->campaigns[(int) $p[0]] ?? null;
            if ($camp && (int) $camp['user_id'] === (int) $p[1]) {
                $this->rows = [$camp];
            }
            return true;
        }

        if (str_starts_with($this->sql, 'UPDATE campaigns SET last_activity_at = NOW(), updated_at = NOW() WHERE id = ? AND user_id = ?')) {
            $cid = (int) $p[0];
            if (isset($db->campaigns[$cid]) && (int) $db->campaigns[$cid]['user_id'] === (int) $p[1] && (string) ($db->campaigns[$cid]['financial_status'] ?? 'unsettled') === 'unsettled') {
                $db->campaigns[$cid]['last_activity_at'] = gmdate('Y-m-d H:i:s');
                $this->affected = 1;
            }
            return true;
        }

        // Preview expenses.
        if (str_starts_with($this->sql, 'SELECT id FROM campaign_preview_expenses WHERE idempotency_key = ? LIMIT 1')) {
            foreach ($db->previewExpenses as $exp) {
                if ((string) $exp['idempotency_key'] === (string) $p[0]) {
                    $this->rows = [['id' => $exp['id']]];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($this->sql, 'INSERT INTO campaign_preview_expenses')) {
            $idempKey = (string) $p[14];
            foreach ($db->previewExpenses as $exp) {
                if ((string) $exp['idempotency_key'] === $idempKey) {
                    throw new PDOException('Duplicate preview expense key', 23000);
                }
            }
            $id = ++$db->seq;
            $db->previewExpenses[$id] = [
                'id' => $id,
                'user_id' => (int) $p[0],
                'campaign_id' => (int) $p[1],
                'usage_id' => $p[2] !== null ? (int) $p[2] : null,
                'video_job_id' => $p[3] !== null ? (int) $p[3] : null,
                'stage' => (string) $p[4],
                'provider' => (string) $p[5],
                'model' => $p[6],
                'units' => (int) $p[7],
                'seconds' => $p[8] !== null ? (int) $p[8] : null,
                'cost_usd' => (float) $p[9],
                'cost_sar' => (float) $p[10],
                'cost_basis' => (string) $p[11],
                'attempt_status' => (string) $p[12],
                'expense_category' => (string) $p[13],
                'idempotency_key' => $idempKey,
            ];
            $db->setLastId($id);
            $this->affected = 1;
            return true;
        }

        if ($this->sql === 'UPDATE usage_events SET cost_sar = COALESCE(cost_sar, 0) + ? WHERE id = ? AND user_id = ?') {
            $uid = (int) $p[1];
            if (isset($db->usageEvents[$uid]) && (int) $db->usageEvents[$uid]['user_id'] === (int) $p[2]) {
                $db->usageEvents[$uid]['cost_sar'] = round(((float) ($db->usageEvents[$uid]['cost_sar'] ?? 0.0)) + (float) $p[0], 4);
                $this->affected = 1;
            }
            return true;
        }

        if (str_starts_with($this->sql, 'SELECT cost_basis, COALESCE(SUM(cost_sar), 0) AS sum_sar, COUNT(*) AS cnt FROM campaign_preview_expenses')) {
            $byBasis = [];
            foreach ($db->previewExpenses as $exp) {
                if ((int) $exp['campaign_id'] !== (int) $p[0] || (int) $exp['user_id'] !== (int) $p[1]) {
                    continue;
                }
                if ((string) ($exp['expense_category'] ?? 'preview_marketing_expense') !== 'preview_marketing_expense') {
                    continue;
                }
                $b = (string) ($exp['cost_basis'] ?? 'estimated');
                if (!isset($byBasis[$b])) {
                    $byBasis[$b] = ['cost_basis' => $b, 'sum_sar' => 0.0, 'cnt' => 0];
                }
                $byBasis[$b]['sum_sar'] = round($byBasis[$b]['sum_sar'] + (float) $exp['cost_sar'], 4);
                $byBasis[$b]['cnt']++;
            }
            $this->rows = array_values($byBasis);
            return true;
        }

        if (str_starts_with($this->sql, 'SELECT stage, COALESCE(SUM(units), 0) AS total_units, COALESCE(SUM(COALESCE(seconds, 0)), 0) AS total_seconds FROM campaign_preview_expenses')) {
            $byStage = [];
            foreach ($db->previewExpenses as $exp) {
                if ((int) $exp['campaign_id'] !== (int) $p[0]
                    || (int) $exp['user_id'] !== (int) $p[1]
                    || (string) ($exp['attempt_status'] ?? 'succeeded') !== 'succeeded'
                    || (string) ($exp['expense_category'] ?? 'preview_marketing_expense') !== 'preview_marketing_expense') {
                    continue;
                }
                $st = (string) $exp['stage'];
                if (str_contains($this->sql, "NOT (stage = 'voice' AND provider = 'hamsa')")
                    && $st === 'voice' && (string) ($exp['provider'] ?? '') === 'hamsa') {
                    continue;
                }
                if (!isset($byStage[$st])) {
                    $byStage[$st] = ['stage' => $st, 'total_units' => 0, 'total_seconds' => 0];
                }
                $byStage[$st]['total_units'] += (int) $exp['units'];
                $byStage[$st]['total_seconds'] += (int) ($exp['seconds'] ?? 0);
            }
            $this->rows = array_values($byStage);
            return true;
        }

        if (str_starts_with($this->sql, "SELECT operation, COALESCE(SUM(units), 0) AS total_units FROM usage_events WHERE campaign_id = ? AND user_id = ? AND status = 'completed'")) {
            $byOp = [];
            foreach ($db->usageEvents as $ev) {
                if ((int) ($ev['campaign_id'] ?? 0) !== (int) $p[0]
                    || (int) $ev['user_id'] !== (int) $p[1]
                    || (string) $ev['status'] !== 'completed') {
                    continue;
                }
                $op = (string) $ev['operation'];
                if (!isset($byOp[$op])) {
                    $byOp[$op] = ['operation' => $op, 'total_units' => 0];
                }
                $byOp[$op]['total_units'] += (int) ($ev['units'] ?? 1);
            }
            $this->rows = array_values($byOp);
            return true;
        }

        if (str_starts_with($this->sql, 'SELECT operation, credits_deducted FROM usage_events WHERE user_id = ? AND campaign_id = ?')) {
            foreach ($db->usageEvents as $ev) {
                if ((int) $ev['user_id'] === (int) $p[0] && (int) ($ev['campaign_id'] ?? 0) === (int) $p[1] && $ev['status'] === 'completed') {
                    $this->rows[] = ['operation' => $ev['operation'], 'credits_deducted' => $ev['credits_deducted']];
                }
            }
            return true;
        }

        if ($this->sql === 'SELECT * FROM campaign_financial_settlements WHERE campaign_id = ? AND user_id = ?'
            || $this->sql === 'SELECT * FROM campaign_financial_settlements WHERE campaign_id = ? AND user_id = ? FOR UPDATE'
            || $this->sql === 'SELECT * FROM campaign_financial_settlements WHERE campaign_id = ? AND user_id = ? LIMIT 1') {
            foreach ($db->settlements as $st) {
                if ((int) $st['campaign_id'] === (int) $p[0] && (int) $st['user_id'] === (int) $p[1]) {
                    $this->rows = [$st];
                    break;
                }
            }
            return true;
        }

        if (str_starts_with($this->sql, 'SELECT o.output_type, o.approval_status FROM campaign_outputs o INNER JOIN campaigns c')) {
            $cid = (int) $p[0];
            $uid = (int) $p[1];
            $camp = $db->campaigns[$cid] ?? null;
            if ($camp && (int) $camp['user_id'] === $uid) {
                foreach ($db->campaignOutputs as $out) {
                    if ((int) $out['campaign_id'] === $cid) {
                        $this->rows[] = ['output_type' => $out['output_type'], 'approval_status' => $out['approval_status']];
                    }
                }
            }
            return true;
        }

        if ($this->sql === 'SELECT kind FROM campaign_media WHERE campaign_id = ? AND user_id = ?') {
            foreach ($db->campaignMedia as $m) {
                if ((int) $m['campaign_id'] === (int) $p[0] && (int) $m['user_id'] === (int) $p[1]) {
                    $this->rows[] = ['kind' => $m['kind']];
                }
            }
            return true;
        }

        if (str_starts_with($this->sql, "SELECT id, storyboard FROM video_jobs WHERE campaign_id = ? AND user_id = ? AND status = 'completed'")) {
            $cid = (int) $p[0];
            $uid = (int) $p[1];
            $candidates = [];
            foreach ($db->videoJobs as $job) {
                if ((int) $job['campaign_id'] === $cid && (int) $job['user_id'] === $uid && $job['status'] === 'completed') {
                    $candidates[] = $job;
                }
            }
            usort($candidates, static fn (array $a, array $b): int => (($b['approval_status'] === 'approved') <=> ($a['approval_status'] === 'approved')) ?: ($b['id'] <=> $a['id']));
            if ($candidates !== []) {
                $this->rows = [$candidates[0]];
            }
            return true;
        }

        if (str_starts_with($this->sql, 'SELECT j.id FROM video_jobs j INNER JOIN campaign_media m')) {
            $cid = (int) $p[0];
            $uid = (int) $p[1];
            $candidates = [];
            foreach ($db->videoJobs as $job) {
                if ((int) $job['campaign_id'] !== $cid || (int) $job['user_id'] !== $uid || $job['status'] !== 'completed' || empty($job['output_media_id'])) {
                    continue;
                }
                $m = $db->campaignMedia[(int) $job['output_media_id']] ?? null;
                if ($m && (int) $m['user_id'] === $uid && $m['source'] === 'ai' && $m['kind'] === 'video') {
                    $candidates[] = $job;
                }
            }
            usort($candidates, static fn (array $a, array $b): int => (($b['approval_status'] === 'approved') <=> ($a['approval_status'] === 'approved')) ?: ($b['id'] <=> $a['id']));
            if ($candidates !== []) {
                $this->rows = [$candidates[0]];
            }
            return true;
        }

        // User wallet lock & debit.
        if ($this->sql === 'SELECT id, credits_balance FROM users WHERE id = ? FOR UPDATE') {
            $u = $db->users[(int) $p[0]] ?? null;
            if ($u) {
                $this->rows = [['id' => $u['id'], 'credits_balance' => $u['credits_balance']]];
            }
            return true;
        }

        if ($this->sql === 'UPDATE users SET credits_balance = credits_balance - ? WHERE id = ? AND credits_balance >= ?') {
            $uid = (int) $p[1];
            if (isset($db->users[$uid]) && (int) $db->users[$uid]['credits_balance'] >= (int) $p[2]) {
                $db->users[$uid]['credits_balance'] -= (int) $p[0];
                $this->affected = 1;
            }
            return true;
        }

        // Approval settlement inserts.
        if (str_starts_with($this->sql, "INSERT INTO usage_events (user_id, campaign_id, operation, units, seconds, status, cost_sar, idempotency_key, event_type, credits_deducted) VALUES (?, ?, 'campaign_approval'")) {
            $idempKey = (string) $p[3];
            $deducted = (int) $p[4];
            foreach ($db->usageEvents as $ev) {
                if ($ev['idempotency_key'] !== null && (string) $ev['idempotency_key'] === $idempKey) {
                    throw new PDOException('Duplicate usage idempotency_key', 23000);
                }
            }
            $id = ++$db->seq;
            $db->usageEvents[$id] = [
                'id' => $id,
                'user_id' => (int) $p[0],
                'campaign_id' => (int) $p[1],
                'operation' => 'campaign_approval',
                'units' => 1,
                'seconds' => $p[2],
                'status' => 'completed',
                'cost_sar' => null,
                'idempotency_key' => $idempKey,
                'event_type' => 'campaign_approval',
                'credits_deducted' => $deducted,
            ];
            $db->setLastId($id);
            $this->affected = 1;
            return true;
        }

        if (str_starts_with($this->sql, 'INSERT INTO operational_accounting_entries')) {
            $idempKey = (string) $p[11];
            foreach ($db->accountingEntries as $ae) {
                if ((string) $ae['idempotency_key'] === $idempKey
                    || ((int) $ae['campaign_id'] === (int) $p[1] && (string) $ae['entry_type'] === 'campaign_approval_charge')) {
                    throw new PDOException('Duplicate operational accounting entry', 23000);
                }
            }
            $id = ++$db->seq;
            $db->accountingEntries[$id] = [
                'id' => $id,
                'user_id' => (int) $p[0],
                'campaign_id' => (int) $p[1],
                'usage_id' => (int) $p[2],
                'entry_type' => 'campaign_approval_charge',
                'agreed_points' => (int) $p[3],
                'operational_cost_sar' => (float) $p[4],
                'revenue_sar' => (float) $p[5],
                'provider_preview_cost_sar' => (float) $p[6],
                'confirmed_provider_cost_sar' => (float) $p[7],
                'estimated_provider_cost_sar' => (float) $p[8],
                'cost_basis' => (string) $p[9],
                'profit_sar' => (float) $p[10],
                'idempotency_key' => $idempKey,
            ];
            $db->setLastId($id);
            $this->affected = 1;
            return true;
        }

        if (str_starts_with($this->sql, 'INSERT INTO campaign_financial_settlements')) {
            $idempKey = (string) $p[13];
            foreach ($db->settlements as $st) {
                if ((int) $st['campaign_id'] === (int) $p[0] || (string) $st['idempotency_key'] === $idempKey) {
                    throw new PDOException('Duplicate campaign settlement', 23000);
                }
            }
            $id = ++$db->seq;
            $db->settlements[$id] = [
                'id' => $id,
                'campaign_id' => (int) $p[0],
                'user_id' => (int) $p[1],
                'usage_id' => (int) $p[2],
                'accounting_entry_id' => (int) $p[3],
                'approved_video_job_id' => $p[4] !== null ? (int) $p[4] : null,
                'agreed_points' => (int) $p[5],
                'revenue_sar' => (float) $p[6],
                'provider_cost_sar' => (float) $p[7],
                'confirmed_provider_cost_sar' => (float) $p[8],
                'estimated_provider_cost_sar' => (float) $p[9],
                'cost_basis' => (string) $p[10],
                'operational_cost_sar' => (float) $p[11],
                'profit_sar' => (float) $p[12],
                'status' => 'settled',
                'idempotency_key' => $idempKey,
            ];
            $db->setLastId($id);
            $this->affected = 1;
            return true;
        }

        if ($this->sql === "UPDATE video_jobs SET approval_status = 'approved' WHERE id = ? AND campaign_id = ? AND user_id = ?") {
            $jid = (int) $p[0];
            if (isset($db->videoJobs[$jid]) && (int) $db->videoJobs[$jid]['campaign_id'] === (int) $p[1] && (int) $db->videoJobs[$jid]['user_id'] === (int) $p[2]) {
                $db->videoJobs[$jid]['approval_status'] = 'approved';
                $this->affected = 1;
            }
            return true;
        }

        if (str_starts_with($this->sql, "UPDATE video_jobs SET status = 'failed', error_code = ?")) {
            foreach ($db->videoJobs as $jid => $vj) {
                if ((int) $vj['campaign_id'] === (int) $p[1]
                    && (int) $vj['user_id'] === (int) $p[2]
                    && in_array((string) $vj['status'], ['queued', 'processing'], true)) {
                    $db->videoJobs[$jid]['status'] = 'failed';
                    $db->videoJobs[$jid]['error_code'] = (string) $p[0];
                    $this->affected++;
                }
            }
            return true;
        }

        if (str_starts_with($this->sql, "UPDATE campaigns SET status = 'ready', approval_status = 'approved', financial_status = 'settled'")) {
            $cid = (int) $p[2];
            if (isset($db->campaigns[$cid])
                && (int) $db->campaigns[$cid]['user_id'] === (int) $p[3]
                && !in_array((string) $db->campaigns[$cid]['financial_status'], ['settled', 'historically_settled'], true)) {
                $db->campaigns[$cid]['status'] = 'ready';
                $db->campaigns[$cid]['approval_status'] = 'approved';
                $db->campaigns[$cid]['financial_status'] = 'settled';
                $db->campaigns[$cid]['agreed_points'] = (int) $p[0];
                $db->campaigns[$cid]['settled_usage_id'] = (int) $p[1];
                $db->campaigns[$cid]['approved_at'] = '2026-12-06 09:00:00';
                $this->affected = 1;
            }
            return true;
        }

        if (str_starts_with($this->sql, 'UPDATE campaigns SET status = ?, approval_status = ?, financial_status = ?')) {
            $cid = (int) $p[3];
            if (isset($db->campaigns[$cid])
                && (int) $db->campaigns[$cid]['user_id'] === (int) $p[4]
                && (string) $db->campaigns[$cid]['financial_status'] === 'unsettled') {
                $db->campaigns[$cid]['status'] = (string) $p[0];
                $db->campaigns[$cid]['approval_status'] = (string) $p[1];
                $db->campaigns[$cid]['financial_status'] = (string) $p[2];
                $this->affected = 1;
            }
            return true;
        }

        throw new LogicException('Unhandled SQL in ApprovalBillingMemoryStmt: ' . $this->sql);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $row = $this->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }
        $vals = array_values($row);
        return $vals[$column] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $out = array_slice($this->rows, $this->cursor);
        $this->cursor = count($this->rows);
        if ($mode === PDO::FETCH_COLUMN) {
            return array_map(static fn (array $row): mixed => array_values($row)[0] ?? null, $out);
        }
        return $out;
    }

    public function rowCount(): int
    {
        return $this->affected;
    }
}

$failures = 0;
function expect_true(bool $cond, string $label): void
{
    global $failures;
    echo ($cond ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;
    if (!$cond) {
        $failures++;
    }
}

function seed_world(int $initialBalance = 200): ApprovalBillingMemoryPdo
{
    $pdo = new ApprovalBillingMemoryPdo();
    $pdo->plans[2] = [
        'id' => 2,
        'code' => 'starter',
        'name_ar' => 'الأساسية',
        'name_en' => 'Starter',
        'price_sar' => 111.00,
        'video_limit' => 5,
        'video_max_seconds' => 30,
        'image_limit' => 20,
        'watermark' => 0,
        'is_active' => 1,
    ];
    $pdo->users[10] = ['id' => 10, 'credits_balance' => $initialBalance];
    $pdo->users[99] = ['id' => 99, 'credits_balance' => 500];
    $pdo->subscriptions[1] = [
        'id' => 1,
        'user_id' => 10,
        'plan_id' => 2,
        'status' => 'active',
        'period_end' => '2027-01-01 00:00:00',
    ];
    $pdo->campaigns[50] = [
        'id' => 50,
        'user_id' => 10,
        'title' => 'Saudi Oud Launch',
        'product_name' => 'Royal Oud',
        'description' => 'Luxury Saudi oud perfume launch campaign',
        'status' => 'in_progress',
        'approval_status' => 'preview',
        'financial_status' => 'unsettled',
        'agreed_points' => null,
        'settled_usage_id' => null,
        'last_activity_at' => '2026-12-06 08:00:00',
    ];
    $pdo->campaignOutputs[1] = ['id' => 1, 'campaign_id' => 50, 'output_type' => 'strategy', 'approval_status' => 'approved'];
    $pdo->campaignOutputs[2] = ['id' => 2, 'campaign_id' => 50, 'output_type' => 'ad_copy', 'approval_status' => 'approved'];
    $pdo->campaignMedia[201] = ['id' => 201, 'campaign_id' => 50, 'user_id' => 10, 'kind' => 'image', 'source' => 'ai', 'original_name' => 'ratio-9x16-ai-image.png'];
    $pdo->campaignMedia[202] = ['id' => 202, 'campaign_id' => 50, 'user_id' => 10, 'kind' => 'audio', 'source' => 'ai', 'original_name' => 'voice-fahd.mp3'];
    $pdo->campaignMedia[203] = ['id' => 203, 'campaign_id' => 50, 'user_id' => 10, 'kind' => 'video', 'source' => 'ai', 'original_name' => 'campaign.mp4'];
    $pdo->videoJobs[301] = [
        'id' => 301,
        'campaign_id' => 50,
        'user_id' => 10,
        'status' => 'completed',
        'output_media_id' => 203,
        'approval_status' => 'draft',
        'storyboard' => json_encode([['duration' => 10, 'mode' => 't2v']]),
    ];
    return $pdo;
}

// =========================================================================
// Priority 1 — Deliverable Access Gate & Historical Campaign Preservation
// =========================================================================
$p1 = seed_world(200);
expect_true(rateb_campaign_has_deliverable_access($p1->campaigns[50]) === false, 'P1.1 Unsettled preview campaign denied original deliverable download');
expect_true(rateb_campaign_has_deliverable_access(['status' => 'cancelled', 'financial_status' => 'cancelled_unbilled']) === false, 'P1.2 Cancelled campaign denied original deliverable download');
expect_true(rateb_campaign_has_deliverable_access(['status' => 'ready', 'financial_status' => 'settled']) === true, 'P1.3 Settled campaign granted full deliverable access');
expect_true(rateb_campaign_has_deliverable_access(['status' => 'ready', 'financial_status' => 'historically_settled']) === true, 'P1.4 Historically settled campaign granted full deliverable access');
expect_true(rateb_campaign_has_deliverable_access(['status' => 'completed']) === true, 'P1.5 Pre-migration completed campaign granted full deliverable access');

// =========================================================================
// Priority 2 — Immutable Pricing & Cross-Tenant Quote Rejection
// =========================================================================
$p2 = seed_world(500);
$nonOwnedQuote = rateb_campaign_agreed_quote($p2, 50, 99);
$missingQuote = rateb_campaign_agreed_quote($p2, 999999, 10);
expect_true($nonOwnedQuote['ok'] === false && $nonOwnedQuote['code'] === 'not_found' && $nonOwnedQuote['agreed_points'] === 0, 'P2.1 rateb_campaign_agreed_quote rejects non-owned campaign immediately');
expect_true($missingQuote['ok'] === false && $missingQuote['code'] === 'not_found', 'P2.2 rateb_campaign_agreed_quote rejects missing campaign immediately');

// Record 3 AI image generations, 1 failed provider failover attempt, 1 voice, 1 video, then DELETE all media rows!
rateb_record_preview_expense($p2, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'strategy', 'provider' => 'deepseek', 'units' => 1, 'idempotency_key' => rateb_new_provider_attempt_id('strategy', 50)]);
rateb_record_preview_expense($p2, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'image', 'provider' => 'cloudflare', 'units' => 1, 'attempt_status' => 'failed', 'idempotency_key' => rateb_new_provider_attempt_id('img_fail', 50)]);
for ($i = 1; $i <= 3; $i++) {
    rateb_record_preview_expense($p2, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'image', 'provider' => 'pollinations', 'units' => 1, 'attempt_status' => 'succeeded', 'idempotency_key' => rateb_new_provider_attempt_id('img_ok', 50)]);
}
rateb_record_preview_expense($p2, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'voice', 'provider' => 'sawtak', 'units' => 1, 'seconds' => 10, 'attempt_status' => 'succeeded', 'idempotency_key' => rateb_new_provider_attempt_id('voice', 50)]);
rateb_record_preview_expense($p2, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'video', 'provider' => 'zhipu', 'units' => 1, 'seconds' => 10, 'attempt_status' => 'succeeded', 'idempotency_key' => rateb_new_provider_attempt_id('video', 50)]);

$quoteBeforeDelete = rateb_campaign_agreed_quote($p2, 50, 10);
// Delete ALL campaign_media rows to simulate delete-before-approve attack:
$p2->campaignMedia = [];
$quoteAfterDelete = rateb_campaign_agreed_quote($p2, 50, 10);
// Expected points: strategy(5) + 3 images(30) + storyboard(20) + voice(5) + 10s video(60) = 120 pts.
expect_true($quoteBeforeDelete['agreed_points'] === 120 && $quoteAfterDelete['agreed_points'] === 120, 'P2.3 Deleting campaign_media rows NEVER lowers agreed_points (immutable 120 pts)');

// Approved Hamsa voices are shown to customers as free: same campaign with a Hamsa voice instead of Sawtak.
$p2h = seed_world(500);
rateb_record_preview_expense($p2h, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'strategy', 'provider' => 'deepseek', 'units' => 1, 'idempotency_key' => rateb_new_provider_attempt_id('strategy', 50)]);
for ($i = 1; $i <= 3; $i++) {
    rateb_record_preview_expense($p2h, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'image', 'provider' => 'pollinations', 'units' => 1, 'attempt_status' => 'succeeded', 'idempotency_key' => rateb_new_provider_attempt_id('img_ok', 50)]);
}
rateb_record_preview_expense($p2h, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'voice', 'provider' => 'hamsa', 'units' => 1, 'seconds' => 10, 'attempt_status' => 'succeeded', 'cost_sar' => 0.05, 'idempotency_key' => rateb_new_provider_attempt_id('voice', 50)]);
rateb_record_preview_expense($p2h, ['user_id' => 10, 'campaign_id' => 50, 'stage' => 'video', 'provider' => 'zhipu', 'units' => 1, 'seconds' => 10, 'attempt_status' => 'succeeded', 'idempotency_key' => rateb_new_provider_attempt_id('video', 50)]);
$hamsaQuote = rateb_campaign_agreed_quote($p2h, 50, 10);
// strategy(5) + 3 images(30) + storyboard(20) + Hamsa voice(0) + 10s video(60) = 115 pts; the Hamsa provider cost stays a company expense.
expect_true($hamsaQuote['agreed_points'] === 115 && $hamsaQuote['provider_cost_sar'] > 0, 'P2.4 Approved Hamsa voice adds 0 customer points but keeps its provider cost');

// =========================================================================
// Priority 3 & 4 — Provider Expense Idempotency, Tenant Check & Cost Basis Truth
// =========================================================================
$pdo = seed_world(200);
// Cross-tenant expense injection attempt must fail closed.
$crossExpId = rateb_record_preview_expense($pdo, [
    'user_id' => 99,
    'campaign_id' => 50,
    'stage' => 'voice',
    'provider' => 'hamsa',
    'units' => 1,
    'seconds' => 10,
    'idempotency_key' => rateb_new_provider_attempt_id('attacker', 50),
]);
expect_true($crossExpId === 0 && $pdo->previewExpenses === [], 'P3.1 Cross-tenant preview expense recording is rejected');

$gText = rateb_usage_begin($pdo, 10, 50, 'campaign_text');
$gImg = rateb_usage_begin($pdo, 10, 50, 'image');
$gVoice = rateb_usage_begin($pdo, 10, 50, 'voice');
$gVideo = rateb_usage_begin($pdo, 10, 50, 'video', 10);

$id1 = rateb_new_provider_attempt_id('voice', 50);
$id2 = rateb_new_provider_attempt_id('voice', 50);
expect_true($id1 !== $id2, 'P3.2 Pre-call provider attempt IDs are unique even for identical inputs');

rateb_record_preview_expense($pdo, [
    'user_id' => 10,
    'campaign_id' => 50,
    'usage_id' => (int) $gText['id'],
    'stage' => 'strategy',
    'provider' => 'deepseek',
    'units' => 1,
    'cost_basis' => 'estimated',
    'idempotency_key' => 'exp_text_1',
]);
rateb_record_preview_expense($pdo, [
    'user_id' => 10,
    'campaign_id' => 50,
    'usage_id' => (int) $gImg['id'],
    'stage' => 'image',
    'provider' => 'pollinations',
    'units' => 1,
    'cost_basis' => 'estimated',
    'idempotency_key' => 'exp_img_1',
]);
rateb_record_preview_expense($pdo, [
    'user_id' => 10,
    'campaign_id' => 50,
    'usage_id' => (int) $gVoice['id'],
    'stage' => 'voice',
    'provider' => 'hamsa',
    'units' => 1,
    'seconds' => 10,
    'cost_basis' => 'estimated',
    'idempotency_key' => 'exp_voice_1',
]);
// Confirmed provider-reported cost on video:
rateb_record_preview_expense($pdo, [
    'user_id' => 10,
    'campaign_id' => 50,
    'usage_id' => (int) $gVideo['id'],
    'video_job_id' => 301,
    'stage' => 'video',
    'provider' => 'xai',
    'units' => 1,
    'seconds' => 10,
    'cost_sar' => 0.7500,
    'cost_basis' => 'provider_reported',
    'idempotency_key' => 'exp_video_1',
]);
// Duplicate idempotency key:
rateb_record_preview_expense($pdo, [
    'user_id' => 10,
    'campaign_id' => 50,
    'usage_id' => (int) $gVideo['id'],
    'video_job_id' => 301,
    'stage' => 'video',
    'provider' => 'xai',
    'units' => 1,
    'seconds' => 10,
    'cost_sar' => 0.7500,
    'cost_basis' => 'provider_reported',
    'idempotency_key' => 'exp_video_1',
]);

expect_true($pdo->usageEvents[(int) $gText['id']]['cost_sar'] === null && $pdo->usageEvents[(int) $gVoice['id']]['cost_sar'] === null, 'P4.1 Estimated costs are NEVER written into usage_events.cost_sar');
expect_true($pdo->usageEvents[(int) $gVideo['id']]['cost_sar'] === 0.75, 'P4.2 Confirmed provider_reported costs update usage_events.cost_sar accurately');

// =========================================================================
// Priority 5 — Active Generation Race Guards, Cancellation & Late Callbacks
// =========================================================================
// While reservations ($gText..$gVideo) are still in 'reserved' status, approval MUST be rejected!
$prematureApprove = rateb_campaign_approve_settle($pdo, 50, 10, 'approve_during_active_gen');
expect_true($prematureApprove['ok'] === false && $prematureApprove['code'] === 'generation_in_progress', 'P5.1 Approval rejected while generation reservation/job is still active');

rateb_usage_finish($pdo, (int) $gText['id'], 'completed');
rateb_usage_finish($pdo, (int) $gImg['id'], 'completed');
rateb_usage_finish($pdo, (int) $gVoice['id'], 'completed');
rateb_usage_finish($pdo, (int) $gVideo['id'], 'completed');

// Add an active processing video_job and verify approval & expiration both reject it!
$pdo->videoJobs[302] = ['id' => 302, 'campaign_id' => 50, 'user_id' => 10, 'status' => 'processing', 'output_media_id' => null, 'approval_status' => 'draft', 'storyboard' => '[]'];
$approveWhileVideoRunning = rateb_campaign_approve_settle($pdo, 50, 10, 'approve_while_vid_running');
$expireWhileVideoRunning = rateb_campaign_cancel_or_expire($pdo, 50, 10, 'expired');
expect_true($approveWhileVideoRunning['ok'] === false && $approveWhileVideoRunning['code'] === 'generation_in_progress', 'P5.2 Approval rejected while video_job is processing');
expect_true($expireWhileVideoRunning['ok'] === false && $expireWhileVideoRunning['code'] === 'generation_in_progress', 'P5.3 Expiration skipped while video_job is processing');
unset($pdo->videoJobs[302]);

// Settle campaign atomically:
$approved = rateb_campaign_approve_settle($pdo, 50, 10, 'approve_req_1');
expect_true($approved['ok'] === true && (int) $approved['settlement']['agreed_points'] === 100 && $pdo->users[10]['credits_balance'] === 100, 'P5.4 Atomic settlement deducts 100 points once after jobs complete');
expect_true($approved['settlement']['confirmed_provider_cost_sar'] === 0.75 && $approved['settlement']['estimated_provider_cost_sar'] > 0, 'P4.3 Settlement separates confirmed_provider_cost_sar from estimated_provider_cost_sar');

// Simulate a late provider response arriving AFTER settlement:
$frozenBefore = $pdo->settlements[array_key_first($pdo->settlements)];
$quoteFrozenBefore = rateb_campaign_agreed_quote($pdo, 50, 10);
expect_true(rateb_campaign_can_commit_generation($pdo, 50, 10) === false, 'P5.5 rateb_campaign_can_commit_generation blocks late worker writes on settled campaign');
rateb_record_preview_expense($pdo, [
    'user_id' => 10,
    'campaign_id' => 50,
    'stage' => 'video',
    'provider' => 'fal',
    'units' => 1,
    'seconds' => 10,
    'cost_sar' => 9.99,
    'cost_basis' => 'provider_reported',
    'idempotency_key' => 'late_worker_callback_after_settle',
]);
$quoteFrozenAfter = rateb_campaign_agreed_quote($pdo, 50, 10);
$frozenAfter = $pdo->settlements[array_key_first($pdo->settlements)];
expect_true($frozenBefore === $frozenAfter && $quoteFrozenBefore['provider_cost_sar'] === $quoteFrozenAfter['provider_cost_sar'], 'P5.6 Late provider callback after settlement CANNOT alter settled campaign financial totals');

// Cancellation terminalizes pending/processing video_jobs:
$pdoCancel = seed_world(200);
$pdoCancel->videoJobs[401] = ['id' => 401, 'campaign_id' => 50, 'user_id' => 10, 'status' => 'processing', 'output_media_id' => null, 'approval_status' => 'draft', 'storyboard' => '[]'];
$openRes = rateb_usage_begin($pdoCancel, 10, 50, 'video', 10);
$cancelled = rateb_campaign_cancel_or_expire($pdoCancel, 50, 10, 'cancelled');
expect_true($cancelled['ok'] === true && $pdoCancel->videoJobs[401]['status'] === 'failed' && $pdoCancel->videoJobs[401]['error_code'] === 'campaign_cancelled', 'P5.7 Cancellation atomically terminalizes active video_jobs with campaign_cancelled');
expect_true(rateb_campaign_lock_for_generation($pdoCancel, 50, 10)['ok'] === false, 'P5.8 Cancelled campaign blocks new generation attempts under lock');

// =========================================================================
// Priority 6 — No Web Bootstrap DDL & Historical Campaign Preservation
// =========================================================================
$schemaSource = (string) file_get_contents(__DIR__ . '/../app/schema.php');
expect_true(!str_contains($schemaSource, 'campaign_approval_billing_schema'), 'P6.1 Approval-billing DDL removed from customer web bootstrap (app/schema.php)');
expect_true(is_file(__DIR__ . '/../cli/migrate-campaign-approval-billing.php'), 'P6.2 Dedicated CLI migration cli/migrate-campaign-approval-billing.php exists');

$pdoHist = seed_world(75);
$pdoHist->campaigns[50]['status'] = 'ready';
$pdoHist->campaigns[50]['approval_status'] = 'approved';
$pdoHist->campaigns[50]['financial_status'] = 'historically_settled';
$histQuote = rateb_campaign_agreed_quote($pdoHist, 50, 10);
$histApprove = rateb_campaign_approve_settle($pdoHist, 50, 10, 'reapprove_hist');
expect_true($histQuote['ok'] === true && $histQuote['agreed_points'] === 0 && $histApprove['ok'] === true && !empty($histApprove['duplicate']) && $pdoHist->users[10]['credits_balance'] === 75, 'P6.3 Historically settled campaigns owe 0 extra points, preserve wallet balance (75), and retain deliverable access');

// =========================================================================
// Priority 7 — Retired legacy per-item approval endpoints
// =========================================================================
foreach (['app/campaign/approve-pending.php', 'app/media/approve-image.php'] as $legacyEndpoint) {
    $legacySource = (string) file_get_contents(__DIR__ . '/../' . $legacyEndpoint);
    expect_true(
        $legacySource !== ''
        && !preg_match('/rateb_credit_charge|rateb_check_and_deduct_credits|credits_balance|\b(UPDATE|INSERT|DELETE)\b/i', $legacySource)
        && str_contains($legacySource, 'check_csrf()'),
        'P7 ' . $legacyEndpoint . ' never debits or writes (legacy charging retired; approval only via rateb_campaign_approve_settle)'
    );
}

if ($failures > 0) {
    fwrite(STDERR, "{$failures} test(s) failed.\n");
    exit(1);
}
echo "ALL CAMPAIGN APPROVAL BILLING SECURITY AUDIT TESTS PASSED.\n";
