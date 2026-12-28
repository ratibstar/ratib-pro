<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Budgets for mapped healthcare cost centers.
 * Existing account budgets stay in rateb_budget_lines. Actuals come from posted ERP journals.
 */
final class HisCostCenterBudgetService
{
    public const ERRORS = [
        'csrf_invalid', 'unavailable', 'facility_denied', 'year_denied', 'center_denied',
        'account_denied', 'invalid_amount', 'busy',
    ];

    /** @var array<string, bool> */
    private array $columns = [];

    public function __construct(private PDO $erp, private PDO $his)
    {
    }

    public function ready(): bool
    {
        return $this->hasColumn('rateb_his_cost_center_budgets', 'id')
            && $this->hasColumn('rateb_his_cost_center_maps', 'id');
    }

    public static function installed(PDO $erp): bool
    {
        try {
            $stmt = $erp->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_center_budgets' AND COLUMN_NAME = 'id'");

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

    /**
     * @param array<int, array{cost_center_id:int, account_id:int, amount:string}> $lines
     * @return list<array<string, mixed>>
     */
    public function save(int $companyId, int $userId, int $branchId, int $year, array $lines, ?array $allowed): array
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $branchId, $year, $lines, $allowed): array {
            $this->assertScope($companyId, $branchId, $year, $allowed);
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
                $key = $centerId . ':' . $accountId;
                $clean[$key] = ['cost_center_id' => $centerId, 'account_id' => $accountId, 'amount' => $amount];
            }
            $this->erp->beginTransaction();
            try {
                $this->erp->prepare('DELETE FROM rateb_his_cost_center_budgets WHERE company_id = :c AND branch_id = :b AND fiscal_year = :y')
                    ->execute(['c' => $companyId, 'b' => $branchId, 'y' => $year]);
                $insert = $this->erp->prepare('INSERT INTO rateb_his_cost_center_budgets (company_id, branch_id, cost_center_id, account_id, fiscal_year, amount, created_by_user_id) VALUES (:c, :b, :cc, :a, :y, :amt, :u)');
                foreach ($clean as $line) {
                    if ($line['amount'] === 0) {
                        continue;
                    }
                    $insert->execute([
                        'c' => $companyId,
                        'b' => $branchId,
                        'cc' => $line['cost_center_id'],
                        'a' => $line['account_id'],
                        'y' => $year,
                        'amt' => $this->decimal($line['amount']),
                        'u' => $userId,
                    ]);
                }
                $this->erp->commit();
            } catch (Throwable $e) {
                if ($this->erp->inTransaction()) {
                    $this->erp->rollBack();
                }
                throw $e;
            }

            return $this->report($companyId, $branchId, $year, $allowed);
        });
    }

    /** @return list<array<string, mixed>> */
    public function report(int $companyId, int $branchId, int $year, ?array $allowed): array
    {
        $this->assertScope($companyId, $branchId, $year, $allowed);
        $centers = $this->centers($companyId, $branchId);
        $accounts = $this->accounts($companyId);
        $rows = [];
        foreach ($this->all('SELECT cost_center_id, account_id, amount FROM rateb_his_cost_center_budgets WHERE company_id = :c AND branch_id = :b AND fiscal_year = :y', ['c' => $companyId, 'b' => $branchId, 'y' => $year]) as $row) {
            $centerId = (int) $row['cost_center_id'];
            $accountId = (int) $row['account_id'];
            if (!isset($centers[$centerId], $accounts[$accountId])) {
                continue;
            }
            $rows[$centerId . ':' . $accountId] = [
                'cost_center_id' => $centerId,
                'account_id' => $accountId,
                'account_type' => (string) $accounts[$accountId]['account_type'],
                'budget' => HisCostCenterReportService::cents($row['amount']),
                'actual' => 0,
            ];
        }
        foreach ($this->actuals($companyId, $branchId, $year) as $actual) {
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

    public function accountBudgetUntouched(int $companyId, int $year): int
    {
        $row = $this->one('SELECT COUNT(*) AS n FROM rateb_budget_lines WHERE company_id = :c AND fiscal_year = :y', ['c' => $companyId, 'y' => $year]);

        return (int) ($row['n'] ?? 0);
    }

    private function assertScope(int $companyId, int $branchId, int $year, ?array $allowed): void
    {
        if ($year < 2000 || $year > 2100) {
            throw new RuntimeException('year_denied');
        }
        if (!isset($this->facilities($companyId, $allowed)[$branchId])) {
            throw new RuntimeException('facility_denied');
        }
    }

    /** @return list<array<string, mixed>> */
    private function actuals(int $companyId, int $branchId, int $year): array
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
        $rows = $this->all($sql, ['c1' => $companyId, 'c2' => $companyId, 'c3' => $companyId, 'f' => $year . '-01-01', 't' => $year . '-12-31', 'b' => $branchId]);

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
        $cents = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        if ($cents < 0 || (!$allowZero && $cents === 0)) {
            throw new RuntimeException('invalid_amount');
        }

        return $cents;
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
