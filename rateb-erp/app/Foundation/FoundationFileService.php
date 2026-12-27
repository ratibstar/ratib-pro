<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\Services\DocumentService;

/**
 * Private HIS document store.
 * Reuses ERP storage conventions and the ERP document type/size policy.
 * Files stay outside the web root. Metadata stays in admin_his (his_foundation_files).
 * Category, department, record reference, and archive status are sidecar metadata
 * so the live foundation schema and append-only file grants stay unchanged.
 * Clinical files stay blocked while healthcare mode is off.
 */
final class FoundationFileService
{
    public const CATEGORIES = ['administrative', 'policy', 'facility', 'synthetic'];

    public const STATUSES = ['active', 'archived'];

    private const SYNTHETIC_EXTENSIONS = ['txt'];

    public function __construct(
        private PDO $pdo,
        private string $storageRoot
    ) {
    }

    public static function storageRoot(): string
    {
        $base = defined('RATEB_STORAGE_PATH')
            ? rtrim(str_replace('\\', '/', (string) RATEB_STORAGE_PATH), '/')
            : rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/');

        return $base . '/his-documents';
    }

    /**
     * @return array{id:int,stored_name:string,sha256:string}
     */
    public function storeSynthetic(
        int $companyId,
        string $originalName,
        string $contents,
        string $mimeType = 'text/plain',
        string $classification = 'internal',
        ?int $branchId = null,
        ?int $ownerUserId = null
    ): array {
        return $this->persist(
            $companyId,
            $originalName,
            $contents,
            $mimeType,
            $classification,
            $branchId,
            $ownerUserId,
            'synthetic',
            null,
            '',
            false
        );
    }

    /**
     * @param array<string, mixed> $upload
     * @return array{id:int,stored_name:string,sha256:string}
     */
    public function storeUpload(
        array $upload,
        int $companyId,
        int $branchId,
        int $ownerUserId,
        string $category,
        ?int $orgUnitId,
        string $recordRef,
        string $classification = 'internal',
        bool $requireUploadedFile = true
    ): array {
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE
                ? 'file_too_large'
                : 'upload_failed');
        }
        $tmp = (string) ($upload['tmp_name'] ?? '');
        $original = (string) ($upload['name'] ?? '');
        $size = (int) ($upload['size'] ?? 0);
        if ($tmp === '' || !is_file($tmp)) {
            throw new \InvalidArgumentException('upload_failed');
        }
        if ($requireUploadedFile && !is_uploaded_file($tmp)) {
            throw new \InvalidArgumentException('upload_failed');
        }
        if ($size < 1) {
            $size = (int) filesize($tmp);
        }
        $this->assertSize($size);
        $safeName = $this->safeOriginalName($original);
        $mime = $this->detectMime($tmp, $safeName);
        $contents = file_get_contents($tmp);
        if ($contents === false) {
            throw new \RuntimeException('upload_failed');
        }
        if (strlen($contents) !== $size && $size > 0 && strlen($contents) > DocumentService::MAX_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('file_too_large');
        }
        $this->assertSize(strlen($contents));

        return $this->persist(
            $companyId,
            $safeName,
            $contents,
            $mime,
            $classification,
            $branchId,
            $ownerUserId,
            $category,
            $orgUnitId,
            $recordRef,
            true
        );
    }

    /**
     * @param array{branch_id?:int,org_unit_id?:int,category?:string,record_ref?:string,status?:string} $filters
     * @return list<array<string, mixed>>
     */
    public function listDocuments(int $companyId, array $filters = []): array
    {
        if ($companyId < 1) {
            return [];
        }
        $sql = 'SELECT id, company_id, branch_id, owner_user_id, original_name, stored_name, mime_type, byte_size, sha256, classification, created_at
                FROM his_foundation_files WHERE company_id = :cid';
        $params = ['cid' => $companyId];
        $branchId = (int) ($filters['branch_id'] ?? 0);
        if ($branchId > 0) {
            $sql .= ' AND branch_id = :bid';
            $params['bid'] = $branchId;
        }
        $sql .= ' ORDER BY id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $category = trim((string) ($filters['category'] ?? ''));
        $recordRef = trim((string) ($filters['record_ref'] ?? ''));
        $orgUnitId = (int) ($filters['org_unit_id'] ?? 0);
        $status = trim((string) ($filters['status'] ?? 'active'));
        if ($status !== '' && !in_array($status, self::STATUSES, true) && $status !== 'all') {
            $status = 'active';
        }

        $out = [];
        foreach ($rows as $row) {
            $doc = $this->withMeta($row);
            if ($status !== '' && $status !== 'all' && (string) $doc['status'] !== $status) {
                continue;
            }
            if ($category !== '' && (string) $doc['category'] !== $category) {
                continue;
            }
            if ($recordRef !== '' && (string) $doc['record_ref'] !== $recordRef) {
                continue;
            }
            if ($orgUnitId > 0 && (int) $doc['org_unit_id'] !== $orgUnitId) {
                continue;
            }
            $out[] = $doc;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function document(int $companyId, int $id): ?array
    {
        if ($companyId < 1 || $id < 1) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, company_id, branch_id, owner_user_id, original_name, stored_name, mime_type, byte_size, sha256, classification, created_at
             FROM his_foundation_files WHERE id = :id AND company_id = :cid LIMIT 1'
        );
        $stmt->execute(['id' => $id, 'cid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->withMeta($row) : null;
    }

    /** @param array<string, mixed> $document */
    public function absolutePath(array $document): string
    {
        $companyId = (int) ($document['company_id'] ?? 0);
        $stored = (string) ($document['stored_name'] ?? '');
        if ($companyId < 1 || !preg_match('/^[a-f0-9]{32}$/', $stored)) {
            return '';
        }
        $dir = $this->companyDir($companyId);
        $path = $dir . '/' . $stored;
        $realDir = realpath($dir);
        $realFile = realpath($path);
        if ($realDir === false || $realFile === false || !is_file($realFile)) {
            return '';
        }
        $prefix = rtrim(str_replace('\\', '/', $realDir), '/') . '/';
        $normalized = str_replace('\\', '/', $realFile);
        if (!str_starts_with($normalized, $prefix) || str_contains($normalized, '..')) {
            return '';
        }
        $expected = (string) ($document['sha256'] ?? '');
        if ($expected !== '' && !hash_equals($expected, hash_file('sha256', $realFile) ?: '')) {
            return '';
        }

        return $realFile;
    }

    public function setStatus(int $companyId, int $id, string $status): void
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('invalid_status');
        }
        $document = $this->document($companyId, $id);
        if ($document === null) {
            throw new \RuntimeException('document_not_found');
        }
        $meta = $this->readMeta($companyId, (string) $document['stored_name']);
        $meta['status'] = $status;
        $this->writeMeta($companyId, (string) $document['stored_name'], $meta);
    }

    public static function safeRecordRef(string $recordRef): string
    {
        $recordRef = trim($recordRef);
        if ($recordRef === '') {
            return '';
        }
        if (strlen($recordRef) > 64 || !preg_match('/^[A-Za-z0-9._:-]+$/', $recordRef)) {
            throw new \InvalidArgumentException('invalid_record_ref');
        }
        $lower = strtolower($recordRef);
        foreach (['patient', 'chart', 'encounter', 'mrn', 'emr'] as $blocked) {
            if (str_starts_with($lower, $blocked)) {
                throw new \InvalidArgumentException('clinical_record_ref_blocked');
            }
        }

        return $recordRef;
    }

    /**
     * @return array{id:int,stored_name:string,sha256:string}
     */
    private function persist(
        int $companyId,
        string $originalName,
        string $contents,
        string $mimeType,
        string $classification,
        ?int $branchId,
        ?int $ownerUserId,
        string $category,
        ?int $orgUnitId,
        string $recordRef,
        bool $enforcePolicy
    ): array {
        if ($companyId < 1) {
            throw new \InvalidArgumentException('company_required');
        }
        if ($enforcePolicy && ($branchId === null || $branchId < 1)) {
            throw new \InvalidArgumentException('facility_required');
        }
        if (!in_array($classification, ['internal', 'sensitive', 'clinical'], true)) {
            throw new \InvalidArgumentException('invalid_classification');
        }
        if ($classification === 'clinical' && !HealthcareMode::enabled()) {
            throw new \RuntimeException('clinical_file_blocked_healthcare_mode_off');
        }
        if ($classification === 'clinical') {
            throw new \RuntimeException('clinical_charts_closed');
        }
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new \InvalidArgumentException('invalid_category');
        }
        $recordRef = self::safeRecordRef($recordRef);
        if ($enforcePolicy) {
            $this->assertSize(strlen($contents));
            $this->safeOriginalName($originalName);
        }

        $dir = $this->companyDir($companyId);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('storage_unwritable');
        }

        $stored = bin2hex(random_bytes(16));
        $path = $dir . '/' . $stored;
        if (file_put_contents($path, $contents) === false) {
            throw new \RuntimeException('storage_write_failed');
        }

        $sha = hash('sha256', $contents);
        try {
            $this->writeMeta($companyId, $stored, [
                'category' => $category,
                'org_unit_id' => $orgUnitId !== null && $orgUnitId > 0 ? $orgUnitId : null,
                'record_ref' => $recordRef,
                'status' => 'active',
            ]);
            $stmt = $this->pdo->prepare(
                'INSERT INTO his_foundation_files
                 (company_id, branch_id, owner_user_id, original_name, stored_name, mime_type, byte_size, sha256, classification)
                 VALUES (:cid, :bid, :uid, :orig, :stored, :mime, :size, :sha, :cls)'
            );
            $stmt->execute([
                'cid' => $companyId,
                'bid' => $branchId,
                'uid' => $ownerUserId,
                'orig' => $originalName,
                'stored' => $stored,
                'mime' => $mimeType,
                'size' => strlen($contents),
                'sha' => $sha,
                'cls' => $classification,
            ]);
        } catch (\Throwable $e) {
            @unlink($path);
            @unlink($path . '.meta.json');
            throw $e;
        }

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'stored_name' => $stored,
            'sha256' => $sha,
        ];
    }

    private function detectMime(string $path, string $originalName): string
    {
        $ext = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
        if (in_array($ext, self::SYNTHETIC_EXTENSIONS, true)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = strtolower(trim((string) ($finfo->file($path) ?: '')));
            if ($detected === '' || $detected === 'text/plain' || $detected === 'application/octet-stream') {
                return 'text/plain';
            }
            throw new \InvalidArgumentException('invalid_file_type');
        }
        $mime = (new DocumentService())->mimeForUpload($path, $originalName);
        if ($mime === null) {
            throw new \InvalidArgumentException('invalid_file_type');
        }

        return $mime;
    }

    private function safeOriginalName(string $originalName): string
    {
        $originalName = str_replace(["\0", '\\'], '', $originalName);
        if ($originalName === '' || str_contains($originalName, '..') || str_contains($originalName, '/')) {
            throw new \InvalidArgumentException('invalid_file_name');
        }
        $base = basename($originalName);
        if ($base === '' || $base !== $originalName || !mb_check_encoding($base, 'UTF-8')) {
            throw new \InvalidArgumentException('invalid_file_name');
        }
        $ext = strtolower((string) pathinfo($base, PATHINFO_EXTENSION));
        $allowed = array_merge(DocumentService::allowedExtensions(), self::SYNTHETIC_EXTENSIONS);
        if ($ext === '' || !in_array($ext, $allowed, true)) {
            throw new \InvalidArgumentException('invalid_file_type');
        }

        return mb_substr($base, 0, 255);
    }

    private function assertSize(int $size): void
    {
        if ($size < 1) {
            throw new \InvalidArgumentException('empty_file');
        }
        if ($size > DocumentService::MAX_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('file_too_large');
        }
    }

    private function companyDir(int $companyId): string
    {
        return rtrim(str_replace('\\', '/', $this->storageRoot), '/') . '/foundation/' . $companyId;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withMeta(array $row): array
    {
        $meta = $this->readMeta((int) $row['company_id'], (string) $row['stored_name']);
        $row['category'] = (string) ($meta['category'] ?? 'synthetic');
        $row['org_unit_id'] = isset($meta['org_unit_id']) && (int) $meta['org_unit_id'] > 0 ? (int) $meta['org_unit_id'] : null;
        $row['record_ref'] = (string) ($meta['record_ref'] ?? '');
        $status = (string) ($meta['status'] ?? 'active');
        $row['status'] = in_array($status, self::STATUSES, true) ? $status : 'active';

        return $row;
    }

    /** @return array<string, mixed> */
    private function readMeta(int $companyId, string $stored): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $stored)) {
            return [];
        }
        $path = $this->companyDir($companyId) . '/' . $stored . '.meta.json';
        if (!is_file($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $meta */
    private function writeMeta(int $companyId, string $stored, array $meta): void
    {
        $path = $this->companyDir($companyId) . '/' . $stored . '.meta.json';
        $json = json_encode($meta, JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($path, $json, LOCK_EX) === false) {
            throw new \RuntimeException('storage_write_failed');
        }
    }
}
