<?php
declare(strict_types=1);

/**
 * Export/import helpers for the admin area.
 *
 * The file contains detection settings only: sensitivity, simplifier
 * strictness, rule overrides, custom rules and AI improvements. It never contains API keys or the admin
 * password, and it never contains submitted text.
 */

function admin_export_payload(): array
{
    return [
        'format' => 'aidetect-settings',
        'version' => 1,
        'exported_at' => gmdate('c'),
        'rulebook_version' => (string) cfg('rulebook_version', '2.0.0'),
        'settings' => load_settings(),
        'rulebook_snapshot' => admin_rulebook_snapshot(),
    ];
}

/**
 * A complete, read-only snapshot of the effective rulebook.
 *
 * Unlike settings.rules (which stores only overrides), this includes every
 * built-in and custom rule with its current enabled state, weight, guidance,
 * native patterns and AI-added patterns. Import ignores it and applies only
 * settings/custom rules, because built-in definitions live in the code.
 */
function admin_rulebook_snapshot(): array
{
    if (!function_exists('rule_effective_patterns')) {
        require_once __DIR__ . '/settings.php';
    }

    $book = require __DIR__ . '/rules.php';
    $settings = load_settings();
    $overrides = is_array($settings['rules'] ?? null) ? $settings['rules'] : [];
    $aiRules = is_array($settings['ai_rules'] ?? null) ? $settings['ai_rules'] : [];
    $customs = is_array($settings['custom_rules'] ?? null) ? $settings['custom_rules'] : [];

    $rules = [];
    foreach ($book['rules'] as $rule) {
        $id = (string) $rule['id'];
        $override = is_array($overrides[$id] ?? null) ? $overrides[$id] : [];
        $ai = is_array($aiRules[$id] ?? null) ? $aiRules[$id] : [];

        $weight = isset($override['weight'])
            ? (int) $override['weight']
            : (isset($ai['weight']) ? (int) $ai['weight'] : (int) $rule['weight']);

        $aiPatterns = array_values(array_filter(
            (array) ($ai['patterns'] ?? []),
            static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
        ));

        $rules[] = [
            'id' => $id,
            'title' => (string) $rule['title'],
            'category' => (string) $rule['category'],
            'enabled' => !isset($override['enabled']) || (bool) $override['enabled'],
            'weight' => max(-10, min(10, $weight)),
            'modes' => array_values((array) ($rule['modes'] ?? [])),
            'summary' => (string) ($ai['summary'] ?? $rule['summary']),
            'advice' => (string) ($ai['advice'] ?? $rule['advice']),
            'source' => (string) ($rule['source'] ?? ''),
            'check' => (string) ($rule['check'] ?? 'patterns'),
            'patterns' => rule_effective_patterns($rule),
            'ai_patterns' => $aiPatterns,
            'examples' => array_values((array) ($rule['examples'] ?? [])),
            'custom' => false,
        ];
    }

    $used = [];
    foreach ($customs as $custom) {
        if (!is_array($custom)) {
            continue;
        }
        $id = (string) ($custom['id'] ?? '');
        if ($id === '' || isset($used[$id])) {
            continue;
        }
        $used[$id] = true;
        $ai = is_array($aiRules[$id] ?? null) ? $aiRules[$id] : [];
        $patterns = array_values(array_filter(
            (array) ($custom['patterns'] ?? []),
            static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
        ));
        $aiPatterns = array_values(array_filter(
            (array) ($ai['patterns'] ?? []),
            static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
        ));
        $rules[] = [
            'id' => $id,
            'title' => (string) ($custom['title'] ?? 'Custom rule'),
            'category' => (string) ($custom['category'] ?? 'language'),
            'enabled' => !isset($custom['enabled']) || (bool) $custom['enabled'],
            'weight' => max(1, min(10, (int) ($ai['weight'] ?? $custom['weight'] ?? 5))),
            'modes' => array_values((array) ($custom['modes'] ?? [])),
            'summary' => (string) ($ai['summary'] ?? $custom['summary'] ?? ''),
            'advice' => (string) ($ai['advice'] ?? $custom['advice'] ?? ''),
            'source' => 'Admin custom rule',
            'check' => 'patterns',
            'patterns' => array_values(array_unique($patterns)),
            'ai_patterns' => array_values(array_unique($aiPatterns)),
            'examples' => array_values((array) ($custom['examples'] ?? [])),
            'custom' => true,
        ];
    }

    return [
        'generated_at' => gmdate('c'),
        'rule_count' => count($rules),
        'rules' => $rules,
    ];
}

/**
 * Validate an imported settings document.
 *
 * @return array|string The clean settings array, or an error message.
 */
function admin_validate_import_settings(array $input, array $baseRules, array $categories): array|string
{
    if (isset($input['format']) && $input['format'] !== 'aidetect-settings') {
        return 'This is not an AI Writing Detector settings file.';
    }
    if (isset($input['version']) && (int) $input['version'] > 1) {
        return 'That settings file was made by a newer version of the app.';
    }

    $raw = $input['settings'] ?? $input;
    if (!is_array($raw)) {
        return 'The settings file has no settings object.';
    }

    $baseIds = [];
    foreach ($baseRules as $rule) {
        $baseIds[(string) $rule['id']] = true;
    }

    $out = [
        'sensitivity' => max(0, min(100, (int) ($raw['sensitivity'] ?? 50))),
        'simplify_adjectives' => max(0, min(100, (int) ($raw['simplify_adjectives'] ?? 50))),
        'simplify_verbs' => max(0, min(100, (int) ($raw['simplify_verbs'] ?? 50))),
        'daily_ai_limit' => max(0, min(1000, (int) ($raw['daily_ai_limit'] ?? 10))),
        'daily_check_limit' => max(0, min(10000, (int) ($raw['daily_check_limit'] ?? 100))),
        'word_patterns' => (bool) ($raw['word_patterns'] ?? true),
        'share_prompt' => function_exists('clean_share_prompt')
            ? clean_share_prompt($raw['share_prompt'] ?? '')
            : '',
        'rules' => [],
        'custom_rules' => [],
        'ai_rules' => [],
    ];

    $rules = $raw['rules'] ?? [];
    if (!is_array($rules)) {
        return 'The rule overrides are not an array.';
    }
    foreach ($rules as $id => $override) {
        $id = (string) $id;
        if (!isset($baseIds[$id]) || !is_array($override)) {
            continue;
        }
        $out['rules'][$id] = [
            'enabled' => !isset($override['enabled']) || (bool) $override['enabled'],
            'weight' => max(-10, min(10, (int) ($override['weight'] ?? 0))),
        ];
    }

    $customs = $raw['custom_rules'] ?? [];
    if (!is_array($customs)) {
        return 'The custom rules are not an array.';
    }
    $usedIds = $baseIds;
    foreach (array_slice(array_values($customs), 0, 300) as $custom) {
        if (!is_array($custom)) {
            continue;
        }
        $title = trim((string) ($custom['title'] ?? ''));
        if ($title === '') {
            continue;
        }
        $category = (string) ($custom['category'] ?? 'language');
        if (!isset($categories[$category]) || $category === 'human') {
            $category = 'language';
        }

        $patterns = [];
        foreach (array_slice((array) ($custom['patterns'] ?? []), 0, 50) as $pattern) {
            if (is_string($pattern) && trim($pattern) !== '' && @preg_match($pattern, '') !== false) {
                $patterns[] = $pattern;
            }
        }
        $patterns = array_values(array_unique($patterns));
        if ($patterns === []) {
            continue;
        }

        $id = (string) ($custom['id'] ?? '');
        if (!preg_match('~^custom_[A-Za-z0-9_-]{1,80}$~', $id) || isset($usedIds[$id])) {
            do {
                $id = 'custom_imported_' . substr(bin2hex(random_bytes(5)), 0, 10);
            } while (isset($usedIds[$id]));
        }
        $usedIds[$id] = true;

        $modes = array_values(array_filter(
            (array) ($custom['modes'] ?? ['article', 'comment', 'summary']),
            static fn ($m): bool => in_array($m, ['article', 'comment', 'summary'], true)
        ));
        if ($modes === []) {
            $modes = ['article'];
        }

        $out['custom_rules'][] = [
            'id' => $id,
            'enabled' => !isset($custom['enabled']) || (bool) $custom['enabled'],
            'title' => mb_substr($title, 0, 120, 'UTF-8'),
            'category' => $category,
            'weight' => max(1, min(10, (int) ($custom['weight'] ?? 5))),
            'modes' => array_values(array_unique($modes)),
            'summary' => mb_substr(trim((string) ($custom['summary'] ?? 'A custom detection rule.')), 0, 400, 'UTF-8'),
            'advice' => mb_substr(trim((string) ($custom['advice'] ?? 'Rewrite the matched phrase plainly.')), 0, 400, 'UTF-8'),
            'patterns' => $patterns,
            'examples' => array_slice(array_values(array_filter((array) ($custom['examples'] ?? []), 'is_string')), 0, 8),
        ];
    }

    $aiRules = $raw['ai_rules'] ?? [];
    if (!is_array($aiRules)) {
        return 'The AI improvements are not an array.';
    }
    foreach ($aiRules as $id => $ai) {
        $id = (string) $id;
        if (!isset($usedIds[$id]) || !is_array($ai)) {
            continue;
        }
        $patterns = [];
        foreach (array_slice((array) ($ai['patterns'] ?? []), 0, 50) as $pattern) {
            if (is_string($pattern) && trim($pattern) !== '' && @preg_match($pattern, '') !== false) {
                $patterns[] = $pattern;
            }
        }
        $patterns = array_values(array_unique($patterns));
        if ($patterns === []) {
            continue;
        }
        $out['ai_rules'][$id] = [
            'summary' => mb_substr(trim((string) ($ai['summary'] ?? '')), 0, 400, 'UTF-8'),
            'advice' => mb_substr(trim((string) ($ai['advice'] ?? '')), 0, 400, 'UTF-8'),
            'patterns' => $patterns,
            'weight' => max(1, min(10, (int) ($ai['weight'] ?? 5))),
            'updated_at' => mb_substr((string) ($ai['updated_at'] ?? ''), 0, 40, 'UTF-8'),
        ];
    }

    return $out;
}
