<?php

declare(strict_types=1);

use Rateb\PlatformCatalog\Application\CatalogServiceProvider;
use Rateb\PlatformCatalog\Core\Bootstrap;
use Rateb\PlatformCatalog\Core\Container;
use Rateb\PlatformCatalog\Core\Response;
use Rateb\PlatformCatalog\Core\Router;
use Rateb\PlatformCatalog\Http\Controllers\Admin\MigrateController;
use Rateb\PlatformCatalog\Http\Middleware\CorrelationIdMiddleware;
use Rateb\PlatformCatalog\Http\Middleware\IdempotencyMiddleware;
use Rateb\PlatformCatalog\Http\Middleware\RateLimitMiddleware;
use Rateb\PlatformCatalog\Support\Request;

$root = realpath(dirname(__DIR__));
if ($root === false) {
    http_response_code(500);
    exit('Invalid catalog root');
}

require_once $root . '/app/Core/Bootstrap.php';

Bootstrap::init($root);

$requestPath = Request::resolvePath();
if ($requestPath === '/admin/system/run-migrations' && !(new MigrateController())->requestTokenAccepted()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

$container = new Container();
try {
    CatalogServiceProvider::register($container);
} catch (Throwable $e) {
    error_log('Platform catalog boot failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'catalog_unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}

$router = new Router();
$router->setContainer($container);

$correlationId = $container->get(CorrelationIdMiddleware::class);
$rateLimit = $container->get(RateLimitMiddleware::class);
$idempotency = $container->get(IdempotencyMiddleware::class);

$router->addMiddleware(static function (string $method, string $path) use ($correlationId): bool {
    return $correlationId->handle($method, $path);
});
$router->addMiddleware(static function (string $method, string $path) use ($rateLimit): bool {
    return $rateLimit->handle($method, $path);
});
$router->addMiddleware(static function (string $method, string $path) use ($idempotency): bool {
    Response::resetBeforeExit();

    return $idempotency->handle($method, $path);
});

require $root . '/routes/web.php';
require $root . '/routes/api.php';

$isAdminUi = $requestPath === '/' || str_starts_with($requestPath, '/admin');
if ($isAdminUi && !catalog_admin_host_allowed()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Platform catalog admin is available on rateb.sa only.');
}

$router->dispatch(Request::method(), $requestPath);
