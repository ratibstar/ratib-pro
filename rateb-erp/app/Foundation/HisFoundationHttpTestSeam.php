<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use PDO;
use Rateb\App\Core\Database;
use Rateb\App\His\HisDatabase;
use RuntimeException;

/**
 * Local HTTP tests only. Production never sets RATEB_HIS_PLATFORM_SCOPE_HTTP_TEST.
 */
trait HisFoundationHttpTestSeam
{
    private static ?PDO $testHis = null;

    private static bool $httpTest = false;

    public static function enableHttpTestSeam(PDO $his): void
    {
        if (!self::httpTestSeamAllowed()) {
            throw new RuntimeException('platform scope test seam disabled');
        }
        self::$testHis = $his;
        self::$httpTest = true;
    }

    protected function erp(): PDO
    {
        return Database::connection();
    }

    protected function his(): PDO
    {
        if (self::$testHis instanceof PDO && self::httpTestSeamAllowed()) {
            return self::$testHis;
        }

        return HisDatabase::connection();
    }

    protected function pageLayout(): ?string
    {
        return self::$httpTest && self::httpTestSeamAllowed() ? null : 'main';
    }

    protected function notFound(): void
    {
        if (self::$httpTest && self::httpTestSeamAllowed()) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Not found';
            exit;
        }
        parent::notFound();
    }

    private static function httpTestSeamAllowed(): bool
    {
        if (getenv('RATEB_HIS_PLATFORM_SCOPE_HTTP_TEST') !== '1') {
            return false;
        }
        if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
            return false;
        }
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

        return $remote === '' || in_array($remote, ['127.0.0.1', '::1'], true);
    }
}
