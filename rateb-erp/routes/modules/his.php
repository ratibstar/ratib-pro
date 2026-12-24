<?php
declare(strict_types=1);

use Rateb\App\Controllers\Company\HisController;

require_once RATEB_ROOT . '/routes/middleware-helpers.php';

/** @var Rateb\App\Core\Router $router */

$app = static fn (string $sub): string => '/' . rateb_app_route($sub);
$hisMw = rateb_erp_mw();

$router->get($app('his'), [HisController::class, 'index'], $hisMw);
$router->get($app('his/{slug}'), [HisController::class, 'module'], $hisMw);
$router->get('/admin/his', [HisController::class, 'index'], $hisMw);
$router->get('/admin/his/{slug}', [HisController::class, 'module'], $hisMw);
$router->get('/admin/ops/his', [HisController::class, 'index'], $hisMw);
$router->get('/admin/ops/his/{slug}', [HisController::class, 'module'], $hisMw);
