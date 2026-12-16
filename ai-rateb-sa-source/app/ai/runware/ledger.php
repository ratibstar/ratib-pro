<?php
declare(strict_types=1);

/**
 * Per-customer Runware usage ledger (RATEB-side cost isolation).
 *
 * A shared platform RUNWARE_API_KEY does NOT isolate tenants at the provider.
 * All attribution, ceilings, and audit must happen here using RATEB user_id.
 *
 * This ledger is intentionally separate from customer points and billing:
 * it does not debit points, create invoices, or touch subscription tables.
 *
 * Storage: MEDIA_ROOT/_runware_usage/{user_id}.jsonl (append-only JSON lines).
 * Writes use an exclusive lock file for concurrency-safe attempt/settlement.
 * Settlement is idempotent per request_id (duplicate settlement rejected).
 */

/**
 * @return array{ok:bool,code:string,path?:string}
 */
function rateb_runware_ledger_path_for_user(int $userId): array
{
    if ($userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required'];
    }
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : '';
    if ($root === '' || !is_dir($root)) {
        return ['ok' => false, 'code' => 'ledger_root_unavailable'];
    }
    $dir = rtrim($root, "/\\") . DIRECTORY_SEPARATOR . '_runware_usage';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return ['ok' => false, 'code' => 'ledger_dir_unavailable'];
    }
    $path = $dir . DIRECTORY_SEPARATOR . $userId . '.jsonl';
    return ['ok' => true, 'code' => '', 'path' => $path];
}

/**
 * @return array{ok:bool,code:string,path?:string}
 */
function rateb_runware_ledger_lock_path_for_user(int $userId): array
{
    $pathInfo = rateb_runware_ledger_path_for_user($userId);
    if (!$pathInfo['ok']) {
        return $pathInfo;
    }
    return [
        'ok' => true,
        'code' => '',
        'path' => (string) $pathInfo['path'] . '.lock',
    ];
}

/**
 * Exclusive lock around ledger read/mutate/append for one user file.
 *
 * @template T
 * @param callable():T $fn
 * @return array{ok:bool,code:string,result?:mixed}
 */
function rateb_runware_ledger_with_lock(int $userId, callable $fn): array
{
    $lockInfo = rateb_runware_ledger_lock_path_for_user($userId);
    if (!$lockInfo['ok']) {
        return ['ok' => false, 'code' => (string) $lockInfo['code']];
    }
    $lockPath = (string) $lockInfo['path'];
    $fh = @fopen($lockPath, 'c+');
    if ($fh === false) {
        return ['ok' => false, 'code' => 'ledger_lock_failed'];
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return ['ok' => false, 'code' => 'ledger_lock_failed'];
        }
        $result = $fn();
        return ['ok' => true, 'code' => '', 'result' => $result];
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * @return list<array<string,mixed>>
 */
function rateb_runware_ledger_read_rows(int $userId): array
{
    $pathInfo = rateb_runware_ledger_path_for_user($userId);
    if (!$pathInfo['ok']) {
        return [];
    }
    $path = (string) $pathInfo['path'];
    if (!is_file($path)) {
        return [];
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return [];
    }
    $rows = [];
    while (($line = fgets($fh)) !== false) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $row = json_decode($line, true);
        if (!is_array($row)) {
            continue;
        }
        if ((int) ($row['user_id'] ?? 0) !== $userId) {
            continue;
        }
        $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}

/**
 * @return list<array<string,mixed>>
 */
function rateb_runware_ledger_find_by_request_id(int $userId, string $requestId): array
{
    $requestId = trim($requestId);
    if ($requestId === '') {
        return [];
    }
    $out = [];
    foreach (rateb_runware_ledger_read_rows($userId) as $row) {
        if ((string) ($row['request_id'] ?? '') === $requestId) {
            $out[] = $row;
        }
    }
    return $out;
}

function rateb_runware_ledger_has_event(int $userId, string $requestId, string $event): bool
{
    $event = trim($event);
    foreach (rateb_runware_ledger_find_by_request_id($userId, $requestId) as $row) {
        if ((string) ($row['event'] ?? '') === $event) {
            return true;
        }
    }
    return false;
}

/**
 * Normalize and append one row. Prefer rateb_runware_ledger_with_lock for multi-step ops.
 *
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>}
 */
function rateb_runware_ledger_append(int $userId, array $entry): array
{
    $pathInfo = rateb_runware_ledger_path_for_user($userId);
    if (!$pathInfo['ok']) {
        return ['ok' => false, 'code' => (string) $pathInfo['code']];
    }
    $path = (string) $pathInfo['path'];
    $row = [
        'ts' => (int) ($entry['ts'] ?? time()),
        'user_id' => $userId,
        'event' => (string) ($entry['event'] ?? 'usage'),
        'modality' => (string) ($entry['modality'] ?? ''),
        'air_id' => (string) ($entry['air_id'] ?? ''),
        'estimated_usd' => round((float) ($entry['estimated_usd'] ?? 0), 6),
        'actual_usd' => array_key_exists('actual_usd', $entry) && $entry['actual_usd'] !== null
            ? round((float) $entry['actual_usd'], 6)
            : null,
        'task_uuid' => (string) ($entry['task_uuid'] ?? ''),
        'campaign_id' => isset($entry['campaign_id']) ? (int) $entry['campaign_id'] : 0,
        'request_id' => (string) ($entry['request_id'] ?? ''),
        'status' => (string) ($entry['status'] ?? 'recorded'),
        'provider_code' => (string) ($entry['provider_code'] ?? ''),
        'points_touched' => false,
        'billing_touched' => false,
    ];
    // Optional durable submission / recovery / reconcile fields — never secrets.
    foreach ([
        'duration_sec', 'resolution', 'pricing_version', 'created_at', 'profile',
        'recovery_method', 'recovery_class', 'query_start', 'query_end', 'api_key_id',
        'match_class', 'evidence_type', 'operator_email', 'operator_user_id', 'reason',
        'note', 'balance_usd', 'usage_total_usd', 'aggregate_only',
    ] as $optKey) {
        if (array_key_exists($optKey, $entry) && $entry[$optKey] !== null && $entry[$optKey] !== '') {
            $row[$optKey] = $entry[$optKey];
        }
    }
    if (array_key_exists('aggregate_only', $entry)) {
        $row['aggregate_only'] = (bool) $entry['aggregate_only'];
    }
    $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($line === false) {
        return ['ok' => false, 'code' => 'ledger_encode_failed'];
    }
    $written = @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
    if ($written === false) {
        return ['ok' => false, 'code' => 'ledger_write_failed'];
    }
    return ['ok' => true, 'code' => '', 'row' => $row];
}

/**
 * Record an attempt. Rejects if this request_id already has a dispatched/settled trail
 * (prevents retries from creating untracked paid requests).
 *
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>}
 */
function rateb_runware_ledger_record_attempt(int $userId, string $requestId, array $entry = []): array
{
    $requestId = trim($requestId);
    if ($requestId === '') {
        return ['ok' => false, 'code' => 'request_id_required'];
    }
    $locked = rateb_runware_ledger_with_lock($userId, static function () use ($userId, $requestId, $entry) {
        if (rateb_runware_ledger_has_event($userId, $requestId, 'settlement')) {
            return ['ok' => false, 'code' => 'already_settled'];
        }
        if (rateb_runware_ledger_has_event($userId, $requestId, 'provider_response')) {
            return ['ok' => false, 'code' => 'already_dispatched'];
        }
        foreach (rateb_runware_ledger_find_by_request_id($userId, $requestId) as $row) {
            $status = (string) ($row['status'] ?? '');
            if (in_array($status, ['dispatched', 'settled', 'provider_received'], true)) {
                return ['ok' => false, 'code' => 'retry_blocked'];
            }
            if ((string) ($row['event'] ?? '') === 'attempt') {
                return ['ok' => false, 'code' => 'duplicate_attempt'];
            }
        }
        $entry['event'] = 'attempt';
        $entry['request_id'] = $requestId;
        $entry['status'] = (string) ($entry['status'] ?? 'planned');
        $entry['modality'] = (string) ($entry['modality'] ?? 'video');
        return rateb_runware_ledger_append($userId, $entry);
    });
    if (!$locked['ok']) {
        return ['ok' => false, 'code' => (string) $locked['code']];
    }
    /** @var array{ok:bool,code:string,row?:array<string,mixed>} $result */
    $result = $locked['result'];
    return $result;
}

/**
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>}
 */
function rateb_runware_ledger_record_provider_response(int $userId, string $requestId, array $entry = []): array
{
    $requestId = trim($requestId);
    if ($requestId === '') {
        return ['ok' => false, 'code' => 'request_id_required'];
    }
    $locked = rateb_runware_ledger_with_lock($userId, static function () use ($userId, $requestId, $entry) {
        if (!rateb_runware_ledger_has_event($userId, $requestId, 'attempt')) {
            return ['ok' => false, 'code' => 'attempt_required'];
        }
        if (rateb_runware_ledger_has_event($userId, $requestId, 'provider_response')) {
            return ['ok' => false, 'code' => 'duplicate_provider_response'];
        }
        $entry['event'] = 'provider_response';
        $entry['request_id'] = $requestId;
        $entry['status'] = (string) ($entry['status'] ?? 'provider_received');
        $entry['modality'] = (string) ($entry['modality'] ?? 'video');
        return rateb_runware_ledger_append($userId, $entry);
    });
    if (!$locked['ok']) {
        return ['ok' => false, 'code' => (string) $locked['code']];
    }
    /** @var array{ok:bool,code:string,row?:array<string,mixed>} $result */
    $result = $locked['result'];
    return $result;
}

/**
 * Mark permit consumed / about to reach provider (Phase 2 freeze trail).
 *
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>}
 */
function rateb_runware_ledger_record_dispatch(int $userId, string $requestId, array $entry = []): array
{
    $requestId = trim($requestId);
    if ($requestId === '') {
        return ['ok' => false, 'code' => 'request_id_required'];
    }
    $locked = rateb_runware_ledger_with_lock($userId, static function () use ($userId, $requestId, $entry) {
        if (!rateb_runware_ledger_has_event($userId, $requestId, 'attempt')) {
            return ['ok' => false, 'code' => 'attempt_required'];
        }
        if (rateb_runware_ledger_has_event($userId, $requestId, 'dispatch')) {
            return ['ok' => false, 'code' => 'duplicate_dispatch'];
        }
        if (rateb_runware_ledger_has_event($userId, $requestId, 'settlement')) {
            return ['ok' => false, 'code' => 'already_settled'];
        }
        $entry['event'] = 'dispatch';
        $entry['request_id'] = $requestId;
        $entry['status'] = (string) ($entry['status'] ?? 'submitted');
        $entry['modality'] = (string) ($entry['modality'] ?? 'video');
        return rateb_runware_ledger_append($userId, $entry);
    });
    if (!$locked['ok']) {
        return ['ok' => false, 'code' => (string) $locked['code']];
    }
    /** @var array{ok:bool,code:string,row?:array<string,mixed>} $result */
    $result = $locked['result'];
    return $result;
}

/**
 * Record one-shot permit consumption after durable UUID persistence (crash-safe order).
 * Requires a prepared submission first. Duplicate permit_consume is rejected.
 *
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>}
 */
function rateb_runware_ledger_record_permit_consume(int $userId, string $requestId, array $entry = []): array
{
    $requestId = trim($requestId);
    if ($userId < 1 || $requestId === '') {
        return ['ok' => false, 'code' => 'invalid_args'];
    }
    $locked = rateb_runware_ledger_with_lock($userId, static function () use ($userId, $requestId, $entry) {
        if (!rateb_runware_ledger_has_event($userId, $requestId, 'attempt')) {
            return ['ok' => false, 'code' => 'attempt_required'];
        }
        $hasPrepared = false;
        foreach (rateb_runware_ledger_find_by_request_id($userId, $requestId) as $row) {
            if (($row['event'] ?? '') === 'submission' && ($row['status'] ?? '') === 'prepared') {
                $hasPrepared = true;
                break;
            }
        }
        if (!$hasPrepared) {
            return ['ok' => false, 'code' => 'uuid_not_prepared'];
        }
        if (rateb_runware_ledger_has_event($userId, $requestId, 'permit_consume')) {
            return ['ok' => false, 'code' => 'duplicate_permit_consume'];
        }
        if (rateb_runware_ledger_has_event($userId, $requestId, 'settlement')) {
            return ['ok' => false, 'code' => 'already_settled'];
        }
        $entry['event'] = 'permit_consume';
        $entry['request_id'] = $requestId;
        $entry['status'] = (string) ($entry['status'] ?? 'consumed');
        $entry['modality'] = (string) ($entry['modality'] ?? 'video');
        return rateb_runware_ledger_append($userId, $entry);
    });
    if (!$locked['ok']) {
        return ['ok' => false, 'code' => (string) $locked['code']];
    }
    /** @var array{ok:bool,code:string,row?:array<string,mixed>} $result */
    $result = $locked['result'];
    return $result;
}

/**
 * RFC-4122 v4 UUID for Runware client-supplied taskUUID (matches project image/video helpers).
 */
function rateb_runware_ledger_new_task_uuid(): string
{
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/**
 * @return list<string>
 */
function rateb_runware_ledger_submission_lifecycle_statuses(): array
{
    return ['prepared', 'submitting', 'submitted', 'submission_unknown'];
}

/**
 * Append-only submission lifecycle. UUID is immutable after prepared.
 * Transitions: prepared → submitting → submitted | submission_unknown.
 *
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>,task_uuid?:string}
 */
function rateb_runware_ledger_record_submission(int $userId, string $requestId, string $status, array $entry = []): array
{
    $requestId = trim($requestId);
    $status = trim($status);
    if ($requestId === '') {
        return ['ok' => false, 'code' => 'request_id_required'];
    }
    if (!in_array($status, rateb_runware_ledger_submission_lifecycle_statuses(), true)) {
        return ['ok' => false, 'code' => 'invalid_submission_status'];
    }
    $locked = rateb_runware_ledger_with_lock($userId, static function () use ($userId, $requestId, $status, $entry) {
        if (!rateb_runware_ledger_has_event($userId, $requestId, 'attempt')) {
            return ['ok' => false, 'code' => 'attempt_required'];
        }
        if (rateb_runware_ledger_has_event($userId, $requestId, 'settlement')) {
            return ['ok' => false, 'code' => 'already_settled'];
        }

        $rows = rateb_runware_ledger_find_by_request_id($userId, $requestId);
        $existingUuid = '';
        $seen = [];
        foreach ($rows as $row) {
            if ((string) ($row['event'] ?? '') !== 'submission') {
                continue;
            }
            $st = (string) ($row['status'] ?? '');
            $seen[$st] = true;
            $uuid = trim((string) ($row['task_uuid'] ?? ''));
            if ($uuid !== '' && $existingUuid === '') {
                $existingUuid = $uuid;
            }
        }

        if ($status === 'prepared') {
            if (isset($seen['prepared']) || isset($seen['submitting']) || isset($seen['submitted']) || isset($seen['submission_unknown'])) {
                return ['ok' => false, 'code' => 'submission_already_started'];
            }
            $uuid = trim((string) ($entry['task_uuid'] ?? ''));
            if ($uuid === '') {
                return ['ok' => false, 'code' => 'task_uuid_required'];
            }
        } else {
            if ($existingUuid === '') {
                return ['ok' => false, 'code' => 'prepared_required'];
            }
            if ($status === 'submitting' && isset($seen['submitting'])) {
                return ['ok' => false, 'code' => 'duplicate_submitting'];
            }
            if ($status === 'submitting' && (isset($seen['submitted']) || isset($seen['submission_unknown']))) {
                return ['ok' => false, 'code' => 'submission_already_finished'];
            }
            if (in_array($status, ['submitted', 'submission_unknown'], true)
                && (isset($seen['submitted']) || isset($seen['submission_unknown']))) {
                return ['ok' => false, 'code' => 'duplicate_submission_result'];
            }
            if (!isset($seen['prepared'])) {
                return ['ok' => false, 'code' => 'prepared_required'];
            }
            $incomingUuid = trim((string) ($entry['task_uuid'] ?? ''));
            if ($incomingUuid !== '' && $incomingUuid !== $existingUuid) {
                return ['ok' => false, 'code' => 'task_uuid_immutable'];
            }
            $uuid = $existingUuid;
        }

        $entry['event'] = 'submission';
        $entry['request_id'] = $requestId;
        $entry['status'] = $status;
        $entry['task_uuid'] = $uuid;
        $entry['modality'] = (string) ($entry['modality'] ?? 'video');
        $appended = rateb_runware_ledger_append($userId, $entry);
        if (!$appended['ok']) {
            return $appended;
        }
        $appended['task_uuid'] = $uuid;
        return $appended;
    });
    if (!$locked['ok']) {
        return ['ok' => false, 'code' => (string) $locked['code']];
    }
    /** @var array{ok:bool,code:string,row?:array<string,mixed>,task_uuid?:string} $result */
    $result = $locked['result'];
    return $result;
}

/**
 * @return array{
 *   has_submission:bool,
 *   state:string,
 *   task_uuid:string,
 *   request_id:string,
 *   air_id:string,
 *   duration_sec?:int|string,
 *   resolution?:string,
 *   pricing_version?:string,
 *   created_at?:string,
 *   unresolved:bool
 * }
 */
function rateb_runware_ledger_request_submission_snapshot(int $userId, string $requestId): array
{
    $requestId = trim($requestId);
    $empty = [
        'has_submission' => false,
        'state' => '',
        'task_uuid' => '',
        'request_id' => $requestId,
        'air_id' => '',
        'unresolved' => false,
    ];
    if ($requestId === '') {
        return $empty;
    }
    $rows = rateb_runware_ledger_find_by_request_id($userId, $requestId);
    if ($rows === []) {
        return $empty;
    }
    $state = '';
    $taskUuid = '';
    $airId = '';
    $duration = null;
    $resolution = null;
    $pricing = null;
    $createdAt = null;
    foreach ($rows as $row) {
        if ((string) ($row['event'] ?? '') !== 'submission') {
            continue;
        }
        $state = (string) ($row['status'] ?? $state);
        $uuid = trim((string) ($row['task_uuid'] ?? ''));
        if ($uuid !== '') {
            $taskUuid = $uuid;
        }
        if ((string) ($row['air_id'] ?? '') !== '') {
            $airId = (string) $row['air_id'];
        }
        if (isset($row['duration_sec'])) {
            $duration = $row['duration_sec'];
        }
        if (isset($row['resolution'])) {
            $resolution = (string) $row['resolution'];
        }
        if (isset($row['pricing_version'])) {
            $pricing = (string) $row['pricing_version'];
        }
        if (isset($row['created_at'])) {
            $createdAt = (string) $row['created_at'];
        }
    }
    if ($state === '') {
        return $empty;
    }
    $unresolvedInfo = rateb_runware_ledger_request_unresolved_state($rows);
    $out = [
        'has_submission' => true,
        'state' => $state,
        'task_uuid' => $taskUuid,
        'request_id' => $requestId,
        'air_id' => $airId,
        'unresolved' => !empty($unresolvedInfo['unresolved']),
    ];
    if ($duration !== null) {
        $out['duration_sec'] = $duration;
    }
    if ($resolution !== null) {
        $out['resolution'] = $resolution;
    }
    if ($pricing !== null) {
        $out['pricing_version'] = $pricing;
    }
    if ($createdAt !== null) {
        $out['created_at'] = $createdAt;
    }
    return $out;
}

/**
 * Idempotent settlement: second settle for same request_id → duplicate_settlement.
 *
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>}
 */
function rateb_runware_ledger_record_settlement(int $userId, string $requestId, array $entry = []): array
{
    $requestId = trim($requestId);
    if ($requestId === '') {
        return ['ok' => false, 'code' => 'request_id_required'];
    }
    $locked = rateb_runware_ledger_with_lock($userId, static function () use ($userId, $requestId, $entry) {
        if (rateb_runware_ledger_has_event($userId, $requestId, 'settlement')) {
            return ['ok' => false, 'code' => 'duplicate_settlement'];
        }
        if (!rateb_runware_ledger_has_event($userId, $requestId, 'attempt')) {
            return ['ok' => false, 'code' => 'attempt_required'];
        }
        $entry['event'] = 'settlement';
        $entry['request_id'] = $requestId;
        $entry['status'] = (string) ($entry['status'] ?? 'settled');
        $entry['modality'] = (string) ($entry['modality'] ?? 'video');
        return rateb_runware_ledger_append($userId, $entry);
    });
    if (!$locked['ok']) {
        return ['ok' => false, 'code' => (string) $locked['code']];
    }
    /** @var array{ok:bool,code:string,row?:array<string,mixed>} $result */
    $result = $locked['result'];
    return $result;
}

/**
 * Sum attributable USD for one user.
 * Settled request_ids count actual (else estimated) once.
 * Open attempts (no settlement) count estimated_usd.
 */
function rateb_runware_ledger_sum_usd(int $userId, ?int $sinceTs = null): float
{
    $rows = rateb_runware_ledger_read_rows($userId);
    if ($rows === []) {
        return 0.0;
    }
    $settledIds = [];
    foreach ($rows as $row) {
        if ((string) ($row['event'] ?? '') !== 'settlement') {
            continue;
        }
        $rid = (string) ($row['request_id'] ?? '');
        if ($rid !== '') {
            $settledIds[$rid] = true;
        }
    }
    $sum = 0.0;
    foreach ($rows as $row) {
        $ts = (int) ($row['ts'] ?? 0);
        if ($sinceTs !== null && $ts < $sinceTs) {
            continue;
        }
        $event = (string) ($row['event'] ?? '');
        $rid = (string) ($row['request_id'] ?? '');
        if (in_array($event, [
            'provider_response', 'permit_failure', 'dispatch', 'submission',
            'recovery', 'reconcile', 'manual_resolution',
        ], true)) {
            continue;
        }
        if ($event === 'settlement') {
            if ($row['actual_usd'] !== null && $row['actual_usd'] !== '') {
                $sum += (float) $row['actual_usd'];
            } else {
                $sum += (float) ($row['estimated_usd'] ?? 0);
            }
            continue;
        }
        // Open attempts / usage / legacy rows: count estimate once until settled.
        if ($rid !== '' && isset($settledIds[$rid])) {
            continue;
        }
        $sum += (float) ($row['estimated_usd'] ?? 0);
    }
    return round($sum, 6);
}

/**
 * @return array{ok:bool,code:string,used_usd?:float,cap_usd?:float}
 */
function rateb_runware_ledger_check_daily_cap(int $userId, float $addUsd, float $dailyCapUsd): array
{
    if ($userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required'];
    }
    if ($dailyCapUsd <= 0) {
        return ['ok' => false, 'code' => 'daily_cap_unset'];
    }
    if ($addUsd < 0) {
        return ['ok' => false, 'code' => 'invalid_amount'];
    }
    $dayStart = strtotime('today', time());
    if ($dayStart === false) {
        $dayStart = time() - 86400;
    }
    $used = rateb_runware_ledger_sum_usd($userId, (int) $dayStart);
    if (($used + $addUsd) > $dailyCapUsd + 1e-9) {
        return [
            'ok' => false,
            'code' => 'daily_cap_exceeded',
            'used_usd' => $used,
            'cap_usd' => $dailyCapUsd,
        ];
    }
    return [
        'ok' => true,
        'code' => '',
        'used_usd' => $used,
        'cap_usd' => $dailyCapUsd,
    ];
}

function rateb_runware_ledger_default_daily_cap_usd(): float
{
    $raw = getenv('RATEB_RUNWARE_USER_DAILY_CAP_USD');
    if (is_string($raw) && is_numeric(trim($raw))) {
        $v = (float) trim($raw);
        if ($v > 0) {
            return $v;
        }
    }
    return 2.0;
}

/**
 * Attempt statuses that never reached the provider — must NOT freeze permit issue.
 *
 * @return list<string>
 */
function rateb_runware_ledger_non_billable_attempt_statuses(): array
{
    return [
        'dry_run',
        'live_dispatch_disabled',
        'refused_pre_dispatch',
        'permit_consume_failed',
        'reconcile_shell',
    ];
}

/**
 * Settlement statuses that leave financial outcome unknown — keep freeze active.
 *
 * @return list<string>
 */
function rateb_runware_ledger_unresolved_settlement_statuses(): array
{
    return [
        'failed_unknown_cost',
        'unknown_cost',
        'exception',
    ];
}

/**
 * Whether a settlement row conclusively closes the request for permit-freeze purposes.
 *
 * @param array<string,mixed> $row
 */
function rateb_runware_ledger_settlement_is_conclusive(array $row): bool
{
    if ((string) ($row['event'] ?? '') !== 'settlement') {
        return false;
    }
    $status = (string) ($row['status'] ?? '');
    if (in_array($status, rateb_runware_ledger_unresolved_settlement_statuses(), true)) {
        return false;
    }
    // settled | failed | cost_rejected | persist_failed | never_accepted | reconciled_*
    return $status !== '';
}

/**
 * @return array{ok:bool,code:string,path?:string}
 */
function rateb_runware_ledger_usage_dir(): array
{
    $root = defined('MEDIA_ROOT') ? (string) MEDIA_ROOT : '';
    if ($root === '' || !is_dir($root)) {
        return ['ok' => false, 'code' => 'ledger_root_unavailable'];
    }
    $dir = rtrim($root, "/\\") . DIRECTORY_SEPARATOR . '_runware_usage';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        return ['ok' => false, 'code' => 'ledger_dir_unavailable'];
    }
    return ['ok' => true, 'code' => '', 'path' => $dir];
}

/**
 * Platform lock for scan+issue of owner Runware paid permits (shared API key).
 *
 * @template T
 * @param callable():T $fn
 * @return array{ok:bool,code:string,result?:mixed}
 */
function rateb_runware_owner_lab_with_freeze_lock(callable $fn): array
{
    $dirInfo = rateb_runware_ledger_usage_dir();
    if (!$dirInfo['ok']) {
        return ['ok' => false, 'code' => (string) $dirInfo['code']];
    }
    $lockPath = (string) $dirInfo['path'] . DIRECTORY_SEPARATOR . '_owner_lab_freeze.lock';
    $fh = @fopen($lockPath, 'c+');
    if ($fh === false) {
        return ['ok' => false, 'code' => 'freeze_lock_failed'];
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return ['ok' => false, 'code' => 'freeze_lock_failed'];
        }
        return ['ok' => true, 'code' => '', 'result' => $fn()];
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * @return list<int>
 */
function rateb_runware_ledger_list_user_ids(): array
{
    $dirInfo = rateb_runware_ledger_usage_dir();
    if (!$dirInfo['ok']) {
        return [];
    }
    $ids = [];
    foreach (scandir((string) $dirInfo['path']) ?: [] as $name) {
        if (preg_match('/^(\d+)\.jsonl$/', $name, $m)) {
            $ids[] = (int) $m[1];
        }
    }
    sort($ids);
    return $ids;
}

/**
 * Evaluate one request_id trail for unresolved financial risk.
 *
 * @param list<array<string,mixed>> $rows
 * @return array{unresolved:bool,reason:string,status?:string}
 */
function rateb_runware_ledger_request_unresolved_state(array $rows): array
{
    if ($rows === []) {
        return ['unresolved' => false, 'reason' => ''];
    }

    $hasAttempt = false;
    $attemptStatus = '';
    $hasDispatch = false;
    $hasSubmission = false;
    $submissionStatus = '';
    $hasProviderResponse = false;
    $providerStatus = '';
    $hasConclusiveSettlement = false;
    $hasUnresolvedSettlement = false;
    $unresolvedSettlementStatus = '';

    foreach ($rows as $row) {
        $event = (string) ($row['event'] ?? '');
        $status = (string) ($row['status'] ?? '');
        if ($event === 'attempt') {
            $hasAttempt = true;
            $attemptStatus = $status !== '' ? $status : $attemptStatus;
            if (in_array($status, ['submitted', 'dispatched'], true)) {
                $hasDispatch = true;
            }
        }
        if ($event === 'dispatch') {
            $hasDispatch = true;
        }
        if ($event === 'submission' && in_array($status, rateb_runware_ledger_submission_lifecycle_statuses(), true)) {
            $hasSubmission = true;
            $submissionStatus = $status;
        }
        if ($event === 'provider_response') {
            $hasProviderResponse = true;
            $providerStatus = $status !== '' ? $status : $providerStatus;
        }
        if ($event === 'settlement') {
            if (rateb_runware_ledger_settlement_is_conclusive($row)) {
                $hasConclusiveSettlement = true;
            } else {
                $hasUnresolvedSettlement = true;
                $unresolvedSettlementStatus = $status !== '' ? $status : 'failed_unknown_cost';
            }
        }
    }

    if ($hasConclusiveSettlement) {
        return ['unresolved' => false, 'reason' => ''];
    }

    if ($hasUnresolvedSettlement) {
        $st = $unresolvedSettlementStatus !== '' ? $unresolvedSettlementStatus : 'failed_unknown_cost';
        $reason = $st === 'unknown_cost' ? 'unknown_cost' : 'failed_unknown_cost';
        return [
            'unresolved' => true,
            'reason' => $reason,
            'status' => $st,
        ];
    }

    // Phase 3 async lifecycle without conclusive settlement freezes permits.
    if ($hasSubmission) {
        $reason = $submissionStatus === 'submission_unknown'
            ? 'submission_unknown'
            : ($submissionStatus === 'submitted' ? 'submitted_unsettled' : 'submission_unresolved');
        return [
            'unresolved' => true,
            'reason' => $reason,
            'status' => $submissionStatus,
        ];
    }

    if ($hasProviderResponse) {
        if (in_array($providerStatus, ['unknown_cost'], true)) {
            return ['unresolved' => true, 'reason' => 'unknown_cost', 'status' => 'unknown_cost'];
        }
        return [
            'unresolved' => true,
            'reason' => 'submitted_unsettled',
            'status' => $providerStatus !== '' ? $providerStatus : 'provider_received',
        ];
    }

    if ($hasDispatch) {
        return ['unresolved' => true, 'reason' => 'submitted_unsettled', 'status' => 'submitted'];
    }

    // Attempt-only trails that never reached provider are excluded.
    if ($hasAttempt && in_array($attemptStatus, rateb_runware_ledger_non_billable_attempt_statuses(), true)) {
        return ['unresolved' => false, 'reason' => ''];
    }

    // Legacy "planned" without dispatch/provider/settlement: treat as non-billable
    // (disarmed path used to write planned). Do not freeze.
    if ($hasAttempt && in_array($attemptStatus, ['planned', 'recorded', ''], true)) {
        return ['unresolved' => false, 'reason' => ''];
    }

    return ['unresolved' => false, 'reason' => ''];
}

/**
 * Platform-wide scan (shared Runware key): any unresolved owner attempt freezes new permits.
 *
 * @return array{
 *   ok:bool,
 *   code:string,
 *   unresolved:bool,
 *   reason?:string,
 *   request_id?:string,
 *   user_id?:int,
 *   status?:string,
 *   message_ar?:string,
 *   detail?:string
 * }
 */
function rateb_runware_owner_lab_unresolved_scan(): array
{
    $dirInfo = rateb_runware_ledger_usage_dir();
    if (!$dirInfo['ok']) {
        // No ledger root → nothing to freeze on (fail open for missing MEDIA_ROOT in non-lab contexts).
        if ((string) $dirInfo['code'] === 'ledger_root_unavailable') {
            return ['ok' => true, 'code' => '', 'unresolved' => false];
        }
        return [
            'ok' => false,
            'code' => (string) $dirInfo['code'],
            'unresolved' => true,
            'reason' => (string) $dirInfo['code'],
            'message_ar' => 'تعذر فحص سجل محاولات Runware. لا يمكن إصدار تصريح جديد حالياً.',
            'detail' => (string) $dirInfo['code'],
        ];
    }

    foreach (rateb_runware_ledger_list_user_ids() as $userId) {
        $byRequest = [];
        foreach (rateb_runware_ledger_read_rows($userId) as $row) {
            $rid = trim((string) ($row['request_id'] ?? ''));
            if ($rid === '') {
                continue;
            }
            $byRequest[$rid][] = $row;
        }
        foreach ($byRequest as $requestId => $rows) {
            $state = rateb_runware_ledger_request_unresolved_state($rows);
            if (!empty($state['unresolved'])) {
                $reason = (string) ($state['reason'] ?? 'unresolved_runware_attempt');
                $messageAr = rateb_runware_owner_lab_unresolved_message_ar($reason);
                $taskUuid = '';
                foreach ($rows as $row) {
                    $u = trim((string) ($row['task_uuid'] ?? ''));
                    if ($u !== '') {
                        $taskUuid = $u;
                    }
                }
                return [
                    'ok' => true,
                    'code' => 'unresolved_runware_attempt',
                    'unresolved' => true,
                    'reason' => $reason,
                    'request_id' => $requestId,
                    'user_id' => $userId,
                    'status' => (string) ($state['status'] ?? ''),
                    'task_uuid' => $taskUuid,
                    'message_ar' => $messageAr,
                    'detail' => 'reason=' . $reason
                        . ';request_id=' . $requestId
                        . ';user_id=' . $userId
                        . ';status=' . (string) ($state['status'] ?? '')
                        . ($taskUuid !== '' ? ';task_uuid=' . $taskUuid : ''),
                ];
            }
        }
    }

    return ['ok' => true, 'code' => '', 'unresolved' => false];
}

function rateb_runware_owner_lab_unresolved_message_ar(string $reason): string
{
    if ($reason === 'submission_unknown') {
        return 'تعذر تأكيد إرسال المهمة إلى Runware. الحالة غير محسومة — لا تُعد الإرسال. احتفظ بمعرّف المحاولة ومعرّف المهمة للاسترداد لاحقاً.';
    }
    if (in_array($reason, ['submission_unresolved', 'submitted_unsettled'], true)) {
        return 'يوجد إرسال Runware غير مكتمل أو غير مسوّى. لا تُصدر تصريحاً جديداً ولا تُنشئ مهمة ثانية.';
    }
    return 'يوجد محاولة Runware سابقة غير محسومة مالياً. أوقف إصدار التصاريح حتى تتم تسوية المحاولة أو استرداد حالتها.';
}

/**
 * Latest open (unresolved) owner-lab attempt for admin display / stable request_id reuse.
 *
 * @return array{
 *   open:bool,
 *   request_id:string,
 *   task_uuid:string,
 *   submission_state:string,
 *   unresolved:bool,
 *   user_id:int,
 *   message_ar:string,
 *   detail:string
 * }
 */
function rateb_runware_owner_lab_open_attempt_summary(): array
{
    $empty = [
        'open' => false,
        'request_id' => '',
        'task_uuid' => '',
        'submission_state' => '',
        'unresolved' => false,
        'user_id' => 0,
        'message_ar' => '',
        'detail' => '',
    ];
    $scan = rateb_runware_owner_lab_unresolved_scan();
    if (empty($scan['unresolved'])) {
        return $empty;
    }
    $requestId = (string) ($scan['request_id'] ?? '');
    $userId = (int) ($scan['user_id'] ?? 0);
    $snap = $userId > 0 && $requestId !== ''
        ? rateb_runware_ledger_request_submission_snapshot($userId, $requestId)
        : ['state' => (string) ($scan['status'] ?? ''), 'task_uuid' => (string) ($scan['task_uuid'] ?? '')];
    return [
        'open' => true,
        'request_id' => $requestId,
        'task_uuid' => (string) ($snap['task_uuid'] ?? ($scan['task_uuid'] ?? '')),
        'submission_state' => (string) ($snap['state'] ?? ($scan['status'] ?? '')),
        'unresolved' => true,
        'user_id' => $userId,
        'message_ar' => (string) ($scan['message_ar'] ?? ''),
        'detail' => (string) ($scan['detail'] ?? ''),
    ];
}

/**
 * Arabic + machine-readable freeze summary for admin UI.
 *
 * @return array{frozen:bool,code:string,message_ar:string,detail:string,request_id?:string,reason?:string,task_uuid?:string,submission_state?:string}
 */
function rateb_runware_owner_lab_permit_freeze_status(): array
{
    $scan = rateb_runware_owner_lab_unresolved_scan();
    if (!empty($scan['unresolved'])) {
        $open = rateb_runware_owner_lab_open_attempt_summary();
        return [
            'frozen' => true,
            'code' => (string) ($scan['code'] ?? 'unresolved_runware_attempt'),
            'message_ar' => (string) ($scan['message_ar'] ?? 'يوجد محاولة Runware غير محسومة. لا يمكن إصدار تصريح جديد.'),
            'detail' => (string) ($scan['detail'] ?? ''),
            'request_id' => (string) ($scan['request_id'] ?? ''),
            'reason' => (string) ($scan['reason'] ?? ''),
            'task_uuid' => (string) ($open['task_uuid'] ?? ''),
            'submission_state' => (string) ($open['submission_state'] ?? ''),
        ];
    }
    return [
        'frozen' => false,
        'code' => '',
        'message_ar' => '',
        'detail' => '',
    ];
}
