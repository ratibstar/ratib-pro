<?php
declare(strict_types=1);

/**
 * HIS production migration workflow safety.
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

$stopped = (string) file_get_contents($repo . '/.github/workflows/his-production-migrations.yml');
$workflow = (string) file_get_contents($repo . '/.github/workflows/his-production-migration-0006.yml');
$deploy = (string) file_get_contents($repo . '/.github/workflows/deploy.yml');
$ssh = (string) file_get_contents($repo . '/scripts/his-production-migrate-ssh.sh');
$remote = (string) file_get_contents($repo . '/scripts/his-production-migrate-remote.sh');
$cli = (string) file_get_contents($root . '/bin/his-migrate.php');
$runbook = (string) file_get_contents($repo . '/docs/his/HIS-PRODUCTION-ROLLOUT-RUNBOOK.md');

$check(str_contains($stopped, 'HIS_MIGRATE_SSH_* is stopped'), 'the HIS_MIGRATE_SSH production migration path is stopped');
$check(!str_contains($stopped, 'secrets.HIS_MIGRATE_SSH_HOST') && !str_contains($stopped, 'his-production-migrate-ssh.sh'), 'the stopped workflow does not open the retired SSH path');
$check(str_contains($workflow, 'workflow_dispatch:'), '0006 workflow is manually triggered');
$check(!str_contains($workflow, 'push:') && !str_contains($workflow, 'pull_request:'), '0006 workflow does not run on push or pull request');
$check(str_contains($workflow, 'default: dry-run') && str_contains($workflow, '- dry-run') && str_contains($workflow, '- apply'), '0006 workflow dispatch offers dry-run and apply');
$check(str_contains($workflow, "inputs.mode == 'dry-run'") && str_contains($workflow, 'name: Dry-run HIS migration 0006'), 'dry-run mode runs only the dry-run job');
$check(str_contains($workflow, "inputs.mode == 'apply'") && str_contains($workflow, 'name: Apply HIS migration 0006') && !str_contains($workflow, 'needs: dry-run'), 'apply mode runs the apply job instead of the dry-run job');
$check(str_contains($workflow, 'his-production-migrate-ssh.sh dry-run 0006_his_service_catalog_price_list.php')
    && str_contains($workflow, 'his-production-migrate-ssh.sh apply 0006_his_service_catalog_price_list.php')
    && strpos($workflow, 'his-production-migrate-ssh.sh apply 0006_his_service_catalog_price_list.php')
        > strpos($workflow, "inputs.mode == 'apply'"), 'apply job dry-runs first, then applies 0006');
$check(str_contains($workflow, 'run-name: "HIS 0006 ${{ inputs.mode }}"'), 'workflow run title shows the selected mode');
$check(str_contains($workflow, 'environment: rateb.sa'), '0006 workflow uses the same rateb.sa environment as deploy');
$check(str_contains($workflow, 'secrets.DEPLOY_SSH_HOST || secrets.SSH_HOST')
    && str_contains($workflow, 'secrets.DEPLOY_SSH_USER || secrets.SSH_USER')
    && str_contains($workflow, 'secrets.DEPLOY_SSH_PRIVATE_KEY || secrets.SSH_PRIVATE_KEY')
    && str_contains($workflow, 'secrets.DEPLOY_REMOTE_BASE || secrets.CPANEL_SFTP_REMOTE_DIR'), '0006 workflow reads the same SSH secrets as the deploy workflow');
$check(str_contains($deploy, 'secrets.DEPLOY_SSH_HOST || secrets.SSH_HOST')
    && str_contains($deploy, 'secrets.DEPLOY_SSH_PRIVATE_KEY || secrets.SSH_PRIVATE_KEY'), 'deploy workflow still declares the SSH secrets reused by 0006');
$check(!str_contains($workflow, 'HIS_MIGRATE_SSH_'), '0006 workflow does not use HIS_MIGRATE_SSH secrets');
$check(str_contains($workflow, 'secrets.RATEB_HIS_MIGRATOR_USER') && str_contains($workflow, 'secrets.RATEB_HIS_MIGRATOR_PASS'), '0006 workflow reads the existing migrator secrets');
$check(!preg_match('/RATEB_HIS_MIGRATOR_PASS:\s*[\'\"][^$]/', $workflow), 'workflow file contains no migrator password value');
$check(!str_contains($workflow, 'BEGIN OPENSSH PRIVATE KEY') && !str_contains($ssh, 'BEGIN OPENSSH PRIVATE KEY'), 'workflow and helper contain no private key material');
$check(str_contains($workflow, 'admin_his') && str_contains($workflow, '0006_his_service_catalog_price_list.php'), '0006 workflow targets admin_his and migration 0006');
$check(str_contains($workflow, 'GITHUB_STEP_SUMMARY') && str_contains($workflow, 'Dry-run result'), 'workflow writes a credential-free summary');
$check(!str_contains($ssh, 'echo "$RATEB_HIS_MIGRATOR_PASS"'), 'helpers never echo the migrator password');

$check(str_contains($ssh, 'Missing required secret'), 'SSH helper fails closed when a required secret is missing');
$check(str_contains($ssh, 'admin_rateb_his_mig'), 'SSH helper requires the dedicated migrator account');
$check(str_contains($ssh, 'DEPLOY_SSH_HOST') && str_contains($ssh, 'StrictHostKeyChecking=accept-new') && str_contains($ssh, 'IdentitiesOnly=yes'), 'SSH helper uses the deploy connection options');
$check(str_contains($ssh, 'bash -s') && str_contains($ssh, 'RATEB_HIS_MIGRATOR_PASS=%q'), 'SSH helper sends credentials on stdin rather than the remote command line');
$check(!str_contains($ssh, 'HIS_MIGRATE_SSH_HOST') && !str_contains($ssh, 'RATEB_HIS_DB_PASS') && !str_contains($ssh, 'MYSQL_ROOT'), 'SSH helper does not use the retired host secret or application database credentials');

$check(str_contains($remote, 'bin/his-migrate.php'), 'remote helper uses the existing HIS migration runner');
$check(str_contains($remote, 'RATEB_HIS_DB_NAME=admin_his'), 'remote helper forces the HIS database name');
$check(str_contains($remote, '--identity') && str_contains($remote, '--dry-run') && str_contains($remote, '--verify'), 'remote helper checks identity, dry-run, and verification');
$check(str_contains($remote, 'RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1') && str_contains($remote, 'HIS_MIGRATE_APPLY_APPROVED'), 'remote helper sets the production apply flag only in the approved apply path');
$check(str_contains($remote, 'admin_rateb_his_app') && str_contains($remote, 'root'), 'remote helper rejects the application account and root');

$check(str_contains($cli, '--only=') && str_contains($cli, '--identity') && str_contains($cli, '--verify'), 'existing runner accepts selected migration, identity, and verify flags');
$check(str_contains($workflow, "github.ref == 'refs/heads/main'") && str_contains($workflow, 'HIS production migrations run only from main'), 'production migration jobs run only from main');
$check(str_contains($remote, 'RATEB_ENV=production'), 'remote helper forces the production environment so apply fail-closes');
$check(str_contains($cli, 'RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') && str_contains($cli, '$readOnly'), 'production apply still requires the approval flag');
$check(str_contains($runbook, 'his-production-migration-0006.yml') && str_contains($runbook, 'DEPLOY_SSH_HOST'), 'runbook documents the 0006 workflow and deploy SSH secrets');
$check(str_contains($runbook, 'Emergency stop') && str_contains($runbook, 'Rollback'), 'runbook documents emergency stop and rollback');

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
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0006_his_service_catalog_price_list.php'],
    []
);
$check($missingCode !== 0 && str_contains($missingOut, 'Missing required secret'), 'SSH helper refuses to start without deploy secrets');
$check(!str_contains($missingOut, 'BEGIN ') && !preg_match('/password=/i', $missingOut), 'missing-secret failure prints no credential values');

[$trimCode, $trimOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0006_his_service_catalog_price_list.php'],
    [
        'DEPLOY_SSH_HOST' => '127.0.0.1',
        'DEPLOY_SSH_USER' => 'admin',
        'DEPLOY_SSH_PORT' => '1',
        'DEPLOY_SSH_PRIVATE_KEY' => 'not-a-real-key',
        'RATEB_HIS_MIGRATOR_USER' => "admin_rateb_his_mig\n",
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($trimCode !== 0 && !str_contains($trimOut, 'must be admin_rateb_his_mig') && !str_contains($trimOut, 'Missing required secret'), 'SSH helper accepts the dedicated migrator account after trimming surrounding whitespace');
$check(!str_contains($trimOut, 'planted-secret-value'), 'trimmed-username check prints no migrator password');

[$wrongCode, $wrongOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0006_his_service_catalog_price_list.php'],
    [
        'DEPLOY_SSH_HOST' => 'example.invalid',
        'DEPLOY_SSH_USER' => 'admin',
        'DEPLOY_SSH_PRIVATE_KEY' => 'not-a-real-key',
        'RATEB_HIS_MIGRATOR_USER' => "admin_rateb_his_app\n",
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($wrongCode !== 0 && str_contains($wrongOut, 'must be admin_rateb_his_mig'), 'SSH helper still refuses a non-migrator account after trimming');
$check(!str_contains($wrongOut, 'planted-secret-value'), 'wrong-account refusal prints no migrator password');

[$otherCode, $otherOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    [
        'DEPLOY_SSH_HOST' => 'example.invalid',
        'DEPLOY_SSH_USER' => 'admin',
        'DEPLOY_SSH_PRIVATE_KEY' => 'not-a-real-key',
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($otherCode !== 0 && str_contains($otherOut, '0006 only'), 'SSH helper refuses a migration other than 0006');
$check(!str_contains($otherOut, 'planted-secret-value'), 'other-migration refusal prints no migrator password');

$fakeRoot = sys_get_temp_dir() . '/his-migrate-fake-root';
@mkdir($fakeRoot . '/rateb-erp/bin', 0700, true);
file_put_contents($fakeRoot . '/rateb-erp/bin/his-migrate.php', "<?php\nfwrite(STDERR, \"fake runner should not apply\\n\");\nexit(0);\n");
[$applyCode, $applyOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-remote.sh', 'apply', '0006_his_service_catalog_price_list.php'],
    [
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
        'HIS_MIGRATE_REMOTE_BASE' => $fakeRoot,
        'HIS_MIGRATE_APPLY_APPROVED' => '0',
    ]
);
$check($applyCode !== 0 && str_contains($applyOut, 'approved apply step'), 'remote helper refuses apply without the approved apply flag');
$check(!str_contains($applyOut, 'planted-secret-value'), 'remote apply refusal prints no migrator password');

[$appCode, $appOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-remote.sh', 'dry-run', '0006_his_service_catalog_price_list.php'],
    [
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_app',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($appCode !== 0 && str_contains($appOut, 'application account'), 'remote helper refuses the HIS application account');
$check(!str_contains($appOut, 'planted-secret-value'), 'application-account refusal prints no migrator password');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
