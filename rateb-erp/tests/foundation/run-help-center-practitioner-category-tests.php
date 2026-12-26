<?php
declare(strict_types=1);

/**
 * Healthcare practitioner Help Center category identity.
 * Throwaway rateb_test_* database only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$repo = dirname(__DIR__, 3);
$host = (string) (getenv('HIS_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int) (getenv('HIS_TEST_DB_PORT') ?: 3306);
$user = (string) (getenv('HIS_TEST_DB_USER') ?: 'rateb');
$password = (string) (getenv('HIS_TEST_DB_PASS') !== false ? getenv('HIS_TEST_DB_PASS') : 'rateb');
$dbName = 'rateb_test_hc_practitioners';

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
if (!preg_match('/^rateb_test_[a-z0-9_]+$/', $dbName)) {
    fwrite(STDERR, "Refusing to run against non-test database {$dbName}\n");
    exit(2);
}

require_once $repo . '/api/help-center/healthcare-practitioners-help.php';

$passed = 0;
$failed = 0;
$check = static function (string $label, bool $ok) use (&$passed, &$failed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4', $user, $password, $options);
$admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
$admin->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db = new PDO('mysql:host=' . $host . ';port=' . $port . ';dbname=' . $dbName . ';charset=utf8mb4', $user, $password, $options);

$db->exec("CREATE TABLE tutorial_categories (
    id INT PRIMARY KEY AUTO_INCREMENT,
    parent_id INT NULL DEFAULT NULL,
    slug VARCHAR(100) NOT NULL UNIQUE,
    icon VARCHAR(50) DEFAULT 'fa-circle',
    display_order INT DEFAULT 0,
    status ENUM('active', 'inactive') DEFAULT 'active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$db->exec("CREATE TABLE tutorial_category_translations (
    id INT PRIMARY KEY AUTO_INCREMENT,
    category_id INT NOT NULL,
    language_code VARCHAR(10) NOT NULL,
    name VARCHAR(200) NOT NULL,
    description TEXT,
    UNIQUE KEY unique_cat_lang (category_id, language_code),
    FOREIGN KEY (category_id) REFERENCES tutorial_categories(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$db->exec("CREATE TABLE tutorials (
    id INT PRIMARY KEY AUTO_INCREMENT,
    category_id INT NOT NULL,
    slug VARCHAR(200) NOT NULL UNIQUE,
    difficulty_level ENUM('beginner', 'intermediate', 'advanced') DEFAULT 'beginner',
    estimated_time INT DEFAULT 5,
    status ENUM('draft', 'published', 'archived') DEFAULT 'draft',
    featured TINYINT(1) DEFAULT 0,
    FOREIGN KEY (category_id) REFERENCES tutorial_categories(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$db->exec("CREATE TABLE tutorial_languages (
    id INT PRIMARY KEY AUTO_INCREMENT,
    tutorial_id INT NOT NULL,
    language_code VARCHAR(10) NOT NULL,
    title VARCHAR(300) NOT NULL,
    overview TEXT,
    content LONGTEXT,
    overview_text TEXT,
    content_text LONGTEXT,
    UNIQUE KEY unique_tut_lang (tutorial_id, language_code),
    FOREIGN KEY (tutorial_id) REFERENCES tutorials(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$seedCategories = static function (PDO $db, bool $occupyFifteen): void {
    $db->exec('DELETE FROM tutorial_languages');
    $db->exec('DELETE FROM tutorials');
    $db->exec('DELETE FROM tutorial_category_translations');
    $db->exec('DELETE FROM tutorial_categories');
    $insert = $db->prepare("INSERT INTO tutorial_categories (id, parent_id, slug, icon, display_order, status) VALUES (?, NULL, ?, 'fa-circle', ?, 'active')");
    $translate = $db->prepare("INSERT INTO tutorial_category_translations (category_id, language_code, name, description) VALUES (?, 'en', ?, ?)");
    for ($id = 1; $id <= 14; $id++) {
        $insert->execute([$id, 'seed-category-' . $id, $id]);
        $translate->execute([$id, 'Seed category ' . $id, 'Existing help category ' . $id]);
    }
    if ($occupyFifteen) {
        $insert->execute([15, 'unrelated-occupied-category', 15]);
        $translate->execute([15, 'Unrelated occupied category', 'This category must stay unchanged.']);
        $db->exec("INSERT INTO tutorials (category_id, slug, difficulty_level, estimated_time, status, featured)
            VALUES (15, 'unrelated-occupied-guide', 'beginner', 4, 'published', 0)");
        $tutorialId = (int) $db->lastInsertId();
        $lang = $db->prepare("INSERT INTO tutorial_languages (tutorial_id, language_code, title, overview, content, overview_text, content_text)
            VALUES (?, 'en', ?, ?, ?, ?, ?)");
        $lang->execute([$tutorialId, 'Unrelated occupied guide', 'Keep this guide.', '<p>Unrelated guide.</p>', 'Keep this guide.', 'Unrelated guide.']);
    }
};

$categoryRows = static function (PDO $db): array {
    return $db->query('SELECT id, slug, status FROM tutorial_categories ORDER BY id')->fetchAll();
};

$practitionerTitles = static function (PDO $db, int $categoryId): array {
    $stmt = $db->prepare("SELECT tl.title
        FROM tutorials t
        INNER JOIN tutorial_languages tl ON tl.tutorial_id = t.id AND tl.language_code = 'en'
        INNER JOIN tutorial_categories c ON c.id = t.category_id
        WHERE t.category_id = ? AND c.slug = 'healthcare-practitioners' AND t.status = 'published'
        ORDER BY t.slug");
    $stmt->execute([$categoryId]);

    return array_map(static fn (array $row): string => (string) $row['title'], $stmt->fetchAll());
};

$runJs = static function (array $categories, int $healthcareId, ?int $unrelatedId) use ($repo): array {
    $script = $repo . '/rateb-erp/tests/foundation/help-center-practitioner-category.js';
    $command = 'node ' . escapeshellarg($script) . ' ' . escapeshellarg(json_encode($categories, JSON_UNESCAPED_UNICODE))
        . ' ' . escapeshellarg((string) $healthcareId)
        . ($unrelatedId !== null ? ' ' . escapeshellarg((string) $unrelatedId) : '');
    $output = [];
    $code = 0;
    exec($command, $output, $code);
    $decoded = json_decode(implode("\n", $output), true);

    return [$code, is_array($decoded) ? $decoded : []];
};

$content = help_center_seed_content();
$extra = help_center_seed_extra_tutorials();
$check('numeric seed content is not keyed by category id 15', !isset($content[15]) && !isset($extra[15]));
$check('practitioner seed guides are keyed by tutorial slug', help_center_healthcare_practitioners_tutorials()[0]['slug'] === 'healthcare-practitioners-guide');

$cases = [
    'id 15 available' => false,
    'id 15 occupied' => true,
];

foreach ($cases as $caseName => $occupyFifteen) {
    $seedCategories($db, $occupyFifteen);
    $beforeUnrelated = $occupyFifteen
        ? $db->query("SELECT c.slug, ct.name, tl.title FROM tutorial_categories c
            INNER JOIN tutorial_category_translations ct ON ct.category_id = c.id AND ct.language_code = 'en'
            INNER JOIN tutorials t ON t.category_id = c.id
            INNER JOIN tutorial_languages tl ON tl.tutorial_id = t.id
            WHERE c.id = 15")->fetch()
        : null;

    $firstId = help_center_ensure_healthcare_practitioners_tutorials($db);
    unset($firstId);
    $healthcareId = help_center_category_id_by_slug($db, 'healthcare-practitioners');
    help_center_ensure_healthcare_practitioners_tutorials($db);
    $secondId = help_center_category_id_by_slug($db, 'healthcare-practitioners');

    $check($caseName . ': healthcare category is resolved by slug', $healthcareId > 0 && $secondId === $healthcareId);
    if ($occupyFifteen) {
        $check($caseName . ': healthcare category does not take occupied id 15', $healthcareId !== 15);
        $afterUnrelated = $db->query("SELECT c.slug, ct.name, tl.title FROM tutorial_categories c
            INNER JOIN tutorial_category_translations ct ON ct.category_id = c.id AND ct.language_code = 'en'
            INNER JOIN tutorials t ON t.category_id = c.id
            INNER JOIN tutorial_languages tl ON tl.tutorial_id = t.id
            WHERE c.id = 15")->fetch();
        $check($caseName . ': unrelated category and tutorial stay unchanged', $beforeUnrelated === $afterUnrelated
            && ($afterUnrelated['slug'] ?? '') === 'unrelated-occupied-category');
        $wrong = $db->prepare("SELECT COUNT(*) FROM tutorials t INNER JOIN tutorial_categories c ON c.id = t.category_id WHERE t.category_id = 15 AND t.slug LIKE 'healthcare-practitioners%'");
        $wrong->execute();
        $check($caseName . ': practitioner tutorials are not attached to id 15', (int) $wrong->fetchColumn() === 0);
    } else {
        $check($caseName . ': healthcare category can use id 15 when that id is free', $healthcareId === 15);
    }

    $titles = $practitionerTitles($db, $healthcareId);
    $check($caseName . ': Help Center lists the practitioner guide and checklist', in_array('Healthcare practitioners – Register a practitioner in RATEB ERP', $titles, true) && in_array('Practitioner setup checklist', $titles, true));
    $arabic = $db->prepare("SELECT name FROM tutorial_category_translations WHERE category_id = ? AND language_code = 'ar'");
    $arabic->execute([$healthcareId]);
    $check($caseName . ': Arabic category name is stored on the resolved category', (string) $arabic->fetchColumn() === 'الممارسون في النظام الصحي');
    $body = $db->prepare("SELECT tl.content FROM tutorials t INNER JOIN tutorial_languages tl ON tl.tutorial_id = t.id WHERE t.slug = 'healthcare-practitioners-guide'");
    $body->execute();
    $guideBody = (string) $body->fetchColumn();
    $check($caseName . ': practitioner guide keeps English and Arabic text', str_contains($guideBody, 'Medical workforce') && str_contains($guideBody, 'الممارسين'));

    $categoryCount = (int) $db->query("SELECT COUNT(*) FROM tutorial_categories WHERE slug = 'healthcare-practitioners'")->fetchColumn();
    $tutorialCount = (int) $db->query("SELECT COUNT(*) FROM tutorials WHERE slug LIKE 'healthcare-practitioners%'")->fetchColumn();
    $check($caseName . ': repeated ensure does not duplicate the category or tutorials', $categoryCount === 1 && $tutorialCount === 2);

    [$jsCode, $js] = $runJs($categoryRows($db), $healthcareId, $occupyFifteen ? 15 : null);
    $expectedTitle = 'Healthcare practitioners – Register a practitioner in RATEB ERP';
    $check($caseName . ': built-in Help Center content is selected by slug', $jsCode === 0 && ($js['builtin'][0] ?? '') === $expectedTitle);
    $check($caseName . ': Help Center shows the practitioner article for the resolved category', ($js['helpCenter'][0] ?? '') === $expectedTitle && (string) ($js['resolvedId'] ?? '') === (string) $healthcareId);
    $check($caseName . ': Chat Board topic shows the practitioner article', ($js['chat'][0] ?? '') === $expectedTitle);
    $check($caseName . ': numeric builtin bucket 15 is not the practitioner guide', ($js['numericBuiltinHasPractitioner'] ?? true) === false);
    if ($occupyFifteen) {
        $check($caseName . ': Help Center does not show practitioner articles for unrelated category 15', ($js['unrelated'] ?? ['x']) === []);
    }
}

$categoriesPhp = (string) file_get_contents($repo . '/api/help-center/categories.php');
$tutorialsPhp = (string) file_get_contents($repo . '/api/help-center/tutorials.php');
$widget = (string) file_get_contents($repo . '/js/chat-widget.js');
$helpJs = (string) file_get_contents($repo . '/js/help-center/help-center.js');
$check('category creation resolves healthcare-practitioners by slug', str_contains($categoriesPhp, 'help_center_ensure_healthcare_practitioners_category') && !str_contains($categoriesPhp, 'VALUES (15, NULL, ?, \'fa-user-doctor\''));
$check('tutorial seed resolves the practitioner category by slug', str_contains($tutorialsPhp, 'help_center_ensure_healthcare_practitioners_tutorials') && !str_contains($tutorialsPhp, 'content[15]'));
$check('chat board routes the practitioner topic by category slug', str_contains($widget, "categorySlugs: ['healthcare-practitioners']") && !str_contains($widget, "categoryIds: ['15']"));
$check('Help Center builtin selection uses the category slug helper', str_contains($helpJs, 'HelpCenterCategoryIdentity.tutorialsForCategory') && !str_contains($helpJs, 'HELP_CENTER_BUILTIN[15]'));

$admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
