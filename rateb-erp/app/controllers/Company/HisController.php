<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
use Rateb\App\His\FacilityWorkspaceCatalog;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisModuleCatalog;

final class HisController extends Controller
{
    public function index(): void
    {
        if (!HisAccess::canOpenShell()) {
            $this->notFound();
            return;
        }

        $this->view('his/index', [
            'title' => __('his_nav'),
            'probe' => HisDatabase::probe(),
            'phases' => HisModuleCatalog::phases(),
            'modules' => HisModuleCatalog::modules(),
            'reuse' => HisModuleCatalog::erpReuse(),
            'clinicalOpen' => HisAccess::clinicalOpen(),
            'canSeeTechnical' => self::canSeeTechnicalDetails(),
            'workspace' => FacilityWorkspaceCatalog::resolve(),
            'workspaceLayouts' => FacilityWorkspaceCatalog::layoutIndex(),
        ], 'main');
    }

    public function module(string $slug): void
    {
        if (!HisAccess::canOpenShell()) {
            $this->notFound();
            return;
        }

        $module = HisModuleCatalog::module($slug);
        if ($module === null) {
            $this->notFound();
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

    private static function canSeeTechnicalDetails(): bool
    {
        if (function_exists('rateb_is_super_admin') && rateb_is_super_admin()) {
            return true;
        }

        return function_exists('rateb_can') && rateb_can('settings.manage');
    }
}
