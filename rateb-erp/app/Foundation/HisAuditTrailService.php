<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Throwable;

/**
 * Read-only HIS audit trail over the existing append-only hash chain.
 * This class does not change the stored format, the signature, or verification.
 */
final class HisAuditTrailService
{
    public const PAGE_SIZE = 25;
    public const MAX_PAGE_SIZE = 50;

    /** @var list<string> */
    private const BLOCKED_KEYS = [
        'password', 'password_hash', 'token', 'secret', 'credential', 'authorization',
        'patient', 'patient_id', 'diagnosis', 'mrn', 'chart', 'clinical', 'allergy',
    ];

    public function __construct(
        private PDO $his,
        private SensitiveAuditService $audit
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<int>|null $allowedBranchIds null means every facility in the company
     * @return array{rows:list<array<string, mixed>>, total:int, page:int, pages:int, page_size:int}
     */
    public function list(int $companyId, array $filters, ?array $allowedBranchIds, int $page = 1, int $pageSize = self::PAGE_SIZE): array
    {
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $pageSize));
        $page = max(1, $page);
        [$where, $params] = $this->where($companyId, $filters, $allowedBranchIds);
        $count = $this->his->prepare('SELECT COUNT(*) FROM his_sensitive_audit_log WHERE ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $pageSize));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * $pageSize;
        $stmt = $this->his->prepare(
            'SELECT id, company_id, chain_seq, branch_id, user_id, action, resource_type, resource_id,
                    sensitivity, payload_json, ip_address, user_agent, prev_hash, entry_hash, created_at
             FROM his_sensitive_audit_log
             WHERE ' . $where . '
             ORDER BY chain_seq DESC
             LIMIT ' . $pageSize . ' OFFSET ' . $offset
        );
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = $this->present($row, false);
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>|null
     */
    public function detail(int $companyId, int $id, ?array $allowedBranchIds): ?array
    {
        if ($companyId < 1 || $id < 1) {
            return null;
        }
        $stmt = $this->his->prepare(
            'SELECT id, company_id, chain_seq, branch_id, user_id, action, resource_type, resource_id,
                    sensitivity, payload_json, ip_address, user_agent, prev_hash, entry_hash, created_at
             FROM his_sensitive_audit_log
             WHERE id = :id AND company_id = :cid
             LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !$this->branchVisible($row['branch_id'] ?? null, $allowedBranchIds, null)) {
            return null;
        }

        return $this->present($row, true);
    }

    /** @return array{ok:bool, entries:int, reason:?string} */
    public function verify(int $companyId): array
    {
        return $this->audit->verifyChain($companyId);
    }

    /** @return list<string> */
    public function actions(int $companyId, ?array $allowedBranchIds): array
    {
        [$where, $params] = $this->where($companyId, [], $allowedBranchIds);
        $stmt = $this->his->prepare(
            'SELECT DISTINCT action FROM his_sensitive_audit_log WHERE ' . $where . ' ORDER BY action ASC LIMIT 100'
        );
        $stmt->execute($params);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    public static function resultOf(string $action, string $sensitivity): string
    {
        if (str_contains($action, 'denied') || str_contains($action, 'rejected')) {
            return 'denied';
        }
        if (in_array($sensitivity, ['sensitive', 'clinical'], true)) {
            return 'sensitive';
        }

        return 'recorded';
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<int>|null $allowedBranchIds
     * @return array{0:string,1:array<string, mixed>}
     */
    private function where(int $companyId, array $filters, ?array $allowedBranchIds): array
    {
        $where = ['company_id = :cid'];
        $params = ['cid' => $companyId];

        $from = self::dateOrNull($filters['date_from'] ?? null);
        if ($from !== null) {
            $where[] = 'created_at >= :date_from';
            $params['date_from'] = $from . ' 00:00:00';
        }
        $to = self::dateOrNull($filters['date_to'] ?? null);
        if ($to !== null) {
            $where[] = 'created_at <= :date_to';
            $params['date_to'] = $to . ' 23:59:59';
        }
        $userId = (int) ($filters['user_id'] ?? 0);
        if ($userId > 0) {
            $where[] = 'user_id = :uid';
            $params['uid'] = $userId;
        }
        $action = trim((string) ($filters['action'] ?? ''));
        if ($action !== '' && preg_match('/^[a-z0-9_]{1,80}$/', $action)) {
            $where[] = 'action = :action';
            $params['action'] = $action;
        }

        $branchId = (int) ($filters['branch_id'] ?? 0);
        if ($branchId > 0) {
            if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
                $where[] = '1 = 0';
            } else {
                $where[] = 'branch_id = :bid';
                $params['bid'] = $branchId;
            }
        } elseif ($allowedBranchIds !== null) {
            if ($allowedBranchIds === []) {
                $where[] = '1 = 0';
            } else {
                $parts = [];
                foreach (array_values($allowedBranchIds) as $i => $allowed) {
                    $key = 'ab' . $i;
                    $parts[] = ':' . $key;
                    $params[$key] = $allowed;
                }
                $where[] = '(branch_id IS NULL OR branch_id IN (' . implode(',', $parts) . '))';
            }
        }

        $unitId = (int) ($filters['org_unit_id'] ?? 0);
        if ($unitId > 0) {
            $where[] = '((resource_type = \'his_org_unit\' AND resource_id = :unit_rid)
                OR CAST(JSON_UNQUOTE(JSON_EXTRACT(payload_json, \'$.org_unit_id\')) AS UNSIGNED) = :unit_id)';
            $params['unit_rid'] = (string) $unitId;
            $params['unit_id'] = $unitId;
        }

        $result = trim((string) ($filters['result'] ?? ''));
        if ($result === 'denied') {
            $where[] = '(action LIKE :denied OR action LIKE :rejected)';
            $params['denied'] = '%denied%';
            $params['rejected'] = '%rejected%';
        } elseif ($result === 'sensitive') {
            $where[] = 'sensitivity IN (\'sensitive\', \'clinical\') AND action NOT LIKE :denied_sens AND action NOT LIKE :rejected_sens';
            $params['denied_sens'] = '%denied%';
            $params['rejected_sens'] = '%rejected%';
        } elseif ($result === 'recorded') {
            $where[] = 'sensitivity = \'internal\' AND action NOT LIKE :denied_rec AND action NOT LIKE :rejected_rec';
            $params['denied_rec'] = '%denied%';
            $params['rejected_rec'] = '%rejected%';
        }

        return [implode(' AND ', $where), $params];
    }

    /** @param list<int>|null $allowedBranchIds */
    private function branchVisible(mixed $branchId, ?array $allowedBranchIds, ?int $requiredBranch): bool
    {
        $branch = $branchId !== null && $branchId !== '' ? (int) $branchId : null;
        if ($requiredBranch !== null && $branch !== $requiredBranch) {
            return false;
        }
        if ($branch === null || $allowedBranchIds === null) {
            return true;
        }

        return in_array($branch, $allowedBranchIds, true);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row, bool $detail): array
    {
        $action = (string) ($row['action'] ?? '');
        $sensitivity = (string) ($row['sensitivity'] ?? '');
        $payload = $this->safePayload(
            isset($row['payload_json']) ? (string) $row['payload_json'] : null,
            $sensitivity
        );

        $item = [
            'id' => (int) ($row['id'] ?? 0),
            'company_id' => (int) ($row['company_id'] ?? 0),
            'chain_seq' => (int) ($row['chain_seq'] ?? 0),
            'branch_id' => isset($row['branch_id']) && $row['branch_id'] !== null ? (int) $row['branch_id'] : null,
            'user_id' => isset($row['user_id']) && $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'action' => $action,
            'resource_type' => (string) ($row['resource_type'] ?? ''),
            'resource_id' => $row['resource_id'] !== null ? (string) $row['resource_id'] : null,
            'sensitivity' => $sensitivity,
            'result' => self::resultOf($action, $sensitivity),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'payload' => $detail ? $payload['fields'] : [],
            'payload_withheld' => $payload['withheld'],
        ];
        if ($detail) {
            $item['ip_address'] = $row['ip_address'] !== null ? (string) $row['ip_address'] : null;
            $item['user_agent'] = $row['user_agent'] !== null ? (string) $row['user_agent'] : null;
            $item['prev_hash'] = (string) ($row['prev_hash'] ?? '');
            $item['entry_hash'] = (string) ($row['entry_hash'] ?? '');
        }

        return $item;
    }

    /** @return array{fields:array<string, string>, withheld:bool} */
    private function safePayload(?string $json, string $sensitivity): array
    {
        if ($sensitivity === 'clinical') {
            return ['fields' => [], 'withheld' => $json !== null && $json !== ''];
        }
        if ($json === null || $json === '') {
            return ['fields' => [], 'withheld' => false];
        }
        try {
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return ['fields' => [], 'withheld' => true];
        }
        if (!is_array($decoded)) {
            return ['fields' => [], 'withheld' => true];
        }
        $fields = [];
        $withheld = false;
        foreach ($decoded as $key => $value) {
            $name = strtolower((string) $key);
            if ($this->blocked($name) || is_array($value)) {
                $withheld = true;
                continue;
            }
            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            if ($this->blocked(strtolower($text)) || preg_match('/patient|diagnos|mrn|password|token|secret/i', $text)) {
                $withheld = true;
                continue;
            }
            $fields[(string) $key] = mb_substr($text, 0, 180);
        }

        return ['fields' => $fields, 'withheld' => $withheld];
    }

    private function blocked(string $value): bool
    {
        foreach (self::BLOCKED_KEYS as $needle) {
            if ($value === $needle || str_contains($value, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function dateOrNull(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $text)) {
            return null;
        }

        return $text;
    }
}
