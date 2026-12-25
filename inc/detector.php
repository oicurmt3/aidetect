<?php
declare(strict_types=1);

/**
 * The detection engine.
 *
 * Everything is deliberately transparent: each rule from the rulebook is
 * either run as a regex, handled by a small structural check below, or
 * marked manual. In article mode the rules are blended with a word-pattern
 * check (word_patterns.php). Scores are not a probability.
 */

require_once __DIR__ . '/data.php';
require_once __DIR__ . '/word_patterns.php';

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
    $findingHits = [];
    $allHits = [];
    $fixedFloors = fixed_signal_floors();
    $humanChecked = false;
    $checked = 0;

    foreach ($book['rules'] as $rule) {
        if (!in_array($mode, $rule['modes'] ?? ['article'], true)) {
            continue;
        }
        if (!empty($rule['manual'])) {
            continue;
        }

        $checked++;
        $categories[$rule['category']]['checked']++;
        $humanChecked = $humanChecked || $rule['id'] === 'human_signals';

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
        $isHuman = ((int) $rule['weight']) < 0;
        $note = (string) ($result['note'] ?? '');

        // A quoted refusal ("I cannot help with that request") is reported
        // speech, not a chatbot talking, so it does not set a floor.
        $isFixed = isset($fixedFloors[$rule['id']]);
        $floor = $isFixed ? $fixedFloors[$rule['id']] : 0;
        if (in_array($rule['id'], ['knowledge_cutoff', 'refusal'], true) && hits_all_quoted($hits, $text)) {
            $floor = 0;
            $note = trim($note . ' Found only inside quotation marks, so it does not raise the score.');
        }

        $findings[] = [
            'id' => $rule['id'],
            'density' => !empty($rule['density']),
            'category' => $rule['category'],
            'category_label' => $book['categories'][$rule['category']]['label'] ?? $rule['category'],
            'title' => $rule['title'],
            'summary' => $rule['summary'],
            'advice' => $rule['advice'],
            'source' => $rule['source'] ?? '',
            'weight' => (int) $rule['weight'],
            'strength' => $strength,
            'points' => 0.0,
            'share' => 1.0,
            'floor' => $floor,
            'is_fixed' => $isFixed,
            'count' => (int) ($result['count'] ?? count($hits)),
            'hits' => array_slice($hits, 0, 10),
            'note' => $note,
            'is_human' => $isHuman,
        ];
        $findingHits[] = $hits;

        if (!$isHuman) {
            $findingIndex = count($findings) - 1;
            foreach ($hits as $hit) {
                $hit['finding'] = $findingIndex;
                $hit['rule_id'] = $rule['id'];
                $hit['rule_title'] = $rule['title'];
                $hit['rule_advice'] = $rule['advice'];
                $hit['rule_summary'] = $rule['summary'];
                $hit['category'] = $rule['category'];
                $allHits[] = $hit;
            }
        }
    }

    // Several word lists overlap ("pivotal" is in four). The strongest rule
    // claims each short match first; later rules score less for the same words.
    $calibration = score_calibration();
    $lengthFactor = length_factor($words, $calibration);
    $order = array_keys($findings);
    usort($order, static function (int $a, int $b) use ($findings): int {
        return ($findings[$b]['weight'] * $findings[$b]['strength']) <=> ($findings[$a]['weight'] * $findings[$a]['strength']);
    });
    $claimed = [];
    foreach ($order as $index) {
        $finding = $findings[$index];
        if ($finding['is_human']) {
            $ramp = ramp($words, $calibration['human_from'], $calibration['human_full']);
            $value = abs($finding['weight']) / 10 * $calibration['baseline'] * $finding['strength'] * $ramp;
            $humanPoints += $value;
            $findings[$index]['points'] = round(-$value, 2);
            continue;
        }
        $categories[$finding['category']]['fired']++;
        if ($finding['is_fixed']) {
            continue;
        }
        if ($finding['density']) {
            // Already a rate, so text length does not change it.
            $value = $finding['weight'] * $finding['strength'];
        } else {
            // Repeats add less each time, and points are scaled for length.
            $share = unclaimed_share($findingHits[$index], $claimed);
            $value = $finding['weight'] * sqrt(min(12, max(1, $finding['count']))) / 2 * sqrt($share) * $lengthFactor;
            $findings[$index]['share'] = round($share, 2);
        }
        $findings[$index]['points'] = round($value, 2);
        $points += $value;
        $categories[$finding['category']]['points'] += $value;
    }
    foreach ($allHits as &$hit) {
        $hit['points'] = $findings[$hit['finding']]['points'];
        unset($hit['finding']);
    }
    unset($hit);

    // The baseline stands for "nothing human-looking seen yet". Human signals
    // take it away, so plain human prose ends near zero. It applies only when
    // the human-signals rule is switched on.
    $baseline = $humanChecked
        ? $calibration['baseline'] * ramp($words, $calibration['baseline_from'], $calibration['baseline_full'])
        : 0.0;
    $ruleEvidence = max(0.0, $points + $baseline - $humanPoints);
    $evidence = $ruleEvidence;

    // Without human signals, evidence is on a different scale, so it has its
    // own anchors.
    $anchors = $calibration[$humanChecked ? 'anchors' : 'anchors_rules_only'];
    $sensitivity = $sensitivity !== null
        ? max(0, min(100, $sensitivity))
        : (function_exists('setting_sensitivity') ? setting_sensitivity() : 50);
    $ruleScore = evidence_to_score($ruleEvidence * sensitivity_gain($sensitivity, $anchors), $anchors);
    $score = $ruleScore;

    // In article mode the word patterns are blended in. The blend has its own
    // anchors, set stricter so that fewer human texts are flagged.
    $wordScore = null;
    $wordValue = $mode === 'article' && setting_word_patterns() ? word_pattern_value($text, $words) : null;
    if ($wordValue !== null) {
        $blend = word_pattern_model()[$humanChecked ? 'with_human_signals' : 'rules_only'];
        $anchors = $blend['anchors'];
        $evidence = word_pattern_blend($ruleEvidence, $wordValue, $blend);
        $score = evidence_to_score($evidence * sensitivity_gain($sensitivity, $anchors), $anchors);
        $wordScore = word_pattern_score($wordValue);
    }

    // Direct traces of a chatbot (a refusal, a leaked citation token, a
    // tracking link) set a minimum score instead of adding evidence.
    $floor = 0;
    foreach ($findings as $finding) {
        $floor = max($floor, (int) $finding['floor']);
    }

    // A comment or edit summary that stacks several canned compliance
    // formulas is a stronger signal than any one formula alone.
    $formulaHits = 0;
    $formulaRules = 0;
    foreach ($findings as $finding) {
        if ($finding['category'] === 'summary' || $finding['id'] === 'customer_service') {
            $formulaHits += (int) $finding['count'];
            $formulaRules++;
        }
        if ($finding['id'] === 'slop_social' && (int) $finding['count'] >= 4) {
            $floor = max($floor, 60);
        }
    }
    if ($formulaHits >= 6 && $formulaRules >= 2) {
        $floor = max($floor, 65);
    }
    $score = max(0, min(97, max($score, $floor)));

    // A short sample cannot support rhythm or density claims.
    $confidence = 'good';
    $confidenceNote = 'Enough text for the rhythm and density checks to mean something.';
    if ($words < $calibration['min_words']) {
        $confidence = 'low';
        $confidenceNote = 'Short sample: phrase and formatting checks still apply, but rhythm and density checks need more text.';
    } elseif ($words < 200) {
        $confidence = 'moderate';
        $confidenceNote = 'Fairly short: accuracy improves from about 200 words.';
    }

    $band = score_band($score);
    $tooShort = $mode === 'article' && $words > 0 && $words < $calibration['min_words'] && $score < 55;
    if ($tooShort) {
        $band = [
            'key' => 'low',
            'label' => 'Too short to judge',
            'summary' => 'Under ' . $calibration['min_words'] . ' words, there is rarely enough to go on, so a low score does not mean a person wrote this. Add more text if you can.',
        ];
    }

    // How unusual this is for human writing. Sensitivity does not change it.
    // Left out when the score came from a fixed minimum.
    $humanPercent = $mode === 'article' && !$tooShort && $words > 0 && $floor < $score
        ? human_percent($evidence, $anchors)
        : null;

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
        'baseline' => round($baseline, 2),
        'evidence' => round($evidence, 2),
        'rule_evidence' => round($ruleEvidence, 2),
        'rule_score' => $ruleScore,
        'word_score' => $wordScore,
        'floor' => $floor,
        'human_percent' => $humanPercent,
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

/**
 * Whether an edited text has fewer AI signals than the original.
 *
 * Scores stop at 97 and can tie, so evidence decides next: it still moves when
 * the score cannot.
 */
function result_is_better(array $candidate, array $original): bool
{
    if ((int) $candidate['score'] !== (int) $original['score']) {
        return (int) $candidate['score'] < (int) $original['score'];
    }
    $change = (float) $candidate['evidence'] - (float) $original['evidence'];
    if (abs($change) > 0.05) {
        return $change < 0;
    }
    return (int) $candidate['fired'] < (int) $original['fired'];
}

/** Score calibration, fitted on labelled texts by tools/accuracy/fit.py. */
function score_calibration(): array
{
    static $calibration = null;
    if ($calibration === null) {
        $calibration = require __DIR__ . '/data/calibration.php';
    }
    return $calibration;
}

/** Scale factor that makes points comparable between short and long texts. */
function length_factor(int $words, array $calibration): float
{
    $length = max((int) $calibration['length_min'], $words);
    return ($calibration['length_reference'] / $length) ** $calibration['length_exponent'];
}

/** Map evidence to 0–97 by straight lines between the calibrated anchors. */
function evidence_to_score(float $evidence, array $anchors): int
{
    $previous = [0.0, 0.0];
    foreach ($anchors as [$at, $score]) {
        if ($evidence <= $at) {
            $share = $at > $previous[0] ? ($evidence - $previous[0]) / ($at - $previous[0]) : 1.0;
            return (int) round($previous[1] + $share * ($score - $previous[1]));
        }
        $previous = [(float) $at, (float) $score];
    }
    return (int) round($previous[1]);
}

/**
 * What sensitivity multiplies the evidence by.
 *
 * It moves the point that scores 55. At 50 that is the third anchor, at 100 the
 * second and at 0 the fourth. Settings in between move evenly.
 */
function sensitivity_gain(int $sensitivity, array $anchors): float
{
    [, [$loose], [$normal], [$strict]] = $anchors;
    $limit = $sensitivity >= 50 ? $normal / $loose : $normal / $strict;
    return 1.0 + ($limit - 1.0) * abs($sensitivity - 50) / 50;
}

/** 0 below $from, 1 above $full, and a straight line between. */
function ramp(float $value, float $from, float $full): float
{
    return max(0.0, min(1.0, ($value - $from) / ($full - $from)));
}

/** Rough share of human test texts with at least this much evidence. */
function human_percent(float $evidence, array $anchors): float
{
    $previous = [0.0, 100.0];
    foreach ($anchors as [$at, , $percent]) {
        if ($evidence <= $at) {
            $share = $at > $previous[0] ? ($evidence - $previous[0]) / ($at - $previous[0]) : 1.0;
            return $previous[1] + $share * ($percent - $previous[1]);
        }
        $previous = [(float) $at, (float) $percent];
    }
    return $previous[1];
}

/** Plain wording for the comparison with human writing. */
function human_percent_text(?float $percent): string
{
    if ($percent === null) {
        return '';
    }
    if ($percent < 1) {
        return 'Fewer than 1 in 100 human texts in our tests scored this high.';
    }
    if ($percent > 60) {
        return 'Most human texts in our tests scored this high or higher.';
    }
    if ($percent >= 40) {
        return 'About half of the human texts in our tests scored this high or higher.';
    }
    return 'About 1 in ' . max(2, (int) round(100 / $percent)) . ' human texts in our tests scored this high or higher.';
}

/**
 * Score a long text in sections of about 300 words.
 *
 * One AI-written section can disappear inside a long human document, so each
 * section gets its own score. Returns [] when the text is too short to split.
 *
 * @return array<int,array{index:int,words:int,score:int,band:array,opening:string}>
 */
function analyse_sections(string $text, string $mode, ?int $sensitivity = null, int $target = 300): array
{
    if (word_count($text) < $target * 2) {
        return [];
    }
    $chunks = [];
    $current = '';
    $count = 0;
    foreach (preg_split('~\n\s*\n~u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $paragraph) {
        $pieces = word_count($paragraph) > $target ? split_sentences($paragraph) : [$paragraph];
        foreach ($pieces as $position => $piece) {
            $current .= ($current === '' ? '' : ($position === 0 ? "\n\n" : ' ')) . $piece;
            $count += word_count($piece);
            if ($count >= $target) {
                $chunks[] = $current;
                $current = '';
                $count = 0;
            }
        }
    }
    if ($current !== '') {
        if ($count < $target / 2 && $chunks !== []) {
            $chunks[count($chunks) - 1] .= "\n\n" . $current;
        } else {
            $chunks[] = $current;
        }
    }
    if (count($chunks) < 2) {
        return [];
    }

    $sections = [];
    foreach ($chunks as $index => $chunk) {
        $result = analyse_text($chunk, $mode, $sensitivity);
        $sections[] = [
            'index' => $index + 1,
            'words' => (int) $result['words'],
            'score' => (int) $result['score'],
            'band' => $result['band'],
            'opening' => mb_strimwidth(trim((string) preg_replace('~\s+~u', ' ', $chunk)), 0, 90, '…', 'UTF-8'),
        ];
    }
    return $sections;
}

/**
 * Minimum scores for direct traces of a chatbot or hidden metadata.
 *
 * These rules never add evidence: one trace says something specific about how
 * the text was handled, not how AI-like the prose is.
 */
function fixed_signal_floors(): array
{
    return [
        'knowledge_cutoff' => 88,
        'refusal' => 88,
        'chatbot_artifacts' => 88,
        'vsrmark' => 55,
        'c2pa_wrapper' => 55,
        'utm_ai' => 40,
        'unicode_tags' => 40,
        'zero_width_steg' => 20,
        'reserved_ignorable' => 20,
        'noncharacter' => 20,
        'blank_carrier' => 15,
    ];
}

/** True when every match sits inside quotation marks in its own paragraph. */
function hits_all_quoted(array $hits, string $text): bool
{
    if ($hits === []) {
        return false;
    }
    foreach ($hits as $hit) {
        $before = substr($text, 0, (int) $hit['start']);
        $break = strrpos($before, "\n");
        $before = $break === false ? $before : substr($before, $break + 1);
        $open = substr_count($before, '"') % 2 === 1
            || substr_count($before, '“') > substr_count($before, '”');
        if (!$open) {
            return false;
        }
    }
    return true;
}

/**
 * Share of a rule's matches that no stronger rule has already counted.
 *
 * Only short matches take part. A long match, such as a whole list line,
 * would otherwise hide every word inside it.
 */
function unclaimed_share(array $hits, array &$claimed): float
{
    $total = 0;
    $new = 0;
    $spans = [];
    foreach ($hits as $hit) {
        $start = (int) $hit['start'];
        $end = (int) $hit['end'];
        $total++;
        if ($end - $start > 60) {
            $new++;
            continue;
        }
        $taken = false;
        foreach ($claimed as [$from, $to]) {
            if ($start < $to && $end > $from) {
                $taken = true;
                break;
            }
        }
        if (!$taken) {
            $new++;
            $spans[] = [$start, $end];
        }
    }
    foreach ($spans as $span) {
        $claimed[] = $span;
    }
    return $total === 0 ? 1.0 : $new / $total;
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
    $parts = preg_split(sentence_break_pattern(), $text, -1, PREG_SPLIT_OFFSET_CAPTURE) ?: [];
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

/**
 * Regex for the space between two sentences.
 *
 * The lookbehinds skip common abbreviations and single initials, so
 * "Dr. Smith met J. Jones" stays one sentence.
 */
function sentence_break_pattern(): string
{
    return '~(?<=[.!?]|[.!?]["”\'’)\]])'
        . '(?<!\bMr\.|\bMrs\.|\bMs\.|\bDr\.|\bProf\.|\bSt\.|\bJr\.|\bSr\.|\bvs\.|\be\.g\.|\bi\.e\.|\bNo\.|\bFig\.|\bapprox\.|\bca\.|\bal\.|\b[A-Z]\.)'
        . '\s+(?=[“"\'(\[]?[A-Z0-9])~u';
}

/** Split sentences without choking on common abbreviations. */
function split_sentences(string $text): array
{
    $parts = preg_split(sentence_break_pattern(), trim($text)) ?: [];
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
        $re = phrase_pattern_flexible($phrase);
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
    // Longer texts repeat more by chance, so the bar rises with length.
    $threshold = max(4, (int) ceil($tokenCount / 90));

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

/** Sentence-length variation: standard deviation ÷ mean, or null if unknown. */
function sentence_variation(array $lengths, int $minimum): ?float
{
    $n = count($lengths);
    if ($n < $minimum) {
        return null;
    }
    $mean = array_sum($lengths) / $n;
    if ($mean <= 0) {
        return null;
    }
    $variance = 0.0;
    foreach ($lengths as $length) {
        $variance += ($length - $mean) ** 2;
    }
    return sqrt($variance / $n) / $mean;
}

function detect_uniform_sentences(string $text, array $stats, array $rule): array
{
    $variation = sentence_variation($stats['sentence_lengths'], 8);
    if ($variation === null) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => 'Need at least 8 sentences.'];
    }
    return [
        'strength' => 1.0 - ramp($variation, 0.3, 0.5),
        'hits' => [],
        'count' => 1,
        'note' => sprintf('Sentence length varies by %.0f%% of the average across %d sentences.', $variation * 100, count($stats['sentence_lengths'])),
    ];
}

/**
 * Closing sentences that say nothing specific: the usual AI wrap-up.
 *
 * Looks at the last sentence of each paragraph of three or more sentences. One
 * with a number, name, citation or question in it is left alone. The humaniser
 * uses this too.
 *
 * @return array<int,array{start:int,end:int,text:string,cue:string}>
 */
function closing_lines(string $text): array
{
    $patterns = [
        '~(?:^|, )as (?:the|this|these|our|we|research|technology|society)\b[^,.;]{0,70}\b(?:continues?|evolves?|grows?|advances?|unfolds?|progress(?:es)?|moves? forward|look ahead)\b~iu',
        '~\b(?:promises?|continues?|remains?|serves?|stands?) (?:to|as|a|an)\b[^.]{0,60}\b(?:light|clarify|unravel|inspire|remind(?:er)?|shape|testament|beacon|symbol|evolve|reveal|deepen|essential|vital|crucial|important)\b~iu',
        '~\bplay(?:s|ed|ing)? (?:a|an) (?:\w+ )?(?:role|part) in\b~iu',
        '~\b(?:a|the) (?:\w+ ){0,2}(?:testament|reminder|invitation|call) (?:to|that|of|for)\b~iu',
        '~\b(?:lasting|enduring|true|transformative|profound) (?:\w+ )?(?:value|power|impact|legacy|importance|significance|influence)\b~iu',
        '~\b(?:a|an) (?:more|better|brighter)(?: \w+(?:,| and)?){0,4} (?:society|world|future|community|tomorrow|planet)\b~iu',
        '~\b(?:pav(?:e|es|ing) the way|for (?:years|generations|decades) to come|the future of|the possibilities are)\b~iu',
    ];
    $out = [];
    foreach (preg_split('~\n\s*\n~u', $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$paragraph, $offset]) {
        $sentences = array_values(array_filter(
            preg_split(sentence_break_pattern(), $paragraph, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: [],
            static fn (array $part): bool => trim($part[0]) !== ''
        ));
        if (count($sentences) < 3) {
            continue;
        }
        [$last, $at] = $sentences[count($sentences) - 1];
        $words = trim($last);
        if (str_ends_with($words, '?') || preg_match('~[\d⟦"“]|(?<=[\p{Ll},;] )\p{Lu}\p{Ll}~u', $words) === 1) {
            continue;
        }
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $words, $m) === 1) {
                $start = $offset + $at + strlen($last) - strlen(ltrim($last));
                $out[] = ['start' => $start, 'end' => $start + strlen($words), 'text' => $words, 'cue' => trim($m[0], " \t\n,")];
                break;
            }
        }
    }
    return $out;
}

function detect_generic_closing(string $text, array $stats, array $rule): array
{
    $hits = closing_lines($text);
    $n = count($hits);
    return [
        'strength' => $n > 0 ? 1.0 : 0.0,
        'hits' => $hits,
        'count' => $n,
        'note' => $n > 0 ? sprintf('%d paragraph%s with a wrap-up that says nothing specific.', $n, $n === 1 ? ' ends' : 's end') : '',
    ];
}

function detect_participle_tail(string $text, array $stats, array $rule): array
{
    // The excluded words end in "-ing" without adding a comment.
    $re = '~(,\s+(?:\w+ly\s+)?(?!(?:includ|dur|accord|regard|concern|follow|noth|someth|anyth|everyth|morn|even|exclud|depend|assum|bring|spring|string|build|wedd|ceil|ring|king|thing|sibling)(?:ing)?\b)\w{3,}ing\b)[^.!?\n]{5,}[.!?]~iu';
    $hits = [];
    if (preg_match_all($re, $text, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[1] as $pair) {
            $lead = strlen((string) $pair[0]) - strlen(ltrim((string) $pair[0], ", \t\n"));
            $start = (int) $pair[1] + $lead;
            $fragment = substr((string) $pair[0], $lead);
            $hits[] = ['start' => $start, 'end' => $start + strlen($fragment), 'text' => $fragment];
        }
    }
    $n = count($hits);
    // Full strength at 1.2 per 100 words; held back below 150 words, where
    // one match already looks like a high rate.
    $rate = $n / max(1, $stats['words']) * 100;
    return [
        'strength' => min(1.0, $rate / 1.2) * min(1.0, $stats['words'] / 150),
        'hits' => array_slice($hits, 0, 40),
        'count' => $n,
        'note' => $n > 0 ? sprintf('%d in %d words (%.1f per 100).', $n, $stats['words'], $rate) : '',
    ];
}

/** Figures and bracketed details per 100 words. */
function concrete_rates(string $text, int $words): array
{
    $words = max(1, $words);
    return [
        'numbers' => (int) preg_match_all('~\b\d~u', $text) / $words * 100,
        'brackets' => substr_count($text, '(') / $words * 100,
    ];
}

function detect_few_specifics(string $text, array $stats, array $rule): array
{
    if ($stats['words'] < 150) {
        return ['strength' => 0.0, 'hits' => [], 'count' => 0, 'note' => ''];
    }
    $rates = concrete_rates($text, $stats['words']);
    $strength = max(0.0, 1.0 - ($rates['numbers'] / 0.6 + $rates['brackets'] / 0.4));
    return [
        'strength' => $strength,
        'hits' => [],
        'count' => $strength > 0 ? 1 : 0,
        'note' => sprintf('%.1f figures and %.1f bracketed details per 100 words.', $rates['numbers'], $rates['brackets']),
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
    $sentenceCount = max(1, count($sentences));
    if ($fragments >= 4 && $fragments / $sentenceCount >= 0.25) {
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
    if ($starters !== [] && max($starters) >= 5 && max($starters) / $sentenceCount >= 0.35) {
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
        // Each line must also end like a sentence. Text pasted from a PDF or
        // an email has short lines too, but they break mid-sentence.
        $short = 0;
        foreach ($lines as $line) {
            if (word_count($line) <= 12 && preg_match('~[.!?:…]["”’)]?$~u', $line)) {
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

/** How strongly each human-writing signal shows, from 0 to 1. */
function human_signal_levels(string $text, array $stats): array
{
    $words = max(1, $stats['words']);
    $rate = static fn (string $re): float => (int) preg_match_all($re, $text) / $words * 100;
    $concrete = concrete_rates($text, $stats['words']);
    $variation = sentence_variation($stats['sentence_lengths'], 5);

    return [
        'first_person' => ramp($rate('~\b(?:I|my|me)\b~u'), 0, 2),
        'everyday_words' => ramp($rate('~\b(?:got|get|gets|said|says|went|put|came|thing|things|lot|bit|stuff|guy|kind of|sort of)\b~iu'), 0, 1),
        'qualifiers' => ramp($rate('~\b(?:very|perhaps|pretty|really|quite|maybe|probably|actually|just|though)\b~iu'), 0, 1.2),
        'plain_verbs' => ramp($rate('~\b(?:is|are|was|were|had|has|be|been)\b~iu'), 2, 6),
        'varied_rhythm' => $variation === null ? 0.0 : ramp($variation, 0.5, 0.8),
        'concrete' => min(1.0, 0.55 * $concrete['numbers'] / 2 + 0.45 * $concrete['brackets']),
    ];
}

/**
 * Human-writing signals, from 0 to 1.
 *
 * Each part is weighted by how well it separated human from AI writing in
 * testing. The weights are in inc/data/calibration.php.
 */
function detect_human_signals(string $text, array $stats, array $rule): array
{
    $labels = [
        'first_person' => 'first person',
        'everyday_words' => 'everyday words',
        'qualifiers' => 'qualifiers',
        'plain_verbs' => 'plain “is”, “was” and “had”',
        'varied_rhythm' => 'varied sentence lengths',
        'concrete' => 'figures and bracketed details',
    ];
    $parts = score_calibration()['human_parts'];
    $strength = 0.0;
    $notes = [];
    foreach (human_signal_levels($text, $stats) as $key => $level) {
        $strength += ($parts[$key] ?? 0) * $level;
        if ($level >= 0.35) {
            $notes[] = $labels[$key];
        }
    }
    return [
        'strength' => min(1.0, $strength),
        'hits' => [],
        'count' => count($notes),
        'note' => $notes === [] ? 'Only faint traces in this text.' : 'Human-leaning: ' . implode(', ', $notes) . '.',
    ];
}
