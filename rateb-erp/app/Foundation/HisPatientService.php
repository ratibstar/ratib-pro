<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;

/**
 * Tenant master patient index.
 * Identity stays in the HIS database. This service does not open a clinical chart,
 * capture charges, or write ERP rows.
 */
final class HisPatientService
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
    public function search(int $companyId, array $filters = []): array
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
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $where[] = '(mrn LIKE :q OR name_en LIKE :q2 OR name_ar LIKE :q3 OR mobile LIKE :q4 OR national_id LIKE :q5 OR iqama LIKE :q6 OR passport LIKE :q7)';
            $like = '%' . $query . '%';
            $params['q'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
            $params['q5'] = $like;
            $params['q6'] = $like;
            $params['q7'] = $like;
        }
        $stmt = $this->his->prepare(
            'SELECT id, company_id, mrn, name_en, name_ar, sex, date_of_birth, nationality,
                    national_id, iqama, passport, mobile, address, preferred_language, status,
                    created_at, updated_at
             FROM his_patients
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY name_en ASC, id ASC
             LIMIT 200'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function find(int $companyId, int $id): ?array
    {
        $stmt = $this->his->prepare(
            'SELECT id, company_id, mrn, name_en, name_ar, sex, date_of_birth, nationality,
                    national_id, iqama, passport, mobile, address, preferred_language, status,
                    created_at, updated_at
             FROM his_patients
             WHERE id = :id AND company_id = :cid
             LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $input
     * @return list<array<string, mixed>>
     */
    public function duplicates(int $companyId, array $input, ?int $excludeId = null): array
    {
        $row = $this->normalized($input, false);
        $stmt = $this->his->prepare(
            'SELECT id, company_id, mrn, name_en, name_ar, sex, date_of_birth, nationality,
                    national_id, iqama, passport, mobile, address, preferred_language, status,
                    created_at, updated_at
             FROM his_patients
             WHERE company_id = :cid
             ORDER BY id ASC'
        );
        $stmt->execute(['cid' => $companyId]);
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $patient) {
            if ($excludeId !== null && (int) $patient['id'] === $excludeId) {
                continue;
            }
            if ($this->isHardMatch($row, $patient)) {
                $matches[] = $patient;
            }
        }

        return $matches;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $companyId, int $userId, array $input): array
    {
        $this->assertCompany($companyId);
        $row = $this->normalized($input, true);
        $this->assertNoHardMatch($companyId, $row, null);
        $mrn = $this->nextMrn($companyId);
        $stmt = $this->his->prepare(
            'INSERT INTO his_patients
                (company_id, mrn, name_en, name_ar, sex, date_of_birth, nationality,
                 national_id, iqama, passport, mobile, address, preferred_language, status,
                 created_by_user_id, updated_by_user_id)
             VALUES
                (:cid, :mrn, :name_en, :name_ar, :sex, :dob, :nationality,
                 :national_id, :iqama, :passport, :mobile, :address, :lang, \'active\',
                 :user, :user2)'
        );
        $stmt->execute($this->bind($companyId, $userId, $mrn, $row));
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
            throw new RuntimeException('patient_denied');
        }
        $row = $this->normalized($input, true);
        $this->assertNoHardMatch($companyId, $row, $id);
        $stmt = $this->his->prepare(
            'UPDATE his_patients
             SET name_en = :name_en, name_ar = :name_ar, sex = :sex, date_of_birth = :dob,
                 nationality = :nationality, national_id = :national_id, iqama = :iqama,
                 passport = :passport, mobile = :mobile, address = :address,
                 preferred_language = :lang, updated_by_user_id = :user
             WHERE id = :id AND company_id = :cid'
        );
        $stmt->execute([
            'name_en' => $row['name_en'],
            'name_ar' => $row['name_ar'],
            'sex' => $row['sex'],
            'dob' => $row['date_of_birth'],
            'nationality' => $row['nationality'],
            'national_id' => $row['national_id'],
            'iqama' => $row['iqama'],
            'passport' => $row['passport'],
            'mobile' => $row['mobile'],
            'address' => $row['address'],
            'lang' => $row['preferred_language'],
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
        $existing = $this->find($companyId, $id);
        if ($existing === null) {
            throw new RuntimeException('patient_denied');
        }
        $stmt = $this->his->prepare(
            'UPDATE his_patients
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

    private function nextMrn(int $companyId): string
    {
        $lock = $this->his->prepare(
            'SELECT last_issued FROM his_mrn_sequences WHERE company_id = :cid FOR UPDATE'
        );
        $lock->execute(['cid' => $companyId]);
        $current = $lock->fetchColumn();
        if ($current === false) {
            $insert = $this->his->prepare(
                'INSERT INTO his_mrn_sequences (company_id, last_issued) VALUES (:cid, 1)'
            );
            $insert->execute(['cid' => $companyId]);
            $next = 1;
        } else {
            $next = (int) $current + 1;
            $update = $this->his->prepare(
                'UPDATE his_mrn_sequences SET last_issued = :v WHERE company_id = :cid'
            );
            $update->execute(['v' => $next, 'cid' => $companyId]);
        }

        return 'MRN-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function normalized(array $input, bool $requireCore): array
    {
        $nameEn = trim((string) ($input['name_en'] ?? ''));
        $nameAr = trim((string) ($input['name_ar'] ?? ''));
        $sex = trim((string) ($input['sex'] ?? ''));
        $dob = trim((string) ($input['date_of_birth'] ?? ''));
        $mobile = preg_replace('/\s+/', '', trim((string) ($input['mobile'] ?? ''))) ?? '';
        $language = trim((string) ($input['preferred_language'] ?? 'ar'));
        if ($requireCore) {
            if ($nameEn === '' || mb_strlen($nameEn) > 150) {
                throw new RuntimeException('invalid_name');
            }
            if ($nameAr !== '' && mb_strlen($nameAr) > 150) {
                throw new RuntimeException('invalid_name');
            }
            if (!in_array($sex, ['male', 'female', 'unknown'], true)) {
                throw new RuntimeException('invalid_sex');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) || strtotime($dob) === false) {
                throw new RuntimeException('invalid_dob');
            }
            if ($mobile === '' || mb_strlen($mobile) > 30) {
                throw new RuntimeException('invalid_mobile');
            }
            if (!in_array($language, ['ar', 'en'], true)) {
                throw new RuntimeException('invalid_language');
            }
        }

        return [
            'name_en' => $nameEn,
            'name_ar' => $nameAr === '' ? null : $nameAr,
            'sex' => $sex,
            'date_of_birth' => $dob,
            'nationality' => $this->optional($input['nationality'] ?? null, 80),
            'national_id' => $this->identifier($input['national_id'] ?? null),
            'iqama' => $this->identifier($input['iqama'] ?? null),
            'passport' => $this->identifier($input['passport'] ?? null, 40),
            'mobile' => $mobile,
            'address' => $this->optional($input['address'] ?? null, 255),
            'preferred_language' => $language === '' ? 'ar' : $language,
        ];
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $existing
     */
    private function isHardMatch(array $candidate, array $existing): bool
    {
        foreach (['national_id', 'iqama', 'passport'] as $field) {
            $left = $candidate[$field] ?? null;
            $right = $existing[$field] ?? null;
            if (is_string($left) && $left !== '' && is_string($right) && strcasecmp($left, $right) === 0) {
                return true;
            }
        }
        $sameName = strcasecmp(trim((string) ($candidate['name_en'] ?? '')), trim((string) ($existing['name_en'] ?? ''))) === 0;
        $sameDob = (string) ($candidate['date_of_birth'] ?? '') === (string) ($existing['date_of_birth'] ?? '');
        $sameMobile = (string) ($candidate['mobile'] ?? '') === (string) ($existing['mobile'] ?? '');

        return $sameName && $sameDob && $sameMobile && ($candidate['name_en'] ?? '') !== '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertNoHardMatch(int $companyId, array $row, ?int $excludeId): void
    {
        if ($this->duplicates($companyId, $row, $excludeId) !== []) {
            throw new RuntimeException('duplicate_patient');
        }
    }

    private function identifier(mixed $value, int $max = 20): ?string
    {
        $text = strtoupper(trim((string) $value));
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max || !preg_match('/^[A-Z0-9]+$/', $text)) {
            throw new RuntimeException('invalid_identifier');
        }

        return $text;
    }

    private function optional(mixed $value, int $max): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw new RuntimeException('invalid_text');
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function bind(int $companyId, int $userId, string $mrn, array $row): array
    {
        return [
            'cid' => $companyId,
            'mrn' => $mrn,
            'name_en' => $row['name_en'],
            'name_ar' => $row['name_ar'],
            'sex' => $row['sex'],
            'dob' => $row['date_of_birth'],
            'nationality' => $row['nationality'],
            'national_id' => $row['national_id'],
            'iqama' => $row['iqama'],
            'passport' => $row['passport'],
            'mobile' => $row['mobile'],
            'address' => $row['address'],
            'lang' => $row['preferred_language'],
            'user' => $userId,
            'user2' => $userId,
        ];
    }

    private function assertCompany(int $companyId): void
    {
        $stmt = $this->erp->prepare('SELECT id FROM rateb_companies WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $companyId]);
        if ((int) $stmt->fetchColumn() !== $companyId) {
            throw new RuntimeException('company_denied');
        }
    }
}
