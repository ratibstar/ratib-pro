<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\Core\TenantContext;
use Rateb\App\Services\AccountingService;
use RuntimeException;
use Throwable;

/**
 * Moves an amount between two mapped HIS units in one facility.
 * The journal stays a draft until the existing accounting approval flow posts it.
 */
final class HisInterdepartmentService
{
    public const MARKER = '[HIS_INTERDEPT:';

    public const ERRORS = [
        'csrf_invalid', 'unavailable', 'facility_denied', 'unit_denied', 'same_unit', 'same_center',
        'account_denied', 'invalid_amount', 'invalid_date', 'period_closed', 'description_required',
        'entry_denied', 'entry_locked', 'not_posted', 'already_reversed', 'journal_changed',
        'submit_failed', 'busy', 'journal_failed',
    ];

    /** @var array<string, bool> */
    private array $columns = [];

    public function __construct(private PDO $erp, private PDO $his)
    {
    }

    public function ready(): bool
    {
        return $this->hasColumn('rateb_his_interdept_entries', 'id');
    }

    public static function installed(PDO $erp): bool
    {
        try {
            $stmt = $erp->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_interdept_entries' AND COLUMN_NAME = 'id'");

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
    public function units(int $companyId, int $branchId): array
    {
        return (new HisCostAllocationService($this->erp, $this->his))->units($companyId, $branchId);
    }

    /** @return array<int, array<string, mixed>> */
    public function centerNames(int $companyId): array
    {
        return (new HisCostAllocationService($this->erp, $this->his))->centerNames($companyId);
    }

    /** @return array<int, array<string, mixed>> */
    public function unitNames(int $companyId, int $branchId): array
    {
        return (new HisCostAllocationService($this->erp, $this->his))->unitNames($companyId, $branchId);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function create(int $companyId, int $userId, array $input, ?array $allowed): int
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $input, $allowed): int {
            $prepared = $this->prepare($companyId, $input, $allowed);

            return $this->store($companyId, $userId, $prepared, null);
        });
    }

    /** @return list<array<string, mixed>> */
    public function entries(int $companyId, ?array $allowed): array
    {
        $rows = $this->all('SELECT e.*, j.entry_no, j.status AS journal_status, j.submitted_for_approval_at
            FROM rateb_his_interdept_entries e
            LEFT JOIN rateb_journal_entries j ON j.id = e.journal_entry_id AND j.company_id = e.company_id
            WHERE e.company_id = :c ORDER BY e.id DESC LIMIT 200', ['c' => $companyId]);

        return array_values(array_filter($rows, static fn (array $r): bool => $allowed === null || in_array((int) $r['branch_id'], $allowed, true)));
    }

    /** @return array<string, mixed> */
    public function entry(int $companyId, int $entryId, ?array $allowed): array
    {
        $row = $this->one('SELECT * FROM rateb_his_interdept_entries WHERE id = :id AND company_id = :c', ['id' => $entryId, 'c' => $companyId]);
        if ($row === null || ($allowed !== null && !in_array((int) $row['branch_id'], $allowed, true))) {
            throw new RuntimeException('entry_denied');
        }
        $journalId = (int) ($row['journal_entry_id'] ?? 0) ?: (int) $this->recoverJournal($companyId, $entryId);
        $row['journal_entry_id'] = $journalId ?: null;
        $journal = $journalId > 0 ? $this->one('SELECT * FROM rateb_journal_entries WHERE id = :id AND company_id = :c', ['id' => $journalId, 'c' => $companyId]) : null;
        if ($journal !== null && !empty($journal['deleted_at'])) {
            $journal = null;
        }
        $row['journal'] = $journal;
        $row['journal_lines'] = $journal === null ? [] : $this->all('SELECT l.id, l.account_id, l.cost_center_id, l.debit, l.credit, l.memo, a.code AS account_code, a.name AS account_name, a.name_ar AS account_name_ar
            FROM rateb_journal_lines l INNER JOIN rateb_chart_of_accounts a ON a.id = l.account_id WHERE l.journal_entry_id = :j ORDER BY l.id', ['j' => $journalId]);
        $row['matches'] = $journal !== null && $this->matches($row);
        $accounting = new AccountingService();
        $row['cancellable'] = $row['status'] === 'active' && ($journal === null || $accounting->canDeleteManualJournal($journal));
        $row['submittable'] = $row['status'] === 'active' && $journal !== null && ($journal['status'] ?? '') === 'draft' && !$accounting->isSubmittedForApproval($journal) && $row['matches'];
        $reversal = $this->one("SELECT id FROM rateb_his_interdept_entries WHERE company_id = :c AND reverses_id = :id AND status = 'active'", ['c' => $companyId, 'id' => $entryId]);
        $row['reversal_id'] = $reversal !== null ? (int) $reversal['id'] : null;
        $row['reversible'] = $row['status'] === 'active' && $row['reverses_id'] === null && $journal !== null && ($journal['status'] ?? '') === 'posted' && $row['matches'] && $row['reversal_id'] === null;

        return $row;
    }

    /** @return array<string, mixed> */
    public function submit(int $companyId, int $entryId, ?array $allowed): array
    {
        return $this->locked($companyId, function () use ($companyId, $entryId, $allowed): array {
            $entry = $this->entry($companyId, $entryId, $allowed);
            if (!$entry['submittable']) {
                throw new RuntimeException($entry['matches'] ? 'entry_locked' : 'journal_changed');
            }
            $error = $this->withTenant($companyId, static fn (): ?string => (new AccountingService())->submitJournalForApproval((int) $entry['journal']['id'], $companyId));
            if ($error !== null) {
                throw new RuntimeException('submit_failed');
            }

            return $this->entry($companyId, $entryId, $allowed);
        });
    }

    /** @return array<string, mixed> */
    public function cancel(int $companyId, int $userId, int $entryId, ?array $allowed): array
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $entryId, $allowed): array {
            $entry = $this->entry($companyId, $entryId, $allowed);
            if (!$entry['cancellable']) {
                throw new RuntimeException('entry_locked');
            }
            if ($entry['journal'] !== null) {
                $journalId = (int) $entry['journal']['id'];
                $deleted = $this->withTenant($companyId, static fn (): bool => (new AccountingService())->deleteManualDraft($journalId, $companyId));
                if (!$deleted || $this->one('SELECT id FROM rateb_journal_entries WHERE id = :id', ['id' => $journalId]) !== null) {
                    throw new RuntimeException('entry_locked');
                }
            }
            $this->erp->prepare("UPDATE rateb_his_interdept_entries SET status = 'cancelled', reverses_id = NULL, cancelled_by_user_id = :u, cancelled_at = NOW() WHERE id = :id AND company_id = :c")
                ->execute(['u' => $userId, 'id' => $entryId, 'c' => $companyId]);

            return $entry;
        });
    }

    public function reverse(int $companyId, int $userId, int $entryId, string $entryDate, ?array $allowed): int
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $entryId, $entryDate, $allowed): int {
            $entry = $this->entry($companyId, $entryId, $allowed);
            if ($entry['status'] !== 'active' || $entry['reverses_id'] !== null) {
                throw new RuntimeException('entry_denied');
            }
            if ($entry['reversal_id'] !== null) {
                throw new RuntimeException('already_reversed');
            }
            if ($entry['journal'] === null || ($entry['journal']['status'] ?? '') !== 'posted') {
                throw new RuntimeException('not_posted');
            }
            if (!$entry['matches']) {
                throw new RuntimeException('journal_changed');
            }
            $prepared = $this->prepare($companyId, [
                'branch_id' => (int) $entry['branch_id'],
                'from_org_unit_id' => (int) $entry['to_org_unit_id'],
                'to_org_unit_id' => (int) $entry['from_org_unit_id'],
                'account_id' => (int) $entry['account_id'],
                'amount' => (string) $entry['amount'],
                'entry_date' => $entryDate,
                'description' => 'Reversal of entry ' . $entryId,
            ], $allowed);
            if ((int) $prepared['from_cost_center_id'] !== (int) $entry['to_cost_center_id'] || (int) $prepared['to_cost_center_id'] !== (int) $entry['from_cost_center_id']) {
                throw new RuntimeException('unit_denied');
            }

            return $this->store($companyId, $userId, $prepared, $entryId);
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function prepare(int $companyId, array $input, ?array $allowed): array
    {
        $branchId = (int) ($input['branch_id'] ?? 0);
        $facilities = $this->facilities($companyId, $allowed);
        if ($branchId < 1 || !isset($facilities[$branchId])) {
            throw new RuntimeException('facility_denied');
        }
        $units = $this->units($companyId, $branchId);
        $fromId = (int) ($input['from_org_unit_id'] ?? 0);
        $toId = (int) ($input['to_org_unit_id'] ?? 0);
        if (!isset($units[$fromId], $units[$toId])) {
            throw new RuntimeException('unit_denied');
        }
        if ($fromId === $toId) {
            throw new RuntimeException('same_unit');
        }
        $fromCenter = (int) $units[$fromId]['cost_center_id'];
        $toCenter = (int) $units[$toId]['cost_center_id'];
        if ($fromCenter === $toCenter) {
            throw new RuntimeException('same_center');
        }
        $accountId = (int) ($input['account_id'] ?? 0);
        $accounts = $this->accounts($companyId);
        if (!isset($accounts[$accountId])) {
            throw new RuntimeException('account_denied');
        }
        $amount = $this->cents($input['amount'] ?? '');
        $date = is_string($input['entry_date'] ?? null) ? $input['entry_date'] : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException('invalid_date');
        }
        $period = $this->one('SELECT id, status FROM rateb_fiscal_periods WHERE company_id = :c AND :d BETWEEN start_date AND end_date ORDER BY id LIMIT 1', ['c' => $companyId, 'd' => $date]);
        if ($period === null) {
            throw new RuntimeException('invalid_date');
        }
        if (($period['status'] ?? '') !== 'open') {
            throw new RuntimeException('period_closed');
        }
        $description = trim(is_string($input['description'] ?? null) ? $input['description'] : '');
        if ($description === '' || mb_strlen($description) > 200) {
            throw new RuntimeException('description_required');
        }

        return [
            'branch_id' => $branchId,
            'from_org_unit_id' => $fromId,
            'to_org_unit_id' => $toId,
            'from_cost_center_id' => $fromCenter,
            'to_cost_center_id' => $toCenter,
            'account_id' => $accountId,
            'account_type' => (string) $accounts[$accountId]['account_type'],
            'amount_cents' => $amount,
            'entry_date' => $date,
            'description' => $description,
        ];
    }

    /** @param array<string, mixed> $prepared */
    private function store(int $companyId, int $userId, array $prepared, ?int $reversesId): int
    {
        $this->erp->prepare('INSERT INTO rateb_his_interdept_entries (company_id, branch_id, from_org_unit_id, to_org_unit_id, from_cost_center_id, to_cost_center_id, account_id, account_type, amount, entry_date, description, reverses_id, created_by_user_id)
            VALUES (:c, :b, :fu, :tu, :fc, :tc, :a, :t, :amt, :d, :desc, :r, :u)')->execute([
            'c' => $companyId,
            'b' => $prepared['branch_id'],
            'fu' => $prepared['from_org_unit_id'],
            'tu' => $prepared['to_org_unit_id'],
            'fc' => $prepared['from_cost_center_id'],
            'tc' => $prepared['to_cost_center_id'],
            'a' => $prepared['account_id'],
            't' => $prepared['account_type'],
            'amt' => $this->decimal((int) $prepared['amount_cents']),
            'd' => $prepared['entry_date'],
            'desc' => $prepared['description'],
            'r' => $reversesId,
            'u' => $userId,
        ]);
        $entryId = (int) $this->erp->lastInsertId();
        $marker = self::MARKER . $entryId . ']';
        $amount = ((int) $prepared['amount_cents']) / 100;
        $expense = $prepared['account_type'] === 'expense';
        $lines = [
            [
                'account_id' => $prepared['account_id'],
                'cost_center_id' => $prepared['from_cost_center_id'],
                'debit' => $expense ? 0 : $amount,
                'credit' => $expense ? $amount : 0,
                'memo' => mb_substr($marker . ' ' . $prepared['description'], 0, 255),
            ],
            [
                'account_id' => $prepared['account_id'],
                'cost_center_id' => $prepared['to_cost_center_id'],
                'debit' => $expense ? $amount : 0,
                'credit' => $expense ? 0 : $amount,
                'memo' => mb_substr($marker . ' ' . $prepared['description'], 0, 255),
            ],
        ];
        try {
            $journalId = $this->withTenant($companyId, static fn (): int => (new AccountingService())->createManualDraft(
                $companyId,
                (string) $prepared['entry_date'],
                mb_substr($marker . ' Interdepartmental entry: ' . $prepared['description'], 0, 500),
                mb_substr($marker . ' قيد بين الأقسام: ' . $prepared['description'], 0, 500),
                $lines,
                $userId,
                (int) $prepared['branch_id']
            ));
            $created = $this->one('SELECT company_id, status FROM rateb_journal_entries WHERE id = :id', ['id' => $journalId]);
            if ($created === null || (int) $created['company_id'] !== $companyId || $created['status'] !== 'draft') {
                throw new RuntimeException('journal_failed');
            }
            $this->erp->prepare('UPDATE rateb_his_interdept_entries SET journal_entry_id = :j WHERE id = :id AND company_id = :c')
                ->execute(['j' => $journalId, 'id' => $entryId, 'c' => $companyId]);
        } catch (Throwable $e) {
            if ($this->recoverJournal($companyId, $entryId) === null) {
                $this->erp->prepare('DELETE FROM rateb_his_interdept_entries WHERE id = :id AND company_id = :c')->execute(['id' => $entryId, 'c' => $companyId]);
            }
            error_log('HIS interdepartmental journal failed: ' . $e->getMessage());
            throw new RuntimeException('journal_failed');
        }

        return $entryId;
    }

    /** @param array<string, mixed> $entry */
    private function matches(array $entry): bool
    {
        if (count($entry['journal_lines']) !== 2) {
            return false;
        }
        $amount = HisCostCenterReportService::cents($entry['amount']);
        $expense = ($entry['account_type'] ?? '') === 'expense';
        $from = null;
        $to = null;
        foreach ($entry['journal_lines'] as $line) {
            if ((int) $line['account_id'] !== (int) $entry['account_id']) {
                return false;
            }
            $debit = HisCostCenterReportService::cents($line['debit']);
            $credit = HisCostCenterReportService::cents($line['credit']);
            if ((int) $line['cost_center_id'] === (int) $entry['from_cost_center_id']) {
                $from = [$debit, $credit];
            } elseif ((int) $line['cost_center_id'] === (int) $entry['to_cost_center_id']) {
                $to = [$debit, $credit];
            } else {
                return false;
            }
        }
        if ($from === null || $to === null) {
            return false;
        }
        $fromOk = $expense ? $from === [0, $amount] : $from === [$amount, 0];
        $toOk = $expense ? $to === [$amount, 0] : $to === [0, $amount];

        return $fromOk && $toOk && (string) $entry['journal']['entry_date'] === (string) $entry['entry_date'];
    }

    private function recoverJournal(int $companyId, int $entryId): ?int
    {
        $row = $this->one('SELECT id FROM rateb_journal_entries WHERE company_id = :c AND description LIKE :m ORDER BY id LIMIT 1', ['c' => $companyId, 'm' => self::MARKER . $entryId . ']%']);
        if ($row === null) {
            return null;
        }
        $this->erp->prepare('UPDATE rateb_his_interdept_entries SET journal_entry_id = :j WHERE id = :id AND company_id = :c AND journal_entry_id IS NULL')
            ->execute(['j' => (int) $row['id'], 'id' => $entryId, 'c' => $companyId]);

        return (int) $row['id'];
    }

    private function cents(mixed $value): int
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', $value, $m)) {
            throw new RuntimeException('invalid_amount');
        }
        $cents = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
        if ($cents <= 0) {
            throw new RuntimeException('invalid_amount');
        }

        return $cents;
    }

    private function decimal(int $cents): string
    {
        return intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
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
        $name = 'his_interdept_' . substr(md5((string) $this->erp->query('SELECT DATABASE()')->fetchColumn()), 0, 12) . '_' . $companyId;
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
