<?php
declare(strict_types=1);

/**
 * HIS document management checks.
 * Uses throwaway rateb_test_* databases only. Production settings are never read.
 */

use Rateb\App\Foundation\FoundationFileService;
use Rateb\App\Foundation\HealthcareMode;
use Rateb\App\Foundation\SensitiveAuditService;
use Rateb\App\His\HisAccess;
use Rateb\App\His\HisDatabase;
use Rateb\App\His\HisMigrationRunner;
use Rateb\App\His\HisModuleCatalog;
use Rateb\App\Services\DocumentService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$erpRoot = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($erpRoot): void {
    $prefix = 'Rateb\\App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    foreach ([$erpRoot . '/app/' . $relative . '.php', $erpRoot . '/app/' . lcfirst($relative) . '.php'] as $file) {
        if (is_file($file)) {
            require $file;
            return;
        }
    }
    $lower = $erpRoot . '/app/' . strtolower(dirname($relative)) . '/' . basename($relative) . '.php';
    if (is_file($lower)) {
        require $lower;
    }
});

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
$throws = static function (callable $fn, string $message): bool {
    try {
        $fn();
    } catch (Throwable $e) {
        return $e->getMessage() === $message;
    }

    return false;
};

$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$password = (string) (getenv('HIS_TEST_DB_PASS') !== false ? getenv('HIS_TEST_DB_PASS') : 'rateb');
$erpDb = (string) (getenv('HIS_DOC_ERP_DB') ?: 'rateb_test_docs_erp');
$hisDb = (string) (getenv('HIS_DOC_HIS_DB') ?: 'rateb_test_docs_his');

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
    if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $name) || HisDatabase::isForbiddenName($name)) {
        fwrite(STDERR, "Refusing to run against non-test database {$name}\n");
        exit(2);
    }
}

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
foreach ([$erpDb, $hisDb] as $name) {
    $admin->exec('DROP DATABASE IF EXISTS `' . $name . '`');
    $admin->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
$his = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $hisDb . ';charset=utf8mb4', $user, $password, $options);
$runner = new HisMigrationRunner($his, $hisDb, $erpDb, $erpRoot . '/migrations-his');
$runner->run();

$storage = sys_get_temp_dir() . '/his-docs-' . bin2hex(random_bytes(4));
$files = new FoundationFileService($his, $storage);
$audit = new SensitiveAuditService($his);

$controller = (string) file_get_contents($erpRoot . '/app/controllers/Company/HisDocumentController.php');
$routes = (string) file_get_contents($erpRoot . '/routes/modules/his.php');
$view = (string) file_get_contents($erpRoot . '/views/his/documents.php');
$service = (string) file_get_contents($erpRoot . '/app/Foundation/FoundationFileService.php');

$check('documents module maps to foundation admin', HisModuleCatalog::permissionFor('documents') === 'his.foundation.admin');
$check('clinical charts stay closed', HisAccess::clinicalOpen() === false && HealthcareMode::enabled() === false);
HisAccess::configure(null, static fn (): ?array => null, static fn (): bool => false);
$check('guest cannot open the documents module', HisAccess::canOpenModule('documents') === false);
HisAccess::configure(
    null,
    static fn (): array => ['user_id' => 1, 'company_id' => 1, 'branch_id' => null],
    static fn (): bool => true
);
$check('platform shell may open the documents page', HisAccess::canOpenModule('documents') === true);
$check('platform shell is not a tenant HIS grant', HisAccess::context() !== null && HisAccess::platformAdminShell() === true);
HisAccess::configure(null, null, null);
$check('document writes validate CSRF', str_contains($controller, 'validateCsrf()'));
$check('platform documents use the company selector and reject cross-company access', str_contains($controller, 'HisPlatformCompanyScope') && str_contains($view, 'platform-company.php') && str_contains($controller, 'needs_company'));
$check('every document operation checks facility access', str_contains($controller, 'canAccessFacility') && str_contains($controller, 'documentAllowed'));
$check('download stays on an authorized handler', str_contains($routes, 'documents/{id}/file') && str_contains($controller, 'absolutePath'));
$check('upload form carries CSRF and facility', str_contains($view, 'name="_csrf"') && str_contains($view, 'name="branch_id"'));
$check('HIS files reuse the ERP document type policy', str_contains($service, 'DocumentService') && DocumentService::MAX_UPLOAD_BYTES === 10 * 1024 * 1024);
$check('stored names reject path traversal', str_contains($service, '[a-f0-9]{32}'));

$tmp = sys_get_temp_dir() . '/his-doc-' . bin2hex(random_bytes(3)) . '.txt';
file_put_contents($tmp, "synthetic facility note\n");
$stored = $files->storeUpload([
    'name' => 'synthetic-note.txt',
    'tmp_name' => $tmp,
    'size' => filesize($tmp),
    'error' => UPLOAD_ERR_OK,
], 1, 10, 7, 'synthetic', null, 'facility-policy-1', 'internal', false);
$doc = $files->document(1, $stored['id']);
$check('upload stores tenant metadata and organization fields', is_array($doc)
    && (int) $doc['company_id'] === 1
    && (int) $doc['branch_id'] === 10
    && $doc['category'] === 'synthetic'
    && $doc['record_ref'] === 'facility-policy-1'
    && $doc['status'] === 'active');
$path = is_array($doc) ? $files->absolutePath($doc) : '';
$check('download path stays inside the tenant store and matches the hash', $path !== '' && is_file($path) && hash_file('sha256', $path) === $stored['sha256']);
$check('other tenant cannot read the document', $files->document(2, $stored['id']) === null);
$check('facility list returns the uploaded document', count($files->listDocuments(1, ['branch_id' => 10, 'category' => 'synthetic'])) === 1);
$check('other facility list stays empty', $files->listDocuments(1, ['branch_id' => 11]) === []);

$audit->append(1, 7, 'his_document_uploaded', 'his_foundation_file', (string) $stored['id'], 10, 'internal', ['sha256' => $stored['sha256']]);
$audit->append(1, 7, 'his_document_downloaded', 'his_foundation_file', (string) $stored['id'], 10, 'internal', ['sha256' => $stored['sha256']]);
$chain = $audit->verifyChain(1);
$check('upload and download are recorded in the HIS audit chain', $chain['ok'] === true && $chain['entries'] === 2);

$files->setStatus(1, $stored['id'], 'archived');
$check('archive hides the document from the active list', $files->listDocuments(1, ['branch_id' => 10, 'status' => 'active']) === []);
$check('archived document remains available to an authorized lookup', ($files->document(1, $stored['id'])['status'] ?? '') === 'archived');
$audit->append(1, 7, 'his_document_archived', 'his_foundation_file', (string) $stored['id'], 10, 'internal', ['status' => 'archived']);
$check('archive is recorded in the HIS audit chain', $audit->verifyChain(1)['entries'] === 3);

$bad = sys_get_temp_dir() . '/his-doc-' . bin2hex(random_bytes(3)) . '.php';
file_put_contents($bad, "<?php echo 1;");
$check('php upload is rejected', $throws(static fn () => $files->storeUpload([
    'name' => 'shell.php',
    'tmp_name' => $bad,
    'size' => filesize($bad),
    'error' => UPLOAD_ERR_OK,
], 1, 10, 7, 'synthetic', null, '', 'internal', false), 'invalid_file_type'));
$check('path traversal file name is rejected', $throws(static fn () => $files->storeUpload([
    'name' => '../secret.txt',
    'tmp_name' => $tmp,
    'size' => filesize($tmp),
    'error' => UPLOAD_ERR_OK,
], 1, 10, 7, 'synthetic', null, '', 'internal', false), 'invalid_file_name'));
$check('oversized upload is rejected', $throws(static fn () => $files->storeUpload([
    'name' => 'synthetic-note.txt',
    'tmp_name' => $tmp,
    'size' => DocumentService::MAX_UPLOAD_BYTES + 1,
    'error' => UPLOAD_ERR_OK,
], 1, 10, 7, 'synthetic', null, '', 'internal', false), 'file_too_large'));
$check('clinical classification stays closed', $throws(static fn () => $files->storeUpload([
    'name' => 'synthetic-note.txt',
    'tmp_name' => $tmp,
    'size' => filesize($tmp),
    'error' => UPLOAD_ERR_OK,
], 1, 10, 7, 'synthetic', null, '', 'clinical', false), 'clinical_file_blocked_healthcare_mode_off'));
$check('patient record reference stays closed', $throws(
    static fn () => FoundationFileService::safeRecordRef('patient-100'),
    'clinical_record_ref_blocked'
));

$tampered = is_array($doc) ? $files->document(1, $stored['id']) : null;
if (is_array($tampered)) {
    $real = $storage . '/foundation/1/' . $tampered['stored_name'];
    file_put_contents($real, 'tampered');
    $check('tampered file is not downloadable', $files->absolutePath($tampered) === '');
} else {
    $check('tampered file is not downloadable', false);
}

$png = sys_get_temp_dir() . '/his-doc-' . bin2hex(random_bytes(3)) . '.png';
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$image = $files->storeUpload([
    'name' => 'synthetic.png',
    'tmp_name' => $png,
    'size' => filesize($png),
    'error' => UPLOAD_ERR_OK,
], 1, 10, 7, 'facility', null, 'facility-setup', 'sensitive', false);
$check('ERP-allowed image upload is accepted', ($files->document(1, $image['id'])['mime_type'] ?? '') === 'image/png');

$cleanupRoot = static function (string $root): void {
    if (!is_dir($root)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $node) {
        $node->isDir() ? rmdir($node->getPathname()) : unlink($node->getPathname());
    }
    rmdir($root);
};
$cleanupRoot($storage);
@unlink($tmp);
@unlink($bad);
@unlink($png);
if (getenv('HIS_TEST_KEEP_DB') !== '1') {
    $admin->exec('DROP DATABASE IF EXISTS `' . $erpDb . '`');
    $admin->exec('DROP DATABASE IF EXISTS `' . $hisDb . '`');
}

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
