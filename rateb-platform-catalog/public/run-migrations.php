<?php

declare(strict_types=1);

use Rateb\PlatformCatalog\Application\CatalogServiceProvider;
use Rateb\PlatformCatalog\Core\Bootstrap;
use Rateb\PlatformCatalog\Core\Container;
use Rateb\PlatformCatalog\Http\Controllers\Admin\MigrateController;

/**
 * Deploy entrypoint for catalog migrations.
 * The token is checked before the catalog database is opened, so a missing
 * token returns 403 even when the catalog process cannot boot.
 * This script does not run unless the deploy token matches.
 */

$root = realpath(dirname(__DIR__));
if ($root === false) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'catalog_unavailable'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once $root . '/app/Core/Bootstrap.php';
Bootstrap::initMinimal($root);

$controller = new MigrateController();
if (!$controller->requestTokenAccepted()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $container = new Container();
    CatalogServiceProvider::register($container);
    $controller->run();
} catch (Throwable $e) {
    error_log('Platform catalog migrate boot failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'catalog_unavailable'], JSON_UNESCAPED_UNICODE);
}
