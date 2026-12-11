<?php
declare(strict_types=1);

/**
 * Export/import helpers for the admin area.
 *
 * The file contains detection settings only: sensitivity, rule overrides,
 * custom rules and AI improvements. It never contains API keys or the admin
 * password, and it never contains submitted text.
 */

function admin_export_payload(): array
{
    return [
        'format' => 'aidetect-settings',
        'version' => 1,
        'exported_at' => gmdate('c'),
        'settings' => load_settings(),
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
