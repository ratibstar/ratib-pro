<?php
declare(strict_types=1);

/**
 * HIS migration 0006 safety after restoring the historical SSH workflow.
 * File checks only. Does not connect to production or run a migration.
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

$workflow = (string) file_get_contents($repo . '/.github/workflows/his-production-migration-0006.yml');
$stopped = (string) file_get_contents($repo . '/.github/workflows/his-production-migrations.yml');
$ssh = (string) file_get_contents($repo . '/scripts/his-production-migrate-ssh.sh');
$remote = (string) file_get_contents($repo . '/scripts/his-production-migrate-remote.sh');
$cli = (string) file_get_contents($root . '/bin/his-migrate.php');
$runner = (string) file_get_contents($root . '/app/His/HisMigrationRunner.php');
$migration = (string) file_get_contents($root . '/migrations-his/0006_his_service_catalog_price_list.php');
$runbook = (string) file_get_contents($repo . '/docs/his/HIS-PRODUCTION-ROLLOUT-RUNBOOK.md');
$deploy = (string) file_get_contents($repo . '/.github/workflows/deploy.yml');

$check(str_contains($migration, 'his_service_catalog') && str_contains($migration, 'his_price_list'), '0006 creates the catalog and price list tables');
$check(!str_contains($migration, 'rateb_') && !str_contains($migration, 'admin_rateb') && !str_contains($migration, 'REFERENCES'), '0006 has no ERP table or cross-database reference');
$check(str_contains($migration, 'uq_his_service_code') && str_contains($migration, 'uq_his_price') && str_contains($migration, 'chk_his_price_currency'), '0006 declares the required unique keys and currency check');
$check(is_file($root . '/migrations-his/0006_his_service_catalog_price_list.php'), '0006 migration file remains in the repository');

$check(is_file($repo . '/.github/workflows/his-production-migration-0006.yml'), 'the 0006 migration workflow is present');
$check(!is_file($repo . '/scripts/his-production-migrate-0006-actions.sh'), 'the later 0006 GitHub-hosted database helper stays removed');
$check(str_contains($stopped, 'HIS_MIGRATE_SSH_* is stopped'), 'the HIS_MIGRATE_SSH production migration path is stopped');
$check(str_contains($workflow, 'workflow_dispatch:'), '0006 migration workflow is manually triggered');
$check(str_contains($workflow, '- dry-run') && str_contains($workflow, '- apply') && str_contains($workflow, "inputs.mode == 'apply'"), '0006 dispatch form offers dry-run and apply');
$check(str_contains($workflow, 'name: Apply HIS migration 0006') && str_contains($workflow, 'his-production-migrate-ssh.sh apply'), 'selecting apply starts the apply job');
$check(str_contains($workflow, 'secrets.DEPLOY_SSH_PRIVATE_KEY') && str_contains($workflow, 'his-production-migrate-ssh.sh'), '0006 workflow uses the deploy SSH connection');
$check(str_contains($ssh, 'DEPLOY_SSH_HOST') && str_contains($remote, 'bin/his-migrate.php'), 'helpers SSH with deploy secrets and run the existing HIS runner');
$check(str_contains($cli, '--status') && str_contains($cli, 'selectionState'), 'runner exposes a read-only migration status check');
$check(str_contains($runner, '0006_his_service_catalog_price_list.php') && str_contains($runner, 'uq_his_price'), 'runner verifies 0006 tables and indexes');
$check(str_contains($runbook, 'his-production-migration-0006.yml') && str_contains($runbook, 'DEPLOY_SSH_HOST'), 'runbook documents the 0006 workflow and deploy SSH secrets');
$check(!str_contains($runbook, 'RATEB_HIS_DB_HOST'), 'runbook does not document a direct database workflow');
$check(str_contains($deploy, 'name: Deploy PHP App (DirectAdmin rsync / cPanel)'), 'application deploy still uses the historical DirectAdmin workflow');
$check(str_contains($deploy, 'branches:') && str_contains($deploy, '- main'), 'application deploy still runs when main is updated');
$check(!str_contains($deploy, 'self-hosted') && !str_contains($workflow, 'self-hosted'), 'deploy and HIS migration workflows do not use a self-hosted runner');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
