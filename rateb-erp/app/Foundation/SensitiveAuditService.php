<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\His\HisDatabase;
use Throwable;

/**
 * Append-only sensitive/clinical audit stored in admin_his.
 *
 * - Every stored field is covered by the entry hash.
 * - Appends for one tenant are serialized by locking that tenant's chain head row,
 *   and (company_id, chain_seq) is unique, so the chain cannot fork.
 * - The table rejects UPDATE and DELETE through database triggers; this class has no
 *   update or delete method.
 * - Any failure raises HisAuditFailure. Callers must not continue the audited operation.
 * - If the HIS connection is already in a transaction, the append joins that transaction
 *   and leaves commit or rollback to the caller.
 */
final class SensitiveAuditService
{
    public const GENESIS_HASH = '0000000000000000000000000000000000000000000000000000000000000000';
    private const HASH_VERSION = 1;
    private const MAX_ATTEMPTS = 5;

    public function __construct(private PDO $his)
    {
    }

    public static function forHis(): self
    {
        try {
            return new self(HisDatabase::connection());
        } catch (Throwable $e) {
            throw new HisAuditFailure('sensitive_audit_unavailable', 0, $e);
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{id:int, chain_seq:int, entry_hash:string}
     */
    public function append(
        int $companyId,
        ?int $userId,
        string $action,
        string $resourceType,
        ?string $resourceId = null,
        ?int $branchId = null,
        string $sensitivity = 'sensitive',
        ?array $payload = null,
        ?string $ip = null,
        ?string $userAgent = null
    ): array {
        if ($companyId < 1) {
            throw new HisAuditFailure('company_required');
        }
        if (!in_array($sensitivity, ['internal', 'sensitive', 'clinical'], true)) {
            throw new HisAuditFailure('invalid_sensitivity');
        }
        $action = trim($action);
        $resourceType = trim($resourceType);
        if ($action === '' || strlen($action) > 80 || $resourceType === '' || strlen($resourceType) > 80) {
            throw new HisAuditFailure('invalid_audit_event');
        }
        if ($resourceId !== null && strlen($resourceId) > 64) {
            throw new HisAuditFailure('invalid_resource_id');
        }

        try {
            $payloadJson = $payload !== null
                ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                : null;
        } catch (Throwable $e) {
            throw new HisAuditFailure('invalid_audit_payload', 0, $e);
        }
        $ip = self::normalizeIp($ip);
        $userAgent = $userAgent !== null ? mb_substr($userAgent, 0, 255) : null;

        $attempt = 0;
        $nested = $this->his->inTransaction();
        while (true) {
            $attempt++;
            try {
                return $this->appendOnce(
                    $companyId, $userId, $action, $resourceType, $resourceId, $branchId,
                    $sensitivity, $payloadJson, $ip, $userAgent
                );
            } catch (HisAuditFailure $e) {
                // A deadlock inside a caller-owned HIS transaction already rolled that
                // transaction back, so retrying the audit alone would leave the data change undone.
                if ($nested || $attempt >= self::MAX_ATTEMPTS || !self::isRetryable($e->getPrevious())) {
                    throw $e;
                }
                usleep(random_int(2000, 20000));
            }
        }
    }

    /** @return array{id:int, chain_seq:int, entry_hash:string} */
    private function appendOnce(
        int $companyId,
        ?int $userId,
        string $action,
        string $resourceType,
        ?string $resourceId,
        ?int $branchId,
        string $sensitivity,
        ?string $payloadJson,
        ?string $ip,
        ?string $userAgent
    ): array {
        $ownsTransaction = !$this->his->inTransaction();
        try {
            if ($ownsTransaction) {
                $this->his->beginTransaction();
            }
            $headRow = $this->lockHead($companyId);
            if ($headRow === null) {
                $this->his->prepare(
                    'INSERT IGNORE INTO his_audit_chain_heads (company_id, last_seq, last_hash) VALUES (:cid, 0, :genesis)'
                )->execute(['cid' => $companyId, 'genesis' => self::GENESIS_HASH]);
                $headRow = $this->lockHead($companyId);
            }
            if ($headRow === null) {
                throw new \RuntimeException('chain_head_missing');
            }

            $entry = [
                'company_id' => $companyId,
                'chain_seq' => (int) $headRow['last_seq'] + 1,
                'branch_id' => $branchId,
                'user_id' => $userId,
                'action' => $action,
                'resource_type' => $resourceType,
                'resource_id' => $resourceId,
                'sensitivity' => $sensitivity,
                'payload_json' => $payloadJson,
                'ip_address' => $ip,
                'user_agent' => $userAgent,
                'prev_hash' => (string) $headRow['last_hash'],
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $entry['entry_hash'] = self::hashEntry($entry);

            $this->his->prepare(
                'INSERT INTO his_sensitive_audit_log
                 (company_id, chain_seq, branch_id, user_id, action, resource_type, resource_id, sensitivity,
                  payload_json, ip_address, user_agent, prev_hash, entry_hash, created_at)
                 VALUES (:company_id, :chain_seq, :branch_id, :user_id, :action, :resource_type, :resource_id, :sensitivity,
                  :payload_json, :ip_address, :user_agent, :prev_hash, :entry_hash, :created_at)'
            )->execute($entry);
            $id = (int) $this->his->lastInsertId();

            $this->his->prepare(
                'UPDATE his_audit_chain_heads SET last_seq = :seq, last_hash = :hash WHERE company_id = :cid'
            )->execute(['seq' => $entry['chain_seq'], 'hash' => $entry['entry_hash'], 'cid' => $companyId]);

            if ($ownsTransaction) {
                $this->his->commit();
            }
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->his->inTransaction()) {
                try {
                    $this->his->rollBack();
                } catch (Throwable) {
                }
            }
            throw new HisAuditFailure('sensitive_audit_write_failed', 0, $e);
        }

        return ['id' => $id, 'chain_seq' => $entry['chain_seq'], 'entry_hash' => $entry['entry_hash']];
    }

    public function recordSensitiveAccess(
        int $companyId,
        int $userId,
        string $resourceType,
        string $resourceId,
        ?int $branchId = null,
        ?string $ip = null,
        ?string $userAgent = null
    ): array {
        return $this->append(
            $companyId,
            $userId,
            'sensitive_record_access',
            $resourceType,
            $resourceId,
            $branchId,
            'clinical',
            ['phase' => 4, 'clinical_chart_opened' => false],
            $ip,
            $userAgent
        );
    }

    /**
     * Writes the audit event first; the operation runs only after the write commits.
     *
     * @template T
     * @param array{company_id:int, user_id:?int, action:string, resource_type:string, resource_id?:?string,
     *   branch_id?:?int, sensitivity?:string, payload?:?array<string, mixed>, ip?:?string, user_agent?:?string} $event
     * @param callable(): T $operation
     * @return T
     */
    public function guard(array $event, callable $operation): mixed
    {
        $this->append(
            (int) $event['company_id'],
            $event['user_id'] ?? null,
            (string) $event['action'],
            (string) $event['resource_type'],
            $event['resource_id'] ?? null,
            $event['branch_id'] ?? null,
            $event['sensitivity'] ?? 'sensitive',
            $event['payload'] ?? null,
            $event['ip'] ?? null,
            $event['user_agent'] ?? null
        );

        return $operation();
    }

    /** @return array{ok:bool, entries:int, reason:?string} */
    public function verifyChain(int $companyId): array
    {
        $stmt = $this->his->prepare(
            'SELECT * FROM his_sensitive_audit_log WHERE company_id = :cid ORDER BY chain_seq ASC'
        );
        $stmt->execute(['cid' => $companyId]);
        $prev = self::GENESIS_HASH;
        $expectedSeq = 1;
        $count = 0;
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $entry = self::entryFromRow($row);
            if ($entry['chain_seq'] !== $expectedSeq) {
                return ['ok' => false, 'entries' => $count, 'reason' => 'sequence_gap_at_' . $expectedSeq];
            }
            if (!hash_equals($prev, $entry['prev_hash'])) {
                return ['ok' => false, 'entries' => $count, 'reason' => 'broken_link_at_' . $expectedSeq];
            }
            if (!hash_equals(self::hashEntry($entry), (string) $row['entry_hash'])) {
                return ['ok' => false, 'entries' => $count, 'reason' => 'hash_mismatch_at_' . $expectedSeq];
            }
            $prev = (string) $row['entry_hash'];
            $expectedSeq++;
            $count++;
        }

        $head = $this->his->prepare('SELECT last_seq, last_hash FROM his_audit_chain_heads WHERE company_id = :cid');
        $head->execute(['cid' => $companyId]);
        $headRow = $head->fetch(PDO::FETCH_ASSOC);
        $headSeq = $headRow ? (int) $headRow['last_seq'] : 0;
        $headHash = $headRow ? (string) $headRow['last_hash'] : self::GENESIS_HASH;
        if ($headSeq !== $count || !hash_equals($prev, $headHash)) {
            return ['ok' => false, 'entries' => $count, 'reason' => 'head_mismatch'];
        }

        return ['ok' => true, 'entries' => $count, 'reason' => null];
    }

    /** @param array<string, mixed> $entry */
    public static function hashEntry(array $entry): string
    {
        $canonical = [
            'v' => self::HASH_VERSION,
            'company_id' => (int) $entry['company_id'],
            'chain_seq' => (int) $entry['chain_seq'],
            'branch_id' => $entry['branch_id'] !== null ? (int) $entry['branch_id'] : null,
            'user_id' => $entry['user_id'] !== null ? (int) $entry['user_id'] : null,
            'action' => (string) $entry['action'],
            'resource_type' => (string) $entry['resource_type'],
            'resource_id' => $entry['resource_id'] !== null ? (string) $entry['resource_id'] : null,
            'sensitivity' => (string) $entry['sensitivity'],
            'payload_json' => $entry['payload_json'] !== null ? (string) $entry['payload_json'] : null,
            'ip_address' => $entry['ip_address'] !== null ? (string) $entry['ip_address'] : null,
            'user_agent' => $entry['user_agent'] !== null ? (string) $entry['user_agent'] : null,
            'prev_hash' => (string) $entry['prev_hash'],
            'created_at' => (string) $entry['created_at'],
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function entryFromRow(array $row): array
    {
        return [
            'company_id' => (int) $row['company_id'],
            'chain_seq' => (int) $row['chain_seq'],
            'branch_id' => $row['branch_id'] !== null ? (int) $row['branch_id'] : null,
            'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'action' => (string) $row['action'],
            'resource_type' => (string) $row['resource_type'],
            'resource_id' => $row['resource_id'] !== null ? (string) $row['resource_id'] : null,
            'sensitivity' => (string) $row['sensitivity'],
            'payload_json' => $row['payload_json'] !== null ? (string) $row['payload_json'] : null,
            'ip_address' => $row['ip_address'] !== null ? (string) $row['ip_address'] : null,
            'user_agent' => $row['user_agent'] !== null ? (string) $row['user_agent'] : null,
            'prev_hash' => (string) $row['prev_hash'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /** @return array{last_seq:int|string, last_hash:string}|null */
    private function lockHead(int $companyId): ?array
    {
        $head = $this->his->prepare(
            'SELECT last_seq, last_hash FROM his_audit_chain_heads WHERE company_id = :cid FOR UPDATE'
        );
        $head->execute(['cid' => $companyId]);
        $row = $head->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** Deadlocks and lock-wait timeouts roll the whole transaction back, so a retry cannot duplicate an entry. */
    private static function isRetryable(?Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $driverCode === 1213 || $driverCode === 1205 || (string) $e->getCode() === '40001';
    }

    private static function normalizeIp(?string $ip): ?string
    {
        if ($ip === null || trim($ip) === '') {
            return null;
        }
        $ip = trim($ip);

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }
}
