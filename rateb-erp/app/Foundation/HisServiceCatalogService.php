<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * Company service catalog owned by HIS.
 * Scheduling, ordering, and billing will share these rows later.
 * This service does not capture charges or write ERP invoices.
 */
final class HisServiceCatalogService
{
    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function list(int $companyId, array $filters = []): array
    {
        $where = ['company_id = :cid'];
        $params = ['cid' => $companyId];
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new RuntimeException('invalid_status');
            }
            $where[] = 'status = :st';
            $params['st'] = $status;
        }
        $stmt = $this->his->prepare(
            'SELECT id, company_id, code, name, name_ar, category_code, status, created_at, updated_at
             FROM his_service_catalog
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY code ASC, id ASC'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function find(int $companyId, int $id): ?array
    {
        $stmt = $this->his->prepare(
            'SELECT id, company_id, code, name, name_ar, category_code, status, created_at, updated_at
             FROM his_service_catalog
             WHERE id = :id AND company_id = :cid
             LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $companyId, int $userId, array $input): array
    {
        $row = $this->validated($companyId, $input, true);
        $dup = $this->his->prepare(
            'SELECT id FROM his_service_catalog WHERE company_id = :cid AND code = :code LIMIT 1'
        );
        $dup->execute(['cid' => $companyId, 'code' => $row['code']]);
        if ((int) $dup->fetchColumn() > 0) {
            throw new RuntimeException('duplicate_code');
        }
        $stmt = $this->his->prepare(
            'INSERT INTO his_service_catalog
                (company_id, code, name, name_ar, category_code, status, created_by_user_id, updated_by_user_id)
             VALUES
                (:cid, :code, :name, :name_ar, :cat, \'active\', :user, :user2)'
        );
        $stmt->execute([
            'cid' => $companyId,
            'code' => $row['code'],
            'name' => $row['name'],
            'name_ar' => $row['name_ar'],
            'cat' => $row['category_code'],
            'user' => $userId,
            'user2' => $userId,
        ]);
        $created = $this->find($companyId, (int) $this->his->lastInsertId());
        if ($created === null) {
            throw new RuntimeException('unavailable');
        }

        return $created;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $companyId, int $userId, int $id, array $input): array
    {
        $existing = $this->find($companyId, $id);
        if ($existing === null) {
            throw new RuntimeException('service_denied');
        }
        $row = $this->validated($companyId, $input + ['code' => $existing['code']], false);
        $stmt = $this->his->prepare(
            'UPDATE his_service_catalog
             SET name = :name, name_ar = :name_ar, category_code = :cat, updated_by_user_id = :user
             WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute([
            'name' => $row['name'],
            'name_ar' => $row['name_ar'],
            'cat' => $row['category_code'],
            'user' => $userId,
            'id' => $id,
            'cid' => $companyId,
        ]);
        $updated = $this->find($companyId, $id);
        if ($updated === null) {
            throw new RuntimeException('unavailable');
        }

        return $updated;
    }

    public function setStatus(int $companyId, int $userId, int $id, string $status): array
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new RuntimeException('invalid_status');
        }
        if ($this->find($companyId, $id) === null) {
            throw new RuntimeException('service_denied');
        }
        $stmt = $this->his->prepare(
            'UPDATE his_service_catalog
             SET status = :st, updated_by_user_id = :user
             WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute(['st' => $status, 'user' => $userId, 'id' => $id, 'cid' => $companyId]);
        $updated = $this->find($companyId, $id);
        if ($updated === null) {
            throw new RuntimeException('unavailable');
        }

        return $updated;
    }

    /** @return list<array{code:string,name:string,name_ar:?string}> */
    public function categories(int $companyId): array
    {
        $stmt = $this->his->prepare(
            "SELECT code, name, name_ar
             FROM his_master_data
             WHERE company_id = :cid AND category = 'service_category' AND status = 'active'
             ORDER BY code ASC"
        );
        $stmt->execute(['cid' => $companyId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = [
                'code' => (string) $row['code'],
                'name' => (string) $row['name'],
                'name_ar' => $row['name_ar'] !== null ? (string) $row['name_ar'] : null,
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{code:string,name:string,name_ar:?string,category_code:?string}
     */
    private function validated(int $companyId, array $input, bool $creating): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        if ($creating && preg_match('/^[A-Z0-9][A-Z0-9_-]{1,39}$/', $code) !== 1) {
            throw new RuntimeException('invalid_code');
        }
        $category = strtoupper(trim((string) ($input['category_code'] ?? '')));
        $categoryCode = $category === '' ? null : $category;
        if ($categoryCode !== null) {
            $stmt = $this->his->prepare(
                "SELECT id FROM his_master_data
                 WHERE company_id = :cid AND category = 'service_category' AND code = :code AND status = 'active'
                 LIMIT 1"
            );
            $stmt->execute(['cid' => $companyId, 'code' => $categoryCode]);
            if (!(int) $stmt->fetchColumn()) {
                throw new RuntimeException('invalid_category');
            }
        }

        return [
            'code' => $code,
            'name' => $this->safeName((string) ($input['name'] ?? '')),
            'name_ar' => $this->safeOptionalName((string) ($input['name_ar'] ?? '')),
            'category_code' => $categoryCode,
        ];
    }

    private function safeName(string $text): string
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 150) {
            throw new RuntimeException('invalid_name');
        }
        if (HisMasterDataService::containsSensitive($text)) {
            throw new RuntimeException('sensitive_text');
        }

        return $text;
    }

    private function safeOptionalName(string $text): ?string
    {
        $text = trim($text);

        return $text === '' ? null : $this->safeName($text);
    }
}
