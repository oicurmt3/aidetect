<?php
declare(strict_types=1);

/**
 * Small JSON settings store for the admin area.
 *
 * It stores only rule overrides, custom rules, the sensitivity value, the
 * simplifier strictness values and the share prompt.
 * It never stores submitted text. The data folder is denied by .htaccess.
 */

function settings_path(): string
{
    return dirname(__DIR__) . '/data/settings.json';
}

/** Default prompt used by the external-AI share buttons. */
function default_share_prompt(): string
{
    return 'Rewrite the text below to make it more human-like and less AI-like, and make it flow better, using the anti-AI principles according to https://en.wikipedia.org/wiki/Wikipedia:Signs_of_AI_writing and https://en.wikipedia.org/wiki/User:Guy_Macon/AI_Slop_Detection. At the end, ask me: "Would you like me to 1. expand this, or 2. shorten this?"';
}

/** Normalise a stored or posted share prompt. */
function clean_share_prompt(mixed $value): string
{
    $prompt = is_string($value) ? trim($value) : '';
    if ($prompt === '') {
        $prompt = default_share_prompt();
    }
    return mb_substr($prompt, 0, 2000, 'UTF-8');
}

function settings_defaults(): array
{
    return [
        'sensitivity' => 50,
        'simplify_adjectives' => 50,
        'simplify_verbs' => 50,
        'daily_ai_limit' => 10,
        'daily_check_limit' => 100,
        'word_patterns' => true,
        'share_prompt' => default_share_prompt(),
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
    $settings['simplify_adjectives'] = max(0, min(100, (int) ($settings['simplify_adjectives'] ?? 50)));
    $settings['simplify_verbs'] = max(0, min(100, (int) ($settings['simplify_verbs'] ?? 50)));
    $settings['daily_ai_limit'] = max(0, min(1000, (int) ($settings['daily_ai_limit'] ?? 10)));
    $settings['daily_check_limit'] = max(0, min(10000, (int) ($settings['daily_check_limit'] ?? 100)));
    $settings['share_prompt'] = clean_share_prompt($settings['share_prompt'] ?? '');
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
    $settings['simplify_adjectives'] = max(0, min(100, (int) ($settings['simplify_adjectives'] ?? 50)));
    $settings['simplify_verbs'] = max(0, min(100, (int) ($settings['simplify_verbs'] ?? 50)));
    $settings['daily_ai_limit'] = max(0, min(1000, (int) ($settings['daily_ai_limit'] ?? 10)));
    $settings['daily_check_limit'] = max(0, min(10000, (int) ($settings['daily_check_limit'] ?? 100)));
    $settings['share_prompt'] = clean_share_prompt($settings['share_prompt'] ?? '');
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

/** How aggressively the simplifier removes adjectives/adverbs, 0–100. */
function setting_simplify_adjectives(): int
{
    return max(0, min(100, (int) (load_settings()['simplify_adjectives'] ?? 50)));
}

/** How aggressively the simplifier rewrites verbs, 0–100. */
function setting_simplify_verbs(): int
{
    return max(0, min(100, (int) (load_settings()['simplify_verbs'] ?? 50)));
}

/** Whether the word-pattern check is part of the article score. */
function setting_word_patterns(): bool
{
    return (bool) (load_settings()['word_patterns'] ?? true);
}

/** Daily DeepSeek action limit per visitor; 0 means unlimited. */
function setting_daily_ai_limit(): int
{
    return max(0, min(1000, (int) (load_settings()['daily_ai_limit'] ?? 10)));
}

/** Daily non-AI check limit per visitor; 0 means unlimited. */
function setting_daily_check_limit(): int
{
    return max(0, min(10000, (int) (load_settings()['daily_check_limit'] ?? 100)));
}

/** Prompt copied and prefilled by the external-AI share controls. */
function setting_share_prompt(): string
{
    return clean_share_prompt(load_settings()['share_prompt'] ?? '');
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

/** Human-readable count for the AI coach: word lists are not one-pattern-per-word. */
function rule_effective_label(array $rule, array $patterns): string
{
    $check = (string) ($rule['check'] ?? '');
    if ($check === 'word_frequency' && function_exists('ai_words')) {
        return count(ai_words()) . ' words / ' . count($patterns) . ' patterns';
    }
    if ($check === 'filler_list' && function_exists('ai_fillers')) {
        $group = (string) ($rule['group'] ?? '');
        $items = array_filter(ai_fillers(), static fn (array $row): bool => (string) ($row['group'] ?? '') === $group);
        return count($items) . ' phrases / ' . count($patterns) . ' patterns';
    }
    if ($check === 'phrase_list' && function_exists('ai_phrases')) {
        $tier = (int) ($rule['tier'] ?? 0);
        $items = array_filter(ai_phrases(), static fn (array $row): bool => (int) ($row['tier'] ?? 0) === $tier);
        return count($items) . ' phrases / ' . count($patterns) . ' patterns';
    }
    if ($patterns === []) {
        return 'structural check';
    }
    return count($patterns) . ' current pattern(s)';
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

/**
 * The patterns a rule actually matches, including data-driven lists.
 *
 * Several rules keep their patterns in ai_words(), ai_fillers() and friends
 * rather than in a 'patterns' key. The admin's AI coach should see those
 * patterns instead of claiming the rule has none.
 */
function rule_effective_patterns(array $rule): array
{
    $patterns = array_values(array_filter((array) ($rule['patterns'] ?? []), 'is_string'));
    $check = (string) ($rule['check'] ?? '');

    if ($check === 'word_frequency' && function_exists('ai_words')) {
        foreach (ai_words() as $item) {
            $patterns = array_merge($patterns, (array) ($item['patterns'] ?? []));
        }
    } elseif ($check === 'filler_list' && function_exists('ai_fillers')) {
        $group = (string) ($rule['group'] ?? '');
        foreach (ai_fillers() as $item) {
            if ((string) ($item['group'] ?? '') === $group) {
                $patterns = array_merge($patterns, (array) ($item['patterns'] ?? []));
            }
        }
    } elseif ($check === 'phrase_list' && function_exists('ai_phrases')) {
        $tier = (int) ($rule['tier'] ?? 0);
        foreach (ai_phrases() as $item) {
            if ((int) ($item['tier'] ?? 0) === $tier && function_exists('phrase_pattern_flexible')) {
                $patterns[] = phrase_pattern_flexible((string) ($item['phrase'] ?? ''));
            }
        }
    } elseif ($check === 'lexicon_words' && function_exists('ai_lexicon')) {
        foreach ((ai_lexicon()['words'] ?? []) as $item) {
            if (!empty($item['re'])) {
                $patterns[] = (string) $item['re'];
            }
        }
    } elseif ($check === 'lexicon_phrases' && function_exists('ai_lexicon')) {
        foreach ((ai_lexicon()['phrases'] ?? []) as $item) {
            if (is_string($item) && function_exists('phrase_pattern')) {
                $patterns[] = phrase_pattern($item);
            } elseif (is_array($item) && !empty($item['re'])) {
                $patterns[] = (string) $item['re'];
            }
        }
    } elseif ($check === 'ai_specificity' && function_exists('ai_lexicon')) {
        foreach ((ai_lexicon()['specificity'] ?? []) as $item) {
            if (!empty($item['re'])) {
                $patterns[] = (string) $item['re'];
            }
        }
    }

    return array_values(array_unique(array_filter(
        $patterns,
        static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
    )));
}
