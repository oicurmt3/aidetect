<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/detector.php';
require __DIR__ . '/inc/render.php';
require __DIR__ . '/inc/samples.php';
require __DIR__ . '/inc/deepseek.php';
require __DIR__ . '/inc/humanise.php';
require __DIR__ . '/inc/upload.php';
require __DIR__ . '/inc/limits.php';
require __DIR__ . '/inc/provenance.php';

// The page carries a per-visitor token, so no shared cache may store it.
$csrf = csrf_token();
$isAdmin = admin_signed_in();
header('Cache-Control: private, no-cache');
header('X-LiteSpeed-Cache-Control: no-cache');

$book = rulebook();
$modes = [
    'article' => 'Article or draft',
    'comment' => 'Comment or reply',
    'summary' => 'Edit summary',
];
$modeHints = [
    'article' => 'Article mode: general prose rules.',
    'comment' => 'Comment mode: adds talk-page and customer-service rules.',
    'summary' => 'Summary mode: adds edit-summary formulas.',
];
$modeNotes = [
    'article' => 'prose, drafts and documentation',
    'comment' => 'talk pages and replies',
    'summary' => 'short notes about a change',
];

$modeCounts = [];
foreach ($modes as $key => $label) {
    $count = 0;
    foreach ($book['rules'] as $rule) {
        if (in_array($key, $rule['modes'] ?? ['article'], true)) {
            $count++;
        }
    }
    $modeCounts[$key] = $count;
}
$autoCount = count(array_filter($book['rules'], static fn (array $r): bool => empty($r['manual'])));
$shareTargets = [
    ['label' => 'ChatGPT', 'url' => 'https://chatgpt.com/', 'title' => 'Open ChatGPT', 'param' => 'q'],
    ['label' => 'Claude', 'url' => 'https://claude.ai/new', 'title' => 'Open Claude', 'param' => 'q'],
    ['label' => 'Grok', 'url' => 'https://grok.com/', 'title' => 'Open Grok', 'param' => 'q'],
    ['label' => 'Perplexity', 'url' => 'https://www.perplexity.ai/search', 'title' => 'Open Perplexity', 'param' => 'q'],
    ['label' => 'Gemini', 'url' => 'https://gemini.google.com/app', 'title' => 'Open Gemini', 'param' => ''],
    ['label' => 'Google AI Mode', 'url' => 'https://www.google.com/search?udm=50', 'title' => 'Open Google AI Mode', 'param' => 'q'],
    ['label' => 'Meta AI', 'url' => 'https://meta.ai/', 'title' => 'Open Meta AI', 'param' => 'prompt'],
    ['label' => 'Copilot', 'url' => 'https://copilot.microsoft.com/', 'title' => 'Open Copilot', 'param' => ''],
    ['label' => 'Mistral', 'url' => 'https://chat.mistral.ai/chat', 'title' => 'Open Mistral', 'param' => 'q'],
    ['label' => 'Qwen', 'url' => 'https://chat.qwen.ai/', 'title' => 'Open Qwen', 'param' => ''],
    ['label' => 'DeepSeek', 'url' => 'https://chat.deepseek.com/', 'title' => 'Open DeepSeek', 'param' => 'q'],
    ['label' => 'Kimi', 'url' => 'https://www.kimi.com/', 'title' => 'Open Kimi', 'param' => 'q'],
    ['label' => 'GLM', 'url' => 'https://chat.z.ai/', 'title' => 'Open GLM', 'param' => 'q'],
    ['label' => 'Liquid AI', 'url' => 'https://playground.liquid.ai/chat', 'title' => 'Open Liquid AI', 'param' => ''],
    ['label' => 'LongCat', 'url' => 'https://longcat.ai/chat/', 'title' => 'Open LongCat', 'param' => ''],
    ['label' => 'Arcee', 'url' => 'https://platform.arcee.ai/playground', 'title' => 'Open Arcee', 'param' => ''],
];

$text = '';
$mode = 'article';
$sharedIncoming = isset($_GET['share'], $_POST['text'])
    && $_GET['share'] === '1'
    && $_SERVER['REQUEST_METHOD'] === 'POST'
    && is_string($_POST['text']);
if ($sharedIncoming) {
    $sharedText = str_replace(["\r\n", "\r"], "\n", trim((string) $_POST['text']));
    if ($sharedText !== '') {
        $text = mb_substr($sharedText, 0, (int) cfg('max_chars', 60000), 'UTF-8');
    }
}
$strength = 50;
$audienceLevels = audience_levels();
$audienceKeys = array_keys($audienceLevels);
$audienceIndex = isset($_POST['audience']) ? (int) post_string('audience') : 3;
if (!isset($audienceKeys[$audienceIndex])) {
    $audienceIndex = 3;
}
$audience = (string) $audienceKeys[$audienceIndex];
$error = '';
$result = null;
$originalResult = null;
$history = [];
$historyNotice = '';
$simplified = null;
$simplifiedResult = null;
$simplifyChanges = null;
$simplifyError = '';
$humanised = null;
$humaniseError = '';
$humaniseReport = [];
$audienceProblems = [];
$humanisedResult = null;
$rewriteApplied = '';
$simplifyAvailable = deepseek_available();
$sensitivityValue = isset($_POST['sensitivity'])
    ? max(0, min(100, (int) post_string('sensitivity')))
    : setting_sensitivity();
$simplifyAdjectiveStrength = isset($_POST['simplify_adjectives'])
    ? max(0, min(100, (int) post_string('simplify_adjectives')))
    : setting_simplify_adjectives();
$simplifyVerbStrength = isset($_POST['simplify_verbs'])
    ? max(0, min(100, (int) post_string('simplify_verbs')))
    : setting_simplify_verbs();
$dailyAiLimit = setting_daily_ai_limit();
$dailyCheckLimit = setting_daily_check_limit();
$sharePrompt = setting_share_prompt();
$audienceResult = null;
$audienceError = '';
$appliedAudience = '';
$uploadedName = '';
$uploadError = '';

/** Approximate list of descriptive words still present in a text. */
function likely_descriptive_words(string $text): array
{
    $common = [
        'robust', 'seamless', 'comprehensive', 'multifaceted', 'nuanced', 'pivotal', 'crucial',
        'valuable', 'significant', 'innovative', 'effective', 'efficient', 'important', 'essential',
        'key', 'clear', 'simple', 'complex', 'broad', 'deep', 'strong', 'detailed', 'useful',
        'helpful', 'major', 'minor', 'various', 'numerous', 'impactful', 'transformative',
        'sustainable', 'scalable', 'actionable', 'sophisticated', 'dedicated', 'unprecedented',
        'unparalleled', 'unwavering', 'tailored', 'indelible', 'profound', 'vibrant', 'rich',
        'insightful', 'meticulous',
    ];
    preg_match_all('~[\p{L}][\p{L}\'’\-]*~u', $text, $matches);
    $found = [];
    foreach ($matches[0] ?? [] as $word) {
        $lower = mb_strtolower((string) $word, 'UTF-8');
        if (in_array($lower, $common, true)
            || preg_match('~(?:ous|ful|ive|able|ible|al|ic|less|ary|ly|ed)$~u', $lower)) {
            $found[$lower] = true;
        }
    }
    return array_keys($found);
}

function text_word_changes(string $before, string $after): array
{
    $pattern = '~[\p{L}\p{N}][\p{L}\p{N}\'’\-]*~u';
    preg_match_all($pattern, $before, $oldMatches);
    preg_match_all($pattern, $after, $newMatches);
    $oldTokens = $oldMatches[0] ?? [];
    $newTokens = $newMatches[0] ?? [];

    $oldCounts = [];
    $oldWords = [];
    foreach ($oldTokens as $token) {
        $key = mb_strtolower((string) $token, 'UTF-8');
        $oldCounts[$key] = ($oldCounts[$key] ?? 0) + 1;
        $oldWords[$key] = (string) $token;
    }
    $newCounts = [];
    $newWords = [];
    foreach ($newTokens as $token) {
        $key = mb_strtolower((string) $token, 'UTF-8');
        $newCounts[$key] = ($newCounts[$key] ?? 0) + 1;
        $newWords[$key] = (string) $token;
    }

    $removed = [];
    $added = [];
    $stop = array_fill_keys([
        'the', 'a', 'an', 'and', 'or', 'but', 'of', 'in', 'on', 'at', 'to', 'for', 'from', 'with',
        'by', 'as', 'is', 'are', 'was', 'were', 'be', 'been', 'being', 'it', 'its', 'this', 'that',
        'these', 'those', 'he', 'she', 'they', 'them', 'his', 'her', 'their', 'we', 'our', 'you',
        'your', 'i', 'my', 'me', 'us', 'not', 'no', 'so', 'up', 'out', 'about', 'into', 'over',
        'after', 'before', 'more', 'most', 'can', 'could', 'would', 'should', 'will', 'may', 'might',
        'must', 'do', 'does', 'did', 'have', 'has', 'had', 'also', 'very', 'much', 'many', 'such',
        'only', 'just', 'other', 'some', 'any', 'each', 'both', 'either', 'neither', 'one', 'two',
        'three', 'first', 'last', 'when', 'where', 'why', 'how', 'which', 'who', 'whom', 'whose',
        'what', 'while', 'all', 'every', 'own', 'same', 'too', 'again', 'further', 'once', 'here',
        'there', 'through', 'during', 'without', 'within', 'between', 'among',
    ], true);

    foreach ($oldCounts as $key => $count) {
        if (isset($stop[$key])) {
            continue;
        }
        $extra = $count - ($newCounts[$key] ?? 0);
        for ($i = 0; $i < $extra; $i++) {
            $removed[] = $oldWords[$key];
        }
    }
    foreach ($newCounts as $key => $count) {
        if (isset($stop[$key])) {
            continue;
        }
        $extra = $count - ($oldCounts[$key] ?? 0);
        for ($i = 0; $i < $extra; $i++) {
            $added[] = $newWords[$key];
        }
    }

    $removed = array_values(array_unique($removed));
    $added = array_values(array_unique($added));

    $commonAdjectives = [
        'robust', 'seamless', 'comprehensive', 'pivotal', 'crucial', 'valuable', 'significant',
        'innovative', 'effective', 'efficient', 'important', 'essential', 'key', 'clear', 'simple',
        'complex', 'broad', 'deep', 'strong', 'detailed', 'useful', 'helpful', 'major', 'minor',
        'various', 'numerous', 'impactful', 'transformative', 'sustainable', 'scalable', 'actionable',
    ];
    $commonVerbs = [
        'provide', 'provides', 'provided', 'give', 'gives', 'giving', 'show', 'shows', 'showing',
        'use', 'uses', 'using', 'utilize', 'utilizes', 'utilized', 'facilitate', 'facilitates',
        'leverage', 'leverages', 'foster', 'fosters', 'demonstrate', 'demonstrates', 'underscore',
        'underscores', 'highlight', 'highlights', 'enhance', 'enhances', 'ensure', 'ensures', 'make',
        'makes', 'improve', 'improves', 'enable', 'enables', 'support', 'supports', 'achieve',
        'achieves', 'deliver', 'delivers', 'drive', 'drives', 'create', 'creates', 'build', 'builds',
        'offer', 'offers', 'present', 'presents', 'explain', 'explains', 'help', 'helps',
    ];
    $adjectiveCount = 0;
    $verbCount = 0;
    foreach ($removed as $word) {
        $lower = mb_strtolower($word, 'UTF-8');
        $isAdjective = in_array($lower, $commonAdjectives, true)
            || preg_match('~(?:ous|ful|ive|able|ible|al|ic|less|ary|ly)$~u', $lower)
            || (preg_match('~ed$~u', $lower) && !in_array($lower, $commonVerbs, true));
        if ($isAdjective) {
            $adjectiveCount++;
        } elseif (in_array($lower, $commonVerbs, true) || preg_match('~(?:ize|ise|ify|ate|en|ing)$~u', $lower)) {
            $verbCount++;
        }
    }

    return [
        'removed' => $removed,
        'added' => $added,
        'removed_count' => count($removed),
        'added_count' => count($added),
        'adjective_count' => $adjectiveCount,
        'verb_count' => $verbCount,
    ];
}

/** Decode a version-history field posted back by the page. */
function history_decode(string $raw): array
{
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [];
    }
    $out = [];
    foreach (array_slice($decoded, 0, 10) as $entry) {
        if (!is_array($entry) || !is_string($entry['text'] ?? null)) {
            continue;
        }
        $text = str_replace(["\r\n", "\r"], "\n", (string) $entry['text']);
        if (trim($text) === '' || chars($text) > (int) cfg('max_chars', 60000)) {
            continue;
        }
        $mode = (string) ($entry['mode'] ?? 'article');
        if (!in_array($mode, ['article', 'comment', 'summary'], true)) {
            $mode = 'article';
        }
        $out[] = [
            'label' => mb_substr(trim((string) ($entry['label'] ?? 'Version')), 0, 80, 'UTF-8'),
            'text' => $text,
            'score' => max(0, min(100, (int) ($entry['score'] ?? 0))),
            'words' => max(0, (int) ($entry['words'] ?? word_count($text))),
            'mode' => $mode,
            'type' => mb_substr((string) ($entry['type'] ?? ''), 0, 20, 'UTF-8'),
            'strength' => max(0, min(100, (int) ($entry['strength'] ?? 0))),
            'remaining' => array_slice(array_values(array_filter(
                (array) ($entry['remaining'] ?? []),
                static fn ($value): bool => is_string($value) && trim($value) !== ''
            )), 0, 6),
        ];
    }
    return $out;
}

function history_payload(array $history): string
{
    $json = json_encode(
        array_values($history),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    return is_string($json) ? $json : '[]';
}

function history_input(array $history): string
{
    return '<textarea name="history" hidden>' . e(history_payload($history)) . '</textarea>';
}

/** Add or update a version; the first version is kept when the log is full. */
function history_add(array $history, string $label, string $text, int $score, int $words, string $mode, array $extra = []): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    if (trim($text) === '') {
        return $history;
    }
    $entry = [
        'label' => mb_substr(trim($label), 0, 80, 'UTF-8') ?: 'Version',
        'text' => $text,
        'score' => max(0, min(100, $score)),
        'words' => max(0, $words),
        'mode' => $mode,
        'type' => mb_substr((string) ($extra['type'] ?? ''), 0, 20, 'UTF-8'),
        'strength' => max(0, min(100, (int) ($extra['strength'] ?? 0))),
        'remaining' => array_slice(array_values(array_filter(
            (array) ($extra['remaining'] ?? []),
            static fn ($value): bool => is_string($value) && trim($value) !== ''
        )), 0, 6),
    ];
    if ($history !== [] && end($history)['text'] === $text) {
        $history[count($history) - 1] = $entry;
        return $history;
    }
    $history[] = $entry;
    if (count($history) > 10) {
        array_splice($history, 1, 1);
    }
    return $history;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$sharedIncoming) {
    $action = post_string('action', 20);
    $mode = post_string('mode');
    if (!isset($modes[$mode])) {
        $mode = 'article';
    }
    $strength = (int) post_string('strength');
    $strength = max(0, min(100, $strength));
    if (!isset($_POST['strength'])) {
        $strength = 50;
    }
    $text = post_string('text');
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $history = history_decode(post_string('history'));
    $historyEvent = mb_substr(post_string('history_event', 20), 0, 20, 'UTF-8');
    $isRestore = $action === 'restore';
    $restoreIndex = (int) post_string('restore_index');
    $restoreError = '';
    if ($isRestore) {
        if (!isset($history[$restoreIndex])) {
            $restoreError = 'That version is no longer available. Reload the page and try again.';
        } else {
            $entry = $history[$restoreIndex];
            $text = $entry['text'];
            $mode = $entry['mode'];
            $history = array_slice($history, 0, $restoreIndex + 1);
            $historyNotice = 'Restored “' . $entry['label'] . '”. Later versions were removed from this log.';
        }
    }

    $file = $_FILES['upload'] ?? null;
    if (is_array($file) && (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $upload = read_text_upload($file, (int) cfg('max_chars', 60000));
        if ($upload['ok']) {
            $text = $upload['text'];
            $uploadedName = (string) $upload['name'];
        } else {
            $uploadError = $upload['error'];
        }
    }

    $trimmed = trim($text);
    if ($action === 'clean_marks' && $trimmed !== '') {
        $text = clean_provenance_text($text);
        $trimmed = trim($text);
        $historyNotice = 'Hidden marks removed from the text.';
        $action = '';
    }
    $isSimplifyAdjectives = $action === 'simplify_adjectives';
    $isSimplifyVerbs = $action === 'simplify_verbs';
    $isSimplify = $action === 'simplify' || $isSimplifyAdjectives || $isSimplifyVerbs;
    $simplifyTask = $isSimplifyAdjectives ? 'adjectives' : ($isSimplifyVerbs ? 'verbs' : 'both');
    $isHumanise = $action === 'humanise';
    $isAudience = $action === 'audience';
    $isAnalyse = !$isSimplify && !$isHumanise && !$isAudience && !$isRestore;

    if (!csrf_valid(post_string('csrf', 64))) {
        http_response_code(403);
        $error = 'This page has expired or cookies are blocked. Your text is still below — press the button again. If this keeps happening, allow cookies for this site.';
    } elseif ($isRestore && $restoreError !== '') {
        $error = $restoreError;
    } elseif ($uploadError !== '') {
        $error = $uploadError;
    } elseif ($trimmed === '') {
        // An intentionally empty check starts a clean page, not a new version of
        // the previous text. Drop the page-carried history so it cannot come back.
        $history = [];
        $historyNotice = '';
        $error = 'Paste or upload some text first — there is nothing to check yet.';
    } elseif (chars($text) > (int) cfg('max_chars', 60000)) {
        $error = 'That is longer than this tool handles. Trim it to about ' . number_format((int) cfg('max_chars', 60000)) . ' characters and try again.';
    } elseif (word_count($text) > (int) cfg('max_words', 12000)) {
        $error = 'That is longer than this tool handles. Trim it to about ' . number_format((int) cfg('max_words', 12000)) . ' words and try again.';
    } else {
        $checkQuota = ['allowed' => true];
        if ($isAnalyse || $isRestore) {
            $checkQuota = usage_limit_consume('check');
        }
        if (!$checkQuota['allowed']) {
            usage_limit_apply_http($checkQuota);
            $error = usage_limit_message('check');
        } else {
        $result = analyse_text($text, $mode, $sensitivityValue);
        $originalResult = $result;
        $currentEntry = [
            'label' => 'Original',
            'text' => $text,
            'score' => (int) $result['score'],
            'words' => (int) $result['words'],
            'mode' => $mode,
            'type' => 'original',
            'strength' => 0,
            'remaining' => [],
        ];

        if ($isRestore) {
            if ($history !== []) {
                $last = count($history) - 1;
                $history[$last]['score'] = (int) $result['score'];
                $history[$last]['words'] = (int) $result['words'];
            }
        } elseif ($isAnalyse && $historyEvent !== 'ai_fix') {
            if ($history === [] || end($history)['text'] !== $text) {
                $history = [$currentEntry];
            } else {
                $last = count($history) - 1;
                $history[$last]['score'] = (int) $result['score'];
                $history[$last]['words'] = (int) $result['words'];
            }
        } else {
            $history = array_values(array_filter(
                $history,
                static fn (array $entry): bool => ($entry['mode'] ?? '') === $mode
            ));
            if ($history === []) {
                $history = [$currentEntry];
            } elseif ($historyEvent !== 'ai_fix' && end($history)['text'] !== $text) {
                $history = history_add($history, 'Edited text', $text, (int) $result['score'], (int) $result['words'], $mode, ['type' => 'edited']);
            } else {
                $last = count($history) - 1;
                $history[$last]['score'] = (int) $result['score'];
                $history[$last]['words'] = (int) $result['words'];
            }
        }

        if ($isSimplify) {
            if (!$simplifyAvailable) {
                $simplifyError = 'The DeepSeek key is not configured on this server. Add DEEPSEEK_API_KEY or inc/config.local.php.';
            } else {
                $aiQuota = usage_limit_consume('ai');
                if (!$aiQuota['allowed']) {
                    usage_limit_apply_http($aiQuota);
                    $simplifyError = usage_limit_message('ai', $aiQuota);
                } else {
                $rewrite = humanise_locked($text, static fn (string $t): array => deepseek_simplify($t, [], $simplifyAdjectiveStrength, $simplifyVerbStrength, $simplifyTask));
                if ($rewrite['ok'] && $simplifyTask !== 'verbs' && trim($rewrite['text']) === trim($text)) {
                    $cut = simplify_cut_adjectives($text, $simplifyAdjectiveStrength);
                    if (trim($cut) !== trim($text)) {
                        $rewrite['text'] = $cut;
                    }
                }
                if ($rewrite['ok']) {
                    if (trim($rewrite['text']) === trim($text)) {
                        $simplifyError = 'The simplifier returned no change. Try again, or use AI fix on the individual highlights.';
                    } else {
                        $simplified = $rewrite;
                        $remainingDescriptive = array_values(array_intersect(
                            likely_descriptive_words($text),
                            likely_descriptive_words($simplified['text'])
                        ));
                        if ($simplifyTask !== 'verbs' && $remainingDescriptive !== [] && $simplifyAdjectiveStrength >= 40) {
                            $retry = humanise_locked($text, static fn (string $t): array => deepseek_simplify($t, $remainingDescriptive, $simplifyAdjectiveStrength, $simplifyVerbStrength, $simplifyTask));
                            if ($retry['ok'] && trim($retry['text']) !== trim($text) && trim($retry['text']) !== trim($simplified['text'])) {
                                $retryRemaining = array_values(array_intersect(
                                    likely_descriptive_words($text),
                                    likely_descriptive_words($retry['text'])
                                ));
                                if (count($retryRemaining) < count($remainingDescriptive)) {
                                    $simplified = $retry;
                                }
                            }
                        }
                        $simplifiedResult = analyse_text($simplified['text'], $mode, $sensitivityValue);
                        $simplifyChanges = text_word_changes($text, $simplified['text']);
                        $text = $simplified['text'];
                        $result = $simplifiedResult;
                        $rewriteApplied = 'simplify';
                    }
                } else {
                    $simplifyError = $rewrite['error'];
                }
                }
            }
        }

        if ($isHumanise) {
            if (!$simplifyAvailable) {
                $humaniseError = 'The DeepSeek key is not configured on this server. Add DEEPSEEK_API_KEY or inc/config.local.php.';
            } elseif ((int) $result['score'] === 0) {
                $humaniseError = 'This text already scores 0, so there is no AI-style signal for the humaniser to remove.';
            } else {
                $aiQuota = usage_limit_consume('ai');
                if (!$aiQuota['allowed']) {
                    usage_limit_apply_http($aiQuota);
                    $humaniseError = usage_limit_message('ai', $aiQuota);
                } else {
                // Several calls, so allow more than the usual time.
                @set_time_limit(240);
                $rewrite = humanise_text($text, $strength, $mode, $sensitivityValue);
                if ($rewrite['ok']) {
                    $humanised = $rewrite;
                    $humaniseReport = $rewrite['report'];
                    $humanisedResult = $rewrite['result'];
                    $text = $rewrite['text'];
                    $result = $humanisedResult;
                    $rewriteApplied = 'humanise';
                } else {
                    $humaniseError = $rewrite['error'];
                }
                }
            }
        }

        if ($isAudience) {
            if (!$simplifyAvailable) {
                $audienceError = 'The DeepSeek key is not configured on this server. Add DEEPSEEK_API_KEY or inc/config.local.php.';
            } else {
                $aiQuota = usage_limit_consume('ai');
                if (!$aiQuota['allowed']) {
                    usage_limit_apply_http($aiQuota);
                    $audienceError = usage_limit_message('ai', $aiQuota);
                } else {
                $rewrite = humanise_locked($text, static fn (string $t): array => deepseek_audience($t, $audience));
                if ($rewrite['ok']) {
                    $candidateText = trim($rewrite['text']);
                    if ($candidateText === '' || $candidateText === trim($text)) {
                        $audienceError = 'The reader-level rewrite returned no change. Try another level.';
                    } else {
                        // Missing numbers and names, or a big cut in length, count
                        // against a draft before its distance from the reader level.
                        $audienceFacts = static fn (string $draft): array => humanise_fact_problems($trimmed, $draft, []);
                        $audienceRank = static fn (string $draft): float => 5.0 * count($audienceFacts($draft)) + audience_distance($draft, $audience);
                        $bestText = $candidateText;
                        for ($audienceAttempt = 0; $audienceAttempt < 2; $audienceAttempt++) {
                            $feedback = trim(audience_readability_feedback($bestText, $audience) . ' ' . audience_style_feedback($bestText) . ' ' . implode(' ', $audienceFacts($bestText)));
                            if ($feedback === '') {
                                break;
                            }
                            $retry = humanise_locked($text, static fn (string $t): array => deepseek_audience($t, $audience, $feedback, $bestText));
                            $retryText = trim($retry['text']);
                            if (!$retry['ok'] || $retryText === '' || $audienceRank($retryText) >= $audienceRank($bestText)) {
                                break;
                            }
                            $bestText = $retryText;
                        }
                        $audienceProblems = $audienceFacts($bestText);

                        $candidateText = $bestText;
                        $audienceResult = analyse_text($candidateText, $mode, $sensitivityValue);
                        $appliedAudience = $audience;
                        $text = $candidateText;
                        $result = $audienceResult;
                        $rewriteApplied = 'audience';
                    }
                } else {
                    $audienceError = $rewrite['error'];
                }
                }
            }
        }

        if (!$isRestore) {
            if ($rewriteApplied === 'simplify') {
                $history = history_add($history, 'Simplified', $text, (int) $result['score'], (int) $result['words'], $mode, ['type' => 'simplify']);
            } elseif ($rewriteApplied === 'humanise') {
                $remaining = [];
                foreach (($humanisedResult['findings'] ?? []) as $remainingFinding) {
                    if (empty($remainingFinding['is_human'])) {
                        $remaining[] = (string) $remainingFinding['title'];
                    }
                }
                $history = history_add($history, 'Humanised', $text, (int) $result['score'], (int) $result['words'], $mode, [
                    'type' => 'humanise',
                    'strength' => (int) $strength,
                    'remaining' => $remaining,
                ]);
            } elseif ($rewriteApplied === 'audience') {
                $label = 'Reader level: ' . ($audienceLevels[$appliedAudience]['title'] ?? $appliedAudience);
                $history = history_add($history, $label, $text, (int) $result['score'], (int) $result['words'], $mode, ['type' => 'audience']);
            } elseif ($historyEvent === 'ai_fix' && $history !== [] && end($history)['text'] !== $text) {
                $history = history_add($history, 'AI fix', $text, (int) $result['score'], (int) $result['words'], $mode, ['type' => 'ai_fix']);
            }
        }
        }
    }
} elseif (!$sharedIncoming) {
    // Text shared from the phone's share sheet via the PWA Web Share Target.
    $sharedText = isset($_GET['text']) && is_string($_GET['text']) ? $_GET['text'] : '';
    if (trim($sharedText) !== '') {
        $text = str_replace(["\r\n", "\r"], "\n", trim($sharedText));
        if (chars($text) > (int) cfg('max_chars', 60000)) {
            $text = mb_substr($text, 0, (int) cfg('max_chars', 60000), 'UTF-8');
        }
        $mode = 'article';
    }

    $sample = get_one_of('sample', array_keys(sample_choices()), '');
    if ($sample !== '') {
        $choices = sample_choices();
        $text = sample_text($sample);
        $mode = $choices[$sample]['mode'];
    }
}

$modeLabel = $modes[$mode];
$charCount = chars($text);
$wordCount = word_count($text);

render_head('Detector', 'detector');
?>
<section class="hero">
    <p class="kicker">The best AI detector (and humaniser) on the internet to detect and reduce AI slop</p>
    <h1>Does this text sound like AI?</h1>
    <p class="lede">
        Paste or upload an article to detect if it contains AI - Apply fixes to remove signs of AI and make it read like it was from a real human.
    </p>
    <div class="hero-note">
        <strong>Signals, not proof.</strong>
        Style checks are wrong often enough that they should never be used as
        the only reason to accuse someone. The guide itself says so; this tool
        repeats it on every result.
    </div>
</section>

<section class="panel checker" id="check" aria-labelledby="check-heading">
    <h2 id="check-heading" class="sr-only">Check some text</h2>
    <form method="post" action="./#results" id="check-form" enctype="multipart/form-data">
        <?= history_input($history) ?>
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <input type="hidden" name="history_event" value="">
        <fieldset class="mode-field" aria-describedby="mode-help">
            <legend>What kind of text is this?</legend>
            <p id="mode-help" class="mode-intro">
                Different text types use different rules. Pick the closest match.
                Word patterns apply only in article mode.
            </p>
            <div class="segmented">
                <?php foreach ($modes as $key => $label): ?>
                    <input
                        type="radio"
                        name="mode"
                        id="mode-<?= e($key) ?>"
                        value="<?= e($key) ?>"
                        <?= $mode === $key ? 'checked' : '' ?>
                    >
                    <label for="mode-<?= e($key) ?>">
                        <span class="seg-label"><?= e($label) ?></span>
                        <span class="seg-note"><?= (int) $modeCounts[$key] ?> rules · <?= e($modeNotes[$key]) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="mode-hint" data-mode-hint aria-live="polite"><?= e($modeHints[$mode]) ?></p>
        </fieldset>

        <div class="field-head">
            <label for="text"><?= $rewriteApplied !== '' || count($history) > 1 ? 'Current text (edit or check again)' : 'Text to check' ?></label>
            <div class="field-tools">
                <span class="counter" data-counter aria-live="polite">
                    <?= number_format($wordCount) ?> words · <?= number_format($charCount) ?> characters
                </span>
                <button class="btn ghost small" type="button" data-copy-target="text" <?= trim($text) === '' ? 'disabled' : '' ?>><?= $rewriteApplied !== '' || count($history) > 1 ? 'Copy rewrite' : 'Copy text' ?></button>
                <button class="btn ghost small" type="submit" name="action" value="clean_marks" <?= trim($text) === '' ? 'disabled' : '' ?>>Remove hidden marks</button>
            </div>
        </div>
        <textarea
            id="text"
            name="text"
            rows="12"
            maxlength="<?= (int) cfg('max_chars', 60000) ?>"
            placeholder="Paste the text here, or choose a .txt/.md file below. Paragraphs, headings, Markdown, wikitext and reference markup are all fine — the more context, the better."
            aria-describedby="text-help"
            spellcheck="false"
        ><?= e($text) ?></textarea>
        <?php if ($sharedIncoming): ?>
            <input type="hidden" data-shared-prefill value="1">
        <?php endif; ?>
        <p id="text-help" class="field-help">
            Up to <?= number_format((int) cfg('max_chars', 60000)) ?> characters.
            Checks run on this server. The rewrite, humanise and AI-fix actions
            send the text to DeepSeek; nothing is stored either way.
        </p>
        <div class="samples">
            <span class="samples-label">Try an example:</span>
            <?php foreach (sample_choices() as $key => $choice): ?>
                <a class="sample-link" href="?sample=<?= e($key) ?>#check"><?= e($choice['label']) ?></a>
            <?php endforeach; ?>
        </div>

        <div class="share-panel" aria-labelledby="share-title">
            <h3 id="share-title">Send this text to another AI</h3>
            <textarea id="share-prompt" hidden><?= e($sharePrompt) ?></textarea>
            <div class="share-grid">
                <?php foreach ($shareTargets as $shareTarget): ?>
                    <a
                        class="share-btn"
                        href="<?= e($shareTarget['url']) ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                        data-share-ai
                        data-share-label="<?= e($shareTarget['label']) ?>"
                        data-share-param="<?= e($shareTarget['param'] ?? '') ?>"
                        aria-label="<?= e($shareTarget['title']) ?> in a new tab and copy the rewrite prompt"
                    ><?= e($shareTarget['label']) ?></a>
                <?php endforeach; ?>
                <button
                    class="share-btn share-copy-btn"
                    type="button"
                    data-web-share
                    aria-label="Share the rewrite prompt and current text"
                >Share</button>
            </div>
            <p class="share-status" data-share-status role="status" aria-live="polite"></p>
        </div>

        <div class="upload-field">
            <label for="upload">Or upload a text file</label>
            <input type="file" id="upload" name="upload" accept=".txt,.md,.markdown,text/plain,text/markdown" aria-describedby="upload-help">
            <p id="upload-help" class="field-help">
                .txt, .md or .markdown, up to 512 KB. A file replaces the pasted text.
                The upload is read once and not stored.
            </p>
            <?php if ($uploadedName !== ''): ?>
                <p class="upload-loaded">Loaded <strong><?= e($uploadedName) ?></strong>.</p>
            <?php endif; ?>
        </div>

        <div class="tuning-panel sensitivity-panel">
            <div class="tuning-head">
                <label for="sensitivity">Detection sensitivity</label>
                <output id="sensitivity-out" data-strength-out><?= (int) $sensitivityValue ?>/100</output>
            </div>
            <input
                type="range"
                id="sensitivity"
                name="sensitivity"
                min="0"
                max="100"
                step="5"
                value="<?= (int) $sensitivityValue ?>"
                data-strength
                data-strength-plain
                aria-describedby="sensitivity-help"
            >
            <p id="sensitivity-help" class="tuning-help">At 50, about 1 in 35 human texts scores 55 or more. At 100 it is about 1 in 18; at 0, about 1 in 150.</p>
        </div>

        <div class="form-actions">
            <button class="btn primary" type="submit">Check the text</button>
            <a class="btn ghost" href="./" title="Clear the text and start a new check">Clear / new check</a>
        </div>
        <div class="humanise-panel">
            <div class="humanise-head">
                <label for="strength">Humaniser strength</label>
                <output id="strength-out" for="strength" data-strength-out><?= (int) $strength ?>/100 · <?= e(humanise_label((int) $strength)) ?></output>
            </div>
            <input
                type="range"
                id="strength"
                name="strength"
                min="0"
                max="100"
                step="5"
                value="<?= (int) $strength ?>"
                data-strength
                aria-describedby="humanise-help"
            >
            <div class="humanise-scale" aria-hidden="true">
                <span>Light</span>
                <span>Medium</span>
                <span>Full</span>
            </div>
            <div class="humanise-actions">
                <button
                    class="btn primary"
                    type="submit"
                    name="action"
                    value="humanise"
                    formaction="./#humanise"
                    <?= $simplifyAvailable ? '' : 'disabled title="The DeepSeek key is not configured on this server."' ?>
                >Humanise</button>
                <p id="humanise-help" class="humanise-help">Light edits only the flagged sentences. Medium changes as few sentences as it can. Full changes as many as it can. Up to <?= number_format(humanise_options()['max_chars']) ?> characters; it writes several versions of each sentence and checks the ones it uses, so allow about a minute.</p>
            </div>
        </div>
        <div class="tuning-panel simplifier-panel">
            <div class="tuning-head">
                <span>Simplifier</span>
                <span class="tuning-sub">Each pass runs independently.</span>
            </div>
            <div class="simplifier-row">
                <label for="simplify-adjectives">Adjectives &amp; adverbs</label>
                <input
                    type="range"
                    id="simplify-adjectives"
                    name="simplify_adjectives"
                    min="0"
                    max="100"
                    step="5"
                    value="<?= (int) $simplifyAdjectiveStrength ?>"
                    data-strength
                    data-strength-plain
                >
                <output id="simplify-adjectives-out" data-strength-out><?= (int) $simplifyAdjectiveStrength ?>/100</output>
                <button
                    class="btn primary"
                    type="submit"
                    name="action"
                    value="simplify_adjectives"
                    formaction="./#simplify"
                    <?= $simplifyAvailable ? '' : 'disabled title="The DeepSeek key is not configured on this server."' ?>
                >Remove adjectives &amp; adverbs</button>
            </div>
            <div class="simplifier-row">
                <label for="simplify-verbs">Verbs</label>
                <input
                    type="range"
                    id="simplify-verbs"
                    name="simplify_verbs"
                    min="0"
                    max="100"
                    step="5"
                    value="<?= (int) $simplifyVerbStrength ?>"
                    data-strength
                    data-strength-plain
                >
                <output id="simplify-verbs-out" data-strength-out><?= (int) $simplifyVerbStrength ?>/100</output>
                <button
                    class="btn ghost"
                    type="submit"
                    name="action"
                    value="simplify_verbs"
                    formaction="./#simplify"
                    <?= $simplifyAvailable ? '' : 'disabled title="The DeepSeek key is not configured on this server."' ?>
                >Simplify verbs</button>
            </div>
            <p class="tuning-help">These sliders guide the DeepSeek simplifier; they do not change the detection score.</p>
        </div>
        <div class="audience-panel" id="audience-panel">
            <div class="audience-head">
                <label for="audience">Make this read like…</label>
                <output for="audience" data-audience-out><?= e($audienceLevels[$audience]['title']) ?></output>
            </div>
            <input
                type="range"
                id="audience"
                name="audience"
                min="0"
                max="5"
                step="1"
                value="<?= (int) $audienceIndex ?>"
                data-audience
                data-audience-labels="<?= e(json_encode(array_column($audienceLevels, 'title'), JSON_UNESCAPED_UNICODE)) ?>"
                aria-describedby="audience-help"
            >
            <div class="audience-scale" aria-hidden="true">
                <span>5</span><span>10</span><span>15</span><span>20</span><span>Pro</span><span>Uni</span>
            </div>
            <div class="audience-actions">
                <button
                    class="btn primary"
                    type="submit"
                    name="action"
                    value="audience"
                    formaction="./#results"
                    <?= $simplifyAvailable ? '' : 'disabled title="The DeepSeek key is not configured on this server."' ?>
                >Rewrite for this reader</button>
                <p id="audience-help" class="humanise-help">Rewrites for the selected reading level. It keeps facts and citations in place; check them before using it.</p>
            </div>
        </div>
        <?php if ($simplifyAvailable): ?>
            <p class="rewrite-hint">Check facts before using the result.</p>
        <?php else: ?>
            <p class="rewrite-hint">Rewrites are unavailable: no DeepSeek key is configured on this server.</p>
        <?php endif; ?>
        <p class="field-help">
            Free daily limits:
            <?= $dailyCheckLimit === 0 ? 'unlimited checks' : number_format($dailyCheckLimit) . ' checks' ?>,
            <?= $dailyAiLimit === 0 ? 'unlimited AI actions' : number_format($dailyAiLimit) . ' AI actions' ?> per visitor.
            <?php if ($isAdmin): ?><strong>You are signed in as admin, so your checks and AI actions are unlimited.</strong><?php endif; ?>
            AI actions include simplify, humanise, reader level and AI fix.
        </p>
    </form>

    <?php if ($error !== ''): ?>
        <p class="alert" role="alert"><?= e($error) ?></p>
    <?php endif; ?>
</section>

<?php if ($result !== null): ?>
<section class="results" id="results" aria-labelledby="results-title">
    <div class="results-heading">
        <p class="kicker">Your result</p>
        <h2 id="results-title" tabindex="-1">AI-signal report</h2>
        <p class="results-sub">
            Checked as <strong><?= e($modeLabel) ?></strong>
            · <?= number_format((int) $result['words']) ?> words
            · <?= (int) $result['checked'] ?> automatic checks
            · <?= (int) $result['duration_ms'] ?> ms
            · rulebook v<?= e((string) cfg('rulebook_version', '2.0.0')) ?>
        </p>
    </div>

    <?php if ($rewriteApplied !== '' && $originalResult !== null): ?>
        <div class="rewrite-applied" role="status">
            <p>
                <strong>Showing the <?= $rewriteApplied === 'simplify' ? 'simplified' : ($rewriteApplied === 'humanise' ? 'humanised' : 'reader-level') ?> version<?= $rewriteApplied === 'audience' && isset($audienceLevels[$appliedAudience]) ? ' for ' . e($audienceLevels[$appliedAudience]['title']) : '' ?>.</strong>
                Previous AI signal <strong><?= (int) $originalResult['score'] ?></strong>
                → <strong><?= (int) $result['score'] ?></strong>.
            </p>
            <a class="btn ghost small" href="#history">Version history</a>
        </div>
        <?php $toCheck = $rewriteApplied === 'humanise' ? (array) ($humaniseReport['problems'] ?? []) : $audienceProblems; ?>
        <?php if ($toCheck !== []): ?>
            <div class="alert" role="status">
                <strong>Compare these points with your original:</strong>
                <ul>
                    <?php foreach ($toCheck as $problem): ?>
                        <li><?= e($problem) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="score-panel band-<?= e($result['band']['key']) ?>">
        <?= render_gauge($result) ?>
        <div class="score-copy">
            <p class="eyebrow">AI-signal score</p>
            <h2 class="band-title"><?= e($result['band']['label']) ?></h2>
            <p class="band-summary"><?= e($result['band']['summary']) ?></p>
            <?php if (human_percent_text($result['human_percent']) !== ''): ?>
                <p class="human-compare"><?= e(human_percent_text($result['human_percent'])) ?></p>
            <?php endif; ?>
            <?= render_score_parts($result) ?>
            <p class="score-detail">
                <?= (int) $result['fired'] ?> rule<?= $result['fired'] === 1 ? '' : 's' ?> fired
                <?php if ($result['top_category'] !== ''): ?>
                    · strongest area: <strong><?= e($result['top_category']) ?></strong>
                <?php endif; ?>
                · confidence: <strong><?= e($result['confidence']) ?></strong>
            </p>
            <p class="confidence-note"><?= e($result['confidence_note']) ?></p>
        </div>

    <?php if ($history !== []): ?>
        <section class="version-card score-history" id="history" aria-labelledby="history-title">
            <div class="section-head">
                <h3 id="history-title">Version history</h3>
                <p class="section-note">Each rewrite and its AI-signal score. Restore an earlier version to continue from it.</p>
            </div>
            <?php if ($historyNotice !== ''): ?>
                <p class="version-notice" role="status"><?= e($historyNotice) ?></p>
            <?php endif; ?>
            <form method="post" action="./#history" class="version-form">
                <?= history_input($history) ?>
                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="mode" value="<?= e($mode) ?>">
                <ol class="version-list">
                    <?php
                    $historyCount = count($history);
                    foreach ($history as $historyIndex => $historyEntry):
                        $isCurrent = $historyIndex === $historyCount - 1;
                        $historyBand = score_band((int) $historyEntry['score']);
                        $delta = $historyIndex > 0 ? (int) $historyEntry['score'] - (int) $history[$historyIndex - 1]['score'] : null;
                        $entryType = (string) ($historyEntry['type'] ?? '');
                        $isHumaniseEntry = $entryType === 'humanise';
                        $previousEntry = $historyIndex > 0 ? $history[$historyIndex - 1] : null;
                        $previousWords = $previousEntry !== null ? (int) $previousEntry['words'] : null;
                        $previousScore = $previousEntry !== null ? (int) $previousEntry['score'] : null;
                        $remainingFindings = array_slice((array) ($historyEntry['remaining'] ?? []), 0, 4);
                        ?>
                        <li class="version-item<?= $isCurrent ? ' is-current' : '' ?>"<?= $isCurrent && $isHumaniseEntry && $humaniseError === '' ? ' id="humanise"' : '' ?>>
                            <span class="version-marker" aria-hidden="true"></span>
                            <div class="version-body">
                                <div class="version-top">
                                    <strong class="version-label"><?= e($historyEntry['label']) ?></strong>
                                    <span class="version-score"><?= (int) $historyEntry['score'] ?>/100</span>
                                </div>
                                <p class="version-meta">
                                    <?= e($historyBand['label']) ?>
                                    · <?= number_format((int) $historyEntry['words']) ?> words
                                    <?php if ($delta !== null && $delta !== 0): ?>
                                        · <span class="version-delta <?= $delta > 0 ? 'is-worse' : 'is-better' ?>"><?= $delta > 0 ? '+' : '' ?><?= $delta ?></span>
                                    <?php endif; ?>
                                </p>
                                <?php if ($isHumaniseEntry && $isCurrent): ?>
                                    <div class="version-details">
                                        <p class="version-strength">
                                            DeepSeek humaniser · strength <?= (int) ($historyEntry['strength'] ?? 0) ?>/100
                                            (<?= e(humanise_label((int) ($historyEntry['strength'] ?? 0))) ?>)
                                        </p>
                                        <?php if ($previousWords !== null && $previousScore !== null): ?>
                                            <p class="version-stats">
                                                <?= number_format($previousWords) ?> words → <strong><?= number_format((int) $historyEntry['words']) ?></strong> words
                                                · AI signal <strong><?= $previousScore ?></strong> → <strong><?= (int) $historyEntry['score'] ?></strong>
                                            </p>
                                        <?php endif; ?>
                                        <?php if ($humaniseReport !== []): ?>
                                            <p class="rewrite-note">
                                                Names and numbers were checked against your original.
                                                <?php if ((int) $humaniseReport['locked'] > 0): ?>
                                                    <?= (int) $humaniseReport['locked'] ?> quotation<?= (int) $humaniseReport['locked'] === 1 ? ', link or citation was' : 's, links or citations were' ?> kept word for word.
                                                <?php endif; ?>
                                                <?php if (empty($humaniseReport['checked'])): ?>
                                                    The meaning check did not finish, so compare the two versions.
                                                <?php elseif ($humaniseReport['problems'] === []): ?>
                                                    A separate check found no change in meaning, but it can miss one, so compare the two versions yourself.
                                                <?php endif; ?>
                                            </p>
                                        <?php endif; ?>
                                        <?php if ($remainingFindings !== []): ?>
                                            <p class="rewrite-note">
                                                <strong>Still flagged in this rewrite:</strong> <?= e(implode('; ', $remainingFindings)) ?>.
                                                The humaniser targets style; citation, markup and structural checks can remain.
                                            </p>
                                        <?php else: ?>
                                            <p class="rewrite-note"><strong>No automated rule now fires on this rewrite.</strong></p>
                                        <?php endif; ?>
                                        <p class="rewrite-note">
                                            The score shown is this page’s checks run on the rewrite, not proof of authorship.
                                            The model was told not to invent facts; verify every name, number and citation.
                                            A humanised draft is still machine-assisted — disclose it where required.
                                        </p>
                                        <p class="rewrite-note"><a href="#text">View and edit the current text</a>.</p>
                                    </div>
                                <?php elseif ($isHumaniseEntry && ($historyEntry['strength'] ?? 0) > 0): ?>
                                    <p class="version-meta">Humaniser strength <?= (int) $historyEntry['strength'] ?>/100</p>
                                <?php endif; ?>
                            </div>
                            <?php if ($isCurrent): ?>
                                <span class="version-current">Current</span>
                            <?php else: ?>
                                <button class="btn ghost small" type="submit" name="restore_index" value="<?= (int) $historyIndex ?>">Restore</button>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </form>
            <p class="version-note">This history is carried in the page only; it is not stored on the server. Restoring an earlier version removes later steps.</p>
        </section>
    <?php endif; ?>
    </div>

    <?php if ($audienceError !== ''): ?>
        <p class="alert" id="audience-error" role="alert"><?= e($audienceError) ?></p>
    <?php endif; ?>

    <?php if ($humaniseError !== ''): ?>
        <p class="alert" id="humanise" role="alert"><?= e($humaniseError) ?></p>
    <?php endif; ?>

    <?php if ($simplifyError !== ''): ?>
        <p class="alert simplify-alert" id="simplify" role="alert"><?= e($simplifyError) ?></p>
    <?php endif; ?>

    <?php if ($simplified !== null): ?>
        <?php
        $originalWords = (int) ($originalResult['words'] ?? word_count($text));
        $newWords = word_count($simplified['text']);
        $change = $originalWords > 0 ? (int) round((1 - $newWords / $originalWords) * 100) : 0;
        ?>
        <section class="card rewrite-card" id="simplify" aria-labelledby="rewrite-title">
            <div class="section-head">
                <h3 id="rewrite-title">Simplified version</h3>
                <p class="section-note">DeepSeek rewrite · adjectives and adverbs removed, verbs simplified</p>
            </div>
            <p class="rewrite-stats">
                <?= number_format($originalWords) ?> words → <strong><?= number_format($newWords) ?></strong> words
                <?php if ($change > 0): ?>(<?= $change ?>% shorter)<?php elseif ($change < 0): ?>(<?= abs($change) ?>% longer)<?php endif; ?>
                <?php if ($simplifiedResult !== null): ?>
                    · AI signal <strong><?= (int) $originalResult['score'] ?></strong> → <strong><?= (int) $simplifiedResult['score'] ?></strong>
                <?php endif; ?>
            </p>
            <?php if ($simplifyChanges !== null): ?>
                <div class="word-changes">
                    <div class="simplify-counts">
                        <div><strong><?= (int) $simplifyChanges['adjective_count'] ?></strong><span>adjectives/adverbs removed</span></div>
                        <div><strong><?= (int) $simplifyChanges['verb_count'] ?></strong><span>verbs simplified</span></div>
                    </div>
                    <?php if ($simplifyChanges['adjective_count'] === 0 && $simplifyChanges['verb_count'] === 0): ?>
                        <p class="muted">No adjective, adverb or verb change detected; other words, punctuation or casing may differ.</p>
                    <?php endif; ?>
                    <p class="field-help">Counted from the changed words; this is not a full grammatical parser.</p>
                    <p class="field-help">Strictness used for this rewrite: adjectives/adverbs <?= (int) $simplifyAdjectiveStrength ?>/100, verbs <?= (int) $simplifyVerbStrength ?>/100.</p>
                </div>
            <?php endif; ?>
            <div class="rewrite-location">
                <strong>This rewrite is now the current text.</strong>
                <a href="#text">View and edit it in the text box</a>.
            </div>
            <p class="rewrite-note">
                This is a machine rewrite and can change meaning. Check names, numbers,
                quotations and citations against the original before using it.
            </p>
        </section>
    <?php endif; ?>

    <?php if ($audienceResult !== null && $rewriteApplied === 'audience'): ?>
        <?php
        $audienceWords = word_count($text);
        $audienceChange = (int) ($originalResult['words'] ?? 0) > 0
            ? (int) round((1 - $audienceWords / (int) $originalResult['words']) * 100)
            : 0;
        $audienceMeta = $audienceLevels[$appliedAudience] ?? $audienceLevels['20'];
        $audienceProfile = audience_readability_profile($text);
        $audienceTarget = $audienceMeta['grade'] ?? null;
        ?>
        <section class="card rewrite-card" id="audience-result" aria-labelledby="audience-title">
            <div class="section-head">
                <h3 id="audience-title">Reader-level rewrite</h3>
                <p class="section-note">DeepSeek rewrite · for <?= e($audienceMeta['title']) ?></p>
            </div>
            <p class="rewrite-stats">
                <?= number_format((int) $originalResult['words']) ?> words → <strong><?= number_format($audienceWords) ?></strong> words
                <?php if ($audienceChange > 0): ?>(<?= $audienceChange ?>% shorter)<?php elseif ($audienceChange < 0): ?>(<?= abs($audienceChange) ?>% longer)<?php endif; ?>
                · AI signal <strong><?= (int) $originalResult['score'] ?></strong> → <strong><?= (int) $audienceResult['score'] ?></strong>
                · Readability: grade <strong><?= number_format((float) $audienceProfile['grade'], 1) ?></strong>
                · <?= number_format((float) $audienceProfile['sentence_words'], 1) ?> words per sentence
            </p>
            <?php if ($audienceTarget !== null && (float) $audienceProfile['grade'] > (float) $audienceTarget + 1.0): ?>
                <p class="alert">This version is still above the target grade of <?= number_format((float) $audienceTarget, 1) ?>; it was simplified, but the remaining content is too advanced for that reader level.</p>
            <?php endif; ?>
            <div class="rewrite-location">
                <strong>This rewrite is now the current text.</strong>
                <a href="#text">View and edit it in the text box</a>.
            </div>
            <p class="rewrite-note">
                This is a machine rewrite for a reading level, not a guarantee of comprehension.
                Check names, numbers, quotations and citations against the original before using it.
            </p>
        </section>
    <?php endif; ?>

    <?php
    $sentenceSeries = $result['sentence_series'] ?? [];
    if (count($sentenceSeries) >= 2):
        $rhythmCategories = [];
        foreach ($sentenceSeries as $sentencePoint) {
            $rhythmCategories[$sentencePoint['category']] = $sentencePoint['category_label'];
        }
        ?>
        <section class="card rhythm-card" aria-labelledby="rhythm-title">
            <div class="section-head">
                <h3 id="rhythm-title">Sentence rhythm</h3>
                <p class="section-note">Each bubble is a sentence. Height is its word count; bubble size is the weighted signal in that sentence.</p>
            </div>
            <div class="chart-legend" aria-hidden="true">
                <?php foreach ($rhythmCategories as $catKey => $catLabel): ?>
                    <span class="legend-item"><span class="swatch <?= e(cat_class((string) $catKey)) ?>"></span><?= e((string) $catLabel) ?></span>
                <?php endforeach; ?>
                <span class="legend-item"><span class="swatch chart-band-swatch"></span>8–20 word band</span>
            </div>
            <div class="chart-wrap">
                <canvas id="sentence-chart" role="img" aria-label="Sentence lengths across the text. Each bubble is one sentence; higher bubbles are longer sentences and larger bubbles carry more weighted signal."></canvas>
            </div>
            <p class="chart-note">The shaded band is the 8–20 word range. Dots in the band with little spread are the uniformity signal; larger bubbles mark sentences with more findings. Hover or tap a bubble for the sentence and rules.</p>
            <details class="chart-table">
                <summary>Sentence data (table)</summary>
                <div class="table-scroll">
                    <table>
                        <thead><tr><th scope="col">#</th><th scope="col">Words</th><th scope="col">Hits</th><th scope="col">Weighted</th><th scope="col">Main category</th><th scope="col">Sentence</th></tr></thead>
                        <tbody>
                            <?php foreach ($sentenceSeries as $sentencePoint): ?>
                                <tr>
                                    <td><?= (int) $sentencePoint['index'] ?></td>
                                    <td><?= (int) $sentencePoint['length'] ?></td>
                                    <td><?= (int) $sentencePoint['hits'] ?></td>
                                    <td><?= e((string) $sentencePoint['points']) ?></td>
                                    <td><?= e((string) $sentencePoint['category_label']) ?></td>
                                    <td><?= e((string) $sentencePoint['sentence']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
            <script type="application/json" id="sentence-series-data"><?= json_encode($sentenceSeries, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
        </section>
        <script src="<?= e(asset('vendor/chart.umd.min.js')) ?>" defer></script>
    <?php endif; ?>

    <?= render_sections($mode === 'article' ? analyse_sections($text, $mode, $sensitivityValue) : [], (int) $result['score']) ?>

    <div class="report-cols">
        <section class="card" aria-labelledby="cats-title">
            <h3 id="cats-title">Where the signals are</h3>
            <?= render_category_bars($result) ?>
        </section>
        <section class="card" aria-labelledby="meaning-title">
            <h3 id="meaning-title">What this means</h3>
            <p>
                For articles, the score blends two checks. The rules add up the
                signs found, and human-writing signals pull them down. Word patterns
                compare the word choice with known human and AI texts. The score is
                <em>not</em> a probability that AI wrote the text.
            </p>
            <p>
                At sensitivity 50 with the standard settings, about 1 in 35 human
                texts scores 55 or more. For college essays and research abstracts it
                is closer to 1 in 10. AI text is missed too, most often when it is
                under 100 words, written in a relaxed voice or carefully edited.
            </p>
            <p class="small muted">
                Treat a high score as a prompt to read closely and check sources —
                never as evidence on its own.
            </p>
        </section>
    </div>

    <section class="card findings-panel" aria-labelledby="findings-title">
        <div class="section-head">
            <h3 id="findings-title">Signals found</h3>
            <p class="section-note">Strongest first. Open a card to see the matches and what to do.</p>
        </div>
        <?= render_findings($result) ?>
    </section>

    <section class="card text-panel" aria-labelledby="text-title">
        <div class="section-head">
            <h3 id="text-title">Highlighted text</h3>
            <p class="section-note">Hover a highlight for details; click or tap to edit it. AI fix is available for a single phrase.</p>
        </div>
        <div class="legend" aria-hidden="true">
            <?php foreach ($result['categories'] as $cat): ?>
                <?php if ($cat['id'] === 'context' || $cat['id'] === 'human' || $cat['points'] <= 0) { continue; } ?>
                <span class="legend-item"><span class="swatch <?= e(cat_class($cat['id'])) ?>"></span><?= e($cat['label']) ?></span>
            <?php endforeach; ?>
        </div>
        <details class="text-box" open>
            <summary>Show the marked-up text</summary>
            <?= render_marked_text($text, $result['highlights']) ?>
        </details>

        <div id="segment-popover" class="segment-popover" hidden data-mode="<?= e($mode) ?>">
            <p class="segment-title" data-segment-title></p>
            <p class="segment-advice" data-segment-advice></p>
            <div class="segment-quick" data-segment-quick hidden></div>
            <div class="segment-actions">
                <button class="btn ghost small" type="button" data-segment-edit>Edit this part</button>
                <?php if ($simplifyAvailable): ?>
                    <button class="btn primary small" type="button" data-segment-ai>AI fix</button>
                <?php endif; ?>
            </div>
        </div>

        <dialog id="segment-dialog" class="segment-dialog" aria-labelledby="segment-dialog-title">
            <h3 id="segment-dialog-title">Edit highlighted phrase</h3>
            <div class="segment-context">
                <p class="segment-preview-label">Before</p>
                <p class="segment-before" data-segment-before></p>
                <p class="segment-preview-label">After</p>
                <p class="segment-after" data-segment-after></p>
            </div>
            <p class="segment-hint">AI fix fills this field with a suggestion. Review or edit it, then click <strong>Apply &amp; re-check</strong>.</p>
            <label for="segment-input">Replacement text</label>
            <textarea id="segment-input" rows="4"></textarea>
            <p class="segment-status" data-segment-status aria-live="polite"></p>
            <div class="segment-dialog-actions">
                <?php if ($simplifyAvailable): ?>
                    <button class="btn ghost small" type="button" data-dialog-ai>AI fix</button>
                <?php endif; ?>
                <button class="btn ghost small" type="button" data-segment-alt hidden>Another suggestion</button>
                <button class="btn ghost small" type="button" data-segment-cancel>Cancel</button>
                <button class="btn primary small" type="button" data-segment-apply>Apply &amp; re-check</button>
            </div>
        </dialog>
    </section>

    <?= render_checked($result, $mode) ?>

    <p class="disclaimer">
        <strong>Please remember:</strong> the guide’s own authors warn that AI
        detectors have non-trivial error rates and that people are bad at this
        too. A high score is not evidence of misconduct. A low score is not proof
        of human authorship.
    </p>
</section>
<?php endif; ?>

<section class="how-strip" aria-label="What the checker covers">
    <div class="how-item">
        <strong><?= (int) $autoCount ?></strong>
        <span>automatic checks</span>
    </div>
    <div class="how-item">
        <strong><?= count($book['manual']) ?></strong>
        <span>context-only signs</span>
    </div>
    <div class="how-item">
        <strong>0</strong>
        <span>things stored</span>
    </div>
</section>
<?php render_foot(); ?>
