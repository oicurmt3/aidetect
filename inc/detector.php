<?php
declare(strict_types=1);

/**
 * The detection engine.
 *
 * Everything is deliberately transparent: each rule from the rulebook is
 * either run as a regex, handled by a small structural check below, or
 * marked manual. Scores are a weighted sum of the rules that fired, not
 * a probability.
 */

require_once __DIR__ . '/data.php';

/** Load the rulebook once, with admin overrides and custom rules applied. */
function rulebook(): array
{
    static $book = null;
    if ($book === null) {
        $base = require __DIR__ . '/rules.php';
        require_once __DIR__ . '/settings.php';
        $book = apply_rulebook_settings($base);
    }
    return $book;
}

/**
 * Analyse text.
 *
 * @return array{
 *   score:int, band:array, words:int, chars:int, sentences:int,
 *   paragraphs:int, confidence:string, confidence_note:string,
 *   points:float, human_points:float, findings:array, categories:array,
 *   checked:int, fired:int, highlights:array, stats:array, duration_ms:int
 * }
 */
function analyse_text(string $text, string $mode, ?int $sensitivity = null): array
{
    $started = microtime(true);
    $book = rulebook();
    $stats = text_stats($text);
    $words = $stats['words'];

    $categories = [];
    foreach ($book['categories'] as $id => $meta) {
        $categories[$id] = [
            'id' => $id,
            'label' => $meta['label'],
            'colour' => $meta['colour'],
            'points' => 0.0,
            'fired' => 0,
            'checked' => 0,
        ];
    }

    $points = 0.0;
    $humanPoints = 0.0;
    $findings = [];
    $allHits = [];
    $checked = 0;
    $phraseSeen = [];
    $phraseTier1 = false;
    $wordSeen = [];
    $fillerSeen = [];
    $lexiconWords = [];
    $lexiconPhrases = [];
    $specificityCount = 0;

    foreach ($book['rules'] as $rule) {
        if (!in_array($mode, $rule['modes'] ?? ['article'], true)) {
            continue;
        }
        if (!empty($rule['manual'])) {
            continue;
        }

        $checked++;
        $categories[$rule['category']]['checked']++;

        $check = $rule['check'] ?? null;
        if (is_string($check) && function_exists('detect_' . $check)) {
            $result = call_user_func('detect_' . $check, $text, $stats, $rule);
        } else {
            $result = run_patterns($text, $rule);
        }

        // AI-added patterns are run for every rule, not only rules whose
        // native detector reads the patterns array.
        if (!empty($rule['ai_patterns'])) {
            $aiResult = run_patterns($text, ['patterns' => $rule['ai_patterns'], 'min' => 1]);
            if (($aiResult['hits'] ?? []) !== []) {
                $result['hits'] = merge_hits(array_merge((array) ($result['hits'] ?? []), $aiResult['hits']), $text);
                $result['count'] = count($result['hits']);
                $result['strength'] = max((float) ($result['strength'] ?? 0), (float) ($aiResult['strength'] ?? 0.45));
            }
        }

        $strength = (float) ($result['strength'] ?? 0);
        if ($strength <= 0.001) {
            continue;
        }

        $hits = $result['hits'] ?? [];
        $weighted = ((int) $rule['weight']) * $strength;
        $isHuman = ((int) $rule['weight']) < 0;

        if (!$isHuman && $rule['category'] === 'phrases') {
            foreach ($hits as $phraseHit) {
                if (!empty($phraseHit['phrase'])) {
                    $phraseSeen[(string) $phraseHit['phrase']] = true;
                }
                if (($phraseHit['tier'] ?? 0) === 1) {
                    $phraseTier1 = true;
                }
            }
        }
        if (!$isHuman && $rule['category'] === 'words') {
            foreach ($hits as $wordHit) {
                if (!empty($wordHit['word'])) {
                    $wordSeen[(string) $wordHit['word']] = true;
                }
            }
        }
        if (!$isHuman && $rule['category'] === 'fillers') {
            $group = (string) ($rule['group'] ?? '');
            foreach ($hits as $fillerHit) {
                if (!empty($fillerHit['phrase'])) {
                    $fillerSeen[$group][(string) $fillerHit['phrase']] = true;
                }
            }
        }
        if (!$isHuman && $rule['category'] === 'lexicon') {
            if ($rule['id'] === 'lexicon_words') {
                foreach ($hits as $lexHit) {
                    if (!empty($lexHit['word'])) {
                        $lexiconWords[(string) $lexHit['word']] = true;
                    }
                }
            } elseif ($rule['id'] === 'lexicon_phrases') {
                foreach ($hits as $lexHit) {
                    if (!empty($lexHit['phrase'])) {
                        $lexiconPhrases[(string) $lexHit['phrase']] = true;
                    }
                }
            } elseif ($rule['id'] === 'ai_specificity') {
                $specificityCount = max($specificityCount, (int) ($result['count'] ?? 0));
            }
        }

        if ($isHuman) {
            $humanPoints += abs($weighted);
        } else {
            $points += $weighted;
            $categories[$rule['category']]['points'] += $weighted;
            $categories[$rule['category']]['fired']++;
        }

        $findings[] = [
            'id' => $rule['id'],
            'category' => $rule['category'],
            'category_label' => $book['categories'][$rule['category']]['label'] ?? $rule['category'],
            'title' => $rule['title'],
            'summary' => $rule['summary'],
            'advice' => $rule['advice'],
            'source' => $rule['source'] ?? '',
            'weight' => (int) $rule['weight'],
            'strength' => $strength,
            'points' => round($weighted, 2),
            'count' => (int) ($result['count'] ?? count($hits)),
            'hits' => array_slice($hits, 0, 10),
            'note' => (string) ($result['note'] ?? ''),
            'is_human' => $isHuman,
        ];

        if (!$isHuman) {
            foreach ($hits as $hit) {
                $hit['rule_id'] = $rule['id'];
                $hit['rule_title'] = $rule['title'];
                $hit['rule_advice'] = $rule['advice'];
                $hit['rule_summary'] = $rule['summary'];
                $hit['category'] = $rule['category'];
                $hit['points'] = $weighted;
                $allHits[] = $hit;
            }
        }
    }

    // Human signals soften the score rather than adding a separate verdict.
    $damp = 1.0;
    if ($humanPoints > 0) {
        $damp = max(0.6, 1.0 - min(0.4, $humanPoints / 30.0));
    }
    $effective = max(0.0, $points * $damp);
    $sensitivity = $sensitivity !== null
        ? max(0, min(100, $sensitivity))
        : (function_exists('setting_sensitivity') ? setting_sensitivity() : 50);
    $divisor = 32.0 - ($sensitivity / 100.0) * 24.0;
    $divisor = max(6.0, min(36.0, $divisor));
    $score = $effective > 0 ? (int) round(100 * (1 - exp(-$effective / $divisor))) : 0;

    // A handful of rules are near-conclusive on their own: a refusal, a
    // knowledge-cutoff note, or an exposed chatbot citation token. Vendor
    // tracking parameters prove chatbot involvement, not authorship, so
    // they get a slightly lower floor.
    foreach ($findings as $finding) {
        if (in_array($finding['id'], ['knowledge_cutoff', 'refusal', 'chatbot_artifacts'], true)) {
            $score = max($score, 88);
        }
        if ($finding['id'] === 'utm_ai') {
            $score = max($score, 80);
        }
    }

    // A comment or edit summary that stacks several canned compliance
    // formulas is a stronger signal than any one formula alone.
    $formulaHits = 0;
    $formulaRules = 0;
    $socialHits = 0;
    foreach ($findings as $finding) {
        if ($finding['category'] === 'summary' || $finding['id'] === 'customer_service') {
            $formulaHits += (int) $finding['count'];
            $formulaRules++;
        }
        if ($finding['id'] === 'slop_social') {
            $socialHits = (int) $finding['count'];
        }
    }
    if ($formulaHits >= 6 && $formulaRules >= 2) {
        $score = max($score, 65);
    }
    if ($socialHits >= 4) {
        $score = max($score, 60);
    }

    // Two or more phrases from the 100-phrase research list is a pattern;
    // three or more is a strong one. The floor is higher when at least one
    // phrase comes from the top 20 (42–182× more common in AI).
    $phraseCount = count($phraseSeen);
    if ($phraseCount >= 3) {
        $score = max($score, $phraseTier1 ? 65 : 55);
    } elseif ($phraseCount === 2) {
        $score = max($score, $phraseTier1 ? 55 : 45);
    } elseif ($phraseCount === 1 && $phraseTier1) {
        $score = max($score, 40);
    }

    // Two of the fifteen individual high-frequency words is a pattern; four
    // or more is a strong one.
    $wordCount = count($wordSeen);
    if ($wordCount >= 5) {
        $score = max($score, 70);
    } elseif ($wordCount === 4) {
        $score = max($score, 60);
    } elseif ($wordCount === 3) {
        $score = max($score, 50);
    } elseif ($wordCount === 2) {
        $score = max($score, 40);
    }

    // Filler and buzzword phrases are stronger signals than formal
    // transitions, which are common in human academic prose.
    $fillerCount = count($fillerSeen['filler'] ?? []);
    $buzzwordCount = count($fillerSeen['buzzword'] ?? []);
    $transitionCount = count($fillerSeen['transition'] ?? []);
    if ($fillerCount >= 3 || $buzzwordCount >= 3) {
        $score = max($score, 55);
    } elseif ($fillerCount >= 2 || $buzzwordCount >= 2) {
        $score = max($score, 45);
    }
    if ($transitionCount >= 4) {
        $score = max($score, 40);
    }

    // The curated lexicon: a cluster of distinctive words or phrases is
    // meaningful; a single everyday-ish term is not.
    $lexiconWordCount = count($lexiconWords);
    if ($lexiconWordCount >= 5) {
        $score = max($score, 55);
    } elseif ($lexiconWordCount >= 3) {
        $score = max($score, 45);
    }
    $lexiconPhraseCount = count($lexiconPhrases);
    if ($lexiconPhraseCount >= 3) {
        $score = max($score, 55);
    } elseif ($lexiconPhraseCount >= 2) {
        $score = max($score, 45);
    }
    if ($specificityCount >= 2) {
        $score = max($score, 40);
    }
    $score = max(0, min(97, $score));

    // A short sample cannot support rhythm or density claims.
    $confidence = 'good';
    $confidenceNote = 'Enough text for the density checks to mean something.';
    if ($words < 60) {
        $confidence = 'low';
        $confidenceNote = 'Short sample: phrase and formatting checks still apply, but rhythm and density checks need more text.';
    } elseif ($words < 220) {
        $confidence = 'moderate';
        $confidenceNote = 'Fairly short: treat density results gently.';
    }

    $band = score_band($score);

    usort($findings, static function (array $a, array $b): int {
        return ($b['points'] <=> $a['points']) ?: ($b['weight'] <=> $a['weight']);
    });

    $categories = array_values($categories);
    foreach ($categories as &$cat) {
        if ($cat['id'] === 'human') {
            $cat['points'] = round($humanPoints, 2);
        }
        $cat['level'] = min(10, (int) round((float) $cat['points']));
    }
    unset($cat);

    $highlights = merge_hits($allHits, $text);
    $sentenceSeries = build_sentence_series($text, $allHits, $findings, $book['categories']);
    $sentenceMean = 0.0;
    if ($sentenceSeries !== []) {
        $sentenceMean = round(array_sum(array_column($sentenceSeries, 'length')) / count($sentenceSeries), 1);
    }

    $topCategory = '';
    $topPoints = 0.0;
    foreach ($categories as $cat) {
        if ($cat['id'] !== 'human' && $cat['points'] > $topPoints) {
            $topPoints = (float) $cat['points'];
            $topCategory = $cat['label'];
        }
    }

    $fired = count(array_filter($findings, static fn (array $f): bool => !$f['is_human']));
    $humanNote = null;
    foreach ($findings as $f) {
        if ($f['is_human']) {
            $humanNote = $f;
            break;
        }
    }

    return [
        'score' => $score,
        'band' => $band,
        'words' => $words,
        'chars' => $stats['chars'],
        'sentences' => $stats['sentences'],
        'paragraphs' => $stats['paragraphs'],
        'confidence' => $confidence,
        'confidence_note' => $confidenceNote,
        'points' => round($points, 2),
        'human_points' => round($humanPoints, 2),
        'findings' => $findings,
        'human_note' => $humanNote,
        'categories' => $categories,
        'checked' => $checked,
        'fired' => $fired,
        'top_category' => $topCategory,
        'highlights' => $highlights,
        'sentence_series' => $sentenceSeries,
        'sentence_mean' => $sentenceMean,
        'stats' => $stats,
        'duration_ms' => (int) round((microtime(true) - $started) * 1000),
    ];
}

/** Verdict text for a score. Deliberately cautious. */
function score_band(int $score): array
{
    if ($score >= 75) {
        return [
            'key' => 'very_high',
            'label' => 'Very strong AI signals',
            'summary' => 'Many of the guide’s signs appear together. The text is worth checking closely before you trust or publish it.',
        ];
    }
    if ($score >= 55) {
        return [
            'key' => 'high',
            'label' => 'Strong AI signals',
            'summary' => 'Several distinctive patterns appear together. That is a reason to look closer, not a verdict.',
        ];
    }
    if ($score >= 35) {
        return [
            'key' => 'mixed',
            'label' => 'Mixed signals',
            'summary' => 'Some AI-associated patterns are present, alongside material that could easily be human.',
        ];
    }
    if ($score >= 15) {
        return [
            'key' => 'low',
            'label' => 'Few AI signals',
            'summary' => 'A handful of weak markers. Most human writing trips one or two of these.',
        ];
    }
    return [
        'key' => 'very_low',
        'label' => 'Very few AI signals',
        'summary' => 'Nothing in the automated checks fired strongly. That is consistent with human writing — it does not prove it.',
    ];
}

/** Text measurements used by the checks. */
function text_stats(string $text): array
{
    $trimmed = trim($text);
    $words = $trimmed === '' ? 0 : count(preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    $sentences = split_sentences($text);
    $paragraphs = $trimmed === '' ? 0 : count(preg_split('~\n\s*\n~u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: []);

    return [
        'words' => $words,
        'chars' => mb_strlen($text, 'UTF-8'),
        'sentences' => count($sentences),
        'paragraphs' => $paragraphs,
        'lines' => $trimmed === '' ? 0 : substr_count($trimmed, "\n") + 1,
        'sentence_lengths' => array_map('word_count', $sentences),
    ];
}

/** Sentence ranges with byte offsets, for the rhythm chart. */
function sentence_ranges(string $text): array
{
    $parts = preg_split('~(?<=[.!?])\s+(?=[“"\'(\[]?[A-Z0-9])~u', $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [];
    $out = [];
    foreach ($parts as $part) {
        $raw = (string) ($part[0] ?? '');
        $offset = (int) ($part[1] ?? 0);
        $trimmed = trim($raw);
        if ($trimmed === '' || word_count($trimmed) < 2) {
            continue;
        }
        $leading = strlen($raw) - strlen(ltrim($raw));
        $start = $offset + $leading;
        $end = $start + strlen($trimmed);
        $out[] = ['start' => $start, 'end' => $end, 'text' => $trimmed, 'length' => word_count($trimmed)];
    }
    return $out;
}

/** Sentence-level points, hits and dominant category for the bubble chart. */
function build_sentence_series(string $text, array $allHits, array $findings, array $categories): array
{
    $ranges = sentence_ranges($text);
    if ($ranges === []) {
        return [];
    }

    $pointsByRule = [];
    $hitsByRule = [];
    $rulesByRule = [];
    foreach ($findings as $finding) {
        if (!empty($finding['is_human'])) {
            continue;
        }
        $id = (string) $finding['id'];
        $pointsByRule[$id] = (float) $finding['points'];
        $rulesByRule[$id] = (string) $finding['title'];
    }
    foreach ($allHits as $hit) {
        $id = (string) ($hit['rule_id'] ?? '');
        if ($id !== '') {
            $hitsByRule[$id] = ($hitsByRule[$id] ?? 0) + 1;
        }
    }

    $series = [];
    $bySentence = [];
    foreach ($ranges as $index => $range) {
        $bySentence[$index] = [
            'points' => 0.0,
            'hits' => 0,
            'categories' => [],
            'rules' => [],
        ];
    }

    foreach ($allHits as $hit) {
        $start = (int) ($hit['start'] ?? 0);
        $ruleId = (string) ($hit['rule_id'] ?? '');
        if ($ruleId === '' || !isset($pointsByRule[$ruleId])) {
            continue;
        }
        $sentenceIndex = null;
        foreach ($ranges as $index => $range) {
            if ($start >= $range['start'] && $start < $range['end']) {
                $sentenceIndex = $index;
                break;
            }
        }
        if ($sentenceIndex === null) {
            continue;
        }
        $share = $pointsByRule[$ruleId] / max(1, (int) ($hitsByRule[$ruleId] ?? 1));
        $bySentence[$sentenceIndex]['points'] += $share;
        $bySentence[$sentenceIndex]['hits']++;
        $category = (string) ($hit['category'] ?? 'none');
        $bySentence[$sentenceIndex]['categories'][$category] = ($bySentence[$sentenceIndex]['categories'][$category] ?? 0) + $share;
        $bySentence[$sentenceIndex]['rules'][$rulesByRule[$ruleId] ?? $ruleId] = true;
    }

    foreach ($ranges as $index => $range) {
        $data = $bySentence[$index];
        arsort($data['categories']);
        $category = (string) array_key_first($data['categories']);
        if ($category === '') {
            $category = 'none';
        }
        $excerpt = $range['text'];
        if (mb_strlen($excerpt, 'UTF-8') > 220) {
            $excerpt = mb_substr($excerpt, 0, 217, 'UTF-8') . '…';
        }
        $series[] = [
            'index' => $index + 1,
            'start' => $range['start'],
            'end' => $range['end'],
            'length' => $range['length'],
            'points' => round($data['points'], 2),
            'hits' => $data['hits'],
            'category' => $category,
            'category_label' => (string) ($categories[$category]['label'] ?? 'No category'),
            'sentence' => $excerpt,
            'rules' => array_slice(array_keys($data['rules']), 0, 4),
        ];
    }

    return $series;
}

/** Split sentences without choking on common abbreviations. */
function split_sentences(string $text): array
{
    $text = preg_replace('~\b(?:Mr|Mrs|Ms|Dr|Prof|St|Jr|Sr|vs|etc|e\.g|i\.e|No|Fig|approx)\.~iu', '$0', $text) ?? $text;
    $parts = preg_split('~(?<=[.!?])\s+(?=[“"\'(\[]?[A-Z0-9])~u', trim($text)) ?: [];
    $out = [];
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part !== '' && word_count($part) >= 2) {
            $out[] = $part;
        }
    }
    return $out;
}

/** All matches of one regex, with byte offsets. */
function hits_for(string $re, string $text, int $limit = 60): array
{
    $hits = [];
    $result = preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE);
    if ($result === false) {
        return [];
    }
    foreach ($matches[0] as $pair) {
        $matched = (string) $pair[0];
        $offset = (int) $pair[1];
        if ($matched === '') {
            continue;
        }
        $hits[] = [
            'start' => $offset,
            'end' => $offset + strlen($matched),
            'text' => $matched,
        ];
        if (count($hits) >= $limit) {
            break;
        }
    }
    return $hits;
}

/** Merge overlapping matches so a phrase is counted once. */
function merge_hits(array $hits, string $text = ''): array
{
    if ($hits === []) {
        return [];
    }
    usort($hits, static function (array $a, array $b): int {
        return ($a['start'] <=> $b['start']) ?: ($b['end'] <=> $a['end']);
    });

    $merged = [];
    foreach ($hits as $hit) {
        $hit['start'] = (int) $hit['start'];
        $hit['end'] = (int) $hit['end'];
        $lastIndex = count($merged) - 1;
        if ($lastIndex >= 0 && $hit['start'] < $merged[$lastIndex]['end']) {
            if ($hit['end'] > $merged[$lastIndex]['end']) {
                $merged[$lastIndex]['end'] = $hit['end'];
                if ($text !== '') {
                    $merged[$lastIndex]['text'] = substr($text, $merged[$lastIndex]['start'], $merged[$lastIndex]['end'] - $merged[$lastIndex]['start']);
                }
            }
            continue;
        }
        if ($text !== '' && !isset($hit['text'])) {
            $hit['text'] = substr($text, $hit['start'], $hit['end'] - $hit['start']);
        }
        $merged[] = $hit;
    }
    return $merged;
}

/** Run every regex in a rule and turn the matches into a strength. */
function run_patterns(string $text, array $rule): array
{
    $hits = [];
    foreach (($rule['patterns'] ?? []) as $re) {
        foreach (hits_for($re, $text, 40) as $hit) {
            $hits[] = $hit;
        }
    }
    $hits = merge_hits($hits, $text);
    $count = count($hits);
    $minimum = (int) ($rule['min'] ?? 1);
    $strength = 0.0;
    if ($count >= $minimum) {
        $strength = !empty($rule['strong'])
            ? 1.0
            : min(1.0, 0.45 + 0.2 * ($count - 1));
    }
    return [
        'strength' => $strength,
        'hits' => $hits,
        'count' => $count,
    ];
}

/* ---------------------------------------------------------------------
 * Structural checks
 * ------------------------------------------------------------------ */

function detect_ai_vocab(string $text, array $stats, array $rule): array
{
    $hits = [];
    foreach (($rule['patterns'] ?? []) as $re) {
        foreach (hits_for($re, $text, 60) as $hit) {
            $hits[] = $hit;
        }
    }
    $hits = merge_hits($hits, $text);

    $distinct = [];
    foreach ($hits as $hit) {
        $key = mb_strtolower(trim((string) $hit['text']), 'UTF-8');
        $distinct[$key] = true;
    }
    $n = count($distinct);
    $strength = 0.0;
    if ($n >= 3) {
        $strength = min(1.0, ($n - 2) / 3.0);
        $per100 = $n / max(1, $stats['words']) * 100;
        if ($per100 < 0.6) {
            $strength *= 0.7;
        }
    }

    return [
        'strength' => $strength,
        'hits' => $hits,
        'count' => $n,
        'note' => $n >= 3 ? sprintf('%d different AI-associated words in %d words.', $n, $stats['words']) : '',
    ];
}

function detect_lexicon_words(string $text, array $stats, array $rule): array
{
    $data = ai_lexicon();
    $hits = [];
    $seen = [];
    foreach (($data['words'] ?? []) as $item) {
        $matched = preg_match_all((string) $item['re'], $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matched === false || $matched === 0) {
            continue;
        }
        foreach ($matches[0] as $pair) {
            $fragment = (string) $pair[0];
            if ($fragment === '') {
                continue;
            }
            $offset = (int) $pair[1];
            $hits[] = [
                'start' => $offset,
                'end' => $offset + strlen($fragment),
                'text' => $fragment,
                'label' => (string) $item['term'],
                'word' => (string) $item['term'],
            ];
            $seen[(string) $item['term']] = true;
        }
    }
    $hits = merge_hits($hits, $text);
    $n = count($seen);
    return [
        'strength' => $n >= 3 ? min(1.0, 0.5 + 0.15 * ($n - 3)) : 0.0,
        'hits' => array_slice($hits, 0, 40),
        'count' => $n,
        'note' => $n >= 3 ? sprintf('%d distinctive lexicon words.', $n) : '',
    ];
}

function detect_lexicon_phrases(string $text, array $stats, array $rule): array
{
    $data = ai_lexicon();
    $hits = [];
    $seen = [];
    foreach (($data['phrases'] ?? []) as $phrase) {
        $re = phrase_pattern((string) $phrase);
        $matched = preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matched === false || $matched === 0) {
            continue;
        }
        foreach ($matches[0] as $pair) {
            $fragment = (string) $pair[0];
            if ($fragment === '') {
                continue;
            }
            $offset = (int) $pair[1];
            $hits[] = [
                'start' => $offset,
                'end' => $offset + strlen($fragment),
                'text' => $fragment,
                'label' => (string) $phrase,
                'phrase' => (string) $phrase,
            ];
            $seen[(string) $phrase] = true;
        }
    }
    $hits = merge_hits($hits, $text);
    $n = count($seen);
    return [
        'strength' => $n >= 2 ? min(1.0, 0.45 + 0.2 * ($n - 2)) : 0.0,
        'hits' => array_slice($hits, 0, 40),
        'count' => $n,
        'note' => $n >= 2 ? sprintf('%d distinctive lexicon phrases.', $n) : '',
    ];
}

function detect_ai_specificity(string $text, array $stats, array $rule): array
{
    $data = ai_lexicon();
    $hits = [];
    $labels = [];
    foreach (($data['specificity'] ?? []) as $item) {
        $matched = preg_match_all((string) $item['re'], $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matched === false || $matched < (int) $item['min']) {
            continue;
        }
        $labels[(string) $item['label']] = true;
        foreach (array_slice($matches[0], 0, 3) as $pair) {
            $fragment = (string) $pair[0];
            $offset = (int) $pair[1];
            $hits[] = [
                'start' => $offset,
                'end' => $offset + strlen($fragment),
                'text' => $fragment,
                'label' => (string) $item['label'],
            ];
        }
    }
    $n = count($labels);
    return [
        'strength' => $n === 0 ? 0.0 : min(1.0, 0.5 + 0.2 * ($n - 1)),
        'hits' => merge_hits($hits, $text),
        'count' => $n,
        'note' => $n === 0 ? '' : 'Generic details or prompt scaffolding: ' . implode(', ', array_keys($labels)) . '.',
    ];
}

function detect_filler_list(string $text, array $stats, array $rule): array
{
    $group = (string) ($rule['group'] ?? '');
    $hits = [];
    $seen = [];
    $maxMultiple = 0;

    foreach (ai_fillers() as $item) {
        if ((string) $item['group'] !== $group) {
            continue;
        }
        foreach (($item['patterns'] ?? []) as $re) {
            $matched = preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE);
            if ($matched === false || $matched === 0) {
                continue;
            }
            foreach ($matches[0] as $pair) {
                $fragment = (string) $pair[0];
                if ($fragment === '') {
                    continue;
                }
                $offset = (int) $pair[1];
                $hits[] = [
                    'start' => $offset,
                    'end' => $offset + strlen($fragment),
                    'text' => $fragment,
                    'label' => (int) $item['multiple'] . '×',
                    'replacement' => (string) $item['replacement'],
                    'phrase' => (string) $item['phrase'],
                    'multiple' => (int) $item['multiple'],
                ];
                $seen[(string) $item['phrase']] = true;
                $maxMultiple = max($maxMultiple, (int) $item['multiple']);
            }
        }
    }

    $hits = merge_hits($hits, $text);
    $n = count($seen);
    $strength = 0.0;
    if ($n > 0) {
        $strength = $group === 'transition'
            ? min(1.0, 0.3 + 0.1 * ($n - 1))
            : min(1.0, 0.5 + 0.15 * ($n - 1));
    }

    return [
        'strength' => $strength,
        'hits' => array_slice($hits, 0, 40),
        'count' => $n,
        'note' => $n === 0 ? '' : sprintf('%d phrase%s from this group; strongest %d× more common in AI.', $n, $n === 1 ? '' : 's', $maxMultiple),
    ];
}

function detect_word_frequency(string $text, array $stats, array $rule): array
{
    $hits = [];
    $seen = [];
    $maxMultiple = 0;

    foreach (ai_words() as $item) {
        foreach (($item['patterns'] ?? []) as $re) {
            $matched = preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE);
            if ($matched === false || $matched === 0) {
                continue;
            }
            foreach ($matches[0] as $pair) {
                $fragment = (string) $pair[0];
                if ($fragment === '') {
                    continue;
                }
                $offset = (int) $pair[1];
                $hits[] = [
                    'start' => $offset,
                    'end' => $offset + strlen($fragment),
                    'text' => $fragment,
                    'label' => (int) $item['multiple'] . '×',
                    'replacement' => (string) $item['replacement'],
                    'word' => (string) $item['term'],
                    'multiple' => (int) $item['multiple'],
                ];
                $seen[(string) $item['term']] = true;
                $maxMultiple = max($maxMultiple, (int) $item['multiple']);
            }
        }
    }

    $hits = merge_hits($hits, $text);
    $n = count($seen);
    $strength = $n === 0 ? 0.0 : min(1.0, 0.4 + 0.2 * ($n - 1));

    return [
        'strength' => $strength,
        'hits' => array_slice($hits, 0, 40),
        'count' => $n,
        'note' => $n === 0 ? '' : sprintf('%d of 15 high-frequency words; strongest %d× more common in AI.', $n, $maxMultiple),
    ];
}

function detect_phrase_list(string $text, array $stats, array $rule): array
{    $tier = (int) ($rule['tier'] ?? 0);
    $items = array_values(array_filter(ai_phrases(), static fn (array $row): bool => (int) $row['tier'] === $tier));
    $hits = [];

    foreach ($items as $item) {
        $phrase = (string) $item['phrase'];
        $re = phrase_pattern($phrase);
        $matched = preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE);
        if ($matched === false || $matched === 0) {
            continue;
        }
        foreach ($matches[0] as $pair) {
            $fragment = (string) $pair[0];
            $offset = (int) $pair[1];
            if ($fragment === '') {
                continue;
            }
            $hits[] = [
                'start' => $offset,
                'end' => $offset + strlen($fragment),
                'text' => $fragment,
                'label' => (int) $item['multiple'] . '×',
                'phrase' => $phrase,
                'multiple' => (int) $item['multiple'],
                'tier' => $tier,
                'rank' => (int) $item['rank'],
            ];
        }
    }

    $hits = merge_hits($hits, $text);
    $n = count($hits);
    if ($n === 0) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }

    $maxMultiple = 0;
    $ranks = [];
    foreach ($hits as $hit) {
        $maxMultiple = max($maxMultiple, (int) $hit['multiple']);
        $ranks[] = (int) $hit['rank'];
    }
    $strength = min(1.0, 0.5 + 0.15 * ($n - 1));

    return [
        'strength' => $strength,
        'hits' => array_slice($hits, 0, 50),
        'count' => $n,
        'note' => sprintf(
            '%d phrase%s from ranks %d–%d; strongest %d× more frequent in AI.',
            $n,
            $n === 1 ? '' : 's',
            min($ranks),
            max($ranks),
            $maxMultiple
        ),
    ];
}

/**
 * Detect repeated distinctive two-to-four word phrases.
 *
 * This deliberately avoids single words and stopword-only n-grams. Names and
 * technical terms can repeat legitimately, which is why the rule is low
 * weight and the advice asks for context.
 */
function detect_repetition_ngrams(string $text, array $stats, array $rule): array
{
    $length = chars($text);
    if ($length < 200) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }

    $threshold = $length <= 5000 ? 3 : 4;
    preg_match_all('~[\p{L}\p{N}][\p{L}\p{N}\'’\-]*~u', $text, $matches, PREG_OFFSET_CAPTURE);
    $tokens = [];
    foreach ($matches[0] ?? [] as $pair) {
        $word = mb_strtolower((string) $pair[0], 'UTF-8');
        $tokens[] = ['word' => $word, 'start' => (int) $pair[1], 'end' => (int) $pair[1] + strlen((string) $pair[0])];
    }
    $tokenCount = count($tokens);
    if ($tokenCount < 4) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }

    $stop = array_fill_keys([
        'the', 'a', 'an', 'and', 'or', 'but', 'if', 'then', 'than', 'that', 'this', 'these', 'those',
        'of', 'in', 'on', 'at', 'to', 'for', 'from', 'with', 'by', 'as', 'is', 'are', 'was', 'were',
        'be', 'been', 'being', 'it', 'its', 'he', 'she', 'they', 'them', 'his', 'her', 'their', 'we',
        'our', 'you', 'your', 'i', 'my', 'me', 'us', 'not', 'no', 'so', 'up', 'out', 'about', 'into',
        'over', 'after', 'before', 'more', 'most', 'can', 'could', 'would', 'should', 'will', 'may',
        'might', 'must', 'do', 'does', 'did', 'have', 'has', 'had', 'also', 'very', 'much', 'many',
        'such', 'only', 'just', 'other', 'some', 'any', 'each', 'both', 'either', 'neither', 'one',
        'two', 'three', 'first', 'last', 'new', 'good', 'when', 'where', 'why', 'how', 'which', 'who',
        'whom', 'whose', 'what', 'while', 'all', 'every', 'own', 'same', 'too', 'again', 'further',
        'once', 'here', 'there', 'through', 'during', 'without', 'within', 'between', 'among',
    ], true);

    $candidates = [];
    for ($n = 2; $n <= 4; $n++) {
        for ($i = 0; $i + $n <= $tokenCount; $i++) {
            $parts = [];
            $contentWords = 0;
            $crossesSentence = false;
            for ($j = 0; $j < $n; $j++) {
                $token = $tokens[$i + $j];
                $parts[] = $token['word'];
                if (!isset($stop[$token['word']]) && mb_strlen($token['word'], 'UTF-8') >= 2) {
                    $contentWords++;
                }
                if ($j > 0) {
                    $gap = substr($text, $tokens[$i + $j - 1]['end'], $token['start'] - $tokens[$i + $j - 1]['end']);
                    if (preg_match('~[.!?。！？]~u', $gap)) {
                        $crossesSentence = true;
                        break;
                    }
                }
            }
            if ($crossesSentence || $contentWords === 0) {
                continue;
            }

            $phrase = implode(' ', $parts);
            if (!isset($candidates[$phrase])) {
                $candidates[$phrase] = [
                    'phrase' => $phrase,
                    'words' => $n,
                    'count' => 0,
                    'occurrences' => [],
                ];
            }
            $first = $tokens[$i];
            $last = $tokens[$i + $n - 1];
            $candidates[$phrase]['count']++;
            $candidates[$phrase]['occurrences'][] = [
                'start' => $first['start'],
                'end' => $last['end'],
                'text' => substr($text, $first['start'], $last['end'] - $first['start']),
                'label' => '×' . $candidates[$phrase]['count'],
                'repetition' => $phrase,
            ];
        }
    }

    $eligible = array_filter($candidates, static fn (array $c): bool => $c['count'] >= $threshold);
    uasort($eligible, static function (array $a, array $b): int {
        return ($b['count'] <=> $a['count']) ?: ($b['words'] <=> $a['words']) ?: strcmp($a['phrase'], $b['phrase']);
    });

    $selected = [];
    foreach ($eligible as $candidate) {
        if (count($selected) >= 5) {
            break;
        }
        $contained = false;
        foreach ($selected as $chosen) {
            if ($chosen['words'] > $candidate['words'] && str_contains(' ' . $chosen['phrase'] . ' ', ' ' . $candidate['phrase'] . ' ')) {
                $contained = true;
                break;
            }
        }
        if (!$contained) {
            $selected[] = $candidate;
        }
    }

    if ($selected === []) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }

    $hits = [];
    $total = 0;
    $notes = [];
    foreach ($selected as $candidate) {
        $total += $candidate['count'];
        foreach ($candidate['occurrences'] as $occurrence) {
            $occurrence['label'] = '×' . $candidate['count'];
            $occurrence['repetition'] = $candidate['phrase'];
            $hits[] = $occurrence;
        }
        $notes[] = '“' . $candidate['phrase'] . '” ×' . $candidate['count'];
    }

    $strength = min(1.0, 0.45 + 0.12 * max(0, $total - $threshold) + 0.08 * max(0, count($selected) - 1));
    return [
        'strength' => $strength,
        'hits' => array_slice(merge_hits($hits, $text), 0, 30),
        'count' => $total,
        'note' => 'Repeated: ' . implode('; ', $notes),
    ];
}

function detect_rule_three(string $text, array $stats, array $rule): array{    $re = '~(?<![\w-])([A-Za-z][\w’\'-]*(?:\s+[A-Za-z][\w’\'-]*){0,2}),\s+([A-Za-z][\w’\'-]*(?:\s+[A-Za-z][\w’\'-]*){0,2}),?\s+(?:and|or)\s+([A-Za-z][\w’\'-]*(?:\s+[A-Za-z][\w’\'-]*){0,2})(?![\w-])~u';
    $hits = merge_hits(hits_for($re, $text, 60), $text);
    $n = count($hits);
    $strength = $n >= 2 ? min(1.0, ($n - 1) / 3.0) : 0.0;
    return [
        'strength' => $strength,
        'hits' => $hits,
        'count' => $n,
        'note' => $n >= 2 ? sprintf('%d three-item lists. One is normal; a run of them is the tell.', $n) : '',
    ];
}

function detect_uniform_sentences(string $text, array $stats, array $rule): array
{
    $lengths = $stats['sentence_lengths'];
    $n = count($lengths);
    if ($n < 8) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => 'Need at least 8 sentences.'];
    }
    $mean = array_sum($lengths) / $n;
    $variance = 0.0;
    foreach ($lengths as $length) {
        $variance += ($length - $mean) ** 2;
    }
    $sd = sqrt($variance / $n);
    $cv = $mean > 0 ? $sd / $mean : 0.0;
    $inBand = 0;
    foreach ($lengths as $length) {
        if ($length >= 8 && $length <= 20) {
            $inBand++;
        }
    }
    $share = $inBand / $n;

    $strength = 0.0;
    if ($share >= 0.8 && $cv <= 0.4) {
        $strength = 1.0;
    } elseif ($share >= 0.7 && $cv <= 0.5) {
        $strength = 0.6;
    }

    return [
        'strength' => $strength,
        'hits' => [],
        'count' => $inBand,
        'note' => sprintf(
            '%d of %d sentences are 8–20 words (%.0f%%); length variation is %.2f.',
            $inBand,
            $n,
            $share * 100,
            $cv
        ),
    ];
}

function detect_title_case(string $text, array $stats, array $rule): array
{
    $stop = ['a', 'an', 'and', 'as', 'at', 'but', 'by', 'for', 'from', 'in', 'nor', 'of', 'on', 'or', 'per', 'the', 'to', 'via', 'vs', 'with'];
    $headings = [];
    $titleCount = 0;

    preg_match_all('~^[^\n]*$~mu', $text, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as $pair) {
        $line = trim((string) $pair[0]);
        $offset = (int) $pair[1];
        if ($line === '' || str_starts_with($line, '#')) {
            $line = trim((string) preg_replace('~^#{1,6}\s+~', '', $line));
        }
        if (preg_match('~^=+\s*(.+?)\s*=+$~u', $line, $wikiHeading)) {
            $line = trim($wikiHeading[1]);
        }
        if ($line === '' || strlen($line) > 90) {
            continue;
        }
        if (preg_match('~[.!?;,]\s*$~u', $line)) {
            continue;
        }
        if (preg_match('~https?://|^\s*[-*+]\s|^\s*\|~u', $line)) {
            continue;
        }
        $words = preg_split('~\s+~u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = count($words);
        if ($count < 2 || $count > 8) {
            continue;
        }
        $significant = 0;
        $capitalised = 0;
        foreach ($words as $word) {
            $clean = trim($word, " \t\n\r\0\x0B.,:;!?\"'“”‘’()[]{}");
            $lower = mb_strtolower($clean, 'UTF-8');
            if ($clean === '' || in_array($lower, $stop, true)) {
                continue;
            }
            $significant++;
            $first = mb_substr($clean, 0, 1, 'UTF-8');
            if ($first !== '' && (mb_strtoupper($first, 'UTF-8') === $first)) {
                $capitalised++;
            }
        }
        if ($significant < 2) {
            continue;
        }
        $headings[] = ['start' => $offset, 'end' => $offset + strlen((string) $pair[0]), 'text' => $line];
        if ($capitalised === $significant) {
            $titleCount++;
        }
    }

    $total = count($headings);
    $strength = 0.0;
    if ($total >= 2) {
        $ratio = $titleCount / $total;
        if ($ratio >= 0.6) {
            $strength = $ratio * min(1.0, $total / 3.0);
        }
    }

    return [
        'strength' => $strength,
        'hits' => array_slice($headings, 0, 12),
        'count' => $titleCount,
        'note' => $total >= 2 ? sprintf('%d of %d heading-like lines are in Title Case.', $titleCount, $total) : 'No heading-like lines found.',
    ];
}

function detect_bold_overuse(string $text, array $stats, array $rule): array
{
    $hits = [];
    foreach ([
        '~\*\*[^*\n]{1,200}\*\*~u',
        '~__[^_\n]{1,200}__~u',
        '~<b>[^<]{1,200}</b>~iu',
        '~<strong>[^<]{1,200}</strong>~iu',
        '~\'\'\'[^\'\n]{1,200}\'\'\'~u',
    ] as $re) {
        foreach (hits_for($re, $text, 40) as $hit) {
            $hits[] = $hit;
        }
    }
    $hits = merge_hits($hits, $text);
    $n = count($hits);
    $per100 = $n / max(1, $stats['words']) * 100;
    $strength = 0.0;
    if ($n >= 3 || ($n >= 2 && $per100 >= 1.5)) {
        $strength = min(1.0, $n / 6.0);
    }
    return [
        'strength' => $strength,
        'hits' => $hits,
        'count' => $n,
        'note' => $n > 0 ? sprintf('%d bold spans (%.1f per 100 words).', $n, $per100) : '',
    ];
}

function detect_inline_headers(string $text, array $stats, array $rule): array
{
    $re = '~^(?:[ \t]*[-*+]\s+)?(?:\*\*|__|\'\'\')?([A-Z][^:\n]{1,45}?)(?:\*\*|__|\'\'\')?\s*:\s+\S[^\n]*$~mu';
    $hits = [];
    preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE);
    foreach ($matches[0] as $index => $pair) {
        $line = (string) $pair[0];
        $label = trim((string) ($matches[1][$index][0] ?? ''));
        $labelWords = $label === '' ? 0 : count(preg_split('~\s+~u', $label, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($labelWords < 1 || $labelWords > 5) {
            continue;
        }
        if (preg_match('~https?://|\d{1,2}:\d{2}~u', $line)) {
            continue;
        }
        $hits[] = [
            'start' => (int) $pair[1],
            'end' => (int) $pair[1] + strlen($line),
            'text' => trim($line),
        ];
    }
    $hits = merge_hits($hits, $text);
    $n = count($hits);
    $strength = $n >= 3 ? min(1.0, ($n - 1) / 4.0) : 0.0;
    return [
        'strength' => $strength,
        'hits' => $hits,
        'count' => $n,
        'note' => $n >= 3 ? sprintf('%d label-style list lines.', $n) : '',
    ];
}

function detect_heading_levels(string $text, array $stats, array $rule): array
{
    $hits = [];
    $h1 = hits_for('~^#\s+\S[^\n]*$~mu', $text, 20);
    $wikiH1 = hits_for('~^=\s*[^=\n][^\n]*\s*=\s*$~mu', $text, 20);
    $h3 = hits_for('~^###\s+\S~mu', $text, 20);
    $h2 = hits_for('~^##\s+\S~mu', $text, 20);
    $setext = hits_for('~^[^\n]+\n=+\s*$~mu', $text, 20);

    $h1 = merge_hits(array_merge($h1, $wikiH1), $text);

    $strength = 0.0;
    $note = '';
    if (count($h1) >= 2) {
        $strength = 1.0;
        $note = 'More than one level-1 heading.';
        $hits = $h1;
    } elseif (count($setext) >= 2) {
        $strength = 0.8;
        $note = 'Multiple setext level-1 headings.';
        $hits = $setext;
    } elseif (count($h1) === 1 && count($h3) > 0 && count($h2) === 0) {
        $strength = 0.6;
        $note = 'A level-1 heading followed by a level-3 heading.';
        $hits = $h1;
    }

    return ['strength' => $strength, 'hits' => $hits, 'count' => count($hits), 'note' => $note];
}

function detect_emoji(string $text, array $stats, array $rule): array
{
    $re = '~[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}]~u';
    $hits = hits_for($re, $text, 30);
    $n = count($hits);
    $strength = $n >= 2 ? min(1.0, $n / 4.0) : 0.0;
    return [
        'strength' => $strength,
        'hits' => $hits,
        'count' => $n,
        'note' => $n > 0 ? sprintf('%d emoji character%s.', $n, $n === 1 ? '' : 's') : '',
    ];
}

function detect_curly_quotes(string $text, array $stats, array $rule): array
{
    $curly = hits_for('~[“”‘’]~u', $text, 80);
    $straight = hits_for('~["\']~u', $text, 80);
    $curlyCount = count($curly);
    $straightCount = count($straight);
    $ratio = $curlyCount + $straightCount > 0 ? $curlyCount / ($curlyCount + $straightCount) : 0.0;
    $strength = 0.0;
    if ($curlyCount >= 2 && $ratio >= 0.5) {
        $strength = min(1.0, $curlyCount / 6.0);
    }
    return [
        'strength' => $strength,
        'hits' => $curly,
        'count' => $curlyCount,
        'note' => $curlyCount > 0 ? sprintf('%d curly quote%s; %.0f%% of all quotes.', $curlyCount, $curlyCount === 1 ? '' : 's', $ratio * 100) : '',
    ];
}

function detect_markdown(string $text, array $stats, array $rule): array
{
    $found = [];
    $types = [];

    $add = static function (string $re, string $type, float $weight) use (&$found, &$types, $text): void {
        $hits = hits_for($re, $text, 60);
        if ($hits !== []) {
            $types[$type] = ($types[$type] ?? 0) + count($hits);
            foreach ($hits as $hit) {
                $hit['type'] = $type;
                $found[] = $hit;
            }
        }
    };

    $add('~\*\*[^*\n]{1,200}\*\*~u', 'bold', 1.5);
    $add('~__[^_\n]{1,200}__~u', 'bold', 1.5);
    $add('~^#{1,6}\s+\S[^\n]*$~mu', 'heading', 1.0);
    $add('~(?<!!)\[[^\]\n]{1,120}\]\([^)\n]{1,300}\)~u', 'link', 1.5);
    $add('~^```~mu', 'fence', 2.5);
    $add('~^\s*(?:---+|\*\*\*+|___+)\s*$~mu', 'rule', 0.7);
    $add('~^\s*\|.+\|\s*$~mu', 'table', 1.5);
    $add('~^[ \t]*[-*+]\s+\S[^\n]*$~mu', 'bullet', 0.25);

    $found = merge_hits($found, $text);
    $score = 0.0;
    foreach ($types as $type => $n) {
        $score += match ($type) {
            'bold' => 1.5 * min(3, $n),
            'link' => 1.5 * min(3, $n),
            'heading' => 1.0 * min(4, $n),
            'fence' => 2.5 * min(2, $n),
            'table' => 1.5 * min(2, $n),
            'rule' => 0.7 * min(2, $n),
            'bullet' => 0.25 * min(4, $n),
            default => 0.0,
        };
    }
    $strength = min(1.0, $score / 3.0);
    $typeList = array_keys(array_filter($types));
    return [
        'strength' => $strength,
        'hits' => $found,
        'count' => count($found),
        'note' => $typeList === [] ? '' : 'Found: ' . implode(', ', $typeList) . '.',
    ];
}

function detect_em_dash(string $text, array $stats, array $rule): array
{
    $hits = hits_for('~—~u', $text, 40);
    $n = count($hits);
    $spaced = 0;
    foreach ($hits as $hit) {
        $before = $hit['start'] > 0 ? substr($text, $hit['start'] - 1, 1) : '';
        $after = substr($text, $hit['end'], 1);
        if ($before === ' ' || $after === ' ') {
            $spaced++;
        }
    }
    $density = $n / max(1, $stats['words']) * 100;
    $strength = 0.0;
    if ($n >= 2 && $density >= 0.4) {
        $strength = min(1.0, $density / 1.5);
        if ($spaced > 0) {
            $strength = min(1.0, $strength * 1.1);
        }
    }
    return [
        'strength' => $strength,
        'hits' => $hits,
        'count' => $n,
        'note' => $n > 0 ? sprintf('%d em dash%s (%.1f per 100 words).', $n, $n === 1 ? '' : 'es', $density) : '',
    ];
}

function detect_abrupt_cutoff(string $text, array $stats, array $rule): array
{
    $trimmed = rtrim($text);
    if ($trimmed === '' || $stats['words'] < 30) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }
    $last = mb_substr($trimmed, -1, 1, 'UTF-8');
    if (preg_match('~[.!?"\'”’\)\]\}»…]~u', $last)) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }

    $tail = mb_substr($trimmed, -120, null, 'UTF-8');
    $strength = 0.0;
    $reason = '';
    if (preg_match('~[,;:\-–—]$~u', $last)) {
        $strength = 0.7;
        $reason = 'Ends on punctuation that expects more text.';
    } elseif (preg_match('~\b(?:and|or|but|the|a|an|of|to|in|with|that|which|for|on|at|by|from|as|is|was|were|their|his|her)$~iu', $trimmed)) {
        $strength = 0.8;
        $reason = 'Ends on a dangling word.';
    } elseif (preg_match('~[\'"“‘\(\[\{]$~u', $last)) {
        $strength = 0.6;
        $reason = 'Ends inside a quote or bracket.';
    }

    $hits = [];
    if ($strength > 0) {
        $hits[] = [
            'start' => strlen($trimmed) - strlen($tail),
            'end' => strlen($trimmed),
            'text' => $tail,
        ];
    }
    return ['strength' => $strength, 'hits' => $hits, 'count' => $strength > 0 ? 1 : 0, 'note' => $reason];
}

function detect_canned_page(string $text, array $stats, array $rule): array
{
    $headingRe = '~^\s*#{0,6}\s*(?:About Me|My Contributions|My Interests|My Wikipedia Timeline|Let\'?s Connect!?|Let\'?s Collaborate!?|How I Contribute|Welcome(?: To My User Page)?!?|Fun Facts|Awards and Recognition)\s*$~imu';
    $hits = merge_hits(hits_for($headingRe, $text, 15), $text);
    $heads = count($hits);
    $phrases = hits_for('~\b(?:Happy Editing!|Feel free to leave a message on my|I enjoy writing about|I ensure accuracy)\b~iu', $text, 10);
    $count = $heads + count($phrases);
    $strength = $count >= 2 ? min(1.0, $count / 4.0) : 0.0;
    return [
        'strength' => $strength,
        'hits' => merge_hits(array_merge($hits, $phrases), $text),
        'count' => $count,
        'note' => $count >= 2 ? 'Looks like the “About Me / My Contributions / Let’s Connect” template.' : '',
    ];
}

function detect_isbn_invalid(string $text, array $stats, array $rule): array
{
    $hits = [];
    $invalid = [];
    if (preg_match_all('~\bISBN(?:-1[03])?:?\s*((?:\d[\s-]?){9,12}[\dXx])~u', $text, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as $index => $pair) {
            $digits = preg_replace('~[^0-9Xx]~', '', (string) $pair[0]);
            if (strlen($digits) === 13 && !is_valid_isbn13($digits)) {
                $invalid[] = $digits;
                $offset = (int) $matches[0][$index][1];
                $full = (string) $matches[0][$index][0];
                $hits[] = ['start' => $offset, 'end' => $offset + strlen($full), 'text' => $full];
            } elseif (strlen($digits) === 10 && !is_valid_isbn10($digits)) {
                $invalid[] = $digits;
                $offset = (int) $matches[0][$index][1];
                $full = (string) $matches[0][$index][0];
                $hits[] = ['start' => $offset, 'end' => $offset + strlen($full), 'text' => $full];
            }
        }
    }
    return [
        'strength' => $invalid === [] ? 0.0 : 1.0,
        'hits' => $hits,
        'count' => count($invalid),
        'note' => $invalid === [] ? '' : 'Invalid check digit: ' . implode(', ', array_slice($invalid, 0, 4)),
    ];
}

function is_valid_isbn10(string $isbn): bool
{
    if (strlen($isbn) !== 10) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 10; $i++) {
        $char = $isbn[$i];
        $value = $char === 'X' || $char === 'x' ? 10 : (int) $char;
        if ($char !== 'X' && $char !== 'x' && !ctype_digit($char)) {
            return false;
        }
        $sum += (10 - $i) * $value;
    }
    return $sum % 11 === 0;
}

function is_valid_isbn13(string $isbn): bool
{
    if (strlen($isbn) !== 13 || !ctype_digit($isbn)) {
        return false;
    }
    if (!str_starts_with($isbn, '978') && !str_starts_with($isbn, '979')) {
        return false;
    }
    $sum = 0;
    for ($i = 0; $i < 13; $i++) {
        $sum += (int) $isbn[$i] * ($i % 2 === 0 ? 1 : 3);
    }
    return $sum % 10 === 0;
}

function detect_book_no_page(string $text, array $stats, array $rule): array
{
    $hits = [];
    $candidates = [];
    if (preg_match_all('~<ref[^>]*>(.*?)</ref>~is', $text, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as $index => $pair) {
            $inner = (string) $pair[0];
            if (preg_match('~\{\{\s*cite book\b~iu', $inner) && !preg_match('~\|\s*pages?\s*=~iu', $inner)) {
                $candidates[] = [$matches[0][$index][0], (int) $matches[0][$index][1]];
            }
        }
    }
    if (preg_match_all('~\{\{\s*cite book\b[^}]*\}\}~iu', $text, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $pair) {
            $inner = (string) $pair[0];
            if (!preg_match('~\|\s*pages?\s*=~iu', $inner)) {
                $candidates[] = [$inner, (int) $pair[1]];
            }
        }
    }
    foreach ($candidates as [$candidate, $offset]) {
        $candidate = (string) $candidate;
        $hits[] = ['start' => $offset, 'end' => $offset + strlen($candidate), 'text' => trim($candidate)];
    }
    $hits = merge_hits($hits, $text);
    $n = count($hits);
    $strength = $n > 0 ? min(1.0, $n / 2.0) : 0.0;
    return ['strength' => $strength, 'hits' => $hits, 'count' => $n, 'note' => $n > 0 ? sprintf('%d book citation%s without a page.', $n, $n === 1 ? '' : 's') : ''];
}

function detect_refs_unused(string $text, array $stats, array $rule): array
{
    if (!preg_match('~<references[^>]*>(.*?)</references>~is', $text, $refBlock, PREG_OFFSET_CAPTURE)) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }
    $inner = (string) $refBlock[1][0];
    $body = substr($text, 0, (int) $refBlock[0][1]) . substr($text, (int) $refBlock[0][1] + strlen((string) $refBlock[0][0]));
    if (!preg_match_all('~<ref\s+name\s*=\s*["\']([^"\']+)["\']~i', $inner, $names)) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }
    $hits = [];
    $unused = [];
    foreach (array_unique($names[1]) as $name) {
        $quoted = preg_quote($name, '~');
        if (!preg_match('~<ref[^>]*name\s*=\s*["\']' . $quoted . '["\']~i', $body)) {
            $unused[] = $name;
            $offset = strpos($inner, 'name="' . $name . '"');
            if ($offset === false) {
                $offset = strpos($inner, "name='" . $name . "'");
            }
            if ($offset !== false) {
                $start = (int) $refBlock[0][1] + 1 + $offset;
                $hits[] = ['start' => $start, 'end' => $start + strlen($name), 'text' => $name];
            }
        }
    }
    $n = count($unused);
    return [
        'strength' => $n > 0 ? min(1.0, $n / 2.0) : 0.0,
        'hits' => $hits,
        'count' => $n,
        'note' => $n > 0 ? 'Defined but unused: ' . implode(', ', array_slice($unused, 0, 4)) : '',
    ];
}

function detect_ref_errors(string $text, array $stats, array $rule): array
{
    $hits = [];
    $count = 0;
    $citeErrors = hits_for('~\bCite error\b~u', $text, 10);
    $count += count($citeErrors);
    $hits = array_merge($hits, $citeErrors);

    $open = preg_match_all('~<ref\b(?![^>]*/>)~i', $text);
    $close = preg_match_all('~</ref>~i', $text);
    if ($open !== false && $close !== false && $open > $close) {
        $count++;
        $lastRef = strrpos($text, '<ref');
        $hits[] = [
            'start' => $lastRef === false ? 0 : $lastRef,
            'end' => $lastRef === false ? 4 : $lastRef + 4,
            'text' => '<ref',
        ];
    }

    $escaped = hits_for('~&lt;/?ref\b~u', $text, 10);
    $count += count($escaped);
    $hits = array_merge($hits, $escaped);

    return [
        'strength' => $count > 0 ? min(1.0, $count / 2.0) : 0.0,
        'hits' => merge_hits($hits, $text),
        'count' => $count,
        'note' => $count > 0 ? 'Broken citation markup.' : '',
    ];
}

function detect_slop_structure(string $text, array $stats, array $rule): array
{
    $types = [];
    $hits = [];

    $paragraphs = preg_split('~\n\s*\n~u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $shortParagraphs = 0;
    foreach ($paragraphs as $paragraph) {
        if (word_count($paragraph) <= 8) {
            $shortParagraphs++;
        }
    }
    if (count($paragraphs) >= 4 && $shortParagraphs / count($paragraphs) >= 0.5) {
        $types['one-line paragraph stacks'] = true;
        foreach (array_slice($paragraphs, 0, 2) as $paragraph) {
            $offset = strpos($text, $paragraph);
            if ($offset !== false) {
                $hits[] = ['start' => $offset, 'end' => $offset + strlen($paragraph), 'text' => trim($paragraph)];
            }
        }
    }

    $sentences = split_sentences($text);
    $fragments = 0;
    foreach ($sentences as $sentence) {
        if (word_count($sentence) <= 4) {
            $fragments++;
        }
    }
    if ($fragments >= 4) {
        $types['fragment drumbeat'] = true;
    }

    $starters = [];
    foreach ($sentences as $sentence) {
        $first = mb_strtolower((string) preg_replace('~^\W+~u', '', $sentence), 'UTF-8');
        $first = preg_split('~\s+~u', $first)[0] ?? '';
        if ($first !== '') {
            $starters[$first] = ($starters[$first] ?? 0) + 1;
        }
    }
    if ($starters !== [] && max($starters) >= 3) {
        $types['repeated sentence starters'] = true;
    }

    $listDumps = hits_for('~[^.!?\n]{0,260}(?:,[^,.\n]+){7,}[^.!?\n]*[.!?]~u', $text, 5);
    if ($listDumps !== []) {
        $types['list dumps'] = true;
        $hits = array_merge($hits, $listDumps);
    }

    $bullets = hits_for('~^[ \t]*[-*+]\s+\S[^\n]*$~mu', $text, 40);
    if (count($bullets) >= 5) {
        $total = 0;
        foreach ($bullets as $bullet) {
            $total += word_count($bullet['text']);
        }
        if ($total / count($bullets) <= 8) {
            $types['bullets for everything'] = true;
            $hits = array_merge($hits, array_slice($bullets, 0, 5));
        }
    }

    $scaffold = hits_for('~\b(?:and honestly|and look|so yeah)\b~iu', $text, 5);
    if ($scaffold !== []) {
        $types['fake-unscripted scaffolding'] = true;
        $hits = array_merge($hits, $scaffold);
    }

    $headings = hits_for('~^#{1,6}\s+\S[^\n]*$~mu', $text, 20);
    if ($stats['words'] < 220 && count($headings) >= 2) {
        $types['over-structured short text'] = true;
    }

    $tail = mb_substr($text, -400, null, 'UTF-8');
    if (preg_match('~\b(?:to recap|in summary|to sum up)\b~iu', $tail)) {
        $types['recap ending'] = true;
    }

    $hits = merge_hits($hits, $text);
    $strength = min(1.0, count($types) / 3.0);

    return [
        'strength' => $strength,
        'hits' => array_slice($hits, 0, 30),
        'count' => count($types),
        'note' => $types === [] ? '' : 'Found: ' . implode(', ', array_keys($types)) . '.',
    ];
}

function detect_slop_formatting(string $text, array $stats, array $rule): array
{
    $signals = 0;
    $hits = [];

    $exclamations = hits_for('~!~u', $text, 40);
    if (count($exclamations) >= 3) {
        $signals++;
        $hits = array_merge($hits, array_slice($exclamations, 0, 6));
    }

    $unicodeBold = hits_for('~[\x{1D400}-\x{1D7FF}]~u', $text, 40);
    if (count($unicodeBold) >= 2) {
        $signals++;
        $hits = array_merge($hits, $unicodeBold);
    }

    $tableRows = hits_for('~^\s*\|.*\|\s*$~mu', $text, 20);
    if (count($tableRows) >= 3) {
        $first = $tableRows[0]['text'];
        $columns = max(1, substr_count($first, '|') - 1);
        if ($columns <= 2) {
            $signals++;
            $hits = array_merge($hits, array_slice($tableRows, 0, 5));
        }
    }

    return [
        'strength' => min(1.0, $signals / 2.0),
        'hits' => merge_hits($hits, $text),
        'count' => $signals,
        'note' => $signals === 0 ? '' : 'Formatting signals: ' . $signals . '.',
    ];
}

function detect_slop_social(string $text, array $stats, array $rule): array
{
    $types = [];
    $hits = [];

    $lines = array_values(array_filter(array_map('trim', preg_split('~\n~u', trim($text)) ?: [])));
    if (count($lines) >= 8) {
        $short = 0;
        foreach ($lines as $line) {
            if (word_count($line) <= 12) {
                $short++;
            }
        }
        $blanks = substr_count(trim($text), "\n\n");
        if ($short / count($lines) >= 0.7 && $blanks <= 1) {
            $types['broetry'] = true;
        }
    }

    $patterns = [
        '~\bI\'?m (?:thrilled|excited|humbled|proud) to (?:announce|share)\b~iu',
        '~\bRead that again\b~iu',
        '~\bLet that sink in\b~iu',
        '~\bI\'?ll say it louder\b~iu',
        '~\bAgree\?~iu',
        '~\bThoughts\?~iu',
        '~\bHere are \d+ lessons\b~iu',
        '~\bI don\'?t usually post this\b~iu',
        '~\bThis might be controversial\b~iu',
        '~(?:^|\s)🧵(?:\s|$)~u',
        '~(?:^|\n)1/\s~u',
        '~\bThat\'?s it\. That\'?s the (?:post|tweet)\b~iu',
        '~\bP\.S\. (?:Repost|Share|Follow)\b~iu',
        '~\bNo fluff,? just value\b~iu',
        '~\bGreat insights!?\b~iu',
        '~\bSo true!?\b~iu',
        '~\bThanks for sharing\b~iu',
        '~\bI failed\. I was broke\b~iu',
        '~\bEveryone says [^.]{1,60}\. They\'?re wrong\b~iu',
        '~(?:#\w+[ \t]*){8,}~u',
        '~\bI was fired\. Best thing that ever happened\b~iu',
        '~\bUnpopular opinion\s*:~iu',
        '~\bStop doing\b~iu',
    ];

    $patternHits = [];
    foreach ($patterns as $re) {
        foreach (hits_for($re, $text, 10) as $hit) {
            $patternHits[] = $hit;
        }
    }
    $patternHits = merge_hits($patternHits, $text);
    if ($patternHits !== []) {
        $types['social-media hooks'] = true;
        $hits = array_merge($hits, array_slice($patternHits, 0, 8));
    }

    $strength = min(1.0, (count($types) + min(1.0, count($patternHits) / 3.0)) / 2.0);

    return [
        'strength' => $strength,
        'hits' => merge_hits($hits, $text),
        'count' => count($patternHits),
        'note' => $types === [] ? '' : 'Found: ' . implode(', ', array_keys($types)) . '.',
    ];
}

function detect_human_signals(string $text, array $stats, array $rule): array
{
    $words = max(1, $stats['words']);
    $evidence = 0.0;
    $notes = [];
    $hits = [];

    $contractions = hits_for('~\b\w+(?:\'|’)(?:t|s|re|ve|ll|d|m)\b~iu', $text, 40);
    $rate = count($contractions) / $words * 100;
    if ($rate >= 0.8) {
        $evidence += 0.3;
        $notes[] = 'contractions';
        $hits = array_merge($hits, array_slice($contractions, 0, 3));
    }

    $firstPerson = hits_for('~\b(?:I|we|my|our|me|us)\b~u', $text, 40);
    if (count($firstPerson) / $words * 100 >= 0.8) {
        $evidence += 0.2;
        $notes[] = 'first person';
    }

    $plainVerbs = hits_for('~\b(?:wrote|moved|used|tried|died|bought|built|said)\b~iu', $text, 20);
    if ($plainVerbs !== []) {
        $evidence += 0.15;
        $notes[] = 'plain verbs';
    }

    $copulas = hits_for('~\b(?:is|are|was|were)\b~iu', $text, 200);
    if (count($copulas) / max(1, $stats['sentences']) >= 1.2) {
        $evidence += 0.1;
        $notes[] = 'plain is/are sentences';
    }

    $qualifiers = hits_for('~\b(?:very|perhaps|tends? to|pretty|really|quite|maybe|probably)\b~iu', $text, 30);
    if (count($qualifiers) >= 3) {
        $evidence += 0.1;
        $notes[] = 'qualifiers';
    }

    $lengths = $stats['sentence_lengths'];
    $n = count($lengths);
    if ($n >= 5) {
        $mean = array_sum($lengths) / $n;
        $variance = 0.0;
        foreach ($lengths as $length) {
            $variance += ($length - $mean) ** 2;
        }
        $cv = $mean > 0 ? sqrt($variance / $n) / $mean : 0.0;
        if ($cv >= 0.55) {
            $evidence += 0.25;
            $notes[] = 'varied sentence lengths';
        }
    }

    $asides = hits_for('~\([^)]{4,80}\)~u', $text, 20);
    if (count($asides) >= 2) {
        $evidence += 0.1;
        $notes[] = 'parenthetical asides';
    }

    $evidence = min(1.0, $evidence);
    return [
        'strength' => $evidence,
        'hits' => array_slice(merge_hits($hits, $text), 0, 4),
        'count' => count($notes),
        'note' => $notes === [] ? '' : 'Human-leaning: ' . implode(', ', $notes) . '.',
    ];
}
