<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Commits a HIS data change and its sensitive audit row in one HIS transaction.
 * ERP is never enlisted. A failed audit rolls the data change back.
 */
final class HisAuditedMutation
{
    /**
     * @template T
     * @param callable(): T $write
     * @param callable(T): void $audit
     * @return T
     */
    public static function run(PDO $his, callable $write, callable $audit): mixed
    {
        if ($his->inTransaction()) {
            throw new RuntimeException('unavailable');
        }
        $his->beginTransaction();
        try {
            $result = $write();
            $audit($result);
            $his->commit();

            return $result;
        } catch (Throwable $e) {
            if ($his->inTransaction()) {
                try {
                    $his->rollBack();
                } catch (Throwable) {
                }
            }
            throw $e;
        }
    }
}
