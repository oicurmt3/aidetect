<?php
declare(strict_types=1);

/**
 * Server-side daily limit for paid AI calls.
 *
 * Identity is a signed browser cookie plus the request IP. Both counters must
 * stay under the configured limit, so clearing cookies or changing IP alone
 * does not reset the allowance. This is a cost guard, not an account system.
 *
 * Counters live in data/usage-limits.json, denied by data/.htaccess. Only
 * hashes of the cookie id and IP are stored.
 */

function usage_limit_path(): string
{
    return dirname(__DIR__) . '/data/usage-limits.json';
}

function usage_limit_salt_path(): string
{
    return dirname(__DIR__) . '/data/usage-limit-salt.txt';
}

function usage_limit_salt(): string
{
    static $salt = null;
    if (is_string($salt)) {
        return $salt;
    }

    $file = usage_limit_salt_path();
    if (is_file($file)) {
        $raw = trim((string) file_get_contents($file));
        if (preg_match('~^[a-f0-9]{64}$~', $raw) === 1) {
            $salt = $raw;
            return $salt;
        }
    }

    try {
        $raw = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        $raw = hash('sha256', __DIR__ . '|aidetect-usage-fallback');
    }

    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    if (@file_put_contents($file, $raw, LOCK_EX) !== false) {
        @chmod($file, 0600);
        $salt = $raw;
        return $salt;
    }

    // If the protected data folder is not writable, keep a stable fallback so
    // cookies still validate. The IP counter remains the hard backstop.
    $salt = hash('sha256', __DIR__ . '|aidetect-usage-fallback');
    return $salt;
}

function usage_client_id(): string
{
    static $id = null;
    if (is_string($id)) {
        return $id;
    }

    $name = 'aidetect_client';
    $raw = $_COOKIE[$name] ?? '';
    if (is_string($raw) && strpos($raw, '.') !== false) {
        [$candidate, $signature] = explode('.', $raw, 2);
        if (preg_match('~^[a-f0-9]{32}$~', $candidate) === 1
            && hash_equals(hash_hmac('sha256', $candidate, usage_limit_salt()), $signature)) {
            $id = $candidate;
            return $id;
        }
    }

    $id = bin2hex(random_bytes(16));
    $signature = hash_hmac('sha256', $id, usage_limit_salt());
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    setcookie($name, $id . '.' . $signature, [
        'expires' => time() + 86400 * 365,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    return $id;
}

/**
 * CSRF token for the public forms.
 *
 * Derived from the signed browser cookie, so it needs no session. A request
 * sent from another site arrives without the SameSite cookie and fails.
 * Call this before any output: it may set the cookie.
 */
function csrf_token(): string
{
    return hash_hmac('sha256', 'csrf|' . usage_client_id(), usage_limit_salt());
}

function csrf_valid(string $token): bool
{
    return $token !== '' && hash_equals(csrf_token(), $token);
}

/** Hashed identity keys. Both are incremented for every AI action. */
function usage_limit_keys(): array
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return [
        'c:' . hash('sha256', 'client|' . usage_client_id()),
        'i:' . hash('sha256', 'ip|' . $ip),
    ];
}

function usage_limit_retry_seconds(): int
{
    $now = new DateTimeImmutable('now');
    $tomorrow = $now->setTime(0, 0)->modify('+1 day');
    return max(1, $tomorrow->getTimestamp() - $now->getTimestamp());
}

/**
 * Consume one action from a limit bucket.
 *
 * @param string $kind "ai" for DeepSeek actions, "check" for ordinary checks.
 * @return array{allowed:bool,limit:int,remaining:int,retry_after:int,kind:string}
 */
function usage_limit_consume(string $kind = 'ai'): array
{
    $kind = $kind === 'check' ? 'check' : 'ai';
    $limit = $kind === 'check' ? setting_daily_check_limit() : setting_daily_ai_limit();
    $limit = max(0, $limit);
    // A signed-in admin pays for the key, so AI actions are not limited or counted.
    if ($limit === 0 || ($kind === 'ai' && admin_signed_in())) {
        return ['allowed' => true, 'limit' => 0, 'remaining' => 0, 'retry_after' => 0, 'kind' => $kind];
    }

    // If the counter cannot be read, ordinary checks still work but paid AI
    // calls stop: an unmetered AI action would have no spending limit.
    $unmetered = [
        'allowed' => $kind === 'check',
        'limit' => $limit,
        'remaining' => 0,
        'retry_after' => 60,
        'kind' => $kind,
        'unavailable' => true,
    ];
    $keys = usage_limit_keys();
    $file = usage_limit_path();
    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        error_log('aidetect: usage counter is not writable; AI actions are paused.');
        return $unmetered;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return $unmetered;
    }

    $raw = stream_get_contents($handle);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $today = date('Y-m-d');
    if (!is_array($data) || (string) ($data['date'] ?? '') !== $today || !is_array($data['users'] ?? null)) {
        $data = ['date' => $today, 'users' => []];
    }

    $used = 0;
    foreach ($keys as $key) {
        $counts = is_array($data['users'][$key] ?? null) ? $data['users'][$key] : [];
        $used = max($used, (int) ($counts[$kind] ?? 0));
    }

    $allowed = $used < $limit;
    if ($allowed) {
        foreach ($keys as $key) {
            if (!is_array($data['users'][$key] ?? null)) {
                $data['users'][$key] = [];
            }
            $data['users'][$key][$kind] = (int) ($data['users'][$key][$kind] ?? 0) + 1;
        }
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, $json);
            fflush($handle);
        }
    }

    flock($handle, LOCK_UN);
    fclose($handle);

    $usedAfter = $allowed ? $used + 1 : $used;
    return [
        'allowed' => $allowed,
        'limit' => $limit,
        'remaining' => max(0, $limit - $usedAfter),
        'retry_after' => usage_limit_retry_seconds(),
        'kind' => $kind,
    ];
}

function usage_limit_message(string $kind = 'ai', array $quota = []): string
{
    if (!empty($quota['unavailable'])) {
        return 'AI actions are paused because this server cannot record usage. Checking and editing still work.';
    }
    $kind = $kind === 'check' ? 'check' : 'ai';
    $limit = $kind === 'check' ? setting_daily_check_limit() : setting_daily_ai_limit();
    if ($limit === 0) {
        return '';
    }
    if ($kind === 'check') {
        $label = $limit === 1 ? 'check' : 'checks';
    } else {
        $label = $limit === 1 ? 'AI action' : 'AI actions';
    }
    return 'Daily free limit reached (' . $limit . ' ' . $label . ' per visitor). '
        . ($kind === 'check'
            ? 'AI actions are counted separately. Try again after midnight Perth.'
            : 'Checks are counted separately.');
}

/** Apply a 429 response for a rejected limit check. */
function usage_limit_apply_http(array $quota): void
{
    http_response_code(429);
    $retry = max(1, (int) ($quota['retry_after'] ?? 1));
    header('Retry-After: ' . $retry);
}
