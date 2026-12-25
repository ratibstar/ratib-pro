<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Csrf;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\His\HisAccess;
use Throwable;

/**
 * HIS notifications reuse the ERP notification service.
 * The platform Super Admin shell does not list tenant notifications.
 */
final class HisNotificationController extends Controller
{
    public function show(): void
    {
        if (!HisAccess::canOpenModule('notifications')) {
            $this->notFound();
            return;
        }

        if (HisAccess::platformAdminShell()) {
            $this->view('his/notifications', [
                'title' => __('his_nav_notifications'),
                'platform' => true,
                'unread' => 0,
                'csrf' => Csrf::token(),
            ], 'main');
            return;
        }

        $ctx = HisAccess::context();
        if ($ctx === null) {
            $this->notFound();
            return;
        }

        $category = trim((string) ($_GET['category'] ?? 'all'));
        $read = trim((string) ($_GET['read'] ?? 'all'));
        $items = [];
        $unread = 0;
        $blocked = null;
        try {
            $service = $this->service();
            $allowed = fn (int $branchId): bool => $this->facilityAllowed($ctx, $branchId);
            $items = $service->listForUser($ctx['user_id'], $ctx['company_id'], $ctx['branch_id'], $allowed, $category, $read);
            foreach ($items as &$item) {
                $item['href'] = $this->linkFor($item);
            }
            unset($item);
            $unread = $service->unreadCount($ctx['user_id'], $ctx['company_id'], $ctx['branch_id'], $allowed);
        } catch (Throwable) {
            $blocked = 'unavailable';
        }

        $this->view('his/notifications', [
            'title' => __('his_nav_notifications'),
            'platform' => false,
            'items' => $items,
            'unread' => $unread,
            'category' => $category,
            'read' => $read,
            'blocked' => $blocked,
            'saved' => isset($_GET['saved']) && (string) $_GET['saved'] === '1',
            'error' => self::noticeCode($_GET['error'] ?? null),
            'csrf' => Csrf::token(),
            'canWrite' => true,
        ], 'main');
    }

    public function markRead(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        $id = (int) $this->input('id', 0);
        try {
            $ok = $this->service()->markRead(
                $id,
                $ctx['user_id'],
                $ctx['company_id'],
                $ctx['branch_id'],
                fn (int $branchId): bool => $this->facilityAllowed($ctx, $branchId)
            );
            if (!$ok) {
                $this->back('notification_denied');
                return;
            }
        } catch (Throwable) {
            $this->back('unavailable');
            return;
        }
        $this->back(null, true);
    }

    public function markAllRead(): void
    {
        $ctx = $this->writer();
        if ($ctx === null) {
            return;
        }
        try {
            $this->service()->markAllRead(
                $ctx['user_id'],
                $ctx['company_id'],
                $ctx['branch_id'],
                fn (int $branchId): bool => $this->facilityAllowed($ctx, $branchId)
            );
        } catch (Throwable) {
            $this->back('unavailable');
            return;
        }
        $this->back(null, true);
    }

    private function service(): HisNotificationService
    {
        return HisNotificationService::forRuntime();
    }

    /** @return array{user_id:int, company_id:int, branch_id:?int}|null */
    private function writer(): ?array
    {
        if (!HisAccess::canOpenModule('notifications') || HisAccess::platformAdminShell()) {
            $this->notFound();
            return null;
        }
        if (!$this->validateCsrf()) {
            $this->back('csrf_invalid');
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

    /** @param array<string, mixed> $item */
    private function linkFor(array $item): ?string
    {
        $branchId = (int) ($item['branch_id'] ?? 0);
        $entity = (string) ($item['entity_type'] ?? '');
        if ($entity === 'his_foundation_file' && HisAccess::canOpenModule('documents')) {
            $url = rateb_app_url('his/documents');
            $query = ['id' => (int) ($item['entity_id'] ?? 0)];
            if ($branchId > 0) {
                $query['branch_id'] = $branchId;
            }

            return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        if (in_array($entity, ['his_org_unit', 'his_branch'], true) && HisAccess::canOpenModule('facility')) {
            $url = rateb_app_url('his/facility');
            if ($branchId > 0) {
                $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query(['branch_id' => $branchId]);
            }

            return $url;
        }

        return null;
    }

    private function back(?string $error, bool $saved = false): void
    {
        $query = [];
        if ($saved) {
            $query['saved'] = '1';
        }
        if ($error !== null) {
            $query['error'] = $error;
        }
        $url = function_exists('rateb_app_url') ? rateb_app_url('his/notifications') : '/admin/his/notifications';
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        $this->redirect($url);
    }

    private static function noticeCode(mixed $value): ?string
    {
        $code = is_string($value) ? $value : '';
        $allowed = ['csrf_invalid', 'notification_denied', 'unavailable'];

        return in_array($code, $allowed, true) ? $code : null;
    }
}
