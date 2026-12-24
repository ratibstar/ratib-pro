<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/** A sensitive audit write failed. The audited operation must not proceed. */
final class HisAuditFailure extends \RuntimeException
{
}
