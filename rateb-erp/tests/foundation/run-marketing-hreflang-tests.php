<?php
declare(strict_types=1);

/**
 * Marketing hreflang must be a single absolute URL.
 * rateb_url() already includes the site origin.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$_SERVER['HTTP_HOST'] = 'rateb.sa';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_URI'] = '/';
require $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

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

$site = rateb_url('site');
$assert($site === 'https://rateb.sa/', 'rateb_url(site) is one absolute home URL');
$assert(!str_contains($site, 'https://rateb.sahttps://'), 'rateb_url does not double the origin');

foreach (['marketing.php', 'marketing-careers.php', 'marketing-portals.php'] as $layout) {
    $source = (string) file_get_contents($root . '/views/layouts/' . $layout);
    $assert(!str_contains($source, '$hrefOrigin . rateb_url'), "{$layout} does not prefix rateb_url with the origin again");
    $assert(str_contains($source, '$hrefCanonical = rateb_url($hrefPath);'), "{$layout} uses the absolute public URL for hreflang");
    $assert(str_contains($source, "rateb_url('site')"), "{$layout} uses the absolute site URL for x-default");
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
