<?php
declare(strict_types=1);

/**
 * App configuration.
 *
 * There is no database: every check is done from the pasted text and
 * nothing is stored. The only settings are the app's name and the
 * limits that stop someone pasting an entire book into the form.
 */

$envValues = [];
$home = getenv('USERPROFILE') ?: getenv('HOME');
$envFile = $home ? $home . '/.dsh/.env' : '';
if ($envFile !== '' && is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('~^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.+?)\s*$~', $line, $m)) {
            $envValues[$m[1]] = trim($m[2], " \t\"'");
        }
    }
}

$deepseekKey = trim((string) (getenv('DEEPSEEK_API_KEY') ?: ($envValues['DEEPSEEK_API_KEY'] ?? '')));
$adminPassword = trim((string) (getenv('ADMIN_PASSWORD') ?: ($envValues['ADMIN_PASSWORD'] ?? '')));

$config = [
    'app_name'    => 'AI Writing Detector',
    'app_tagline' => 'Checked against every sign in Wikipedia’s “Signs of AI writing” field guide.',
    'timezone'    => 'Australia/Perth',
    'rulebook_version' => '2.0.0',

    // Longest input we will analyse, in characters and words.
    'max_chars'   => 60000,
    'max_words'   => 12000,

    // DeepSeek rewrite. The key is read server-side and never printed.
    'deepseek'    => [
        'api_key'  => $deepseekKey,
        'endpoint' => 'https://api.deepseek.com/chat/completions',
        'model'    => 'deepseek-chat',
        'timeout'  => 60,
        'max_chars' => 6000,
        // Portable Mozilla CA bundle; PHP on Windows often has none.
        'ca_bundle' => __DIR__ . '/cacert.pem',
    ],

    // Admin login. Empty disables the admin area.
    'admin'      => [
        'password' => $adminPassword,
    ],

    // Where the guide lives. Used for attribution links.
    'guide_url'   => 'https://en.wikipedia.org/wiki/Wikipedia:Signs_of_AI_writing',
    'guide_title' => 'Wikipedia:Signs of AI writing',
];

$local = __DIR__ . '/config.local.php';
if (is_file($local)) {
    $override = require $local;
    if (is_array($override)) {
        $config = array_replace_recursive($config, $override);
    }
}

return $config;
