<?php
declare(strict_types=1);

/*
 * Campaign-creation capacity gate: every web path that inserts a campaign row must enforce
 * the server-side gate before any write. Static inspection plus offline endpoint runs
 * (tests/support/campaign-creation-runner.php). No DB, provider, or network access.
 */

$failures = 0;
$passes = 0;
function check(bool $ok, string $name): void
{
    global $failures, $passes;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    $ok ? $passes++ : $failures++;
}

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rateb-cgate-' . bin2hex(random_bytes(6));
mkdir($work . DIRECTORY_SEPARATOR . 'media', 0700, true);
register_shutdown_function(static function () use ($work): void {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($work);
});
define('MEDIA_ROOT', $work . DIRECTORY_SEPARATOR . 'media');
require_once $root . '/app/video/campaign-capacity-snapshot.php';

const SECRET = 'test-capacity-snapshot-secret-0123456789abcdef';
const NOW = 1796000000;

function iso(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
}

function proof(int $ageSeconds = 3600, string $kind = 'completed_video_job'): array
{
    return ['create_verified' => true, 'evidence' => ['kind' => $kind, 'ref' => 'video_job:' . random_int(1, 99999), 'at' => iso(time() - $ageSeconds)], 'exhausted' => false, 'blocked_until' => ''];
}

/** Ready snapshot data (Runware-only independent group, funded, fresh) with optional overrides. */
function snapshot_data(array $providers = [], array $override = []): array
{
    $providers = $providers !== [] ? $providers : ['runware' => proof()];
    return array_replace([
        'schema' => RATEB_CAPACITY_SNAPSHOT_SCHEMA,
        'generator' => RATEB_CAPACITY_SNAPSHOT_GENERATOR,
        'generated_at' => iso(time() - 60),
        'funding' => ['usd' => 5.0, 'verified_at' => iso(time() - 60), 'source' => 'runware_account'],
        'providers' => $providers,
    ], $override);
}

function snapshot_raw(array $data, string $secret = SECRET): string
{
    return json_encode(rateb_campaign_capacity_snapshot_sign($data, $secret), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
}

function src(string $relative): string
{
    global $root;
    return (string) file_get_contents($root . '/' . $relative);
}

function at_pos(string $haystack, string $needle): int
{
    $at = strpos($haystack, $needle);
    return $at === false ? PHP_INT_MAX : $at;
}

/** @return array<string,mixed> */
function run_case(array $scenario): array
{
    global $work;
    $media = $work . DIRECTORY_SEPARATOR . 'run-' . bin2hex(random_bytes(4));
    mkdir($media, 0700, true);
    $scenario['media_root'] = $media;
    if (array_key_exists('signal', $scenario)) {
        $scenario['snapshot_raw'] = $scenario['signal'];
        unset($scenario['signal']);
    }
    if (!array_key_exists('secret', $scenario)) {
        $scenario['secret'] = SECRET;
    }
    $file = tempnam(sys_get_temp_dir(), 'rateb-cgate-');
    file_put_contents($file, json_encode($scenario, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, __DIR__ . '/support/campaign-creation-runner.php', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    unlink($file);
    $at = strrpos($stdout, '@@CAMPAIGN_GATE_RESULT@@');
    $result = $at === false ? null : json_decode(substr($stdout, $at + 24), true);
    if (!is_array($result)) {
        check(false, 'runner completed: ' . trim($stderr . ' ' . substr($stdout, 0, 400)));
        return ['http' => 0, 'headers' => [], 'body' => '', 'db' => [['op' => 'runner_failed']], 'seq' => [], 'side' => ['runner_failed'], 'gate_calls' => -1, 'thrown' => '', 'returned' => null, 'loaded' => []];
    }
    $result['json'] = json_decode((string) $result['body'], true);
    return $result;
}

function inserts(array $result, string $table): int
{
    $count = 0;
    foreach ($result['db'] as $op) {
        if (($op['op'] ?? '') === 'execute' && preg_match('/^\s*INSERT\s+INTO\s+' . $table . '\b/i', (string) $op['sql']) === 1) {
            $count++;
        }
    }
    return $count;
}

function header_has(array $result, string $prefix): bool
{
    foreach ($result['headers'] as $header) {
        if (stripos((string) $header, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

/** No DB access, side effects, provider HTTP, or provider/billing/worker code loaded. */
function nothing_written(array $result): bool
{
    if ($result['db'] !== [] || $result['side'] !== []) {
        return false;
    }
    foreach ($result['loaded'] as $file) {
        $file = str_replace('\\', '/', (string) $file);
        if (preg_match('#/app/(video/(provider|free-adapters|free-quota|production-capacity|registry|campaign-capacity-monitor|worker|engine|queue)|campaign/approval-billing|plans|vision)\.php$#', $file) === 1) {
            return false;
        }
    }
    return true;
}

const USER = 41;
const OTHER = 77;
const TOKEN = 'csrf-test-token-0123456789';
$session = ['user_id' => USER, 'csrf_token' => TOKEN];
$deny = snapshot_raw(snapshot_data(['runware' => proof()], ['funding' => ['usd' => 0.05, 'verified_at' => iso(time() - 60), 'source' => 'runware_account']]));
$allow = snapshot_raw(snapshot_data());
$savePost = ['csrf_token' => TOKEN, 'title' => 'Perfume launch', 'product_name' => 'Oud', 'description' => 'Luxury', 'status' => 'draft'];
$denyMsgEn = 'New campaigns cannot open right now';

// ---- Static: discover every web-reachable campaign-row writer -------------------------
$writers = [];
$skip = '#^(tests|cli|storage|vendor|node_modules|\.git)/#';
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
        continue;
    }
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if (preg_match($skip, $relative) === 1) {
        continue;
    }
    $code = (string) file_get_contents($file->getPathname());
    if (preg_match('/\b(INSERT(\s+IGNORE)?|REPLACE)\s+INTO\s+`?campaigns`?\s*\(/i', $code) === 1) {
        $writers[] = $relative;
    }
}
sort($writers);
check($writers === ['app/idea.php', 'campaign-copy.php', 'campaign-save.php'], 'web campaign-row writers are exactly idea commit, campaign-copy, campaign-save (found: ' . implode(', ', $writers) . ')');

foreach (['campaign-save.php', 'campaign-copy.php'] as $endpoint) {
    $code = src($endpoint);
    $login = at_pos($code, 'require_login();');
    $csrf = at_pos($code, 'check_csrf();');
    $gate = at_pos($code, 'rateb_campaign_creation_require_capacity();');
    $firstDb = min(at_pos($code, 'db()'), at_pos($code, 'INSERT INTO campaigns'), at_pos($code, '$pdo'));
    check($login < $csrf && $csrf < $gate && $gate < $firstDb, $endpoint . ': login -> CSRF -> enforced gate -> first DB access');
    check(preg_match('/^\s*rateb_campaign_creation_capacity_gate\(\);/m', $code) !== 1, $endpoint . ': gate result is never discarded');
}

$idea = src('app/idea.php');
$commitAt = at_pos($idea, 'function rateb_idea_commit');
$commit = substr($idea, $commitAt, at_pos($idea, 'function rateb_next_gap') - $commitAt);
check(
    at_pos($commit, '$capacity = rateb_campaign_creation_capacity_gate();') < at_pos($commit, "throw new RuntimeException('video_capacity_gate')")
    && at_pos($commit, "throw new RuntimeException('video_capacity_gate')") < at_pos($commit, 'db()')
    && at_pos($commit, 'db()') < at_pos($commit, 'INSERT INTO campaigns'),
    'rateb_idea_commit: gate throws before db(), transaction, and INSERT'
);

$new = src('campaign-new.php');
check(substr_count($new, 'rateb_idea_commit(') === 2, 'campaign-new.php: only two commit call sites (confirm POST, confirm GET retry)');
check(substr_count($new, "\$code === 'video_capacity_gate' ? 'video_capacity_gate' : 'save_failed'") === 2, 'campaign-new.php: both call sites map gate denial to the video_capacity_gate error');
check(at_pos($new, 'check_csrf();') < at_pos($new, "if (\$step === 'confirm')"), 'campaign-new.php: POST confirm runs after check_csrf');

$gateFile = src('app/video/campaign-capacity-gate.php');
$gateFn = substr($gateFile, at_pos($gateFile, 'function rateb_campaign_creation_capacity_gate'), at_pos($gateFile, 'function rateb_campaign_creation_deny_response') - at_pos($gateFile, 'function rateb_campaign_creation_capacity_gate'));
check(preg_match('/\$_(POST|GET|REQUEST|COOKIE|SERVER)\b/', $gateFn) !== 1, 'gate decision reads no client input (POST/GET/REQUEST/COOKIE/SERVER)');
check(preg_match('/\$_(POST|GET|REQUEST|COOKIE)\b/', src('app/video/production-capacity.php')) !== 1, 'production-capacity decision reads no client input');
$snapSrc = src('app/video/campaign-capacity-snapshot.php');
check(str_contains($gateFn, 'rateb_campaign_capacity_snapshot_decide()') && str_contains($snapSrc, 'const RATEB_CAPACITY_MIN_INDEPENDENT = 1;') && str_contains($snapSrc, 'const RATEB_CAPACITY_MIN_FUNDED_USD = 1.0;'), 'gate decides from the local snapshot: 1 independent provider + $1 funding');

$guard = src('config/guard.php');
check((bool) preg_match('/function verify_csrf\(\): void\s*\{.*?http_response_code\(419\);\s*exit/s', $guard), 'guard.php CSRF failure still returns 419 and exits');
check((bool) preg_match('/function require_login\(\): void\s*\{\s*if \(empty\(\$_SESSION\[\'user_id\'\]\)\) \{\s*header\(\'Location: \/login\'\);\s*exit;/s', $guard), 'guard.php require_login still redirects anonymous users to /login');

$direct = src('app/video/direct-campaign.php');
check(at_pos($direct, 'rateb_campaign_creation_capacity_gate()') < at_pos($direct, 'rateb_video_start('), 'direct-produce (existing campaigns) checks gate before rateb_video_start');

// ---- campaign-save.php -----------------------------------------------------------------
$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost, 'signal' => $deny]);
check($r['http'] === 503 && header_has($r, 'Content-Type: text/plain') && str_contains($r['body'], $denyMsgEn), 'save deny (normal): 503 text/plain denial message');
check($r['gate_calls'] === 1 && nothing_written($r) && inserts($r, 'campaigns') === 0 && !header_has($r, 'Location:'), 'save deny: no DB access, side effects, provider/billing code, or redirect');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost, 'signal' => $deny, 'lang' => 'ar']);
check($r['http'] === 503 && str_contains($r['body'], 'لا يمكن فتح حملة جديدة'), 'save deny (Arabic UI): localized denial message');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost, 'signal' => $deny, 'server' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']]);
check($r['http'] === 503 && header_has($r, 'Content-Type: application/json') && ($r['json']['ok'] ?? null) === false && ($r['json']['code'] ?? '') === 'video_capacity_gate' && nothing_written($r), 'save deny (XHR): 503 JSON {ok:false, code:video_capacity_gate}, nothing written');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost, 'signal' => $deny, 'server' => ['HTTP_ACCEPT' => 'application/json']]);
check($r['http'] === 503 && ($r['json']['code'] ?? '') === 'video_capacity_gate' && nothing_written($r), 'save deny (Accept: application/json): JSON denial, nothing written');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost + ['format' => 'json'], 'signal' => $deny]);
check($r['http'] === 503 && ($r['json']['code'] ?? '') === 'video_capacity_gate' && nothing_written($r), 'save deny (format=json): JSON denial, nothing written');

$forged = $savePost + ['capacity_ok' => '1', 'video_ready' => '1', 'ok' => '1', 'ready' => '3', 'commercially_ready' => '1', 'funded_usd' => '999', 'gate' => 'ok'];
$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session + ['video_ready' => true], 'post' => $forged, 'signal' => $deny, 'server' => ['HTTP_X_CAPACITY_READY' => '1']]);
check($r['http'] === 503 && nothing_written($r), 'save deny: forged client capacity fields/headers/session flags are ignored');

foreach ([
    'no ready providers' => snapshot_raw(snapshot_data(['agnes' => proof(), 'magic_hour' => proof()])),
    'funded below $1' => snapshot_raw(snapshot_data([], ['funding' => ['usd' => 0.5, 'verified_at' => iso(time() - 60), 'source' => 'runware_account']])),
    'malformed snapshot (fail closed)' => '{not json',
] as $label => $signal) {
    $r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost, 'signal' => $signal]);
    check($r['http'] === 503 && nothing_written($r), 'save deny: ' . $label);
}

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost + ['user_id' => (string) OTHER, 'status' => 'settled'], 'signal' => $allow]);
$insert = array_values(array_filter($r['db'], static fn (array $op): bool => ($op['op'] ?? '') === 'execute' && str_contains((string) $op['sql'], 'INSERT INTO campaigns')));
check($r['http'] === 200 && inserts($r, 'campaigns') === 1 && header_has($r, 'Location: /campaign.php?id=9001'), 'save allow: one campaign inserted and redirected (existing behavior)');
check(($insert[0]['params'][0] ?? null) === USER && ($insert[0]['params'][6] ?? '') === 'draft', 'save allow: owner from session (POST user_id ignored), status forced to draft');
check($r['side'] === ['touch_activity', 'sync_brief'], 'save allow: activity + brief sync still run after insert');
$seq = $r['seq'];
check(array_search('gate', $seq, true) !== false && array_search('gate', $seq, true) < array_search('db', $seq, true) && array_search('csrf', $seq, true) < array_search('gate', $seq, true), 'save allow: CSRF -> gate -> DB ordering at runtime');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => [], 'post' => $savePost, 'signal' => $allow]);
check(header_has($r, 'Location: /login') && $r['gate_calls'] === 0 && nothing_written($r), 'save unauthenticated: redirected to login before gate/DB');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => ['csrf_token' => 'wrong'] + $savePost, 'signal' => $allow]);
check($r['http'] === 419 && $r['gate_calls'] === 0 && nothing_written($r), 'save bad CSRF: 419 before gate/DB (gate allow)');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => array_diff_key($savePost, ['csrf_token' => 1]), 'signal' => $deny]);
check($r['http'] === 419 && $r['gate_calls'] === 0 && nothing_written($r), 'save missing CSRF: 419 before gate/DB (gate deny)');

$r = run_case(['endpoint' => 'campaign-save.php', 'session' => $session, 'post' => $savePost, 'signal' => $allow, 'server' => ['REQUEST_METHOD' => 'GET']]);
check(str_contains($r['body'], 'Method not allowed') && $r['gate_calls'] === 0 && nothing_written($r), 'save GET: rejected before gate/DB');

// ---- campaign-copy.php -----------------------------------------------------------------
$source = ['id' => 5, 'user_id' => USER, 'title' => 'Mine', 'product_name' => 'Oud', 'description' => '', 'price' => null, 'target_customer' => '', 'objective' => null, 'start_date' => null, 'end_date' => null, 'budget' => null];
$copyPost = ['csrf_token' => TOKEN, 'campaign_id' => '5'];

$r = run_case(['endpoint' => 'campaign-copy.php', 'session' => $session, 'post' => $copyPost, 'signal' => $deny, 'source_campaign' => $source]);
check($r['http'] === 503 && header_has($r, 'Content-Type: text/plain') && nothing_written($r), 'copy deny (normal): 503 text/plain, nothing written');

$r = run_case(['endpoint' => 'campaign-copy.php', 'session' => $session, 'post' => $copyPost, 'signal' => $deny, 'source_campaign' => $source, 'server' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']]);
check($r['http'] === 503 && ($r['json']['code'] ?? '') === 'video_capacity_gate' && nothing_written($r), 'copy deny (XHR): JSON denial, nothing written');

$r = run_case(['endpoint' => 'campaign-copy.php', 'session' => $session, 'post' => $copyPost, 'signal' => $allow, 'source_campaign' => $source]);
check(inserts($r, 'campaigns') === 1 && header_has($r, 'Location: /campaign.php?id=9001') && in_array(['op' => 'commit'], $r['db'], true), 'copy allow: own campaign copied in one transaction (existing behavior)');

$r = run_case(['endpoint' => 'campaign-copy.php', 'session' => $session, 'post' => $copyPost, 'signal' => $allow, 'source_campaign' => ['user_id' => OTHER] + $source]);
check($r['http'] === 404 && inserts($r, 'campaigns') === 0, 'copy cross-tenant: 404, no insert');

$r = run_case(['endpoint' => 'campaign-copy.php', 'session' => [], 'post' => $copyPost, 'signal' => $allow, 'source_campaign' => $source]);
check(header_has($r, 'Location: /login') && $r['gate_calls'] === 0 && nothing_written($r), 'copy unauthenticated: login redirect before gate/DB');

$r = run_case(['endpoint' => 'campaign-copy.php', 'session' => $session, 'post' => ['csrf_token' => 'bad'] + $copyPost, 'signal' => $allow, 'source_campaign' => $source]);
check($r['http'] === 419 && $r['gate_calls'] === 0 && nothing_written($r), 'copy bad CSRF: 419 before gate/DB');

// ---- rateb_idea_commit (campaign-new.php confirm) --------------------------------------
$draft = [
    'idea' => 'عطر عود فاخر',
    'extract' => ['product' => 'عطر عود', 'audience' => 'رجال', 'objective' => 'مبيعات'],
    'files' => [],
    'language' => 'ar',
    'voice_source' => 'runware',
    'voice_gender' => '',
    'voice_id' => 'orion',
];
$r = run_case(['endpoint' => 'idea_commit', 'session' => $session, 'draft' => $draft, 'signal' => $deny]);
check($r['thrown'] === 'video_capacity_gate' && $r['returned'] === null && nothing_written($r), 'idea commit deny: throws video_capacity_gate, nothing written');

$r = run_case(['endpoint' => 'idea_commit', 'session' => $session, 'draft' => $draft + ['capacity_ok' => true, 'video_ready' => true], 'signal' => '{not json']);
check($r['thrown'] === 'video_capacity_gate' && nothing_written($r), 'idea commit: malformed snapshot fails closed; draft flags ignored');

$r = run_case(['endpoint' => 'idea_commit', 'session' => $session, 'draft' => $draft, 'signal' => $allow]);
check($r['thrown'] === '' && $r['returned'] === 9001 && inserts($r, 'campaigns') === 1 && in_array(['op' => 'commit'], $r['db'], true), 'idea commit allow: campaign inserted and committed (existing behavior)' . ($r['thrown'] !== '' ? ' [thrown: ' . $r['thrown'] . ']' : ''));

$r = run_case(['endpoint' => 'idea_commit', 'session' => $session, 'draft' => array_replace($draft, ['voice_id' => 'hamsa_ksa_fahd']), 'signal' => $allow]);
check($r['thrown'] === 'invalid_voice' && nothing_written($r), 'idea commit rejects legacy Hamsa voice IDs');

$r = run_case(['endpoint' => 'idea_commit', 'session' => $session, 'draft' => array_replace($draft, ['voice_id' => '']), 'signal' => $allow]);
check($r['thrown'] === 'voice_required' && nothing_written($r), 'idea commit fails closed when no Runware voice is selected');

// ---- campaign-new.php wizard first step (Vision / upload processing) -------------------
$images = ['files' => ['name' => ['a.png', 'b.png'], 'type' => ['image/png', 'image/png'], 'tmp_name' => ['/tmp/x1', '/tmp/x2'], 'error' => [0, 0], 'size' => [10, 10]]];
$wizardPost = [
    'csrf_token' => TOKEN,
    'step' => 'understand',
    'idea' => 'عطر عود فاخر للرجال',
    'campaign_language' => 'ar',
    'voice_source' => 'runware',
    'voice' => 'orion',
];
$staleRaw = snapshot_raw(snapshot_data([], ['generated_at' => iso(time() - 901), 'funding' => ['usd' => 5.0, 'verified_at' => iso(time() - 901), 'source' => 'runware_account']]));
foreach ([
    'missing snapshot' => null,
    'stale snapshot' => $staleRaw,
    'production-like snapshot (2 providers, $0.05)' => $deny,
    'unsigned snapshot' => json_encode(snapshot_data()),
] as $label => $raw) {
    $r = run_case(['endpoint' => 'campaign-new.php', 'session' => $session, 'post' => $wizardPost, 'files' => $images, 'signal' => $raw]);
    check(
        $r['gate_calls'] === ($raw === null ? 0 : 1)
        && header_has($r, 'Location: /campaign-new.php')
        && !in_array('provider:vision', $r['side'], true)
        && nothing_written($r)
        && ($r['session']['campaign_draft']['error'] ?? '') === 'video_capacity_gate'
        && ($r['session']['campaign_draft']['idea'] ?? '') === $wizardPost['idea'],
        'wizard deny (' . $label . '): zero Vision/provider calls, no upload processing, idea kept, capacity error shown'
    );
}

$r = run_case(['endpoint' => 'campaign-new.php', 'session' => $session, 'post' => $wizardPost, 'files' => $images, 'signal' => null, 'server' => ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']]);
check($r['http'] === 503 && ($r['json']['code'] ?? '') === 'video_capacity_gate' && nothing_written($r), 'wizard deny (XHR): 503 JSON, zero provider calls');

$r = run_case(['endpoint' => 'campaign-new.php', 'session' => $session, 'post' => $wizardPost, 'files' => $images, 'signal' => $allow]);
check(
    in_array('upload_processing', $r['side'], true)
    && count(array_keys($r['side'], 'provider:vision', true)) === 2
    && header_has($r, 'Location: /campaign-new.php?view=reading')
    && array_search('gate', $r['seq'], true) < array_search('side', $r['seq'], true),
    'wizard allow: gate first, then existing upload + Vision flow unchanged'
);

$r = run_case(['endpoint' => 'campaign-new.php', 'session' => $session, 'post' => array_replace($wizardPost, ['voice' => 'hamsa_ksa_fahd']), 'files' => $images, 'signal' => $allow]);
check(
    header_has($r, 'Location: /campaign-new.php')
    && !in_array('provider:vision', $r['side'], true)
    && ($r['session']['campaign_draft']['error'] ?? '') === 'invalid_voice',
    'wizard rejects legacy Hamsa voice before Vision'
);

$r = run_case(['endpoint' => 'campaign-new.php', 'session' => $session, 'post' => array_replace($wizardPost, ['voice' => '']), 'files' => $images, 'signal' => $allow]);
check(
    header_has($r, 'Location: /campaign-new.php')
    && !in_array('provider:vision', $r['side'], true)
    && ($r['session']['campaign_draft']['error'] ?? '') === 'voice_required',
    'wizard fails closed when the Runware voice field is empty'
);

$r = run_case(['endpoint' => 'campaign-new.php', 'session' => $session, 'post' => ['csrf_token' => 'bad'] + $wizardPost, 'files' => $images, 'signal' => $allow]);
check($r['http'] === 419 && $r['gate_calls'] === 0 && nothing_written($r), 'wizard bad CSRF: 419 before gate, uploads, or Vision');

$r = run_case(['endpoint' => 'campaign-new.php', 'session' => [], 'post' => $wizardPost, 'files' => $images, 'signal' => $allow]);
check(header_has($r, 'Location: /campaign-new.php?auth=register') && $r['gate_calls'] === 0 && nothing_written($r), 'wizard guest: register redirect, no uploads or Vision');

$wizard = src('campaign-new.php');
$understand = substr($wizard, at_pos($wizard, "if (\$step === 'understand') {"), at_pos($wizard, "if (\$step === 'continue') {") - at_pos($wizard, "if (\$step === 'understand') {"));
$gateAt = at_pos($understand, 'rateb_campaign_creation_capacity_gate()');
check($gateAt < at_pos($understand, 'rateb_draft_clear(') && $gateAt < at_pos($understand, 'rateb_idea_accept_files(') && $gateAt < at_pos($understand, 'rateb_read_idea('), 'wizard source: gate precedes draft cleanup, upload processing (Vision), and idea reading');
check(substr_count($wizard, 'rateb_idea_accept_files(') === 1 && substr_count(src('app/idea.php'), 'rateb_vision_analyze(') === 1, 'Vision API is reachable only through the gated wizard upload step');

// ---- Snapshot trust / freshness rules (pure evaluation) --------------------------------
$now = time();
$eval = static fn (mixed $data, string $secret = SECRET): array => rateb_campaign_capacity_snapshot_evaluate($data, $secret, $now);
$signed = static fn (array $data): array => rateb_campaign_capacity_snapshot_sign($data, SECRET);
check($eval($signed(snapshot_data()))['ok'] === true, 'rule: signed, fresh, funded, Runware-ready -> accept');
check($eval(null)['code'] === 'snapshot_missing', 'rule: missing snapshot denies');
check($eval(false)['code'] === 'snapshot_malformed' && $eval([1, 2])['code'] === 'snapshot_malformed' && $eval('x')['code'] === 'snapshot_malformed', 'rule: malformed snapshot denies');
check($eval($signed(snapshot_data()), '')['code'] === 'snapshot_untrusted', 'rule: no signing secret configured denies');
check($eval(rateb_campaign_capacity_snapshot_sign(snapshot_data(), str_repeat('z', 40)))['code'] === 'snapshot_untrusted', 'rule: signature from another key denies');
check($eval(snapshot_data())['code'] === 'snapshot_untrusted', 'rule: unsigned snapshot denies');
$tampered = $signed(snapshot_data([]));
$tampered['providers']['agnes'] = proof();
check($eval($tampered)['code'] === 'snapshot_untrusted', 'rule: provider added after signing denies');
$tampered = $signed(snapshot_data([], ['funding' => ['usd' => 0.05, 'verified_at' => iso($now - 60), 'source' => 'runware_account']]));
$tampered['funding']['usd'] = 999.0;
check($eval($tampered)['code'] === 'snapshot_untrusted', 'rule: funding edited after signing denies');
check($eval($signed(snapshot_data([], ['schema' => 'v0'])))['code'] === 'snapshot_malformed', 'rule: wrong schema denies');
check($eval($signed(snapshot_data([], ['generator' => 'manual'])))['code'] === 'snapshot_malformed', 'rule: snapshot not produced by the provider monitor denies');
check($eval($signed(snapshot_data([], ['generated_at' => iso($now + 600)])))['code'] === 'snapshot_malformed', 'rule: future-dated snapshot denies');
check($eval($signed(snapshot_data([], ['generated_at' => '2026-12-06 10:00:00'])))['code'] === 'snapshot_malformed', 'rule: non-ISO timestamp denies');
check($eval($signed(snapshot_data([], ['generated_at' => iso($now - 901)])))['code'] === 'snapshot_stale', 'rule: snapshot older than 15 minutes denies (stale)');
check($eval($signed(snapshot_data([], ['generated_at' => iso($now - 880)])))['ok'] === true, 'rule: snapshot inside 15 minutes is fresh');
check($eval($signed(snapshot_data([], ['funding' => ['usd' => 5.0, 'verified_at' => iso($now - 901), 'source' => 'runware_account']])))['code'] === 'funding_unverified', 'rule: stale funding verification denies');
check($eval($signed(snapshot_data([], ['funding' => ['usd' => null, 'verified_at' => null, 'source' => 'unavailable']])))['code'] === 'funding_unverified', 'rule: unavailable funding denies');
check($eval($signed(snapshot_data([], ['funding' => ['usd' => '5', 'verified_at' => iso($now), 'source' => 'runware_account']])))['code'] === 'funding_unverified', 'rule: non-numeric funding denies');
check($eval($signed(snapshot_data([], ['funding' => ['usd' => 0.99, 'verified_at' => iso($now), 'source' => 'runware_account']])))['code'] === 'funding_below_threshold', 'rule: funding below $1 denies');
check($eval($signed(snapshot_data([], ['providers' => 'all'])))['code'] === 'snapshot_malformed', 'rule: incomplete providers section denies');

$withOne = static fn (array $row): array => $signed(snapshot_data(['runware' => $row]));
foreach ([
    'create_verified as string' => ['create_verified' => 'true'] + proof(),
    'provider "accepted" response as evidence' => array_replace(proof(), ['evidence' => ['kind' => 'accepted', 'ref' => 'x', 'at' => iso($now)]]),
    'health/auth probe as evidence' => array_replace(proof(), ['evidence' => ['kind' => 'health_probe', 'ref' => 'x', 'at' => iso($now)]]),
    'entitlement flag as evidence' => array_replace(proof(), ['evidence' => ['kind' => 'entitlement_flag', 'ref' => 'RATEB_RUNWARE_FREE_ENTITLEMENT', 'at' => iso($now)]]),
    'evidence without reference' => array_replace(proof(), ['evidence' => ['kind' => 'completed_video_job', 'ref' => ' ', 'at' => iso($now)]]),
    'evidence missing' => array_replace(proof(), ['evidence' => null]),
    'evidence older than 30 days' => proof(31 * 86400),
    'evidence dated in the future' => proof(-3600),
    'exhausted provider' => array_replace(proof(), ['exhausted' => true]),
    'exhaustion state missing' => array_diff_key(proof(), ['exhausted' => 1]),
    'active create block' => array_replace(proof(), ['blocked_until' => iso($now + 600)]),
    'unparseable block timestamp' => array_replace(proof(), ['blocked_until' => 'soon']),
    'block state missing' => array_diff_key(proof(), ['blocked_until' => 1]),
] as $label => $row) {
    $d = $eval($withOne($row));
    check($d['ok'] === false && $d['code'] === 'insufficient_verified_providers', 'rule: Runware not counted when ' . $label);
}
check($eval($withOne(array_replace(proof(), ['blocked_until' => iso($now - 60)])))['ok'] === true, 'rule: expired create block no longer excludes a provider');
check($eval($signed(snapshot_data(['agnes' => proof(), 'fal' => proof(), 'replicate' => proof()])))['code'] === 'insufficient_verified_providers', 'rule: legacy providers never count');
check($eval($signed(snapshot_data(['runway' => proof(), 'local' => proof(), 'free_chain' => proof()])))['code'] === 'insufficient_verified_providers', 'rule: unknown/local/aggregate providers never count');
check($eval($signed(snapshot_data(['runware' => proof(3600, 'owner_free_proof_mp4')])))['ok'] === true, 'rule: MP4-validated owner proof is valid create evidence');

// ---- File-level decision, env flags, local-only proof ----------------------------------
$snapPath = rateb_campaign_capacity_snapshot_path();
putenv('RATEB_CAPACITY_SNAPSHOT_SECRET=' . SECRET);
@unlink($snapPath);
foreach (['RATEB_VIDEO_FREE_ONLY', 'RATEB_VIDEO_PAID_APPROVED', 'RATEB_RUNWARE_PAID_APPROVED'] as $flag) {
    putenv($flag . '=1');
}
putenv('RUNWARE_API_KEY=test-key');
check(rateb_campaign_capacity_snapshot_decide()['code'] === 'snapshot_missing', 'env entitlement/paid-approval flags and API keys never substitute for a snapshot');
file_put_contents($snapPath, str_repeat(' ', RATEB_CAPACITY_SNAPSHOT_MAX_BYTES + 1));
check(rateb_campaign_capacity_snapshot_decide()['code'] === 'snapshot_malformed', 'oversized snapshot file denies');
file_put_contents($snapPath, '');
check(rateb_campaign_capacity_snapshot_decide()['code'] === 'snapshot_malformed', 'empty snapshot file denies');
file_put_contents($snapPath, $allow);
check(rateb_campaign_capacity_snapshot_decide()['ok'] === true, 'valid snapshot file accepts');
putenv('RATEB_CAPACITY_SNAPSHOT_SECRET');
putenv('RATEB_CAPACITY_SNAPSHOT_SECRET_FILE=' . MEDIA_ROOT . '/none');
check(rateb_campaign_capacity_snapshot_decide()['code'] === 'snapshot_untrusted', 'valid file but missing server secret denies');
putenv('RATEB_CAPACITY_SNAPSHOT_SECRET=short');
check(rateb_campaign_capacity_snapshot_decide()['code'] === 'snapshot_untrusted', 'secret shorter than 32 bytes denies');
@unlink($snapPath);

$probe = $work . DIRECTORY_SEPARATOR . 'local-only.php';
file_put_contents($probe, '<?php declare(strict_types=1); define("MEDIA_ROOT", ' . var_export(MEDIA_ROOT, true) . ');'
    . 'require ' . var_export($root . '/app/video/campaign-capacity-gate.php', true) . ';'
    . 'file_put_contents(rateb_campaign_capacity_snapshot_path(), $argv[1] === "allow" ? ' . var_export($allow, true) . ' : "{}");'
    . '$g = rateb_campaign_creation_capacity_gate(); unlink(rateb_campaign_capacity_snapshot_path());'
    . 'echo json_encode(["ok" => $g["ok"], "reason" => $g["reason"], "files" => array_map("basename", get_included_files()), "fns" => array_values(array_filter(get_defined_functions()["user"], fn ($f) => str_contains($f, "probe") || str_contains($f, "funded")))]);');
$disabled = 'curl_init,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,proc_open,popen,exec,shell_exec,system,passthru,mail';
foreach (['allow' => true, 'deny' => false] as $mode => $expect) {
    $process = proc_open([PHP_BINARY, '-d', 'allow_url_fopen=0', '-d', 'disable_functions=' . $disabled, $probe, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RATEB_CAPACITY_SNAPSHOT_SECRET' => SECRET, 'SystemRoot' => (string) getenv('SystemRoot')]);
    $out = json_decode((string) stream_get_contents($pipes[1]), true);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    check(
        is_array($out) && $out['ok'] === $expect
        && $out['files'] === ['local-only.php', 'campaign-capacity-gate.php', 'campaign-capacity-snapshot.php', 'root.php']
        && $out['fns'] === [],
        'real gate (' . $mode . ') with network/process functions disabled: decides locally, loads only gate + snapshot + media root code' . ($err !== '' ? ' [' . trim($err) . ']' : '')
    );
}

foreach (['app/video/campaign-capacity-snapshot.php', 'app/video/campaign-capacity-gate.php'] as $file) {
    $code = src($file);
    check(preg_match('/curl_|fsockopen|stream_socket|https?:\/\/|probeAccount|funded_usd_estimate|free_provider_status|production_preflight|campaign_open_allowed/', $code) !== 1, $file . ': no HTTP, provider probe, or provider status code');
    check(preg_match('/require(_once)?[^;]*(provider|free-adapters|free-quota|production-capacity|registry|monitor)\.php/', $code) !== 1, $file . ': loads no provider or monitor code');
    check(preg_match('/file_put_contents|rename\(|unlink\(|mkdir\(|fopen\(/', $code) !== 1, $file . ': customer path performs no writes');
    check(preg_match('/ENTITLEMENT|PAID_APPROVED|FREE_ONLY|API_KEY|RATEB_VIDEO_PROVIDER/', $code) !== 1, $file . ': ignores env entitlement/approval flags and API keys');
}

// ---- One canonical snapshot path for every creation entry point -----------------------
const CANONICAL_SNAPSHOT = '/home/admin/.campaign-media/_campaign_capacity_snapshot.json';

/** Runs PHP code in a fresh process (no MEDIA_ROOT predefined by this test) and returns its JSON output and stderr. */
function run_fresh_php(string $code): array
{
    global $work;
    $file = $work . DIRECTORY_SEPARATOR . 'fresh-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($file, "<?php declare(strict_types=1);\n" . $code);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['RATEB_CAPACITY_SNAPSHOT_SECRET' => SECRET, 'SystemRoot' => (string) getenv('SystemRoot')]);
    $out = json_decode((string) stream_get_contents($pipes[1]), true);
    $err = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    unlink($file);
    return [is_array($out) ? $out : [], $err];
}

$gateFile = var_export($root . '/app/video/campaign-capacity-gate.php', true);
$libraryFile = var_export($root . '/app/media/library.php', true);
$report = 'echo json_encode(["path" => rateb_campaign_capacity_snapshot_path(), "root" => MEDIA_ROOT, "gate" => rateb_campaign_creation_capacity_gate()]);';
$chains = [
    'campaign-save.php / campaign-copy.php (gate only, no media library)' => 'require ' . $gateFile . ';',
    'campaign-new.php + rateb_idea_commit (media library, then gate)' => 'require ' . $libraryFile . '; require ' . $gateFile . ';',
    'direct-campaign.php (gate, then media library)' => 'require ' . $gateFile . '; require ' . $libraryFile . ';',
];
$resolved = [];
foreach ($chains as $label => $includes) {
    [$out, $err] = run_fresh_php($includes . $report);
    $resolved[$label] = (string) ($out['path'] ?? '');
    check(
        ($out['path'] ?? '') === CANONICAL_SNAPSHOT && ($out['root'] ?? '') === '/home/admin/.campaign-media' && $err === '',
        'canonical path: ' . $label . ' resolves ' . CANONICAL_SNAPSHOT . ' without warnings' . ($err !== '' ? ' [' . $err . ']' : '')
    );
    check(
        ($out['gate']['ok'] ?? null) === false && ($out['gate']['code'] ?? '') === 'video_capacity_gate'
        && (is_file(CANONICAL_SNAPSHOT) || ($out['gate']['reason'] ?? '') === 'snapshot_missing'),
        'canonical path: ' . $label . ' denies when the canonical snapshot is missing'
    );
}
check(count(array_unique($resolved)) === 1 && !str_contains((string) reset($resolved), 'storage'), 'canonical path: every entry point resolves the same snapshot file, never under storage/');

$tampered = json_decode($allow, true);
$tampered['funding']['usd'] = 999.0;
$fixtures = [
    'missing' => [null, false, 'snapshot_missing'],
    'unparseable' => ['{', false, 'snapshot_malformed'],
    'tampered signature' => [json_encode($tampered), false, 'snapshot_untrusted'],
    'valid signed (positive control)' => [$allow, true, ''],
];
foreach ($fixtures as $label => [$body, $expectOk, $expectReason]) {
    $mediaRoot = $work . DIRECTORY_SEPARATOR . 'canon-' . bin2hex(random_bytes(4));
    mkdir($mediaRoot, 0700, true);
    if ($body !== null) {
        file_put_contents($mediaRoot . '/_campaign_capacity_snapshot.json', $body);
    }
    [$out, $err] = run_fresh_php('define("MEDIA_ROOT", ' . var_export($mediaRoot, true) . '); require ' . $libraryFile . '; require ' . $gateFile . ';' . $report);
    check(
        $err === '' && ($out['path'] ?? '') === $mediaRoot . '/_campaign_capacity_snapshot.json'
        && ($out['gate']['ok'] ?? null) === $expectOk && ($out['gate']['reason'] ?? 'x') === $expectReason,
        'canonical path: ' . $label . ' snapshot at the canonical root ' . ($expectOk ? 'accepts' : 'denies (' . $expectReason . ')') . ' through the real library + gate chain' . ($err !== '' ? ' [' . $err . ']' : '')
    );
}

$definers = [];
$scan = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($scan as $item) {
    $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
    if (!str_ends_with($rel, '.php') || preg_match('#^(tests|storage|archive|node_modules)/|(^|/)_tmp#', $rel) === 1) {
        continue;
    }
    if (preg_match('/\bconst\s+MEDIA_ROOT\b|define\(\s*[\'"]MEDIA_ROOT[\'"]/', (string) file_get_contents($item->getPathname())) === 1) {
        $definers[] = $rel;
    }
}
check($definers === ['app/media/root.php'], 'MEDIA_ROOT has exactly one definition (app/media/root.php): ' . implode(', ', $definers));
check(str_contains(src('app/media/library.php'), "require_once __DIR__ . '/root.php';"), 'media library loads the canonical media root');
check(str_contains(src('app/video/campaign-capacity-snapshot.php'), "require_once __DIR__ . '/../media/root.php';"), 'snapshot module loads the canonical media root itself');
check(preg_match('/function rateb_campaign_capacity_snapshot_path\(\): string\s*\{[^}]*storage/s', src('app/video/campaign-capacity-snapshot.php')) !== 1, 'snapshot path has no storage/ fallback');
foreach (['campaign-save.php', 'campaign-copy.php', 'campaign-new.php', 'app/idea.php', 'app/video/direct-campaign.php'] as $entry) {
    check(preg_match('#require(_once)?[^;]*campaign-capacity-gate\.php#', src($entry)) === 1, 'entry point ' . $entry . ' loads the shared capacity gate');
}

check(!is_file($root . '/storage/_campaign_capacity_snapshot.json'), 'no snapshot file committed or fabricated in the repository');

echo PHP_EOL . 'PASS ' . $passes . ' / FAIL ' . $failures . PHP_EOL;
exit($failures === 0 ? 0 : 1);
