<?php
declare(strict_types=1);

/*
 * Test-only router for PHP's built-in web server, used by
 * tests/integration/campaign-approval-billing-mysql.php to call the REAL endpoints over HTTP.
 * Never deployed. It only answers when started by that test (RATEB_AB_HTTP_TEST=1) under
 * `php -S`; every other request is served by the real application file.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if ($path === '/__ab_test_session') {
    if (getenv('RATEB_AB_HTTP_TEST') !== '1') {
        http_response_code(404);
        exit;
    }
    require __DIR__ . '/../../config/session.php';
    require_once __DIR__ . '/../../config/guard.php';
    $_SESSION['user_id'] = (int) ($_GET['uid'] ?? 0);
    header('Content-Type: text/plain; charset=utf-8');
    echo csrf_token();
    exit;
}

return false;
