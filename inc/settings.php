<?php
declare(strict_types=1);

/**
 * Small JSON settings store for the admin area.
 *
 * It stores only rule overrides, custom rules and the sensitivity value.
 * It never stores submitted text. The data folder is denied by .htaccess.
 */

function settings_path(): string
{
    return dirname(__DIR__) . '/data/settings.json';
}

function settings_defaults(): array
{
    return [
        'sensitivity' => 50,
        'rules' => [],
        'custom_rules' => [],
        'ai_rules' => [],
    ];
}

function load_settings(): array
{
    if (isset($GLOBALS['__settings_cache']) && is_array($GLOBALS['__settings_cache'])) {
        return $GLOBALS['__settings_cache'];
    }

    $defaults = settings_defaults();
    $file = settings_path();
    if (!is_file($file)) {
        $GLOBALS['__settings_cache'] = $defaults;
        return $defaults;
    }

    $raw = file_get_contents($file);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($decoded)) {
        $GLOBALS['__settings_cache'] = $defaults;
        return $defaults;
    }

    $settings = array_replace_recursive($defaults, $decoded);
    $settings['sensitivity'] = max(0, min(100, (int) $settings['sensitivity']));
    if (!is_array($settings['rules'])) {
        $settings['rules'] = [];
    }
    if (!is_array($settings['custom_rules'])) {
        $settings['custom_rules'] = [];
    }
    if (!is_array($settings['ai_rules'])) {
        $settings['ai_rules'] = [];
    }
    $GLOBALS['__settings_cache'] = $settings;
    return $settings;
}

function save_settings(array $settings): bool
{
    $file = settings_path();
    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        return false;
    }

    $settings = array_replace_recursive(settings_defaults(), $settings);
    $settings['sensitivity'] = max(0, min(100, (int) $settings['sensitivity']));
    $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($json)) {
        return false;
    }

    $tmp = $file . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    if (!rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    @chmod($file, 0644);

    // Replace the request cache so the admin page sees the new values.
    $GLOBALS['__settings_cache'] = $settings;
    return true;
}

/** Current sensitivity, 0–100. 50 is the default curve. */
function setting_sensitivity(): int
{
    return (int) (load_settings()['sensitivity'] ?? 50);
}

/** Merge admin rule overrides and custom rules into the base rulebook. */
function apply_rulebook_settings(array $book): array
{
    $settings = load_settings();
    $overrides = is_array($settings['rules'] ?? null) ? $settings['rules'] : [];

    foreach ($book['rules'] as $index => $rule) {
        $override = $overrides[$rule['id']] ?? null;
        if (!is_array($override)) {
            continue;
        }
        if (array_key_exists('enabled', $override) && !$override['enabled']) {
            unset($book['rules'][$index]);
            continue;
        }
        if (isset($override['weight'])) {
            $book['rules'][$index]['weight'] = max(-10, min(10, (int) $override['weight']));
        }
    }
    $book['rules'] = array_values($book['rules']);

    foreach (($settings['custom_rules'] ?? []) as $custom) {
        if (empty($custom['enabled'])) {
            continue;
        }
        $rule = custom_rule_to_rule($custom);
        if ($rule !== null) {
            $book['rules'][] = $rule;
        }
    }

    // AI improvements are merged last, so they can improve built-ins and
    // custom rules with extra patterns or clearer guidance.
    $aiRules = is_array($settings['ai_rules'] ?? null) ? $settings['ai_rules'] : [];
    foreach ($book['rules'] as $index => $rule) {
        $ai = $aiRules[$rule['id']] ?? null;
        if (!is_array($ai)) {
            continue;
        }
        if (!empty($ai['summary'])) {
            $book['rules'][$index]['summary'] = (string) $ai['summary'];
        }
        if (!empty($ai['advice'])) {
            $book['rules'][$index]['advice'] = (string) $ai['advice'];
        }
        $patterns = array_values(array_filter(
            (array) ($ai['patterns'] ?? []),
            static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
        ));
        if ($patterns !== []) {
            // Kept separately: the engine runs these for every rule, including
            // rules whose native detector does not use the patterns array.
            $book['rules'][$index]['ai_patterns'] = array_values(array_unique($patterns));
        }
        $adminWeight = $overrides[$rule['id']]['weight'] ?? null;
        if ($adminWeight === null && isset($ai['weight'])) {
            $book['rules'][$index]['weight'] = max(-10, min(10, (int) $ai['weight']));
        }
        $book['rules'][$index]['ai_improved'] = true;
    }

    return $book;
}

/** Turn a stored custom rule into the engine's rule shape. */
function custom_rule_to_rule(array $custom): ?array
{
    $patterns = array_values(array_filter(
        (array) ($custom['patterns'] ?? []),
        static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
    ));
    if ($patterns === []) {
        return null;
    }
    $category = (string) ($custom['category'] ?? 'language');
    $book = rulebook_base_categories();
    if (!isset($book[$category])) {
        $category = 'language';
    }

    $modes = array_values(array_filter((array) ($custom['modes'] ?? ['article', 'comment', 'summary']), static fn ($m): bool => in_array($m, ['article', 'comment', 'summary'], true)));
    if ($modes === []) {
        $modes = ['article'];
    }

    return [
        'id' => (string) ($custom['id'] ?? 'custom_rule'),
        'category' => $category,
        'title' => (string) ($custom['title'] ?? 'Custom rule'),
        'summary' => (string) ($custom['summary'] ?? 'A custom detection rule.'),
        'advice' => (string) ($custom['advice'] ?? 'Rewrite the matched phrase plainly.'),
        'weight' => max(1, min(10, (int) ($custom['weight'] ?? 5))),
        'modes' => $modes,
        'source' => 'Admin custom rule',
        'examples' => array_slice(array_values(array_filter((array) ($custom['examples'] ?? []), 'is_string')), 0, 4),
        'patterns' => $patterns,
        'custom' => true,
    ];
}

/** Category list without loading settings (avoids a recursion loop). */
function rulebook_base_categories(): array
{
    static $categories = null;
    if ($categories !== null) {
        return $categories;
    }
    $book = require __DIR__ . '/rules.php';
    $categories = $book['categories'];
    return $categories;
}
