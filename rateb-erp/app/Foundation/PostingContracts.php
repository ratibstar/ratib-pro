<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/**
 * Phase 4 defines ERP/HIS posting contracts only.
 * Implementations belong to Phase 5 and Phase 6.
 */
interface ChargePostingContract
{
    /**
     * @param array<string, mixed> $billingDocument
     * @return array{invoice_id:int,status:string}
     */
    public function postCharge(array $billingDocument, string $idempotencyKey): array;
}

interface StockIssueContract
{
    /**
     * @param array<string, mixed> $issue
     * @return array{movement_id:int,status:string}
     */
    public function issueStock(array $issue, string $idempotencyKey): array;
}

interface PractitionerLookupContract
{
    /** @return array<string, mixed>|null */
    public function findPractitioner(int $userId, int $companyId): ?array;
}

interface FacilityContextContract
{
    /** @return array{company_id:int,branch_id:int,department_id:?int} */
    public function currentScope(): array;
}
