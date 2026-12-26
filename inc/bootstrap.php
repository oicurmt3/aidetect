<?php
declare(strict_types=1);

/**
 * Shared helpers. Every page includes this file first.
 */

date_default_timezone_set('Australia/Perth');

$GLOBALS['app_config'] = require __DIR__ . '/config.php';

/** Read a configuration value. */
function cfg(string $key, mixed $default = null): mixed
{
    return $GLOBALS['app_config'][$key] ?? $default;
}

/**
 * Escape a value for HTML. Use this for every printed value.
 * ENT_SUBSTITUTE keeps invalid UTF-8 from blanking the page.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Escape for a JavaScript string literal (used in inline data only). */
function js(string $value): string
{
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?: '""';
}

/** Number of visible characters in UTF-8. */
function chars(string $text): int
{
    return mb_strlen($text, 'UTF-8');
}

/** Read a string from POST without trusting it. */
function post_string(string $key, int $max = 0): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }
    if ($max > 0) {
        $value = mb_substr($value, 0, $max, 'UTF-8');
    }
    return $value;
}

/** A GET value from a small whitelist, or a fallback. */
function get_one_of(string $key, array $allowed, string $fallback): string
{
    $value = $_GET[$key] ?? '';
    return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
}

/** Human-friendly word count. */
function word_count(string $text): int
{
    $trimmed = trim($text);
    if ($trimmed === '') {
        return 0;
    }
    return count(preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

/** A cache-busting URL for a file in assets/. */
function asset(string $path): string
{
    $file = dirname(__DIR__) . '/assets/' . $path;
    $version = is_file($file) ? (string) filemtime($file) : '1';
    return 'assets/' . $path . '?v=' . $version;
}

/** Start the admin session. Every page must use the same name and cookie settings. */
function admin_session_start(): void
{
    // Some hosts start a session before the app runs. Leave that session open:
    // the admin login may already be stored in it, and session_name() cannot
    // switch while it is active.
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('aidetect_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

/**
 * Whether this browser is signed in to the admin area.
 *
 * Visitors without an admin cookie never get a session. Call this before any
 * output. The session is closed at once, so a slow rewrite does not block the
 * admin's other tabs.
 */
function admin_signed_in(): bool
{
    static $signedIn = null;
    if ($signedIn !== null) {
        return $signedIn;
    }
    // The host may already have opened the session that holds the admin login.
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $id = $_COOKIE['aidetect_admin'] ?? '';
        if (!is_string($id) || preg_match('~^[A-Za-z0-9,-]{22,256}$~', $id) !== 1) {
            return $signedIn = false;
        }
        session_cache_limiter(''); // Keep the page's own cache headers.
        admin_session_start();
    }
    $signedIn = !empty($_SESSION['admin']);
    session_write_close();
    return $signedIn;
}

/** The shared header. Pages pass a title and a current nav key. */
function render_head(string $title, string $current = ''): void
{
    $appName = (string) cfg('app_name', 'AI Writing Detector');
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="theme-color" content="#a8480b">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="<?= e($appName) ?>">
<title><?= e($title) ?> · <?= e($appName) ?></title>
<meta name="description" content="Paste text and see which signs of AI writing from Wikipedia’s field guide appear in it. Plain PHP, nothing stored.">
<link rel="manifest" href="manifest.json">
<link rel="icon" href="<?= e(asset('favicon.svg')) ?>" type="image/svg+xml">
<link rel="apple-touch-icon" href="<?= e(asset('icon-192.png')) ?>">
<link rel="stylesheet" href="<?= e(asset('style.css')) ?>">
</head>
<body class="page-<?= e($current !== '' ? $current : 'home') ?>">
<a class="skip" href="#main">Skip to content</a>
<header class="site-head">
    <div class="wrap head-inner">
        <a class="brand" href="./">
            <span class="brand-mark" aria-hidden="true">¶</span>
            <span class="brand-text"><?= e($appName) ?></span>
        </a>
        <nav class="site-nav" aria-label="Main">
            <a href="./"<?= $current === 'detector' ? ' aria-current="page"' : '' ?>>Detector</a>
            <a href="rules.php"<?= $current === 'rules' ? ' aria-current="page"' : '' ?>>All the rules</a>
            <a href="about.php"<?= $current === 'about' ? ' aria-current="page"' : '' ?>>About</a>
            <a href="admin.php"<?= $current === 'admin' ? ' aria-current="page"' : '' ?>>Admin</a>
        </nav>
    </div>
</header>
<main id="main" class="wrap">
<?php
}

/** The shared footer, with the attribution the licence requires. */
function render_foot(): void
{
    ?>
</main>
<footer class="site-foot">
    <div class="wrap foot-inner">
        <p>
            Based on
            <a href="<?= e((string) cfg('guide_url')) ?>" rel="noopener"><?= e((string) cfg('guide_title')) ?></a>
            by Wikipedia contributors (CC BY-SA 4.0), a 100-phrase frequency
            study, a 15-word frequency list, a 32-phrase filler/buzzword list,
            a curated AI lexicon, and Simon Hoiberg’s AI Slop list (MIT).
            Text-provenance signals follow
            <a href="https://github.com/wiltodelta/remove-ai-watermarks" rel="noopener">remove-ai-watermarks</a>
            (Apache 2.0), with the Layer A Unicode catalogue from
            <a href="https://github.com/guillaumemeyer/watermarks-remover" rel="noopener">watermarks-remover</a>.
            Related:
            <a href="https://en.wikipedia.org/wiki/User:Guy_Macon/AI_Slop_Detection" rel="noopener">AI slop detection</a>.
            This tool is not affiliated with Wikipedia. Nothing you paste is stored.
            No account, no database, no tracking.
        </p>
    </div>
</footer>
<script src="<?= e(asset('app.js')) ?>" defer></script>
</body>
</html>
<?php
}
