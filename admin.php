<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/detector.php';
require __DIR__ . '/inc/settings.php';
require __DIR__ . '/inc/deepseek.php';
require __DIR__ . '/inc/render.php';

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
        } elseif ($action === 'ai_draft') {
            $description = trim(post_string('description'));
            if ($description === '') {
                $aiError = 'Describe the pattern you want to detect.';
            } else {
                $system = <<<'PROMPT'
You draft detection rules for an AI-writing detector. Return ONLY valid JSON with this shape:
{"title":"short title","summary":"one sentence","advice":"what to do","category":"content|language|style|communication|markup|historical|phrases|words|fillers|lexicon|slop","weight":1-10,"patterns":["PCRE regex with ~ delimiters, e.g. ~\\bword\\b~iu"]}

Rules:
- Patterns must be valid PHP PCRE with delimiters and flags.
- Match phrases that are strong signs of AI writing; avoid common everyday words unless paired with a strong context.
- Do not use lookbehind that requires fixed length unless necessary.
- No explanation outside the JSON, no markdown fences.
PROMPT;
                $reply = deepseek_request($system, $description, 1200, 0.2);
                if (!$reply['ok']) {
                    $aiError = $reply['error'];
                } else {
                    $json = trim($reply['text']);
                    $start = strpos($json, '{');
                    $end = strrpos($json, '}');
                    $decoded = ($start !== false && $end !== false) ? json_decode(substr($json, $start, $end - $start + 1), true) : null;
                    if (!is_array($decoded)) {
                        $aiError = 'DeepSeek returned something that was not valid JSON. Try again.';
                    } else {
                        $draft = [
                            'title' => (string) ($decoded['title'] ?? ''),
                            'summary' => (string) ($decoded['summary'] ?? ''),
                            'advice' => (string) ($decoded['advice'] ?? ''),
                            'category' => (string) ($decoded['category'] ?? 'language'),
                            'weight' => max(1, min(10, (int) ($decoded['weight'] ?? 5))),
                            'patterns' => array_values(array_filter((array) ($decoded['patterns'] ?? []), 'is_string')),
                        ];
                        if (!isset($categories[$draft['category']])) {
                            $draft['category'] = 'language';
                        }
                        if ($draft['patterns'] === []) {
                            $aiError = 'The draft had no patterns. Try a more specific description.';
                            $draft = null;
                        } else {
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

$tab = get_one_of('tab', ['settings', 'rules', 'custom', 'ai'], 'settings');
render_head('Admin', 'admin');
?>
<section class="hero compact admin-hero">
    <p class="kicker">Admin</p>
    <h1>Detection settings</h1>
    <p class="lede">Adjust sensitivity, switch rules on or off, change weights, add your own words and phrases, and draft rules with DeepSeek.</p>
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
            <?php foreach (['settings' => 'Settings', 'rules' => 'Rules & weights', 'custom' => 'Custom words & rules', 'ai' => 'AI rule builder'] as $key => $label): ?>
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
            </div>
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
                    ?>
                    <details class="admin-rule-group"<?= $catId === 'content' ? ' open' : '' ?>>
                        <summary><span class="dot <?= e(cat_class($catId)) ?>" aria-hidden="true"></span> <?= e($catMeta['label']) ?> <span><?= count($rules) ?></span></summary>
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
                                        <span><?= e($rule['title']) ?></span>
                                    </label>
                                    <input type="number" name="weight[<?= e($rule['id']) ?>]" value="<?= $weight ?>" min="-10" max="10" step="1" aria-label="Weight for <?= e($rule['title']) ?>">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
                <button class="btn primary" type="submit">Save rules</button>
            </form>
        </section>
    <?php elseif ($tab === 'custom'): ?>
        <section class="panel">
            <h2>Custom rules</h2>
            <?php if ($customRules === []): ?>
                <p class="muted">No custom rules yet.</p>
            <?php else: ?>
                <div class="admin-custom-list">
                    <?php foreach ($customRules as $rule): ?>
                        <div class="admin-custom">
                            <div>
                                <strong><?= e((string) $rule['title']) ?></strong>
                                <span><?= e((string) ($categories[$rule['category']]['label'] ?? $rule['category'])) ?> · weight <?= (int) $rule['weight'] ?> · <?= count((array) $rule['patterns']) ?> pattern(s)</span>
                            </div>
                            <form method="post" onsubmit="return confirm('Delete this custom rule?');">
                                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                                <input type="hidden" name="action" value="delete_custom">
                                <input type="hidden" name="id" value="<?= e((string) $rule['id']) ?>">
                                <button class="btn ghost small" type="submit">Delete</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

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
            <h2>Add a regex rule</h2>
            <p>One PCRE per line, with delimiters and flags, e.g. <code>~\bfoo\b~iu</code>. A plain line is treated as a literal phrase.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="add_custom">
                <?php
                $seed = $draft;
                if ($seed === null && isset($_SESSION['admin_draft']) && is_array($_SESSION['admin_draft'])) {
                    $seed = $_SESSION['admin_draft'];
                    unset($_SESSION['admin_draft']);
                }
                ?>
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
    <?php else: ?>
        <section class="panel">
            <h2>AI rule builder</h2>
            <p>Describe the pattern in plain English. DeepSeek drafts a title, summary and PCRE patterns; you review and save it.</p>
            <form method="post" class="admin-form">
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="ai_draft">
                <label for="description">What should the rule catch?</label>
                <textarea id="description" name="description" rows="5" placeholder="Catch sentences that call a product a game changer alongside a vague promise, e.g. 'This game changer will transform your workflow.'" required></textarea>
                <button class="btn primary" type="submit">Draft with DeepSeek</button>
            </form>
            <?php if ($aiError !== ''): ?><p class="alert" role="alert"><?= e($aiError) ?></p><?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>

<?php render_foot(); ?>
