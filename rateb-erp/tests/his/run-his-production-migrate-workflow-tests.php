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

$jobBlock = static function (string $workflow, string $job) : string {
    if (!preg_match('/^  ' . preg_quote($job, '/') . ':\n(.*?)(?=^  [A-Za-z0-9_-]+:|\z)/ms', $workflow, $match)) {
        return '';
    }

    return $match[1];
};

$dryRunJob = $jobBlock($workflow, 'dry-run');
$applyJob = $jobBlock($workflow, 'apply');
$gateJob = $jobBlock($workflow, 'gate');
$migrationSecrets = [
    'HIS_MIGRATE_SSH_PRIVATE_KEY',
    'HIS_MIGRATE_SSH_HOST',
    'HIS_MIGRATE_SSH_USER',
    'HIS_MIGRATE_SSH_KNOWN_HOSTS',
    'RATEB_HIS_MIGRATOR_USER',
    'RATEB_HIS_MIGRATOR_PASS',
];

$check(str_contains($workflow, 'workflow_dispatch:'), 'workflow is manually triggered');
$check(!str_contains($workflow, 'push:') && !str_contains($workflow, 'pull_request:'), 'workflow does not run on push or pull request');
$check(str_contains($workflow, 'migration:') && str_contains($workflow, 'mode:') && str_contains($workflow, 'target:'), 'workflow requires target, migration, and mode inputs');
$check(str_contains($workflow, 'dry-run') && str_contains($workflow, 'apply'), 'workflow separates dry-run and apply modes');
$check(str_contains($dryRunJob, 'environment: his-production-migrations'), 'dry-run job uses the protected his-production-migrations environment');
$check(str_contains($applyJob, 'environment: his-production-migrations'), 'apply job uses the protected his-production-migrations environment');
$check(substr_count($workflow, 'environment: his-production-migrations') === 2, 'only the dry-run and apply jobs use the protected environment');
$check($gateJob !== '' && !str_contains($gateJob, 'environment:') && !str_contains($gateJob, 'secrets.'), 'gate job has no environment and reads no migration secrets');
$check(str_contains($workflow, 'needs: dry-run'), 'apply job depends on a successful dry-run');
$check(str_contains($workflow, "inputs.mode == 'apply'"), 'apply job runs only when apply mode is selected');
$check(str_contains($workflow, 'group: his-production-migrations') && str_contains($workflow, 'cancel-in-progress: false'), 'workflow serializes production migrations');

$secretsOnlyInProtectedJobs = true;
foreach ($migrationSecrets as $secretName) {
    $needle = 'secrets.' . $secretName;
    if (!str_contains($dryRunJob, $needle) || !str_contains($applyJob, $needle) || str_contains($gateJob, $needle)) {
        $secretsOnlyInProtectedJobs = false;
    }
    if (substr_count($workflow, $needle) !== 2) {
        $secretsOnlyInProtectedJobs = false;
    }
}
$check($secretsOnlyInProtectedJobs, 'migration credentials and the pinned host key are read only inside the protected environment jobs');
$check(!str_contains($workflow, 'secrets.HIS_MIGRATE_SSH_PORT') && !str_contains($workflow, 'secrets.HIS_MIGRATE_REMOTE_BASE'), 'workflow does not read optional repository migration secrets');
$check(!preg_match('/RATEB_HIS_MIGRATOR_PASS:\s*[\'\"][^$]/', $workflow), 'workflow file contains no migrator password value');
$check(!str_contains($workflow, 'BEGIN OPENSSH PRIVATE KEY') && !str_contains($ssh, 'BEGIN OPENSSH PRIVATE KEY'), 'workflow and helper contain no private key material');
$check(str_contains($workflow, 'admin_his') && str_contains($workflow, 'ERP database names are refused'), 'workflow refuses any target other than admin_his');
$check(str_contains($workflow, 'GITHUB_STEP_SUMMARY') && str_contains($workflow, 'Dry-run result') && str_contains($workflow, 'Verification result'), 'workflow writes a credential-free summary');
$check(!str_contains($workflow, 'echo "$RATEB_HIS_MIGRATOR_PASS"') && !str_contains($ssh, 'echo "$RATEB_HIS_MIGRATOR_PASS"'), 'helpers never echo the migrator password');

$check(str_contains($ssh, 'Missing required secret'), 'SSH helper fails closed when a required secret is missing');
$check(str_contains($ssh, 'HIS_MIGRATE_SSH_KNOWN_HOSTS'), 'SSH helper requires the pinned production host key');
$check(str_contains($ssh, 'StrictHostKeyChecking=yes'), 'SSH helper requires a pinned host key match');
$check(!str_contains($ssh, 'StrictHostKeyChecking=no') && !str_contains($ssh, 'StrictHostKeyChecking=accept-new') && !str_contains($ssh, 'ssh-keyscan'), 'SSH helper never disables host-key checking or discovers a host key');
$check(str_contains($ssh, 'UserKnownHostsFile=') && str_contains($ssh, 'GlobalKnownHostsFile=/dev/null') && str_contains($ssh, 'UpdateHostKeys=no'), 'SSH helper trusts only the pinned known_hosts file');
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
$check(str_contains($runbook, 'his-production-migrations') && str_contains($runbook, 'HIS_MIGRATE_SSH_PRIVATE_KEY') && str_contains($runbook, 'HIS_MIGRATE_SSH_KNOWN_HOSTS'), 'runbook documents the protected environment and required secrets');
$check(str_contains($runbook, 'Environment secrets') && str_contains($runbook, 'delete that repository copy'), 'runbook requires environment secrets and removal of repository copies');
$check(str_contains($runbook, 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub') && str_contains($runbook, 'independent of that migration SSH session'), 'runbook documents independent host-key fingerprint verification');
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

$work = sys_get_temp_dir() . '/his-migrate-hostkey-' . bin2hex(random_bytes(4));
mkdir($work, 0700, true);
$keygen = static function (string $path): void {
    $cmd = ['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', $path, '-C', 'his-migrate-test'];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($proc)) {
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
};
$keygen($work . '/pinned');
$keygen($work . '/other');
$pinnedPublic = trim((string) file_get_contents($work . '/pinned.pub'));
$otherPublic = trim((string) file_get_contents($work . '/other.pub'));
$pinnedParts = preg_split('/\s+/', $pinnedPublic) ?: [];
$otherParts = preg_split('/\s+/', $otherPublic) ?: [];
$pinnedKnownHosts = '167.233.71.107 ' . ($pinnedParts[0] ?? '') . ' ' . ($pinnedParts[1] ?? '');
$otherKnownHosts = '167.233.71.107 ' . ($otherParts[0] ?? '') . ' ' . ($otherParts[1] ?? '');

$fakeBin = $work . '/bin';
mkdir($fakeBin, 0700, true);
$sshMarker = $work . '/ssh-invoked';
$stdinCapture = $work . '/ssh-stdin';
file_put_contents($fakeBin . '/ssh', <<<'BASH'
#!/bin/bash
set -euo pipefail
marker="${HIS_TEST_SSH_MARKER:?}"
capture="${HIS_TEST_SSH_STDIN:?}"
presented="${HIS_TEST_PRESENTED_KNOWN_HOSTS:?}"
printf 'invoked\n' > "$marker"
known=""
strict=""
while [ "$#" -gt 0 ]; do
  case "$1" in
    -o)
      shift
      case "${1:-}" in
        StrictHostKeyChecking=*) strict="${1#StrictHostKeyChecking=}" ;;
        UserKnownHostsFile=*) known="${1#UserKnownHostsFile=}" ;;
      esac
      ;;
    -i|-p) shift ;;
  esac
  shift || true
done
if [ "$strict" != "yes" ] || [ -z "$known" ] || [ ! -f "$known" ]; then
  echo "fake ssh refused missing pin enforcement" >&2
  exit 255
fi
if ! cmp -s "$known" <(printf '%s\n' "$presented"); then
  echo "Host key verification failed." >&2
  exit 255
fi
cat > "$capture"
exit 0
BASH
);
chmod($fakeBin . '/ssh', 0700);

$baseEnv = [
    'PATH' => $fakeBin . ':' . (getenv('PATH') ?: '/usr/bin'),
    'HOME' => $work,
    'HIS_MIGRATE_SSH_HOST' => '167.233.71.107',
    'HIS_MIGRATE_SSH_USER' => 'admin',
    'HIS_MIGRATE_SSH_PRIVATE_KEY' => 'not-a-real-key',
    'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
    'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
    'HIS_TEST_SSH_MARKER' => $sshMarker,
    'HIS_TEST_SSH_STDIN' => $stdinCapture,
    'HIS_TEST_PRESENTED_KNOWN_HOSTS' => $pinnedKnownHosts,
];

$resetSsh = static function () use ($sshMarker, $stdinCapture): void {
    @unlink($sshMarker);
    @unlink($stdinCapture);
};

[$missingCode, $missingOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    ['PATH' => $fakeBin . ':' . (getenv('PATH') ?: '/usr/bin'), 'HOME' => $work, 'HIS_TEST_SSH_MARKER' => $sshMarker, 'HIS_TEST_SSH_STDIN' => $stdinCapture, 'HIS_TEST_PRESENTED_KNOWN_HOSTS' => $pinnedKnownHosts]
);
$check($missingCode !== 0 && str_contains($missingOut, 'Missing required secret'), 'SSH helper refuses to start without secrets');
$check(!is_file($sshMarker), 'missing secrets prevent the SSH client from starting');
$check(!str_contains($missingOut, 'BEGIN ') && !preg_match('/password=/i', $missingOut) && !is_file($stdinCapture), 'missing-secret failure prints no credential values and transmits none');

$resetSsh();
[$noPinCode, $noPinOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    $baseEnv
);
$check($noPinCode !== 0 && str_contains($noPinOut, 'HIS_MIGRATE_SSH_KNOWN_HOSTS'), 'SSH helper refuses a missing pinned host key');
$check(!is_file($sshMarker) && !is_file($stdinCapture), 'missing pinned host key prevents SSH and credential transmission');
$check(!str_contains($noPinOut, 'planted-secret-value'), 'missing host-key failure prints no migrator password');

$resetSsh();
[$badPinCode, $badPinOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    $baseEnv + ['HIS_MIGRATE_SSH_KNOWN_HOSTS' => '167.233.71.107 ssh-ed25519 not-a-valid-host-key']
);
$check($badPinCode !== 0 && str_contains($badPinOut, 'malformed'), 'SSH helper refuses a malformed pinned host key');
$check(!is_file($sshMarker) && !is_file($stdinCapture), 'malformed pinned host key prevents SSH and credential transmission');
$check(!str_contains($badPinOut, 'planted-secret-value'), 'malformed host-key failure prints no migrator password');

$resetSsh();
[$wrongHostPinCode, $wrongHostPinOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    $baseEnv + ['HIS_MIGRATE_SSH_KNOWN_HOSTS' => 'rateb.sa ' . ($pinnedParts[0] ?? '') . ' ' . ($pinnedParts[1] ?? '')]
);
$check($wrongHostPinCode !== 0 && str_contains($wrongHostPinOut, 'does not match'), 'SSH helper refuses a pinned key for a different host name');
$check(!is_file($sshMarker) && !is_file($stdinCapture), 'host-name mismatch prevents SSH and credential transmission');

$resetSsh();
[$mismatchCode, $mismatchOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    $baseEnv + [
        'HIS_MIGRATE_SSH_KNOWN_HOSTS' => $otherKnownHosts,
        'HIS_TEST_PRESENTED_KNOWN_HOSTS' => $pinnedKnownHosts,
    ]
);
$check($mismatchCode !== 0 && str_contains($mismatchOut, 'Host key verification failed'), 'SSH helper refuses a host key that does not match the pin');
$check(is_file($sshMarker) && !is_file($stdinCapture), 'mismatched host key prevents migrator credential transmission');
$check(!str_contains($mismatchOut, 'planted-secret-value'), 'mismatched host-key failure prints no migrator password');

$resetSsh();
[$matchCode, $matchOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    $baseEnv + ['HIS_MIGRATE_SSH_KNOWN_HOSTS' => $pinnedKnownHosts]
);
$captured = is_file($stdinCapture) ? (string) file_get_contents($stdinCapture) : '';
$check($matchCode === 0 && is_file($sshMarker) && str_contains($captured, 'planted-secret-value'), 'matching pinned host key allows the SSH helper to send credentials on stdin');
$check(!str_contains($matchOut, 'planted-secret-value'), 'successful helper run prints no migrator password');

[$hostCode, $hostOut] = $run(
    ['bash', $repo . '/scripts/his-production-migrate-ssh.sh', 'dry-run', '0005_his_specialized_unit_types.php'],
    [
        'PATH' => $fakeBin . ':' . (getenv('PATH') ?: '/usr/bin'),
        'HOME' => $work,
        'HIS_MIGRATE_SSH_HOST' => 'example.invalid',
        'HIS_MIGRATE_SSH_USER' => 'admin',
        'HIS_MIGRATE_SSH_PRIVATE_KEY' => 'not-a-real-key',
        'HIS_MIGRATE_SSH_KNOWN_HOSTS' => $pinnedKnownHosts,
        'RATEB_HIS_MIGRATOR_USER' => 'admin_rateb_his_mig',
        'RATEB_HIS_MIGRATOR_PASS' => 'planted-secret-value',
        'HIS_TEST_SSH_MARKER' => $sshMarker,
        'HIS_TEST_SSH_STDIN' => $stdinCapture,
        'HIS_TEST_PRESENTED_KNOWN_HOSTS' => $pinnedKnownHosts,
    ]
);
$check($hostCode !== 0 && str_contains($hostOut, 'documented production host'), 'SSH helper refuses an undocumented host');
$check(!str_contains($hostOut, 'planted-secret-value'), 'undocumented-host failure prints no migrator password');

$sshd = is_executable('/usr/sbin/sshd') ? '/usr/sbin/sshd' : (is_executable('/usr/bin/sshd') ? '/usr/bin/sshd' : '');
$check($sshd !== '', 'OpenSSH server is available for the real host-key mismatch test');
if ($sshd !== '') {
    $keygen($work . '/client');
    $port = 0;
    $server = null;
    for ($attempt = 0; $attempt < 8; $attempt++) {
        $candidate = 20000 + random_int(0, 20000);
        $config = $work . '/sshd_config';
        file_put_contents($config, implode("\n", [
            'Port ' . $candidate,
            'ListenAddress 127.0.0.1',
            'HostKey ' . $work . '/pinned',
            'PidFile ' . $work . '/sshd.pid',
            'AuthorizedKeysFile ' . $work . '/client.pub',
            'PasswordAuthentication no',
            'KbdInteractiveAuthentication no',
            'ChallengeResponseAuthentication no',
            'UsePAM no',
            'StrictModes no',
            'PermitRootLogin no',
            'PubkeyAuthentication yes',
            'PrintMotd no',
        ]) . "\n");
        $server = proc_open([$sshd, '-f', $config, '-D', '-e'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $serverPipes);
        $ready = false;
        for ($i = 0; $i < 20; $i++) {
            $probe = @fsockopen('127.0.0.1', $candidate, $errno, $errstr, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(100000);
        }
        if ($ready) {
            $port = $candidate;
            break;
        }
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
            $server = null;
        }
    }
    $check($port > 0, 'local OpenSSH server started for host-key verification');

    if ($port > 0) {
        $knownWrong = $work . '/known_wrong';
        $knownRight = $work . '/known_right';
        $received = $work . '/sshd-received';
        file_put_contents($knownWrong, '[127.0.0.1]:' . $port . ' ' . ($otherParts[0] ?? '') . ' ' . ($otherParts[1] ?? '') . "\n");
        file_put_contents($knownRight, '[127.0.0.1]:' . $port . ' ' . ($pinnedParts[0] ?? '') . ' ' . ($pinnedParts[1] ?? '') . "\n");
        $sshBase = [
            'ssh', '-i', $work . '/client', '-p', (string) $port,
            '-o', 'BatchMode=yes',
            '-o', 'IdentitiesOnly=yes',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'UpdateHostKeys=no',
            '-o', 'CheckHostIP=no',
        ];
        @unlink($received);
        $mismatchProc = proc_open(
            array_merge($sshBase, ['-o', 'UserKnownHostsFile=' . $knownWrong, get_current_user() . '@127.0.0.1', 'cat > ' . escapeshellarg($received)]),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $mismatchPipes
        );
        $mismatchStatus = 1;
        $mismatchText = '';
        if (is_resource($mismatchProc)) {
            fwrite($mismatchPipes[0], "planted-secret-value\n");
            fclose($mismatchPipes[0]);
            $mismatchText = (string) stream_get_contents($mismatchPipes[1]) . (string) stream_get_contents($mismatchPipes[2]);
            fclose($mismatchPipes[1]);
            fclose($mismatchPipes[2]);
            $mismatchStatus = proc_close($mismatchProc);
        }
        $check($mismatchStatus !== 0 && !is_file($received), 'real SSH client refuses a mismatched host key before credential transmission');
        $check(!str_contains($mismatchText, 'planted-secret-value'), 'real host-key mismatch prints no migrator password');

        @unlink($received);
        $matchProc = proc_open(
            array_merge($sshBase, ['-o', 'UserKnownHostsFile=' . $knownRight, get_current_user() . '@127.0.0.1', 'cat > ' . escapeshellarg($received)]),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $matchPipes
        );
        $matchStatus = 1;
        if (is_resource($matchProc)) {
            fwrite($matchPipes[0], "planted-secret-value\n");
            fclose($matchPipes[0]);
            stream_get_contents($matchPipes[1]);
            stream_get_contents($matchPipes[2]);
            fclose($matchPipes[1]);
            fclose($matchPipes[2]);
            $matchStatus = proc_close($matchProc);
        }
        $receivedText = is_file($received) ? (string) file_get_contents($received) : '';
        $check($matchStatus === 0 && str_contains($receivedText, 'planted-secret-value'), 'real SSH client transmits credentials only after the pinned host key matches');
    }

    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
}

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
