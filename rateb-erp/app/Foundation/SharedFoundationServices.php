<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use Rateb\App\Services\ApprovalService;
use Rateb\App\Services\DocumentService;
use Rateb\App\Services\NotificationService;

/**
 * Thin reuse facades. Phase 4 does not duplicate ERP document, notification, or approval modules.
 */
final class SharedFoundationServices
{
    public function documents(): DocumentService
    {
        return new DocumentService();
    }

    public function notifications(): NotificationService
    {
        return new NotificationService();
    }

    public function approvals(): ApprovalService
    {
        return new ApprovalService();
    }

    /** @return array<string, string> */
    public function reusedModules(): array
    {
        return [
            'documents' => DocumentService::class,
            'notifications' => NotificationService::class,
            'approvals' => ApprovalService::class,
            'erp_audit' => \Rateb\App\Services\AuditService::class,
            'identity' => \Rateb\App\Core\Auth::class,
            'rbac' => \Rateb\App\Services\AuthorizationService::class,
            'tenant' => \Rateb\App\Core\TenantContext::class,
            'branch' => \Rateb\App\Core\BranchContext::class,
        ];
    }
}
