<?php
declare(strict_types=1);

/**
 * HIS notifications reuse the ERP notification service.
 * Throwaway rateb_test_* databases only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$password = (string) (getenv('HIS_TEST_DB_PASS') !== false ? getenv('HIS_TEST_DB_PASS') : 'rateb');
$erpDb = (string) (getenv('HIS_NOTIF_ERP_DB') ?: 'rateb_test_notif_erp');
$hisDb = (string) (getenv('HIS_NOTIF_HIS_DB') ?: 'rateb_test_notif_his');

foreach (['RATEB_ENV', 'APP_ENV'] as $envKey) {
    if (strtolower((string) getenv($envKey)) === 'production') {
        fwrite(STDERR, "Refusing to run: {$envKey}=production\n");
        exit(2);
    }
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1', 'mysql'], true)) {
    fwrite(STDERR, "Refusing to run against non-local host {$host}\n");
    exit(2);
}
foreach ([$erpDb, $hisDb] as $name) {
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}

require_once $root . '/app/Core/Bootstrap.php';
\Rateb\App\Core\Bootstrap::init($root);

use Rateb\App\Core\Database;
use Rateb\App\Core\TenantContext;
use Rateb\App\Foundation\HisNotificationService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\Services\NotificationService;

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

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
foreach ([$erpDb, $hisDb] as $name) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$erp = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $erpDb . ';charset=utf8mb4', $user, $password, $options);
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);
$erp->exec(
    'CREATE TABLE rateb_notifications (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        company_id INT UNSIGNED NULL,
        user_id INT UNSIGNED NULL,
        title VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        type VARCHAR(50) NOT NULL DEFAULT \'info\',
        trigger_type VARCHAR(50) NULL,
        entity_type VARCHAR(50) NULL,
        entity_id INT UNSIGNED NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);
$runner = new HisMigrationRunner($his, $hisDb, $erpDb, $root . '/migrations-his');
$runner->run();

Database::useConnectionOverride([
    'host' => $host,
    'port' => $port,
    'user' => $user,
    'pass' => $password,
    'db' => $erpDb,
]);
TenantContext::setCompanyId(1);

$his->exec(
    "INSERT INTO his_org_units (company_id, branch_id, unit_type, hr_department_id, code)
     VALUES (1, 10, 'department', 1, 'DEP-A'), (1, 11, 'department', 2, 'DEP-B'), (2, 20, 'department', 3, 'DEP-C')"
);
$unitA = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-A'")->fetchColumn();
$unitB = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-B'")->fetchColumn();
$unitC = (int) $his->query("SELECT id FROM his_org_units WHERE code = 'DEP-C'")->fetchColumn();
$his->exec(
    "INSERT INTO his_user_unit_assignments (company_id, branch_id, user_id, org_unit_id)
     VALUES (1, 10, 7, {$unitA}), (1, 10, 8, {$unitA}), (1, 11, 9, {$unitB})"
);
$his->exec(
    "INSERT INTO his_foundation_files
        (company_id, branch_id, owner_user_id, original_name, stored_name, mime_type, byte_size, sha256, classification)
     VALUES
        (1, 10, 7, 'synthetic-note.txt', '" . str_repeat('a', 32) . "', 'text/plain', 12, '" . str_repeat('b', 64) . "', 'internal'),
        (1, 11, 9, 'other-facility.txt', '" . str_repeat('c', 32) . "', 'text/plain', 12, '" . str_repeat('d', 64) . "', 'internal')"
);
$fileA = (int) $his->query('SELECT id FROM his_foundation_files WHERE branch_id = 10')->fetchColumn();
$fileB = (int) $his->query('SELECT id FROM his_foundation_files WHERE branch_id = 11')->fetchColumn();

$service = new HisNotificationService(new NotificationService(), $his);
$erpNotify = new NotificationService();

$check('HIS inbox reuses the ERP notification service class', (new \Rateb\App\Foundation\SharedFoundationServices())->reusedModules()['notifications'] === NotificationService::class);
$check('notifications module does not add a catalog permission', HisModuleCatalog::permissionFor('notifications') === null);
HisAccess::configure(null, static fn (): ?array => null, static fn (): bool => false);
$check('guest cannot open the HIS inbox', HisAccess::canOpenModule('notifications') === false);
HisAccess::configure(null, null, null);

$controller = (string) file_get_contents($root . '/app/controllers/Company/HisNotificationController.php');
$routes = (string) file_get_contents($root . '/routes/modules/his.php');
$view = (string) file_get_contents($root . '/views/his/notifications.php');
$home = (string) file_get_contents($root . '/views/his/index.php');
$facility = (string) file_get_contents($root . '/app/controllers/Company/HisFacilityController.php');
$documents = (string) file_get_contents($root . '/app/controllers/Company/HisDocumentController.php');
$notifSrc = (string) file_get_contents($root . '/app/services/NotificationService.php');
$check('HIS inbox reads through the ERP trigger-prefix list', str_contains($notifSrc, 'listForUserByTriggerPrefix'));
$check('read updates validate CSRF', str_contains($controller, 'validateCsrf()'));
$check('platform shell does not list tenant notifications', str_contains($controller, 'platformAdminShell()') && str_contains($view, 'his_notifications_platform_note'));
$check('related links require module permission', str_contains($controller, "canOpenModule('documents')") && str_contains($controller, "canOpenModule('facility')"));
$check('facility and document writes publish only after a successful audit', str_contains($facility, 'publishBestEffort') && str_contains($documents, 'publishBestEffort'));
$check('published notices stay administrative', !str_contains($facility, 'original_name') && str_contains($documents, 'his_notif_document_upload_message'));
$check('HIS home shows the unread counter', str_contains($home, 'data-his-unread'));
$check('mark-all posts CSRF and stays on HIS routes', str_contains($view, 'name="_csrf"') && str_contains($routes, 'notifications/read-all'));
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false);

$created = $service->publish(
    1,
    10,
    7,
    'his_facility_department',
    'his_org_unit',
    $unitA,
    'Facility department updated',
    'A department was placed in a facility you can access.'
);
$check('a real facility event creates ERP notification rows', $created === 2);
$check('published rows live in rateb_notifications', (int) $erp->query("SELECT COUNT(*) FROM rateb_notifications WHERE trigger_type = 'his_facility_department'")->fetchColumn() === 2);

$service->publish(
    1,
    10,
    7,
    'his_document_upload',
    'his_foundation_file',
    $fileA,
    'Facility document uploaded',
    'An administrative document was stored for a facility you can access.'
);
$service->publish(
    1,
    11,
    9,
    'his_facility_location',
    'his_org_unit',
    $unitB,
    'Facility location updated',
    'A location was added in a facility you can access.'
);
$service->publish(
    2,
    20,
    11,
    'his_facility_department',
    'his_org_unit',
    $unitC,
    'Facility department updated',
    'A department was placed in a facility you can access.'
);

$erpNotify->notifyUser(7, 1, 'Low stock', 'Warehouse item is low', 'warning', 'low_stock', 'inventory', 3);
$erp->exec(
    "INSERT INTO rateb_notifications (company_id, user_id, title, message, type, trigger_type, entity_type, entity_id, is_read)
     VALUES (1, 7, 'Patient chart ready', 'Clinical diagnosis for patient MRN 100', 'info', 'his_document_upload', 'his_foundation_file', {$fileA}, 0)"
);

$allowA = static fn (int $branchId): bool => $branchId === 10;
$allowBoth = static fn (int $branchId): bool => in_array($branchId, [10, 11], true);

$list7 = $service->listForUser(7, 1, 10, $allowA);
$titles7 = array_map(static fn (array $row): string => (string) $row['title'], $list7);
$check('user 7 sees only own facility HIS notifications', $list7 !== [] && !in_array('Low stock', $titles7, true));
$check('newest HIS notification is first', (int) $list7[0]['id'] > (int) $list7[count($list7) - 1]['id']);
$check('clinical wording is withheld from the inbox', in_array(true, array_map(static fn (array $row): bool => !empty($row['withheld']), $list7), true)
    && !str_contains(json_encode($list7), 'patient MRN')
    && !str_contains(json_encode($list7), 'Clinical diagnosis'));

$list8 = $service->listForUser(8, 1, 10, $allowA);
$check('assigned colleague sees the facility event', count($list8) === 2);
$check('colleague does not see another user clinical row', !str_contains(json_encode($list8), 'patient'));

$list9 = $service->listForUser(9, 1, 11, static fn (int $branchId): bool => $branchId === 11);
$check('other facility user sees only that facility notice', count($list9) === 1 && (int) $list9[0]['branch_id'] === 11);
$check('facility filter hides the other branch', $service->listForUser(7, 1, 11, $allowBoth) === []);
$check('company isolation hides the other tenant', $service->listForUser(7, 2, null, static fn (): bool => true) === []);
TenantContext::setCompanyId(2);
$check('other company user sees only that company notice', count($service->listForUser(11, 2, 20, static fn (int $branchId): bool => $branchId === 20)) === 1);
TenantContext::setCompanyId(1);

$docsOnly = $service->listForUser(7, 1, 10, $allowA, 'documents');
$check('category filter keeps document notices', $docsOnly !== [] && array_reduce($docsOnly, static fn (bool $ok, array $row): bool => $ok && $row['category'] === 'documents', true));

$unreadBefore = $service->unreadCount(7, 1, 10, $allowA);
$check('unread counter includes only visible HIS notices', $unreadBefore === count($list7) && $unreadBefore >= 2);

$firstId = (int) $list7[0]['id'];
$check('user cannot mark another user notification', $service->markRead($firstId, 8, 1, 10, $allowA) === false);
$ownUnread = null;
foreach ($list7 as $row) {
    if ((int) ($row['user_id'] ?? 0) === 7 && empty($row['is_read'])) {
        $ownUnread = (int) $row['id'];
        break;
    }
}
$check('owner can mark a visible notification read', $ownUnread !== null && $service->markRead($ownUnread, 7, 1, 10, $allowA));
$check('unread counter drops after one read', $service->unreadCount(7, 1, 10, $allowA) === $unreadBefore - 1);
$check('other facility notification stays unread for its owner', $service->unreadCount(9, 1, 11, static fn (int $b): bool => $b === 11) === 1);

$marked = $service->markAllRead(7, 1, 10, $allowA);
$check('mark all updates remaining visible HIS notifications', $marked >= 1 && $service->unreadCount(7, 1, 10, $allowA) === 0);
$erpUnread = (int) $erp->query("SELECT COUNT(*) FROM rateb_notifications WHERE user_id = 7 AND trigger_type = 'low_stock' AND is_read = 0")->fetchColumn();
$check('HIS mark-all leaves unrelated ERP notifications unread', $erpUnread === 1);
$check('other facility unread count is unchanged by another user mark-all', $service->unreadCount(9, 1, 11, static fn (int $b): bool => $b === 11) === 1);

$rejected = $service->publish(1, 10, 7, 'his_document_upload', 'his_foundation_file', $fileA, 'Patient diagnosis', 'Clinical note');
$check('clinical publish text is rejected', $rejected === 0);

$deniedFacility = $service->markRead((int) $list9[0]['id'], 9, 1, 11, static fn (int $b): bool => $b === 10);
$check('read update fails when facility access is denied', $deniedFacility === false);

if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    foreach ([$erpDb, $hisDb] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    }
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
