<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\FoundationFileService;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisFoundationHttpTestSeam;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\Foundation\HisPlatformCompanyScope;
use Rateb\App\Foundation\OrganizationStructureService;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\Helpers\StorageHelper;
use Rateb\App\His\HisAccess;
use Rateb\App\Services\DocumentService;
use Rateb\App\Services\PlanLimitService;
use Throwable;

/**
 * HIS document management for one company.
 * Platform Super Admin selects a company. Tenant users stay in their own company.
 * Clinical charts and clinical files stay closed.
 */
final class HisDocumentController extends Controller
{
    use HisFoundationHttpTestSeam;

    private ?HisPlatformCompanyScope $scope = null;

    public function show(): void
    {
        $gate = $this->scope()->gate(false);
        if ($gate === null) {
            $this->notFound();
            return;
        }
        $this->scope()->remember($gate);

        if (!empty($gate['needs_company'])) {
            $this->view('his/documents', [
                'title' => __('his_nav_documents'),
                'platform' => true,
                'needsCompany' => true,
                'companies' => $this->scope()->companies(),
                'selectedCompanyId' => 0,
                'csrf' => Csrf::token(),
                'canWrite' => false,
            ], $this->pageLayout());
            return;
        }

        $ctx = $this->contextFromGate($gate);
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
            $org = new OrganizationStructureService($this->erp(), $this->his());
            $facilities = array_values(array_filter(
                $org->facilities($ctx['company_id']),
                fn (array $facility): bool => $this->facilityAllowed($ctx, (int) $facility['id'])
            ));
            $requested = (int) ($_GET['branch_id'] ?? 0);
            if ($requested > 0 && !$this->scope()->branchBelongs($ctx['company_id'], $requested)) {
                $this->notFound();
                return;
            }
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
            'platform' => !empty($gate['platform']),
            'needsCompany' => false,
            'companies' => !empty($gate['platform']) ? $this->scope()->companies() : [],
            'selectedCompanyId' => $ctx['company_id'],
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
            'canWrite' => !empty($gate['can_manage']),
            'maxBytes' => DocumentService::MAX_UPLOAD_BYTES,
        ], $this->pageLayout());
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
        $gate = $this->scope()->gate(false);
        if ($gate === null || !empty($gate['needs_company'])) {
            $this->notFound();
            return;
        }
        $ctx = $this->contextFromGate($gate);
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
        return new FoundationFileService($this->his(), FoundationFileService::storageRoot());
    }

    private function scope(): HisPlatformCompanyScope
    {
        return $this->scope ??= new HisPlatformCompanyScope($this->erp(), 'documents');
    }

    /**
     * @param array{user_id:int, company_id:int, branch_id:?int, platform:bool} $gate
     * @return array{user_id:int, company_id:int, branch_id:?int, platform:bool}
     */
    private function contextFromGate(array $gate): array
    {
        return [
            'user_id' => (int) $gate['user_id'],
            'company_id' => (int) $gate['company_id'],
            'branch_id' => $gate['branch_id'],
            'platform' => !empty($gate['platform']),
        ];
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int, platform:bool}|null */
    private function writer(): ?array
    {
        $gate = $this->scope()->gate(true);
        if ($gate === null || !empty($gate['needs_company'])) {
            $this->notFound();
            return null;
        }
        $this->scope()->remember($gate);
        if (!$this->validateCsrf()) {
            $this->back((int) $this->input('branch_id', 0), 'csrf_invalid');
            return null;
        }

        return $this->contextFromGate($gate);
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx */
    private function facilityAllowed(array $ctx, int $branchId): bool
    {
        if ($branchId < 1) {
            return false;
        }
        if (!empty($ctx['platform'])) {
            return $this->scope()->facilityAllowed($ctx, $branchId, static fn (): bool => false);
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
     * @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx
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
                    return $this->unitAccess($ctx, $unitId, $branchId);
                }
            }

            return false;
        }

        return $this->unitAccess($ctx, $unitId, $branchId);
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx */
    private function unitAllowed(array $ctx, int $branchId, int $unitId): bool
    {
        try {
            $org = new OrganizationStructureService($this->erp(), $this->his());
            foreach ($org->unitsForFacility($ctx['company_id'], $branchId) as $unit) {
                if ((int) ($unit['id'] ?? 0) === $unitId) {
                    return $this->unitAccess($ctx, $unitId, $branchId);
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx */
    private function unitAccess(array $ctx, int $unitId, int $branchId): bool
    {
        if (!empty($ctx['platform']) || $this->foundationAdmin($ctx)) {
            return true;
        }
        try {
            return HisAuthorizationService::forRuntime()->canAccessUnit($ctx['user_id'], $ctx['company_id'], $unitId, $branchId);
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array{user_id:int, company_id:int, branch_id:?int, platform?:bool} $ctx */
    private function foundationAdmin(array $ctx): bool
    {
        if (!empty($ctx['platform'])) {
            return true;
        }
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
            (new SensitiveAuditService($this->his()))->append(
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
        $query = $this->scope()->query([]);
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
