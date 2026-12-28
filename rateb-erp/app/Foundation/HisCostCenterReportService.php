<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * Read-only cost center results by company, facility, department, and HIS unit.
 * Amounts come only from posted ERP journal lines. HIS mappings add labels and grouping.
 * Each journal line is counted once.
 */
final class HisCostCenterReportService
{
    public const DETAIL_LIMIT = 500;

    /** @var array<string, bool> */
    private array $columns = [];

    public function __construct(private PDO $erp, private PDO $his)
    {
    }

    /**
     * @param list<int> $companyIds
     * @param array<string, mixed> $filters
     * @param list<int>|null $allowedBranchIds null means every facility
     * @return array<string, mixed>
     */
    public function build(array $companyIds, array $filters, ?array $allowedBranchIds): array
    {
        $companyIds = array_values(array_unique(array_filter(array_map('intval', $companyIds), static fn (int $id): bool => $id > 0)));
        $options = ['facilities' => [], 'departments' => [], 'cost_centers' => [], 'periods' => []];
        $contexts = [];
        foreach ($companyIds as $companyId) {
            $ctx = $this->context($companyId, $allowedBranchIds);
            $contexts[$companyId] = $ctx;
            foreach ($ctx['facilities'] as $id => $facility) {
                $options['facilities'][$id] = $facility + ['company_name' => $ctx['company']];
            }
            foreach ($ctx['departments'] as $id => $name) {
                $options['departments'][$id] = ['id' => $id, 'name' => $name, 'company_name' => $ctx['company']];
            }
            foreach ($ctx['centers'] as $id => $center) {
                $options['cost_centers'][$id] = $center + ['company_name' => $ctx['company']];
            }
            foreach ($ctx['periods'] as $id => $period) {
                $options['periods'][$id] = $period + ['company_name' => $ctx['company']];
            }
        }

        $range = $this->range($filters, $options['periods']);
        $facilityId = (int) ($filters['facility_id'] ?? 0);
        $departmentId = (int) ($filters['department_id'] ?? 0);
        $centerId = (int) ($filters['cost_center_id'] ?? 0);
        if ($facilityId !== 0 && !isset($options['facilities'][$facilityId])) {
            throw new RuntimeException('facility_denied');
        }
        if ($departmentId !== 0 && !isset($options['departments'][$departmentId])) {
            throw new RuntimeException('department_denied');
        }
        if ($centerId !== 0 && !isset($options['cost_centers'][$centerId])) {
            throw new RuntimeException('cost_center_denied');
        }
        $selected = ['facility_id' => $facilityId, 'department_id' => $departmentId, 'cost_center_id' => $centerId];

        $rows = $this->rows($contexts, $selected, $range['from'], $range['to'], $allowedBranchIds);
        $totals = $this->sum($rows);
        $previous = null;
        $previousRange = $this->previousRange($range, $options['periods']);
        if ($previousRange !== null) {
            $previousRows = $this->rows($contexts, $selected, $previousRange['from'], $previousRange['to'], $allowedBranchIds);
            $previous = $this->sum($previousRows) + $previousRange;
            $before = [];
            foreach ($previousRows as $row) {
                $before[$row['key']] = $row['net'];
            }
            foreach ($rows as &$row) {
                $row['previous_net'] = $before[$row['key']] ?? 0;
            }
            unset($row);
        }

        $detail = null;
        $detailKey = trim((string) ($filters['detail'] ?? ''));
        if ($detailKey !== '') {
            foreach ($rows as $row) {
                if ($row['key'] === $detailKey) {
                    $detail = $this->detail($contexts[$row['company_id']], $row, $range['from'], $range['to'], $allowedBranchIds);
                    break;
                }
            }
            if ($detail === null) {
                throw new RuntimeException('detail_denied');
            }
        }

        return [
            'options' => $options,
            'range' => $range,
            'filters' => $selected,
            'rows' => $rows,
            'totals' => $totals,
            'previous' => $previous,
            'by_company' => $this->group($rows, 'company_id', $totals),
            'by_facility' => $this->group($rows, 'facility_id', $totals),
            'by_department' => $this->group($rows, 'department_id', $totals),
            'detail' => $detail,
        ];
    }

    /** @return array<string, mixed> */
    private function context(int $companyId, ?array $allowed): array
    {
        $stmt = $this->erp->prepare('SELECT name FROM rateb_companies WHERE id = :id');
        $stmt->execute(['id' => $companyId]);
        $company = (string) $stmt->fetchColumn();

        $facilities = [];
        $stmt = $this->erp->prepare('SELECT id, name, code FROM rateb_branches WHERE company_id = :c ORDER BY id');
        $stmt->execute(['c' => $companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            if ($allowed === null || in_array($id, $allowed, true)) {
                $facilities[$id] = ['id' => $id, 'name' => (string) $row['name'], 'code' => (string) ($row['code'] ?? '')];
            }
        }

        $hr = [];
        $stmt = $this->erp->prepare('SELECT id, name FROM rateb_hr_departments WHERE company_id = :c');
        $stmt->execute(['c' => $companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $hr[(int) $row['id']] = (string) $row['name'];
        }

        $units = [];
        $stmt = $this->his->prepare(
            'SELECT id, branch_id, parent_id, unit_type, hr_department_id, code, name, name_ar FROM his_org_units WHERE company_id = :c'
        );
        $stmt->execute(['c' => $companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $units[(int) $row['id']] = $row;
        }
        $departments = [];
        foreach ($units as $id => $unit) {
            $branch = (int) $unit['branch_id'];
            if (!isset($facilities[$branch])) {
                unset($units[$id]);
                continue;
            }
            $departmentId = $this->departmentOf($units, $id);
            $units[$id]['department_id'] = isset($hr[$departmentId]) ? $departmentId : 0;
            if ($units[$id]['department_id'] > 0) {
                $departments[$departmentId] = $hr[$departmentId];
            }
            if ((string) $unit['unit_type'] === 'department') {
                $units[$id]['name'] = $hr[(int) $unit['hr_department_id']] ?? (string) $unit['code'];
                $units[$id]['name_ar'] = null;
            }
        }
        asort($departments);

        $centers = [];
        $deleted = $this->hasColumn('rateb_cost_centers', 'deleted_at') ? 'deleted_at' : 'NULL AS deleted_at';
        $branchColumn = $this->hasColumn('rateb_cost_centers', 'branch_id') ? 'branch_id' : 'NULL AS branch_id';
        $stmt = $this->erp->prepare(
            "SELECT id, {$branchColumn}, code, name, name_ar, is_active, {$deleted} FROM rateb_cost_centers WHERE company_id = :c ORDER BY code, id"
        );
        $stmt->execute(['c' => $companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $branch = (int) ($row['branch_id'] ?? 0);
            if ($allowed !== null && $branch > 0 && !in_array($branch, $allowed, true)) {
                continue;
            }
            $centers[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'branch_id' => $branch,
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'name_ar' => (string) ($row['name_ar'] ?? ''),
                'active' => (int) $row['is_active'] === 1 && $row['deleted_at'] === null,
            ];
        }

        $maps = [];
        $stmt = $this->erp->prepare(
            "SELECT branch_id, org_unit_id, cost_center_id FROM rateb_his_cost_center_maps
             WHERE company_id = :c AND status = 'active' ORDER BY id"
        );
        $stmt->execute(['c' => $companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $unitId = (int) $row['org_unit_id'];
            $branch = (int) $row['branch_id'];
            $cc = (int) $row['cost_center_id'];
            if (!isset($centers[$cc], $units[$unitId]) || (int) $units[$unitId]['branch_id'] !== $branch) {
                continue;
            }
            $maps[$cc][$branch][] = $unitId;
        }

        $periods = [];
        $stmt = $this->erp->prepare(
            'SELECT id, name, start_date, end_date FROM rateb_fiscal_periods WHERE company_id = :c ORDER BY start_date DESC, id DESC'
        );
        $stmt->execute(['c' => $companyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $periods[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'company_id' => $companyId,
                'name' => (string) $row['name'],
                'start_date' => (string) $row['start_date'],
                'end_date' => (string) $row['end_date'],
            ];
        }

        return compact('companyId', 'company', 'facilities', 'units', 'departments', 'centers', 'maps', 'periods');
    }

    /** @param array<int, array<string, mixed>> $units */
    private function departmentOf(array $units, int $id): int
    {
        $seen = [];
        $branch = (int) ($units[$id]['branch_id'] ?? 0);
        while (isset($units[$id]) && !isset($seen[$id]) && (int) $units[$id]['branch_id'] === $branch) {
            $seen[$id] = true;
            if ((string) $units[$id]['unit_type'] === 'department') {
                return (int) $units[$id]['hr_department_id'];
            }
            $id = (int) ($units[$id]['parent_id'] ?? 0);
        }

        return 0;
    }

    /** @return array{period_id:int, from:?string, to:?string} */
    private function range(array $filters, array $periods): array
    {
        $periodId = (int) ($filters['period_id'] ?? 0);
        if ($periodId !== 0) {
            if (!isset($periods[$periodId])) {
                throw new RuntimeException('period_denied');
            }

            return ['period_id' => $periodId, 'from' => $periods[$periodId]['start_date'], 'to' => $periods[$periodId]['end_date']];
        }
        $from = $this->date($filters['from'] ?? '');
        $to = $this->date($filters['to'] ?? '');
        if ($from !== null && $to !== null && $from > $to) {
            throw new RuntimeException('invalid_range');
        }

        return ['period_id' => 0, 'from' => $from, 'to' => $to];
    }

    private function date(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new RuntimeException('invalid_range');
        }

        return $value;
    }

    /** @return array{from:string, to:string}|null */
    private function previousRange(array $range, array $periods): ?array
    {
        if ($range['from'] === null || $range['to'] === null) {
            return null;
        }
        if ($range['period_id'] > 0) {
            $current = $periods[$range['period_id']];
            foreach ($periods as $period) {
                if ($period['company_id'] === $current['company_id'] && $period['end_date'] < $current['start_date']) {
                    return ['from' => $period['start_date'], 'to' => $period['end_date']];
                }
            }
        }
        $from = new \DateTimeImmutable($range['from']);
        $days = (int) $from->diff(new \DateTimeImmutable($range['to']))->days + 1;

        return ['from' => $from->modify("-{$days} days")->format('Y-m-d'), 'to' => $from->modify('-1 day')->format('Y-m-d')];
    }

    private function branchExpression(): string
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
        if ($parts === []) {
            return '0 + 0';
        }
        $parts[] = '0';

        return 'COALESCE(' . implode(', ', $parts) . ')';
    }

    /** @return array{0:string, 1:array<string, mixed>} */
    private function source(int $companyId, ?string $from, ?string $to, int $centerId, ?array $allowed): array
    {
        $sql = " FROM rateb_journal_lines l
            INNER JOIN rateb_journal_entries e ON e.id = l.journal_entry_id
            INNER JOIN rateb_cost_centers cc ON cc.id = l.cost_center_id
            INNER JOIN rateb_chart_of_accounts a ON a.id = l.account_id
            WHERE cc.company_id = :c1 AND e.company_id = :c2
              AND (a.company_id = :c3 OR a.company_id IS NULL)
              AND e.status = 'posted' AND e.source_type <> 'year_end_close'
              AND a.account_type IN ('revenue', 'expense')";
        $params = ['c1' => $companyId, 'c2' => $companyId, 'c3' => $companyId];
        if ($this->hasColumn('rateb_journal_entries', 'deleted_at')) {
            $sql .= ' AND e.deleted_at IS NULL';
        }
        if ($from !== null) {
            $sql .= ' AND e.entry_date >= :from';
            $params['from'] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND e.entry_date <= :to';
            $params['to'] = $to;
        }
        if ($centerId > 0) {
            $sql .= ' AND cc.id = :cc';
            $params['cc'] = $centerId;
        }
        if ($allowed !== null) {
            if ($allowed === []) {
                return [$sql . ' AND 1 = 0', $params];
            }
            $marks = [];
            foreach (array_values($allowed) as $i => $id) {
                $marks[] = ':b' . $i;
                $params['b' . $i] = (int) $id;
            }
            $in = implode(', ', $marks);
            $sql .= ' AND ' . $this->branchExpression() . " IN ({$in})";
            if ($this->hasColumn('rateb_journal_entries', 'branch_id')) {
                $entryMarks = [];
                foreach (array_values($allowed) as $i => $id) {
                    $entryMarks[] = ':eb' . $i;
                    $params['eb' . $i] = (int) $id;
                }
                $sql .= ' AND (NULLIF(e.branch_id, 0) IS NULL OR e.branch_id IN (' . implode(', ', $entryMarks) . '))';
            }
        }

        return [$sql, $params];
    }

    /** @return list<array<string, mixed>> */
    private function rows(array $contexts, array $filters, ?string $from, ?string $to, ?array $allowed): array
    {
        $rows = [];
        $branchExpr = $this->branchExpression();
        foreach ($contexts as $companyId => $ctx) {
            [$source, $params] = $this->source($companyId, $from, $to, $filters['cost_center_id'], $allowed);
            $stmt = $this->erp->prepare(
                "SELECT cc.id AS center_id, {$branchExpr} AS branch_id,
                    SUM(CASE WHEN a.account_type = 'revenue' THEN l.credit - l.debit ELSE 0 END) AS revenue,
                    SUM(CASE WHEN a.account_type = 'expense' THEN l.debit - l.credit ELSE 0 END) AS expense,
                    COUNT(*) AS line_count
                 {$source}
                 GROUP BY cc.id, {$branchExpr}"
            );
            $stmt->execute($params);
            $buckets = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $buckets[(int) $row['center_id'] . ':' . (int) $row['branch_id']] = $row;
            }
            foreach ($ctx['maps'] as $centerId => $byBranch) {
                if (!$ctx['centers'][$centerId]['active'] || ($filters['cost_center_id'] > 0 && $filters['cost_center_id'] !== $centerId)) {
                    continue;
                }
                foreach (array_keys($byBranch) as $branch) {
                    $covered = isset($buckets[$centerId . ':' . $branch])
                        || (isset($buckets[$centerId . ':0']) && count($byBranch) === 1);
                    if (!$covered) {
                        $buckets[$centerId . ':' . $branch] = ['center_id' => $centerId, 'branch_id' => $branch, 'revenue' => 0, 'expense' => 0, 'line_count' => 0];
                    }
                }
            }
            foreach ($buckets as $bucket) {
                $centerId = (int) $bucket['center_id'];
                if (!isset($ctx['centers'][$centerId])) {
                    continue;
                }
                $row = $this->row($ctx, $centerId, (int) $bucket['branch_id'], $bucket);
                if ($allowed !== null && !in_array($row['facility_id'], $allowed, true)) {
                    continue;
                }
                if ($filters['facility_id'] > 0 && $row['facility_id'] !== $filters['facility_id']) {
                    continue;
                }
                if ($filters['department_id'] > 0 && $row['department_id'] !== $filters['department_id']) {
                    continue;
                }
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int =>
            [$a['company_name'], $a['facility_name'], $a['department_name'], $a['cost_center_code'], $a['key']]
            <=> [$b['company_name'], $b['facility_name'], $b['department_name'], $b['cost_center_code'], $b['key']]);

        return $rows;
    }

    /** @return array<string, mixed> */
    private function row(array $ctx, int $centerId, int $sourceBranch, array $bucket): array
    {
        $center = $ctx['centers'][$centerId];
        $maps = $ctx['maps'][$centerId] ?? [];
        $facilityId = $sourceBranch;
        if ($facilityId === 0 && count($maps) === 1) {
            $facilityId = (int) array_key_first($maps);
        }
        $facility = $ctx['facilities'][$facilityId] ?? null;
        if ($facility === null) {
            $facilityId = 0;
        }
        $unitIds = $facilityId > 0 ? ($maps[$facilityId] ?? []) : ($sourceBranch === 0 ? array_merge([], ...array_values($maps)) : []);
        $unit = count($unitIds) === 1 ? $ctx['units'][$unitIds[0]] : null;
        $departmentIds = array_values(array_unique(array_map(static fn (int $id): int => (int) $ctx['units'][$id]['department_id'], $unitIds)));
        $departmentId = count($departmentIds) === 1 ? $departmentIds[0] : 0;
        $revenue = self::cents($bucket['revenue']);
        $expense = self::cents($bucket['expense']);

        return [
            'key' => $ctx['companyId'] . '-' . $centerId . '-' . $sourceBranch,
            'company_id' => $ctx['companyId'],
            'company_name' => $ctx['company'],
            'source_branch_id' => $sourceBranch,
            'facility_id' => $facilityId,
            'facility_name' => $facility['name'] ?? '',
            'branch_code' => $facility['code'] ?? '',
            'department_id' => $departmentId,
            'department_name' => $ctx['departments'][$departmentId] ?? '',
            'unit_id' => $unit !== null ? (int) $unit['id'] : 0,
            'unit_type' => $unit !== null ? (string) $unit['unit_type'] : '',
            'unit_name' => $unit !== null ? (string) ($unit['name'] ?: $unit['code']) : '',
            'unit_name_ar' => $unit !== null ? (string) ($unit['name_ar'] ?? '') : '',
            'shared_units' => count($unitIds) > 1 ? count($unitIds) : 0,
            'cost_center_id' => $centerId,
            'cost_center_code' => $center['code'],
            'cost_center_name' => $center['name'],
            'cost_center_name_ar' => $center['name_ar'],
            'revenue' => $revenue,
            'expense' => $expense,
            'net' => $revenue - $expense,
            'line_count' => (int) $bucket['line_count'],
        ];
    }

    /** @return array<string, mixed> */
    private function detail(array $ctx, array $row, ?string $from, ?string $to, ?array $allowed): array
    {
        [$source, $params] = $this->source($ctx['companyId'], $from, $to, $row['cost_center_id'], $allowed);
        $params['sb'] = $row['source_branch_id'];
        $stmt = $this->erp->prepare(
            'SELECT e.id AS entry_id, e.entry_no, e.entry_date, e.description, e.description_ar,
                    a.code AS account_code, a.name AS account_name, a.name_ar AS account_name_ar, a.account_type,
                    l.debit, l.credit, l.memo'
            . $source . ' AND ' . $this->branchExpression() . ' = :sb
             ORDER BY e.entry_date, e.id, l.id LIMIT ' . self::DETAIL_LIMIT
        );
        $stmt->execute($params);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $debit = self::cents($line['debit']);
            $credit = self::cents($line['credit']);
            $isRevenue = $line['account_type'] === 'revenue';
            $lines[] = $line + [
                'revenue' => $isRevenue ? $credit - $debit : 0,
                'expense' => $isRevenue ? 0 : $debit - $credit,
            ];
        }

        return ['row' => $row, 'lines' => $lines, 'truncated' => $row['line_count'] > self::DETAIL_LIMIT];
    }

    /** @return array{revenue:int, expense:int, net:int} */
    private function sum(array $rows): array
    {
        $revenue = array_sum(array_column($rows, 'revenue'));
        $expense = array_sum(array_column($rows, 'expense'));

        return ['revenue' => $revenue, 'expense' => $expense, 'net' => $revenue - $expense];
    }

    /** @return list<array<string, mixed>> */
    private function group(array $rows, string $field, array $totals): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $id = $row[$field];
            $key = $row['company_id'] . ':' . $id;
            if (!isset($groups[$key])) {
                $name = match ($field) {
                    'company_id' => $row['company_name'],
                    'facility_id' => $row['facility_name'],
                    default => $row['department_name'],
                };
                $groups[$key] = ['id' => $id, 'company_id' => $row['company_id'], 'company_name' => $row['company_name'], 'name' => $name, 'revenue' => 0, 'expense' => 0, 'net' => 0];
            }
            $groups[$key]['revenue'] += $row['revenue'];
            $groups[$key]['expense'] += $row['expense'];
            $groups[$key]['net'] += $row['net'];
        }
        foreach ($groups as &$group) {
            $group['revenue_share'] = $totals['revenue'] > 0 ? round($group['revenue'] * 100 / $totals['revenue'], 1) : 0.0;
            $group['expense_share'] = $totals['expense'] > 0 ? round($group['expense'] * 100 / $totals['expense'], 1) : 0.0;
            $group['margin'] = $group['revenue'] > 0 ? round($group['net'] * 100 / $group['revenue'], 1) : null;
        }
        unset($group);
        $groups = array_values($groups);
        usort($groups, static fn (array $a, array $b): int => $b['net'] <=> $a['net']);

        return $groups;
    }

    public static function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private function hasColumn(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (!isset($this->columns[$key])) {
            $stmt = $this->erp->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
            );
            $stmt->execute(['t' => $table, 'c' => $column]);
            $this->columns[$key] = (int) $stmt->fetchColumn() > 0;
        }

        return $this->columns[$key];
    }
}
