<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\FoundationFileService;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\Helpers\StorageHelper;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Rateb\App\Services\DocumentService;
use Rateb\App\Services\PlanLimitService;
use Throwable;

/**
 * HIS document management for Phase 4.
 * Files use the HIS foundation store. ERP DocumentService supplies the type and size policy.
 * The platform Super Admin shell is read-only and does not list tenant documents.
 * Clinical charts stay closed.
 */
final class HisDocumentController extends Controller
{
    public function show(): void
    {
        if (!HisAccess::canOpenModule('documents')) {
            $this->notFound();
            return;
        }

        if (HisAccess::platformAdminShell()) {
            $this->view('his/documents', [
                'title' => __('his_nav_documents'),
                'platform' => true,
                'csrf' => Csrf::token(),
            ], 'main');
            return;
        }

        $ctx = HisAccess::context();
        if ($ctx === null) {
            $this->notFound();
            return;
        }

        $blocked = null;
        $facilities = [];
        $selected = null;
        $units = [];
        $documents = [];
        $detail = null;
        $filters = [
            'category' => trim((string) ($_GET['category'] ?? '')),
            'org_unit_id' => (int) ($_GET['org_unit_id'] ?? 0),
            'record_ref' => trim((string) ($_GET['record_ref'] ?? '')),
            'status' => trim((string) ($_GET['status'] ?? 'active')),
        ];

        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $requested = (int) ($_GET['branch_id'] ?? 0);
            if ($requested < 1 && $ctx['branch_id'] !== null) {
                $requested = $ctx['branch_id'];
            }
            if ($requested < 1 && $facilities !== []) {
                $requested = (int) $facilities[0]['id'];
            }
            foreach ($facilities as $facility) {
                if ((int) $facility['id'] === $requested) {
                    $selected = $facility;
                    break;
                }
            }
            if ($selected !== null && $this->facilityAllowed($ctx, (int) $selected['id'])) {
                $units = $org->unitsForFacility($ctx['company_id'], (int) $selected['id']);
                $files = $this->files();
                $listFilters = $filters;
                $listFilters['branch_id'] = (int) $selected['id'];
                $documents = array_values(array_filter(
                    $files->listDocuments($ctx['company_id'], $listFilters),
                    fn (array $doc): bool => $this->documentAllowed($ctx, $doc, $units)
                ));
                $detailId = (int) ($_GET['id'] ?? 0);
                if ($detailId > 0) {
                    $candidate = $files->document($ctx['company_id'], $detailId);
                    if ($candidate !== null && $this->documentAllowed($ctx, $candidate, $units)
                        && (int) ($candidate['branch_id'] ?? 0) === (int) $selected['id']) {
                        if (!$this->audit($ctx, 'his_document_viewed', (string) $detailId, (int) $selected['id'], [
                            'category' => $candidate['category'] ?? '',
                            'sha256' => $candidate['sha256'] ?? '',
                        ], (string) ($candidate['classification'] ?? 'internal'))) {
                            $this->unavailable();
                            return;
                        }
                        $detail = $candidate;
                    }
                }
                if (!$this->audit($ctx, 'his_document_listed', (string) (int) $selected['id'], (int) $selected['id'], [
                    'count' => count($documents),
                ], 'internal')) {
                    $this->unavailable();
                    return;
                }
            }
        } catch (Throwable) {
            $blocked = 'his_unavailable';
        }

        $this->view('his/documents', [
            'title' => __('his_nav_documents'),
            'platform' => false,
            'facilities' => $facilities,
            'selected' => $selected,
            'units' => $units,
            'documents' => $documents,
            'detail' => $detail,
            'filters' => $filters,
            'blocked' => $blocked,
            'csrf' => Csrf::token(),
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'canWrite' => true,
            'maxBytes' => DocumentService::MAX_UPLOAD_BYTES,
        ], 'main');
    }

    public function upload(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        $orgUnitId = (int) $this->input('org_unit_id', 0);
        $category = (string) $this->input('category', 'administrative');
        $recordRef = trim((string) $this->input('record_ref', ''));
        $classification = (string) $this->input('classification', 'internal');
        try {
            if ($orgUnitId > 0 && !$this->unitAllowed($ctx, $branchId, $orgUnitId)) {
                throw new \RuntimeException('department_denied');
            }
            $upload = $_FILES['document'] ?? null;
            if (!is_array($upload)) {
                throw new \InvalidArgumentException('upload_failed');
            }
            $size = (int) ($upload['size'] ?? 0);
            if ($size > 0 && !(new PlanLimitService())->canUploadBytes($ctx['company_id'], $size)) {
                throw new \RuntimeException('storage_limit_exceeded');
            }
            $root = FoundationFileService::storageRoot();
            $writable = StorageHelper::ensureWritableDir($root . '/foundation/' . $ctx['company_id']);
            if ($writable !== null) {
                throw new \RuntimeException('storage_unwritable');
            }
            $stored = $this->files()->storeUpload(
                $upload,
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                $category,
                $orgUnitId > 0 ? $orgUnitId : null,
                $recordRef,
                $classification === 'sensitive' ? 'sensitive' : 'internal'
            );
            if (!$this->audit($ctx, 'his_document_uploaded', (string) $stored['id'], $branchId, [
                'category' => $category,
                'sha256' => $stored['sha256'],
                'org_unit_id' => $orgUnitId > 0 ? $orgUnitId : null,
            ], $classification === 'sensitive' ? 'sensitive' : 'internal')) {
                $this->files()->setStatus($ctx['company_id'], $stored['id'], 'archived');
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                'his_document_upload',
                'his_foundation_file',
                (int) $stored['id'],
                __('his_notif_document_upload_title'),
                __('his_notif_document_upload_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    public function updateStatus(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $branchId = (int) $this->input('branch_id', 0);
        $id = (int) $this->input('id', 0);
        $status = (string) $this->input('status', '');
        if (!$this->facilityAllowed($ctx, $branchId)) {
            $this->back($branchId, 'facility_denied');
            return;
        }
        try {
            $files = $this->files();
            $document = $files->document($ctx['company_id'], $id);
            if ($document === null || !$this->documentAllowed($ctx, $document) || (int) ($document['branch_id'] ?? 0) !== $branchId) {
                throw new \RuntimeException('document_not_found');
            }
            $files->setStatus($ctx['company_id'], $id, $status);
            if (!$this->audit($ctx, $status === 'archived' ? 'his_document_archived' : 'his_document_restored', (string) $id, $branchId, [
                'status' => $status,
            ], (string) ($document['classification'] ?? 'internal'))) {
                $this->unavailable();
                return;
            }
            HisNotificationService::publishBestEffort(
                $ctx['company_id'],
                $branchId,
                $ctx['user_id'],
                $status === 'archived' ? 'his_document_archive' : 'his_document_restore',
                'his_foundation_file',
                $id,
                $status === 'archived' ? __('his_notif_document_archive_title') : __('his_notif_document_restore_title'),
                $status === 'archived' ? __('his_notif_document_archive_message') : __('his_notif_document_restore_message')
            );
        } catch (Throwable $e) {
            $this->back($branchId, self::safeError($e->getMessage()));
            return;
        }
        $this->back($branchId, null, true);
    }

    /** @param array<string, string> $params */
    public function file(array $params): void
    {
        if (!HisAccess::canOpenModule('documents') || HisAccess::platformAdminShell()) {
            $this->notFound();
            return;
        }
        $ctx = HisAccess::context();
        if ($ctx === null) {
            $this->notFound();
            return;
        }
        $id = (int) ($params['id'] ?? 0);
        $inline = ((string) ($_GET['mode'] ?? '')) === 'view';
        try {
            $document = $this->files()->document($ctx['company_id'], $id);
            if ($document === null || !$this->documentAllowed($ctx, $document)) {
                http_response_code(404);
                echo 'Not found';
                return;
            }
            $path = $this->files()->absolutePath($document);
            if ($path === '') {
                http_response_code(404);
                echo 'Not found';
                return;
            }
            if (!$this->audit(
                $ctx,
                $inline ? 'his_document_viewed' : 'his_document_downloaded',
                (string) $id,
                (int) ($document['branch_id'] ?? 0) ?: null,
                ['sha256' => $document['sha256'] ?? ''],
                (string) ($document['classification'] ?? 'internal')
            )) {
                $this->unavailable();
                return;
            }
            $mime = (string) ($document['mime_type'] ?? 'application/octet-stream');
            $allowedInline = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'text/plain'];
            if ($inline && !in_array($mime, $allowedInline, true)) {
                $inline = false;
            }
            $name = (string) ($document['original_name'] ?? 'document');
            $ascii = preg_replace('/[^\w.\-]+/u', '_', $name) ?: 'document';
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
            header('Content-Length: ' . (string) filesize($path));
            header('Cache-Control: private, no-store');
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            readfile($path);
            exit;
        } catch (Throwable) {
            http_response_code(404);
            echo 'Not found';
        }
    }

    private function files(): FoundationFileService
    {
        return new FoundationFileService(HisDatabase::connection(), FoundationFileService::storageRoot());
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int}|null */
    private function writer(): ?array
    {
        if (!HisAccess::canOpenModule('documents') || HisAccess::platformAdminShell()) {
            $this->notFound();
            return null;
        }
        if (!$this->validateCsrf()) {
            $this->back((int) $this->input('branch_id', 0), 'csrf_invalid');
            return null;
        }
        $ctx = HisAccess::context();
        if ($ctx === null) {
            $this->notFound();
            return null;
        }

        return $ctx;
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function facilityAllowed(array $ctx, int $branchId): bool
    {
        if ($branchId < 1) {
            return false;
        }
        if ($ctx['branch_id'] !== null && $ctx['branch_id'] !== $branchId) {
            return false;
        }
        try {
            return HisAuthorizationService::forRuntime()->canAccessFacility($ctx['user_id'], $ctx['company_id'], $branchId);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed> $document
     * @param list<array<string, mixed>>|null $units
     */
    private function documentAllowed(array $ctx, array $document, ?array $units = null): bool
    {
        if ((int) ($document['company_id'] ?? 0) !== $ctx['company_id']) {
            return false;
        }
        if ((string) ($document['classification'] ?? '') === 'clinical') {
            return false;
        }
        $branchId = (int) ($document['branch_id'] ?? 0);
        if ($branchId < 1 || !$this->facilityAllowed($ctx, $branchId)) {
            return false;
        }
        $unitId = (int) ($document['org_unit_id'] ?? 0);
        if ($unitId < 1) {
            return true;
        }
        if ($units !== null) {
            foreach ($units as $unit) {
                if ((int) ($unit['id'] ?? 0) === $unitId && (int) ($unit['branch_id'] ?? 0) === $branchId) {
                    try {
                        return HisAuthorizationService::forRuntime()->canAccessUnit($ctx['user_id'], $ctx['company_id'], $unitId, $branchId)
                            || $this->foundationAdmin($ctx);
                    } catch (Throwable) {
                        return false;
                    }
                }
            }

            return false;
        }
        try {
            return HisAuthorizationService::forRuntime()->canAccessUnit($ctx['user_id'], $ctx['company_id'], $unitId, $branchId)
                || $this->foundationAdmin($ctx);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function unitAllowed(array $ctx, int $branchId, int $unitId): bool
    {
        try {
            $org = new OrganizationStructureService(Database::connection(), HisDatabase::connection());
            foreach ($org->unitsForFacility($ctx['company_id'], $branchId) as $unit) {
                if ((int) ($unit['id'] ?? 0) === $unitId) {
                    return $this->foundationAdmin($ctx)
                        || HisAuthorizationService::forRuntime()->canAccessUnit($ctx['user_id'], $ctx['company_id'], $unitId, $branchId);
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int} $ctx */
    private function foundationAdmin(array $ctx): bool
    {
        try {
            return HisAuthorizationService::forRuntime()->can(
                $ctx['user_id'],
                $ctx['company_id'],
                'his.foundation.admin',
                $ctx['branch_id']
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int} $ctx
     * @param array<string, mixed> $payload
     */
    private function audit(array $ctx, string $action, string $resourceId, ?int $branchId, array $payload, string $sensitivity): bool
    {
        if (!in_array($sensitivity, ['internal', 'sensitive'], true)) {
            $sensitivity = 'internal';
        }
        try {
            SensitiveAuditService::forHis()->append(
                $ctx['company_id'],
                $ctx['user_id'],
                $action,
                'his_foundation_file',
                $resourceId,
                $branchId,
                $sensitivity,
                $payload,
                isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
                isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null
            );
        } catch (HisAuditFailure) {
            return false;
        }

        return true;
    }

    private function back(int $branchId, ?string $error, bool $saved = false): void
    {
        $query = [];
        if ($branchId > 0) {
            $query['branch_id'] = $branchId;
        }
        if ($saved) {
            $query['saved'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/documents') : '/admin/his/documents';
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $this->redirect($url);
    }

    private function unavailable(): void
    {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        echo __('his_audit_unavailable');
    }

    private static function noticeCode(mixed $value): ?string
    {
        $code = is_string($value) ? $value : '';
        $allowed = [
            'csrf_invalid', 'facility_denied', 'department_denied', 'upload_failed', 'file_too_large',
            'invalid_file_type', 'invalid_file_name', 'empty_file', 'invalid_category', 'invalid_record_ref',
            'clinical_record_ref_blocked', 'invalid_classification', 'clinical_file_blocked_healthcare_mode_off',
            'clinical_charts_closed', 'facility_required', 'document_not_found', 'invalid_status',
            'storage_unwritable', 'storage_limit_exceeded', 'save_failed',
        ];

        return in_array($code, $allowed, true) ? $code : ($code !== '' ? 'save_failed' : null);
    }

    private static function safeError(string $message): string
    {
        return self::noticeCode($message) ?? 'save_failed';
    }
}
