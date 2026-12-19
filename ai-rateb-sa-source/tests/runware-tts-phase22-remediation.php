<?php
declare(strict_types=1);

/**
 * Phase 2.2 remediation tests.
 * Injected mocks only. No live HTTP, no generation, no spend, no MySQL.
 */

$root = dirname(__DIR__);
$tmpMedia = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb_p22_remediation_' . getmypid();
if (!is_dir($tmpMedia)) {
    mkdir($tmpMedia, 0755, true);
}
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $tmpMedia);
}

putenv('RATEB_RUNWARE_CUSTOMER_CUTOVER=1');
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_TEXT_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RATEB_RUNWARE_TTS_VOICE');
putenv('RUNWARE_API_KEY');

require_once $root . '/app/ai/runware/customer.php';
require_once $root . '/app/ai/runware/tts.php';
require_once $root . '/app/ai/runware/transport.php';
require_once $root . '/app/video/engine.php';
require_once $root . '/app/video/direct-campaign.php';
require_once $root . '/app/campaign/approval-billing.php';

$failed = 0;
$passed = 0;

function assert_true(bool $cond, string $msg): void
{
    global $failed, $passed;
    if ($cond) {
        $passed++;
        echo "PASS  {$msg}\n";
        return;
    }
    $failed++;
    echo "FAIL  {$msg}\n";
}

function assert_eq($got, $expect, string $msg): void
{
    assert_true($got === $expect, $msg . ' (got=' . var_export($got, true) . ' expect=' . var_export($expect, true) . ')');
}

final class Phase22MemoryPdo extends PDO
{
    /** @var list<array<string,mixed>> */
    public array $outputs = [];
    public int $nextId = 1;

    public function __construct()
    {
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $norm = preg_replace('/\s+/', ' ', trim($query)) ?? '';
        return new Phase22MemoryStmt($this, $norm);
    }
}

final class Phase22MemoryStmt extends PDOStatement
{
    /** @var list<array<string,mixed>> */
    private array $rows = [];
    private int $cursor = 0;

    public function __construct(private Phase22MemoryPdo $db, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $p = array_values($params ?? []);
        $this->rows = [];
        $this->cursor = 0;
        if (str_starts_with($this->sql, 'SELECT id, output_type, content, approval_status FROM campaign_outputs WHERE campaign_id = ?')) {
            $cid = (int) ($p[0] ?? 0);
            $matched = [];
            foreach ($this->db->outputs as $row) {
                if ((int) ($row['campaign_id'] ?? 0) === $cid) {
                    $matched[] = $row;
                }
            }
            usort($matched, static fn (array $a, array $b): int => ((int) $b['id']) <=> ((int) $a['id']));
            $this->rows = $matched;
            return true;
        }
        if (str_starts_with($this->sql, "INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'strategy', ?, 'draft')")) {
            $this->db->outputs[] = [
                'id' => $this->db->nextId++,
                'campaign_id' => (int) ($p[0] ?? 0),
                'output_type' => 'strategy',
                'content' => (string) ($p[1] ?? ''),
                'approval_status' => 'draft',
            ];
            return true;
        }
        if (str_starts_with($this->sql, "INSERT INTO campaign_outputs (campaign_id, output_type, content, approval_status) VALUES (?, 'short_ad', ?, 'draft')")) {
            $this->db->outputs[] = [
                'id' => $this->db->nextId++,
                'campaign_id' => (int) ($p[0] ?? 0),
                'output_type' => 'short_ad',
                'content' => (string) ($p[1] ?? ''),
                'approval_status' => 'draft',
            ];
            return true;
        }
        if (str_contains($this->sql, "approval_status = 'approved'")) {
            throw new RuntimeException('generated_copy_must_not_auto_approve');
        }
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        unset($mode, $args);
        return $this->rows;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        unset($mode, $cursorOrientation, $cursorOffset);
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }
}

$campaign = [
    'id' => 55022,
    'user_id' => 95022,
    'product_name' => 'عطر فاخر',
    'title' => 'عطر',
    'description' => 'إعلان سينمائي سعودي',
];
$arabic = 'اكتشف العطر الفاخر واطلبه اليوم.';
$mp3 = 'ID3' . str_repeat("\x00", 48);
$mp3b64 = base64_encode($mp3);
$billingPath = $root . '/app/campaign/approval-billing.php';
$billingBefore = hash_file('sha256', $billingPath);

$mediaRows = [];
$nextMediaId = 8101;
$storeCalls = 0;
$ttsCalls = [];
$recoverCalls = [];
$expenseCalls = [];
$savedCopy = [];
$probeMode = 'ok';

$GLOBALS['RATEB_CAMPAIGN_TTS_STORE'] = static function (array $campaign, string $originalName, string $mime, string $bytes) use (&$mediaRows, &$nextMediaId, &$storeCalls): array {
    $storeCalls++;
    $id = $nextMediaId++;
    $stored = bin2hex(random_bytes(8)) . '.mp3';
    $dir = MEDIA_ROOT . '/' . (int) $campaign['id'];
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    file_put_contents($dir . '/' . $stored, $bytes);
    $row = [
        'id' => $id,
        'campaign_id' => (int) $campaign['id'],
        'user_id' => (int) $campaign['user_id'],
        'kind' => 'audio',
        'source' => 'ai',
        'original_name' => $originalName,
        'stored_name' => $stored,
        'mime' => $mime,
        'bytes' => strlen($bytes),
    ];
    $mediaRows[$id] = $row;
    return ['ok' => true, 'code' => '', 'media_id' => $id, 'row' => $row];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_LOAD_MEDIA'] = static function (array $campaign, int $mediaId) use (&$mediaRows): ?array {
    $row = $mediaRows[$mediaId] ?? null;
    if (!is_array($row)) {
        return null;
    }
    if ((int) $row['campaign_id'] !== (int) $campaign['id'] || (int) $row['user_id'] !== (int) $campaign['user_id']) {
        return null;
    }
    return $row;
};
$GLOBALS['RATEB_CAMPAIGN_TTS_MEDIA_PATH'] = static function (array $row): string {
    return MEDIA_ROOT . '/' . (int) $row['campaign_id'] . '/' . (string) $row['stored_name'];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_PROBE'] = static function (string $path) use (&$probeMode): ?float {
    if ($probeMode === 'fail') {
        return null;
    }
    if ($probeMode === 'long') {
        return is_file($path) ? 12.4 : null;
    }
    return is_file($path) ? 4.27 : null;
};
$GLOBALS['RATEB_CAMPAIGN_TTS_RECORD_EXPENSE'] = static function (array $campaign, array $entry) use (&$expenseCalls): void {
    $expenseCalls[] = $entry + ['campaign_id' => (int) $campaign['id']];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_APPROVED_SCRIPT'] = static function () {
    return '';
};
$GLOBALS['RATEB_CAMPAIGN_TTS_TEXT'] = static function () use ($arabic): array {
    return ['ok' => true, 'code' => '', 'script' => $arabic, 'result' => ['json' => ['short_ad' => $arabic]]];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_CALL'] = static function (array $params) use (&$ttsCalls, $mp3): array {
    $ttsCalls[] = $params;
    return [
        'ok' => true,
        'code' => '',
        'provider' => 'runware',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.00042,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
            'audio_kind' => 'tts',
        ],
    ];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_SAVE_COPY'] = static function (array $campaign, string $script, string $status = 'draft') use (&$savedCopy): void {
    $savedCopy[] = [
        'campaign_id' => (int) $campaign['id'],
        'script' => $script,
        'approval_status' => $status,
    ];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_LOAD_LATEST'] = static function (array $campaign): array {
    return [
        'id' => 9999,
        'campaign_id' => (int) $campaign['id'],
        'user_id' => (int) $campaign['user_id'],
        'kind' => 'audio',
        'mime' => 'audio/mpeg',
        'stored_name' => 'unrelated-latest.mp3',
    ];
};

// ---------------------------------------------------------------------------
// 1. Eligibility vs customer approval
// ---------------------------------------------------------------------------
$pdo = new Phase22MemoryPdo();
$brief = rateb_direct_ensure_brief_outputs($pdo, $campaign);
assert_eq((string) ($brief['strategy']['approval_status'] ?? ''), 'draft', 'generated strategy stored as draft');
assert_eq(!empty($brief['strategy']['production_eligible']), true, 'strategy marked production eligible');
assert_eq(count($pdo->outputs), 1, 'one strategy row inserted');
assert_eq((string) ($pdo->outputs[0]['approval_status'] ?? ''), 'draft', 'strategy DB row remains draft');

$scriptPack = rateb_campaign_tts_ensure_script($pdo, $campaign);
assert_eq($scriptPack['ok'], true, 'generated script succeeds');
assert_eq((string) ($scriptPack['copy'][0]['approval_status'] ?? ''), 'draft', 'generated copy returned as draft');
assert_eq(!empty($scriptPack['copy'][0]['production_eligible']), true, 'generated copy marked production eligible');
assert_eq((string) ($savedCopy[0]['approval_status'] ?? ''), 'draft', 'generated copy save is draft');
unset($GLOBALS['RATEB_CAMPAIGN_TTS_SAVE_COPY']);
rateb_campaign_tts_store_generated_copy($pdo, $campaign, $arabic);
$copyInserts = array_values(array_filter($pdo->outputs, static fn (array $row): bool => ($row['output_type'] ?? '') === 'short_ad'));
assert_eq((string) ($copyInserts[0]['approval_status'] ?? ''), 'draft', 'generated copy DB row remains draft');
$GLOBALS['RATEB_CAMPAIGN_TTS_SAVE_COPY'] = static function (array $campaign, string $script, string $status = 'draft') use (&$savedCopy): void {
    $savedCopy[] = [
        'campaign_id' => (int) $campaign['id'],
        'script' => $script,
        'approval_status' => $status,
    ];
};

assert_eq(rateb_video_row_allows_production(['approval_status' => 'draft']), false, 'draft without eligibility cannot start production');
assert_eq(rateb_video_row_allows_production(['approval_status' => 'draft', 'production_eligible' => true]), true, 'internal production eligibility allows start');
assert_eq(rateb_video_row_allows_production(['approval_status' => 'approved']), true, 'customer-approved rows still allowed');
$eligibleParts = rateb_video_copy_parts([[
    'output_type' => 'short_ad',
    'content' => $arabic,
    'approval_status' => 'draft',
    'production_eligible' => true,
]], 'ar');
assert_eq($eligibleParts !== [], true, 'eligible draft copy can feed storyboard');
$draftParts = rateb_video_copy_parts([[
    'output_type' => 'short_ad',
    'content' => $arabic,
    'approval_status' => 'draft',
]], 'ar');
assert_eq($draftParts, [], 'unapproved copy without eligibility is ignored');

$directSrc = (string) file_get_contents($root . '/app/video/direct-campaign.php');
$ttsSrc = (string) file_get_contents($root . '/app/video/campaign-tts.php');
$engineSrc = (string) file_get_contents($root . '/app/video/engine.php');
$approveSrc = (string) file_get_contents($root . '/app/content/approve.php');
$campaignApproveSrc = (string) file_get_contents($root . '/app/campaign/approve.php');
$billingSrc = (string) file_get_contents($billingPath);
assert_true(!str_contains($directSrc, "approval_status = 'approved'"), 'direct path never writes customer approval');
assert_true(!str_contains($ttsSrc, "VALUES (?, 'short_ad', ?, 'approved')"), 'generated copy is not inserted as approved');
assert_true(str_contains($engineSrc, 'rateb_video_row_allows_production'), 'video_start uses production eligibility helper');
assert_true(str_contains($approveSrc, "UPDATE campaign_outputs SET approval_status = 'approved'"), 'customer copy approval endpoint remains');
assert_true(str_contains($campaignApproveSrc, 'rateb_campaign_approve_settle'), 'campaign settlement remains an explicit action');
assert_true(str_contains($billingSrc, "(string) (\$outRow['approval_status'] ?? '') === 'approved'"), 'settlement hasCopy still requires customer-approved copy');
assert_true(!str_contains($directSrc, 'rateb_campaign_approve_settle'), 'preview production does not settle campaign');
assert_true(!str_contains($ttsSrc, 'rateb_campaign_approve_settle'), 'TTS preview does not settle campaign');

// ---------------------------------------------------------------------------
// 2. TTS duplicate-task protection
// ---------------------------------------------------------------------------
putenv('RATEB_RUNWARE_GATEWAY_ENABLED=1');
putenv('RATEB_RUNWARE_TTS_ENABLED=1');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED=1');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH=1');
putenv('RUNWARE_API_KEY=test-key-not-for-production-use');

$httpCalls = [];
$GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'] = static function (string $url, array $body, int $timeout) use (&$httpCalls, $mp3b64): array {
    unset($url, $timeout);
    $task = is_array($body[0] ?? null) ? $body[0] : [];
    $httpCalls[] = $task;
    $type = (string) ($task['taskType'] ?? '');
    if ($type === 'getResponse') {
        return [
            'ok' => true,
            'code' => '',
            'http' => 200,
            'json' => ['data' => [[
                'taskType' => 'audioInference',
                'taskUUID' => (string) ($task['taskUUID'] ?? ''),
                'status' => 'processing',
            ]]],
        ];
    }
    return [
        'ok' => true,
        'code' => '',
        'http' => 200,
        'json' => ['data' => [[
            'taskType' => 'audioInference',
            'taskUUID' => (string) ($task['taskUUID'] ?? ''),
            'audioUUID' => '0a3b0434-192e-4745-8ec9-4de77b731c6c',
            'audioBase64Data' => $mp3b64,
            'cost' => 0.00042,
            'outputFormat' => 'MP3',
        ]]],
    ];
};

$userLedger = 95022;
$first = rateb_runware_customer_transport_dispatch('tts', [
    'user_id' => $userLedger,
    'text' => $arabic,
    'voice' => 'orion',
    'language' => 'ar-SA',
    'request_id' => 'p22_ledger_1',
    'task_uuid' => '11111111-2222-4333-8444-555555555555',
], ['user_id' => $userLedger, 'air_id' => 'xai:tts@0', 'ceiling_usd' => 0.10, 'estimate_usd' => 0.001]);
assert_eq($first['ok'], true, 'first TTS dispatch succeeds with mock HTTP');
assert_eq(count($httpCalls), 1, 'first dispatch sends one HTTP request');

$second = rateb_runware_customer_transport_dispatch('tts', [
    'user_id' => $userLedger,
    'text' => $arabic,
    'voice' => 'orion',
    'language' => 'ar-SA',
    'request_id' => 'p22_ledger_1',
    'task_uuid' => '11111111-2222-4333-8444-555555555555',
], ['user_id' => $userLedger, 'air_id' => 'xai:tts@0', 'ceiling_usd' => 0.10, 'estimate_usd' => 0.001]);
assert_eq($second['ok'], false, 'ledger rejection fails closed');
assert_true(in_array((string) ($second['code'] ?? ''), ['already_dispatched', 'duplicate_attempt', 'retry_blocked', 'already_settled'], true), 'ledger rejection code');
assert_eq(!empty($second['detail']['http_skipped']), true, 'ledger rejection skips HTTP');
assert_eq(count($httpCalls), 1, 'ledger rejection prevents a second HTTP dispatch');

$httpCalls = [];
$GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP'] = static function (string $url, array $body, int $timeout) use (&$httpCalls): array {
    unset($url, $body, $timeout);
    $httpCalls[] = 1;
    return ['ok' => false, 'code' => 'timeout', 'http' => 0];
};
$timed = rateb_runware_customer_transport_dispatch('tts', [
    'user_id' => $userLedger,
    'text' => $arabic,
    'voice' => 'orion',
    'language' => 'ar-SA',
    'request_id' => 'p22_timeout_1',
    'task_uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
], ['user_id' => $userLedger, 'air_id' => 'xai:tts@0', 'ceiling_usd' => 0.10, 'estimate_usd' => 0.001]);
assert_eq($timed['code'], 'provider_uncertain', 'TTS timeout maps to provider_uncertain');
assert_eq(count($httpCalls), 1, 'timeout dispatch sent one HTTP request');
$timedAgain = rateb_runware_customer_transport_dispatch('tts', [
    'user_id' => $userLedger,
    'text' => $arabic,
    'voice' => 'orion',
    'language' => 'ar-SA',
    'request_id' => 'p22_timeout_1',
    'task_uuid' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
], ['user_id' => $userLedger, 'air_id' => 'xai:tts@0', 'ceiling_usd' => 0.10, 'estimate_usd' => 0.001]);
assert_eq($timedAgain['ok'], false, 'uncertain retry is rejected');
assert_eq(count($httpCalls), 1, 'uncertain timeout cannot cause a second HTTP dispatch');

$poll = rateb_runware_transport_parse_tts_poll([
    'data' => [[
        'taskUUID' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
        'status' => 'processing',
    ]],
], 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
assert_eq($poll['status'], 'processing', 'documented TTS getResponse processing stays in flight');

unset($GLOBALS['RATEB_RUNWARE_TRANSPORT_HTTP']);
putenv('RATEB_RUNWARE_GATEWAY_ENABLED');
putenv('RATEB_RUNWARE_TTS_ENABLED');
putenv('RATEB_RUNWARE_CUSTOMER_PAID_APPROVED');
putenv('RATEB_RUNWARE_CUSTOMER_LIVE_DISPATCH');
putenv('RUNWARE_API_KEY');

$timeoutCampaign = $campaign;
$timeoutCampaign['id'] = 55023;
$ttsCalls = [];
$recoverCalls = [];
$GLOBALS['RATEB_CAMPAIGN_TTS_CALL'] = static function (array $params) use (&$ttsCalls): array {
    $ttsCalls[] = $params;
    return ['ok' => false, 'code' => 'provider_uncertain', 'provider' => 'runware'];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_RECOVER'] = static function (array $params) use (&$recoverCalls): array {
    $recoverCalls[] = $params;
    return ['ok' => false, 'code' => 'provider_uncertain', 'status' => 'processing', 'provider' => 'runware'];
};
$uncertain = rateb_campaign_tts_ensure_audio(null, $timeoutCampaign, $arabic, 'orion');
assert_eq($uncertain['ok'], false, 'uncertain TTS fails closed');
assert_eq($uncertain['code'], 'provider_uncertain', 'uncertain code preserved');
assert_eq(count($ttsCalls), 1, 'uncertain first attempt dispatched once');
$uncertainSidecar = rateb_campaign_tts_load_sidecar(55023);
assert_eq((string) ($uncertainSidecar['status'] ?? ''), 'uncertain', 'sidecar retains uncertain state');
$uncertainRetry = rateb_campaign_tts_ensure_audio(null, $timeoutCampaign, $arabic, 'orion');
assert_eq($uncertainRetry['code'], 'provider_uncertain', 'uncertain retry stays fail-closed');
assert_eq(count($ttsCalls), 1, 'uncertain timeout retry does not redispatch TTS');
assert_eq(count($recoverCalls), 1, 'uncertain retry uses getResponse recovery');

$probeMode = 'fail';
$durationCampaign = $campaign;
$durationCampaign['id'] = 55024;
$ttsCalls = [];
$storeCalls = 0;
$GLOBALS['RATEB_CAMPAIGN_TTS_CALL'] = static function (array $params) use (&$ttsCalls, $mp3): array {
    $ttsCalls[] = $params;
    return [
        'ok' => true,
        'code' => '',
        'provider' => 'runware',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.00042,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
            'audio_kind' => 'tts',
        ],
    ];
};
$unverified = rateb_campaign_tts_ensure_audio(null, $durationCampaign, $arabic, 'luna');
assert_eq($unverified['code'], 'duration_unverified', 'unverified duration fails closed');
assert_eq($storeCalls, 1, 'duration_unverified stored audio once');
$unverifiedMedia = (int) $unverified['media_id'];
$probeMode = 'ok';
$durationRetry = rateb_campaign_tts_ensure_audio(null, $durationCampaign, $arabic, 'luna');
assert_eq($durationRetry['ok'], true, 'duration_unverified retry can finish after probe recovers');
assert_eq($storeCalls, 1, 'duration_unverified retry does not duplicate stored audio');
assert_eq((int) $durationRetry['media_id'], $unverifiedMedia, 'duration_unverified retry reuses media id');
assert_eq(count($ttsCalls), 1, 'duration_unverified retry does not create another TTS task');

$worker = $tmpMedia . DIRECTORY_SEPARATOR . 'tts-worker.php';
$counter = $tmpMedia . DIRECTORY_SEPARATOR . 'tts-calls.txt';
file_put_contents($counter, '0');
file_put_contents($worker, <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
$media = $argv[2];
$counter = $argv[3];
$campaignId = (int) $argv[4];
if (!defined('MEDIA_ROOT')) {
    define('MEDIA_ROOT', $media);
}
require_once $root . '/app/video/campaign-tts.php';
$arabic = 'اكتشف العطر الفاخر واطلبه اليوم.';
$mp3 = 'ID3' . str_repeat("\x00", 48);
$GLOBALS['RATEB_CAMPAIGN_TTS_CALL'] = static function (array $params) use ($counter, $mp3): array {
    $fh = fopen($counter, 'c+');
    flock($fh, LOCK_EX);
    $n = (int) stream_get_contents($fh);
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, (string) ($n + 1));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    usleep(250000);
    return [
        'ok' => true,
        'code' => '',
        'provider' => 'runware',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.00042,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
            'audio_kind' => 'tts',
        ],
    ];
};
$storeFile = $media . DIRECTORY_SEPARATOR . 'store-count.txt';
$GLOBALS['RATEB_CAMPAIGN_TTS_STORE'] = static function (array $campaign, string $originalName, string $mime, string $bytes) use ($storeFile): array {
    unset($originalName);
    $fh = fopen($storeFile, 'c+');
    flock($fh, LOCK_EX);
    $n = (int) stream_get_contents($fh);
    $id = 9000 + $n + 1;
    rewind($fh);
    ftruncate($fh, 0);
    fwrite($fh, (string) ($n + 1));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    $stored = 'concurrent-' . $id . '.mp3';
    $dir = MEDIA_ROOT . '/' . (int) $campaign['id'];
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    file_put_contents($dir . '/' . $stored, $bytes);
    return [
        'ok' => true,
        'code' => '',
        'media_id' => $id,
        'row' => [
            'id' => $id,
            'campaign_id' => (int) $campaign['id'],
            'user_id' => (int) $campaign['user_id'],
            'kind' => 'audio',
            'stored_name' => $stored,
            'mime' => $mime,
        ],
    ];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_LOAD_MEDIA'] = static function (array $campaign, int $mediaId) use ($storeFile): ?array {
    $n = is_file($storeFile) ? (int) file_get_contents($storeFile) : 0;
    if ($n < 1) {
        return null;
    }
    $dir = MEDIA_ROOT . '/' . (int) $campaign['id'];
    $files = glob($dir . '/concurrent-*.mp3') ?: [];
    if ($files === []) {
        return null;
    }
    return [
        'id' => $mediaId,
        'campaign_id' => (int) $campaign['id'],
        'user_id' => (int) $campaign['user_id'],
        'kind' => 'audio',
        'stored_name' => basename($files[0]),
        'mime' => 'audio/mpeg',
    ];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_MEDIA_PATH'] = static function (array $row): string {
    return MEDIA_ROOT . '/' . (int) $row['campaign_id'] . '/' . (string) $row['stored_name'];
};
$GLOBALS['RATEB_CAMPAIGN_TTS_PROBE'] = static function (string $path): ?float {
    return is_file($path) ? 4.27 : null;
};
$campaign = ['id' => $campaignId, 'user_id' => 95022];
$out = rateb_campaign_tts_ensure_audio(null, $campaign, $arabic, 'orion');
echo json_encode($out);
PHP);
file_put_contents($tmpMedia . DIRECTORY_SEPARATOR . 'store-count.txt', '0');
$php = PHP_BINARY;
$descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$cmd = escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . escapeshellarg($root) . ' ' . escapeshellarg($tmpMedia) . ' ' . escapeshellarg($counter) . ' 55025';
$p1 = proc_open($cmd, $descriptors, $pipes1);
$p2 = proc_open($cmd, $descriptors, $pipes2);
$out1 = is_resource($p1) ? stream_get_contents($pipes1[1]) . stream_get_contents($pipes1[2]) : '';
$out2 = is_resource($p2) ? stream_get_contents($pipes2[1]) . stream_get_contents($pipes2[2]) : '';
if (is_resource($p1)) {
    fclose($pipes1[1]);
    fclose($pipes1[2]);
    proc_close($p1);
}
if (is_resource($p2)) {
    fclose($pipes2[1]);
    fclose($pipes2[2]);
    proc_close($p2);
}
$concurrentCalls = (int) file_get_contents($counter);
$concurrentStores = (int) file_get_contents($tmpMedia . DIRECTORY_SEPARATOR . 'store-count.txt');
assert_eq($concurrentCalls, 1, 'concurrent requests cannot create duplicate TTS tasks');
assert_eq($concurrentStores, 1, 'concurrent requests store one audio row');
assert_true(str_contains($out1 . $out2, '"ok":true') || str_contains($out1 . $out2, '"ok": true'), 'at least one concurrent request completed');

// ---------------------------------------------------------------------------
// 3. Measured duration, missing TTS, no latest-audio fallback
// ---------------------------------------------------------------------------
$readyCampaign = $campaign;
$readyCampaign['id'] = 55022;
$GLOBALS['RATEB_CAMPAIGN_TTS_CALL'] = static function (array $params) use ($mp3): array {
    return [
        'ok' => true,
        'code' => '',
        'provider' => 'runware',
        'result' => [
            'bytes' => $mp3,
            'mime' => 'audio/mpeg',
            'format' => 'MP3',
            'cost_usd' => 0.00042,
            'task_uuid' => (string) ($params['task_uuid'] ?? ''),
            'audio_kind' => 'tts',
        ],
    ];
};
$probeMode = 'ok';
$ready = rateb_campaign_tts_ensure_audio(null, $readyCampaign, $arabic, 'orion');
assert_eq($ready['ok'], true, 'ready TTS audio available for compose tests');
$composeAudio = rateb_campaign_tts_audio_for_compose(null, $readyCampaign);
assert_true(is_array($composeAudio), 'compose receives verified TTS audio');
assert_eq((float) ($composeAudio['duration_seconds'] ?? 0), 4.27, 'measured audio duration reaches composition input');
assert_eq((string) ($composeAudio['audio_kind'] ?? ''), 'tts', 'compose audio is campaign TTS');
$GLOBALS['RATEB_VIDEO_COMPOSE_VO_SECONDS'] = null;
assert_eq((float) ($composeAudio['duration_seconds'] ?? 0), (float) ($ready['duration_seconds'] ?? 0), 'compose duration matches probed TTS duration');

$shorter = rateb_video_vo_duration_policy(4.27, 10.0);
assert_eq($shorter['ok'], true, 'VO shorter than video is allowed');
assert_eq($shorter['relation'], 'shorter', 'shorter relation');
assert_eq($shorter['pad'], true, 'shorter VO pads silence to video timeline');
$equal = rateb_video_vo_duration_policy(10.0, 10.0);
assert_eq($equal['ok'], true, 'VO equal to video is allowed');
assert_eq($equal['relation'], 'equal', 'equal relation');
assert_eq($equal['pad'], false, 'equal VO is muxed without padding');
$longer = rateb_video_vo_duration_policy(12.4, 10.0);
assert_eq($longer['ok'], false, 'VO longer than video fails closed');
assert_eq($longer['code'], 'vo_longer_than_video', 'longer VO is not truncated');
$invalid = rateb_video_vo_duration_policy(0.0, 10.0);
assert_eq($invalid['ok'], false, 'invalid duration fails closed');

$missingCampaign = $campaign;
$missingCampaign['id'] = 55026;
rateb_campaign_tts_save_sidecar(55026, [
    'status' => 'validated',
    'media_id' => 0,
    'provider' => 'runware',
    'audio_kind' => 'tts',
    'duration_seconds' => 0,
]);
$missingCompose = rateb_campaign_tts_audio_for_compose(null, $missingCampaign);
assert_eq($missingCompose, null, 'unverified sidecar cannot produce compose audio');
assert_true(str_contains($engineSrc, "throw new RuntimeException('missing_tts')"), 'compose fails closed without verified TTS');
assert_true(!str_contains($engineSrc, "kind = 'audio' ORDER BY id DESC LIMIT 1"), 'compose no longer falls back to latest campaign audio');
assert_true(!str_contains($ttsSrc, 'RATEB_CAMPAIGN_TTS_LOAD_LATEST'), 'TTS compose helper no longer loads latest audio');
assert_true(!preg_match("/rateb_video_compose[\\s\\S]*'-an'/", $engineSrc), 'final compose does not emit a silent deliverable');

$GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE'] = static function (string $path, float $vo, float $video): array {
    unset($path, $vo, $video);
    return ['has_audio' => false, 'duration_seconds' => 10.0];
};
$noAudio = rateb_video_verify_composed_tts_audio('missing.mp4', 4.27, 10.0);
assert_eq($noAudio['ok'], false, 'composed file without TTS audio is rejected');
$GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE'] = static function (string $path, float $vo, float $video): array {
    unset($path, $vo);
    return ['has_audio' => true, 'duration_seconds' => $video];
};
$withAudio = rateb_video_verify_composed_tts_audio('final.mp4', 4.27, 10.0);
assert_eq($withAudio['ok'], true, 'composed file with expected TTS audio is accepted');
unset($GLOBALS['RATEB_VIDEO_COMPOSED_AUDIO_PROBE']);
$probeFail = rateb_video_verify_composed_tts_audio($tmpMedia . '/no-such.mp4', 4.27, 10.0);
assert_eq($probeFail['ok'], false, 'missing composed file / ffprobe failure stays fail-closed');

assert_true(str_contains($engineSrc, 'rateb_video_vo_duration_policy($voSeconds'), 'compose applies measured VO duration policy');
assert_true(str_contains($engineSrc, "RATEB_VIDEO_COMPOSE_VO_SECONDS"), 'compose records measured VO duration');

// ---------------------------------------------------------------------------
// Billing / points unchanged during preview
// ---------------------------------------------------------------------------
assert_eq(hash_file('sha256', $billingPath), $billingBefore, 'approval-billing.php unchanged');
assert_true(!str_contains($ttsSrc, 'credits_balance'), 'preview TTS does not debit points');
assert_true(!str_contains($directSrc, 'credits_balance'), 'direct preview does not debit points');
assert_true($expenseCalls !== [], 'preview expense recorded without settlement');
assert_true(!rateb_runware_gateway_enabled(), 'gateway remains disabled');
assert_true(!rateb_runware_gateway_modality_enabled('tts'), 'TTS remains disabled');
assert_true(!rateb_runware_gateway_customer_paid_approved(), 'paid approval remains disarmed');
assert_true(!rateb_runware_gateway_customer_live_dispatch_armed(), 'live dispatch remains disarmed');

echo "\n{$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo "ALL_FAIL\n";
    exit(1);
}
echo "ALL_PASS\n";
exit(0);
