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
You are a copy editor. Rewrite ONLY the selected fragment of the user's text so it reads more plainly and less like AI-generated writing.

Rules:
- Return only the replacement for the selected fragment. Do not return the whole text, a preamble, or quotes around the replacement.
- Preserve the exact meaning and every fact, name, number, citation and URL.
- Replace inflated words with ordinary ones and simplify the grammar when needed.
- Do not invent details, examples, names or numbers.
- If the fragment is already plain, return it unchanged.
- Keep it approximately the same length unless shortening is natural.
PROMPT;

$user = "Full text:\n" . $text . "\n\nSelected fragment:\n" . $fragment . "\n\nRule the editor flagged:\n" . ($ruleTitle !== '' ? $ruleTitle : 'AI-style phrasing');

$reply = deepseek_request($system, $user, 800, 0.3);
if (!$reply['ok']) {
    fix_error($reply['error'], 502);
}

echo json_encode([
    'ok' => true,
    'suggestion' => $reply['text'],
], JSON_UNESCAPED_UNICODE);
