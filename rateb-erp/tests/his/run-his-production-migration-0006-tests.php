<?php
declare(strict_types=1);

/**
 * HIS production migration 0006 GitHub Actions safety.
 * File and process checks only. Does not connect to production or run a migration.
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
$helper = (string) file_get_contents($repo . '/scripts/his-production-migrate-0006-actions.sh');
$cli = (string) file_get_contents($root . '/bin/his-migrate.php');
$runner = (string) file_get_contents($root . '/app/His/HisMigrationRunner.php');
$migration = (string) file_get_contents($root . '/migrations-his/0006_his_service_catalog_price_list.php');
$runbook = (string) file_get_contents($repo . '/docs/his/HIS-PRODUCTION-ROLLOUT-RUNBOOK.md');

$check(str_contains($migration, 'his_service_catalog') && str_contains($migration, 'his_price_list'), '0006 creates the catalog and price list tables');
$check(!str_contains($migration, 'rateb_') && !str_contains($migration, 'admin_rateb') && !str_contains($migration, 'REFERENCES'), '0006 has no ERP table or cross-database reference');
$check(str_contains($migration, 'uq_his_service_code') && str_contains($migration, 'uq_his_price') && str_contains($migration, 'chk_his_price_currency'), '0006 declares the required unique keys and currency check');

$check(str_contains($workflow, 'workflow_dispatch:'), '0006 workflow is manually triggered');
$check(!str_contains($workflow, 'push:') && !str_contains($workflow, 'pull_request:'), '0006 workflow does not run on push or pull request');
$check(str_contains($workflow, '0006_his_service_catalog_price_list.php') && !preg_match('/^\s+migration:/m', $workflow), '0006 workflow pins the service catalog migration');
$check(str_contains($workflow, 'admin_his') && str_contains($workflow, 'ERP database: not used'), '0006 workflow targets admin_his and records that ERP is unused');
$check(str_contains($workflow, 'environment: his-production-migrations'), '0006 apply job uses the protected environment');
$check(str_contains($workflow, 'needs: dry-run') && str_contains($workflow, "inputs.mode == 'apply'"), '0006 apply waits for a successful dry-run and apply mode');
$check(str_contains($workflow, "github.ref == 'refs/heads/main'"), '0006 production jobs run only from main');
$check(substr_count($workflow, 'runs-on: [self-hosted, linux, his-production]') === 2, '0006 dry-run and apply jobs use the hosting self-hosted runner');
$check(str_contains($workflow, 'runs-on: ubuntu-latest') && str_contains($workflow, 'Refuse non-main refs'), '0006 non-main gate stays on a GitHub-hosted runner');
$check(str_contains($workflow, 'secrets.RATEB_HIS_MIGRATOR_USER')
    && str_contains($workflow, 'secrets.RATEB_HIS_MIGRATOR_PASS')
    && !str_contains($workflow, 'secrets.RATEB_HIS_DB_HOST'), '0006 workflow reads migrator secrets and does not require a remote HIS host secret');
$check(!str_contains($workflow, 'HIS_MIGRATE_SSH_') && !str_contains($workflow, 'appleboy/ssh') && !str_contains($helper, 'ssh '), '0006 workflow and helper do not use SSH');
$check(!str_contains($workflow, 'RATEB_HIS_DB_USER') && !str_contains($workflow, 'RATEB_HIS_DB_PASS') && str_contains($helper, 'unset RATEB_HIS_DB_USER RATEB_HIS_DB_PASS'), '0006 workflow does not use the HIS application account');
$check(!str_contains($workflow, 'admin_rateb-erp') && !str_contains($helper, 'admin_rateb-erp'), '0006 workflow never names the ERP database as a target');
$check(!preg_match('/RATEB_HIS_MIGRATOR_PASS:\s*[\'\"][^$]/', $workflow), '0006 workflow file contains no migrator password value');
$check(str_contains($workflow, 'GITHUB_STEP_SUMMARY') && str_contains($workflow, 'Verification result'), '0006 workflow writes a credential-free summary');
$check(!str_contains($workflow, 'setup-php'), '0006 self-hosted jobs use the PHP already installed on the hosting runner');

$check(str_contains($helper, 'admin_rateb_his_mig'), '0006 helper requires the dedicated migrator account');
$check(str_contains($helper, 'RATEB_HIS_DB_NAME=admin_his'), '0006 helper forces the HIS database name');
$check(str_contains($helper, 'RATEB_HIS_DB_HOST=127.0.0.1') && str_contains($helper, 'RATEB_HIS_DB_PORT=3306'), '0006 helper connects to local MariaDB on the hosting runner');
$check(str_contains($helper, 'RUNNER_ENVIRONMENT') && str_contains($helper, 'self-hosted'), '0006 helper refuses a GitHub-hosted runner');
$check(str_contains($helper, '--identity') && str_contains($helper, '--status') && str_contains($helper, '--dry-run') && str_contains($helper, '--verify'), '0006 helper checks identity, status, dry-run, and verification');
$check(str_contains($helper, 'already applied') && str_contains($helper, 'HIS_MIGRATE_APPLY_APPROVED'), '0006 helper is idempotent and requires the approved apply flag');
$check(str_contains($helper, 'unset RATEB_HIS_DB_USER RATEB_HIS_DB_PASS'), '0006 helper drops application database credentials');
$check(!str_contains($helper, 'echo "$RATEB_HIS_MIGRATOR_PASS"') && str_contains($helper, '::add-mask::'), '0006 helper masks secrets and never echoes the password');

$check(str_contains($cli, '--status') && str_contains($cli, 'selectionState'), 'runner exposes a read-only migration status check');
$check(str_contains($runner, '0006_his_service_catalog_price_list.php') && str_contains($runner, 'uq_his_price'), 'runner verifies 0006 tables and indexes');
$check(str_contains($runbook, 'his-production-migration-0006.yml') && str_contains($runbook, 'self-hosted') && str_contains($runbook, '127.0.0.1'), 'runbook documents the 0006 self-hosted workflow and local database host');

$run = static function (array $cmd, array $env) use ($repo): array {
    $pipes = [];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $repo, $env + ['PATH' => getenv('PATH') ?: '/usr/bin']);
    $text = '';
    $status = 1;
    if (is_resource($proc)) {
        $text = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($proc);
    }

    return [$status, $text];
};

[$missingCode, $missingOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-0006-actions.sh', 'dry-run'],
    ['PATH' => getenv('PATH') ?: '/usr/bin']
);
$check($missingCode !== 0 && str_contains($missingOut, 'Missing required secret'), '0006 helper refuses to start without secrets');
$check(!preg_match('/password=/i', $missingOut), 'missing-secret failure prints no credential values');

[$appCode, $appOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-0006-actions.sh', 'dry-run'],
    [
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_app',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($appCode !== 0 && str_contains($appOut, 'admin_rateb_his_mig'), '0006 helper refuses the HIS application account');
$check(!str_contains($appOut, 'planted-secret-value'), 'application-account refusal prints no password');

[$remoteCode, $remoteOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-0006-actions.sh', 'dry-run'],
    [
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
        'RATEB_HIS_DB_HOST' => 'his-db.example.invalid',
    ]
);
$check($remoteCode !== 0 && str_contains($remoteOut, 'accepts only the local database host'), '0006 helper refuses a remote database host');
$check(!str_contains($remoteOut, 'planted-secret-value') && !str_contains($remoteOut, 'his-db.example.invalid'), 'remote-host refusal prints no password or host');

[$hostedCode, $hostedOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-0006-actions.sh', 'dry-run'],
    [
        'GITHUB_ACTIONS' => 'true',
        'RUNNER_ENVIRONMENT' => 'github-hosted',
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($hostedCode !== 0 && str_contains($hostedOut, 'self-hosted hosting runner'), '0006 helper refuses a GitHub-hosted runner');
$hostedVisible = preg_replace('/^::add-mask::.*$/m', '', $hostedOut) ?? $hostedOut;
$check(!str_contains($hostedVisible, 'planted-secret-value'), 'GitHub-hosted refusal prints no migrator password');

[$applyCode, $applyOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-0006-actions.sh', 'apply'],
    [
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
        'RATEB_HIS_DB_HOST' => 'his-db.example.invalid',
        'HIS_MIGRATE_APPLY_APPROVED' => '0',
    ]
);
$check($applyCode !== 0 && str_contains($applyOut, 'accepts only the local database host'), '0006 helper refuses apply against a remote database host');
$check(!str_contains($applyOut, 'planted-secret-value'), 'failed apply attempt prints no password');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
