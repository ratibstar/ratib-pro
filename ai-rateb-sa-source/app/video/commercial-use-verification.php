<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/media/root.php';

const RATEB_VIDEO_COMMERCIAL_USE_SCHEMA = 'rateb.video_commercial_use.v1';

/** @return list<string> */
function rateb_video_commercial_use_allowed_providers(): array
{
    return ['zhipu', 'agnes', 'magic_hour', 'fal', 'runware', 'replicate'];
}

function rateb_video_commercial_use_path(): string
{
    return rtrim((string) MEDIA_ROOT, '/\\') . '/_video_commercial_use_verification.json';
}

function rateb_video_commercial_use_lock_path(): string
{
    return rateb_video_commercial_use_path() . '.lock';
}

/** @return array{schema:string,records:array<string,array<string,mixed>>,history:list<array<string,mixed>>,updated_at:string} */
function rateb_video_commercial_use_empty_state(): array
{
    return [
        'schema' => RATEB_VIDEO_COMMERCIAL_USE_SCHEMA,
        'records' => [],
        'history' => [],
        'updated_at' => '',
    ];
}

function rateb_video_commercial_use_provider(string $provider): string
{
    $provider = strtolower(trim($provider));
    return in_array($provider, rateb_video_commercial_use_allowed_providers(), true) ? $provider : '';
}

function rateb_video_commercial_use_clean_text(string $value, int $maxLength): string
{
    $value = trim($value);
    if ($value === '' || mb_strlen($value) > $maxLength || preg_match('/[\x00-\x1F\x7F]/u', $value) === 1) {
        return '';
    }
    return $value;
}

function rateb_video_commercial_use_evidence_reference(string $value): string
{
    $value = rateb_video_commercial_use_clean_text($value, 500);
    if ($value === '') {
        return '';
    }
    if (str_contains($value, '://')) {
        $parts = parse_url($value);
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === ''
            || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return '';
        }
        return $value;
    }
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/#?=&%+@ -]{2,499}$/', $value) === 1 ? $value : '';
}

function rateb_video_commercial_use_expiry(string $value, ?int $now = null): string
{
    $now ??= time();
    $value = trim($value);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        return '';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))) {
        return '';
    }
    $expires = $date->setTime(23, 59, 59);
    $ts = $expires->getTimestamp();
    if ($ts <= $now || $ts > $now + 730 * 86400) {
        return '';
    }
    return $expires->format('Y-m-d\TH:i:s\Z');
}

/** @return array{type:string,id:int,email:string,name:string}|null */
function rateb_video_commercial_use_verifier(array $actor): ?array
{
    if (($actor['type'] ?? '') !== 'owner') {
        return null;
    }
    $id = (int) ($actor['user_id'] ?? 0);
    $email = rateb_video_commercial_use_clean_text((string) ($actor['email'] ?? ''), 190);
    $name = rateb_video_commercial_use_clean_text((string) ($actor['name'] ?? ''), 190);
    if ($id < 1 || $email === '') {
        return null;
    }
    return ['type' => 'owner', 'id' => $id, 'email' => $email, 'name' => $name];
}

/** @return array{schema:string,records:array<string,array<string,mixed>>,history:list<array<string,mixed>>,updated_at:string}|null */
function rateb_video_commercial_use_decode_valid(string $json): ?array
{
    try {
        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    if (!is_array($decoded)
        || ($decoded['schema'] ?? null) !== RATEB_VIDEO_COMMERCIAL_USE_SCHEMA
        || !is_array($decoded['records'] ?? null)
        || !is_array($decoded['history'] ?? null)
        || !is_string($decoded['updated_at'] ?? null)
        || array_diff(array_keys($decoded), ['schema', 'records', 'history', 'updated_at']) !== []) {
        return null;
    }
    $state = rateb_video_commercial_use_empty_state();
    $state['updated_at'] = $decoded['updated_at'];
    foreach ($decoded['history'] as $entry) {
        if (!is_array($entry)) {
            return null;
        }
    }
    $state['history'] = array_values(array_slice($decoded['history'], -200));
    foreach ($decoded['records'] as $provider => $record) {
        $name = rateb_video_commercial_use_provider((string) $provider);
        if ($name === '' || $name !== $provider || !is_array($record)) {
            return null;
        }
        $state['records'][$name] = $record;
    }
    return $state;
}

/** @return array{schema:string,records:array<string,array<string,mixed>>,history:list<array<string,mixed>>,updated_at:string} */
function rateb_video_commercial_use_decode(string $json): array
{
    return rateb_video_commercial_use_decode_valid($json) ?? rateb_video_commercial_use_empty_state();
}

function rateb_video_commercial_use_exact_timestamp(string $value, bool $expiry = false): ?int
{
    $format = '!Y-m-d\TH:i:s\Z';
    $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    if (!$date
        || (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
        || $date->format('Y-m-d\TH:i:s\Z') !== $value
        || ($expiry && $date->format('H:i:s') !== '23:59:59')) {
        return null;
    }
    return $date->getTimestamp();
}

/** @return array{schema:string,records:array<string,array<string,mixed>>,history:list<array<string,mixed>>,updated_at:string} */
function rateb_video_commercial_use_load(): array
{
    $path = rateb_video_commercial_use_path();
    if (!is_readable($path)) {
        return rateb_video_commercial_use_empty_state();
    }
    $size = filesize($path);
    if ($size === false || $size < 2 || $size > 262144) {
        return rateb_video_commercial_use_empty_state();
    }
    $json = file_get_contents($path);
    return is_string($json) ? rateb_video_commercial_use_decode($json) : rateb_video_commercial_use_empty_state();
}

function rateb_video_commercial_use_record_valid(mixed $record, ?int $now = null): bool
{
    $now ??= time();
    if (!is_array($record) || ($record['verified'] ?? null) !== true) {
        return false;
    }
    $provider = rateb_video_commercial_use_provider((string) ($record['provider'] ?? ''));
    $evidence = rateb_video_commercial_use_evidence_reference((string) ($record['evidence_reference'] ?? ''));
    $context = rateb_video_commercial_use_clean_text((string) ($record['account_plan_context'] ?? ''), 500);
    $verifier = is_array($record['verifier'] ?? null) ? $record['verifier'] : [];
    $verifiedAtRaw = (string) ($record['verified_at'] ?? '');
    $expiresAtRaw = (string) ($record['review_expires_at'] ?? '');
    $verifiedAt = rateb_video_commercial_use_exact_timestamp($verifiedAtRaw);
    $expiresAt = rateb_video_commercial_use_exact_timestamp($expiresAtRaw, true);
    return $provider !== ''
        && $evidence !== ''
        && $context !== ''
        && ($verifier['type'] ?? null) === 'owner'
        && (int) ($verifier['id'] ?? 0) > 0
        && rateb_video_commercial_use_clean_text((string) ($verifier['email'] ?? ''), 190) !== ''
        && $verifiedAt !== null
        && $verifiedAt <= $now + 120
        && $expiresAt !== null
        && $expiresAt > $now
        && $expiresAt <= $now + 730 * 86400
        && $expiresAt <= $verifiedAt + 730 * 86400;
}

function rateb_video_commercial_use_verified(string $provider, ?int $now = null): bool
{
    $provider = rateb_video_commercial_use_provider($provider);
    if ($provider === '') {
        return false;
    }
    $state = rateb_video_commercial_use_load();
    $record = $state['records'][$provider] ?? null;
    return rateb_video_commercial_use_record_valid($record, $now)
        && is_array($record)
        && (string) ($record['provider'] ?? '') === $provider;
}

/**
 * @param callable(array{schema:string,records:array<string,array<string,mixed>>,history:list<array<string,mixed>>,updated_at:string}):array{0:mixed,1:array<string,mixed>} $mutate
 */
function rateb_video_commercial_use_with_lock(callable $mutate): mixed
{
    $path = rateb_video_commercial_use_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('commercial_use_storage_failed');
    }
    $lock = @fopen(rateb_video_commercial_use_lock_path(), 'c+');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        throw new RuntimeException('commercial_use_lock_failed');
    }
    @chmod(rateb_video_commercial_use_lock_path(), 0600);
    try {
        if (file_exists($path)) {
            if (!is_readable($path)) {
                throw new RuntimeException('commercial_use_state_unreadable');
            }
            $size = filesize($path);
            $raw = ($size !== false && $size >= 2 && $size <= 262144) ? file_get_contents($path) : false;
            $state = is_string($raw) ? rateb_video_commercial_use_decode_valid($raw) : null;
            if ($state === null) {
                throw new RuntimeException('commercial_use_state_invalid');
            }
        } else {
            $state = rateb_video_commercial_use_empty_state();
        }
        $pair = $mutate($state);
        if (!is_array($pair) || count($pair) !== 2 || !is_array($pair[1])) {
            throw new RuntimeException('commercial_use_state_invalid');
        }
        [$result, $next] = $pair;
        $next['schema'] = RATEB_VIDEO_COMMERCIAL_USE_SCHEMA;
        $next['records'] = is_array($next['records'] ?? null) ? $next['records'] : [];
        $next['history'] = is_array($next['history'] ?? null) ? array_values(array_slice($next['history'], -200)) : [];
        $next['updated_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $json = json_encode($next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(8));
        if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            throw new RuntimeException('commercial_use_write_failed');
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('commercial_use_write_failed');
        }
        @chmod($path, 0600);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** @return array{provider:string,verified:bool,evidence_reference:string,account_plan_context:string,verifier:array<string,mixed>,verified_at:string,review_expires_at:string} */
function rateb_video_commercial_use_verify(
    string $provider,
    string $evidenceReference,
    string $accountPlanContext,
    string $reviewExpiryDate,
    array $actor
): array {
    $provider = rateb_video_commercial_use_provider($provider);
    $evidenceReference = rateb_video_commercial_use_evidence_reference($evidenceReference);
    $accountPlanContext = rateb_video_commercial_use_clean_text($accountPlanContext, 500);
    $reviewExpiresAt = rateb_video_commercial_use_expiry($reviewExpiryDate);
    $verifier = rateb_video_commercial_use_verifier($actor);
    if ($provider === '' || $evidenceReference === '' || $accountPlanContext === '' || $reviewExpiresAt === '' || $verifier === null) {
        throw new InvalidArgumentException('commercial_use_invalid');
    }
    $record = [
        'provider' => $provider,
        'verified' => true,
        'evidence_reference' => $evidenceReference,
        'account_plan_context' => $accountPlanContext,
        'verifier' => $verifier,
        'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'review_expires_at' => $reviewExpiresAt,
    ];
    return rateb_video_commercial_use_with_lock(static function (array $state) use ($provider, $record): array {
        $state['records'][$provider] = $record;
        $state['history'][] = [
            'action' => 'verify',
            'provider' => $provider,
            'verifier' => $record['verifier'],
            'at' => $record['verified_at'],
            'review_expires_at' => $record['review_expires_at'],
            'evidence_sha256' => hash('sha256', $record['evidence_reference']),
        ];
        return [$record, $state];
    });
}

function rateb_video_commercial_use_revoke(string $provider, array $actor): bool
{
    $provider = rateb_video_commercial_use_provider($provider);
    $verifier = rateb_video_commercial_use_verifier($actor);
    if ($provider === '' || $verifier === null) {
        throw new InvalidArgumentException('commercial_use_invalid');
    }
    return rateb_video_commercial_use_with_lock(static function (array $state) use ($provider, $verifier): array {
        $changed = isset($state['records'][$provider]);
        unset($state['records'][$provider]);
        if ($changed) {
            $state['history'][] = [
                'action' => 'revoke',
                'provider' => $provider,
                'verifier' => $verifier,
                'at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
        }
        return [$changed, $state];
    });
}
