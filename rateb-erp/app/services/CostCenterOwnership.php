<?php
declare(strict_types=1);

namespace Rateb\App\Services;

use PDO;

/**
 * A cost center belongs to one company and, optionally, one of that company's branches.
 * A branch from another company must never be stamped on a new cost center.
 */
final class CostCenterOwnership
{
    /** Returns the candidate when it is an active branch of the company, else the company's default branch, else 0. */
    public static function branchForCompany(PDO $erp, int $companyId, int $candidateBranchId): int
    {
        if ($companyId < 1) {
            return 0;
        }
        if ($candidateBranchId > 0) {
            $stmt = $erp->prepare(
                "SELECT id FROM rateb_branches WHERE id = :bid AND company_id = :cid AND status = 'active' LIMIT 1"
            );
            $stmt->execute(['bid' => $candidateBranchId, 'cid' => $companyId]);
            if ((int) $stmt->fetchColumn() === $candidateBranchId) {
                return $candidateBranchId;
            }
        }
        $hasMain = (int) $erp->query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_branches' AND COLUMN_NAME = 'is_main'"
        )->fetchColumn() > 0;
        $stmt = $erp->prepare(
            "SELECT id FROM rateb_branches WHERE company_id = :cid AND status = 'active' ORDER BY "
            . ($hasMain ? 'is_main DESC, id ASC' : 'id ASC') . ' LIMIT 1'
        );
        $stmt->execute(['cid' => $companyId]);

        return (int) ($stmt->fetchColumn() ?: 0);
    }
}
