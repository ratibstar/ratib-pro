<?php
declare(strict_types=1);

/**
 * Phase 4 — Account usage reconciliation (aggregate-aware, never false per-task attribution).
 *
 * Documented accountManagement operations used in project style:
 * - getDetails (balance) — already used by RunwareVideoProvider::probeAccount / image balance
 * - getUsageActivity (usage window) — same accountManagement envelope
 *
 * Aggregate usage is NEVER treated as proof for a specific task UUID.
 */

require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/recovery.php';

/** Conservative max query window (days). Uncertain provider docs → stay narrow. */
const RATEB_RUNWARE_RECONCILE_MAX_WINDOW_DAYS = 7;

function rateb_runware_reconcile_transport_armed(): bool
{
    return false;
}

/**
 * @return array{ok:bool,code:string,start:string,end:string}
 */
function rateb_runware_reconcile_normalize_window(?string $start, ?string $end): array
{
    $endTs = $end !== null && $end !== '' ? strtotime($end) : time();
    $startTs = $start !== null && $start !== '' ? strtotime($start) : ($endTs - 86400);
    if ($endTs === false || $startTs === false) {
        return ['ok' => false, 'code' => 'invalid_window', 'start' => '', 'end' => ''];
    }
    if ($startTs > $endTs) {
        return ['ok' => false, 'code' => 'invalid_window', 'start' => '', 'end' => ''];
    }
    $days = (int) ceil(($endTs - $startTs) / 86400);
    if ($days > RATEB_RUNWARE_RECONCILE_MAX_WINDOW_DAYS) {
        return ['ok' => false, 'code' => 'window_too_large', 'start' => '', 'end' => ''];
    }
    return [
        'ok' => true,
        'code' => '',
        'start' => gmdate('Y-m-d', $startTs),
        'end' => gmdate('Y-m-d', $endTs),
    ];
}

/**
 * Build accountManagement payloads. Never includes videoInference.
 *
 * @return list<array<string,mixed>>
 */
function rateb_runware_reconcile_build_payloads(string $start, string $end, string $model = ''): array
{
    $probeUuid = rateb_runware_ledger_new_task_uuid();
    $usageUuid = rateb_runware_ledger_new_task_uuid();
    $payloads = [
        [
            'taskType' => 'accountManagement',
            'taskUUID' => $probeUuid,
            'operation' => 'getDetails',
        ],
        [
            'taskType' => 'accountManagement',
            'taskUUID' => $usageUuid,
            'operation' => 'getUsageActivity',
            'startDate' => $start,
            'endDate' => $end,
        ],
    ];
    if ($model !== '') {
        $payloads[1]['model'] = $model;
    }
    return $payloads;
}

/**
 * Classify provider usage rows against RATEB ledger attempts.
 *
 * @param list<array<string,mixed>> $usageRows Provider usage activity rows (fixtures)
 * @param list<array<string,mixed>> $ledgerAttempts Open/settled attempts with task_uuid
 * @return array{
 *   confirmed_matches:list<array<string,mixed>>,
 *   possible_matches:list<array<string,mixed>>,
 *   unmatched_usage:list<array<string,mixed>>,
 *   aggregate_total_usd:float|null,
 *   aggregate_only:bool
 * }
 */
function rateb_runware_reconcile_classify_usage(array $usageRows, array $ledgerAttempts): array
{
    $byUuid = [];
    foreach ($ledgerAttempts as $att) {
        $u = trim((string) ($att['task_uuid'] ?? ''));
        if ($u !== '') {
            $byUuid[$u] = $att;
        }
    }

    $confirmed = [];
    $possible = [];
    $unmatched = [];
    $aggregateTotal = null;
    $hasPerTaskUuid = false;

    foreach ($usageRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        // Explicit aggregate rollup row — never per-task proof.
        if (!empty($row['aggregate']) || !empty($row['aggregate_only']) || (($row['type'] ?? '') === 'aggregate')) {
            if (isset($row['total_usd']) && is_numeric($row['total_usd'])) {
                $aggregateTotal = (float) $row['total_usd'];
            } elseif (isset($row['cost']) && is_numeric($row['cost'])) {
                $aggregateTotal = (float) $row['cost'];
            }
            continue;
        }

        $uuid = trim((string) ($row['taskUUID'] ?? $row['task_uuid'] ?? ''));
        $model = (string) ($row['model'] ?? $row['air_id'] ?? '');
        $cost = isset($row['cost']) && is_numeric($row['cost']) ? (float) $row['cost'] : null;
        $ts = (string) ($row['createdAt'] ?? $row['ts'] ?? '');

        if ($uuid !== '') {
            $hasPerTaskUuid = true;
            if (isset($byUuid[$uuid])) {
                $confirmed[] = [
                    'match_class' => 'confirmed_match',
                    'task_uuid' => $uuid,
                    'request_id' => (string) ($byUuid[$uuid]['request_id'] ?? ''),
                    'cost' => $cost,
                    'model' => $model,
                    'note' => 'provider usage row shares taskUUID with RATEB ledger',
                ];
            } else {
                $unmatched[] = [
                    'match_class' => 'unmatched',
                    'task_uuid' => $uuid,
                    'cost' => $cost,
                    'model' => $model,
                    'note' => 'provider taskUUID not present in RATEB ledger',
                ];
            }
            continue;
        }

        // No UUID: at most a possible match — never confirmed per-task attribution.
        $candidate = null;
        foreach ($ledgerAttempts as $att) {
            $attModel = (string) ($att['air_id'] ?? $att['model'] ?? '');
            if ($model !== '' && $attModel !== '' && $model === $attModel) {
                $candidate = $att;
                break;
            }
        }
        if ($candidate !== null) {
            $possible[] = [
                'match_class' => 'possible_match',
                'task_uuid' => (string) ($candidate['task_uuid'] ?? ''),
                'request_id' => (string) ($candidate['request_id'] ?? ''),
                'cost' => $cost,
                'model' => $model,
                'provider_ts' => $ts,
                'note' => 'model/time overlap only — NOT proof of this task UUID',
                'aggregate_only' => false,
                'per_task_proof' => false,
            ];
        } else {
            $unmatched[] = [
                'match_class' => 'unmatched',
                'task_uuid' => '',
                'cost' => $cost,
                'model' => $model,
                'note' => 'no ledger counterpart',
            ];
        }
    }

    return [
        'confirmed_matches' => $confirmed,
        'possible_matches' => $possible,
        'unmatched_usage' => $unmatched,
        'aggregate_total_usd' => $aggregateTotal,
        'aggregate_only' => !$hasPerTaskUuid && $aggregateTotal !== null,
    ];
}

/**
 * Collect ledger attempts (with UUID) across users for matching.
 *
 * @return list<array<string,mixed>>
 */
function rateb_runware_reconcile_ledger_attempts_for_window(string $start, string $end): array
{
    $startTs = strtotime($start . ' 00:00:00 UTC') ?: 0;
    $endTs = strtotime($end . ' 23:59:59 UTC') ?: time();
    $out = [];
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
            $uuid = '';
            $air = '';
            $ts = 0;
            foreach ($rows as $row) {
                $u = trim((string) ($row['task_uuid'] ?? ''));
                if ($u !== '') {
                    $uuid = $u;
                }
                if ((string) ($row['air_id'] ?? '') !== '') {
                    $air = (string) $row['air_id'];
                }
                $ts = max($ts, (int) ($row['ts'] ?? 0));
            }
            if ($uuid === '') {
                continue;
            }
            if ($ts > 0 && ($ts < $startTs || $ts > $endTs)) {
                continue;
            }
            $out[] = [
                'user_id' => $userId,
                'request_id' => $requestId,
                'task_uuid' => $uuid,
                'air_id' => $air,
                'model' => $air,
                'ts' => $ts,
            ];
        }
    }
    return $out;
}

/**
 * Persist a platform reconcile observation (append-only under a synthetic system request or user 0 skip).
 * Stored on the acting owner user ledger with request_id reconcile_<window>.
 *
 * @param array<string,mixed> $entry
 */
function rateb_runware_ledger_record_reconcile(int $userId, string $reconcileId, array $entry): array
{
    $reconcileId = trim($reconcileId);
    if ($reconcileId === '' || $userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required'];
    }
    // Ensure an attempt shell exists so append conventions stay consistent.
    if (!rateb_runware_ledger_has_event($userId, $reconcileId, 'attempt')) {
        rateb_runware_ledger_record_attempt($userId, $reconcileId, [
            'status' => 'reconcile_shell',
            'modality' => 'video',
            'estimated_usd' => 0,
            'provider_code' => 'reconcile',
        ]);
    }
    $entry['event'] = 'reconcile';
    $entry['request_id'] = $reconcileId;
    $entry['modality'] = (string) ($entry['modality'] ?? 'video');
    $entry['status'] = (string) ($entry['status'] ?? 'recorded');
    return rateb_runware_ledger_append($userId, $entry);
}

/**
 * @param array{type?:string,user_id?:int,email?:string} $actor
 * @param array<string,mixed> $params
 * @param null|callable(array<string,mixed>):array<string,mixed> $transport
 * @return array<string,mixed>
 */
function rateb_runware_reconcile_run(array $actor, array $params = [], ?callable $transport = null): array
{
    if (($actor['type'] ?? '') !== 'owner') {
        return ['ok' => false, 'code' => 'owner_only'];
    }
    $userId = (int) ($actor['user_id'] ?? 0);
    if ($userId < 1) {
        return ['ok' => false, 'code' => 'tenant_required'];
    }

    $window = rateb_runware_reconcile_normalize_window(
        isset($params['start']) ? (string) $params['start'] : null,
        isset($params['end']) ? (string) $params['end'] : null
    );
    if (!$window['ok']) {
        return ['ok' => false, 'code' => (string) $window['code']];
    }
    $model = trim((string) ($params['model'] ?? ''));
    $payloads = rateb_runware_reconcile_build_payloads($window['start'], $window['end'], $model);
    if (rateb_runware_recovery_payloads_contain_inference($payloads)) {
        return ['ok' => false, 'code' => 'inference_forbidden'];
    }

    $reconcileId = 'reconcile_' . $window['start'] . '_' . $window['end'] . '_' . substr(hash('sha256', $model . '|' . microtime(true)), 0, 8);
    $apiKeyId = rateb_runware_api_key_fingerprint();

    rateb_runware_ledger_record_reconcile($userId, $reconcileId, [
        'status' => 'attempted',
        'query_start' => $window['start'],
        'query_end' => $window['end'],
        'air_id' => $model,
        'api_key_id' => $apiKeyId,
        'provider_code' => 'reconcile_start',
        'aggregate_only' => true,
        'note' => 'getUsageActivity+getDetails — aggregate must not prove task UUID',
    ]);

    if ($transport === null && !rateb_runware_reconcile_transport_armed()) {
        rateb_runware_ledger_record_reconcile($userId, $reconcileId, [
            'status' => 'transport_disabled',
            'query_start' => $window['start'],
            'query_end' => $window['end'],
            'air_id' => $model,
            'api_key_id' => $apiKeyId,
            'provider_code' => 'reconcile_transport_disabled',
            'aggregate_only' => true,
        ]);
        return [
            'ok' => false,
            'code' => 'reconcile_transport_disabled',
            'reconcile_id' => $reconcileId,
            'query_start' => $window['start'],
            'query_end' => $window['end'],
            'api_key_id' => $apiKeyId,
            'payloads' => $payloads,
            'released' => false,
            'message_ar' => 'المصالحة جاهزة لكن النقل إلى Runware معطّل. لم يُطلب استخدام حقيقي.',
        ];
    }

    $spec = [
        'payloads' => $payloads,
        'query_start' => $window['start'],
        'query_end' => $window['end'],
        'model' => $model,
        'forbid_inference' => true,
    ];
    /** @var array<string,mixed> $provider */
    $provider = $transport !== null ? $transport($spec) : [];

    if (rateb_runware_recovery_payloads_contain_inference($provider['payloads'] ?? null)
        || !empty($provider['videoInference'])) {
        return ['ok' => false, 'code' => 'inference_forbidden', 'released' => false];
    }

    $usageRows = [];
    if (isset($provider['usage']) && is_array($provider['usage'])) {
        $usageRows = $provider['usage'];
    } elseif (isset($provider['data']) && is_array($provider['data'])) {
        $usageRows = $provider['data'];
    }
    $balance = isset($provider['balance']) && is_numeric($provider['balance'])
        ? (float) $provider['balance']
        : (isset($provider['balance_usd']) && is_numeric($provider['balance_usd']) ? (float) $provider['balance_usd'] : null);

    $ledgerAttempts = rateb_runware_reconcile_ledger_attempts_for_window($window['start'], $window['end']);
    $classified = rateb_runware_reconcile_classify_usage($usageRows, $ledgerAttempts);

    rateb_runware_ledger_record_reconcile($userId, $reconcileId, [
        'status' => 'observed',
        'query_start' => $window['start'],
        'query_end' => $window['end'],
        'air_id' => $model,
        'api_key_id' => $apiKeyId,
        'balance_usd' => $balance,
        'usage_total_usd' => $classified['aggregate_total_usd'],
        'aggregate_only' => !empty($classified['aggregate_only']),
        'match_class' => !empty($classified['unmatched_usage']) ? 'has_unmatched' : 'observed',
        'provider_code' => 'reconcile_observed',
        'note' => 'confirmed=' . count($classified['confirmed_matches'])
            . ';possible=' . count($classified['possible_matches'])
            . ';unmatched=' . count($classified['unmatched_usage'])
            . ';aggregate_only=' . (!empty($classified['aggregate_only']) ? '1' : '0'),
    ]);

    // Reconciliation NEVER releases unresolved attempts by itself.
    $scan = rateb_runware_owner_lab_unresolved_scan();

    return [
        'ok' => true,
        'code' => '',
        'reconcile_id' => $reconcileId,
        'query_start' => $window['start'],
        'query_end' => $window['end'],
        'model' => $model,
        'api_key_id' => $apiKeyId,
        'balance_usd' => $balance,
        'confirmed_matches' => $classified['confirmed_matches'],
        'possible_matches' => $classified['possible_matches'],
        'unmatched_usage' => $classified['unmatched_usage'],
        'aggregate_total_usd' => $classified['aggregate_total_usd'],
        'aggregate_only' => !empty($classified['aggregate_only']),
        'per_task_attribution_from_aggregate' => false,
        'released' => false,
        'still_frozen' => !empty($scan['unresolved']),
        'freeze_reason' => (string) ($scan['reason'] ?? ''),
        'message_ar' => !empty($classified['aggregate_only'])
            ? 'الاستخدام الإجمالي لا يُثبت تكلفة مهمة بعينها. تبقى المحاولات غير المحسومة مجمّدة.'
            : 'سُجّلت ملاحظات المصالحة. تحرير المحاولة يتطلب دليلاً قاطعاً يدوياً.',
    ];
}

/**
 * Admin dashboard bundle for recovery + reconcile (no secrets).
 *
 * @return array<string,mixed>
 */
function rateb_runware_owner_lab_recovery_dashboard(): array
{
    $open = rateb_runware_owner_lab_open_attempt_summary();
    $freeze = rateb_runware_owner_lab_permit_freeze_status();
    $recovery = [
        'has_recovery' => false,
        'recovery_class' => '',
        'recovery_method' => '',
        'attempts' => 0,
        'actual_usd' => null,
        'ts' => 0,
    ];
    if (!empty($open['open']) && (int) ($open['user_id'] ?? 0) > 0 && (string) ($open['request_id'] ?? '') !== '') {
        $recovery = rateb_runware_ledger_request_recovery_snapshot(
            (int) $open['user_id'],
            (string) $open['request_id']
        );
    }
    return [
        'open' => $open,
        'freeze' => $freeze,
        'recovery' => $recovery,
        'transport_armed' => rateb_runware_recovery_transport_armed() || rateb_runware_reconcile_transport_armed(),
        'max_window_days' => RATEB_RUNWARE_RECONCILE_MAX_WINDOW_DAYS,
        'message_ar_frozen' => (string) ($freeze['message_ar'] ?? $open['message_ar'] ?? ''),
    ];
}
