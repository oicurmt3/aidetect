<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/detector.php';
require __DIR__ . '/inc/settings.php';
require __DIR__ . '/inc/deepseek.php';
require __DIR__ . '/inc/render.php';
require __DIR__ . '/inc/admin_import.php';

session_name('aidetect_admin');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
]);
session_start();

$password = (string) (cfg('admin')['password'] ?? '');
$adminConfigured = $password !== '';
$isAdmin = !empty($_SESSION['admin']);
$csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(24));

$error = '';
$notice = '';
$draft = null;
$aiError = '';
$settings = load_settings();
$baseBook = require __DIR__ . '/inc/rules.php';
$baseRules = $baseBook['rules'];
$categories = $baseBook['categories'];
$customRules = is_array($settings['custom_rules'] ?? null) ? $settings['custom_rules'] : [];
$aiRuleId = $_SERVER['REQUEST_METHOD'] === 'POST' ? post_string('rule_id') : '';
if ($aiRuleId === '') {
    $aiRuleId = trim((string) ($_GET['rule'] ?? ''));
}
$aiRule = $aiRuleId !== '' ? admin_rule_by_id($aiRuleId) : null;
if ($aiRuleId !== '' && $aiRule === null) {
    $aiError = 'That rule was not found.';
}
$aiDraft = ($aiRuleId !== '' && isset($_SESSION['ai_drafts'][$aiRuleId]) && is_array($_SESSION['ai_drafts'][$aiRuleId]))
    ? $_SESSION['ai_drafts'][$aiRuleId]
    : null;
$importPreview = isset($_SESSION['settings_import']) && is_array($_SESSION['settings_import']) ? $_SESSION['settings_import'] : null;
$importMeta = isset($_SESSION['settings_import_meta']) && is_array($_SESSION['settings_import_meta']) ? $_SESSION['settings_import_meta'] : [];

if (($_GET['logout'] ?? '') === '1') {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'login') {
    $submitted = post_string('password');
    if (!$adminConfigured) {
        $error = 'No admin password is configured. Add ADMIN_PASSWORD or admin.password in inc/config.local.php.';
    } elseif (hash_equals($password, $submitted)) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        header('Location: admin.php');
        exit;
    } else {
        sleep(1);
        $error = 'That password did not match.';
    }
}

$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? post_string('action', 30) : '';
$csrfOk = isset($_POST['csrf']) && is_string($_POST['csrf']) && hash_equals($csrf, $_POST['csrf']);

if ($isAdmin && $_SERVER['REQUEST_METHOD'] === 'POST' && $action !== 'login') {
    if (!$csrfOk) {
        $error = 'The form expired. Reload the page and try again.';
    } else {
        if ($action === 'save_settings') {
            $settings['sensitivity'] = max(0, min(100, (int) post_string('sensitivity')));
            if (save_settings($settings)) {
                header('Location: admin.php?tab=settings&saved=1');
                exit;
            }
            $error = 'Could not write data/settings.json. Check that the data folder is writable.';
        } elseif ($action === 'save_simplify_settings') {
            $settings['simplify_adjectives'] = max(0, min(100, (int) post_string('simplify_adjectives')));
            $settings['simplify_verbs'] = max(0, min(100, (int) post_string('simplify_verbs')));
            if (save_settings($settings)) {
                header('Location: admin.php?tab=settings&saved=1');
                exit;
            }
            $error = 'Could not write data/settings.json. Check that the data folder is writable.';
        } elseif ($action === 'save_limits') {
            $settings['daily_check_limit'] = max(0, min(10000, (int) post_string('daily_check_limit')));
            $settings['daily_ai_limit'] = max(0, min(1000, (int) post_string('daily_ai_limit')));
            if (save_settings($settings)) {
                header('Location: admin.php?tab=settings&saved=1');
                exit;
            }
            $error = 'Could not write data/settings.json. Check that the data folder is writable.';
        } elseif ($action === 'save_share_prompt') {
            $sharePrompt = trim(post_string('share_prompt', 2000));
            if ($sharePrompt === '') {
                $error = 'The share prompt cannot be empty.';
            } else {
                $settings['share_prompt'] = $sharePrompt;
                if (save_settings($settings)) {
                    header('Location: admin.php?tab=settings&saved=1');
                    exit;
                }
                $error = 'Could not write data/settings.json. Check that the data folder is writable.';
            }
        } elseif ($action === 'export_settings') {
            $json = json_encode(admin_export_payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                $error = 'Could not build the export file.';
            } else {
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="aidetect-settings-' . gmdate('Ymd-His') . '.json"');
                header('X-Content-Type-Options: nosniff');
                echo $json;
                exit;
            }
        } elseif ($action === 'preview_import') {
            $file = $_FILES['import'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $error = 'Choose a valid JSON settings file.';
            } elseif (($file['size'] ?? 0) > 2 * 1024 * 1024) {
                $error = 'That file is larger than 2 MB.';
            } elseif (!is_uploaded_file((string) $file['tmp_name'])) {
                $error = 'The upload could not be read.';
            } else {
                $raw = file_get_contents((string) $file['tmp_name']);
                $input = is_string($raw) ? json_decode($raw, true, 32) : null;
                if (!is_array($input)) {
                    $error = 'That file is not valid JSON.';
                } else {
                    $clean = admin_validate_import_settings($input, $baseRules, $categories);
                    if (is_string($clean)) {
                        $error = $clean;
                    } else {
                        $_SESSION['settings_import'] = $clean;
                        $_SESSION['settings_import_meta'] = [
                            'exported_at' => (string) ($input['exported_at'] ?? ''),
                            'imported_at' => gmdate('c'),
                            'snapshot_rules' => count((array) ($input['rulebook_snapshot']['rules'] ?? [])),
                        ];
                        header('Location: admin.php?tab=backup&preview=1');
                        exit;
                    }
                }
            }
        } elseif ($action === 'apply_import') {
            $import = $_SESSION['settings_import'] ?? null;
            if (!is_array($import)) {
                $error = 'The import preview expired. Upload the file again.';
            } else {
                $mode = post_string('mode') === 'merge' ? 'merge' : 'replace';
                if ($mode === 'merge') {
                    $current = load_settings();
                    $merged = $current;
                    $merged['rules'] = array_replace((array) ($current['rules'] ?? []), (array) ($import['rules'] ?? []));

                    $byId = [];
                    foreach ((array) ($current['custom_rules'] ?? []) as $custom) {
                        if (isset($custom['id'])) {
                            $byId[(string) $custom['id']] = $custom;
                        }
                    }
                    foreach ((array) ($import['custom_rules'] ?? []) as $custom) {
                        if (isset($custom['id'])) {
                            $byId[(string) $custom['id']] = $custom;
                        }
                    }
                    $merged['custom_rules'] = array_values($byId);
                    $merged['ai_rules'] = array_replace((array) ($current['ai_rules'] ?? []), (array) ($import['ai_rules'] ?? []));
                    $import = $merged;
                }
                if (save_settings($import)) {
                    unset($_SESSION['settings_import'], $_SESSION['settings_import_meta']);
                    header('Location: admin.php?tab=backup&saved=1');
                    exit;
                }
                $error = 'Could not write the imported settings. Check that data/settings.json is writable.';
            }
        } elseif ($action === 'cancel_import') {
            unset($_SESSION['settings_import'], $_SESSION['settings_import_meta']);
            header('Location: admin.php?tab=backup');
            exit;
        } elseif ($action === 'reset_rules') {
            $settings['rules'] = [];
            if (save_settings($settings)) {
                header('Location: admin.php?tab=rules&saved=1');
                exit;
            }
            $error = 'Could not write settings.';
        } elseif ($action === 'save_rules') {
            $overrides = [];
            foreach ($baseRules as $rule) {
                $id = (string) $rule['id'];
                $enabled = isset($_POST['enabled'][$id]);
                $weight = isset($_POST['weight'][$id]) ? (int) $_POST['weight'][$id] : (int) $rule['weight'];
                $weight = max(-10, min(10, $weight));
                if (!$enabled || $weight !== (int) $rule['weight']) {
                    $overrides[$id] = ['enabled' => $enabled, 'weight' => $weight];
                }
            }
            $settings['rules'] = $overrides;
            if (save_settings($settings)) {
                header('Location: admin.php?tab=rules&saved=1');
                exit;
            }
            $error = 'Could not write settings.';
        } elseif ($action === 'add_custom' || $action === 'ai_save') {
            $custom = admin_custom_from_post();
            if (is_string($custom)) {
                $error = $custom;
            } else {
                $custom['id'] = 'custom_' . admin_slug((string) $custom['title']) . '_' . substr(bin2hex(random_bytes(4)), 0, 6);
                $custom['enabled'] = true;
                $customRules[] = $custom;
                $settings['custom_rules'] = $customRules;
                if (save_settings($settings)) {
                    unset($_SESSION['admin_draft']);
                    header('Location: admin.php?tab=custom&saved=1');
                    exit;
                }
                $error = 'Could not write the custom rule.';
            }
        } elseif ($action === 'add_words') {
            $wordsRaw = post_string('words');
            $words = array_values(array_unique(array_filter(array_map('trim', preg_split('~[,\n]+~u', $wordsRaw) ?: []), static fn (string $w): bool => $w !== '')));
            if ($words === []) {
                $error = 'Enter at least one word or phrase.';
            } elseif (count($words) > 60) {
                $error = 'Add at most 60 words or phrases at a time.';
            } else {
                $safe = array_map(static fn (string $w): string => preg_quote($w, '~'), $words);
                $rule = [
                    'id' => 'custom_words_' . substr(bin2hex(random_bytes(5)), 0, 8),
                    'enabled' => true,
                    'title' => 'Custom words: ' . implode(', ', array_slice($words, 0, 3)),
                    'category' => 'language',
                    'weight' => 5,
                    'modes' => ['article', 'comment', 'summary'],
                    'summary' => 'Words or phrases added by the admin.',
                    'advice' => 'Replace the matched word with plain language, or remove it.',
                    'patterns' => ['~\b(?:' . implode('|', $safe) . ')\b~iu'],
                    'examples' => array_slice($words, 0, 4),
                ];
                $customRules[] = $rule;
                $settings['custom_rules'] = $customRules;
                if (save_settings($settings)) {
                    header('Location: admin.php?tab=custom&saved=1');
                    exit;
                }
                $error = 'Could not write the custom words.';
            }
        } elseif ($action === 'delete_custom') {
            $id = post_string('id');
            $customRules = array_values(array_filter($customRules, static fn (array $r): bool => (string) $r['id'] !== $id));
            $settings['custom_rules'] = $customRules;
            if (save_settings($settings)) {
                header('Location: admin.php?tab=custom&saved=1');
                exit;
            }
            $error = 'Could not delete the rule.';
        } elseif ($action === 'ai_improve_rule') {
            $rule = admin_rule_by_id(post_string('rule_id'));
            if ($rule === null) {
                $aiError = 'That rule was not found.';
            } elseif (($rule['category'] ?? '') === 'human') {
                $aiError = 'Human-signal rules are negative evidence; AI improvement is disabled for them.';
            } else {
                $payload = [
                    'title' => $rule['title'],
                    'category' => $rule['category'],
                    'summary' => $rule['summary'],
                    'advice' => $rule['advice'],
                    'weight' => (int) $rule['weight'],
                    'patterns' => rule_effective_patterns($rule),
                    'examples' => array_values((array) ($rule['examples'] ?? [])),
                ];
                $system = <<<'PROMPT'
You improve detection rules for an AI-writing detector. Return ONLY valid JSON with this shape:
{"summary":"one sentence","advice":"what the writer should do","patterns":["~\\bnew phrase variant\\b~iu"],"weight":1-10,"examples":["a short positive example"],"false_positives":["a case this might wrongly match"]}

Improve the rule you are given:
- Keep the rule's original intent; do not broaden it into generic moral or style commentary.
- Add up to 6 NEW PCRE patterns that catch variants the existing patterns miss.
- Prefer specific multi-word phrases or strong contextual combinations.
- Do not add patterns that would match ordinary human prose on their own.
- Patterns must be valid PHP PCRE with ~ delimiters and flags.
- Suggest a weight from 1 to 10 based on how strongly the pattern signals AI writing.
- No explanation outside the JSON and no markdown fences.
PROMPT;
                $reply = deepseek_request($system, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}', 1600, 0.2);
                if (!$reply['ok']) {
                    $aiError = $reply['error'];
                } else {
                    $json = trim($reply['text']);
                    $first = strpos($json, '{');
                    $last = strrpos($json, '}');
                    $decoded = ($first !== false && $last !== false) ? json_decode(substr($json, $first, $last - $first + 1), true) : null;
                    if (!is_array($decoded)) {
                        $aiError = 'DeepSeek returned something that was not valid JSON. Try again.';
                    } else {
                        $candidatePatterns = array_values(array_unique(array_filter(
                            (array) ($decoded['patterns'] ?? []),
                            static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
                        )));
                        if ($candidatePatterns === []) {
                            $aiError = 'DeepSeek did not return any valid new patterns. Try again with a more specific rule.';
                        } else {
                            $_SESSION['ai_drafts'][$rule['id']] = [
                                'summary' => mb_substr(trim((string) ($decoded['summary'] ?? $rule['summary'])), 0, 400, 'UTF-8'),
                                'advice' => mb_substr(trim((string) ($decoded['advice'] ?? $rule['advice'])), 0, 400, 'UTF-8'),
                                'patterns' => $candidatePatterns,
                                'weight' => max(1, min(10, (int) ($decoded['weight'] ?? $rule['weight']))),
                                'examples' => array_slice(array_values(array_filter((array) ($decoded['examples'] ?? []), 'is_string')), 0, 5),
                                'false_positives' => array_slice(array_values(array_filter((array) ($decoded['false_positives'] ?? []), 'is_string')), 0, 5),
                            ];
                            header('Location: admin.php?tab=ai&rule=' . rawurlencode((string) $rule['id']) . '&draft=1');
                            exit;
                        }
                    }
                }
            }
        } elseif ($action === 'apply_ai_rule') {
            $rule = admin_rule_by_id(post_string('rule_id'));
            if ($rule === null) {
                $aiError = 'That rule was not found.';
            } elseif (($rule['category'] ?? '') === 'human') {
                $aiError = 'Human-signal rules are negative evidence; AI improvement is disabled for them.';
            } else {
                $patterns = admin_patterns(post_string('patterns'));
                if ($patterns === []) {
                    $aiError = 'Keep at least one pattern before saving.';
                } else {
                    $settings['ai_rules'][$rule['id']] = [
                        'summary' => mb_substr(trim(post_string('summary')), 0, 400, 'UTF-8'),
                        'advice' => mb_substr(trim(post_string('advice')), 0, 400, 'UTF-8'),
                        'patterns' => $patterns,
                        'weight' => max(1, min(10, (int) post_string('weight'))),
                        'updated_at' => gmdate('c'),
                    ];
                    unset($_SESSION['ai_drafts'][$rule['id']]);
                    if (save_settings($settings)) {
                        header('Location: admin.php?tab=ai&rule=' . rawurlencode((string) $rule['id']) . '&saved=1');
                        exit;
                    }
                    $aiError = 'Could not write the AI rule improvement.';
                }
            }
        } elseif ($action === 'remove_ai_rule') {
            $id = post_string('rule_id');
            unset($settings['ai_rules'][$id]);
            if (save_settings($settings)) {
                header('Location: admin.php?tab=ai&rule=' . rawurlencode($id) . '&saved=1');
                exit;
            }
            $aiError = 'Could not remove the AI improvement.';
        } elseif ($action === 'use_ai_improvement') {
            $rule = admin_rule_by_id(post_string('target_rule_id'));
            $seed = $_SESSION['admin_draft'] ?? null;
            if ($rule === null || !is_array($seed) || ($rule['category'] ?? '') === 'human') {
                $aiError = 'That improvement target is not valid.';
            } else {
                $patterns = array_values(array_filter(
                    (array) ($seed['patterns'] ?? []),
                    static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
                ));
                if ($patterns === []) {
                    $aiError = 'The draft had no patterns to add.';
                } else {
                    $_SESSION['ai_drafts'][$rule['id']] = [
                        'summary' => (string) ($seed['summary'] ?? $rule['summary']),
                        'advice' => (string) ($seed['advice'] ?? $rule['advice']),
                        'patterns' => $patterns,
                        'weight' => max(1, min(10, (int) ($seed['weight'] ?? $rule['weight']))),
                        'examples' => array_values((array) ($seed['examples'] ?? [])),
                        'false_positives' => array_values((array) ($seed['false_positives'] ?? [])),
                    ];
                    unset($_SESSION['admin_draft']);
                    header('Location: admin.php?tab=ai&rule=' . rawurlencode((string) $rule['id']) . '&draft=1');
                    exit;
                }
            }
        } elseif ($action === 'ai_draft') {
            $description = trim(post_string('description'));
            if ($description === '') {
                $aiError = 'Describe the pattern you want to detect.';
            } else {
                $ruleIndex = [];
                foreach (array_merge($baseRules, $customRules) as $existing) {
                    if (($existing['category'] ?? '') === 'human') {
                        continue;
                    }
                    $ruleIndex[] = [
                        'id' => (string) $existing['id'],
                        'title' => (string) $existing['title'],
                        'category' => (string) $existing['category'],
                        'summary' => mb_substr((string) $existing['summary'], 0, 260, 'UTF-8'),
                    ];
                }
                $system = <<<'PROMPT'
You are the rule editor for an AI-writing detector. The admin has described a pattern. First decide whether it belongs in an existing rule or is genuinely a new rule.

Return ONLY valid JSON with this shape:
{
 "recommendation":"improve" or "new",
 "target_rule_id":"id of one existing rule when recommendation is improve, otherwise null",
 "reason":"one short sentence explaining the choice",
 "title":"short title",
 "summary":"one sentence",
 "advice":"what the writer should do",
 "category":"content|language|style|communication|markup|historical|phrases|words|fillers|lexicon|slop",
 "weight":1-10,
 "patterns":["PCRE regex with ~ delimiters"],
 "examples":["a short positive example"],
 "false_positives":["a case this might wrongly match"]
}

How to choose:
- Prefer "improve" when the description is a variant, example, extension or near-neighbour of an existing rule.
- Choose "new" only when the mechanism is genuinely different from every existing rule.
- For "improve", target exactly one existing non-human rule and provide patterns that are ADDITIONS to it. Reuse its category and refine its title/summary/advice only if useful.
- Never target the human-signals rule.
- Patterns must be valid PHP PCRE with ~ delimiters and flags.
- Avoid patterns that match ordinary human prose on their own.
- No explanation outside the JSON, no markdown fences.
PROMPT;
                $user = "Existing rules:\n" . json_encode($ruleIndex, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\nAdmin description:\n" . $description;
                $reply = deepseek_request($system, $user, 1800, 0.2);
                if (!$reply['ok']) {
                    $aiError = $reply['error'];
                } else {
                    $json = trim($reply['text']);
                    $first = strpos($json, '{');
                    $last = strrpos($json, '}');
                    $decoded = ($first !== false && $last !== false) ? json_decode(substr($json, $first, $last - $first + 1), true) : null;
                    if (!is_array($decoded)) {
                        $aiError = 'DeepSeek returned something that was not valid JSON. Try again.';
                    } else {
                        $recommendation = (($decoded['recommendation'] ?? '') === 'improve') ? 'improve' : 'new';
                        $targetId = trim((string) ($decoded['target_rule_id'] ?? ''));
                        $targetRule = $targetId !== '' ? admin_rule_by_id($targetId) : null;
                        if ($recommendation === 'improve' && ($targetRule === null || ($targetRule['category'] ?? '') === 'human')) {
                            // Never silently target the human-signal rule or a missing id.
                            $recommendation = 'new';
                            $targetId = '';
                            $decoded['reason'] = trim((string) ($decoded['reason'] ?? '')) . ' (AI proposed no valid improvement target; treated as a new rule.)';
                        }
                        $candidatePatterns = array_values(array_unique(array_filter(
                            (array) ($decoded['patterns'] ?? []),
                            static fn ($p): bool => is_string($p) && trim($p) !== '' && @preg_match($p, '') !== false
                        )));
                        $category = (string) ($decoded['category'] ?? 'language');
                        if (!isset($categories[$category])) {
                            $category = 'language';
                        }
                        if ($candidatePatterns === []) {
                            $aiError = 'The draft had no valid patterns. Try a more specific description.';
                        } else {
                            $draft = [
                                'recommendation' => $recommendation,
                                'target_rule_id' => $targetId,
                                'reason' => mb_substr(trim((string) ($decoded['reason'] ?? '')), 0, 500, 'UTF-8'),
                                'title' => (string) ($decoded['title'] ?? ''),
                                'summary' => (string) ($decoded['summary'] ?? ''),
                                'advice' => (string) ($decoded['advice'] ?? ''),
                                'category' => $category,
                                'weight' => max(1, min(10, (int) ($decoded['weight'] ?? 5))),
                                'patterns' => $candidatePatterns,
                                'examples' => array_slice(array_values(array_filter((array) ($decoded['examples'] ?? []), 'is_string')), 0, 5),
                                'false_positives' => array_slice(array_values(array_filter((array) ($decoded['false_positives'] ?? []), 'is_string')), 0, 5),
                            ];
                            $_SESSION['admin_draft'] = $draft;
                            header('Location: admin.php?tab=custom&draft=1');
                            exit;
                        }
                    }
                }
            }
        }
    }
}

if (($_GET['saved'] ?? '') === '1') {
    $notice = 'Saved.';
}
if (($_GET['draft'] ?? '') === '1') {
    $notice = 'AI draft loaded — review it before saving.';
}

function admin_slug(string $value): string
{
    $slug = strtolower(trim(preg_replace('~[^a-z0-9]+~i', '-', $value) ?? 'rule'));
    return trim($slug, '-') ?: 'rule';
}

/** Find a built-in or custom rule by id. */
function admin_rule_by_id(string $id): ?array
{
    global $baseRules, $customRules;
    foreach ($baseRules as $rule) {
        if ((string) $rule['id'] === $id) {
            return $rule;
        }
    }
    foreach ($customRules as $rule) {
        if ((string) ($rule['id'] ?? '') === $id) {
            $rule['custom'] = true;
            return $rule;
        }
    }
    return null;
}

/** Turn one pattern per line into valid regexes; plain lines become literals. */
function admin_patterns(string $raw): array
{
    $patterns = [];
    foreach (preg_split('~\R~u', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (@preg_match($line, '') !== false) {
            $patterns[] = $line;
        } else {
            $patterns[] = '~' . preg_quote($line, '~') . '~iu';
        }
    }
    return $patterns;
}

/** @return array|string Rule array or an error message. */
function admin_custom_from_post(): array|string
{
    global $categories, $draft;
    $title = trim(post_string('title'));
    $summary = trim(post_string('summary'));
    $advice = trim(post_string('advice'));
    $category = post_string('category');
    $weight = (int) post_string('weight');
    $patternsRaw = post_string('patterns');
    $modes = array_values(array_filter((array) ($_POST['modes'] ?? []), static fn ($m): bool => in_array($m, ['article', 'comment', 'summary'], true)));

    if ($title === '') {
        return 'Give the rule a title.';
    }
    if (!isset($categories[$category])) {
        return 'Choose a valid category.';
    }
    if ($patternsRaw === '') {
        return 'Add at least one pattern.';
    }
    $patterns = admin_patterns($patternsRaw);
    if ($patterns === []) {
        return 'Add at least one pattern.';
    }
    if ($modes === []) {
        $modes = ['article'];
    }

    return [
        'title' => mb_substr($title, 0, 120, 'UTF-8'),
        'summary' => mb_substr($summary !== '' ? $summary : 'A custom detection rule.', 0, 400, 'UTF-8'),
        'advice' => mb_substr($advice !== '' ? $advice : 'Rewrite the matched phrase plainly.', 0, 400, 'UTF-8'),
        'category' => $category,
        'weight' => max(1, min(10, $weight)),
        'modes' => $modes,
        'patterns' => $patterns,
        'examples' => [],
        'enabled' => true,
    ];
}

$tab = get_one_of('tab', ['settings', 'rules', 'custom', 'ai', 'backup'], 'settings');
render_head('Admin', 'admin');
?>
<section class="hero compact admin-hero">
    <p class="kicker">Admin</p>
    <h1>Detection settings</h1>
    <p class="lede">Adjust sensitivity, switch rules on or off, change weights, add your own words and phrases, and improve or draft rules with DeepSeek.</p>
</section>

<?php if (!$adminConfigured): ?>
    <div class="panel">
        <h2>Admin is not configured</h2>
        <p>Add an admin password in one of these places, then reload this page:</p>
        <ul class="tight-list">
            <li><code>ADMIN_PASSWORD=…</code> in the environment or <code>~/.dsh/.env</code>.</li>
            <li><code>'admin' => ['password' => '…']</code> in <code>inc/config.local.php</code>.</li>
        </ul>
    </div>
<?php elseif (!$isAdmin): ?>
    <div class="panel admin-login">
        <h2>Sign in</h2>
        <?php if ($error !== ''): ?><p class="alert" role="alert"><?= e($error) ?></p><?php endif; ?>
        <form method="post">
            <input type="hidden" name="action" value="login">
            <label for="admin-password">Admin password</label>
            <input type="password" id="admin-password" name="password" autocomplete="current-password" required autofocus>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
    </div>
<?php else: ?>
    <div class="admin-toolbar">
        <nav class="tabs" aria-label="Admin sections">
            <?php foreach (['settings' => 'Settings', 'rules' => 'Rules & weights', 'custom' => 'Custom words & rules', 'ai' => 'AI rule coach', 'backup' => 'Export / import'] as $key => $label): ?>
                <a href="admin.php?tab=<?= e($key) ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
        <a class="admin-logout" href="admin.php?logout=1">Sign out</a>
    </div>

    <?php if ($notice !== ''): ?><p class="notice" role="status"><?= e($notice) ?></p><?php endif; ?>
    <?php if ($error !== ''): ?><p class="alert" role="alert"><?= e($error) ?></p><?php endif; ?>

    <?php if ($tab === 'settings'): ?>
        <section class="panel">
            <h2>Detection sensitivity</h2>
            <p>Higher values make the same evidence produce a higher score. Default is 50.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_settings">
                <div class="admin-range">
                    <input type="range" name="sensitivity" min="0" max="100" step="5" value="<?= (int) $settings['sensitivity'] ?>" data-strength>
                    <output data-strength-out><?= (int) $settings['sensitivity'] ?>/100</output>
                </div>
                <button class="btn primary" type="submit">Save sensitivity</button>
            </form>
            <div class="admin-stats">
                <div><strong><?= count($baseRules) ?></strong><span>base rules</span></div>
                <div><strong><?= count($settings['rules'] ?? []) ?></strong><span>overrides</span></div>
                <div><strong><?= count($customRules) ?></strong><span>custom rules</span></div>
                <div><strong><?= count($settings['ai_rules'] ?? []) ?></strong><span>AI improvements</span></div>
            </div>
        </section>

        <section class="panel">
            <h2>Simplifier strictness</h2>
            <p>Controls the AI simplifier. Higher values remove more adjectives/adverbs and rewrite more verbs. Default is 50 for both. This guides the AI; it is not a hard filter.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_simplify_settings">
                <label for="simplify-adjectives">Remove adjectives &amp; adverbs</label>
                <div class="admin-range">
                    <input type="range" id="simplify-adjectives" name="simplify_adjectives" min="0" max="100" step="5" value="<?= (int) ($settings['simplify_adjectives'] ?? 50) ?>" data-strength>
                    <output data-strength-out><?= (int) ($settings['simplify_adjectives'] ?? 50) ?>/100</output>
                </div>
                <label for="simplify-verbs">Simplify verbs</label>
                <div class="admin-range">
                    <input type="range" id="simplify-verbs" name="simplify_verbs" min="0" max="100" step="5" value="<?= (int) ($settings['simplify_verbs'] ?? 50) ?>" data-strength>
                    <output data-strength-out><?= (int) ($settings['simplify_verbs'] ?? 50) ?>/100</output>
                </div>
                <button class="btn primary" type="submit">Save simplifier settings</button>
            </form>
        </section>

        <section class="panel">
            <h2>Daily free limits</h2>
            <p>Limits are per visitor, using a signed browser cookie plus the request IP. Non-AI checks and AI actions are counted separately. Set a value to <strong>0</strong> for unlimited.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_limits">
                <label for="daily-check-limit">Checks per visitor per day</label>
                <input type="number" id="daily-check-limit" name="daily_check_limit" min="0" max="10000" step="1" value="<?= (int) ($settings['daily_check_limit'] ?? 100) ?>">
                <p class="field-help">Ordinary checks, restores and uploads. Default 100.</p>
                <label for="daily-ai-limit">AI actions per visitor per day</label>
                <input type="number" id="daily-ai-limit" name="daily_ai_limit" min="0" max="1000" step="1" value="<?= (int) ($settings['daily_ai_limit'] ?? 10) ?>">
                <p class="field-help">Simplify, humanise, reader-level rewrite and AI fix share this limit. Default 10.</p>
                <button class="btn primary" type="submit">Save daily limits</button>
            </form>
        </section>

        <section class="panel">
            <h2>Share to AI prompt</h2>
            <p>Used by the external AI share buttons, <strong>Share</strong> and copy actions. The current text is appended after this prompt.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_share_prompt">
                <label for="share-prompt">Prompt</label>
                <textarea id="share-prompt" name="share_prompt" rows="7" maxlength="2000" spellcheck="true"><?= e((string) ($settings['share_prompt'] ?? default_share_prompt())) ?></textarea>
                <p class="field-help">Up to 2,000 characters. The prompt is copied and, for short text, may be placed in the model’s URL.</p>
                <button class="btn primary" type="submit">Save share prompt</button>
            </form>
        </section>
    <?php elseif ($tab === 'rules'): ?>
        <section class="panel">
            <div class="section-head">
                <h2>Rules and weights</h2>
                <form method="post" class="inline-action" onsubmit="return confirm('Remove all rule overrides?');">
                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="reset_rules">
                    <button class="btn ghost small" type="submit">Reset all overrides</button>
                </form>
            </div>
            <p>Uncheck a rule to disable it. Weight accepts −10 to 10. Custom rules are managed on the next tab.</p>
            <form method="post">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="save_rules">
                <?php foreach ($categories as $catId => $catMeta): ?>
                    <?php
                    $rules = array_values(array_filter($baseRules, static fn (array $r): bool => $r['category'] === $catId));
                    if ($rules === []) {
                        continue;
                    }
                    $enabledCount = 0;
                    foreach ($rules as $rule) {
                        $override = $settings['rules'][$rule['id']] ?? [];
                        if (!isset($override['enabled']) || (bool) $override['enabled']) {
                            $enabledCount++;
                        }
                    }
                    ?>
                    <details class="admin-rule-group"<?= $catId === 'content' ? ' open' : '' ?>>
                        <summary><span class="dot <?= e(cat_class($catId)) ?>" aria-hidden="true"></span> <?= e($catMeta['label']) ?> <span class="rule-count" data-rule-count><?= $enabledCount ?> from <?= count($rules) ?></span></summary>
                        <div class="admin-rule-list">
                            <?php foreach ($rules as $rule): ?>
                                <?php
                                $override = $settings['rules'][$rule['id']] ?? [];
                                $enabled = !isset($override['enabled']) || (bool) $override['enabled'];
                                $weight = isset($override['weight']) ? (int) $override['weight'] : (int) $rule['weight'];
                                ?>
                                <div class="admin-rule">
                                    <label>
                                        <input type="checkbox" name="enabled[<?= e($rule['id']) ?>]" value="1"<?= $enabled ? ' checked' : '' ?>>
                                        <span><?= e($rule['title']) ?><?php if (isset($settings['ai_rules'][$rule['id']])): ?> <span class="badge-ai">AI</span><?php endif; ?></span>
                                    </label>
                                    <input type="number" name="weight[<?= e($rule['id']) ?>]" value="<?= $weight ?>" min="-10" max="10" step="1" aria-label="Weight for <?= e($rule['title']) ?>">
                                    <?php if (($rule['category'] ?? '') !== 'human'): ?>
                                        <a class="ai-rule-link" href="admin.php?tab=ai&amp;rule=<?= e(rawurlencode((string) $rule['id'])) ?>">AI improve</a>
                                    <?php else: ?>
                                        <span class="ai-rule-link muted">—</span>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
                <button class="btn primary" type="submit">Save rules</button>
            </form>
        </section>
    <?php elseif ($tab === 'custom'): ?>
        <?php
        $seed = $draft;
        if ($seed === null && isset($_SESSION['admin_draft']) && is_array($_SESSION['admin_draft'])) {
            $seed = $_SESSION['admin_draft'];
        }
        $seedRecommendation = is_array($seed) ? (string) ($seed['recommendation'] ?? '') : '';
        $seedTarget = (is_array($seed) && ($seed['target_rule_id'] ?? '') !== '') ? admin_rule_by_id((string) $seed['target_rule_id']) : null;
        if ($seedTarget !== null && ($seedTarget['category'] ?? '') === 'human') {
            $seedTarget = null;
        }
        ?>
        <section class="panel">
            <h2>Custom rules</h2>
            <?php if ($customRules === []): ?>
                <p class="muted">No custom rules yet.</p>
            <?php else: ?>
                <div class="admin-custom-list">
                    <?php foreach ($customRules as $rule): ?>
                        <div class="admin-custom">
                            <div>
                                <strong><?= e((string) $rule['title']) ?><?php if (isset($settings['ai_rules'][$rule['id']])): ?> <span class="badge-ai">AI</span><?php endif; ?></strong>
                                <span><?= e((string) ($categories[$rule['category']]['label'] ?? $rule['category'])) ?> · weight <?= (int) $rule['weight'] ?> · <?= count((array) $rule['patterns']) ?> pattern(s)</span>
                            </div>
                            <div class="admin-custom-actions">
                                <a class="ai-rule-link" href="admin.php?tab=ai&amp;rule=<?= e(rawurlencode((string) $rule['id'])) ?>">AI improve</a>
                                <form method="post" onsubmit="return confirm('Delete this custom rule?');">
                                    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                    <input type="hidden" name="action" value="delete_custom">
                                    <input type="hidden" name="id" value="<?= e((string) $rule['id']) ?>">
                                    <button class="btn ghost small" type="submit">Delete</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($seedRecommendation !== ''): ?>
            <section class="panel ai-assessment-panel">
                <p class="eyebrow">AI assessment</p>
                <?php if ($seedRecommendation === 'improve' && $seedTarget !== null): ?>
                    <h2>Improve “<?= e((string) $seedTarget['title']) ?>” instead</h2>
                    <p><?= e((string) ($seed['reason'] ?? 'This looks like a variation of an existing rule.')) ?></p>
                    <p class="muted">
                        DeepSeek suggested <?= count((array) ($seed['patterns'] ?? [])) ?> extra pattern(s) and revised guidance.
                        Review it in the rule coach before saving.
                    </p>
                    <form method="post" class="inline-action">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="use_ai_improvement">
                        <input type="hidden" name="target_rule_id" value="<?= e((string) $seedTarget['id']) ?>">
                        <button class="btn primary" type="submit">Review improvement in AI rule coach</button>
                    </form>
                    <p class="muted">Or scroll down to create a separate rule anyway.</p>
                <?php else: ?>
                    <h2>New rule is appropriate</h2>
                    <p><?= e((string) ($seed['reason'] ?? 'This pattern is distinct from the existing rules.')) ?></p>
                    <p class="muted">The form below is prefilled with the AI draft. Review it before saving.</p>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="panel">
            <h2>Add words or phrases</h2>
            <p>One per line, or comma-separated. They become a literal custom rule (case-insensitive).</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="add_words">
                <label for="words">Words/phrases</label>
                <textarea id="words" name="words" rows="4" placeholder="deliver value&#10;stakeholder alignment"></textarea>
                <button class="btn primary" type="submit">Add words</button>
            </form>
        </section>

        <section class="panel">
            <h2><?= $seedRecommendation === 'improve' ? 'Or create a separate rule' : 'Add a regex rule' ?></h2>
            <p>One PCRE per line, with delimiters and flags, e.g. <code>~\bfoo\b~iu</code>. A plain line is treated as a literal phrase.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="add_custom">
                <div class="admin-grid-2">
                    <div><label for="title">Title</label><input id="title" name="title" value="<?= e((string) ($seed['title'] ?? '')) ?>" required></div>
                    <div>
                        <label for="category">Category</label>
                        <select id="category" name="category">
                            <?php foreach ($categories as $catId => $catMeta): ?>
                                <option value="<?= e($catId) ?>"<?= ($seed['category'] ?? '') === $catId ? ' selected' : '' ?>><?= e($catMeta['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <label for="patterns">Patterns, one per line</label>
                <textarea id="patterns" name="patterns" rows="5" required><?= e(implode("\n", (array) ($seed['patterns'] ?? []))) ?></textarea>
                <label for="summary">Summary</label>
                <input id="summary" name="summary" value="<?= e((string) ($seed['summary'] ?? '')) ?>">
                <label for="advice">What to do</label>
                <input id="advice" name="advice" value="<?= e((string) ($seed['advice'] ?? '')) ?>">
                <div class="admin-grid-2">
                    <div><label for="weight">Weight (1–10)</label><input id="weight" type="number" name="weight" min="1" max="10" value="<?= (int) ($seed['weight'] ?? 5) ?>"></div>
                    <fieldset class="admin-modes">
                        <legend>Runs in</legend>
                        <?php foreach (['article' => 'Article', 'comment' => 'Comment', 'summary' => 'Summary'] as $m => $label): ?>
                            <label><input type="checkbox" name="modes[]" value="<?= e($m) ?>"<?= in_array($m, (array) ($seed['modes'] ?? ['article', 'comment', 'summary']), true) ? ' checked' : '' ?>> <?= e($label) ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                </div>
                <button class="btn primary" type="submit">Save custom rule</button>
            </form>
        </section>
    <?php elseif ($tab === 'backup'): ?>
        <section class="panel">
            <h2>Export settings</h2>
            <p>Download sensitivity, rule overrides, custom rules, AI improvements and a complete reference snapshot of every rule. API keys, the admin password and submitted text are not included.</p>
            <form method="post" class="inline-action">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="export_settings">
                <button class="btn primary" type="submit">Download settings JSON</button>
            </form>
        </section>

        <section class="panel">
            <h2>Import settings</h2>
            <p>Choose a settings JSON file. You’ll see a summary and choose whether to replace or merge before anything is written.</p>
            <form method="post" enctype="multipart/form-data" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="preview_import">
                <label for="import-file">Settings file (.json)</label>
                <input type="file" id="import-file" name="import" accept="application/json,.json" required>
                <button class="btn primary" type="submit">Preview import</button>
            </form>
        </section>

        <?php if ($importPreview !== null): ?>
            <?php
            $previewRules = count((array) ($importPreview['rules'] ?? []));
            $previewCustom = count((array) ($importPreview['custom_rules'] ?? []));
            $previewAi = count((array) ($importPreview['ai_rules'] ?? []));
            ?>
            <section class="panel import-preview">
                <p class="eyebrow">Import preview</p>
                <h2>Ready to import</h2>
                <p class="muted">
                    <?php if (!empty($importMeta['exported_at'])): ?>Exported <?= e((string) $importMeta['exported_at']) ?>.<?php endif; ?>
                    Nothing has changed yet.
                </p>
                <?php if (!empty($importMeta['snapshot_rules'])): ?>
                    <p class="muted">Includes a reference snapshot of <?= (int) $importMeta['snapshot_rules'] ?> rules. The snapshot is not imported; only the settings and custom rules above are applied.</p>
                <?php endif; ?>
                <div class="import-summary">
                    <div><strong><?= (int) ($importPreview['sensitivity'] ?? 50) ?></strong><span>sensitivity</span></div>
                    <div><strong><?= $previewRules ?></strong><span>rule overrides</span></div>
                    <div><strong><?= $previewCustom ?></strong><span>custom rules</span></div>
                    <div><strong><?= $previewAi ?></strong><span>AI improvements</span></div>
                </div>
                <?php if ($previewCustom > 0): ?>
                    <details class="ai-patterns">
                        <summary>Custom rules in this file</summary>
                        <ul class="tight-list">
                            <?php foreach ((array) ($importPreview['custom_rules'] ?? []) as $custom): ?>
                                <li><?= e((string) ($custom['title'] ?? 'Untitled')) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>
                <div class="import-actions">
                    <form method="post" onsubmit="return confirm('Replace all current detection settings with this file?');">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="apply_import">
                        <input type="hidden" name="mode" value="replace">
                        <button class="btn primary" type="submit">Replace current settings</button>
                    </form>
                    <form method="post" onsubmit="return confirm('Merge this file into the current settings?');">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="apply_import">
                        <input type="hidden" name="mode" value="merge">
                        <button class="btn ghost" type="submit">Merge into current settings</button>
                    </form>
                    <form method="post">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="cancel_import">
                        <button class="btn ghost small" type="submit">Cancel</button>
                    </form>
                </div>
                <p class="muted">Merge keeps the current sensitivity, replaces matching entries and appends new custom rules.</p>
            </section>
        <?php endif; ?>
    <?php else: ?>
        <section class="panel">
            <h2>AI rule coach</h2>
            <p>Pick any built-in or custom rule. DeepSeek reviews its existing patterns and drafts clearer guidance, extra patterns, an example and known false positives. Nothing changes until you save.</p>
            <form method="get" action="admin.php" class="admin-form ai-rule-picker">
                <input type="hidden" name="tab" value="ai">
                <label for="ai-rule">Rule</label>
                <select id="ai-rule" name="rule">
                    <option value="">Choose a rule…</option>
                    <optgroup label="Built-in">
                        <?php foreach ($baseRules as $rule): ?>
                            <?php if (($rule['category'] ?? '') === 'human') { continue; } ?>
                            <option value="<?= e((string) $rule['id']) ?>"<?= $aiRuleId === (string) $rule['id'] ? ' selected' : '' ?>><?= e((string) $rule['title']) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php if ($customRules !== []): ?>
                        <optgroup label="Custom">
                            <?php foreach ($customRules as $rule): ?>
                                <option value="<?= e((string) $rule['id']) ?>"<?= $aiRuleId === (string) $rule['id'] ? ' selected' : '' ?>><?= e((string) $rule['title']) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endif; ?>
                </select>
                <button class="btn ghost" type="submit">Open rule coach</button>
            </form>

            <?php if ($aiError !== ''): ?><p class="alert" role="alert"><?= e($aiError) ?></p><?php endif; ?>

            <?php if ($aiRule !== null): ?>
                <?php
                $aiExisting = $settings['ai_rules'][$aiRule['id']] ?? null;
                $patternList = rule_effective_patterns($aiRule);
                ?>
                <div class="ai-rule-card">
                    <div class="ai-rule-head">
                        <div>
                            <h3><?= e((string) $aiRule['title']) ?></h3>
                            <p class="muted"><?= e((string) ($categories[$aiRule['category']]['label'] ?? $aiRule['category'])) ?> · weight <?= (int) $aiRule['weight'] ?> · <?= e(rule_effective_label($aiRule, $patternList)) ?><?= isset($aiRule['custom']) ? ' · custom' : '' ?></p>
                        </div>
                        <?php if ($aiExisting !== null): ?><span class="badge-ai large">AI improved</span><?php endif; ?>
                    </div>
                    <p><?= e((string) $aiRule['summary']) ?></p>
                    <p class="muted"><?= e((string) $aiRule['advice']) ?></p>
                    <?php if ($patternList !== []): ?>
                        <details class="ai-patterns">
                            <summary>Current patterns (<?= count($patternList) ?>)</summary>
                            <pre><?= e(implode("\n", $patternList)) ?></pre>
                        </details>
                    <?php else: ?>
                        <?php $checkName = (string) ($aiRule['check'] ?? ''); ?>
                        <div class="ai-structural">
                            <p class="ai-current-title">Current patterns: none — structural check</p>
                            <p>
                                This rule does not use a regex list. It is measured directly by
                                <code><?= e($checkName !== '' ? 'detect_' . $checkName . '()' : 'its native detector') ?></code>.
                            </p>
                            <p><strong>What it looks for:</strong> <?= e((string) $aiRule['summary']) ?></p>
                            <?php if (!empty($aiRule['examples'])): ?>
                                <p><strong>Examples:</strong></p>
                                <ul class="tight-list">
                                    <?php foreach (array_slice((array) $aiRule['examples'], 0, 3) as $example): ?>
                                        <li><?= e((string) $example) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                            <p class="muted">AI-added patterns are an extra regex layer on top of this structural check; they do not replace it.</p>
                        </div>
                    <?php endif; ?>
                    <form method="post" class="inline-action">
                        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                        <input type="hidden" name="action" value="ai_improve_rule">
                        <input type="hidden" name="rule_id" value="<?= e((string) $aiRule['id']) ?>">
                        <button class="btn primary" type="submit">Ask DeepSeek to improve this rule</button>
                    </form>
                </div>

                <?php if ($aiExisting !== null): ?>
                    <div class="ai-applied">
                        <p><strong>Applied AI improvement</strong><?php if (!empty($aiExisting['updated_at'])): ?> <span class="muted">· <?= e((string) $aiExisting['updated_at']) ?></span><?php endif; ?></p>
                        <p class="muted">Weight <?= (int) $aiExisting['weight'] ?> · <?= count((array) $aiExisting['patterns']) ?> extra pattern(s). The original admin weight still wins if you set one.</p>
                        <p><?= e((string) $aiExisting['summary']) ?></p>
                        <details class="ai-patterns">
                            <summary>Applied extra patterns</summary>
                            <pre><?= e(implode("\n", (array) $aiExisting['patterns'])) ?></pre>
                        </details>
                        <form method="post" onsubmit="return confirm('Remove this AI improvement? The original rule text and patterns return.');">
                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="remove_ai_rule">
                            <input type="hidden" name="rule_id" value="<?= e((string) $aiRule['id']) ?>">
                            <button class="btn ghost small" type="submit">Remove AI improvement</button>
                        </form>
                    </div>
                <?php endif; ?>

                <?php if ($aiDraft !== null): ?>
                    <div class="ai-draft-panel">
                        <h3>Review AI suggestions</h3>
                        <p class="muted">Edit anything before saving. The patterns are tested for syntax here; test them on real text after saving.</p>
                        <form method="post" class="admin-form">
                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                            <input type="hidden" name="action" value="apply_ai_rule">
                            <input type="hidden" name="rule_id" value="<?= e((string) $aiRule['id']) ?>">
                            <label for="ai-summary">Summary</label>
                            <input id="ai-summary" name="summary" value="<?= e((string) $aiDraft['summary']) ?>" maxlength="400">
                            <label for="ai-advice">What to do</label>
                            <input id="ai-advice" name="advice" value="<?= e((string) $aiDraft['advice']) ?>" maxlength="400">
                            <label for="ai-patterns">Extra patterns, one per line</label>
                            <textarea id="ai-patterns" name="patterns" rows="6" required><?= e(implode("\n", (array) $aiDraft['patterns'])) ?></textarea>
                            <label for="ai-weight">Suggested weight (1–10)</label>
                            <input id="ai-weight" type="number" name="weight" min="1" max="10" value="<?= (int) $aiDraft['weight'] ?>">
                            <?php if (($aiDraft['examples'] ?? []) !== []): ?>
                                <div class="ai-note"><strong>Examples the AI thinks should match</strong><ul class="tight-list"><?php foreach ((array) $aiDraft['examples'] as $example): ?><li><?= e((string) $example) ?></li><?php endforeach; ?></ul></div>
                            <?php endif; ?>
                            <?php if (($aiDraft['false_positives'] ?? []) !== []): ?>
                                <div class="ai-note"><strong>Possible false positives</strong><ul class="tight-list"><?php foreach ((array) $aiDraft['false_positives'] as $fp): ?><li><?= e((string) $fp) ?></li><?php endforeach; ?></ul></div>
                            <?php endif; ?>
                            <button class="btn primary" type="submit">Save AI improvement</button>
                        </form>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="panel">
            <h2>AI rule builder</h2>
            <p>Describe a pattern in plain English. DeepSeek first checks whether it belongs in an existing rule or should be a new one. If it overlaps, you’ll be routed to that rule’s coach; otherwise the new-rule form is prefilled for review.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="ai_draft">
                <label for="description">What should the rule catch?</label>
                <textarea id="description" name="description" rows="5" placeholder="Catch sentences that call a product a game changer alongside a vague promise, e.g. 'This game changer will transform your workflow.'" required></textarea>
                <button class="btn primary" type="submit">Assess and draft with DeepSeek</button>
            </form>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php render_foot(); ?>
