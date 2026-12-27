<?php
declare(strict_types=1);

/**
 * HIS migrator credential documentation and operator preflight wording.
 * Does not connect to production, create accounts, or run migrations.
 */

$root = dirname(__DIR__, 2);
$repo = dirname($root);
$failed = 0;
$passed = 0;
$check = static function (bool $ok, string $label) use (&$failed, &$passed): void {
    if ($ok) {
        $passed++;
        echo "PASS  {$label}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$label}\n";
};

require_once $root . '/app/Core/Bootstrap.php';
Rateb\App\Core\Bootstrap::init($root);

$article = null;
foreach (Rateb\App\Services\Help\HelpContentBuilder::articles() as $row) {
    if (($row['slug'] ?? '') === 'his-migration-credentials') {
        $article = $row;
    }
}
$check(is_array($article) && ($article['audience'] ?? '') === 'all', 'help center publishes the migrator guide without exposing credential values');
$check(is_array($article) && str_contains((string) ($article['sections']['what']['en'] ?? ''), 'his_migrator_user_required'), 'help center explains the migrator username error');
$check(is_array($article) && str_contains(implode(' ', $article['sections']['mistakes']['en'] ?? []), 'application account'), 'help center forbids granting the application account migration privileges');

$assistant = new Rateb\App\Services\Help\HelpAssistantService();
$answer = $assistant->ask('Why does HIS migration stop with his_migrator_user_required?', ['locale' => 'en', 'route' => 'admin/his']);
$check(($answer['has_answer'] ?? false) === true && (string) (($answer['article']['slug'] ?? '')) === 'his-migration-credentials', 'intelligent assistant answers the migrator credential error from the help center');

$chat = (string) file_get_contents($repo . '/js/help-center/help-center-builtin-content.js');
$widget = (string) file_get_contents($repo . '/js/chat-widget.js');
$seed = (string) file_get_contents($repo . '/api/help-center/seed-tutorial-content.php');
$agent = (string) file_get_contents($root . '/config/agent.php');
$check(str_contains($chat, 'builtin-healthcare-practitioners-2') && str_contains($chat, 'HIS migration credentials stay out of chat'), 'chat board builtin guide keeps migrator passwords out of chat');
$check(str_contains($widget, "id: 'his_migration'") && str_contains($widget, "categorySlugs: ['healthcare-practitioners']"), 'chat board migrator topic uses the existing healthcare category slug');
$check(str_contains($seed, 'healthcare-his-migration-credentials') && str_contains($seed, 'Do not paste a database password into chat'), 'help center seed includes the migrator credential guide');
$check(str_contains($agent, 'his_migrator_user_required') && str_contains($agent, 'Never ask for, repeat, or store a database password'), 'RATEB AI instructions refuse to collect a database password');

$runbook = (string) file_get_contents($repo . '/docs/his/HIS-PRODUCTION-ROLLOUT-RUNBOOK.md');
$check(str_contains($runbook, 'his-migrate-preflight.php') && str_contains($runbook, 'prove the migrator account is missing'), 'runbook separates a missing shell variable from a missing database account');
$check(str_contains($runbook, 'his-production-migrations') && str_contains($runbook, 'admin_rateb_his_mig'), 'runbook documents the approved production migration workflow and dedicated migrator account');
$check(str_contains($runbook, 'HIS_MIGRATE_SSH_KNOWN_HOSTS') && str_contains($runbook, 'Environment secrets') && str_contains($runbook, 'independent of that migration SSH session'), 'runbook documents the pinned host key and environment-only migration secrets');
$check(!str_contains($runbook, '**Repository secrets**'), 'runbook no longer stores migration credentials as repository secrets');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
