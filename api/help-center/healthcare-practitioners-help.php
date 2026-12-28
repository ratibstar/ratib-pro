<?php
/**
 * Healthcare practitioner Help Center identity.
 * The category is the slug healthcare-practitioners. Database ids are resolved from that slug.
 */

declare(strict_types=1);

require_once __DIR__ . '/seed-tutorial-content.php';

function help_center_healthcare_practitioners_slug(): string
{
    return 'healthcare-practitioners';
}

function help_center_category_id_by_slug(PDO $conn, string $slug): int
{
    $stmt = $conn->prepare('SELECT id FROM tutorial_categories WHERE slug = ? LIMIT 1');
    $stmt->execute([$slug]);

    return (int) $stmt->fetchColumn();
}

function help_center_ensure_healthcare_practitioners_category(PDO $conn): int
{
    $slug = help_center_healthcare_practitioners_slug();
    $categoryId = help_center_category_id_by_slug($conn, $slug);
    if ($categoryId < 1) {
        try {
            $insert = $conn->prepare(
                "INSERT INTO tutorial_categories (parent_id, slug, icon, display_order, status)
                 VALUES (NULL, ?, 'fa-user-doctor', 15, 'active')"
            );
            $insert->execute([$slug]);
        } catch (Throwable $e) {
            error_log('help_center_ensure_healthcare_practitioners_category: ' . $e->getMessage());
        }
        $categoryId = help_center_category_id_by_slug($conn, $slug);
    }
    if ($categoryId > 0) {
        help_center_upsert_healthcare_practitioner_category_translations($conn, $categoryId);
    }

    return $categoryId;
}

function help_center_upsert_healthcare_practitioner_category_translations(PDO $conn, int $categoryId): void
{
    if ($categoryId < 1) {
        return;
    }
    $slugStmt = $conn->prepare('SELECT slug FROM tutorial_categories WHERE id = ? LIMIT 1');
    $slugStmt->execute([$categoryId]);
    if ((string) $slugStmt->fetchColumn() !== help_center_healthcare_practitioners_slug()) {
        return;
    }

    $rows = [
        'en' => [
            'Healthcare practitioners',
            'Review shared foundation, facilities, notifications, healthcare roles, cost center mapping and reporting, cost allocation, the clinical workforce overview, and practitioner setup. These guides do not open patient charts.',
        ],
        'ar' => [
            'الممارسون في النظام الصحي',
            'مراجعة الأساس المشترك والمنشآت والإشعارات وأدوار النظام الصحي وربط مراكز التكلفة وتقريرها وتوزيع التكاليف ونظرة الكادر الطبي وإعداد الممارسين. هذه الشروحات لا تفتح ملفات المرضى.',
        ],
    ];
    $stmt = $conn->prepare(
        "INSERT INTO tutorial_category_translations (category_id, language_code, name, description)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description)"
    );
    foreach ($rows as $language => $text) {
        $stmt->execute([$categoryId, $language, $text[0], $text[1]]);
    }
}

function help_center_ensure_healthcare_practitioners_tutorials(PDO $conn): void
{
    $categoryId = help_center_ensure_healthcare_practitioners_category($conn);
    if ($categoryId < 1) {
        return;
    }

    $find = $conn->prepare('SELECT id FROM tutorials WHERE slug = ? LIMIT 1');
    $insertTutorial = $conn->prepare(
        "INSERT INTO tutorials (category_id, slug, difficulty_level, estimated_time, status, featured)
         VALUES (?, ?, 'beginner', ?, 'published', 0)"
    );
    $insertLanguage = $conn->prepare(
        "INSERT INTO tutorial_languages (tutorial_id, language_code, title, overview, content, overview_text, content_text)
         VALUES (?, 'en', ?, ?, ?, ?, ?)"
    );

    $guides = [];
    if (function_exists('help_center_healthcare_practitioners_tutorials')) {
        $guides = array_merge($guides, help_center_healthcare_practitioners_tutorials());
    }
    if (function_exists('help_center_healthcare_workforce_tutorials')) {
        $guides = array_merge($guides, help_center_healthcare_workforce_tutorials());
    }
    if (function_exists('help_center_healthcare_facility_tutorials')) {
        $guides = array_merge($guides, help_center_healthcare_facility_tutorials());
    }
    if (function_exists('help_center_his_migration_credential_tutorials')) {
        $guides = array_merge($guides, help_center_his_migration_credential_tutorials());
    }
    foreach ($guides as $guide) {
        $slug = (string) ($guide['slug'] ?? '');
        if ($slug === '') {
            continue;
        }
        $find->execute([$slug]);
        if ((int) $find->fetchColumn() > 0) {
            continue;
        }
        $insertTutorial->execute([
            $categoryId,
            $slug,
            (int) ($guide['minutes'] ?? 5),
        ]);
        $tutorialId = (int) $conn->lastInsertId();
        if ($tutorialId < 1) {
            continue;
        }
        $title = (string) ($guide['title'] ?? '');
        $overview = (string) ($guide['overview'] ?? '');
        $content = (string) ($guide['content'] ?? '');
        $insertLanguage->execute([
            $tutorialId,
            $title,
            $overview,
            $content,
            strip_tags($overview),
            strip_tags($content),
        ]);
    }
}
