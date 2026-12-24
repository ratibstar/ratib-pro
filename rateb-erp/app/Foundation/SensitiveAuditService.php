<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;

/**
 * Append-only sensitive/clinical audit with hash chaining.
 * Application code has no update or delete method.
 */
final class SensitiveAuditService
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{id:int,entry_hash:string}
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
            throw new \InvalidArgumentException('company_required');
        }
        if (!in_array($sensitivity, ['internal', 'sensitive', 'clinical'], true)) {
            throw new \InvalidArgumentException('invalid_sensitivity');
        }

        $prev = $this->latestHash($companyId);
        $createdAt = date('Y-m-d H:i:s');
        $payloadJson = $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null;
        $entryHash = $this->hashEntry($prev, $companyId, $userId, $action, $resourceType, $resourceId, $payloadJson, $createdAt);

        $stmt = $this->pdo->prepare(
            'INSERT INTO rateb_sensitive_audit_log
             (company_id, branch_id, user_id, action, resource_type, resource_id, sensitivity, payload_json, ip_address, user_agent, prev_hash, entry_hash, created_at)
             VALUES (:cid, :bid, :uid, :act, :rtype, :rid, :sens, :payload, :ip, :ua, :prev, :hash, :created)'
        );
        $stmt->execute([
            'cid' => $companyId,
            'bid' => $branchId,
            'uid' => $userId,
            'act' => $action,
            'rtype' => $resourceType,
            'rid' => $resourceId,
            'sens' => $sensitivity,
            'payload' => $payloadJson,
            'ip' => $ip,
            'ua' => $userAgent !== null ? substr($userAgent, 0, 255) : null,
            'prev' => $prev,
            'hash' => $entryHash,
            'created' => $createdAt,
        ]);

        return ['id' => (int) $this->pdo->lastInsertId(), 'entry_hash' => $entryHash];
    }

    public function recordSensitiveAccess(
        int $companyId,
        int $userId,
        string $resourceType,
        string $resourceId,
        ?int $branchId = null
    ): array {
        return $this->append(
            $companyId,
            $userId,
            'sensitive_record_access',
            $resourceType,
            $resourceId,
            $branchId,
            'clinical',
            ['phase' => 4, 'clinical_chart_opened' => false]
        );
    }

    public function verifyChain(int $companyId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM rateb_sensitive_audit_log WHERE company_id = :cid ORDER BY id ASC'
        );
        $stmt->execute(['cid' => $companyId]);
        $prev = str_repeat('0', 64);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (!hash_equals($prev, (string) $row['prev_hash'])) {
                return false;
            }
            $expected = $this->hashEntry(
                $prev,
                (int) $row['company_id'],
                $row['user_id'] !== null ? (int) $row['user_id'] : null,
                (string) $row['action'],
                (string) $row['resource_type'],
                $row['resource_id'] !== null ? (string) $row['resource_id'] : null,
                $row['payload_json'] !== null ? (string) $row['payload_json'] : null,
                (string) $row['created_at']
            );
            if (!hash_equals($expected, (string) $row['entry_hash'])) {
                return false;
            }
            $prev = (string) $row['entry_hash'];
        }

        return true;
    }

    private function latestHash(int $companyId): string
    {
        $stmt = $this->pdo->prepare(
            'SELECT entry_hash FROM rateb_sensitive_audit_log WHERE company_id = :cid ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute(['cid' => $companyId]);
        $hash = $stmt->fetchColumn();

        return is_string($hash) && $hash !== '' ? $hash : str_repeat('0', 64);
    }

    private function hashEntry(
        string $prev,
        int $companyId,
        ?int $userId,
        string $action,
        string $resourceType,
        ?string $resourceId,
        ?string $payloadJson,
        string $createdAt
    ): string {
        return hash('sha256', implode('|', [
            $prev,
            (string) $companyId,
            (string) ($userId ?? 0),
            $action,
            $resourceType,
            (string) $resourceId,
            (string) $payloadJson,
            $createdAt,
        ]));
    }
}
