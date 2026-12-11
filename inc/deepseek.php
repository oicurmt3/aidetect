<?php
declare(strict_types=1);

/**
 * DeepSeek helpers: simplify and humanise.
 *
 * The API key stays on the server. This file never prints it and never
 * sends it to the browser.
 */

function deepseek_config(): array
{
    $config = cfg('deepseek', []);
    return is_array($config) ? $config : [];
}

function deepseek_available(): bool
{
    $key = trim((string) (deepseek_config()['api_key'] ?? ''));
    return $key !== '' && $key !== 'YOUR_DEEPSEEK_API_KEY';
}

/**
 * One chat-completion call.
 *
 * @return array{ok:bool,text:string,error:string,usage:array}
 */
function deepseek_request(string $system, string $user, int $maxTokens = 2000, float $temperature = 0.2): array
{
    $config = deepseek_config();
    $key = trim((string) ($config['api_key'] ?? ''));
    $endpoint = (string) ($config['endpoint'] ?? 'https://api.deepseek.com/chat/completions');
    $model = (string) ($config['model'] ?? 'deepseek-chat');
    $timeout = max(10, (int) ($config['timeout'] ?? 60));
    $caBundle = (string) ($config['ca_bundle'] ?? '');

    if ($key === '' || $key === 'YOUR_DEEPSEEK_API_KEY') {
        return ['ok' => false, 'text' => '', 'error' => 'The DeepSeek key is not configured on this server.', 'usage' => []];
    }

    $payload = [
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ],
        'temperature' => max(0.0, min(1.2, $temperature)),
        'max_tokens' => max(256, min(8000, $maxTokens)),
        'stream' => false,
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return ['ok' => false, 'text' => '', 'error' => 'The DeepSeek request could not be encoded.', 'usage' => []];
    }

    $body = '';
    $status = 0;
    $transportError = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $key,
                ],
            ]);
            if ($caBundle !== '' && is_file($caBundle)) {
                curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
            }
            $result = curl_exec($ch);
            $transportError = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $body = is_string($result) ? $result : '';
        } else {
            $transportError = 'curl_init failed';
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$key}\r\n",
                'content' => $json,
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
            'ssl' => array_filter([
                'verify_peer' => true,
                'verify_peer_name' => true,
                'cafile' => ($caBundle !== '' && is_file($caBundle)) ? $caBundle : null,
            ]),
        ]);
        $result = @file_get_contents($endpoint, false, $ctx);
        $body = is_string($result) ? $result : '';
        if ($body === '') {
            $transportError = 'no response';
        }
    }

    if ($transportError !== '' && $body === '') {
        return ['ok' => false, 'text' => '', 'error' => 'DeepSeek could not be reached. Check the server connection and try again.', 'usage' => []];
    }

    $data = json_decode($body, true);
    if (!is_array($data)) {
        return ['ok' => false, 'text' => '', 'error' => 'DeepSeek returned an unreadable response (HTTP ' . $status . ').', 'usage' => []];
    }

    if ($status === 401 || $status === 403) {
        return ['ok' => false, 'text' => '', 'error' => 'The DeepSeek key was rejected. Check the key in the server configuration.', 'usage' => []];
    }
    if ($status === 429) {
        return ['ok' => false, 'text' => '', 'error' => 'DeepSeek is rate-limiting requests right now. Try again in a minute.', 'usage' => []];
    }
    if ($status >= 500) {
        return ['ok' => false, 'text' => '', 'error' => 'DeepSeek is unavailable right now (HTTP ' . $status . '). Try again shortly.', 'usage' => []];
    }

    $content = $data['choices'][0]['message']['content'] ?? null;
    if (!is_string($content) || trim($content) === '') {
        $apiMessage = (string) ($data['error']['message'] ?? '');
        $error = 'DeepSeek did not return text.';
        if ($apiMessage !== '') {
            $error .= ' ' . mb_substr($apiMessage, 0, 180, 'UTF-8');
        }
        return ['ok' => false, 'text' => '', 'error' => $error, 'usage' => []];
    }

    $content = deepseek_clean_output($content);
    if ($content === '') {
        return ['ok' => false, 'text' => '', 'error' => 'DeepSeek returned an empty result.', 'usage' => []];
    }
    if (chars($content) > 40000) {
        $content = mb_substr($content, 0, 40000, 'UTF-8');
    }

    $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
    return ['ok' => true, 'text' => $content, 'error' => '', 'usage' => $usage];
}

function deepseek_clean_output(string $content): string
{
    $content = trim($content);
    $content = preg_replace('~^```(?:text|markdown)?\s*~i', '', $content) ?? $content;
    $content = preg_replace('~\s*```$~', '', $content) ?? $content;
    $content = preg_replace(
        '~^(?:here is|here are) (?:the |your )?(?:rewritten|simplified|humani[sz]ed) (?:text|version)\s*:?\s*~i',
        '',
        $content
    ) ?? $content;
    return trim($content);
}

/**
 * Strip decorative adjectives/adverbs and simplify verbs.
 *
 * @return array{ok:bool,text:string,error:string,usage:array}
 */
function deepseek_simplify(string $text): array
{
    $config = deepseek_config();
    $limit = max(500, (int) ($config['max_chars'] ?? 6000));
    $text = trim($text);
    if ($text === '') {
        return ['ok' => false, 'text' => '', 'error' => 'There is no text to rewrite.', 'usage' => []];
    }
    if (chars($text) > $limit) {
        return [
            'ok' => false,
            'text' => '',
            'error' => 'The rewrite is limited to ' . number_format($limit) . ' characters. Trim the text and try again.',
            'usage' => [],
        ];
    }

    $system = <<<'PROMPT'
You are a strict copy editor. Rewrite the user's text to remove decorative adjectives and adverbs and to simplify verbs.

Rules:
- Preserve every fact, name, number, date, quotation, citation, URL, heading, list marker and wiki/Markdown syntax exactly.
- Do not add facts, opinions, examples or commentary.
- Keep the original language, paragraph breaks and approximate length.
- Remove evaluative or ornamental adjectives and adverbs. Keep adjectives and adverbs that are part of a proper name, a legal/technical term, or a factual classification.
- Replace inflated verbs with plain ones: utilize→use, facilitate→help, endeavor→try, leverage→use, elucidate→explain, foster→encourage, demonstrate→show, provide→give.
- Use the plainest verb that keeps the meaning.
- If a sentence becomes awkward, rewrite it plainly, but do not add meaning.
- If the text is already plain, return it unchanged.
- Return only the rewritten text. No preamble, no explanation, no code fences.
PROMPT;

    return deepseek_request($system, $text, min(8000, max(1200, (int) ceil(chars($text) / 2))), 0.2);
}

/** Short label for a humaniser strength value. */
function humanise_label(int $strength): string
{
    if ($strength <= 20) {
        return 'minimal';
    }
    if ($strength <= 40) {
        return 'light';
    }
    if ($strength <= 60) {
        return 'balanced';
    }
    if ($strength <= 80) {
        return 'strong';
    }
    return 'maximum';
}

/**
 * Rewrite to reduce AI-style patterns, scaled by a 0–100 strength.
 *
 * @return array{ok:bool,text:string,error:string,usage:array}
 */
function deepseek_humanise(string $text, int $strength, array $findings = []): array
{
    $config = deepseek_config();
    $limit = max(500, (int) ($config['humanise_max_chars'] ?? $config['max_chars'] ?? 6000));
    $strength = max(0, min(100, $strength));
    $text = trim($text);

    if ($text === '') {
        return ['ok' => false, 'text' => '', 'error' => 'There is no text to humanise.', 'usage' => []];
    }
    if (chars($text) > $limit) {
        return [
            'ok' => false,
            'text' => '',
            'error' => 'The humaniser is limited to ' . number_format($limit) . ' characters. Trim the text and try again.',
            'usage' => [],
        ];
    }

    $issues = [];
    foreach (array_slice($findings, 0, 12) as $finding) {
        if (!empty($finding['is_human'])) {
            continue;
        }
        $terms = [];
        foreach ((array) ($finding['hits'] ?? []) as $hit) {
            $term = trim((string) ($hit['text'] ?? ''));
            if ($term !== '') {
                $terms[$term] = true;
            }
        }
        $line = '- ' . (string) ($finding['title'] ?? 'Flagged pattern');
        if ($terms !== []) {
            $line .= ' — currently flagged: ' . implode(', ', array_slice(array_keys($terms), 0, 5));
        }
        $issues[] = $line;
    }
    $issueBlock = $issues === []
        ? ''
        : "\nThe checker currently flags these specific items. Rewrite or remove them where possible, without inventing facts:\n" . implode("\n", $issues) . "\n";

    $label = humanise_label($strength);
    $system = <<<PROMPT
You are a careful human editor. Rewrite the user's text to reduce the AI-style patterns listed below. The strength setting controls how far you go.

Strength: {$strength}/100 ({$label}).
{$issueBlock}
Always:
- Preserve every fact, name, number, date, quotation, citation, URL, heading, list marker and wiki/Markdown syntax exactly.
- Do not invent specific names, numbers, examples, anecdotes or citations to sound human. That is worse than the original.
- Keep the original language and the author's meaning.
- Do not mention AI, detection, prompts, or this instruction. Do not explain the changes.
- Return only the rewritten text, with no preamble and no code fences.

Apply more of these as the strength rises:
- Replace AI vocabulary with ordinary words (delve→dig, utilize→use, pivotal→key, foster→encourage, meticulous→careful, tapestry→mix, testament→proof).
- Remove filler openers ("It's worth noting", "In the realm of", "When it comes to") and formal transitions ("Moreover", "Furthermore", "Additionally").
- Break up negative parallelisms ("not only… but also", "it's not X, it's Y") and rule-of-three lists.
- Vary sentence length deliberately; mix a few short sentences with longer ones. Do not make every sentence 8–20 words.
- Use contractions where natural, but do not overdo them.
- Prefer concrete verbs and named specifics already present in the text.
- Remove recap conclusions ("In conclusion", "Overall", "In summary") and let the piece end on its last real point.
- Reduce em dashes, emoji and Markdown artefacts unless they are part of the source.
- Avoid stacked hedges ("may potentially", "could possibly").
- At high strength, restructure paragraphs and sentence openings; at low strength, change only the most obvious patterns.
- Do not simply swap one AI-favoured word for another AI-favoured word. Use the plainest ordinary language.

Strength guidance:
- 0–20: minimal. Fix the clearest AI words and filler; keep the voice and structure.
- 21–40: light. Also remove transitions and triads; add a few contractions and varied sentences.
- 41–60: balanced. Rewrite formulaic openings and conclusions; vary rhythm and paragraph length.
- 61–80: strong. Restructure most sentences, simplify vocabulary throughout, keep every fact.
- 81–100: maximum. Rewrite substantially in plain, idiomatic prose while preserving all facts and citations.
PROMPT;

    $temperature = 0.3 + ($strength / 100) * 0.4;
    return deepseek_request($system, $text, min(8000, max(1200, (int) ceil(chars($text) * 0.8))), $temperature);
}
