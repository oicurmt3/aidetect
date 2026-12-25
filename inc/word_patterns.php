<?php
declare(strict_types=1);

/**
 * The word-pattern check: the second half of the score.
 *
 * It compares common words and word pairs with those in about 83,000 human
 * and AI texts. The weights are in inc/data/word_patterns.json, trained by
 * tools/accuracy/words.py. Nothing is sent anywhere.
 */

/** The trained weights, or [] when the file is missing or damaged. */
function word_pattern_model(): array
{
    static $model = null;
    if ($model === null) {
        $file = __DIR__ . '/data/word_patterns.json';
        $raw = is_file($file) ? file_get_contents($file) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $model = is_array($decoded) && isset($decoded['terms'], $decoded['with_human_signals'], $decoded['rules_only'], $decoded['alone'])
            ? $decoded
            : [];
    }
    return $model;
}

/**
 * Words, punctuation marks and neighbouring pairs, with their counts.
 *
 * Must match norm() and the token pattern in tools/accuracy/words.py.
 *
 * @return array<int|string,int>
 */
function word_pattern_terms(string $text): array
{
    $text = strtr($text, ['’' => "'", '‘' => "'", '“' => '"', '”' => '"', '—' => '-', '–' => '-']);
    $text = (string) preg_replace("~\\s+(n't|'s|'re|'ve|'ll|'d|'m)\\b~u", '$1', $text);
    $text = (string) preg_replace('~\s+([,.;:!?)])~u', '$1', $text);
    $text = (string) preg_replace('~@+|[*#`_]~u', ' ', $text);
    $text = mb_strtolower((string) preg_replace('~\s+~u', ' ', $text), 'UTF-8');
    $text = (string) preg_replace('~\d+~', '0', $text);
    preg_match_all("~[a-z]+(?:'[a-z]+)?|\\d+|[,.;:!?()\"-]~", $text, $matches);

    $tokens = $matches[0];
    $terms = array_count_values($tokens);
    for ($i = 1, $n = count($tokens); $i < $n; $i++) {
        $pair = $tokens[$i - 1] . ' ' . $tokens[$i];
        $terms[$pair] = ($terms[$pair] ?? 0) + 1;
    }
    return $terms;
}

/** How AI-like the word choice is. Around 0 is undecided; null when it cannot be judged. */
function word_pattern_value(string $text, int $words): ?float
{
    $model = word_pattern_model();
    if ($model === [] || $words < (int) $model['min_words']) {
        return null;
    }
    $sum = 0.0;
    $size = 0.0;
    foreach (word_pattern_terms($text) as $term => $count) {
        if (!isset($model['terms'][$term])) {
            continue;
        }
        [$rarity, $weight] = $model['terms'][$term];
        $value = (1 + log($count)) * $rarity;
        $size += $value * $value;
        $sum += $value * $weight;
    }
    return $size > 0 ? $sum / sqrt($size) + (float) $model['intercept'] : null;
}

/** Combined evidence from the rules and the word patterns. */
function word_pattern_blend(float $rules, float $words, array $blend): float
{
    return max(0.0, $rules * (float) $blend['rules'] + $words * (float) $blend['words'] + (float) $blend['offset']);
}

/** The word patterns' own 0–97 score, shown beside the total. */
function word_pattern_score(float $words): int
{
    return evidence_to_score(max(0.0, $words + 20), word_pattern_model()['alone']);
}
