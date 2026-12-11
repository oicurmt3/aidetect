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

/** Guidance text for the adjective/adverb strictness setting. */
function simplify_adjective_guidance(int $strength): string
{
    if ($strength <= 20) {
        return 'Do not remove adjectives or adverbs. Leave every one in place and only adjust grammar if necessary.';
    }
    if ($strength <= 40) {
        return 'Remove clearly decorative or evaluative adjectives and adverbs; keep factual, technical and natural descriptive words.';
    }
    if ($strength <= 60) {
        return 'Remove most decorative or evaluative adjectives and adverbs. Keep only words needed for factual meaning, names or technical terms.';
    }
    if ($strength <= 80) {
        return 'Remove nearly every decorative or evaluative adjective and adverb. Rewrite the noun phrase plainly when removing one would leave awkward grammar.';
    }
    return 'Be maximally aggressive: remove essentially every adjective and adverb that is not required for factual meaning, a proper name, a legal/technical term or a quotation. Rewrite sentences as needed to keep them grammatical.';
}

/** Guidance text for the verb strictness setting. */
function simplify_verb_guidance(int $strength): string
{
    if ($strength <= 20) {
        return 'Replace only the most inflated business verbs; leave ordinary verbs alone.';
    }
    if ($strength <= 40) {
        return 'Replace clearly inflated or formal verbs with ordinary ones; keep natural verbs.';
    }
    if ($strength <= 60) {
        return 'Replace most inflated verbs with plain ones, and simplify formal verb phrases where the meaning stays the same.';
    }
    if ($strength <= 80) {
        return 'Rewrite most verbs and verb phrases in the plainest form that keeps the meaning. Prefer concrete everyday verbs.';
    }
    return 'Be maximally aggressive: rewrite nearly every verb or verb phrase into the plainest everyday verb that preserves the meaning, including ordinary formal verbs.';
}

/**
 * Strip decorative adjectives/adverbs and simplify verbs.
 *
 * @return array{ok:bool,text:string,error:string,usage:array}
 */
function deepseek_simplify(string $text, array $remainingDescriptive = [], int $adjectiveStrength = 50, int $verbStrength = 50): array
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

    $adjectiveStrength = max(0, min(100, $adjectiveStrength));
    $verbStrength = max(0, min(100, $verbStrength));
    $adjectiveRule = simplify_adjective_guidance($adjectiveStrength);
    $verbRule = simplify_verb_guidance($verbStrength);

    $feedback = '';
    if ($remainingDescriptive !== []) {
        $feedback = "\nA previous pass left these descriptive words in place: "
            . implode(', ', array_slice($remainingDescriptive, 0, 30))
            . ". Remove them or rewrite the noun phrase plainly unless one is factually required.\n";
    }

    $adjectiveExamples = $adjectiveStrength <= 20
        ? '- At this low setting, preserve every adjective and adverb. Do not delete one to shorten the sentence.'
        : '- Remove words that only add emphasis, evaluation or decoration, such as indelible, valuable, pivotal, comprehensive, nuanced, robust, significant, crucial, important, seamless, insightful, transformative, meticulous, vibrant, rich, profound and unwavering.';
    $adjectiveDeleteRule = $adjectiveStrength <= 20
        ? '- Keep every adjective and adverb, including decorative ones. Do not remove them to make the prose shorter.'
        : '- Do not keep a word merely because it sounds natural. If an adjective is not needed for factual meaning, delete it or rewrite the noun phrase plainly.';
    $adjectiveKeepRule = $adjectiveStrength <= 20
        ? '- Preserve ordinary descriptive adjectives and adverbs as written, as well as proper names, technical terms and quotations.'
        : '- Keep only adjectives/adverbs that are factually required (for example "electric" in "electric car") or part of a proper name, legal/technical term, or quotation.';
    $verbExamples = $verbStrength <= 20
        ? '- At this low setting, leave ordinary verbs alone. Replace only a clearly inflated verb such as utilize→use or facilitate→help.'
        : '- Replace inflated verbs with plain ones: utilize→use, facilitate→help, endeavor→try, leverage→use, elucidate→explain, foster→encourage, demonstrate→show, provide→give, underscore→show.';

    $system = <<<PROMPT
You are a copy editor. Rewrite the user's text according to the two strictness settings below. The settings are independent: do not make the adjective pass more aggressive just because the verb setting is high, or vice versa.

Rules:
- Preserve every fact, name, number, date, quotation, citation, URL, heading, list marker and wiki/Markdown syntax exactly.
- Do not add facts, opinions, examples or commentary.
- Keep the original language, paragraph breaks and approximate length.
- Adjective/adverb strictness: {$adjectiveStrength}/100. {$adjectiveRule}
{$adjectiveExamples}
{$adjectiveDeleteRule}
{$adjectiveKeepRule}
- Do not replace a removed adjective with another fancy synonym. Delete it or use a plain noun.
- Verb strictness: {$verbStrength}/100. {$verbRule}
{$verbExamples}
- Use the plainest verb that keeps the meaning.
- If a sentence becomes awkward, rewrite it plainly, but do not add meaning.
- Return only the rewritten text. No preamble, no explanation, no code fences.
{$feedback}
PROMPT;

    return deepseek_request($system, $text, min(8000, max(1200, (int) ceil(chars($text) / 2))), 0.2);
}

/** Target reader levels for the audience rewrite. */
function audience_levels(): array
{
    return [
        '5' => [
            'short' => '5',
            'title' => 'a 5-year-old',
            'note' => 'Very simple words and short sentences.',
        ],
        '10' => [
            'short' => '10',
            'title' => 'a 10-year-old',
            'note' => 'Simple, direct language for a younger reader.',
        ],
        '15' => [
            'short' => '15',
            'title' => 'a 15-year-old',
            'note' => 'Clear teen-level prose without needless jargon.',
        ],
        '20' => [
            'short' => '20',
            'title' => 'a 20-year-old',
            'note' => 'Plain adult prose with ordinary vocabulary.',
        ],
        'pro' => [
            'short' => 'Pro',
            'title' => 'a professional reader',
            'note' => 'Concise professional prose; precise terms are allowed.',
        ],
        'uni' => [
            'short' => 'Uni',
            'title' => 'a university-educated reader',
            'note' => 'Clear academic prose without inflated vocabulary.',
        ],
    ];
}

/** Rewrite text for a target reader level. */
function deepseek_audience(string $text, string $audience): array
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
            'error' => 'The reader-level rewrite is limited to ' . number_format($limit) . ' characters. Trim the text and try again.',
            'usage' => [],
        ];
    }

    $levels = audience_levels();
    if (!isset($levels[$audience])) {
        return ['ok' => false, 'text' => '', 'error' => 'Choose a reader level first.', 'usage' => []];
    }
    $target = $levels[$audience]['title'];

    $system = <<<PROMPT
You are a careful editor. Rewrite the text so {$target} can read it. The target is a level of reading difficulty, not a licence to change the facts or talk down to the reader.

Rules:
- Preserve every fact, name, number, date, quotation, citation, URL, heading, list marker and wiki/Markdown syntax exactly.
- Do not add facts, examples, opinions, commentary or invented explanations.
- Keep the meaning. If a technical term is necessary, keep it and explain it only in plain words already implied by the text.
- Use the target level consistently:
  - 5: very short sentences (aim for about 10 words or fewer), concrete everyday nouns and verbs, no jargon or corporate words. Avoid abstract nouns such as evidence, insight, understanding, overview and behaviour when a concrete wording is possible. Do not make it childish or silly.
  - 10: short-to-medium sentences (about 18 words or fewer), simple words, concrete examples only when already implied.
  - 15: clear teenage prose, ordinary vocabulary, no needless formality.
  - 20: plain adult prose, ordinary vocabulary, no padding.
  - Pro: concise professional prose for a peer; precise technical terms are allowed but corporate jargon is not.
  - Uni: clear university-level prose; formal only where useful, no inflated vocabulary.
- Prefer active, concrete verbs. Remove filler and decorative adjectives where the target level calls for it.
- Do not replace a word with a different fact or a vague approximation. When in doubt, keep the original meaning.
- Return only the rewritten text. No preamble, no explanation, no code fences.
PROMPT;

    return deepseek_request($system, $text, min(8000, max(1200, (int) ceil(chars($text) / 2))), 0.35);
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
