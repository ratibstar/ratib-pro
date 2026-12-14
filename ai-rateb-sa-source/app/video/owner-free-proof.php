<?php
declare(strict_types=1);

/**
 * Owner-only one-shot $0 create-proof permits.
 *
 * Breaks entitlement⇄proof circularity WITHOUT enabling permanent entitlement
 * or production readiness. Never runs automatically.
 *
 * Billing investigation (code-level): BigModel/Zhipu has no reliable public API
 * that proves cogvideox-flash will bill exactly $0 on a given account before
 * POST /videos/generations. Prepaid "balance" endpoints (community) report
 * spendable cash (paid risk). Coding Plan quota monitors are for coding tokens,
 * not video $0. Model name / docs are NOT proof. Zero-cost gate is FAIL-CLOSED.
 */

function rateb_video_owner_free_proof_path(): string
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : (dirname(__DIR__, 2) . '/storage');
    return rtrim($root, '/\\') . '/_video_owner_free_proof.json';
}

function rateb_video_owner_free_proof_lock_path(): string
{
    return rateb_video_owner_free_proof_path() . '.lock';
}

/**
 * Exclusive lock for the full read → check → mutate → write of the permit store.
 * Callback returns [result, nextState]. Only one holder of LOCK_EX can mutate.
 *
 * @param callable(array{permits:array<string,array<string,mixed>>,updated_at:string}):array{0:mixed,1:array{permits:array<string,array<string,mixed>>,updated_at:string}} $fn
 * @return mixed
 */
function rateb_video_owner_free_proof_with_lock(callable $fn): mixed
{
    $path = rateb_video_owner_free_proof_path();
    $lockPath = rateb_video_owner_free_proof_lock_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $lock = fopen($lockPath, 'c+');
    if ($lock === false) {
        throw new RuntimeException('permit_lock_failed');
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new RuntimeException('permit_lock_failed');
    }
    try {
        $state = ['permits' => [], 'updated_at' => gmdate('c')];
        if (is_readable($path)) {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (is_array($decoded)) {
                $state['permits'] = is_array($decoded['permits'] ?? null) ? $decoded['permits'] : [];
                $state['updated_at'] = (string) ($decoded['updated_at'] ?? $state['updated_at']);
            }
        }
        $pair = $fn($state);
        if (!is_array($pair) || count($pair) < 2 || !is_array($pair[1])) {
            throw new RuntimeException('permit_state_corrupt');
        }
        [$result, $next] = $pair;
        $next['updated_at'] = gmdate('c');
        $next['permits'] = is_array($next['permits'] ?? null) ? $next['permits'] : [];
        $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json)) {
            throw new RuntimeException('permit_encode_failed');
        }
        // Locked section already exclusive; write the mutated snapshot.
        if (@file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException('permit_write_failed');
        }
        @chmod($path, 0600);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** @return list<string> */
function rateb_video_owner_free_proof_allowed_providers(): array
{
    return ['zhipu'];
}

/**
 * Account-level exact $0 guarantee before any videos/generations POST.
 * Model name / docs / key presence are NEVER sufficient.
 *
 * @return array{ok:bool,code:string,detail?:string,model?:string}
 */
function rateb_video_owner_free_proof_zhipu_zero_cost_gate(): array
{
    $configuredModel = trim((string) (function_exists('rateb_video_env') ? rateb_video_env('RATEB_ZHIPU_VIDEO_MODEL') : ''));
    if ($configuredModel !== '' && strtolower($configuredModel) !== 'cogvideox-flash') {
        return [
            'ok' => false,
            'code' => 'non_free_model',
            'detail' => 'RATEB_ZHIPU_VIDEO_MODEL must be empty or cogvideox-flash.',
        ];
    }
    $key = '';
    if (function_exists('rateb_video_env')) {
        $key = trim((string) rateb_video_env('ZHIPU_API_KEY'));
        if ($key === '') {
            $key = trim((string) rateb_video_env('BIGMODEL_API_KEY'));
        }
    }
    if ($key === '' || str_starts_with($key, '__') || str_contains($key, 'not_real') || str_contains($key, 'test_key')) {
        return ['ok' => false, 'code' => 'not_configured', 'detail' => 'ZHIPU_API_KEY missing.'];
    }

    // FAIL CLOSED — no enforceable pre-POST account $0 proof for video.
    return [
        'ok' => false,
        'code' => 'account_zero_cost_unguaranteed',
        'detail' => 'No enforceable account-level $0 billing/quota proof for cogvideox-flash before POST. Blocked.',
        'model' => 'cogvideox-flash',
    ];
}

/**
 * @return array{ok:bool,code:string,detail?:string,model?:string}
 */
function rateb_video_owner_free_proof_zero_cost_gate(string $provider): array
{
    $provider = strtolower(trim($provider));
    if (!in_array($provider, rateb_video_owner_free_proof_allowed_providers(), true)) {
        return ['ok' => false, 'code' => 'provider_not_allowed', 'detail' => 'Only Zhipu one-shot proof is supported.'];
    }
    return rateb_video_owner_free_proof_zhipu_zero_cost_gate();
}

/** @return array<string,mixed>|null */
function rateb_video_owner_free_proof_active(string $provider): ?array
{
    $provider = strtolower(trim($provider));
    return rateb_video_owner_free_proof_with_lock(static function (array $state) use ($provider): array {
        $candidate = is_array($state['permits'][$provider] ?? null) ? $state['permits'][$provider] : null;
        if (!is_array($candidate) || empty($candidate['token']) || !empty($candidate['used_at'])) {
            return [null, $state];
        }
        $exp = strtotime((string) ($candidate['expires_at'] ?? ''));
        if ($exp === false || $exp <= time()) {
            return [null, $state];
        }
        return [$candidate, $state];
    });
}

function rateb_video_owner_free_proof_may_create(string $provider): bool
{
    return rateb_video_owner_free_proof_active($provider) !== null;
}

/**
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @return array{ok:bool,code:string,expires_at?:string,detail?:string}
 */
function rateb_video_owner_free_proof_issue(string $provider, array $actor, int $ttlSeconds = 900): array
{
    $provider = strtolower(trim($provider));
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    if (!in_array($provider, rateb_video_owner_free_proof_allowed_providers(), true)) {
        return ['ok' => false, 'code' => 'provider_not_allowed'];
    }
    $configuredModel = trim((string) (function_exists('rateb_video_env') ? rateb_video_env('RATEB_ZHIPU_VIDEO_MODEL') : ''));
    if ($configuredModel !== '' && strtolower($configuredModel) !== 'cogvideox-flash') {
        return ['ok' => false, 'code' => 'non_free_model'];
    }
    $ttlSeconds = max(60, min(900, $ttlSeconds));
    $expires = gmdate('c', time() + $ttlSeconds);
    rateb_video_owner_free_proof_with_lock(static function (array $state) use ($provider, $actor, $expires): array {
        $state['permits'][$provider] = [
            'provider' => $provider,
            'token' => bin2hex(random_bytes(16)),
            'model' => 'cogvideox-flash',
            'issued_at' => gmdate('c'),
            'expires_at' => $expires,
            'issued_by_user_id' => (int) ($actor['user_id'] ?? 0),
            'issued_by_email' => (string) ($actor['email'] ?? ''),
            'used_at' => '',
            'used_task_id' => '',
            'permanent_entitlement' => false,
            'customer_access' => false,
            'auto' => false,
        ];
        return [true, $state];
    });
    if (function_exists('rateb_video_free_audit_write')) {
        rateb_video_free_audit_write([
            'event' => 'owner_free_proof_issued',
            'provider' => $provider,
            'expires_at' => $expires,
            'model' => 'cogvideox-flash',
        ]);
    }
    return ['ok' => true, 'code' => '', 'expires_at' => $expires];
}

/**
 * Atomically consume unused unexpired permit under LOCK_EX.
 * Must return true before any generation POST. Concurrent second caller gets false.
 */
function rateb_video_owner_free_proof_consume(string $provider, string $taskId = ''): bool
{
    $provider = strtolower(trim($provider));
    return (bool) rateb_video_owner_free_proof_with_lock(static function (array $state) use ($provider, $taskId): array {
        $row = is_array($state['permits'][$provider] ?? null) ? $state['permits'][$provider] : null;
        if (!is_array($row) || empty($row['token']) || !empty($row['used_at'])) {
            return [false, $state];
        }
        $exp = strtotime((string) ($row['expires_at'] ?? ''));
        if ($exp === false || $exp <= time()) {
            return [false, $state];
        }
        $row['used_at'] = gmdate('c');
        $row['used_task_id'] = mb_substr($taskId, 0, 120);
        $state['permits'][$provider] = $row;
        return [true, $state];
    });
}

function rateb_video_owner_free_proof_consume_finalize(string $provider, string $taskId): void
{
    $provider = strtolower(trim($provider));
    rateb_video_owner_free_proof_with_lock(static function (array $state) use ($provider, $taskId): array {
        $row = is_array($state['permits'][$provider] ?? null) ? $state['permits'][$provider] : null;
        if (!is_array($row)) {
            return [false, $state];
        }
        $row['used_task_id'] = mb_substr($taskId, 0, 120);
        if (empty($row['used_at'])) {
            $row['used_at'] = gmdate('c');
        }
        $state['permits'][$provider] = $row;
        return [true, $state];
    });
}

/**
 * Record create evidence only after completed SUCCESS + validated MP4.
 */
function rateb_video_owner_free_proof_record_success(string $provider, string $taskId, string $mode = 'text'): void
{
    $provider = strtolower(trim($provider));
    if (!function_exists('rateb_video_production_mark_create')) {
        require_once __DIR__ . '/production-capacity.php';
    }
    rateb_video_production_mark_create($provider, true, 'owner_free_proof');
    if (function_exists('rateb_video_free_audit_write')) {
        rateb_video_free_audit_write([
            'event' => 'owner_free_proof_accepted',
            'provider' => $provider,
            'task_id' => mb_substr($taskId, 0, 120),
            'mode' => $mode,
            'mp4_validated' => true,
            'permanent_entitlement' => false,
            'production_ready' => false,
            'customer_access' => false,
        ]);
    }
}

/**
 * Poll to SUCCESS, download, require non-empty MP4 with ftyp signature.
 *
 * @return array{ok:bool,code:string,url?:string,bytes?:int}
 */
function rateb_video_owner_free_proof_await_mp4(object $adapter, string $taskId): array
{
    if (!method_exists($adapter, 'getTaskStatus') || !method_exists($adapter, 'downloadResult')) {
        return ['ok' => false, 'code' => 'provider'];
    }
    $taskId = trim($taskId);
    if ($taskId === '') {
        return ['ok' => false, 'code' => 'provider'];
    }
    $url = '';
    $maxRounds = 72;
    for ($i = 0; $i < $maxRounds; $i++) {
        $st = $adapter->getTaskStatus($taskId);
        $status = (string) ($st['status'] ?? '');
        if ($status === 'completed') {
            $url = (string) ($st['url'] ?? '');
            break;
        }
        if ($status === 'failed') {
            return ['ok' => false, 'code' => (string) ($st['error'] ?? 'provider')];
        }
        sleep(5);
    }
    if ($url === '' || !str_starts_with($url, 'https://')) {
        return ['ok' => false, 'code' => 'incomplete_output'];
    }
    try {
        $bytes = $adapter->downloadResult($url);
    } catch (RuntimeException $e) {
        return ['ok' => false, 'code' => $e->getMessage() === 'rejected' ? 'invalid_mp4' : 'download_failed'];
    }
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) < 1024 || !str_contains(substr($bytes, 0, 64), 'ftyp')) {
        return ['ok' => false, 'code' => 'invalid_mp4'];
    }
    return ['ok' => true, 'code' => '', 'url' => $url, 'bytes' => strlen($bytes)];
}

/**
 * Owner-invoked Zhipu $0 create-proof. Direct adapter only — no failover.
 *
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @return array{ok:bool,code:string,task_id?:string,detail?:string}
 */
function rateb_video_owner_free_proof_execute_zhipu(array $actor, string $prompt = ''): array
{
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    if (!rateb_video_owner_free_proof_may_create('zhipu')) {
        return ['ok' => false, 'code' => 'permit_required', 'detail' => 'Issue a one-shot permit first.'];
    }

    // HARD STOP before consume/POST when exact $0 cannot be guaranteed.
    $gate = rateb_video_owner_free_proof_zero_cost_gate('zhipu');
    if (empty($gate['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($gate['code'] ?? 'account_zero_cost_unguaranteed'),
            'detail' => (string) ($gate['detail'] ?? ''),
        ];
    }

    if (!class_exists('ZhipuCogVideoXFlashProvider', false)) {
        require_once __DIR__ . '/free-adapters.php';
    }
    if (!function_exists('rateb_video_env')) {
        require_once __DIR__ . '/provider.php';
    }
    $adapter = new ZhipuCogVideoXFlashProvider();
    if (!$adapter->configured()) {
        return ['ok' => false, 'code' => 'not_configured'];
    }
    if (strtolower($adapter->modelId()) !== 'cogvideox-flash') {
        return ['ok' => false, 'code' => 'non_free_model'];
    }

    $prompt = trim($prompt);
    if ($prompt === '') {
        $prompt = 'RATEB owner free-proof only. Static product shot, no text overlay.';
    }
    $prompt = mb_substr($prompt, 0, 512);

    // Atomic consume BEFORE any provider POST.
    if (!rateb_video_owner_free_proof_consume('zhipu', 'pending')) {
        return ['ok' => false, 'code' => 'permit_consume_failed'];
    }

    try {
        $GLOBALS['RATEB_ZHIPU_OWNER_FREE_PROOF_INFLIGHT'] = true;
        $created = $adapter->generateFromText($prompt, 5, '9:16');
        unset($GLOBALS['RATEB_ZHIPU_OWNER_FREE_PROOF_INFLIGHT']);
        $taskId = (string) ($created['task_id'] ?? '');
        if ($taskId === '') {
            if (function_exists('rateb_video_free_audit_write')) {
                rateb_video_free_audit_write([
                    'event' => 'owner_free_proof_failure',
                    'provider' => 'zhipu',
                    'reason' => 'empty_task_id',
                    'permanent_entitlement' => false,
                ]);
            }
            return ['ok' => false, 'code' => 'provider'];
        }
        rateb_video_owner_free_proof_consume_finalize('zhipu', $taskId);

        // Acceptance is NOT success.
        $mp4 = rateb_video_owner_free_proof_await_mp4($adapter, $taskId);
        if (empty($mp4['ok'])) {
            if (function_exists('rateb_video_free_audit_write')) {
                rateb_video_free_audit_write([
                    'event' => 'owner_free_proof_failure',
                    'provider' => 'zhipu',
                    'reason' => (string) ($mp4['code'] ?? 'incomplete_output'),
                    'task_id' => mb_substr($taskId, 0, 120),
                    'permanent_entitlement' => false,
                ]);
            }
            if (!function_exists('rateb_video_production_mark_create')) {
                require_once __DIR__ . '/production-capacity.php';
            }
            rateb_video_production_mark_create('zhipu', false, 'owner_free_proof_incomplete');
            return ['ok' => false, 'code' => (string) ($mp4['code'] ?? 'incomplete_output'), 'task_id' => $taskId];
        }

        rateb_video_owner_free_proof_record_success('zhipu', $taskId, 'text');
        return ['ok' => true, 'code' => '', 'task_id' => $taskId];
    } catch (Throwable $e) {
        unset($GLOBALS['RATEB_ZHIPU_OWNER_FREE_PROOF_INFLIGHT']);
        $code = $e instanceof RuntimeException ? $e->getMessage() : 'provider';
        if (function_exists('rateb_video_free_audit_write')) {
            rateb_video_free_audit_write([
                'event' => 'owner_free_proof_failure',
                'provider' => 'zhipu',
                'reason' => $code,
                'permanent_entitlement' => false,
            ]);
        }
        if (!function_exists('rateb_video_production_mark_create')) {
            require_once __DIR__ . '/production-capacity.php';
        }
        rateb_video_production_mark_create('zhipu', false, $code === 'http_429' ? 'http_429' : 'owner_free_proof_failed');
        return ['ok' => false, 'code' => $code];
    }
}

function rateb_video_owner_free_proof_inflight(): bool
{
    return !empty($GLOBALS['RATEB_ZHIPU_OWNER_FREE_PROOF_INFLIGHT']);
}

// ---------------------------------------------------------------------------
// Runware controlled paid owner-proof (lab only — does NOT write owner_free_proof_accepted)
// ---------------------------------------------------------------------------

/** @return list<string> */
function rateb_video_owner_paid_proof_allowed_providers(): array
{
    return ['runware'];
}

function rateb_video_owner_runware_paid_inflight(): bool
{
    return !empty($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
}

/**
 * Lab success event must NOT be owner_free_proof_accepted — that event promotes
 * create_verified / customer_dispatch_ready via the unified evidence evaluator.
 */
const RATEB_RUNWARE_PAID_PROOF_LAB_EVENT = 'owner_paid_proof_lab_accepted';

/**
 * Local gates only (no HTTP). Used by permit issue and tests.
 *
 * @return array{ok:bool,code:string,detail?:string,model?:string}
 */
function rateb_video_owner_paid_proof_static_gates_runware(): array
{
    if (!function_exists('rateb_video_env')) {
        require_once __DIR__ . '/provider.php';
    }
    if (!function_exists('rateb_video_paid_backup_approved') || !rateb_video_paid_backup_approved('runware')) {
        return ['ok' => false, 'code' => 'paid_not_approved', 'detail' => 'RATEB_RUNWARE_PAID_APPROVED required.'];
    }
    if (!class_exists('RunwareVideoProvider', false)) {
        require_once __DIR__ . '/free-adapters.php';
    }
    $adapter = new RunwareVideoProvider();
    if (!$adapter->configured()) {
        return ['ok' => false, 'code' => 'not_configured', 'detail' => 'RUNWARE_API_KEY missing.'];
    }
    $model = $adapter->modelId();
    if ($model !== 'pixverse:1@7') {
        return [
            'ok' => false,
            'code' => 'model_not_allowed',
            'detail' => 'RATEB_RUNWARE_VIDEO_MODEL must be pixverse:1@7 for controlled paid proof.',
            'model' => $model,
        ];
    }
    if (!function_exists('rateb_video_commercial_use_verified')) {
        require_once __DIR__ . '/commercial-use-verification.php';
    }
    if (!rateb_video_commercial_use_verified('runware')) {
        return ['ok' => false, 'code' => 'commercial_use_unverified', 'detail' => 'Runware commercial-use verification required first.'];
    }
    return ['ok' => true, 'code' => '', 'model' => $model];
}

/**
 * Full preflight including live balance probe. Call only from owner execute (or explicit ops).
 *
 * @return array{ok:bool,code:string,detail?:string,balance?:float,model?:string}
 */
function rateb_video_owner_paid_proof_preflight_runware(bool $probeBalance = true): array
{
    $gates = rateb_video_owner_paid_proof_static_gates_runware();
    if (empty($gates['ok'])) {
        return $gates;
    }
    if (!$probeBalance) {
        return $gates;
    }
    if (!class_exists('RunwareVideoProvider', false)) {
        require_once __DIR__ . '/free-adapters.php';
    }
    $adapter = new RunwareVideoProvider();
    $probe = $adapter->probeAccount();
    if (empty($probe['ok'])) {
        return ['ok' => false, 'code' => (string) ($probe['error'] ?? 'provider'), 'detail' => 'Balance probe failed.', 'model' => (string) ($gates['model'] ?? '')];
    }
    $balance = (float) ($probe['balance'] ?? 0);
    if (!rateb_video_runware_balance_meets_floor($balance)) {
        return [
            'ok' => false,
            'code' => 'insufficient_balance',
            'detail' => 'Balance below $5 paid-proof floor.',
            'balance' => $balance,
            'model' => (string) ($gates['model'] ?? ''),
        ];
    }
    return ['ok' => true, 'code' => '', 'balance' => $balance, 'model' => (string) ($gates['model'] ?? '')];
}

/**
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @return array{ok:bool,code:string,expires_at?:string,detail?:string}
 */
function rateb_video_owner_paid_proof_issue(string $provider, array $actor, int $ttlSeconds = 900): array
{
    $provider = strtolower(trim($provider));
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    if (!in_array($provider, rateb_video_owner_paid_proof_allowed_providers(), true)) {
        return ['ok' => false, 'code' => 'provider_not_allowed'];
    }
    if ($provider === 'runware') {
        // Local gates only — never HTTP on issue. Execute probes balance before POST.
        $pre = rateb_video_owner_paid_proof_static_gates_runware();
        if (empty($pre['ok'])) {
            return ['ok' => false, 'code' => (string) ($pre['code'] ?? 'preflight_failed'), 'detail' => (string) ($pre['detail'] ?? '')];
        }
    }
    $ttlSeconds = max(60, min(900, $ttlSeconds));
    $expires = gmdate('c', time() + $ttlSeconds);
    rateb_video_owner_free_proof_with_lock(static function (array $state) use ($provider, $actor, $expires): array {
        $state['permits'][$provider] = [
            'provider' => $provider,
            'token' => bin2hex(random_bytes(16)),
            'model' => 'pixverse:1@7',
            'mode' => 'paid_lab',
            'issued_at' => gmdate('c'),
            'expires_at' => $expires,
            'issued_by_user_id' => (int) ($actor['user_id'] ?? 0),
            'issued_by_email' => (string) ($actor['email'] ?? ''),
            'used_at' => '',
            'used_task_id' => '',
            'permanent_entitlement' => false,
            'customer_access' => false,
            'auto' => false,
        ];
        return [true, $state];
    });
    if (function_exists('rateb_video_free_audit_write')) {
        rateb_video_free_audit_write([
            'event' => 'owner_paid_proof_issued',
            'provider' => $provider,
            'expires_at' => $expires,
            'model' => 'pixverse:1@7',
            'customer_access' => false,
        ]);
    }
    return ['ok' => true, 'code' => '', 'expires_at' => $expires];
}

/**
 * Persist downloaded bytes under MEDIA_ROOT, then validate via playable-MP4 helper.
 *
 * @return array{ok:bool,code:string,path?:string,sha256?:string,bytes?:int}
 */
function rateb_video_owner_paid_proof_persist_mp4(string $provider, string $bytes): array
{
    $provider = preg_replace('/[^a-z0-9_\-]/', '', strtolower(trim($provider))) ?? '';
    if ($provider === '' || $bytes === '' || strlen($bytes) < 1024 || !str_contains(substr($bytes, 0, 64), 'ftyp')) {
        return ['ok' => false, 'code' => 'invalid_mp4'];
    }
    if (!function_exists('rateb_video_playable_mp4')) {
        require_once __DIR__ . '/free-quota.php';
    }
    $root = rtrim(defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : '', '/\\');
    if ($root === '') {
        return ['ok' => false, 'code' => 'media_root_unset'];
    }
    $dir = $root . '/_owner_paid_proof/' . $provider;
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        return ['ok' => false, 'code' => 'storage'];
    }
    $sha = hash('sha256', $bytes);
    $path = $dir . '/' . $sha . '.mp4';
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $bytes, LOCK_EX) === false) {
        return ['ok' => false, 'code' => 'storage'];
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return ['ok' => false, 'code' => 'storage'];
    }
    @chmod($path, 0600);
    if (!rateb_video_playable_mp4($path)) {
        @unlink($path);
        return ['ok' => false, 'code' => 'invalid_mp4'];
    }
    return ['ok' => true, 'code' => '', 'path' => $path, 'sha256' => $sha, 'bytes' => strlen($bytes)];
}

/**
 * Poll / download for paid lab. Returns raw bytes + last observed cost. Does not write success evidence.
 *
 * @return array{ok:bool,code:string,url?:string,bytes?:string,cost?:float|null}
 */
function rateb_video_owner_paid_proof_await_runware(object $adapter, string $taskId): array
{
    if (!method_exists($adapter, 'getTaskStatus') || !method_exists($adapter, 'downloadResult')) {
        return ['ok' => false, 'code' => 'provider'];
    }
    $taskId = trim($taskId);
    if ($taskId === '') {
        return ['ok' => false, 'code' => 'provider'];
    }
    $url = '';
    $cost = null;
    $maxRounds = 72;
    for ($i = 0; $i < $maxRounds; $i++) {
        $st = $adapter->getTaskStatus($taskId);
        $status = (string) ($st['status'] ?? '');
        if (array_key_exists('cost', $st) && is_numeric($st['cost'])) {
            $cost = (float) $st['cost'];
        }
        if ($status === 'completed') {
            $url = (string) ($st['url'] ?? '');
            break;
        }
        if ($status === 'failed') {
            return [
                'ok' => false,
                'code' => (string) ($st['error'] ?? 'provider'),
                'cost' => $cost,
            ];
        }
        sleep(5);
    }
    if ($url === '' || !str_starts_with($url, 'https://')) {
        return ['ok' => false, 'code' => 'incomplete_output', 'cost' => $cost];
    }
    try {
        $bytes = $adapter->downloadResult($url);
    } catch (RuntimeException $e) {
        return [
            'ok' => false,
            'code' => $e->getMessage() === 'rejected' ? 'invalid_mp4' : 'download_failed',
            'cost' => $cost,
        ];
    }
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) < 1024 || !str_contains(substr($bytes, 0, 64), 'ftyp')) {
        return ['ok' => false, 'code' => 'invalid_mp4', 'cost' => $cost];
    }
    return ['ok' => true, 'code' => '', 'url' => $url, 'bytes' => $bytes, 'cost' => $cost];
}

/**
 * Finalize lab evidence without promoting unified create_verified.
 *
 * @return array{ok:bool,code:string,path?:string,cost?:float,sha256?:string}
 */
function rateb_video_owner_paid_proof_finalize_runware_lab(
    string $taskId,
    mixed $cost,
    string $bytes,
    string $mode = 'image'
): array {
    if (!function_exists('rateb_video_commercial_use_verified')) {
        require_once __DIR__ . '/commercial-use-verification.php';
    }
    if (!rateb_video_commercial_use_verified('runware')) {
        return ['ok' => false, 'code' => 'commercial_use_unverified'];
    }
    if (!function_exists('rateb_video_runware_evaluate_reported_cost')) {
        require_once __DIR__ . '/free-adapters.php';
    }
    $costCheck = rateb_video_runware_evaluate_reported_cost($cost);
    if (empty($costCheck['ok'])) {
        return ['ok' => false, 'code' => (string) ($costCheck['code'] ?? 'missing_cost'), 'cost' => isset($costCheck['cost']) ? (float) $costCheck['cost'] : null];
    }
    $costValue = (float) $costCheck['cost'];
    $persisted = rateb_video_owner_paid_proof_persist_mp4('runware', $bytes);
    if (empty($persisted['ok'])) {
        return ['ok' => false, 'code' => (string) ($persisted['code'] ?? 'invalid_mp4')];
    }
    if (function_exists('rateb_video_free_audit_write')) {
        rateb_video_free_audit_write([
            'event' => RATEB_RUNWARE_PAID_PROOF_LAB_EVENT,
            'provider' => 'runware',
            'task_id' => mb_substr($taskId, 0, 120),
            'mode' => $mode,
            'mp4_validated' => true,
            'mp4_path' => (string) ($persisted['path'] ?? ''),
            'mp4_sha256' => (string) ($persisted['sha256'] ?? ''),
            'cost_usd' => $costValue,
            'model' => 'pixverse:1@7',
            'permanent_entitlement' => false,
            'production_ready' => false,
            'customer_access' => false,
            'customer_dispatch' => false,
            'create_verified_promoted' => false,
        ]);
    }
    // Intentionally do NOT write owner_free_proof_accepted and do NOT mark create success.
    return [
        'ok' => true,
        'code' => '',
        'path' => (string) ($persisted['path'] ?? ''),
        'sha256' => (string) ($persisted['sha256'] ?? ''),
        'cost' => $costValue,
    ];
}

/**
 * Owner-invoked Runware paid lab proof. Direct adapter only — no free-chain.
 *
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @return array{ok:bool,code:string,task_id?:string,detail?:string,cost?:float,path?:string}
 */
function rateb_video_owner_paid_proof_execute_runware(array $actor, string $prompt = '', string $imageDataUri = ''): array
{
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    if (!rateb_video_owner_free_proof_may_create('runware')) {
        return ['ok' => false, 'code' => 'permit_required', 'detail' => 'Issue a one-shot paid permit first.'];
    }
    $pre = rateb_video_owner_paid_proof_preflight_runware();
    if (empty($pre['ok'])) {
        return [
            'ok' => false,
            'code' => (string) ($pre['code'] ?? 'preflight_failed'),
            'detail' => (string) ($pre['detail'] ?? ''),
        ];
    }
    if (!class_exists('RunwareVideoProvider', false)) {
        require_once __DIR__ . '/free-adapters.php';
    }
    $adapter = new RunwareVideoProvider();
    $prompt = trim($prompt);
    if ($prompt === '') {
        $prompt = 'RATEB owner paid-proof only. Static product shot, no text overlay.';
    }
    $prompt = mb_substr($prompt, 0, 512);
    if ($imageDataUri === '') {
        // 1x1 PNG data URI for controlled I2V lab only.
        $imageDataUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
    }

    // Atomic consume BEFORE any provider POST (replay / duplicate fail closed).
    if (!rateb_video_owner_free_proof_consume('runware', 'pending')) {
        return ['ok' => false, 'code' => 'permit_consume_failed'];
    }

    $fail = static function (string $code, string $taskId = '', ?float $cost = null): array {
        if (function_exists('rateb_video_free_audit_write')) {
            rateb_video_free_audit_write([
                'event' => 'owner_paid_proof_failure',
                'provider' => 'runware',
                'reason' => $code,
                'task_id' => mb_substr($taskId, 0, 120),
                'cost_usd' => $cost,
                'customer_access' => false,
            ]);
        }
        return ['ok' => false, 'code' => $code, 'task_id' => $taskId !== '' ? $taskId : null, 'cost' => $cost];
    };

    try {
        $GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT'] = true;
        $created = $adapter->generateFromImage($imageDataUri, $prompt, 10, '16:9');
        $taskId = (string) ($created['task_id'] ?? '');
        $cost = array_key_exists('cost', $created) && is_numeric($created['cost']) ? (float) $created['cost'] : null;
        if ($taskId === '') {
            unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
            return $fail('provider');
        }
        rateb_video_owner_free_proof_consume_finalize('runware', $taskId);

        $await = rateb_video_owner_paid_proof_await_runware($adapter, $taskId);
        if (array_key_exists('cost', $await) && is_numeric($await['cost'])) {
            $cost = (float) $await['cost'];
        }
        unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
        if (empty($await['ok'])) {
            return $fail((string) ($await['code'] ?? 'incomplete_output'), $taskId, $cost);
        }
        $bytes = (string) ($await['bytes'] ?? '');
        $final = rateb_video_owner_paid_proof_finalize_runware_lab($taskId, $cost, $bytes, 'image');
        if (empty($final['ok'])) {
            return $fail((string) ($final['code'] ?? 'finalize_failed'), $taskId, $cost);
        }
        return [
            'ok' => true,
            'code' => '',
            'task_id' => $taskId,
            'cost' => (float) ($final['cost'] ?? $cost),
            'path' => (string) ($final['path'] ?? ''),
        ];
    } catch (Throwable $e) {
        unset($GLOBALS['RATEB_RUNWARE_OWNER_PAID_PROOF_INFLIGHT']);
        $code = $e instanceof RuntimeException ? $e->getMessage() : 'provider';
        return $fail($code);
    }
}
