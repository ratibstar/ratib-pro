<?php
declare(strict_types=1);

namespace Rateb\App\Controllers\Company;

use Rateb\App\Core\Controller;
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

        $this->view('his/module', [
            'title' => __('his_nav'),
            'module' => $module,
            'probe' => HisDatabase::probe(),
            'clinicalOpen' => HisAccess::clinicalOpen(),
        ], 'main');
    }
}
