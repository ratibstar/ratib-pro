<?php
declare(strict_types=1);

use Rateb\App\Controllers\Company\HisApprovalController;
use Rateb\App\Controllers\Company\HisAuditController;
use Rateb\App\Controllers\Company\HisController;
use Rateb\App\Controllers\Company\HisDocumentController;
use Rateb\App\Controllers\Company\HisEncounterController;
use Rateb\App\Controllers\Company\HisFacilityController;
use Rateb\App\Controllers\Company\HisCostCenterMappingController;
use Rateb\App\Controllers\Company\HisMasterDataController;
use Rateb\App\Controllers\Company\HisNotificationController;
use Rateb\App\Controllers\Company\HisPatientController;
use Rateb\App\Controllers\Company\HisPractitionerController;
use Rateb\App\Controllers\Company\HisChargeCaptureController;
use Rateb\App\Controllers\Company\HisPriceListController;
use Rateb\App\Controllers\Company\HisServiceCatalogController;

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

foreach ([$app('his'), '/admin/his', '/admin/ops/his'] as $hisBase) {
    $router->post($hisBase . '/facility/department', [HisFacilityController::class, 'storeDepartment'], $hisMw);
    $router->post($hisBase . '/facility/location', [HisFacilityController::class, 'storeLocation'], $hisMw);
    $router->post($hisBase . '/facility/status', [HisFacilityController::class, 'updateStatus'], $hisMw);
    $router->post($hisBase . '/facility/assign', [HisFacilityController::class, 'assignUser'], $hisMw);
    $router->post($hisBase . '/facility/assign/update', [HisFacilityController::class, 'updateAssignment'], $hisMw);
    $router->post($hisBase . '/facility/assign/revoke', [HisFacilityController::class, 'revokeAssignment'], $hisMw);
    $router->post($hisBase . '/facility/location/update', [HisFacilityController::class, 'updateLocation'], $hisMw);
    $router->post($hisBase . '/documents/upload', [HisDocumentController::class, 'upload'], $hisMw);
    $router->post($hisBase . '/documents/status', [HisDocumentController::class, 'updateStatus'], $hisMw);
    $router->get($hisBase . '/documents/{id}/file', [HisDocumentController::class, 'file'], $hisMw);
    $router->post($hisBase . '/notifications/read', [HisNotificationController::class, 'markRead'], $hisMw);
    $router->post($hisBase . '/notifications/read-all', [HisNotificationController::class, 'markAllRead'], $hisMw);
    $router->post($hisBase . '/audit/verify', [HisAuditController::class, 'verify'], $hisMw);
    $router->post($hisBase . '/approvals/act', [HisApprovalController::class, 'act'], $hisMw);
    $router->post($hisBase . '/master-data/save', [HisMasterDataController::class, 'save'], $hisMw);
    $router->post($hisBase . '/master-data/status', [HisMasterDataController::class, 'status'], $hisMw);
    $router->get($hisBase . '/cost-center-mapping/units', [HisCostCenterMappingController::class, 'units'], $hisMw);
    $router->post($hisBase . '/cost-center-mapping/save', [HisCostCenterMappingController::class, 'save'], $hisMw);
    $router->post($hisBase . '/cost-center-mapping/status', [HisCostCenterMappingController::class, 'status'], $hisMw);
    $router->post($hisBase . '/practitioners/save', [HisPractitionerController::class, 'save'], $hisMw);
    $router->post($hisBase . '/practitioners/status', [HisPractitionerController::class, 'status'], $hisMw);
    $router->post($hisBase . '/practitioners/assign-facility', [HisPractitionerController::class, 'assignFacility'], $hisMw);
    $router->post($hisBase . '/practitioners/revoke-facility', [HisPractitionerController::class, 'revokeFacility'], $hisMw);
    $router->post($hisBase . '/practitioners/assign-unit', [HisPractitionerController::class, 'assignUnit'], $hisMw);
    $router->post($hisBase . '/practitioners/revoke-unit', [HisPractitionerController::class, 'revokeUnit'], $hisMw);
    $router->post($hisBase . '/service-catalog/save', [HisServiceCatalogController::class, 'save'], $hisMw);
    $router->post($hisBase . '/service-catalog/status', [HisServiceCatalogController::class, 'status'], $hisMw);
    $router->post($hisBase . '/price-list/save', [HisPriceListController::class, 'save'], $hisMw);
    $router->post($hisBase . '/price-list/status', [HisPriceListController::class, 'status'], $hisMw);
    $router->post($hisBase . '/patients/save', [HisPatientController::class, 'save'], $hisMw);
    $router->post($hisBase . '/patients/status', [HisPatientController::class, 'status'], $hisMw);
    $router->post($hisBase . '/encounters/save', [HisEncounterController::class, 'save'], $hisMw);
    $router->post($hisBase . '/encounters/status', [HisEncounterController::class, 'status'], $hisMw);
    $router->post($hisBase . '/charge-capture/save', [HisChargeCaptureController::class, 'save'], $hisMw);
}
