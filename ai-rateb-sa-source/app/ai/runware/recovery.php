<?php
declare(strict_types=1);

/**
 * Phase 4 — Owner Runware task recovery (no videoInference, no auto financial settle).
 *
 * Documented recovery mechanisms used in this project style:
 * - getResponse (already used by RunwareVideoProvider::getTaskStatus)
 * - getTaskDetails (same taskUUID lookup shape; never a new inference submit)
 *
 * Live provider transport stays disarmed unless a test injects a transport.
 */

require_once __DIR__ . '/ledger.php';

/** Recovery task-status classes (conservative). */
function rateb_runware_recovery_classes(): array
{
    return ['pending', 'completed', 'failed', 'unknown'];
}

/**
 * Live recovery HTTP is intentionally disarmed in Phase 4.
 */
function rateb_runware_recovery_transport_armed(): bool
{
    return false;
}

/**
 * Fingerprint for RUNWARE_API_KEY — never the secret itself.
 */
function rateb_runware_api_key_fingerprint(): string
{
    $key = getenv('RUNWARE_API_KEY');
    $key = is_string($key) ? trim($key) : '';
    if ($key === '') {
        return 'unset';
    }
    return 'rwk_' . substr(hash('sha256', $key), 0, 16);
}

/**
 * Build recovery payloads for the original durable UUID.
 * Explicitly excludes videoInference / imageInference / any billable create.
 *
 * @return list<array<string,mixed>>
 */
function rateb_runware_recovery_build_payloads(string $taskUuid): array
{
    $taskUuid = trim($taskUuid);
    if ($taskUuid === '') {
        return [];
    }
    return [
        [
            'taskType' => 'getResponse',
            'taskUUID' => $taskUuid,
        ],
        [
            'taskType' => 'getTaskDetails',
            'taskUUID' => $taskUuid,
        ],
    ];
}

/**
 * True if a payload list (or single payload) would submit a new billable inference.
 *
 * @param mixed $payloads
 */
function rateb_runware_recovery_payloads_contain_inference(mixed $payloads): bool
{
    if (!is_array($payloads)) {
        return false;
    }
    $rows = $payloads;
    if (isset($payloads['taskType'])) {
        $rows = [$payloads];
    }
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $type = strtolower((string) ($row['taskType'] ?? ''));
        if (in_array($type, ['videoinference', 'imageinference', 'audioinference', 'imagecontrolnetpreprocess'], true)) {
            return true;
        }
        if (str_contains($type, 'inference') && !in_array($type, ['getresponse', 'gettaskdetails'], true)) {
            return true;
        }
    }
    return false;
}

/**
 * Classify a provider recovery row conservatively.
 *
 * @param array<string,mixed> $row
 * @return 'pending'|'completed'|'failed'|'unknown'
 */
function rateb_runware_recovery_classify(array $row): string
{
    if (!empty($row['timeout']) || !empty($row['connection_lost'])) {
        // Timeout is NOT proof of failure.
        return 'unknown';
    }
    $outcome = strtolower(trim((string) ($row['submission_outcome'] ?? $row['outcome'] ?? '')));
    if (in_array($outcome, ['timeout', 'connection_lost', 'ambiguous'], true)) {
        return 'unknown';
    }
    $status = strtolower(trim((string) ($row['status'] ?? $row['task_status'] ?? '')));
    if (in_array($status, ['pending', 'processing', 'running', 'queued', 'in_progress'], true)) {
        return 'pending';
    }
    if (in_array($status, ['error', 'failed', 'cancelled', 'canceled'], true)) {
        return 'failed';
    }
    $videoUrl = (string) ($row['videoURL'] ?? $row['videoUrl'] ?? $row['url'] ?? '');
    if ($status === 'completed' || ($videoUrl !== '' && str_starts_with($videoUrl, 'https://'))) {
        return 'completed';
    }
    if ($status === '' && $videoUrl === '' && empty($row['ok']) && empty($row['data'])) {
        return 'unknown';
    }
    if ($status === 'success' || $status === 'succeeded') {
        return 'completed';
    }
    return 'unknown';
}

/**
 * Append-only recovery event (many attempts allowed; never overwrites history).
 *
 * @param array<string,mixed> $entry
 * @return array{ok:bool,code:string,row?:array<string,mixed>}
 */
function rateb_runware_ledger_record_recovery(int $userId, string $requestId, array $entry): array
{
    $requestId = trim($requestId);
    if ($requestId === '') {
        return ['ok' => false, 'code' => 'request_id_required'];
    }
    $locked = rateb_runware_ledger_with_lock($userId, static function () use ($userId, $requestId, $entry) {
        if (!rateb_runware_ledger_has_event($userId, $requestId, 'attempt')) {
            return ['ok' => false, 'code' => 'attempt_required'];
        }
        $entry['event'] = 'recovery';
        $entry['request_id'] = $requestId;
        $entry['modality'] = (string) ($entry['modality'] ?? 'video');
        $entry['status'] = (string) ($entry['status'] ?? 'recorded');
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
 * Latest recovery snapshot for a request.
 *
 * @return array{
 *   has_recovery:bool,
 *   recovery_class:string,
 *   recovery_method:string,
 *   task_uuid:string,
 *   status:string,
 *   actual_usd:float|null,
 *   ts:int,
 *   attempts:int
 * }
 */
function rateb_runware_ledger_request_recovery_snapshot(int $userId, string $requestId): array
{
    $empty = [
        'has_recovery' => false,
        'recovery_class' => '',
        'recovery_method' => '',
        'task_uuid' => '',
        'status' => '',
        'actual_usd' => null,
        'ts' => 0,
        'attempts' => 0,
    ];
    $rows = rateb_runware_ledger_find_by_request_id($userId, $requestId);
    $attempts = 0;
    $last = null;
    foreach ($rows as $row) {
        if ((string) ($row['event'] ?? '') !== 'recovery') {
            continue;
        }
        $attempts++;
        $last = $row;
    }
    if ($last === null) {
        return $empty;
    }
    return [
        'has_recovery' => true,
        'recovery_class' => (string) ($last['recovery_class'] ?? $last['status'] ?? ''),
        'recovery_method' => (string) ($last['recovery_method'] ?? ''),
        'task_uuid' => (string) ($last['task_uuid'] ?? ''),
        'status' => (string) ($last['status'] ?? ''),
        'actual_usd' => array_key_exists('actual_usd', $last) && $last['actual_usd'] !== null
            ? (float) $last['actual_usd']
            : null,
        'ts' => (int) ($last['ts'] ?? 0),
        'attempts' => $attempts,
    ];
}

/**
 * Run recovery for an existing owner attempt. Never submits videoInference.
 *
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @param null|callable(array<string,mixed>):array<string,mixed> $transport
 * @return array<string,mixed>
 */
function rateb_runware_recovery_run(array $actor, string $requestId, ?callable $transport = null): array
{
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    $userId = (int) ($actor['user_id'] ?? 0);
    if ($userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required'];
    }
    $requestId = trim($requestId);
    if ($requestId === '') {
        return ['ok' => false, 'code' => 'request_id_required'];
    }

    $sub = rateb_runware_ledger_request_submission_snapshot($userId, $requestId);
    $taskUuid = trim((string) ($sub['task_uuid'] ?? ''));
    if ($taskUuid === '') {
        // Fall back to any ledger row for this request.
        foreach (rateb_runware_ledger_find_by_request_id($userId, $requestId) as $row) {
            $u = trim((string) ($row['task_uuid'] ?? ''));
            if ($u !== '') {
                $taskUuid = $u;
                break;
            }
        }
    }
    if ($taskUuid === '') {
        return ['ok' => false, 'code' => 'task_uuid_missing', 'request_id' => $requestId];
    }

    $payloads = rateb_runware_recovery_build_payloads($taskUuid);
    if ($payloads === [] || rateb_runware_recovery_payloads_contain_inference($payloads)) {
        return ['ok' => false, 'code' => 'recovery_payload_invalid', 'request_id' => $requestId, 'task_uuid' => $taskUuid];
    }

    rateb_runware_ledger_record_recovery($userId, $requestId, [
        'task_uuid' => $taskUuid,
        'status' => 'attempted',
        'recovery_method' => 'getResponse+getTaskDetails',
        'recovery_class' => 'unknown',
        'provider_code' => 'recovery_start',
        'air_id' => (string) ($sub['air_id'] ?? ''),
        'api_key_id' => rateb_runware_api_key_fingerprint(),
    ]);

    if ($transport === null && !rateb_runware_recovery_transport_armed()) {
        rateb_runware_ledger_record_recovery($userId, $requestId, [
            'task_uuid' => $taskUuid,
            'status' => 'transport_disabled',
            'recovery_method' => 'getResponse+getTaskDetails',
            'recovery_class' => 'unknown',
            'provider_code' => 'recovery_transport_disabled',
            'api_key_id' => rateb_runware_api_key_fingerprint(),
            'note' => 'Phase 4 keeps live recovery transport disarmed',
        ]);
        return [
            'ok' => false,
            'code' => 'recovery_transport_disabled',
            'request_id' => $requestId,
            'task_uuid' => $taskUuid,
            'payloads' => $payloads,
            'recovery_class' => 'unknown',
            'unresolved' => true,
            'auto_settled' => false,
            'message_ar' => 'استرداد المهمة جاهز لكن النقل إلى Runware معطّل في هذه المرحلة. لم يُرسل أي طلب.',
        ];
    }

    $spec = [
        'task_uuid' => $taskUuid,
        'request_id' => $requestId,
        'payloads' => $payloads,
        'forbid_inference' => true,
    ];
    /** @var array<string,mixed> $provider */
    $provider = $transport !== null ? $transport($spec) : ['timeout' => true, 'status' => ''];

    // Safety: refuse if inject tried to smuggle inference.
    if (rateb_runware_recovery_payloads_contain_inference($provider['payloads'] ?? null)
        || rateb_runware_recovery_payloads_contain_inference($provider['sent'] ?? null)
        || !empty($provider['videoInference'])) {
        rateb_runware_ledger_record_recovery($userId, $requestId, [
            'task_uuid' => $taskUuid,
            'status' => 'rejected',
            'recovery_method' => 'blocked',
            'recovery_class' => 'unknown',
            'provider_code' => 'inference_forbidden',
        ]);
        return [
            'ok' => false,
            'code' => 'inference_forbidden',
            'request_id' => $requestId,
            'task_uuid' => $taskUuid,
            'auto_settled' => false,
        ];
    }

    $class = rateb_runware_recovery_classify($provider);
    $method = (string) ($provider['recovery_method'] ?? 'getResponse+getTaskDetails');
    $cost = null;
    if (array_key_exists('cost', $provider) && is_numeric($provider['cost'])) {
        $cost = (float) $provider['cost'];
    } elseif (array_key_exists('actual_usd', $provider) && is_numeric($provider['actual_usd'])) {
        $cost = (float) $provider['actual_usd'];
    }

    // Returned UUID must match original — never accept a replacement.
    $returnedUuid = trim((string) ($provider['task_uuid'] ?? $provider['taskUUID'] ?? $taskUuid));
    if ($returnedUuid !== '' && $returnedUuid !== $taskUuid) {
        rateb_runware_ledger_record_recovery($userId, $requestId, [
            'task_uuid' => $taskUuid,
            'status' => 'uuid_mismatch',
            'recovery_method' => $method,
            'recovery_class' => 'unknown',
            'provider_code' => 'uuid_mismatch',
            'note' => 'provider_returned=' . $returnedUuid,
        ]);
        return [
            'ok' => false,
            'code' => 'task_uuid_immutable',
            'request_id' => $requestId,
            'task_uuid' => $taskUuid,
            'recovery_class' => 'unknown',
            'auto_settled' => false,
            'unresolved' => true,
        ];
    }

    rateb_runware_ledger_record_recovery($userId, $requestId, [
        'task_uuid' => $taskUuid,
        'status' => $class,
        'recovery_method' => $method,
        'recovery_class' => $class,
        'actual_usd' => $cost,
        'provider_code' => (string) ($provider['code'] ?? $class),
        'api_key_id' => rateb_runware_api_key_fingerprint(),
        'air_id' => (string) ($sub['air_id'] ?? ''),
    ]);

    // Phase 4: never auto-settle from recovery alone — even completed+cost.
    $unresolvedInfo = rateb_runware_ledger_request_unresolved_state(
        rateb_runware_ledger_find_by_request_id($userId, $requestId)
    );

    return [
        'ok' => true,
        'code' => '',
        'request_id' => $requestId,
        'task_uuid' => $taskUuid,
        'recovery_class' => $class,
        'actual_usd' => $cost,
        'provider_status' => (string) ($provider['status'] ?? ''),
        'unresolved' => !empty($unresolvedInfo['unresolved']),
        'auto_settled' => false,
        'freeze_reason' => (string) ($unresolvedInfo['reason'] ?? ''),
        'message_ar' => $class === 'completed'
            ? 'تم استرداد حالة المهمة كمكتملة، لكن التسوية المالية تتطلب دليلاً قاطعاً وموافقة المالك — لم تُحرَّر المحاولة تلقائياً.'
            : ($class === 'unknown' || $class === 'pending'
                ? 'نتيجة الاسترداد غير حاسمة. تبقى المحاولة مجمّدة ولا يُعاد الإرسال.'
                : 'استرداد المهمة سجّل حالة فشل لدى المزود. التسوية المالية ما زالت تتطلب دليلاً قاطعاً.'),
    ];
}

/**
 * Manual owner resolution with recorded evidence. Only conclusive evidence may settle.
 *
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @param array<string,mixed> $params
 * @return array<string,mixed>
 */
function rateb_runware_owner_lab_manual_resolve(array $actor, string $requestId, array $params): array
{
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    $userId = (int) ($actor['user_id'] ?? 0);
    if ($userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required'];
    }
    $requestId = trim($requestId);
    $evidenceType = trim((string) ($params['evidence_type'] ?? ''));
    $reason = trim((string) ($params['reason'] ?? ''));
    if ($requestId === '' || $evidenceType === '' || $reason === '') {
        return ['ok' => false, 'code' => 'evidence_required'];
    }

    $nonConclusive = ['estimate_only', 'aggregate_usage', 'balance_delta', 'possible_match', 'recovery_pending', 'recovery_unknown'];
    $conclusive = ['provider_task_cost', 'provider_task_failed_known_cost', 'never_accepted'];

    $sub = rateb_runware_ledger_request_submission_snapshot($userId, $requestId);
    $taskUuid = (string) ($sub['task_uuid'] ?? '');
    $actual = array_key_exists('actual_usd', $params) && is_numeric($params['actual_usd'])
        ? (float) $params['actual_usd']
        : null;

    // Record the resolution attempt always (audit), even when rejected.
    $resolution = [
        'event' => 'manual_resolution',
        'request_id' => $requestId,
        'task_uuid' => $taskUuid,
        'status' => 'recorded',
        'evidence_type' => $evidenceType,
        'reason' => mb_substr($reason, 0, 500),
        'operator_email' => (string) ($actor['email'] ?? ''),
        'operator_user_id' => $userId,
        'actual_usd' => $actual,
        'api_key_id' => rateb_runware_api_key_fingerprint(),
        'modality' => 'video',
        'created_at' => gmdate('c'),
    ];

    if (in_array($evidenceType, $nonConclusive, true)) {
        $resolution['status'] = 'rejected_inconclusive';
        $resolution['provider_code'] = 'inconclusive_evidence';
        rateb_runware_ledger_with_lock($userId, static function () use ($userId, $resolution) {
            return rateb_runware_ledger_append($userId, $resolution);
        });
        return [
            'ok' => false,
            'code' => 'inconclusive_evidence',
            'request_id' => $requestId,
            'task_uuid' => $taskUuid,
            'unresolved' => true,
            'message_ar' => 'الدليل غير قاطع (تقدير أو استخدام إجمالي). لا يمكن تحرير المحاولة أو إصدار تصريح جديد.',
        ];
    }

    if (!in_array($evidenceType, $conclusive, true)) {
        $resolution['status'] = 'rejected_unknown_evidence';
        rateb_runware_ledger_with_lock($userId, static function () use ($userId, $resolution) {
            return rateb_runware_ledger_append($userId, $resolution);
        });
        return ['ok' => false, 'code' => 'unknown_evidence_type', 'request_id' => $requestId];
    }

    if (in_array($evidenceType, ['provider_task_cost', 'provider_task_failed_known_cost'], true) && $actual === null) {
        $resolution['status'] = 'rejected_missing_cost';
        rateb_runware_ledger_with_lock($userId, static function () use ($userId, $resolution) {
            return rateb_runware_ledger_append($userId, $resolution);
        });
        return ['ok' => false, 'code' => 'cost_required', 'request_id' => $requestId];
    }

    $settlementStatus = match ($evidenceType) {
        'never_accepted' => 'never_accepted',
        'provider_task_failed_known_cost' => 'failed',
        default => 'settled',
    };

    $resolution['status'] = 'accepted';
    $resolution['provider_code'] = 'manual_resolve';
    rateb_runware_ledger_with_lock($userId, static function () use ($userId, $resolution) {
        return rateb_runware_ledger_append($userId, $resolution);
    });

    $settle = rateb_runware_ledger_record_settlement($userId, $requestId, [
        'task_uuid' => $taskUuid,
        'status' => $settlementStatus,
        'actual_usd' => $actual,
        'provider_code' => 'manual_resolve:' . $evidenceType,
        'air_id' => (string) ($sub['air_id'] ?? ''),
        'evidence_type' => $evidenceType,
        'reason' => mb_substr($reason, 0, 500),
        'operator_email' => (string) ($actor['email'] ?? ''),
        'operator_user_id' => $userId,
    ]);
    if (!$settle['ok']) {
        return [
            'ok' => false,
            'code' => (string) $settle['code'],
            'request_id' => $requestId,
            'task_uuid' => $taskUuid,
        ];
    }

    $scan = rateb_runware_owner_lab_unresolved_scan();
    return [
        'ok' => true,
        'code' => '',
        'request_id' => $requestId,
        'task_uuid' => $taskUuid,
        'settlement_status' => $settlementStatus,
        'unresolved' => !empty($scan['unresolved']),
        'message_ar' => 'تم تسجيل التسوية اليدوية بالدليل القاطع.',
    ];
}
