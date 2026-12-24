<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;

/**
 * Private file foundation for later clinical documents.
 * Reuses ERP storage conventions: files stay outside the web root.
 * Metadata lives in admin_his (his_foundation_files); pass the HisDatabase connection.
 * Phase 4 stores synthetic fixtures only.
 */
final class FoundationFileService
{
    public function __construct(
        private PDO $pdo,
        private string $storageRoot
    ) {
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
        if ($companyId < 1) {
            throw new \InvalidArgumentException('company_required');
        }
        if (!in_array($classification, ['internal', 'sensitive', 'clinical'], true)) {
            throw new \InvalidArgumentException('invalid_classification');
        }
        if ($classification === 'clinical' && !HealthcareMode::enabled()) {
            throw new \RuntimeException('clinical_file_blocked_healthcare_mode_off');
        }

        $dir = rtrim($this->storageRoot, '/') . '/foundation/' . $companyId;
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException('storage_unwritable');
        }

        $stored = bin2hex(random_bytes(16));
        $path = $dir . '/' . $stored;
        if (file_put_contents($path, $contents) === false) {
            throw new \RuntimeException('storage_write_failed');
        }

        $sha = hash('sha256', $contents);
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

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'stored_name' => $stored,
            'sha256' => $sha,
        ];
    }
}
