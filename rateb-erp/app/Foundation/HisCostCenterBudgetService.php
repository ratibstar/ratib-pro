<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Fiscal-period budgets for mapped healthcare cost centers.
 * Approved amounts are compared with posted ERP journal lines. No second ledger.
 */
final class HisCostCenterBudgetService
{
    public const ERRORS = [
        'csrf_invalid', 'unavailable', 'facility_denied', 'period_denied', 'center_denied',
        'account_denied', 'invalid_amount', 'budget_locked', 'budget_empty', 'budget_denied', 'busy',
    ];

    /** @var array<string, bool> */
    private array $columns = [];

    public function __construct(private PDO $erp, private PDO $his)
    {
    }

    public function ready(): bool
    {
        return $this->hasColumn('rateb_his_cost_center_budgets', 'fiscal_period_id')
            && $this->hasColumn('rateb_his_cost_center_budget_docs', 'id')
            && $this->hasColumn('rateb_his_cost_center_maps', 'id')
            && $this->hasColumn('rateb_fiscal_periods', 'id');
    }

    public static function installed(PDO $erp): bool
    {
        try {
            $stmt = $erp->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_center_budgets' AND COLUMN_NAME = 'fiscal_period_id'");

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
        return array_column($this->all('SELECT id, name, start_date, end_date, status FROM rateb_fiscal_periods WHERE company_id = :c ORDER BY start_date, id', ['c' => $companyId]), null, 'id');
    }

    /** @return array<int, array<string, mixed>> */
    public function accounts(int $companyId): array
    {
        return array_column($this->all("SELECT id, code, name, name_ar, account_type FROM rateb_chart_of_accounts WHERE (company_id = :c OR company_id IS NULL) AND account_type IN ('revenue','expense') AND is_active = 1 ORDER BY account_type, code, id", ['c' => $companyId]), null, 'id');
    }

    /** @return array<int, array<string, mixed>> */
    public function centers(int $companyId, int $branchId): array
    {
        $allocation = new HisCostAllocationService($this->erp, $this->his);
        $out = [];
        foreach ($allocation->units($companyId, $branchId) as $unit) {
            $centerId = (int) $unit['cost_center_id'];
            $center = $allocation->centers($companyId, $branchId)[$centerId] ?? null;
            if ($center === null) {
                continue;
            }
            if (!isset($out[$centerId])) {
                $out[$centerId] = $center + ['units' => []];
            }
            $out[$centerId]['units'][] = $unit;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function document(int $companyId, int $branchId, int $periodId, ?array $allowed): array
    {
        $period = $this->period($companyId, $branchId, $periodId, $allowed);
        $row = $this->one('SELECT * FROM rateb_his_cost_center_budget_docs WHERE company_id = :c AND branch_id = :b AND fiscal_period_id = :p', ['c' => $companyId, 'b' => $branchId, 'p' => $periodId]);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'status' => (string) ($row['status'] ?? 'draft'),
            'period' => $period,
            'editable' => in_array((string) ($row['status'] ?? 'draft'), ['draft', 'rejected'], true),
        ];
    }

    /**
     * @param array<int, array{cost_center_id:int, account_id:int, amount:string}> $lines
     * @return list<array<string, mixed>>
     */
    public function save(int $companyId, int $userId, int $branchId, int $periodId, array $lines, ?array $allowed): array
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $branchId, $periodId, $lines, $allowed): array {
            $period = $this->period($companyId, $branchId, $periodId, $allowed);
            $doc = $this->ensureDoc($companyId, $userId, $branchId, $periodId);
            if (!in_array($doc['status'], ['draft', 'rejected'], true)) {
                throw new RuntimeException('budget_locked');
            }
            $centers = $this->centers($companyId, $branchId);
            $accounts = $this->accounts($companyId);
            $clean = [];
            foreach ($lines as $line) {
                $centerId = (int) ($line['cost_center_id'] ?? 0);
                $accountId = (int) ($line['account_id'] ?? 0);
                if (!isset($centers[$centerId])) {
                    throw new RuntimeException('center_denied');
                }
                if (!isset($accounts[$accountId])) {
                    throw new RuntimeException('account_denied');
                }
                $amount = $this->cents($line['amount'] ?? '0', true);
                $clean[$centerId . ':' . $accountId] = ['cost_center_id' => $centerId, 'account_id' => $accountId, 'amount' => $amount];
            }
            $year = (int) substr((string) $period['start_date'], 0, 4);
            $this->erp->beginTransaction();
            try {
                $this->erp->prepare('DELETE FROM rateb_his_cost_center_budgets WHERE company_id = :c AND branch_id = :b AND fiscal_period_id = :p')
                    ->execute(['c' => $companyId, 'b' => $branchId, 'p' => $periodId]);
                $insert = $this->erp->prepare('INSERT INTO rateb_his_cost_center_budgets (company_id, branch_id, cost_center_id, account_id, fiscal_year, fiscal_period_id, doc_id, amount, created_by_user_id) VALUES (:c, :b, :cc, :a, :y, :p, :d, :amt, :u)');
                foreach ($clean as $line) {
                    if ($line['amount'] === 0) {
                        continue;
                    }
                    $insert->execute([
                        'c' => $companyId, 'b' => $branchId, 'cc' => $line['cost_center_id'], 'a' => $line['account_id'],
                        'y' => $year, 'p' => $periodId, 'd' => $doc['id'], 'amt' => $this->decimal($line['amount']), 'u' => $userId,
                    ]);
                }
                $this->erp->prepare("UPDATE rateb_his_cost_center_budget_docs SET status = 'draft', approved_by_user_id = NULL, approved_at = NULL WHERE id = :id AND company_id = :c")
                    ->execute(['id' => $doc['id'], 'c' => $companyId]);
                $this->erp->commit();
            } catch (Throwable $e) {
                if ($this->erp->inTransaction()) {
                    $this->erp->rollBack();
                }
                throw $e;
            }

            return $this->report($companyId, $branchId, $periodId, $allowed);
        });
    }

    public function submit(int $companyId, int $userId, int $branchId, int $periodId, ?array $allowed): void
    {
        $this->locked($companyId, function () use ($companyId, $userId, $branchId, $periodId, $allowed): void {
            $this->period($companyId, $branchId, $periodId, $allowed);
            $doc = $this->ensureDoc($companyId, $userId, $branchId, $periodId);
            if (!in_array($doc['status'], ['draft', 'rejected'], true)) {
                throw new RuntimeException('budget_locked');
            }
            $count = $this->one('SELECT COUNT(*) AS n FROM rateb_his_cost_center_budgets WHERE company_id = :c AND doc_id = :d', ['c' => $companyId, 'd' => $doc['id']]);
            if ((int) ($count['n'] ?? 0) < 1) {
                throw new RuntimeException('budget_empty');
            }
            $this->erp->prepare("UPDATE rateb_his_cost_center_budget_docs SET status = 'submitted', submitted_by_user_id = :u, submitted_at = NOW() WHERE id = :id AND company_id = :c")
                ->execute(['u' => $userId, 'id' => $doc['id'], 'c' => $companyId]);
        });
    }

    public function approve(int $companyId, int $userId, int $branchId, int $periodId, ?array $allowed): void
    {
        $this->transition($companyId, $branchId, $periodId, $allowed, 'submitted', 'approved', $userId);
    }

    public function reject(int $companyId, int $userId, int $branchId, int $periodId, ?array $allowed): void
    {
        $this->transition($companyId, $branchId, $periodId, $allowed, 'submitted', 'rejected', $userId);
    }

    public function reopen(int $companyId, int $userId, int $branchId, int $periodId, ?array $allowed): void
    {
        $this->transition($companyId, $branchId, $periodId, $allowed, 'approved', 'draft', $userId);
    }

    /** @return list<array<string, mixed>> */
    public function report(int $companyId, int $branchId, int $periodId, ?array $allowed): array
    {
        $period = $this->period($companyId, $branchId, $periodId, $allowed);
        $centers = $this->centers($companyId, $branchId);
        $accounts = $this->accounts($companyId);
        $doc = $this->document($companyId, $branchId, $periodId, $allowed);
        $approved = $doc['status'] === 'approved';
        $rows = [];
        foreach ($this->all('SELECT cost_center_id, account_id, amount FROM rateb_his_cost_center_budgets WHERE company_id = :c AND branch_id = :b AND fiscal_period_id = :p', ['c' => $companyId, 'b' => $branchId, 'p' => $periodId]) as $row) {
            $centerId = (int) $row['cost_center_id'];
            $accountId = (int) $row['account_id'];
            if (!isset($centers[$centerId], $accounts[$accountId])) {
                continue;
            }
            $rows[$centerId . ':' . $accountId] = [
                'cost_center_id' => $centerId,
                'account_id' => $accountId,
                'account_type' => (string) $accounts[$accountId]['account_type'],
                'draft' => HisCostCenterReportService::cents($row['amount']),
                'budget' => $approved ? HisCostCenterReportService::cents($row['amount']) : 0,
                'actual' => 0,
            ];
        }
        foreach ($this->actuals($companyId, $branchId, (string) $period['start_date'], (string) $period['end_date']) as $actual) {
            $centerId = (int) $actual['cost_center_id'];
            $accountId = (int) $actual['account_id'];
            if (!isset($centers[$centerId], $accounts[$accountId])) {
                continue;
            }
            $key = $centerId . ':' . $accountId;
            $rows[$key] ??= [
                'cost_center_id' => $centerId,
                'account_id' => $accountId,
                'account_type' => (string) $accounts[$accountId]['account_type'],
                'draft' => 0,
                'budget' => 0,
                'actual' => 0,
            ];
            $rows[$key]['actual'] = (int) $actual['amount'];
        }
        foreach ($rows as &$row) {
            $row['variance'] = $row['account_type'] === 'expense' ? $row['budget'] - $row['actual'] : $row['actual'] - $row['budget'];
        }
        unset($row);
        ksort($rows);

        return array_values($rows);
    }

    /**
     * @return array{facilities: list<array<string, mixed>>, units: list<array<string, mixed>>, centers: list<array<string, mixed>>}
     */
    public function compare(int $companyId, int $periodId, ?array $allowed, int $branchId = 0): array
    {
        $facilities = $this->facilities($companyId, $allowed);
        if ($branchId > 0 && !isset($facilities[$branchId])) {
            throw new RuntimeException('facility_denied');
        }
        $scope = $branchId > 0 ? [$branchId => $facilities[$branchId]] : $facilities;
        $facilityRows = [];
        $unitRows = [];
        $centerRows = [];
        foreach ($scope as $id => $facility) {
            $lines = $this->report($companyId, (int) $id, $periodId, $allowed);
            $centers = $this->centers($companyId, (int) $id);
            $budget = 0;
            $actual = 0;
            $byCenter = [];
            foreach ($lines as $line) {
                $budget += (int) $line['budget'];
                $actual += (int) $line['actual'];
                $centerId = (int) $line['cost_center_id'];
                $byCenter[$centerId] ??= ['budget' => 0, 'actual' => 0];
                $byCenter[$centerId]['budget'] += (int) $line['budget'];
                $byCenter[$centerId]['actual'] += (int) $line['actual'];
            }
            $facilityRows[] = [
                'branch_id' => (int) $id,
                'name' => (string) $facility['name'],
                'budget' => $budget,
                'actual' => $actual,
                'variance' => $budget - $actual,
            ];
            foreach ($byCenter as $centerId => $totals) {
                $center = $centers[$centerId] ?? ['code' => (string) $centerId, 'name' => '', 'units' => []];
                $centerRows[] = [
                    'branch_id' => (int) $id,
                    'facility' => (string) $facility['name'],
                    'cost_center_id' => (int) $centerId,
                    'code' => (string) ($center['code'] ?? ''),
                    'name' => (string) ($center['name'] ?? ''),
                    'name_ar' => (string) ($center['name_ar'] ?? ''),
                    'budget' => $totals['budget'],
                    'actual' => $totals['actual'],
                    'variance' => $totals['budget'] - $totals['actual'],
                ];
                $units = $center['units'] ?? [];
                $shared = count($units) > 1;
                foreach ($units as $unit) {
                    $unitRows[] = [
                        'branch_id' => (int) $id,
                        'facility' => (string) $facility['name'],
                        'unit_id' => (int) $unit['id'],
                        'unit' => (string) ($unit['name'] ?? ''),
                        'department' => (string) ($unit['department'] ?? ''),
                        'cost_center_id' => (int) $centerId,
                        'shared' => $shared,
                        'budget' => $totals['budget'],
                        'actual' => $totals['actual'],
                        'variance' => $totals['budget'] - $totals['actual'],
                    ];
                }
            }
        }

        return ['facilities' => $facilityRows, 'units' => $unitRows, 'centers' => $centerRows];
    }

    public function accountBudgetUntouched(int $companyId, int $year): int
    {
        if (!$this->hasColumn('rateb_budget_lines', 'id')) {
            return 0;
        }
        $row = $this->one('SELECT COUNT(*) AS n FROM rateb_budget_lines WHERE company_id = :c AND fiscal_year = :y', ['c' => $companyId, 'y' => $year]);

        return (int) ($row['n'] ?? 0);
    }

    private function transition(int $companyId, int $branchId, int $periodId, ?array $allowed, string $from, string $to, int $userId): void
    {
        $this->locked($companyId, function () use ($companyId, $branchId, $periodId, $allowed, $from, $to, $userId): void {
            $this->period($companyId, $branchId, $periodId, $allowed);
            $doc = $this->one('SELECT id, status FROM rateb_his_cost_center_budget_docs WHERE company_id = :c AND branch_id = :b AND fiscal_period_id = :p', ['c' => $companyId, 'b' => $branchId, 'p' => $periodId]);
            if ($doc === null || (string) $doc['status'] !== $from) {
                throw new RuntimeException('budget_denied');
            }
            if ($to === 'approved') {
                $this->erp->prepare("UPDATE rateb_his_cost_center_budget_docs SET status = 'approved', approved_by_user_id = :u, approved_at = NOW() WHERE id = :id AND company_id = :c")
                    ->execute(['u' => $userId, 'id' => $doc['id'], 'c' => $companyId]);
                return;
            }
            $this->erp->prepare('UPDATE rateb_his_cost_center_budget_docs SET status = :s, approved_by_user_id = NULL, approved_at = NULL WHERE id = :id AND company_id = :c')
                ->execute(['s' => $to, 'id' => $doc['id'], 'c' => $companyId]);
        });
    }

    /** @return array<string, mixed> */
    private function period(int $companyId, int $branchId, int $periodId, ?array $allowed): array
    {
        if (!isset($this->facilities($companyId, $allowed)[$branchId])) {
            throw new RuntimeException('facility_denied');
        }
        $period = $this->periods($companyId)[$periodId] ?? null;
        if ($period === null) {
            throw new RuntimeException('period_denied');
        }

        return $period;
    }

    /** @return array{id:int, status:string} */
    private function ensureDoc(int $companyId, int $userId, int $branchId, int $periodId): array
    {
        $row = $this->one('SELECT id, status FROM rateb_his_cost_center_budget_docs WHERE company_id = :c AND branch_id = :b AND fiscal_period_id = :p', ['c' => $companyId, 'b' => $branchId, 'p' => $periodId]);
        if ($row !== null) {
            return ['id' => (int) $row['id'], 'status' => (string) $row['status']];
        }
        $this->erp->prepare('INSERT INTO rateb_his_cost_center_budget_docs (company_id, branch_id, fiscal_period_id, status, created_by_user_id) VALUES (:c, :b, :p, \'draft\', :u)')
            ->execute(['c' => $companyId, 'b' => $branchId, 'p' => $periodId, 'u' => $userId]);

        return ['id' => (int) $this->erp->lastInsertId(), 'status' => 'draft'];
    }

    /** @return list<array<string, mixed>> */
    private function actuals(int $companyId, int $branchId, string $from, string $to): array
    {
        $parts = [];
        if ($this->hasColumn('rateb_journal_lines', 'branch_id')) {
            $parts[] = 'NULLIF(l.branch_id, 0)';
        }
        if ($this->hasColumn('rateb_journal_entries', 'branch_id')) {
            $parts[] = 'NULLIF(e.branch_id, 0)';
        }
        if ($this->hasColumn('rateb_cost_centers', 'branch_id')) {
            $parts[] = 'NULLIF(cc.branch_id, 0)';
        }
        $expr = $parts === [] ? '0' : 'COALESCE(' . implode(', ', $parts) . ', 0)';
        $sql = "SELECT l.cost_center_id, l.account_id, a.account_type,
                SUM(CASE WHEN a.account_type = 'revenue' THEN l.credit - l.debit ELSE l.debit - l.credit END) AS amount
            FROM rateb_journal_lines l
            INNER JOIN rateb_journal_entries e ON e.id = l.journal_entry_id
            INNER JOIN rateb_cost_centers cc ON cc.id = l.cost_center_id
            INNER JOIN rateb_chart_of_accounts a ON a.id = l.account_id
            WHERE cc.company_id = :c1 AND e.company_id = :c2 AND (a.company_id = :c3 OR a.company_id IS NULL)
              AND e.status = 'posted' AND e.source_type <> 'year_end_close'
              AND a.account_type IN ('revenue','expense')
              AND e.entry_date BETWEEN :f AND :t
              AND {$expr} IN (:b, 0)";
        if ($this->hasColumn('rateb_journal_entries', 'deleted_at')) {
            $sql .= ' AND e.deleted_at IS NULL';
        }
        $sql .= ' GROUP BY l.cost_center_id, l.account_id, a.account_type';
        $rows = $this->all($sql, ['c1' => $companyId, 'c2' => $companyId, 'c3' => $companyId, 'f' => $from, 't' => $to, 'b' => $branchId]);

        return array_map(static fn (array $row): array => [
            'cost_center_id' => (int) $row['cost_center_id'],
            'account_id' => (int) $row['account_id'],
            'amount' => HisCostCenterReportService::cents($row['amount']),
        ], $rows);
    }

    private function cents(mixed $value, bool $allowZero): int
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ($value === '' && $allowZero) {
            return 0;
        }
        if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', $value, $m)) {
            throw new RuntimeException('invalid_amount');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    private function decimal(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function locked(int $companyId, callable $work): mixed
    {
        $name = 'his_cc_budget_' . substr(md5((string) $this->erp->query('SELECT DATABASE()')->fetchColumn()), 0, 12) . '_' . $companyId;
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
