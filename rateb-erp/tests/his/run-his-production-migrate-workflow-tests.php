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

$workflow = (string) file_get_contents($repo . '/.github/workflows/his-production-migrations.yml');
$ssh = (string) file_get_contents($repo . '/scripts/his-production-migrate-ssh.sh');
$remote = (string) file_get_contents($repo . '/scripts/his-production-migrate-remote.sh');
$cli = (string) file_get_contents($root . '/bin/his-migrate.php');
$runbook = (string) file_get_contents($repo . '/docs/his/HIS-PRODUCTION-ROLLOUT-RUNBOOK.md');

$check(str_contains($workflow, 'workflow_dispatch:'), 'workflow is manually triggered');
$check(!str_contains($workflow, 'push:') && !str_contains($workflow, 'pull_request:'), 'workflow does not run on push or pull request');
$check(str_contains($workflow, 'migration:') && str_contains($workflow, 'mode:') && str_contains($workflow, 'target:'), 'workflow requires target, migration, and mode inputs');
$check(str_contains($workflow, 'dry-run') && str_contains($workflow, 'apply'), 'workflow separates dry-run and apply modes');
$check(str_contains($workflow, 'environment: his-production-migrations'), 'apply job uses the protected his-production-migrations environment');
$check(str_contains($workflow, 'needs: dry-run'), 'apply job depends on a successful dry-run');
$check(str_contains($workflow, "inputs.mode == 'apply'"), 'apply job runs only when apply mode is selected');
$check(str_contains($workflow, 'group: his-production-migrations') && str_contains($workflow, 'cancel-in-progress: false'), 'workflow serializes production migrations');
$check(str_contains($workflow, 'secrets.HIS_MIGRATE_SSH_PRIVATE_KEY')
    && str_contains($workflow, 'secrets.HIS_MIGRATE_SSH_HOST')
    && str_contains($workflow, 'secrets.HIS_MIGRATE_SSH_USER')
    && str_contains($workflow, 'secrets.RATEB_HIS_MIGRATOR_USER')
    && str_contains($workflow, 'secrets.RATEB_HIS_MIGRATOR_PASS'), 'workflow reads SSH and migrator credentials from GitHub secrets');
$check(!preg_match('/RATEB_HIS_MIGRATOR_PASS:\s*[\'\"][^$]/', $workflow), 'workflow file contains no migrator password value');
$check(!str_contains($workflow, 'BEGIN OPENSSH PRIVATE KEY') && !str_contains($ssh, 'BEGIN OPENSSH PRIVATE KEY'), 'workflow and helper contain no private key material');
$check(str_contains($workflow, 'admin_his') && str_contains($workflow, 'ERP database names are refused'), 'workflow refuses any target other than admin_his');
$check(str_contains($workflow, 'GITHUB_STEP_SUMMARY') && str_contains($workflow, 'Dry-run result') && str_contains($workflow, 'Verification result'), 'workflow writes a credential-free summary');
$check(!str_contains($workflow, 'echo "$RATEB_HIS_MIGRATOR_PASS"') && !str_contains($ssh, 'echo "$RATEB_HIS_MIGRATOR_PASS"'), 'helpers never echo the migrator password');

$check(str_contains($ssh, 'Missing required secret'), 'SSH helper fails closed when a required secret is missing');
$check(str_contains($ssh, 'admin_rateb_his_mig'), 'SSH helper requires the dedicated migrator account');
$check(str_contains($ssh, 'bash -s') && str_contains($ssh, 'RATEB_HIS_MIGRATOR_PASS=%q'), 'SSH helper sends credentials on stdin rather than the remote command line');
$check(!str_contains($ssh, 'RATEB_HIS_DB_PASS') && !str_contains($ssh, 'MYSQL_ROOT'), 'SSH helper does not use application or root database credentials');

$check(str_contains($remote, 'bin/his-migrate.php'), 'remote helper uses the existing HIS migration runner');
$check(str_contains($remote, 'RATEB_HIS_DB_NAME=admin_his'), 'remote helper forces the HIS database name');
$check(str_contains($remote, '--identity') && str_contains($remote, '--dry-run') && str_contains($remote, '--verify'), 'remote helper checks identity, dry-run, and verification');
$check(str_contains($remote, 'RATEB_HIS_MIGRATE_ALLOW_PRODUCTION=1') && str_contains($remote, 'HIS_MIGRATE_APPLY_APPROVED'), 'remote helper sets the production apply flag only in the approved apply path');
$check(str_contains($remote, 'admin_rateb_his_app') && str_contains($remote, 'root'), 'remote helper rejects the application account and root');
$check(!str_contains($remote, 'admin_rateb-erp') || str_contains($remote, 'admin_his'), 'remote helper targets admin_his');

$check(str_contains($cli, '--only=') && str_contains($cli, '--identity') && str_contains($cli, '--verify'), 'existing runner accepts selected migration, identity, and verify flags');
$check(str_contains($workflow, "github.ref == 'refs/heads/main'") && str_contains($workflow, 'HIS production migrations run only from main'), 'production migration jobs run only from main');
$check(str_contains($ssh, '167.233.71.107') && str_contains($ssh, 'documented production host'), 'SSH helper pins the documented production host');
$check(str_contains($remote, 'RATEB_ENV=production'), 'remote helper forces the production environment so apply fail-closes');
$check(str_contains($cli, 'RATEB_HIS_MIGRATE_ALLOW_PRODUCTION') && str_contains($cli, '$readOnly'), 'production apply still requires the approval flag');
$check(str_contains($runbook, 'his-production-migrations') && str_contains($runbook, 'HIS_MIGRATE_SSH_PRIVATE_KEY'), 'runbook documents the protected environment and required secrets');
$check(str_contains($runbook, 'Emergency stop') && str_contains($runbook, 'Rollback'), 'runbook documents emergency stop and rollback');

$missing = [];
$proc = proc_open(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $repo,
    ['PATH' => getenv('PATH') ?: '/usr/bin']
);
$out = '';
$code = 1;
if (is_resource($proc)) {
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
}
$check($code !== 0 && str_contains($out, 'Missing required secret'), 'SSH helper refuses to start without secrets');
$check(!str_contains($out, 'BEGIN ') && !preg_match('/password=/i', $out), 'missing-secret failure prints no credential values');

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

[$hostCode, $hostOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    [
        'HIS_MIGRATE_SSH_HOST' => 'example.invalid',
        'HIS_MIGRATE_SSH_USER' => 'admin',
        'HIS_MIGRATE_SSH_PRIVATE_KEY' => 'not-a-real-key',
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($hostCode !== 0 && str_contains($hostOut, 'documented production host'), 'SSH helper refuses an undocumented host');
$check(!str_contains($hostOut, 'planted-secret-value'), 'undocumented-host failure prints no migrator password');

[$trimCode, $trimOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0006_his_service_catalog_price_list.php'],
    [
        'HIS_MIGRATE_SSH_HOST' => 'example.invalid',
        'HIS_MIGRATE_SSH_USER' => 'admin',
        'HIS_MIGRATE_SSH_PRIVATE_KEY' => 'not-a-real-key',
        'RATEB_HIS_MIGRATOR_USER' => "admin_rateb_his_mig\n",
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($trimCode !== 0 && str_contains($trimOut, 'documented production host') && !str_contains($trimOut, 'must be admin_rateb_his_mig'), 'SSH helper accepts the dedicated migrator account after trimming surrounding whitespace');
$check(!str_contains($trimOut, 'planted-secret-value'), 'trimmed-username check prints no migrator password');

[$wrongCode, $wrongOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0006_his_service_catalog_price_list.php'],
    [
        'HIS_MIGRATE_SSH_HOST' => 'example.invalid',
        'HIS_MIGRATE_SSH_USER' => 'admin',
        'HIS_MIGRATE_SSH_PRIVATE_KEY' => 'not-a-real-key',
        'RATEB_HIS_MIGRATOR_USER' => "admin_rateb_his_app\n",
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($wrongCode !== 0 && str_contains($wrongOut, 'must be admin_rateb_his_mig'), 'SSH helper still refuses a non-migrator account after trimming');
$check(!str_contains($wrongOut, 'planted-secret-value'), 'wrong-account refusal prints no migrator password');

$fakeRoot = sys_get_temp_dir() . '/his-migrate-fake-root';
@mkdir($fakeRoot . '/rateb-erp/bin', 0700, true);
file_put_contents($fakeRoot . '/rateb-erp/bin/his-migrate.php', "<?php\nfwrite(STDERR, \"fake runner should not apply\\n\");\nexit(0);\n");
[$applyCode, $applyOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-remote.sh', 'apply', '0005_his_specialized_unit_types.php'],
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
    ['bash', $repo . '/scripts/his-production-migrate-remote.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    [
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_app',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    ]
);
$check($appCode !== 0 && str_contains($appOut, 'application account'), 'remote helper refuses the HIS application account');
$check(!str_contains($appOut, 'planted-secret-value'), 'application-account refusal prints no migrator password');

echo $failed === 0 ? "ALL PASSED ({$passed})\n" : "FAILED {$failed} / " . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
