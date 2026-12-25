<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\His\HisDatabase;
use Rateb\App\Services\NotificationService;
use Throwable;

/**
 * HIS inbox on top of the ERP notification service and rateb_notifications.
 * Rows stay user- and company-scoped. Facility scope is resolved from the HIS entity.
 * Message text is administrative only; clinical wording is withheld on display.
 */
final class HisNotificationService
{
    public const TRIGGER_PREFIX = 'his_';

    /** @var list<string> */
    public const CATEGORIES = ['facility', 'documents'];

    public function __construct(
        private NotificationService $notifications,
        private PDO $his
    ) {
    }

    public static function forRuntime(): self
    {
        return new self(
            (new SharedFoundationServices())->notifications(),
            HisDatabase::connection()
        );
    }

    public static function publishBestEffort(
        int $companyId,
        int $branchId,
        int $actorUserId,
        string $trigger,
        string $entityType,
        int $entityId,
        string $title,
        string $message,
        string $type = 'info'
    ): void {
        try {
            self::forRuntime()->publish(
                $companyId,
                $branchId,
                $actorUserId,
                $trigger,
                $entityType,
                $entityId,
                $title,
                $message,
                $type
            );
        } catch (Throwable) {
            // The business write already succeeded. Notification delivery is best-effort.
        }
    }

    /**
     * @param callable(int):bool|null $facilityAllowed
     * @return list<array<string, mixed>>
     */
    public function listForUser(
        int $userId,
        int $companyId,
        ?int $branchId,
        ?callable $facilityAllowed = null,
        string $category = '',
        string $read = 'all'
    ): array {
        $rows = $this->notifications->listForUserByTriggerPrefix($userId, $companyId, self::TRIGGER_PREFIX);
        $out = [];
        foreach ($rows as $row) {
            $item = $this->present($row, $companyId);
            if ($item === null) {
                continue;
            }
            $itemBranch = $item['branch_id'];
            if ($itemBranch === null || $itemBranch < 1) {
                continue;
            }
            if ($branchId !== null && $itemBranch !== $branchId) {
                continue;
            }
            if ($facilityAllowed !== null && !$facilityAllowed($itemBranch)) {
                continue;
            }
            if ($category !== '' && $category !== 'all' && $item['category'] !== $category) {
                continue;
            }
            $isRead = !empty($item['is_read']);
            if ($read === 'unread' && $isRead) {
                continue;
            }
            if ($read === 'read' && !$isRead) {
                continue;
            }
            $out[] = $item;
        }

        usort($out, static fn (array $a, array $b): int => ((int) $b['id']) <=> ((int) $a['id']));

        return $out;
    }

    /** @param callable(int):bool|null $facilityAllowed */
    public function unreadCount(int $userId, int $companyId, ?int $branchId, ?callable $facilityAllowed = null): int
    {
        $count = 0;
        foreach ($this->listForUser($userId, $companyId, $branchId, $facilityAllowed, 'all', 'unread') as $row) {
            $count++;
        }

        return $count;
    }

    /** @param callable(int):bool|null $facilityAllowed */
    public function markRead(int $id, int $userId, int $companyId, ?int $branchId, ?callable $facilityAllowed = null): bool
    {
        foreach ($this->listForUser($userId, $companyId, $branchId, $facilityAllowed) as $row) {
            if ((int) $row['id'] === $id) {
                return $this->notifications->markRead($id, $userId);
            }
        }

        return false;
    }

    /** @param callable(int):bool|null $facilityAllowed */
    public function markAllRead(int $userId, int $companyId, ?int $branchId, ?callable $facilityAllowed = null): int
    {
        $updated = 0;
        foreach ($this->listForUser($userId, $companyId, $branchId, $facilityAllowed, 'all', 'unread') as $row) {
            if ($this->notifications->markRead((int) $row['id'], $userId)) {
                $updated++;
            }
        }

        return $updated;
    }

    public function publish(
        int $companyId,
        int $branchId,
        int $actorUserId,
        string $trigger,
        string $entityType,
        int $entityId,
        string $title,
        string $message,
        string $type = 'info'
    ): int {
        if ($companyId < 1 || $branchId < 1 || $actorUserId < 1 || $entityId < 1) {
            return 0;
        }
        if (!str_starts_with($trigger, self::TRIGGER_PREFIX) || !in_array($entityType, ['his_org_unit', 'his_foundation_file', 'his_branch'], true)) {
            return 0;
        }
        $title = self::safeText($title);
        $message = self::safeText($message);
        if ($title === '' || $message === '') {
            return 0;
        }
        $created = 0;
        foreach ($this->recipients($companyId, $branchId, $actorUserId) as $userId) {
            $this->notifications->notifyUser($userId, $companyId, $title, $message, $type, $trigger, $entityType, $entityId);
            $created++;
        }

        return $created;
    }

    public static function safeText(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (preg_match('/patient|chart|diagnos|allerg|mrn|encounter|clinical|مريض|تشخيص|حساس|ملف طبي|زيارة/iu', $text)) {
            return '';
        }

        return mb_substr($text, 0, 500);
    }

    public static function categoryFor(string $trigger): string
    {
        if (str_starts_with($trigger, 'his_document_')) {
            return 'documents';
        }

        return 'facility';
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function present(array $row, int $companyId): ?array
    {
        if ((int) ($row['company_id'] ?? 0) !== $companyId) {
            return null;
        }
        $trigger = (string) ($row['trigger_type'] ?? '');
        if (!str_starts_with($trigger, self::TRIGGER_PREFIX)) {
            return null;
        }
        $title = self::safeText((string) ($row['title'] ?? ''));
        $message = self::safeText((string) ($row['message'] ?? ''));
        $branchId = $this->branchFor($companyId, (string) ($row['entity_type'] ?? ''), (int) ($row['entity_id'] ?? 0));

        return [
            'id' => (int) ($row['id'] ?? 0),
            'company_id' => $companyId,
            'user_id' => isset($row['user_id']) ? (int) $row['user_id'] : null,
            'title' => $title !== '' ? $title : 'HIS',
            'message' => $message !== '' ? $message : '',
            'withheld' => $title === '' || $message === '',
            'type' => (string) ($row['type'] ?? 'info'),
            'trigger_type' => $trigger,
            'category' => self::categoryFor($trigger),
            'entity_type' => (string) ($row['entity_type'] ?? ''),
            'entity_id' => (int) ($row['entity_id'] ?? 0),
            'branch_id' => $branchId,
            'is_read' => (int) ($row['is_read'] ?? 0) === 1,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    private function branchFor(int $companyId, string $entityType, int $entityId): ?int
    {
        if ($entityId < 1) {
            return null;
        }
        try {
            if ($entityType === 'his_branch') {
                return $entityId;
            }
            if ($entityType === 'his_org_unit') {
                $stmt = $this->his->prepare('SELECT branch_id FROM his_org_units WHERE id = :id AND company_id = :cid LIMIT 1');
                $stmt->execute(['id' => $entityId, 'cid' => $companyId]);
                $branch = $stmt->fetchColumn();

                return $branch !== false ? (int) $branch : null;
            }
            if ($entityType === 'his_foundation_file') {
                $stmt = $this->his->prepare('SELECT branch_id FROM his_foundation_files WHERE id = :id AND company_id = :cid LIMIT 1');
                $stmt->execute(['id' => $entityId, 'cid' => $companyId]);
                $branch = $stmt->fetchColumn();

                return $branch !== false && $branch !== null ? (int) $branch : null;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /** @return list<int> */
    private function recipients(int $companyId, int $branchId, int $actorUserId): array
    {
        $ids = [$actorUserId => $actorUserId];
        try {
            $stmt = $this->his->prepare(
                'SELECT DISTINCT user_id FROM his_user_unit_assignments WHERE company_id = :cid AND branch_id = :bid'
            );
            $stmt->execute(['cid' => $companyId, 'bid' => $branchId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $userId) {
                $userId = (int) $userId;
                if ($userId > 0) {
                    $ids[$userId] = $userId;
                }
            }
        } catch (Throwable) {
            // Actor still receives the event notification.
        }

        return array_values($ids);
    }
}
