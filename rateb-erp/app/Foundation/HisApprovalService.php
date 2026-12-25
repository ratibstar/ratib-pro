<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\Core\TenantContext;
use Rateb\App\Services\ApprovalRequestService;
use Rateb\App\Services\ApprovalWorkflowService;
use RuntimeException;

/**
 * HIS approvals reuse the ERP enterprise approval platform.
 * Requests stay in rateb_eap_requests. This class does not add a second workflow store.
 */
final class HisApprovalService
{
    public const MODULE = 'his';
    public const PAGE_SIZE = 25;

    public function __construct(
        private PDO $erp,
        private PDO $his
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<int>|null $allowedBranchIds
     * @return array{rows:list<array<string, mixed>>, total:int, page:int, pages:int}
     */
    public function list(int $companyId, array $filters, ?array $allowedBranchIds, int $page = 1): array
    {
        $page = max(1, $page);
        [$where, $params] = $this->where($companyId, $filters, $allowedBranchIds);
        $count = $this->erp->prepare('SELECT COUNT(*) FROM rateb_eap_requests WHERE ' . $where);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = ($page - 1) * self::PAGE_SIZE;
        $stmt = $this->erp->prepare(
            'SELECT id, company_id, branch_id, request_no, title, related_type, related_id, workflow_status,
                    requester_user_id, notes, created_at, updated_at
             FROM rateb_eap_requests
             WHERE ' . $where . '
             ORDER BY id DESC
             LIMIT ' . self::PAGE_SIZE . ' OFFSET ' . $offset
        );
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $rows[] = $this->present($row);
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @param list<int>|null $allowedBranchIds
     * @return array<string, mixed>|null
     */
    public function find(int $companyId, int $id, ?array $allowedBranchIds): ?array
    {
        $this->bindTenant($companyId);
        $row = (new ApprovalRequestService())->find($id);
        if (!is_array($row) || (string) ($row['related_module'] ?? '') !== self::MODULE) {
            return null;
        }
        if (!$this->branchVisible($row['branch_id'] ?? null, $allowedBranchIds)) {
            return null;
        }

        return $this->present($row);
    }

    /**
     * @return array{id:int, request_no:string}
     */
    public function submit(
        int $companyId,
        int $userId,
        int $branchId,
        int $orgUnitId,
        string $title,
        string $notes
    ): array {
        $this->bindTenant($companyId);
        $this->assertDepartment($companyId, $branchId, $orgUnitId);
        $title = $this->safeText($title, 190);
        $notes = $this->safeText($notes, 500);
        if ($title === '') {
            throw new RuntimeException('title_required');
        }
        $created = (new ApprovalRequestService())->create([
            'title' => $title,
            'notes' => $notes !== '' ? $notes : null,
            'branch_id' => $branchId,
            'related_module' => self::MODULE,
            'related_type' => 'his_org_unit',
            'related_id' => $orgUnitId,
            'requester_user_id' => $userId,
            'priority' => 'normal',
        ]);
        $workflow = new ApprovalWorkflowService();
        $workflow->transition((int) $created['id'], ApprovalWorkflowService::SUBMITTED, 'his_submit');
        $workflow->transition((int) $created['id'], ApprovalWorkflowService::PENDING, 'his_pending');

        return $created;
    }

    /**
     * @param list<int>|null $allowedBranchIds
     */
    public function act(
        int $companyId,
        int $userId,
        int $id,
        string $action,
        string $reason,
        ?array $allowedBranchIds
    ): array {
        $current = $this->find($companyId, $id, $allowedBranchIds);
        if ($current === null) {
            throw new RuntimeException('approval_denied');
        }
        $reason = $this->safeText($reason, 240);
        $workflow = new ApprovalWorkflowService();
        $status = (string) $current['workflow_status'];
        $requester = (int) ($current['requester_user_id'] ?? 0);

        if ($action === 'approve') {
            if ($status !== ApprovalWorkflowService::PENDING || $requester === $userId) {
                throw new RuntimeException('approval_denied');
            }
            $workflow->transition($id, ApprovalWorkflowService::APPROVED, $reason !== '' ? $reason : 'his_approve');
        } elseif ($action === 'reject') {
            if ($status !== ApprovalWorkflowService::PENDING || $requester === $userId) {
                throw new RuntimeException('approval_denied');
            }
            $workflow->transition($id, ApprovalWorkflowService::REJECTED, $reason !== '' ? $reason : 'his_reject');
        } elseif ($action === 'return') {
            if ($status !== ApprovalWorkflowService::REJECTED) {
                throw new RuntimeException('approval_denied');
            }
            $workflow->transition($id, ApprovalWorkflowService::DRAFT, $reason !== '' ? $reason : 'his_return');
        } elseif ($action === 'resubmit') {
            if ($status !== ApprovalWorkflowService::DRAFT || ($requester !== $userId && $requester > 0 && $userId < 1)) {
                throw new RuntimeException('approval_denied');
            }
            if ($requester !== $userId) {
                throw new RuntimeException('approval_denied');
            }
            $workflow->transition($id, ApprovalWorkflowService::SUBMITTED, 'his_resubmit');
            $workflow->transition($id, ApprovalWorkflowService::PENDING, 'his_pending');
        } else {
            throw new RuntimeException('approval_denied');
        }

        $fresh = $this->find($companyId, $id, $allowedBranchIds);
        if ($fresh === null) {
            throw new RuntimeException('approval_denied');
        }

        return $fresh;
    }

    public static function containsSensitive(string $text): bool
    {
        return preg_match('/patient|diagnos|mrn|password|token|secret|credential|clinical|allerg|chart/i', $text) === 1;
    }

    private function bindTenant(int $companyId): void
    {
        if ($companyId < 1) {
            throw new RuntimeException('company_required');
        }
        TenantContext::setCompanyId($companyId);
        TenantContext::setSuperAdmin(false);
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<int>|null $allowedBranchIds
     * @return array{0:string,1:array<string, mixed>}
     */
    private function where(int $companyId, array $filters, ?array $allowedBranchIds): array
    {
        $where = ['company_id = :cid', 'deleted_at IS NULL', 'related_module = :mod'];
        $params = ['cid' => $companyId, 'mod' => self::MODULE];
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, ApprovalWorkflowService::statuses(), true)) {
            $where[] = 'workflow_status = :st';
            $params['st'] = $status;
        }
        $branchId = (int) ($filters['branch_id'] ?? 0);
        if ($branchId > 0) {
            if ($allowedBranchIds !== null && !in_array($branchId, $allowedBranchIds, true)) {
                $where[] = '1 = 0';
            } else {
                $where[] = 'branch_id = :bid';
                $params['bid'] = $branchId;
            }
        } elseif ($allowedBranchIds !== null) {
            if ($allowedBranchIds === []) {
                $where[] = '1 = 0';
            } else {
                $parts = [];
                foreach (array_values($allowedBranchIds) as $i => $allowed) {
                    $key = 'ab' . $i;
                    $parts[] = ':' . $key;
                    $params[$key] = $allowed;
                }
                $where[] = 'branch_id IN (' . implode(',', $parts) . ')';
            }
        }
        $unitId = (int) ($filters['org_unit_id'] ?? 0);
        if ($unitId > 0) {
            $where[] = 'related_type = \'his_org_unit\' AND related_id = :uid';
            $params['uid'] = $unitId;
        }

        return [implode(' AND ', $where), $params];
    }

    /** @param list<int>|null $allowedBranchIds */
    private function branchVisible(mixed $branchId, ?array $allowedBranchIds): bool
    {
        if ($allowedBranchIds === null) {
            return true;
        }
        $branch = $branchId !== null && $branchId !== '' ? (int) $branchId : 0;

        return $branch > 0 && in_array($branch, $allowedBranchIds, true);
    }

    private function assertDepartment(int $companyId, int $branchId, int $orgUnitId): void
    {
        if ($branchId < 1 || $orgUnitId < 1) {
            throw new RuntimeException('department_required');
        }
        $stmt = $this->his->prepare(
            "SELECT id FROM his_org_units
             WHERE id = :id AND company_id = :cid AND branch_id = :bid
               AND unit_type = 'department' AND status = 'active'
             LIMIT 1"
        );
        $stmt->execute(['id' => $orgUnitId, 'cid' => $companyId, 'bid' => $branchId]);
        if (!(int) $stmt->fetchColumn()) {
            throw new RuntimeException('department_denied');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $title = (string) ($row['title'] ?? '');
        $notes = (string) ($row['notes'] ?? '');
        $withheld = self::containsSensitive($title) || self::containsSensitive($notes);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'company_id' => (int) ($row['company_id'] ?? 0),
            'branch_id' => isset($row['branch_id']) && $row['branch_id'] !== null ? (int) $row['branch_id'] : null,
            'request_no' => (string) ($row['request_no'] ?? ''),
            'title' => $withheld ? '' : $title,
            'notes' => $withheld ? '' : $notes,
            'withheld' => $withheld,
            'org_unit_id' => (string) ($row['related_type'] ?? '') === 'his_org_unit' ? (int) ($row['related_id'] ?? 0) : null,
            'workflow_status' => (string) ($row['workflow_status'] ?? ''),
            'requester_user_id' => isset($row['requester_user_id']) && $row['requester_user_id'] !== null ? (int) $row['requester_user_id'] : null,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    private function safeText(string $text, int $max): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (self::containsSensitive($text)) {
            throw new RuntimeException('sensitive_text');
        }

        return mb_substr($text, 0, $max);
    }
}
