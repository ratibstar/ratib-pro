<?php
declare(strict_types=1);

/**
 * Legacy campaign ready endpoint — delegates to atomic campaign approval & financial
 * settlement so marking a campaign ready can NEVER bypass point deduction or operational
 * ledger posting.
 */
require __DIR__ . '/approve.php';
