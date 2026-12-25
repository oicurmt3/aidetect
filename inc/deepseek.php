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
 * Send one request to DeepSeek.
 *
 * @return array{0:string,1:int,2:string,3:float} body, HTTP status, transport error, seconds
 */
function deepseek_send(string $endpoint, string $key, string $json, int $timeout, string $caBundle): array
{
    $started = microtime(true);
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
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string) (($http_response_header ?? [])[0] ?? ''), $statusLine) === 1) {
            $status = (int) $statusLine[1];
        }
        if ($body === '') {
            $transportError = 'no response';
        }
    }

    return [$body, $status, $transportError, microtime(true) - $started];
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

    [$body, $status, $transportError, $elapsed] = deepseek_send($endpoint, $key, $json, $timeout, $caBundle);
    // One retry for a brief outage or rate limit, but not after a long wait.
    if (($body === '' || $status === 429 || $status >= 500) && $elapsed < 15) {
        usleep(1200000);
        [$body, $status, $transportError] = deepseek_send($endpoint, $key, $json, $timeout, $caBundle);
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

    // A reply that hit the token limit stops mid-text, so it must not be used.
    if (($data['choices'][0]['finish_reason'] ?? '') === 'length') {
        return ['ok' => false, 'text' => '', 'error' => 'The DeepSeek reply was cut off, so it was not used. Try a shorter text.', 'usage' => []];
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
function deepseek_simplify(string $text, array $remainingDescriptive = [], int $adjectiveStrength = 50, int $verbStrength = 50, string $task = 'both'): array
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
    $task = in_array($task, ['adjectives', 'verbs', 'both'], true) ? $task : 'both';
    $taskInstruction = $task === 'adjectives'
        ? 'This request is adjectives and adverbs ONLY. Do not change verbs, nouns, punctuation, sentence structure, or any other wording.'
        : ($task === 'verbs'
            ? 'This request is verbs and verb phrases ONLY. Do not change adjectives, adverbs, nouns, punctuation, or any other wording.'
            : 'Apply both the adjective and the verb settings above.');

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
- Task scope: {$taskInstruction}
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
            'grade' => 2.5,
            'sentence' => 12.0,
        ],
        '10' => [
            'short' => '10',
            'title' => 'a 10-year-old',
            'note' => 'Simple, direct language for a younger reader.',
            'grade' => 6.5,
            'sentence' => 17.0,
        ],
        '15' => [
            'short' => '15',
            'title' => 'a 15-year-old',
            'note' => 'Clear teen-level prose without needless jargon.',
            'grade' => 9.5,
            'sentence' => 22.0,
        ],
        '20' => [
            'short' => '20',
            'title' => 'a 20-year-old',
            'note' => 'Plain adult prose with ordinary vocabulary.',
            'grade' => 12.5,
            'sentence' => 25.0,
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

/** Rough readability profile for English text. */
function audience_readability_profile(string $text): array
{
    $trimmed = trim($text);
    if ($trimmed === '') {
        return ['grade' => 0.0, 'ease' => 100.0, 'sentence_words' => 0.0, 'words' => 0, 'sentences' => 0];
    }

    $sentences = preg_split('~(?<=[.!?])\s+~u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    preg_match_all('~[A-Za-z][A-Za-z\'’-]*~u', $trimmed, $matches);
    $words = array_values(array_filter($matches[0] ?? [], static fn (string $word): bool => $word !== ''));
    $wordCount = count($words);
    if ($wordCount === 0) {
        return ['grade' => 0.0, 'ease' => 100.0, 'sentence_words' => 0.0, 'words' => 0, 'sentences' => count($sentences)];
    }

    $syllables = 0;
    foreach ($words as $word) {
        $clean = strtolower((string) preg_replace('~[^a-z]~i', '', $word));
        if ($clean === '') {
            continue;
        }
        $groups = preg_match_all('~[aeiouy]+~', $clean);
        $groups = max(1, (int) $groups);
        if ($groups > 1 && str_ends_with($clean, 'e') && !str_ends_with($clean, 'le')) {
            $groups--;
        }
        $syllables += max(1, $groups);
    }

    $sentenceCount = max(1, count($sentences));
    $sentenceWords = $wordCount / $sentenceCount;
    $syllablesPerWord = $syllables / $wordCount;
    $grade = 0.39 * $sentenceWords + 11.8 * $syllablesPerWord - 15.59;
    $ease = 206.835 - 1.015 * $sentenceWords - 84.6 * $syllablesPerWord;

    return [
        'grade' => max(0.0, round($grade, 1)),
        'ease' => round(max(0.0, min(100.0, $ease)), 1),
        'sentence_words' => round($sentenceWords, 1),
        'words' => $wordCount,
        'sentences' => count($sentences),
    ];
}

/** Hard abstract/fancy words that should not survive a young-reader rewrite. */
function audience_hard_words(string $audience): array
{
    if ($audience === '5') {
        return [
            'discovery', 'understand', 'understanding', 'evidence', 'data', 'report', 'field',
            'consumer', 'behaviour', 'behavior', 'insight', 'overview', 'process', 'concept',
            'significant', 'culture', 'cultural', 'society', 'inclusive', 'institution',
            'restoration', 'restore', 'restored', 'heritage', 'residencies', 'residency',
            'exhibitions', 'exhibition', 'cornerstone', 'pivotal', 'enduring', 'investment',
            'underscore', 'underscoring', 'underscored', 'multifaceted', 'vital', 'notably',
        ];
    }
    if ($audience === '10') {
        return [
            'pivotal', 'cornerstone', 'heritage', 'restoration', 'residencies',
            'multifaceted', 'underscore', 'underscoring', 'underscored', 'enduring',
            'institution', 'comprehensive', 'nuanced', 'cultural investment',
        ];
    }
    return [];
}

/** Hard words from the blacklist that still appear in a draft. */
function audience_remaining_hard_words(string $text, string $audience): array
{
    $lower = mb_strtolower($text, 'UTF-8');
    $found = [];
    foreach (audience_hard_words($audience) as $word) {
        if (str_contains($lower, $word)) {
            $found[] = $word;
        }
    }
    return array_values(array_unique($found));
}

/** A readable-level retry message, or '' when the draft is close enough. */
function audience_readability_feedback(string $text, string $audience): string
{
    $targets = [
        '5' => ['grade' => 2.5, 'sentence' => 12.0],
        '10' => ['grade' => 6.5, 'sentence' => 17.0],
        '15' => ['grade' => 9.5, 'sentence' => 22.0],
        '20' => ['grade' => 12.5, 'sentence' => 25.0],
    ];
    if (!isset($targets[$audience])) {
        return '';
    }

    $profile = audience_readability_profile($text);
    $target = $targets[$audience];
    $hard = audience_remaining_hard_words($text, $audience);
    if ($profile['grade'] <= $target['grade'] + 1.0
        && $profile['sentence_words'] <= $target['sentence'] + 2.0
        && $hard === []) {
        return '';
    }

    $message = 'The previous rewrite was measured at grade ' . $profile['grade']
        . ' with ' . $profile['sentence_words'] . ' words per sentence. '
        . 'The target is grade ' . $target['grade'] . ' or lower and about '
        . $target['sentence'] . ' words per sentence or fewer. '
        . 'Rewrite again more simply: shorter sentences, common concrete words, one idea per sentence. '
        . 'Keep every fact and citation.';
    if ($hard !== []) {
        $message .= ' These words are still too hard for the target: ' . implode(', ', array_slice($hard, 0, 12))
            . '. Replace each with a plainer word or a short everyday explanation, or cut it if the fact is already clear.';
    }
    return $message;
}

/** Empty phrases the audience rewrite should remove. */
function audience_empty_phrases(): array
{
    return [
        'valuable insight',
        'useful insight',
        'comprehensive overview',
        'full overview',
        'nuanced understanding',
        'careful understanding',
        'useful evidence',
        'it is important to note',
        'plays a crucial role',
        'serves as a testament',
        'landscape of',
        'realm of',
    ];
}

/** How many empty phrases remain in a draft. */
function audience_style_hits(string $text): int
{
    $lower = mb_strtolower($text, 'UTF-8');
    $hits = 0;
    foreach (audience_empty_phrases() as $phrase) {
        $hits += substr_count($lower, $phrase);
    }
    return $hits;
}

/** Retry instructions for a draft that still contains empty phrases. */
function audience_style_feedback(string $text): string
{
    $lower = mb_strtolower($text, 'UTF-8');
    $found = [];
    foreach (audience_empty_phrases() as $phrase) {
        if (str_contains($lower, $phrase)) {
            $found[] = '"' . $phrase . '"';
        }
    }
    if ($found === []) {
        return '';
    }
    return 'The previous rewrite still contains empty phrases: ' . implode(', ', array_slice($found, 0, 6))
        . '. Replace each with the specific claim, or cut it. Do not add a fact.';
}

/** Rewrite text for a target reader level. */
function deepseek_audience(string $text, string $audience, string $feedback = ''): array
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
  - 5: write like a picture book for a very young child. Use one idea per sentence and aim for 8 words or fewer. Prefer short, concrete words. Do not use hard abstract words such as discovery, understand, evidence, data, report, field, consumer, behaviour, insight, overview, process, concept, significant, culture, cultural, society, inclusive, institution, restoration, heritage, residencies, exhibitions, cornerstone, pivotal, enduring, investment, underscore or multifaceted. Replace them with plain words: "culture" becomes "art and music", "society" becomes "people", "inclusive" becomes "everyone can join", "restoration" becomes "fixing up the building", "residencies" becomes "places for artists to work", "exhibitions" becomes "shows", and "heritage" becomes "its history". For example, "the discovery changed the field" can become "someone found something new. It changed the work." If a proper name or a money amount is needed, keep it, but say what it means in the same short sentence. Do not make it childish or silly.
  - 10: write for a primary-school reader. Use short sentences (about 14 words or fewer), concrete words and one idea at a time. Explain an unavoidable term in plain words.
  - 15: write for a teenager. Use clear sentences (about 20 words or fewer), ordinary vocabulary and no needless formality or slang.
  - 20: write for a general adult reader, like a good newspaper explainer. Use plain words and varied sentence lengths, with no padding.
  - Pro: write a tight briefing for a busy professional peer. Lead with the point, cut hedging and throat-clearing, and use strong verbs. Aim for about 20 words per sentence. Keep technical terms where they are precise; remove corporate jargon and empty phrases such as valuable insight, comprehensive overview and nuanced understanding.
  - Uni: write a clear seminar explanation for a university-educated reader. Formal where useful, precise rather than inflated, with discipline terms explained. Aim for about 24 words per sentence and remove empty evaluative phrases.
- At every level, remove empty phrases such as "it is important to note", "valuable insight", "comprehensive overview", "nuanced understanding", "plays a crucial role", "serves as a testament" and "landscape of". If one carries a specific claim, state the claim instead.- Use common replacements where they fit: utilize→use, demonstrate→show, facilitate→help, approximately→about, sufficient→enough, commence→start, terminate→end, individuals→people, additional→more, numerous→many, prior to→before, in order to→to.
- Remove filler and decorative adjectives at every level. Prefer active, concrete verbs.
- Do not replace a word with a different fact or a vague approximation. When in doubt, keep the original meaning.
- Return only the rewritten text. No preamble, no explanation, no code fences.
{$feedback}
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
