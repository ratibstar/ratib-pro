<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/** Supplies the HIS permission slugs a user holds inside one tenant. */
interface HisPermissionSource
{
    /** @return list<string> */
    public function slugsFor(int $userId, int $companyId): array;
}
