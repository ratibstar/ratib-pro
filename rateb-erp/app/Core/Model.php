<?php
declare(strict_types=1);

namespace Rateb\App\Core;

use PDO;

abstract class Model
{
    protected PDO $db;
    protected string $table;
    protected string $primaryKey = 'id';
    /** @var array<int, string> */
    protected array $fillable = [];
    /** @var array<int, string> Columns used for list text search (defaults to fillable). */
    protected array $searchable = [];
    protected bool $tenantScoped = false;
    protected string $tenantColumn = 'company_id';
    /** Apply branch_id IN (...) filter when column exists on table. */
    protected bool $branchScoped = false;
    protected string $branchColumn = 'branch_id';

    public function __construct()
    {
        $this->db = Database::connection();
    }

    public function isTenantScoped(): bool
    {
        return $this->tenantScoped;
    }

    /** Super Admin on platform oversight sees all tenants; agency/dedicated hosts stay scoped. */
    protected function appliesTenantScope(): bool
    {
        if (!$this->tenantScoped) {
            return false;
        }
        if (function_exists('rateb_force_single_tenant_ops') && rateb_force_single_tenant_ops()) {
            $cid = TenantContext::companyId();
            if ($cid === null || $cid < 1) {
                if (function_exists('rateb_resolve_ops_company_id')) {
                    $resolved = rateb_resolve_ops_company_id();
                    if ($resolved > 0) {
                        TenantContext::setCompanyId($resolved);
                    }
                }
            }
            $cid = TenantContext::companyId();
            if ($cid === null || $cid < 1) {
                $primary = \Rateb\App\Services\DedicatedTenantPolicy::primaryCompanyId();
                if ($primary > 0) {
                    TenantContext::setCompanyId($primary);
                }
            }

            return true;
        }
        if (TenantContext::isSuperAdmin()) {
            return false;
        }

        return TenantContext::companyId() !== null;
    }

    /** Treat 0 / empty string as missing tenant id (common from unresolved ops company). */
    protected function normalizeTenantInput(array $data): array
    {
        if (!$this->tenantScoped || !array_key_exists($this->tenantColumn, $data)) {
            return $data;
        }
        $value = $data[$this->tenantColumn];
        if ($value === '' || $value === 0 || $value === '0') {
            unset($data[$this->tenantColumn]);
        }
        return $data;
    }

    /** @return array{0:string,1:array<string,mixed>} */
    protected function tenantFilterClause(string $alias = ''): array
    {
        if (!$this->appliesTenantScope()) {
            $adminFilter = $this->adminCompanyFilterClause($alias);
            if ($adminFilter[0] !== '') {
                return $adminFilter;
            }
            return ['', []];
        }

        $col = ($alias !== '' ? $alias . '.' : '') . $this->tenantColumn;
        $companyId = TenantContext::companyId();
        if ($companyId === null || $companyId < 1) {
            $companyId = \Rateb\App\Services\DedicatedTenantPolicy::primaryCompanyId();
        }
        if ($companyId < 1) {
            return [' AND 1=0', []];
        }

        return [" AND {$col} = :company_id", ['company_id' => $companyId]];
    }

    /** Optional ?company_id= filter for Super Admin list views. */
    /** @return array{0:string,1:array<string,mixed>} */
    protected function adminCompanyFilterClause(string $alias = ''): array
    {
        if (!TenantContext::isSuperAdmin() || !$this->tenantScoped) {
            return ['', []];
        }
        $filterId = (int) ($_GET['company_id'] ?? $_POST['company_id'] ?? 0);
        if ($filterId < 1 && function_exists('rateb_resolve_ops_company_id')) {
            $filterId = rateb_resolve_ops_company_id();
        }
        if ($filterId < 1) {
            $ctx = TenantContext::companyId();
            // Platform SA «بدون شركة»: ignore leftover TenantContext (ops picker is source of truth).
            $platformNoCompany = function_exists('rateb_is_super_admin') && rateb_is_super_admin()
                && function_exists('rateb_is_platform_oversight_host') && rateb_is_platform_oversight_host()
                && function_exists('rateb_resolve_ops_company_id') && rateb_resolve_ops_company_id() < 1;
            if (!$platformNoCompany && $ctx !== null && $ctx > 0) {
                $filterId = (int) $ctx;
            }
        }
        if ($filterId < 1 && function_exists('rateb_force_single_tenant_ops') && rateb_force_single_tenant_ops()) {
            $primary = \Rateb\App\Services\DedicatedTenantPolicy::primaryCompanyId();
            if ($primary > 0) {
                $filterId = $primary;
            }
        }
        if ($filterId < 1) {
            // Platform SA «بدون شركة»: never leak every tenant's rows into ops lists/lookups
            // (suppliers table vs supplier-comms form were showing different sets).
            if (function_exists('rateb_is_platform_oversight_host') && rateb_is_platform_oversight_host()) {
                return [' AND 1=0', []];
            }

            return ['', []];
        }
        $col = ($alias !== '' ? $alias . '.' : '') . $this->tenantColumn;
        return [" AND {$col} = :admin_company_filter", ['admin_company_filter' => $filterId]];
    }

    protected function tableHasBranchColumn(): bool
    {
        if (!$this->branchScoped) {
            return false;
        }

        return \Rateb\App\Core\Database::liveTableHasColumn($this->table, $this->branchColumn);
    }

    protected function branchColumnIsSelectable(): bool
    {
        if (!$this->tableHasBranchColumn()) {
            return false;
        }
        static $reqSelectable = [];
        $table = str_replace('`', '', $this->table);
        $column = preg_replace('/[^a-z_0-9]/', '', $this->branchColumn) ?? 'branch_id';
        $key = $table . '.' . $column;
        if (array_key_exists($key, $reqSelectable)) {
            return $reqSelectable[$key];
        }
        try {
            $this->db->query('SELECT `' . $column . '` FROM `' . $table . '` LIMIT 0');

            return $reqSelectable[$key] = true;
        } catch (\Throwable) {
            \Rateb\App\Core\Database::clearColumnCache();

            return $reqSelectable[$key] = false;
        }
    }

    /** @return array{0:string,1:array<string,mixed>} */
    protected function branchFilterClause(string $alias = ''): array
    {
        if (!$this->branchScoped || !function_exists('rateb_branch_filter_sql') || !$this->branchColumnIsSelectable()) {
            return ['', []];
        }
        return rateb_branch_filter_sql($alias, $this->branchColumn);
    }

    /** Load row by primary key only (no tenant/branch filters). Use before write context bootstrap. */
    public function findByIdUnscoped(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT * FROM {$this->table} WHERE {$this->primaryKey} = :id LIMIT 1"
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function find(int $id): ?array
    {
        $sql = "SELECT * FROM {$this->table} WHERE {$this->primaryKey} = :id";
        $params = ['id' => $id];

        [$extra, $extraParams] = $this->tenantFilterClause();
        $sql .= $extra;
        $params = array_merge($params, $extraParams);

        [$branchExtra, $branchParams] = $this->branchFilterClause();
        $sql .= $branchExtra;
        $params = array_merge($params, $branchParams);

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function all(int $limit = 100, int $offset = 0, array $filters = [], string $search = ''): array
    {
        $sql = "SELECT * FROM {$this->table} WHERE 1=1";
        $params = [];

        [$extra, $extraParams] = $this->tenantFilterClause();
        $sql .= $extra;
        $params = array_merge($params, $extraParams);

        [$branchExtra, $branchParams] = $this->branchFilterClause();
        $sql .= $branchExtra;
        $params = array_merge($params, $branchParams);

        foreach ($filters as $column => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (!preg_match('/^[a-z_]+$/', (string) $column)) {
                continue;
            }
            $sql .= " AND {$column} = :f_{$column}";
            $params["f_{$column}"] = $value;
        }

        $sql .= $this->buildSearchClause($search, $params);

        $safeLimit = max(1, min(500, $limit));
        $safeOffset = max(0, $offset);
        $sql .= ' ORDER BY ' . $this->listOrderSql() . ' LIMIT ' . $safeLimit . ' OFFSET ' . $safeOffset;
        $stmt = $this->db->prepare($sql);
        $this->executePrepared($stmt, $params);
        return $stmt->fetchAll();
    }

    public function count(array $filters = [], string $search = ''): int
    {
        $sql = "SELECT COUNT(*) AS c FROM {$this->table} WHERE 1=1";
        $params = [];

        [$extra, $extraParams] = $this->tenantFilterClause();
        $sql .= $extra;
        $params = array_merge($params, $extraParams);

        [$branchExtra, $branchParams] = $this->branchFilterClause();
        $sql .= $branchExtra;
        $params = array_merge($params, $branchParams);

        foreach ($filters as $column => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (!preg_match('/^[a-z_]+$/', (string) $column)) {
                continue;
            }
            $sql .= " AND {$column} = :f_{$column}";
            $params["f_{$column}"] = $value;
        }

        $sql .= $this->buildSearchClause($search, $params);

        $stmt = $this->db->prepare($sql);
        $this->executePrepared($stmt, $params);
        return (int) ($stmt->fetch()['c'] ?? 0);
    }

    /** @return array<int, string> */
    protected function searchableColumns(): array
    {
        if ($this->searchable !== []) {
            return $this->searchable;
        }
        $skip = ['password', 'password_hash', 'token', 'payload', 'remember_token', 'api_token'];
        $cols = ['id'];
        foreach ($this->fillable as $col) {
            if (!in_array($col, $skip, true)) {
                $cols[] = $col;
            }
        }
        return array_values(array_unique($cols));
    }

    /** @param array<string, mixed> $params */
    protected function buildSearchClause(string $search, array &$params, string $alias = ''): string
    {
        $term = trim($search);
        if ($term === '') {
            return '';
        }
        $cols = $this->searchableColumns();
        if ($cols === []) {
            return '';
        }
        $prefix = $alias !== '' ? $alias . '.' : '';
        $parts = [];
        foreach ($cols as $col) {
            if (!preg_match('/^[a-z_]+$/', $col)) {
                continue;
            }
            if (!$this->tableHasColumn($col)) {
                continue;
            }
            $key = 'search_' . $col;
            $parts[] = "CAST({$prefix}{$col} AS CHAR) LIKE :{$key}";
            $params[$key] = '%' . $term . '%';
        }
        return $parts === [] ? '' : ' AND (' . implode(' OR ', $parts) . ')';
    }

    public function create(array $data): int
    {
        $tenantValue = null;
        $tenantExplicitNull = false;
        if ($this->tenantScoped) {
            $data = $this->normalizeTenantInput($data);
            if (array_key_exists($this->tenantColumn, $data)
                && ($data[$this->tenantColumn] === null || $data[$this->tenantColumn] === '')) {
                if (!TenantContext::isSuperAdmin()) {
                    throw new \RuntimeException('Company context required for tenant-scoped create.');
                }
                $tenantExplicitNull = true;
            } elseif (!empty($data[$this->tenantColumn])) {
                $tenantValue = (int) $data[$this->tenantColumn];
                $contextCompanyId = TenantContext::companyId();
                if (!TenantContext::isSuperAdmin()
                    && ($contextCompanyId === null || $contextCompanyId < 1 || $tenantValue !== $contextCompanyId)) {
                    throw new \RuntimeException('Tenant mismatch for tenant-scoped create.');
                }
            } else {
                $companyId = TenantContext::companyId();
                if ($companyId !== null && $companyId > 0) {
                    $tenantValue = $companyId;
                    $data[$this->tenantColumn] = $companyId;
                } elseif (!TenantContext::isSuperAdmin()) {
                    throw new \RuntimeException('Company context required for tenant-scoped create.');
                }
            }
        }

        $data = $this->filterFillable($data);

        if ($this->branchScoped && empty($data[$this->branchColumn]) && function_exists('rateb_resolve_create_branch_id')) {
            $branchId = rateb_resolve_create_branch_id();
            if ($branchId > 0) {
                $data[$this->branchColumn] = $branchId;
            }
        }

        if ($this->tenantScoped) {
            if ($tenantExplicitNull) {
                $data[$this->tenantColumn] = null;
            } elseif ($tenantValue !== null && $tenantValue > 0) {
                $data[$this->tenantColumn] = $tenantValue;
            } elseif (empty($data[$this->tenantColumn]) || (int) $data[$this->tenantColumn] < 1) {
                throw new \RuntimeException('Company context required for tenant-scoped create.');
            }
        }

        if ($data === []) {
            throw new \RuntimeException('No data to insert.');
        }

        $columns = array_keys($data);
        $placeholders = array_map(static fn ($c) => ':' . $c, $columns);

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->table,
            implode(', ', $columns),
            implode(', ', $placeholders)
        );

        $stmt = $this->db->prepare($sql);
        try {
            $stmt->execute($data);
        } catch (\PDOException $e) {
            throw \Rateb\App\Services\DatabaseErrorService::toRuntimeException($e);
        }
        return (int) $this->db->lastInsertId();
    }

    public function update(int $id, array $data): bool
    {
        if ($this->tenantScoped && array_key_exists($this->tenantColumn, $data)) {
            $requestedCompanyId = (int) ($data[$this->tenantColumn] ?? 0);
            $contextCompanyId = (int) (TenantContext::companyId() ?? 0);
            if ($requestedCompanyId < 1
                || (!TenantContext::isSuperAdmin() && $requestedCompanyId !== $contextCompanyId)) {
                throw new \RuntimeException('Tenant mismatch for tenant-scoped update.');
            }
            // Tenant ownership is immutable through generic writes.
            unset($data[$this->tenantColumn]);
        }
        $data = $this->filterFillable($data);
        if (empty($data)) {
            return false;
        }

        $sets = [];
        foreach (array_keys($data) as $column) {
            $sets[] = "{$column} = :{$column}";
        }

        $sql = "UPDATE {$this->table} SET " . implode(', ', $sets) . " WHERE {$this->primaryKey} = :id";
        $data['id'] = $id;

        [$extra, $extraParams] = $this->tenantFilterClause();
        $sql .= $extra;
        $data = array_merge($data, $extraParams);

        [$branchExtra, $branchParams] = $this->branchFilterClause();
        $sql .= $branchExtra;
        $data = array_merge($data, $branchParams);

        $stmt = $this->db->prepare($sql);
        try {
            return $stmt->execute($data);
        } catch (\PDOException $e) {
            throw \Rateb\App\Services\DatabaseErrorService::toRuntimeException($e);
        }
    }

    public function delete(int $id): bool
    {
        $sql = "DELETE FROM {$this->table} WHERE {$this->primaryKey} = :id";
        $params = ['id' => $id];

        [$extra, $extraParams] = $this->tenantFilterClause();
        $sql .= $extra;
        $params = array_merge($params, $extraParams);

        [$branchExtra, $branchParams] = $this->branchFilterClause();
        $sql .= $branchExtra;
        $params = array_merge($params, $branchParams);

        $stmt = $this->db->prepare($sql);
        try {
            return $stmt->execute($params);
        } catch (\PDOException $e) {
            throw \Rateb\App\Services\DatabaseErrorService::toRuntimeException($e);
        }
    }

    /** @param array<int, int> $ids */
    public function deleteMany(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        $deleted = 0;
        foreach ($ids as $id) {
            if ($this->delete($id)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    protected function filterFillable(array $data): array
    {
        if (empty($this->fillable)) {
            return $data;
        }
        return array_intersect_key($data, array_flip($this->fillable));
    }

    /** Newest records first — used by all list queries. */
    protected function listOrderSql(string $alias = ''): string
    {
        if (function_exists('rateb_list_order_sql')) {
            return rateb_list_order_sql($alias, $this->tableHasCreatedAt());
        }
        $prefix = $alias !== '' ? preg_replace('/[^a-z_]/', '', $alias) . '.' : '';
        $pk = $prefix . $this->primaryKey;
        if ($this->tableHasCreatedAt()) {
            return "{$prefix}created_at DESC, {$pk} DESC";
        }
        return "{$pk} DESC";
    }

    /** @var array<string, bool> */
    private static array $columnCache = [];

    protected function forgetColumnCache(string $column): void
    {
        $column = preg_replace('/[^a-z_]/', '', $column) ?? '';
        if ($column === '') {
            return;
        }
        unset(self::$columnCache[$this->table . '.' . $column]);
    }

    protected function tableHasColumn(string $column): bool
    {
        $column = preg_replace('/[^a-z_]/', '', $column) ?? '';
        if ($column === '') {
            return false;
        }
        $key = $this->table . '.' . $column;
        if (array_key_exists($key, self::$columnCache)) {
            return self::$columnCache[$key];
        }
        try {
            $stmt = $this->db->query(
                'SHOW COLUMNS FROM `' . str_replace('`', '', $this->table) . '` LIKE '
                . $this->db->quote($column)
            );
            $ok = $stmt !== false && $stmt->fetch() !== false;
            if ($stmt instanceof \PDOStatement) {
                $stmt->closeCursor();
            }
            self::$columnCache[$key] = $ok;
        } catch (\Throwable $e) {
            self::$columnCache[$key] = false;
        }
        return self::$columnCache[$key];
    }

    protected function tableHasCreatedAt(): bool
    {
        static $cache = [];
        $table = $this->table;
        if (!array_key_exists($table, $cache)) {
            $stmt = $this->db->query("SHOW COLUMNS FROM `{$table}` LIKE 'created_at'");
            $cache[$table] = (bool) $stmt->fetch();
        }
        return $cache[$table];
    }

    /**
     * Next document number for this tenant: PREFIX-00001 style.
     * Uses MAX(suffix)+1 so gaps/deletes do not reuse existing numbers.
     */
    protected function nextSequentialNo(string $prefix, string $numberColumn, int $padLength = 4): string
    {
        if (!preg_match('/^[a-z_]+$/', $numberColumn)) {
            throw new \InvalidArgumentException('Invalid number column');
        }
        $companyId = (int) (TenantContext::companyId() ?? 0);
        $startPos = strlen($prefix) + 1;
        $sql = sprintf(
            'SELECT MAX(CAST(SUBSTRING(%s, %d) AS UNSIGNED)) AS m FROM %s WHERE %s = :cid AND %s LIKE :like',
            $numberColumn,
            $startPos,
            $this->table,
            $this->tenantColumn,
            $numberColumn
        );
        $row = $this->queryOne($sql, ['cid' => $companyId, 'like' => $prefix . '%']);
        $next = (int) ($row['m'] ?? 0) + 1;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = $prefix . str_pad((string) ($next + $attempt), $padLength, '0', STR_PAD_LEFT);
            $exists = $this->queryOne(
                sprintf(
                    'SELECT id FROM %s WHERE %s = :cid AND %s = :no LIMIT 1',
                    $this->table,
                    $this->tenantColumn,
                    $numberColumn
                ),
                ['cid' => $companyId, 'no' => $candidate]
            );
            if ($exists === null) {
                return $candidate;
            }
        }

        return $prefix . str_pad((string) ($next + 10), $padLength, '0', STR_PAD_LEFT);
    }

    public function generateDocumentCode(string $prefix, string $numberColumn, int $padLength = 4): string
    {
        return $this->nextSequentialNo($prefix, $numberColumn, $padLength);
    }

    public function query(string $sql, array $params = []): array
    {
        [$sql, $params] = $this->applyBranchScopeToRawSql($sql, $params);
        [$sql, $params] = $this->expandDuplicateNamedParams($sql, $params);
        $stmt = $this->db->prepare($sql);
        $this->executePrepared($stmt, $params);
        return $stmt->fetchAll();
    }

    public function queryOne(string $sql, array $params = []): ?array
    {
        [$sql, $params] = $this->applyBranchScopeToRawSql($sql, $params);
        [$sql, $params] = $this->expandDuplicateNamedParams($sql, $params);
        $stmt = $this->db->prepare($sql);
        $this->executePrepared($stmt, $params);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0:string,1:array<string,mixed>}
     */
    protected function applyBranchScopeToRawSql(string $sql, array $params): array
    {
        if (!$this->branchScoped || stripos($sql, $this->table) === false || !$this->branchColumnIsSelectable()) {
            return [$sql, $params];
        }
        $alias = $this->detectSqlAlias($sql);
        if ($alias === '') {
            return [$sql, $params];
        }
        [$extra, $extraParams] = $this->branchFilterClause($alias);
        if ($extra === '') {
            return [$sql, $params];
        }
        return [$this->injectSqlAndClause($sql, $extra), array_merge($params, $extraParams)];
    }

    private function detectSqlAlias(string $sql): string
    {
        $table = preg_quote($this->table, '/');
        static $keywords = [
            'where', 'join', 'left', 'right', 'inner', 'outer', 'cross', 'on', 'using',
            'group', 'order', 'limit', 'having', 'union', 'set', 'values', 'into', 'natural',
        ];
        $patterns = [
            '/\bFROM\s+' . $table . '\s+(?:AS\s+)?([a-zA-Z_][a-zA-Z0-9_]*)/i',
            '/\b(?:(?:LEFT|RIGHT|INNER|CROSS|NATURAL)\s+(?:OUTER\s+)?)?JOIN\s+' . $table . '\s+(?:AS\s+)?([a-zA-Z_][a-zA-Z0-9_]*)/i',
        ];
        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $sql, $m)) {
                continue;
            }
            $alias = strtolower($m[1]);
            if (in_array($alias, $keywords, true)) {
                continue;
            }
            $clean = preg_replace('/[^a-z_0-9]/', '', $alias) ?? '';
            if ($clean !== '') {
                return $clean;
            }
        }
        return '';
    }

    private function injectSqlAndClause(string $sql, string $clause): string
    {
        $upper = strtoupper($sql);
        foreach ([' GROUP BY ', ' ORDER BY ', ' LIMIT ', ' FOR UPDATE'] as $token) {
            $pos = strpos($upper, $token);
            if ($pos !== false) {
                return substr($sql, 0, $pos) . $clause . substr($sql, $pos);
            }
        }
        if (preg_match('/\bWHERE\b/i', $sql)) {
            return $sql . $clause;
        }
        return preg_replace('/\b(FROM\s+' . preg_quote($this->table, '/') . '(?:\s+\w+)?)/i', '$1 WHERE 1=1', $sql, 1) . $clause;
    }

    /**
     * Native MySQL PDO treats duplicate :name tokens as one parameter; expand to :name_2, etc.
     *
     * @param array<string, mixed> $params
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function expandDuplicateNamedParams(string $sql, array $params): array
    {
        if (!preg_match_all('/:(\w+)/', $sql, $matches) || $matches[1] === []) {
            return [$sql, $params];
        }
        $seen = [];
        foreach ($matches[1] as $name) {
            $seen[$name] = ($seen[$name] ?? 0) + 1;
        }
        $hasDupes = false;
        foreach ($seen as $count) {
            if ($count > 1) {
                $hasDupes = true;
                break;
            }
        }
        if (!$hasDupes) {
            return [$sql, $params];
        }

        $occurrence = [];
        $newParams = [];
        $newSql = preg_replace_callback(
            '/:(\w+)/',
            function (array $m) use (&$occurrence, $params, &$newParams): string {
                $name = $m[1];
                if (!array_key_exists($name, $params)) {
                    throw new \InvalidArgumentException("Missing SQL parameter :{$name}");
                }
                $occurrence[$name] = ($occurrence[$name] ?? 0) + 1;
                $n = $occurrence[$name];
                $newName = $n === 1 ? $name : $name . '_' . $n;
                $newParams[$newName] = $params[$name];
                return ':' . $newName;
            },
            $sql
        );
        return [$newSql, $newParams];
    }

    /** @param array<string, mixed> $params */
    private function executePrepared(\PDOStatement $stmt, array $params): void
    {
        try {
            if ($params === []) {
                $stmt->execute();
            } else {
                $stmt->execute($params);
            }
        } catch (\PDOException $e) {
            throw \Rateb\App\Services\DatabaseErrorService::toRuntimeException($e);
        }
    }
}
