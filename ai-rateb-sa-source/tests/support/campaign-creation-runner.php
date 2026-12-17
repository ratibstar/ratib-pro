<?php
declare(strict_types=1);

/*
 * Runs one campaign-creation entry point offline for tests/campaign-creation-gate.php.
 * The real endpoint, app/video/campaign-capacity-snapshot.php and campaign-capacity-gate.php
 * are evaluated in the RatebCampaignCreationTest namespace so session, CSRF, DB, header and
 * provider HTTP calls hit the recording doubles below. The gate reads a real signed snapshot
 * file the test writes under a temporary MEDIA_ROOT; each snapshot read counts as one gate call.
 */

namespace RatebCampaignCreationTest {

final class Probe
{
    /** @var array<string,mixed> */
    public static array $scenario = [];
    /** @var list<string> */
    public static array $seq = [];
    /** @var list<array<string,mixed>> */
    public static array $db = [];
    /** @var list<string> */
    public static array $headers = [];
    /** @var list<string> */
    public static array $sideEffects = [];
    public static int $http = 200;
    public static int $gateCalls = 0;
    public static string $thrown = '';
    public static ?int $returned = null;
}

final class FakeStatement
{
    /** @var list<mixed> */
    private array $params = [];

    public function __construct(private FakeDb $db, private string $sql)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->params = array_values($params ?? []);
        Probe::$db[] = ['op' => 'execute', 'sql' => $this->sql, 'params' => $this->params];
        Probe::$seq[] = 'db';
        if (preg_match('/^\s*INSERT\s+INTO\s+campaigns\b/i', $this->sql) === 1) {
            $this->db->lastId = 9001;
        }
        return true;
    }

    public function fetch(mixed ...$args): mixed
    {
        if (preg_match('/^\s*SELECT\s+\*\s+FROM\s+campaigns\s+WHERE\s+id\s*=\s*\?\s+AND\s+user_id\s*=\s*\?/i', $this->sql) === 1) {
            $row = Probe::$scenario['source_campaign'] ?? null;
            if (is_array($row) && (int) $row['id'] === (int) ($this->params[0] ?? 0) && (int) $row['user_id'] === (int) ($this->params[1] ?? 0)) {
                return $row;
            }
        }
        return false;
    }

    public function fetchAll(mixed ...$args): array
    {
        return [];
    }
}

final class FakeDb
{
    public int $lastId = 0;
    private bool $tx = false;

    public function prepare(string $sql, array $options = []): FakeStatement
    {
        Probe::$db[] = ['op' => 'prepare', 'sql' => $sql];
        Probe::$seq[] = 'db';
        return new FakeStatement($this, $sql);
    }

    public function query(string $sql, mixed ...$args): FakeStatement
    {
        Probe::$db[] = ['op' => 'query', 'sql' => $sql];
        Probe::$seq[] = 'db';
        return new FakeStatement($this, $sql);
    }

    public function exec(string $sql): int
    {
        Probe::$db[] = ['op' => 'exec', 'sql' => $sql];
        Probe::$seq[] = 'db';
        return 0;
    }

    public function beginTransaction(): bool
    {
        Probe::$db[] = ['op' => 'begin'];
        Probe::$seq[] = 'db';
        $this->tx = true;
        return true;
    }

    public function commit(): bool
    {
        Probe::$db[] = ['op' => 'commit'];
        $this->tx = false;
        return true;
    }

    public function rollBack(): bool
    {
        Probe::$db[] = ['op' => 'rollback'];
        $this->tx = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->tx;
    }

    public function lastInsertId(?string $name = null): string
    {
        return (string) $this->lastId;
    }
}

function db(): FakeDb
{
    static $db = null;
    return $db ??= new FakeDb();
}

function require_login(): void
{
    Probe::$seq[] = 'login';
    if (empty($_SESSION['user_id'])) {
        header('Location: /login');
        exit;
    }
}

function check_csrf(): void
{
    Probe::$seq[] = 'csrf';
    $token = (string) ($_POST['csrf_token'] ?? $_POST['csrf'] ?? '');
    $expected = (string) ($_SESSION['csrf_token'] ?? $_SESSION['csrf'] ?? '');
    if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
        http_response_code(419);
        exit('Invalid request.');
    }
}

function header(string $header, bool $replace = true, int $code = 0): void
{
    Probe::$headers[] = $header;
}

function http_response_code(int $code = 0): int|bool
{
    if ($code > 0) {
        Probe::$http = $code;
    }
    return Probe::$http;
}

function campaign_money_or_null(string $value): ?string
{
    return $value === '' ? null : $value;
}

function campaign_date_or_null(string $value): ?string
{
    return $value === '' ? null : $value;
}

function campaign_one_of(string $value, array $allowed, string $default): string
{
    return in_array($value, $allowed, true) ? $value : $default;
}

function rateb_campaign_touch_activity(mixed ...$args): void
{
    Probe::$sideEffects[] = 'touch_activity';
    Probe::$seq[] = 'side';
}

function rateb_sync_brief(mixed ...$args): bool
{
    Probe::$sideEffects[] = 'sync_brief';
    Probe::$seq[] = 'side';
    return true;
}

function media_store_bytes(mixed ...$args): array
{
    Probe::$sideEffects[] = 'media_store';
    Probe::$seq[] = 'side';
    return ['id' => 1];
}

function rateb_vision_provider(): ?string
{
    return null;
}

function rateb_vision_analyze(mixed ...$args): ?array
{
    Probe::$sideEffects[] = 'provider:vision';
    return null;
}

function curl_init(?string $url = null): bool
{
    Probe::$sideEffects[] = 'provider:curl:' . (string) $url;
    return false;
}

function file_get_contents(string $filename, mixed ...$args): string|false
{
    if (str_replace('\\', '/', $filename) === str_replace('\\', '/', \rateb_campaign_creation_test_snapshot_path())) {
        Probe::$gateCalls++;
        Probe::$seq[] = 'gate';
        return \file_get_contents($filename);
    }
    Probe::$sideEffects[] = 'file_get_contents:' . $filename;
    return false;
}

function fsockopen(mixed ...$args): mixed
{
    Probe::$sideEffects[] = 'provider:socket';
    return false;
}

function stream_socket_client(mixed ...$args): mixed
{
    Probe::$sideEffects[] = 'provider:socket';
    return false;
}

function file_put_contents(string $filename, mixed $data, int $flags = 0, mixed $context = null): int|false
{
    Probe::$sideEffects[] = 'file_put_contents:' . $filename;
    return false;
}

}

namespace {

function ui_language(): string
{
    return (string) (\RatebCampaignCreationTest\Probe::$scenario['lang'] ?? 'en');
}

function rateb_campaign_creation_test_snapshot_path(): string
{
    return rtrim((string) MEDIA_ROOT, '/\\') . '/_campaign_capacity_snapshot.json';
}

/** Strips the opening tag, strict_types, and require lines so the source can be namespaced. */
function rateb_campaign_creation_test_source(string $path, string $namespace): string
{
    $source = (string) \file_get_contents($path);
    $source = preg_replace('/^\xEF\xBB\xBF/', '', $source);
    $source = preg_replace('/^<\?php\s*/', '', (string) $source);
    $source = preg_replace('/declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;/', '', (string) $source);
    $source = preg_replace('/^[ \t]*require(_once)?\b[^;]*;[ \t]*\r?$/m', '', (string) $source);
    return 'namespace ' . $namespace . '; use Throwable, Exception, RuntimeException, InvalidArgumentException, JsonException, PDO, PDOException;' . "\n" . $source;
}

use RatebCampaignCreationTest\Probe;

$scenario = json_decode((string) \file_get_contents((string) ($argv[1] ?? '')), true, 512, JSON_THROW_ON_ERROR);
Probe::$scenario = $scenario;
define('MEDIA_ROOT', (string) $scenario['media_root']);
if (array_key_exists('snapshot_raw', $scenario) && is_string($scenario['snapshot_raw'])) {
    \file_put_contents(rateb_campaign_creation_test_snapshot_path(), $scenario['snapshot_raw']);
}
if (is_string($scenario['secret'] ?? null)) {
    putenv('RATEB_CAPACITY_SNAPSHOT_SECRET=' . $scenario['secret']);
} else {
    putenv('RATEB_CAPACITY_SNAPSHOT_SECRET');
}
putenv('RATEB_CAPACITY_SNAPSHOT_SECRET_FILE=' . rtrim((string) MEDIA_ROOT, '/\\') . '/__no_secret_file__');
$_FILES = (array) ($scenario['files'] ?? []);
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'POST'], (array) ($scenario['server'] ?? []));
$_POST = (array) ($scenario['post'] ?? []);
$_GET = [];
$_SESSION = (array) ($scenario['session'] ?? []);

register_shutdown_function(static function (): void {
    $body = '';
    while (ob_get_level() > 0) {
        $body = (string) ob_get_clean() . $body;
    }
    $loaded = array_values(array_filter(get_included_files(), static fn (string $file): bool => !str_ends_with(str_replace('\\', '/', $file), 'tests/support/campaign-creation-runner.php')));
    echo '@@CAMPAIGN_GATE_RESULT@@' . json_encode([
        'http' => Probe::$http,
        'headers' => Probe::$headers,
        'body' => $body,
        'db' => Probe::$db,
        'seq' => Probe::$seq,
        'side' => Probe::$sideEffects,
        'gate_calls' => Probe::$gateCalls,
        'thrown' => Probe::$thrown,
        'returned' => Probe::$returned,
        'loaded' => $loaded,
        'session' => $_SESSION,
    ], JSON_UNESCAPED_UNICODE);
});

ob_start();
$root = dirname(__DIR__, 2);
eval(rateb_campaign_creation_test_source($root . '/app/video/campaign-capacity-snapshot.php', 'RatebCampaignCreationTest'));
eval(rateb_campaign_creation_test_source($root . '/app/video/campaign-capacity-gate.php', 'RatebCampaignCreationTest'));
$target = (string) $scenario['endpoint'];
if ($target === 'campaign-new.php') {
    require __DIR__ . '/campaign-wizard-doubles.php';
}
if ($target === 'idea_commit') {
    // Voice helpers only — do not load wizard doubles (they redeclare idea.php helpers).
    eval('namespace RatebCampaignCreationTest;
    function rateb_voice_catalog_normalize_source(mixed $source): string {
        $s = strtolower(trim((string) $source));
        if ($s === "rateb" || $s === "builtin" || $s === "built-in" || $s === "built_in") return "rateb";
        if ($s === "external" || $s === "provider") return "external";
        return "";
    }
    function rateb_voice_catalog_normalize_gender(mixed $gender): string {
        $g = strtolower(trim((string) $gender));
        if ($g === "m" || $g === "male") return "male";
        if ($g === "f" || $g === "female") return "female";
        return "";
    }
    function rateb_voice_catalog_validate_selection(string $source, string $gender, string $voiceId, bool $includeSawtak = true): array {
        $source = rateb_voice_catalog_normalize_source($source);
        $gender = rateb_voice_catalog_normalize_gender($gender);
        $voiceId = preg_replace("/[^a-zA-Z0-9_\\-.]/", "", $voiceId) ?? "";
        if ($source === "" || $gender === "" || $voiceId === "") {
            return ["ok" => false, "code" => "voice", "voice" => null, "error" => "voice_required"];
        }
        return ["ok" => true, "code" => "", "voice" => [
            "id" => $voiceId, "source" => $source, "gender" => $gender,
            "provider" => $source === "rateb" ? "namaa" : "hamsa",
            "provider_voice_id" => $voiceId, "name" => $voiceId,
        ], "error" => ""];
    }
    function rateb_store_voice_selection(int $campaignId, array $selection): void {
        Probe::$sideEffects[] = "store_voice_selection";
        Probe::$seq[] = "side";
    }
    ');
    eval(rateb_campaign_creation_test_source($root . '/app/idea.php', 'RatebCampaignCreationTest'));
    try {
        Probe::$returned = \RatebCampaignCreationTest\rateb_idea_commit((int) ($_SESSION['user_id'] ?? 0), (array) $scenario['draft']);
    } catch (\Throwable $error) {
        Probe::$thrown = $error->getMessage();
    }
    exit;
}
eval(rateb_campaign_creation_test_source($root . '/' . $target, 'RatebCampaignCreationTest'));
}
