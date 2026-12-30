<?php
declare(strict_types=1);

/**
 * Catalog migrate entrypoint checks. These requests must not run migrations.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$failed = 0;
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$assert(is_file($root . '/public/run-migrations.php'), 'deploy migrate entrypoint exists');
$index = (string) file_get_contents($root . '/public/index.php');
$assert(str_contains($index, 'catalog_unavailable'), 'catalog boot failure returns a JSON error');
$assert(str_contains($index, "requestPath === '/admin/system/run-migrations'"), 'migrate route checks the token before opening the catalog database');

$entrypoint = (string) file_get_contents($root . '/public/run-migrations.php');
$assert(str_contains($entrypoint, 'requestTokenAccepted'), 'standalone migrate entrypoint checks the token first');
$assert(!str_contains($entrypoint, 'runAll('), 'standalone migrate entrypoint does not bypass the token gate');

$deploy = (string) file_get_contents(dirname($root) . '/.github/workflows/deploy.yml');
$assert(str_contains($deploy, '/rateb-platform-catalog/public/run-migrations.php'), 'deploy workflow still names the catalog migrate entrypoint');
$assert(str_contains($deploy, 'This deploy must not run catalog seed or catalog database migrations.'), 'deploy workflow keeps catalog seed paused');
$purge = (string) file_get_contents(dirname($root) . '/scripts/github-cpanel-fileman-deploy-core.py');
$assert(!str_contains($purge, '"rateb-platform-catalog/public/run-migrations.php"'), 'deploy integrity does not purge the tracked catalog migrate entrypoint');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
