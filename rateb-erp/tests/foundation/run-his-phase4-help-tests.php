<?php
declare(strict_types=1);

/**
 * Phase 4 Help Center, assistant, and Chat Board coverage.
 * File-backed checks only. No production host, no production database, no migration.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$repo = dirname($root);

foreach (['RATEB_ENV', 'APP_ENV'] as $envKey) {
    if (strtolower((string) getenv($envKey)) === 'production') {
        fwrite(STDERR, "Refusing to run: {$envKey}=production\n");
        exit(2);
    }
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\His\HisAccess;
use Rateb\App\Services\Help\HelpAssistantService;
use Rateb\App\Services\Help\HelpContentBuilder;
use Rateb\App\Services\Help\HelpContextService;

$failed = 0;
$passed = 0;
$check = static function (string $label, bool $ok) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$articles = [];
foreach (HelpContentBuilder::articles() as $row) {
    $articles[(string) ($row['slug'] ?? '')] = $row;
}

$foundation = $articles['his-shared-foundation'] ?? null;
$notifications = $articles['his-notifications'] ?? null;
$roles = $articles['his-healthcare-roles'] ?? null;
$check('help center publishes the shared foundation guide', is_array($foundation) && str_contains((string) ($foundation['sections']['what']['en'] ?? ''), 'Shared foundation'));
$check('shared foundation guide keeps clinical charts closed', is_array($foundation) && str_contains((string) ($foundation['sections']['what']['en'] ?? ''), 'Clinical charts stay closed'));
$check('help center publishes the healthcare notification guide', is_array($notifications) && str_contains((string) ($notifications['sections']['what']['en'] ?? ''), 'personal inbox'));
$check('notification guide does not open a patient chart', is_array($notifications) && str_contains((string) ($notifications['sections']['what']['en'] ?? ''), 'does not open a patient chart'));
$check('help center publishes healthcare role boundaries', is_array($roles) && str_contains((string) ($roles['sections']['what']['en'] ?? ''), 'ten templates'));
$check('role guide keeps chart permissions closed in this phase', is_array($roles) && str_contains((string) ($roles['sections']['what']['en'] ?? ''), 'do not open a chart in this phase'));

$faqIds = [];
foreach (HelpContentBuilder::faqs() as $faq) {
    $faqIds[] = (string) ($faq['id'] ?? '');
}
$check('help center FAQ covers notifications and healthcare roles', in_array('faq-his-notifications', $faqIds, true) && in_array('faq-his-healthcare-roles', $faqIds, true));
$check('help center FAQ covers specialized unit types', in_array('faq-his-unit-types', $faqIds, true));
$context = new HelpContextService();
$check('HIS notification and approval routes stay on the healthcare help module', $context->resolveModuleSlug('admin/his/notifications') === 'his' && $context->resolveModuleSlug('admin/his/approvals') === 'his');
$check('ERP notification routes stay on the ERP notification help module', $context->resolveModuleSlug('admin/notifications') === 'notifications');

$_SESSION = [];
$assistant = new HelpAssistantService();
$foundationAnswer = $assistant->ask('How do I open healthcare shared foundation?', ['locale' => 'en', 'route' => 'admin/his/foundation']);
$check('intelligent assistant answers shared foundation from the help center', ($foundationAnswer['has_answer'] ?? false) === true && (string) (($foundationAnswer['article']['slug'] ?? '')) === 'his-shared-foundation');
$notificationAnswer = $assistant->ask('Where do I see healthcare system notifications?', ['locale' => 'en', 'route' => 'admin/his/notifications']);
$check('intelligent assistant answers healthcare notifications from the help center', ($notificationAnswer['has_answer'] ?? false) === true && (string) (($notificationAnswer['article']['slug'] ?? '')) === 'his-notifications');
$roleAnswer = $assistant->ask('What is the difference between HIS foundation administration and audit view?', ['locale' => 'en', 'route' => 'admin/his']);
$check('intelligent assistant answers healthcare role boundaries from the help center', ($roleAnswer['has_answer'] ?? false) === true && (string) (($roleAnswer['article']['slug'] ?? '')) === 'his-healthcare-roles');
$boot = $assistant->bootstrap(['locale' => 'en', 'route' => 'admin/his']);
$quick = is_array($boot['quick'] ?? null) ? $boot['quick'] : [];
$check('intelligent assistant welcome mentions shared foundation and closed charts', str_contains((string) ($boot['welcome'] ?? ''), 'shared foundation') && str_contains((string) ($boot['welcome'] ?? ''), 'do not open patient charts'));
$check('intelligent assistant quick chips include foundation and notifications', in_array('How do I open healthcare shared foundation?', $quick, true) && in_array('Where do I see healthcare system notifications?', $quick, true));

$chat = (string) file_get_contents($repo . '/js/help-center/help-center-builtin-content.js');
$widget = (string) file_get_contents($repo . '/js/chat-widget.js');
$seed = (string) file_get_contents($repo . '/api/help-center/seed-tutorial-content.php');
$agent = (string) file_get_contents($root . '/config/agent.php');
$check('chat board builtin guides cover shared foundation, notifications, and roles', str_contains($chat, 'builtin-healthcare-practitioners-5') && str_contains($chat, 'Healthcare shared foundation in RATEB ERP') && str_contains($chat, 'builtin-healthcare-practitioners-6') && str_contains($chat, 'Healthcare system notifications in RATEB ERP') && str_contains($chat, 'builtin-healthcare-practitioners-7') && str_contains($chat, 'Healthcare roles and permission boundaries'));
$check('chat board topics open the new Phase 4 guides', str_contains($widget, "id: 'his_shared_foundation'") && str_contains($widget, "id: 'his_notifications'") && str_contains($widget, "id: 'his_healthcare_roles'"));
$check('help center seed includes the new Phase 4 guides', str_contains($seed, 'healthcare-his-shared-foundation') && str_contains($seed, 'healthcare-his-notifications') && str_contains($seed, 'healthcare-his-roles'));
$check('RATEB AI instructions describe shared foundation, notifications, and roles without opening charts', str_contains($agent, 'Shared foundation lists the administrative healthcare screens') && str_contains($agent, 'Healthcare notifications are a personal inbox') && str_contains($agent, 'Clinical chart permissions do not open a chart in this phase') && str_contains($agent, 'Do not open or describe patient charts'));
$mapping = $articles['his-cost-center-mapping'] ?? null;
$mappingWhat = (string) ($mapping['sections']['what']['en'] ?? '');
$check('help center publishes the cost center mapping guide for specialized units', is_array($mapping) && str_contains($mappingWhat, 'All nine unit types') && str_contains($mappingWhat, 'laboratory') && str_contains($mappingWhat, 'radiology') && str_contains($mappingWhat, 'accounting manage permission'));
$check('help center FAQ covers cost center mapping', in_array('faq-his-cost-center-mapping', $faqIds, true));
foreach (['admin/ops/his/cost-center-mapping', 'admin/ops/accounting/cost-center-mapping', 'accounting/cost-center-mapping'] as $mappingRoute) {
    $mappingContext = $context->forRoute($mappingRoute);
    $check("{$mappingRoute} suggests the cost center mapping guide first", $context->resolveModuleSlug($mappingRoute) === 'his' && (string) ($mappingContext['suggestions'][0]['slug'] ?? '') === 'his-cost-center-mapping');
}
$mappingQuestion = 'How do I map a healthcare unit to a cost center?';
$mappingAnswer = $assistant->ask($mappingQuestion, ['locale' => 'en', 'route' => 'admin/ops/accounting/cost-center-mapping']);
$check('intelligent assistant answers cost center mapping in English', ($mappingAnswer['has_answer'] ?? false) === true && (string) ($mappingAnswer['article']['slug'] ?? '') === 'his-cost-center-mapping' && in_array($mappingQuestion, $quick, true));
$mappingQuestionAr = 'كيف أربط وحدة صحية بمركز تكلفة؟';
$mappingAnswerAr = $assistant->ask($mappingQuestionAr, ['locale' => 'ar', 'route' => 'admin/ops/his/cost-center-mapping']);
$bootAr = $assistant->bootstrap(['locale' => 'ar', 'route' => 'admin/ops/his/cost-center-mapping']);
$check('intelligent assistant answers cost center mapping in Arabic', ($mappingAnswerAr['has_answer'] ?? false) === true && (string) ($mappingAnswerAr['article']['slug'] ?? '') === 'his-cost-center-mapping' && in_array($mappingQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover cost center mapping', str_contains($chat, 'builtin-healthcare-practitioners-8') && str_contains($chat, 'Healthcare cost center mapping in RATEB ERP') && str_contains($widget, "id: 'his_cost_center_mapping'") && str_contains($seed, 'healthcare-his-cost-center-mapping'));
$check('RATEB AI instructions describe cost center mapping', str_contains($agent, 'Cost center mapping links an existing ERP cost center'));
$ccr = $articles['his-cost-center-report'] ?? null;
$ccrWhat = (string) ($ccr['sections']['what']['en'] ?? '');
$check('help center publishes the cost center report guide', is_array($ccr) && str_contains($ccrWhat, 'net result') && str_contains($ccrWhat, 'posted ERP journal lines') && str_contains($ccrWhat, 'all companies'));
$check('help center FAQ covers the cost center report', in_array('faq-his-cost-center-report', $faqIds, true));
foreach (['admin/ops/accounting/his-cost-center-report', 'admin/accounting/his-cost-center-report', 'accounting/his-cost-center-report'] as $ccrRoute) {
    $ccrContext = $context->forRoute($ccrRoute);
    $check("{$ccrRoute} suggests the cost center report guide first", $context->resolveModuleSlug($ccrRoute) === 'his' && (string) ($ccrContext['suggestions'][0]['slug'] ?? '') === 'his-cost-center-report');
}
$ccrQuestion = 'How do I view the healthcare cost center report?';
$ccrAnswer = $assistant->ask($ccrQuestion, ['locale' => 'en', 'route' => 'admin/ops/accounting/his-cost-center-report']);
$check('intelligent assistant answers the cost center report in English', ($ccrAnswer['has_answer'] ?? false) === true && (string) ($ccrAnswer['article']['slug'] ?? '') === 'his-cost-center-report' && in_array($ccrQuestion, $quick, true));
$ccrQuestionAr = 'كيف أعرض تقرير مراكز التكلفة الصحية؟';
$ccrAnswerAr = $assistant->ask($ccrQuestionAr, ['locale' => 'ar', 'route' => 'admin/ops/accounting/his-cost-center-report']);
$check('intelligent assistant answers the cost center report in Arabic', ($ccrAnswerAr['has_answer'] ?? false) === true && (string) ($ccrAnswerAr['article']['slug'] ?? '') === 'his-cost-center-report' && in_array($ccrQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover the cost center report', str_contains($chat, 'builtin-healthcare-practitioners-9') && str_contains($chat, 'Healthcare cost center report in RATEB ERP') && str_contains($widget, "id: 'his_cost_center_report'") && str_contains($seed, 'healthcare-his-cost-center-report'));
$check('RATEB AI instructions describe the cost center report', str_contains($agent, 'The healthcare cost center report shows revenue'));
$cca = $articles['his-cost-allocation'] ?? null;
$ccaWhat = (string) ($cca['sections']['what']['en'] ?? '');
$check('help center publishes the cost allocation guide', is_array($cca) && str_contains($ccaWhat, 'Proportional allocation') && str_contains($ccaWhat, 'draft journal entry') && str_contains($ccaWhat, 'accounting manage permission') && str_contains(implode(' ', $cca['sections']['tips']['en'] ?? []), 'one facility') && str_contains(implode(' ', $cca['sections']['tips']['en'] ?? []), 'Unbranched company-wide costs'));
$check('help center FAQ covers cost allocation', in_array('faq-his-cost-allocation', $faqIds, true));
foreach (['admin/ops/accounting/his-cost-allocation', 'admin/accounting/his-cost-allocation', 'accounting/his-cost-allocation'] as $ccaRoute) {
    $ccaContext = $context->forRoute($ccaRoute);
    $check("{$ccaRoute} suggests the cost allocation guide first", $context->resolveModuleSlug($ccaRoute) === 'his' && (string) ($ccaContext['suggestions'][0]['slug'] ?? '') === 'his-cost-allocation');
}
$ccaQuestion = 'How do I allocate healthcare costs to medical units?';
$ccaAnswer = $assistant->ask($ccaQuestion, ['locale' => 'en', 'route' => 'admin/ops/accounting/his-cost-allocation']);
$check('intelligent assistant answers cost allocation in English', ($ccaAnswer['has_answer'] ?? false) === true && (string) ($ccaAnswer['article']['slug'] ?? '') === 'his-cost-allocation' && in_array($ccaQuestion, $quick, true));
$ccaQuestionAr = 'كيف أوزع التكاليف الصحية على الوحدات الطبية؟';
$ccaAnswerAr = $assistant->ask($ccaQuestionAr, ['locale' => 'ar', 'route' => 'admin/ops/accounting/his-cost-allocation']);
$check('intelligent assistant answers cost allocation in Arabic', ($ccaAnswerAr['has_answer'] ?? false) === true && (string) ($ccaAnswerAr['article']['slug'] ?? '') === 'his-cost-allocation' && in_array($ccaQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover cost allocation', str_contains($chat, 'builtin-healthcare-practitioners-10') && str_contains($chat, 'Healthcare cost allocation in RATEB ERP') && str_contains($widget, "id: 'his_cost_allocation'") && str_contains($seed, 'healthcare-his-cost-allocation'));
$check('RATEB AI instructions describe cost allocation', str_contains($agent, 'Healthcare cost allocation moves posted expenses'));
$ide = $articles['his-interdepartment'] ?? null;
$ideWhat = (string) ($ide['sections']['what']['en'] ?? '');
$check('help center publishes the interdepartmental entry guide', is_array($ide) && str_contains($ideWhat, 'two mapped medical units') && str_contains($ideWhat, 'draft journal') && str_contains($ideWhat, 'accounting manage permission'));
$check('help center FAQ covers interdepartmental entries', in_array('faq-his-interdepartment', $faqIds, true));
foreach (['admin/ops/accounting/his-interdepartment', 'admin/accounting/his-interdepartment', 'accounting/his-interdepartment'] as $ideRoute) {
    $ideContext = $context->forRoute($ideRoute);
    $check("{$ideRoute} suggests the interdepartmental guide first", $context->resolveModuleSlug($ideRoute) === 'his' && (string) ($ideContext['suggestions'][0]['slug'] ?? '') === 'his-interdepartment');
}
$ideQuestion = 'How do I create an interdepartmental healthcare entry?';
$ideAnswer = $assistant->ask($ideQuestion, ['locale' => 'en', 'route' => 'admin/ops/accounting/his-interdepartment']);
$check('intelligent assistant answers interdepartmental entries in English', ($ideAnswer['has_answer'] ?? false) === true && (string) ($ideAnswer['article']['slug'] ?? '') === 'his-interdepartment' && in_array($ideQuestion, $quick, true));
$ideQuestionAr = 'كيف أنقل مبلغاً بين قسمين صحيين؟';
$ideAnswerAr = $assistant->ask($ideQuestionAr, ['locale' => 'ar', 'route' => 'admin/ops/accounting/his-interdepartment']);
$check('intelligent assistant answers interdepartmental entries in Arabic', ($ideAnswerAr['has_answer'] ?? false) === true && (string) ($ideAnswerAr['article']['slug'] ?? '') === 'his-interdepartment' && in_array($ideQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover interdepartmental entries', str_contains($chat, 'builtin-healthcare-practitioners-11') && str_contains($chat, 'Interdepartmental healthcare entries in RATEB ERP') && str_contains($widget, "id: 'his_interdepartment'") && str_contains($seed, 'healthcare-his-interdepartment'));
$check('RATEB AI instructions describe interdepartmental entries', str_contains($agent, 'Interdepartmental healthcare entries move an amount'));
$budget = $articles['his-cost-center-budget'] ?? null;
$budgetWhat = (string) ($budget['sections']['what']['en'] ?? '');
$check('help center publishes the cost center budget guide', is_array($budget) && str_contains($budgetWhat, 'mapped to a medical unit') && str_contains($budgetWhat, 'fiscal period') && str_contains($budgetWhat, 'accounting post permission') && str_contains($budgetWhat, 'account budget stays'));
$check('help center FAQ covers the cost center budget', in_array('faq-his-cost-center-budget', $faqIds, true));
foreach (['admin/ops/accounting/his-cost-center-budget', 'admin/accounting/his-cost-center-budget', 'accounting/his-cost-center-budget'] as $budgetRoute) {
    $budgetContext = $context->forRoute($budgetRoute);
    $check("{$budgetRoute} suggests the cost center budget guide first", $context->resolveModuleSlug($budgetRoute) === 'his' && (string) ($budgetContext['suggestions'][0]['slug'] ?? '') === 'his-cost-center-budget');
}
$budgetQuestion = 'How do I set a yearly healthcare budget?';
$budgetAnswer = $assistant->ask($budgetQuestion, ['locale' => 'en', 'route' => 'admin/ops/accounting/his-cost-center-budget']);
$check('intelligent assistant answers the cost center budget in English', ($budgetAnswer['has_answer'] ?? false) === true && (string) ($budgetAnswer['article']['slug'] ?? '') === 'his-cost-center-budget' && in_array($budgetQuestion, $quick, true));
$budgetQuestionAr = 'كيف أضع ميزانية لمركز تكلفة صحي؟';
$budgetAnswerAr = $assistant->ask($budgetQuestionAr, ['locale' => 'ar', 'route' => 'admin/ops/accounting/his-cost-center-budget']);
$check('intelligent assistant answers the cost center budget in Arabic', ($budgetAnswerAr['has_answer'] ?? false) === true && (string) ($budgetAnswerAr['article']['slug'] ?? '') === 'his-cost-center-budget' && in_array($budgetQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover the cost center budget', str_contains($chat, 'builtin-healthcare-practitioners-12') && str_contains($chat, 'Healthcare cost center budget in RATEB ERP') && str_contains($widget, "id: 'his_cost_center_budget'") && str_contains($seed, 'healthcare-his-cost-center-budget'));
$check('RATEB AI instructions describe the cost center budget', str_contains($agent, 'The healthcare cost center budget sets an amount') && str_contains($agent, 'accounting post permission'));
$catalog = $articles['his-service-catalog'] ?? null;
$catalogWhat = (string) ($catalog['sections']['what']['en'] ?? '');
$check('help center publishes the service catalog guide', is_array($catalog) && str_contains($catalogWhat, 'company services') && str_contains($catalogWhat, 'does not capture charges') && str_contains($catalogWhat, 'foundation administration permission') && str_contains($catalogWhat, 'correct its name or category'));
$check('help center FAQ covers the service catalog', in_array('faq-his-service-catalog', $faqIds, true));
foreach (['admin/his/service-catalog', 'admin/ops/his/service-catalog', 'his/service-catalog'] as $catalogRoute) {
    $catalogContext = $context->forRoute($catalogRoute);
    $check("{$catalogRoute} suggests the service catalog guide first", $context->resolveModuleSlug($catalogRoute) === 'his' && (string) ($catalogContext['suggestions'][0]['slug'] ?? '') === 'his-service-catalog');
}
$catalogQuestion = 'How do I add a healthcare service to the catalog?';
$catalogAnswer = $assistant->ask($catalogQuestion, ['locale' => 'en', 'route' => 'admin/his/service-catalog']);
$check('intelligent assistant answers the service catalog in English', ($catalogAnswer['has_answer'] ?? false) === true && (string) ($catalogAnswer['article']['slug'] ?? '') === 'his-service-catalog' && in_array($catalogQuestion, $quick, true));
$catalogQuestionAr = 'كيف أضيف خدمة إلى دليل الخدمات الصحية؟';
$catalogAnswerAr = $assistant->ask($catalogQuestionAr, ['locale' => 'ar', 'route' => 'admin/his/service-catalog']);
$check('intelligent assistant answers the service catalog in Arabic', ($catalogAnswerAr['has_answer'] ?? false) === true && (string) ($catalogAnswerAr['article']['slug'] ?? '') === 'his-service-catalog' && in_array($catalogQuestionAr, $bootAr['quick'] ?? [], true));
$price = $articles['his-price-list'] ?? null;
$priceWhat = (string) ($price['sections']['what']['en'] ?? '');
$check('help center publishes the facility price list guide', is_array($price) && str_contains($priceWhat, 'facility price') && str_contains($priceWhat, 'cash and insurance') && str_contains($priceWhat, 'before tax'));
$check('help center FAQ covers the price list', in_array('faq-his-price-list', $faqIds, true));
foreach (['admin/his/price-list', 'admin/ops/his/price-list', 'his/price-list'] as $priceRoute) {
    $priceContext = $context->forRoute($priceRoute);
    $check("{$priceRoute} suggests the price list guide first", $context->resolveModuleSlug($priceRoute) === 'his' && (string) ($priceContext['suggestions'][0]['slug'] ?? '') === 'his-price-list');
}
$priceQuestion = 'How do I set a cash or insurance healthcare price?';
$priceAnswer = $assistant->ask($priceQuestion, ['locale' => 'en', 'route' => 'admin/his/price-list']);
$check('intelligent assistant answers the price list in English', ($priceAnswer['has_answer'] ?? false) === true && (string) ($priceAnswer['article']['slug'] ?? '') === 'his-price-list' && in_array($priceQuestion, $quick, true));
$priceQuestionAr = 'كيف أحدد سعر خدمة في منشأة؟';
$priceAnswerAr = $assistant->ask($priceQuestionAr, ['locale' => 'ar', 'route' => 'admin/his/price-list']);
$check('intelligent assistant answers the price list in Arabic', ($priceAnswerAr['has_answer'] ?? false) === true && (string) ($priceAnswerAr['article']['slug'] ?? '') === 'his-price-list' && in_array($priceQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover the service catalog and price list', str_contains($chat, 'builtin-healthcare-practitioners-13') && str_contains($chat, 'Healthcare service catalog in RATEB ERP') && str_contains($chat, 'correct its name or category') && str_contains($chat, 'builtin-healthcare-practitioners-14') && str_contains($chat, 'Facility price list in RATEB ERP') && str_contains($widget, "id: 'his_service_catalog'") && str_contains($widget, "id: 'his_price_list'") && str_contains($seed, 'healthcare-his-service-catalog') && str_contains($seed, 'correct its name or category') && str_contains($seed, 'healthcare-his-price-list'));
$check('RATEB AI instructions describe the service catalog and price list', str_contains($agent, 'The healthcare service catalog stores company services') && str_contains($agent, 'correct its name or category') && str_contains($agent, 'The facility price list sets a facility price'));
$inventory = $articles['his-clinical-inventory'] ?? null;
$inventoryWhat = (string) ($inventory['sections']['what']['en'] ?? '');
$check('help center publishes the clinical inventory readiness guide', is_array($inventory) && str_contains($inventoryWhat, 'read-only') && str_contains($inventoryWhat, 'within 30 days') && str_contains($inventoryWhat, 'does not dispense'));
$check('help center FAQ covers clinical inventory readiness', in_array('faq-his-clinical-inventory', $faqIds, true));
foreach (['admin/his/inventory', 'admin/ops/his/inventory', 'his/inventory'] as $inventoryRoute) {
    $inventoryContext = $context->forRoute($inventoryRoute);
    $check("{$inventoryRoute} suggests the clinical inventory guide first", $context->resolveModuleSlug($inventoryRoute) === 'his' && (string) ($inventoryContext['suggestions'][0]['slug'] ?? '') === 'his-clinical-inventory');
}
$inventoryQuestion = 'How do I review clinical inventory readiness?';
$inventoryAnswer = $assistant->ask($inventoryQuestion, ['locale' => 'en', 'route' => 'admin/his/inventory']);
$check('intelligent assistant answers clinical inventory readiness in English', ($inventoryAnswer['has_answer'] ?? false) === true && (string) ($inventoryAnswer['article']['slug'] ?? '') === 'his-clinical-inventory' && in_array($inventoryQuestion, $quick, true));
$inventoryQuestionAr = 'كيف أراجع جاهزية المخزون السريري؟';
$inventoryAnswerAr = $assistant->ask($inventoryQuestionAr, ['locale' => 'ar', 'route' => 'admin/his/inventory']);
$check('intelligent assistant answers clinical inventory readiness in Arabic', ($inventoryAnswerAr['has_answer'] ?? false) === true && (string) ($inventoryAnswerAr['article']['slug'] ?? '') === 'his-clinical-inventory' && in_array($inventoryQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover clinical inventory readiness', str_contains($chat, 'builtin-healthcare-practitioners-15') && str_contains($chat, 'Clinical inventory readiness in RATEB ERP') && str_contains($widget, "id: 'his_clinical_inventory'") && str_contains($seed, 'healthcare-his-clinical-inventory'));
$check('RATEB AI instructions describe clinical inventory readiness', str_contains($agent, 'Clinical inventory readiness is opened') && str_contains($agent, 'does not dispense, adjust, or move stock'));
$patients = $articles['his-patient-registry'] ?? null;
$patientsWhat = (string) ($patients['sections']['what']['en'] ?? '');
$check('help center publishes the patient registry guide', is_array($patients) && str_contains($patientsWhat, 'medical record number') && str_contains($patientsWhat, 'does not open a clinical chart'));
$check('help center FAQ covers the patient registry', in_array('faq-his-patient-registry', $faqIds, true));
foreach (['admin/his/patients', 'admin/ops/his/patients', 'his/patients'] as $patientRoute) {
    $patientContext = $context->forRoute($patientRoute);
    $check("{$patientRoute} suggests the patient registry guide first", $context->resolveModuleSlug($patientRoute) === 'his' && (string) ($patientContext['suggestions'][0]['slug'] ?? '') === 'his-patient-registry');
}
$patientQuestion = 'How do I register a patient in the patient registry?';
$patientAnswer = $assistant->ask($patientQuestion, ['locale' => 'en', 'route' => 'admin/his/patients']);
$check('intelligent assistant answers the patient registry in English', ($patientAnswer['has_answer'] ?? false) === true && (string) ($patientAnswer['article']['slug'] ?? '') === 'his-patient-registry' && in_array($patientQuestion, $quick, true));
$patientQuestionAr = 'كيف أسجل مريضاً في سجل المرضى؟';
$patientAnswerAr = $assistant->ask($patientQuestionAr, ['locale' => 'ar', 'route' => 'admin/his/patients']);
$check('intelligent assistant answers the patient registry in Arabic', ($patientAnswerAr['has_answer'] ?? false) === true && (string) ($patientAnswerAr['article']['slug'] ?? '') === 'his-patient-registry' && in_array($patientQuestionAr, $bootAr['quick'] ?? [], true));
$encounters = $articles['his-encounters'] ?? null;
$encountersWhat = (string) ($encounters['sections']['what']['en'] ?? '');
$check('help center publishes the encounters guide', is_array($encounters) && str_contains($encountersWhat, 'encounter number') && str_contains($encountersWhat, 'does not post an invoice'));
$check('help center FAQ covers encounters', in_array('faq-his-encounters', $faqIds, true));
foreach (['admin/his/encounters', 'admin/ops/his/encounters', 'his/encounters'] as $encounterRoute) {
    $encounterContext = $context->forRoute($encounterRoute);
    $check("{$encounterRoute} suggests the encounters guide first", $context->resolveModuleSlug($encounterRoute) === 'his' && (string) ($encounterContext['suggestions'][0]['slug'] ?? '') === 'his-encounters');
}
$encounterQuestion = 'How do I open encounters for a registered patient?';
$encounterAnswer = $assistant->ask($encounterQuestion, ['locale' => 'en', 'route' => 'admin/his/encounters']);
$check('intelligent assistant answers encounters in English', ($encounterAnswer['has_answer'] ?? false) === true && (string) ($encounterAnswer['article']['slug'] ?? '') === 'his-encounters' && in_array($encounterQuestion, $quick, true));
$encounterQuestionAr = 'كيف أفتح زيارة لمريض؟';
$encounterAnswerAr = $assistant->ask($encounterQuestionAr, ['locale' => 'ar', 'route' => 'admin/his/encounters']);
$check('intelligent assistant answers encounters in Arabic', ($encounterAnswerAr['has_answer'] ?? false) === true && (string) ($encounterAnswerAr['article']['slug'] ?? '') === 'his-encounters' && in_array($encounterQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover the patient registry and encounters', str_contains($chat, 'builtin-healthcare-practitioners-16') && str_contains($chat, 'Patient registry in RATEB ERP') && str_contains($chat, 'builtin-healthcare-practitioners-17') && str_contains($chat, 'Encounters in RATEB ERP') && str_contains($widget, "id: 'his_patient_registry'") && str_contains($widget, "id: 'his_encounters'") && str_contains($seed, 'healthcare-his-patient-registry') && str_contains($seed, 'healthcare-his-encounters'));
$check('RATEB AI instructions describe the patient registry and encounters', str_contains($agent, 'The patient registry stores identity for one company') && str_contains($agent, 'Encounters open a visit for an active patient'));
$charges = $articles['his-charge-capture'] ?? null;
$chargesWhat = (string) ($charges['sections']['what']['en'] ?? '');
$check('help center publishes the cash charge capture guide', is_array($charges) && str_contains($chargesWhat, 'facility cash price') && str_contains($chargesWhat, 'does not open a chart'));
$check('help center FAQ covers charge capture', in_array('faq-his-charge-capture', $faqIds, true));
foreach (['admin/his/charge-capture', 'admin/ops/his/charge-capture', 'his/charge-capture'] as $chargeRoute) {
    $chargeContext = $context->forRoute($chargeRoute);
    $check("{$chargeRoute} suggests the charge capture guide first", $context->resolveModuleSlug($chargeRoute) === 'his' && (string) ($chargeContext['suggestions'][0]['slug'] ?? '') === 'his-charge-capture');
}
$chargeQuestion = 'How do I capture a cash charge for an encounter?';
$chargeAnswer = $assistant->ask($chargeQuestion, ['locale' => 'en', 'route' => 'admin/his/charge-capture']);
$check('intelligent assistant answers charge capture in English', ($chargeAnswer['has_answer'] ?? false) === true && (string) ($chargeAnswer['article']['slug'] ?? '') === 'his-charge-capture' && in_array($chargeQuestion, $quick, true));
$chargeQuestionAr = 'كيف أستخدم شاشة تسجيل الرسوم النقدية؟';
$chargeAnswerAr = $assistant->ask($chargeQuestionAr, ['locale' => 'ar', 'route' => 'admin/his/charge-capture']);
$check('intelligent assistant answers charge capture in Arabic', ($chargeAnswerAr['has_answer'] ?? false) === true && (string) ($chargeAnswerAr['article']['slug'] ?? '') === 'his-charge-capture' && in_array($chargeQuestionAr, $bootAr['quick'] ?? [], true));
$check('chat board and seed cover cash charge capture', str_contains($chat, 'builtin-healthcare-practitioners-18') && str_contains($chat, 'Cash charge capture in RATEB ERP') && str_contains($widget, "id: 'his_charge_capture'") && str_contains($seed, 'healthcare-his-charge-capture'));
$check('RATEB AI instructions describe cash charge capture without posting an invoice', str_contains($agent, 'Cash charge capture records a cash charge') && str_contains($agent, 'does not open a chart or post an ERP invoice'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
