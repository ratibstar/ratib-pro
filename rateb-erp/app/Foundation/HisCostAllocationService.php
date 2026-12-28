<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\Core\TenantContext;
use Rateb\App\Services\AccountingService;
use RuntimeException;
use Throwable;

/**
 * Reclassifies posted expenses from a source cost center to mapped HIS units in one facility.
 * The resulting journal is a draft in the existing ERP ledger and follows the normal posting flow.
 */
final class HisCostAllocationService
{
    public const MARKER = '[HIS_COST_ALLOC:';

    public const BASES = ['percent', 'driver', 'revenue', 'equal'];

    public const ERRORS = [
        'csrf_invalid', 'unavailable', 'facility_denied', 'invalid_name', 'invalid_method', 'invalid_basis',
        'basis_label_required', 'source_denied', 'account_denied', 'targets_required', 'direct_one_target',
        'target_denied', 'duplicate_target', 'source_is_target', 'invalid_value', 'percent_total',
        'rule_denied', 'rule_inactive', 'period_denied', 'period_closed', 'no_source_cost', 'no_basis',
        'duplicate_run', 'preview_changed', 'run_denied', 'run_locked', 'busy', 'journal_failed',
    ];

    /** @var array<string, bool> */
    private array $columns = [];

    public function __construct(private PDO $erp, private PDO $his)
    {
    }

    public function ready(): bool
    {
        return $this->hasColumn('rateb_his_cost_alloc_runs', 'id');
    }

    /** True only after migration 301 has created the allocation tables. */
    public static function installed(PDO $erp): bool
    {
        try {
            $stmt = $erp->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_alloc_runs' AND COLUMN_NAME = 'id'");

            return $stmt !== false && (int) $stmt->fetchColumn() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function facilities(int $companyId, ?array $allowed): array
    {
        $out = [];
        foreach ($this->all('SELECT id, name, code FROM rateb_branches WHERE company_id = :c AND status = \'active\' ORDER BY id', ['c' => $companyId]) as $row) {
            $id = (int) $row['id'];
            if ($allowed === null || in_array($id, $allowed, true)) {
                $out[$id] = $row;
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function periods(int $companyId): array
    {
        return array_column($this->all('SELECT id, name, start_date, end_date, status FROM rateb_fiscal_periods WHERE company_id = :c ORDER BY start_date DESC, id DESC', ['c' => $companyId]), null, 'id');
    }

    /** @return array<int, array<string, mixed>> */
    public function expenseAccounts(int $companyId): array
    {
        return array_column($this->all("SELECT id, code, name, name_ar FROM rateb_chart_of_accounts WHERE (company_id = :c OR company_id IS NULL) AND account_type = 'expense' AND is_active = 1 ORDER BY code, id", ['c' => $companyId]), null, 'id');
    }

    /** @return array<int, array<string, mixed>> */
    public function centers(int $companyId, int $branchId): array
    {
        $deleted = $this->hasColumn('rateb_cost_centers', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $branch = $this->hasColumn('rateb_cost_centers', 'branch_id') ? 'branch_id' : 'NULL AS branch_id';
        $out = [];
        foreach ($this->all("SELECT id, {$branch}, code, name, name_ar FROM rateb_cost_centers WHERE company_id = :c AND is_active = 1{$deleted} ORDER BY code, id", ['c' => $companyId]) as $row) {
            $owner = (int) ($row['branch_id'] ?? 0);
            if ($owner === 0 || $owner === $branchId) {
                $out[(int) $row['id']] = $row;
            }
        }

        return $out;
    }

    /** @return array<int, array<string, mixed>> Active mapped units of a facility, keyed by unit id. */
    public function units(int $companyId, int $branchId): array
    {
        $centers = $this->centers($companyId, $branchId);
        $hr = array_column($this->all('SELECT id, name FROM rateb_hr_departments WHERE company_id = :c', ['c' => $companyId]), 'name', 'id');
        $stmt = $this->his->prepare('SELECT id, parent_id, unit_type, hr_department_id, code, name, name_ar, status FROM his_org_units WHERE company_id = :c AND branch_id = :b');
        $stmt->execute(['c' => $companyId, 'b' => $branchId]);
        $all = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $out = [];
        foreach ($this->all("SELECT org_unit_id, cost_center_id FROM rateb_his_cost_center_maps WHERE company_id = :c AND branch_id = :b AND status = 'active' ORDER BY id", ['c' => $companyId, 'b' => $branchId]) as $map) {
            $id = (int) $map['org_unit_id'];
            $cc = (int) $map['cost_center_id'];
            $unit = $all[$id] ?? null;
            if ($unit === null || $unit['status'] !== 'active' || !isset($centers[$cc])) {
                continue;
            }
            $cursor = $unit;
            $seen = [];
            while ($cursor !== null && $cursor['unit_type'] !== 'department' && !isset($seen[$cursor['id']])) {
                $seen[$cursor['id']] = true;
                $cursor = $all[(int) ($cursor['parent_id'] ?? 0)] ?? null;
            }
            $department = $cursor !== null && $cursor['unit_type'] === 'department' ? (string) ($hr[(int) $cursor['hr_department_id']] ?? $cursor['code']) : '';
            $isDepartment = $unit['unit_type'] === 'department';
            $out[$id] = [
                'id' => $id,
                'unit_type' => (string) $unit['unit_type'],
                'name' => $isDepartment ? $department : (string) ($unit['name'] ?: $unit['code']),
                'name_ar' => $isDepartment ? '' : (string) ($unit['name_ar'] ?? ''),
                'department' => $department,
                'cost_center_id' => $cc,
                'center' => $centers[$cc],
            ];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function rules(int $companyId, ?array $allowed): array
    {
        $rows = $this->all('SELECT * FROM rateb_his_cost_alloc_rules WHERE company_id = :c ORDER BY id DESC', ['c' => $companyId]);

        return array_values(array_filter($rows, static fn (array $r): bool => $allowed === null || in_array((int) $r['branch_id'], $allowed, true)));
    }

    /** @return array<string, mixed> */
    public function rule(int $companyId, int $ruleId, ?array $allowed): array
    {
        $rule = $this->one('SELECT * FROM rateb_his_cost_alloc_rules WHERE id = :id AND company_id = :c', ['id' => $ruleId, 'c' => $companyId]);
        if ($rule === null || ($allowed !== null && !in_array((int) $rule['branch_id'], $allowed, true))) {
            throw new RuntimeException('rule_denied');
        }
        $rule['targets'] = $this->all('SELECT org_unit_id, cost_center_id, basis_value FROM rateb_his_cost_alloc_targets WHERE rule_id = :r AND company_id = :c ORDER BY id', ['r' => $ruleId, 'c' => $companyId]);

        return $rule;
    }

    /**
     * @param array<string, mixed> $input targets is a map of org unit id to basis value
     */
    public function saveRule(int $companyId, int $userId, int $ruleId, array $input, ?array $allowed): int
    {
        $branchId = (int) ($input['branch_id'] ?? 0);
        if ($ruleId > 0) {
            $branchId = (int) $this->rule($companyId, $ruleId, $allowed)['branch_id'];
        }
        if (!isset($this->facilities($companyId, $allowed)[$branchId])) {
            throw new RuntimeException('facility_denied');
        }
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 160) {
            throw new RuntimeException('invalid_name');
        }
        $method = (string) ($input['method'] ?? '');
        if (!in_array($method, ['direct', 'proportional'], true)) {
            throw new RuntimeException('invalid_method');
        }
        $basis = $method === 'direct' ? 'direct' : (string) ($input['basis'] ?? '');
        if ($method === 'proportional' && !in_array($basis, self::BASES, true)) {
            throw new RuntimeException('invalid_basis');
        }
        $label = trim((string) ($input['basis_label'] ?? ''));
        if ($basis === 'driver' && $label === '') {
            throw new RuntimeException('basis_label_required');
        }
        if (mb_strlen($label) > 120) {
            throw new RuntimeException('invalid_basis');
        }
        $source = (int) ($input['source_cost_center_id'] ?? 0);
        if (!isset($this->centers($companyId, $branchId)[$source])) {
            throw new RuntimeException('source_denied');
        }
        $account = (int) ($input['source_account_id'] ?? 0);
        if ($account > 0 && !isset($this->expenseAccounts($companyId)[$account])) {
            throw new RuntimeException('account_denied');
        }
        $raw = is_array($input['targets'] ?? null) ? $input['targets'] : [];
        if ($raw === []) {
            throw new RuntimeException('targets_required');
        }
        if ($method === 'direct' && count($raw) !== 1) {
            throw new RuntimeException('direct_one_target');
        }
        $units = $this->units($companyId, $branchId);
        $targets = [];
        $total = 0;
        foreach ($raw as $unitId => $value) {
            $unit = $units[(int) $unitId] ?? null;
            if ($unit === null) {
                throw new RuntimeException('target_denied');
            }
            $cc = $unit['cost_center_id'];
            if ($cc === $source) {
                throw new RuntimeException('source_is_target');
            }
            if (isset($targets[$cc])) {
                throw new RuntimeException('duplicate_target');
            }
            $scaled = 0;
            if ($basis === 'percent' || $basis === 'driver') {
                $scaled = self::scaled($value);
            } elseif ($basis === 'direct' || $basis === 'equal') {
                $scaled = 10000;
            }
            $total += $scaled;
            $targets[$cc] = [(int) $unitId, $scaled];
        }
        if ($basis === 'percent' && $total !== 1000000) {
            throw new RuntimeException('percent_total');
        }

        $this->erp->beginTransaction();
        try {
            $params = [
                'c' => $companyId, 'n' => $name, 's' => $source, 'a' => $account > 0 ? $account : null,
                'm' => $method, 'b' => $basis, 'l' => $label !== '' ? $label : null, 'u' => $userId,
            ];
            if ($ruleId > 0) {
                $this->erp->prepare('UPDATE rateb_his_cost_alloc_rules SET name = :n, source_cost_center_id = :s, source_account_id = :a, method = :m, basis = :b, basis_label = :l, updated_by_user_id = :u WHERE id = :id AND company_id = :c')
                    ->execute($params + ['id' => $ruleId]);
                $this->erp->prepare('DELETE FROM rateb_his_cost_alloc_targets WHERE rule_id = :id AND company_id = :c')->execute(['id' => $ruleId, 'c' => $companyId]);
            } else {
                $this->erp->prepare('INSERT INTO rateb_his_cost_alloc_rules (company_id, branch_id, name, source_cost_center_id, source_account_id, method, basis, basis_label, created_by_user_id) VALUES (:c, :br, :n, :s, :a, :m, :b, :l, :u)')
                    ->execute($params + ['br' => $branchId]);
                $ruleId = (int) $this->erp->lastInsertId();
            }
            $insert = $this->erp->prepare('INSERT INTO rateb_his_cost_alloc_targets (rule_id, company_id, org_unit_id, cost_center_id, basis_value) VALUES (?, ?, ?, ?, ?)');
            foreach ($targets as $cc => [$unitId, $scaled]) {
                $insert->execute([$ruleId, $companyId, $unitId, $cc, self::unscale($scaled)]);
            }
            $this->erp->commit();
        } catch (Throwable $e) {
            $this->erp->rollBack();
            throw $e;
        }

        return $ruleId;
    }

    /** @return array<string, mixed> */
    public function setRuleStatus(int $companyId, int $userId, int $ruleId, string $status, ?array $allowed): array
    {
        $rule = $this->rule($companyId, $ruleId, $allowed);
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('rule_denied');
        }
        $this->erp->prepare('UPDATE rateb_his_cost_alloc_rules SET status = :s, updated_by_user_id = :u WHERE id = :id AND company_id = :c')
            ->execute(['s' => $status, 'u' => $userId, 'id' => $ruleId, 'c' => $companyId]);

        return $rule;
    }

    /** @return array<string, mixed> */
    public function preview(int $companyId, int $ruleId, int $periodId, ?array $allowed): array
    {
        $rule = $this->rule($companyId, $ruleId, $allowed);
        if ($rule['status'] !== 'active') {
            throw new RuntimeException('rule_inactive');
        }
        $branchId = (int) $rule['branch_id'];
        if (!isset($this->facilities($companyId, $allowed)[$branchId])) {
            throw new RuntimeException('facility_denied');
        }
        $period = $this->periods($companyId)[$periodId] ?? null;
        if ($period === null) {
            throw new RuntimeException('period_denied');
        }
        $end = (string) $period['end_date'];
        $start = (string) $period['start_date'];
        if ($period['status'] === 'closed' || $this->one("SELECT id FROM rateb_fiscal_periods WHERE company_id = :c AND :d BETWEEN start_date AND end_date AND status = 'closed' LIMIT 1", ['c' => $companyId, 'd' => $end]) !== null) {
            throw new RuntimeException('period_closed');
        }
        if ($this->one("SELECT id FROM rateb_his_cost_alloc_runs WHERE company_id = :c AND rule_id = :r AND fiscal_period_id = :p AND status = 'active'", ['c' => $companyId, 'r' => $ruleId, 'p' => $periodId]) !== null) {
            throw new RuntimeException('duplicate_run');
        }
        $source = (int) $rule['source_cost_center_id'];
        $centers = $this->centers($companyId, $branchId);
        if (!isset($centers[$source])) {
            throw new RuntimeException('source_denied');
        }
        $account = (int) ($rule['source_account_id'] ?? 0);
        $accounts = $this->expenseAccounts($companyId);
        if ($account > 0 && !isset($accounts[$account])) {
            throw new RuntimeException('account_denied');
        }

        $units = $this->units($companyId, $branchId);
        $targets = [];
        $weightTotal = 0;
        foreach ($rule['targets'] as $target) {
            $unit = $units[(int) $target['org_unit_id']] ?? null;
            if ($unit === null || $unit['cost_center_id'] !== (int) $target['cost_center_id']) {
                throw new RuntimeException('target_denied');
            }
            $weight = match ($rule['basis']) {
                'revenue' => max(0, $this->revenue($companyId, $branchId, $unit['cost_center_id'], $start, $end)) * 100,
                'direct', 'equal' => 10000,
                default => self::scaled($target['basis_value']),
            };
            $weightTotal += $weight;
            $targets[$unit['cost_center_id']] = ['unit' => $unit, 'weight' => $weight, 'amount' => 0];
        }
        if ($targets === []) {
            throw new RuntimeException('targets_required');
        }
        if ($weightTotal <= 0) {
            throw new RuntimeException('no_basis');
        }

        $includeUnbranched = $allowed === null && (int) ($centers[$source]['branch_id'] ?? 0) === 0;
        $lines = $this->sourceLines($companyId, $branchId, $source, $account, $start, $end, $includeUnbranched);
        $byAccount = [];
        foreach ($lines as $line) {
            $byAccount[$line['account_id']] = ($byAccount[$line['account_id']] ?? 0) + $line['amount'];
        }
        $byAccount = array_filter($byAccount, static fn (int $v): bool => $v > 0);
        $lines = array_values(array_filter($lines, static fn (array $l): bool => isset($byAccount[$l['account_id']])));
        if ($byAccount === []) {
            throw new RuntimeException('no_source_cost');
        }

        $journal = [];
        $weights = array_map(static fn (array $t): int => $t['weight'], $targets);
        foreach ($byAccount as $accountId => $amount) {
            $journal[] = ['account_id' => $accountId, 'cost_center_id' => $source, 'debit' => 0, 'credit' => $amount];
            foreach (self::split($amount, $weights) as $cc => $part) {
                if ($part > 0) {
                    $journal[] = ['account_id' => $accountId, 'cost_center_id' => $cc, 'debit' => $part, 'credit' => 0];
                    $targets[$cc]['amount'] += $part;
                }
            }
        }
        foreach ($targets as &$target) {
            $target['share'] = round($target['weight'] * 100 / $weightTotal, 4);
            $target['basis_value'] = self::unscale($target['weight']);
        }
        unset($target);

        $fingerprint = hash('sha256', json_encode([$companyId, $ruleId, $periodId, $rule['method'], $rule['basis'], $rule['basis_label'], $weights, array_column($lines, 'id'), $journal], JSON_THROW_ON_ERROR));

        return [
            'rule' => $rule,
            'period' => $period,
            'targets' => $targets,
            'sources' => $lines,
            'accounts' => $byAccount,
            'total' => array_sum($byAccount),
            'journal' => $journal,
            'fingerprint' => $fingerprint,
        ];
    }

    public function execute(int $companyId, int $userId, int $ruleId, int $periodId, string $fingerprint, ?array $allowed): int
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $ruleId, $periodId, $fingerprint, $allowed): int {
            $plan = $this->preview($companyId, $ruleId, $periodId, $allowed);
            if (!hash_equals($plan['fingerprint'], $fingerprint)) {
                throw new RuntimeException('preview_changed');
            }
            $rule = $plan['rule'];
            $period = $plan['period'];
            $branchId = (int) $rule['branch_id'];
            $this->erp->beginTransaction();
            try {
                $this->erp->prepare('INSERT INTO rateb_his_cost_alloc_runs (company_id, branch_id, rule_id, rule_name, fiscal_period_id, period_start, period_end, source_cost_center_id, source_account_id, method, basis, basis_label, fingerprint, created_by_user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$companyId, $branchId, $ruleId, $rule['name'], $periodId, $period['start_date'], $period['end_date'], $rule['source_cost_center_id'], $rule['source_account_id'], $rule['method'], $rule['basis'], $rule['basis_label'], $plan['fingerprint'], $userId]);
                $runId = (int) $this->erp->lastInsertId();
                $line = $this->erp->prepare('INSERT INTO rateb_his_cost_alloc_run_lines (run_id, company_id, org_unit_id, cost_center_id, basis_value, share_percent, calculated_amount) VALUES (?,?,?,?,?,?,?)');
                foreach ($plan['targets'] as $cc => $target) {
                    $line->execute([$runId, $companyId, $target['unit']['id'], $cc, $target['basis_value'], number_format($target['share'], 4, '.', ''), self::decimal($target['amount'])]);
                }
                $src = $this->erp->prepare('INSERT INTO rateb_his_cost_alloc_sources (run_id, company_id, journal_entry_id, journal_line_id, account_id) VALUES (?,?,?,?,?)');
                foreach ($plan['sources'] as $source) {
                    $src->execute([$runId, $companyId, $source['entry_id'], $source['id'], $source['account_id']]);
                }
                $this->erp->commit();
            } catch (Throwable $e) {
                $this->erp->rollBack();
                if ($e instanceof \PDOException && (string) $e->getCode() === '23000') {
                    throw new RuntimeException('duplicate_run');
                }
                throw $e;
            }

            $marker = self::MARKER . $runId . ']';
            $journalLines = array_map(static fn (array $l): array => [
                'account_id' => $l['account_id'],
                'cost_center_id' => $l['cost_center_id'],
                'debit' => $l['debit'] / 100,
                'credit' => $l['credit'] / 100,
                'memo' => mb_substr($marker . ' ' . $rule['name'], 0, 255),
            ], $plan['journal']);
            try {
                $journalId = $this->withTenant($companyId, static fn (): int => (new AccountingService())->createManualDraft(
                    $companyId,
                    (string) $period['end_date'],
                    mb_substr($marker . ' Cost allocation: ' . $rule['name'] . ' (' . $period['name'] . ')', 0, 500),
                    mb_substr($marker . ' توزيع تكاليف: ' . $rule['name'] . ' (' . $period['name'] . ')', 0, 500),
                    $journalLines,
                    $userId,
                    $branchId
                ));
                $created = $this->one('SELECT company_id, branch_id, status FROM rateb_journal_entries WHERE id = :id', ['id' => $journalId]);
                if ($created === null || (int) $created['company_id'] !== $companyId || $created['status'] !== 'draft') {
                    throw new RuntimeException('journal_failed');
                }
                $this->erp->prepare('UPDATE rateb_his_cost_alloc_runs SET journal_entry_id = :j WHERE id = :id AND company_id = :c')->execute(['j' => $journalId, 'id' => $runId, 'c' => $companyId]);
            } catch (Throwable $e) {
                if ($this->recoverJournal($companyId, $runId) === null) {
                    $this->erp->prepare('DELETE FROM rateb_his_cost_alloc_runs WHERE id = :id AND company_id = :c')->execute(['id' => $runId, 'c' => $companyId]);
                }
                error_log('HIS cost allocation journal failed: ' . $e->getMessage());
                throw new RuntimeException('journal_failed');
            }

            return $runId;
        });
    }

    /** @return list<array<string, mixed>> */
    public function runs(int $companyId, ?array $allowed): array
    {
        $rows = $this->all('SELECT r.*, e.entry_no, e.status AS journal_status, (SELECT COALESCE(SUM(l.calculated_amount), 0) FROM rateb_his_cost_alloc_run_lines l WHERE l.run_id = r.id) AS total
            FROM rateb_his_cost_alloc_runs r LEFT JOIN rateb_journal_entries e ON e.id = r.journal_entry_id AND e.company_id = r.company_id
            WHERE r.company_id = :c ORDER BY r.id DESC LIMIT 200', ['c' => $companyId]);

        return array_values(array_filter($rows, static fn (array $r): bool => $allowed === null || in_array((int) $r['branch_id'], $allowed, true)));
    }

    /** @return array<string, mixed> */
    public function run(int $companyId, int $runId, ?array $allowed): array
    {
        $run = $this->one('SELECT * FROM rateb_his_cost_alloc_runs WHERE id = :id AND company_id = :c', ['id' => $runId, 'c' => $companyId]);
        if ($run === null || ($allowed !== null && !in_array((int) $run['branch_id'], $allowed, true))) {
            throw new RuntimeException('run_denied');
        }
        $journalId = (int) ($run['journal_entry_id'] ?? 0) ?: (int) $this->recoverJournal($companyId, $runId);
        $run['journal_entry_id'] = $journalId ?: null;
        $run['lines'] = $this->all('SELECT * FROM rateb_his_cost_alloc_run_lines WHERE run_id = :r AND company_id = :c ORDER BY id', ['r' => $runId, 'c' => $companyId]);
        $run['sources'] = $this->all('SELECT s.journal_entry_id, s.journal_line_id, s.account_id, e.entry_no, e.entry_date, e.status, l.debit, l.credit
            FROM rateb_his_cost_alloc_sources s
            LEFT JOIN rateb_journal_entries e ON e.id = s.journal_entry_id AND e.company_id = s.company_id
            LEFT JOIN rateb_journal_lines l ON l.id = s.journal_line_id AND l.journal_entry_id = e.id
            WHERE s.run_id = :r AND s.company_id = :c ORDER BY s.id', ['r' => $runId, 'c' => $companyId]);
        $entry = $journalId > 0 ? $this->one('SELECT * FROM rateb_journal_entries WHERE id = :id AND company_id = :c', ['id' => $journalId, 'c' => $companyId]) : null;
        if ($entry !== null && !empty($entry['deleted_at'])) {
            $entry = null;
        }
        $run['journal'] = $entry;
        $run['journal_lines'] = $entry === null ? [] : $this->all('SELECT l.id, l.account_id, l.cost_center_id, l.debit, l.credit, l.memo, a.code AS account_code, a.name AS account_name, a.name_ar AS account_name_ar
            FROM rateb_journal_lines l INNER JOIN rateb_chart_of_accounts a ON a.id = l.account_id WHERE l.journal_entry_id = :j ORDER BY l.id', ['j' => $journalId]);
        $run['matches'] = $entry !== null && $this->matches($run);
        $run['cancellable'] = $run['status'] === 'active' && ($entry === null || (new AccountingService())->canDeleteManualJournal($entry));

        return $run;
    }

    /** @return array<string, mixed> */
    public function cancel(int $companyId, int $userId, int $runId, ?array $allowed): array
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $runId, $allowed): array {
            $run = $this->run($companyId, $runId, $allowed);
            if (!$run['cancellable']) {
                throw new RuntimeException('run_locked');
            }
            if ($run['journal'] !== null) {
                $journalId = (int) $run['journal']['id'];
                $deleted = $this->withTenant($companyId, static fn (): bool => (new AccountingService())->deleteManualDraft($journalId, $companyId));
                if (!$deleted || $this->one('SELECT id FROM rateb_journal_entries WHERE id = :id', ['id' => $journalId]) !== null) {
                    throw new RuntimeException('run_locked');
                }
            }
            $this->erp->beginTransaction();
            try {
                $this->erp->prepare("UPDATE rateb_his_cost_alloc_runs SET status = 'cancelled', cancelled_by_user_id = :u, cancelled_at = NOW() WHERE id = :id AND company_id = :c")
                    ->execute(['u' => $userId, 'id' => $runId, 'c' => $companyId]);
                $this->erp->prepare('UPDATE rateb_his_cost_alloc_sources SET active = 0 WHERE run_id = :id AND company_id = :c')->execute(['id' => $runId, 'c' => $companyId]);
                $this->erp->commit();
            } catch (Throwable $e) {
                $this->erp->rollBack();
                throw $e;
            }

            return $run;
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function centerNames(int $companyId): array
    {
        return array_column($this->all('SELECT id, code, name, name_ar FROM rateb_cost_centers WHERE company_id = :c', ['c' => $companyId]), null, 'id');
    }

    /** @return array<int, array<string, mixed>> */
    public function unitNames(int $companyId, int $branchId): array
    {
        $hr = array_column($this->all('SELECT id, name FROM rateb_hr_departments WHERE company_id = :c', ['c' => $companyId]), 'name', 'id');
        $stmt = $this->his->prepare('SELECT id, unit_type, hr_department_id, code, name, name_ar FROM his_org_units WHERE company_id = :c AND branch_id = :b');
        $stmt->execute(['c' => $companyId, 'b' => $branchId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $unit) {
            if ($unit['unit_type'] === 'department') {
                $unit['name'] = (string) ($hr[(int) $unit['hr_department_id']] ?? $unit['code']);
            }
            $out[(int) $unit['id']] = $unit;
        }

        return $out;
    }

    /**
     * Split cents by weight with the largest remainder method.
     * @param array<int, int> $weights
     * @return array<int, int>
     */
    public static function split(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        $parts = [];
        $remainders = [];
        foreach ($weights as $key => $weight) {
            if ($weight > 0 && $amount > intdiv(PHP_INT_MAX, $weight)) {
                $share = $weight / $total * $amount;
                $parts[$key] = (int) floor($share);
                $remainders[$key] = $share - $parts[$key];
                continue;
            }
            $product = $amount * $weight;
            $parts[$key] = intdiv($product, $total);
            $remainders[$key] = $product % $total;
        }
        $left = $amount - array_sum($parts);
        arsort($remainders);
        $order = array_keys($remainders);
        for ($i = 0; $left !== 0; $i++) {
            $step = $left > 0 ? 1 : -1;
            $parts[$order[$i % count($order)]] += $step;
            $left -= $step;
        }

        return $parts;
    }

    private function matches(array $run): bool
    {
        $net = [];
        $accounts = [];
        foreach ($run['journal_lines'] as $line) {
            $value = HisCostCenterReportService::cents($line['debit']) - HisCostCenterReportService::cents($line['credit']);
            $cc = (int) $line['cost_center_id'];
            $net[$cc] = ($net[$cc] ?? 0) + $value;
            $accounts[(int) $line['account_id']] = ($accounts[(int) $line['account_id']] ?? 0) + $value;
        }
        $expected = [];
        $total = 0;
        foreach ($run['lines'] as $line) {
            $amount = HisCostCenterReportService::cents($line['calculated_amount']);
            if ($amount > 0) {
                $expected[(int) $line['cost_center_id']] = $amount;
                $total += $amount;
            }
        }
        $expected[(int) $run['source_cost_center_id']] = -$total;
        ksort($net);
        ksort($expected);
        $sourceAccounts = array_map('intval', array_column($run['sources'], 'account_id'));

        return $net === $expected
            && array_filter($accounts) === []
            && array_diff(array_keys($accounts), $sourceAccounts) === []
            && (string) $run['journal']['entry_date'] === (string) $run['period_end'];
    }

    /** @return list<array<string, mixed>> */
    private function sourceLines(int $companyId, int $branchId, int $centerId, int $accountId, string $from, string $to, bool $unbranched): array
    {
        [$where, $params] = $this->ledger($companyId, $branchId, $centerId, 'expense', $from, $to, $unbranched);
        if ($accountId > 0) {
            $where .= ' AND l.account_id = :acc';
            $params['acc'] = $accountId;
        }
        $where .= ' AND NOT EXISTS (SELECT 1 FROM rateb_his_cost_alloc_sources s WHERE s.company_id = e.company_id AND s.active_line_id = l.id)';
        $rows = $this->all('SELECT l.id, l.journal_entry_id, l.account_id, l.debit, l.credit, e.entry_no, e.entry_date, a.code AS account_code, a.name AS account_name, a.name_ar AS account_name_ar' . $where . ' ORDER BY e.entry_date, e.id, l.id', $params);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'entry_id' => (int) $r['journal_entry_id'],
            'account_id' => (int) $r['account_id'],
            'entry_no' => (string) $r['entry_no'],
            'entry_date' => (string) $r['entry_date'],
            'account_code' => (string) $r['account_code'],
            'account_name' => (string) $r['account_name'],
            'account_name_ar' => (string) ($r['account_name_ar'] ?? ''),
            'amount' => HisCostCenterReportService::cents($r['debit']) - HisCostCenterReportService::cents($r['credit']),
        ], $rows);
    }

    private function revenue(int $companyId, int $branchId, int $centerId, string $from, string $to): int
    {
        [$where, $params] = $this->ledger($companyId, $branchId, $centerId, 'revenue', $from, $to, false);
        $row = $this->one('SELECT COALESCE(SUM(l.credit - l.debit), 0) AS total' . $where, $params);

        return HisCostCenterReportService::cents($row['total'] ?? 0);
    }

    /** @return array{0:string, 1:array<string, mixed>} */
    private function ledger(int $companyId, int $branchId, int $centerId, string $type, string $from, string $to, bool $unbranched): array
    {
        $parts = [];
        if ($this->hasColumn('rateb_journal_lines', 'branch_id')) {
            $parts[] = 'NULLIF(l.branch_id, 0)';
        }
        $entryBranch = $this->hasColumn('rateb_journal_entries', 'branch_id');
        if ($entryBranch) {
            $parts[] = 'NULLIF(e.branch_id, 0)';
        }
        if ($this->hasColumn('rateb_cost_centers', 'branch_id')) {
            $parts[] = 'NULLIF(cc.branch_id, 0)';
        }
        $expr = $parts === [] ? '0 + 0' : 'COALESCE(' . implode(', ', $parts) . ', 0)';
        $sql = " FROM rateb_journal_lines l
            INNER JOIN rateb_journal_entries e ON e.id = l.journal_entry_id
            INNER JOIN rateb_cost_centers cc ON cc.id = l.cost_center_id
            INNER JOIN rateb_chart_of_accounts a ON a.id = l.account_id
            WHERE cc.id = :cc AND cc.company_id = :c1 AND e.company_id = :c2
              AND (a.company_id = :c3 OR a.company_id IS NULL) AND a.account_type = :t
              AND e.status = 'posted' AND e.source_type <> 'year_end_close'
              AND e.entry_date BETWEEN :f AND :to
              AND {$expr} IN (:b" . ($unbranched ? ', 0' : '') . ')
              AND NOT EXISTS (SELECT 1 FROM rateb_his_cost_alloc_runs r WHERE r.journal_entry_id = e.id)';
        if ($this->hasColumn('rateb_his_interdept_entries', 'id')) {
            $sql .= ' AND NOT EXISTS (SELECT 1 FROM rateb_his_interdept_entries i WHERE i.journal_entry_id = e.id)';
        }
        if ($entryBranch) {
            $sql .= ' AND (NULLIF(e.branch_id, 0) IS NULL OR e.branch_id = :eb)';
        }
        if ($this->hasColumn('rateb_journal_entries', 'deleted_at')) {
            $sql .= ' AND e.deleted_at IS NULL';
        }
        $params = ['cc' => $centerId, 'c1' => $companyId, 'c2' => $companyId, 'c3' => $companyId, 't' => $type, 'f' => $from, 'to' => $to, 'b' => $branchId];
        if ($entryBranch) {
            $params['eb'] = $branchId;
        }

        return [$sql, $params];
    }

    private function recoverJournal(int $companyId, int $runId): ?int
    {
        $row = $this->one('SELECT id FROM rateb_journal_entries WHERE company_id = :c AND description LIKE :m ORDER BY id LIMIT 1', ['c' => $companyId, 'm' => self::MARKER . $runId . ']%']);
        if ($row === null) {
            return null;
        }
        $this->erp->prepare('UPDATE rateb_his_cost_alloc_runs SET journal_entry_id = :j WHERE id = :id AND company_id = :c AND journal_entry_id IS NULL')
            ->execute(['j' => (int) $row['id'], 'id' => $runId, 'c' => $companyId]);

        return (int) $row['id'];
    }

    private function withTenant(int $companyId, callable $work): mixed
    {
        $previous = TenantContext::companyId();
        if ($previous !== null && $previous > 0 && $previous !== $companyId && !TenantContext::isSuperAdmin()) {
            throw new RuntimeException('journal_failed');
        }
        TenantContext::setCompanyId($companyId);
        try {
            return $work();
        } finally {
            TenantContext::setCompanyId($previous);
        }
    }

    private function locked(int $companyId, callable $work): mixed
    {
        $name = 'his_cost_alloc_' . substr(md5((string) $this->erp->query('SELECT DATABASE()')->fetchColumn()), 0, 12) . '_' . $companyId;
        $stmt = $this->erp->prepare('SELECT GET_LOCK(:n, 10)');
        $stmt->execute(['n' => $name]);
        if ((int) $stmt->fetchColumn() !== 1) {
            throw new RuntimeException('busy');
        }
        try {
            return $work();
        } finally {
            $this->erp->prepare('SELECT RELEASE_LOCK(:n)')->execute(['n' => $name]);
        }
    }

    private static function scaled(mixed $value): int
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if (!preg_match('/^(\d{1,10})(?:\.(\d{1,4}))?$/', $value, $m)) {
            throw new RuntimeException('invalid_value');
        }
        $scaled = (int) $m[1] * 10000 + (int) str_pad($m[2] ?? '', 4, '0');
        if ($scaled <= 0) {
            throw new RuntimeException('invalid_value');
        }

        return $scaled;
    }

    private static function unscale(int $scaled): string
    {
        return intdiv($scaled, 10000) . '.' . str_pad((string) ($scaled % 10000), 4, '0', STR_PAD_LEFT);
    }

    private static function decimal(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql, array $params): array
    {
        $stmt = $this->erp->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    private function one(string $sql, array $params): ?array
    {
        return $this->all($sql, $params)[0] ?? null;
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->columns[$table . '.' . $column] ??= (int) $this->one('SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', ['t' => $table, 'c' => $column])['n'] > 0;
    }
}
