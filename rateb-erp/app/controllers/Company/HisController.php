<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\Core\Database;
use Rateb\App\Foundation\HisAuditFailure;
use Rateb\App\Foundation\HisAuthorizationService;
use Rateb\App\Foundation\HisCostCenterMappingAccess;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\Foundation\HisOrganizationAccess;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\FacilityWorkspaceCatalog;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisModuleCatalog;

final class HisController extends Controller
{
    /** Modules whose page view is a sensitive event and must be audited before rendering. */
    private const AUDITED_MODULES = ['audit'];

    public function index(): void
    {
        if (!HisAccess::canOpenShell()) {
            $this->notFound();
            return;
        }

        $workspace = FacilityWorkspaceCatalog::resolve();
        if (isset($workspace['cards']) && is_array($workspace['cards'])) {
            $workspace['cards'] = array_values(array_filter(
                $workspace['cards'],
                static function (array $card): bool {
                    $href = (string) ($card['href'] ?? '');

                    return !str_starts_with($href, 'his/') || HisAccess::canOpenModule(substr($href, 4));
                }
            ));
        }

        $unread = 0;
        if (!HisAccess::platformAdminShell()) {
            $ctx = HisAccess::context();
            if ($ctx !== null) {
                try {
                    $unread = HisNotificationService::forRuntime()->unreadCount(
                        $ctx['user_id'],
                        $ctx['company_id'],
                        $ctx['branch_id'],
                        static function (int $branchId) use ($ctx): bool {
                            if ($ctx['branch_id'] !== null && $ctx['branch_id'] !== $branchId) {
                                return false;
                            }
                            try {
                                return HisAuthorizationService::forRuntime()->canAccessFacility(
                                    $ctx['user_id'],
                                    $ctx['company_id'],
                                    $branchId
                                );
                            } catch (\Throwable) {
                                return false;
                            }
                        }
                    );
                } catch (\Throwable) {
                    $unread = 0;
                }
            }
        }

        $this->view('his/index', [
            'title' => __('his_nav'),
            'unread' => $unread,
            'probe' => HisDatabase::probe(),
            'phases' => HisModuleCatalog::phases(),
            'modules' => array_values(array_filter(
                HisModuleCatalog::modules(),
                static fn (array $module): bool => HisAccess::canOpenModule((string) $module['slug'])
            )),
            'reuse' => HisModuleCatalog::erpReuse(),
            'clinicalOpen' => HisAccess::clinicalOpen(),
            'canSeeTechnical' => self::canSeeTechnicalDetails(),
            'workspace' => $workspace,
            'workspaceLayouts' => FacilityWorkspaceCatalog::layoutIndex(),
        ], 'main');
    }

    public function module(string $slug): void
    {
        $module = HisModuleCatalog::module($slug);
        if ($module === null || (!HisAccess::canOpenModule($slug) && !$this->platformAdministrationModule($slug))) {
            $this->notFound();
            return;
        }
        if ($slug === 'foundation') {
            $this->foundation();
            return;
        }
        if ($slug === 'facility') {
            (new HisFacilityController())->show();
            return;
        }
        if ($slug === 'documents') {
            (new HisDocumentController())->show();
            return;
        }
        if ($slug === 'notifications') {
            (new HisNotificationController())->show();
            return;
        }
        if ($slug === 'audit') {
            (new HisAuditController())->show();
            return;
        }
        if ($slug === 'approvals') {
            (new HisApprovalController())->show();
            return;
        }
        if ($slug === 'master-data') {
            (new HisMasterDataController())->show();
            return;
        }
        if ($slug === 'cost-center-mapping') {
            (new HisCostCenterMappingController())->show();
            return;
        }
        if ($slug === 'practitioners') {
            (new HisPractitionerController())->show();
            return;
        }
        if ($slug === 'workforce') {
            (new HisWorkforceController())->show();
            return;
        }
        if ($slug === 'service-catalog') {
            (new HisServiceCatalogController())->show();
            return;
        }
        if ($slug === 'price-list') {
            (new HisPriceListController())->show();
            return;
        }
        if ($slug === 'inventory') {
            (new HisInventoryController())->show();
            return;
        }
        if ($slug === 'patients') {
            (new HisPatientController())->show();
            return;
        }
        if ($slug === 'encounters') {
            (new HisEncounterController())->show();
            return;
        }
        if ($slug === 'charge-capture') {
            (new HisChargeCaptureController())->show();
            return;
        }

        if (in_array($slug, self::AUDITED_MODULES, true)
            && !(HisAccess::platformAdminShell() && HisAccess::context() === null)
            && !self::auditModuleView($slug)
        ) {
            http_response_code(503);
            header('Content-Type: text/plain; charset=UTF-8');
            echo __('his_audit_unavailable');
            return;
        }

        $locale = function_exists('rateb_locale') ? strtolower((string) rateb_locale()) : 'ar';
        $moduleTitle = str_starts_with($locale, 'ar')
            ? (string) ($module['title_ar'] ?? __('his_nav'))
            : (string) ($module['title_en'] ?? __('his_nav'));

        $this->view('his/module', [
            'title' => $moduleTitle,
            'module' => $module,
            'probe' => HisDatabase::probe(),
            'clinicalOpen' => HisAccess::clinicalOpen(),
            'canSeeTechnical' => self::canSeeTechnicalDetails(),
        ], 'main');
    }

    /**
     * Shared foundation landing. Lists administration screens and the permission
     * each one needs. This page does not grant clinical or patient-record access.
     */
    private function foundation(): void
    {
        $screens = [];
        foreach ([
            'facility' => 'his_nav_facility',
            'documents' => 'his_nav_documents',
            'approvals' => 'his_nav_approvals',
            'master-data' => 'his_nav_master_data',
            'audit' => 'his_nav_audit',
            'practitioners' => 'his_nav_practitioners',
            'workforce' => 'his_nav_workforce',
            'cost-center-mapping' => 'his_nav_cost_center_mapping',
        ] as $slug => $label) {
            if (!HisAccess::canOpenModule($slug) && !$this->platformAdministrationModule($slug)) {
                continue;
            }
            $screens[] = [
                'slug' => $slug,
                'label' => $label,
                'href' => 'his/' . $slug,
                'permission' => HisModuleCatalog::permissionFor($slug),
            ];
        }

        $this->view('his/foundation', [
            'title' => __('his_nav_foundation'),
            'screens' => $screens,
            'platform' => HisAccess::platformAdminShell() && HisAccess::context() === null,
            'clinicalOpen' => HisAccess::clinicalOpen(),
        ], 'main');
    }

    /** Fails closed: the page is not rendered unless the audit entry commits. */
    private static function auditModuleView(string $slug): bool
    {
        $ctx = HisAccess::context();
        if ($ctx === null) {
            return false;
        }
        try {
            SensitiveAuditService::forHis()->append(
                $ctx['company_id'],
                $ctx['user_id'],
                'his_module_view',
                'his_module',
                $slug,
                $ctx['branch_id'],
                'sensitive',
                null,
                isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : null,
                isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : null
            );
        } catch (HisAuditFailure) {
            return false;
        }

        return true;
    }

    /**
     * Platform Super Admin may open company-scoped administration screens.
     * This is not a tenant HIS grant and does not open clinical charts.
     */
    private function platformAdministrationModule(string $slug): bool
    {
        $modules = ['facility', 'cost-center-mapping', 'documents', 'approvals', 'master-data', 'audit', 'service-catalog', 'price-list', 'inventory', 'patients', 'encounters'];
        if (!in_array($slug, $modules, true) || HisAccess::disabledByOperator()) {
            return false;
        }
        try {
            $erp = Database::connection();
            if ($slug === 'cost-center-mapping') {
                return (new HisCostCenterMappingAccess($erp))->isPlatformSuperAdmin();
            }

            return (new HisOrganizationAccess($erp))->isPlatformSuperAdmin();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function canSeeTechnicalDetails(): bool
    {
        if (function_exists('rateb_is_super_admin') && rateb_is_super_admin()) {
            return true;
        }

        return function_exists('rateb_can') && rateb_can('settings.manage');
    }
}
