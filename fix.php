<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/detector.php';
require __DIR__ . '/inc/deepseek.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function fix_error(string $message, int $status = 400): void
{
    http_response_code($status);
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fix_error('POST required.', 405);
}

$text = post_string('text');
$text = str_replace(["\r\n", "\r"], "\n", $text);
$start = (int) post_string('start');
$end = (int) post_string('end');
$ruleTitle = trim(post_string('rule'));
$mode = post_string('mode');
if (!in_array($mode, ['article', 'comment', 'summary'], true)) {
    $mode = 'article';
}

if ($text === '' || chars($text) > 6000) {
    fix_error('The text is empty or longer than 6,000 characters.', 422);
}
$length = chars($text);
if ($start < 0 || $end <= $start || $end > $length) {
    fix_error('The selected phrase is out of range.', 422);
}
$fragment = mb_substr($text, $start, $end - $start, 'UTF-8');
if (trim($fragment) === '' || chars($fragment) > 500) {
    fix_error('The selected phrase is empty or too long.', 422);
}

if (!deepseek_available()) {
    fix_error('The DeepSeek key is not configured on this server.', 503);
}

$system = <<<'PROMPT'
You are a copy editor improving a phrase that an AI-writing detector has already flagged. Return ONLY valid JSON with this shape:
{"replacement":"a drop-in replacement for the selected fragment","alternatives":["another drop-in replacement","a third option"],"reason":"one short sentence"}

Rules:
- The replacement must replace ONLY the selected fragment, not the surrounding sentence or the whole text.
- It MUST be different from the selected fragment. Do not echo the fragment.
- Give 1-3 alternatives, each also a drop-in replacement for the same fragment.
- Preserve the exact meaning and every fact, name, number, quotation, citation and URL.
- Replace inflated words with ordinary ones and simplify the grammar where needed.
- Do not invent details, examples, names or numbers.
- Keep the grammatical role of the fragment so the sentence still reads correctly.
- If the fragment is a proper name, quotation, number or citation that cannot be changed safely, return {"replacement":"","alternatives":[],"reason":"cannot safely change"}.
- No markdown fences and no explanation outside the JSON.
PROMPT;

$user = "Full text:\n" . $text . "\n\nSelected fragment:\n" . $fragment . "\n\nRule the editor flagged:\n" . ($ruleTitle !== '' ? $ruleTitle : 'AI-style phrasing');

$reply = deepseek_request($system, $user, 900, 0.7);
if (!$reply['ok']) {
    fix_error($reply['error'], 502);
}

$raw = trim($reply['text']);
$first = strpos($raw, '{');
$last = strrpos($raw, '}');
$decoded = ($first !== false && $last !== false) ? json_decode(substr($raw, $first, $last - $first + 1), true) : null;
if (!is_array($decoded)) {
    fix_error('DeepSeek returned an invalid suggestion. Try again.', 502);
}

$original = trim($fragment);
$options = [];
foreach (array_merge([$decoded['replacement'] ?? ''], (array) ($decoded['alternatives'] ?? [])) as $candidate) {
    if (!is_string($candidate)) {
        continue;
    }
    $candidate = trim($candidate);
    if ($candidate === '' || $candidate === $original) {
        continue;
    }
    if (chars($candidate) > 500) {
        continue;
    }
    $options[$candidate] = true;
}
$options = array_keys($options);
if ($options === []) {
    fix_error('DeepSeek did not find different wording for that phrase. Try selecting a shorter phrase, or edit it manually.', 422);
}

echo json_encode([
    'ok' => true,
    'suggestion' => $options[0],
    'alternatives' => array_slice($options, 1, 3),
    'reason' => (string) ($decoded['reason'] ?? ''),
], JSON_UNESCAPED_UNICODE);
