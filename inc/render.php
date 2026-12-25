<?php
declare(strict_types=1);

/**
 * Presentation helpers. All output goes through e().
 */

/** Category colour class, e.g. cat-ochre. */
function cat_class(string $category): string
{
    $book = rulebook();
    $colour = $book['categories'][$category]['colour'] ?? 'grey';
    return 'cat-' . $colour;
}

/** A score ring. The inline custom property drives the conic gradient. */
function render_gauge(array $result): string
{
    $score = max(0, min(100, (int) $result['score']));
    $label = 'AI-signal score ' . $score . ' out of 100';
    return '<div class="gauge" style="--score:' . $score . '" role="img" aria-label="' . e($label) . '">'
        . '<div class="gauge-inner">'
        . '<span class="gauge-num">' . $score . '</span>'
        . '<span class="gauge-of">/ 100</span>'
        . '</div></div>';
}

/** The two scores behind the total, with a note when they disagree. */
function render_score_parts(array $result): string
{
    if (!isset($result['word_score'])) {
        return '';
    }
    $rules = (int) $result['rule_score'];
    $words = (int) $result['word_score'];
    $html = '<dl class="score-parts">'
        . '<div><dt>Rules</dt><dd>' . $rules . '</dd></div>'
        . '<div><dt>Word patterns</dt><dd>' . $words . '</dd></div>'
        . '</dl>';
    if ($words >= 55 && $rules < 35) {
        $html .= '<p class="score-parts-note">The two checks disagree. The word choice looks like AI, but the rules found few signs. Read it closely before you decide.</p>';
    } elseif ($rules >= 55 && $words < 35) {
        $html .= '<p class="score-parts-note">The two checks disagree. The rules found signs of AI, but the word choice looks human. Read it closely before you decide.</p>';
    }
    return $html;
}

/** The categories that fired, as small bars. */
function render_category_bars(array $result): string
{
    $cats = [];
    foreach ($result['categories'] as $cat) {
        if ($cat['id'] === 'human') {
            continue;
        }
        if ($cat['points'] > 0) {
            $cats[] = $cat;
        }
    }
    usort($cats, static fn (array $a, array $b): int => $b['points'] <=> $a['points']);
    $maxPoints = 0.0;
    foreach ($cats as $cat) {
        $maxPoints = max($maxPoints, (float) $cat['points']);
    }

    $html = '<div class="cat-bars">';
    if ($cats === []) {
        $html .= '<p class="muted small">No category fired. That is a good sign — not a guarantee.</p>';
    } else {
        foreach ($cats as $cat) {
            $width = $maxPoints > 0 ? (int) round((float) $cat['points'] / $maxPoints * 100) : 0;
            $html .= '<div class="cat-row">'
                . '<span class="dot ' . e(cat_class($cat['id'])) . '" aria-hidden="true"></span>'
                . '<span class="cat-name">' . e($cat['label']) . '</span>'
                . '<span class="cat-track" aria-hidden="true"><span class="cat-fill ' . e(cat_class($cat['id'])) . '" style="width:' . $width . '%"></span></span>'
                . '<span class="cat-score">' . e((string) round((float) $cat['points'], 1)) . '</span>'
                . '</div>';
        }
    }
    if ((float) $result['baseline'] > 0) {
        $html .= '<p class="human-line"><span class="dot cat-teal" aria-hidden="true"></span>'
            . 'Rules <strong>' . e((string) round((float) $result['points'], 1)) . '</strong>'
            . ' + starting points <strong>' . e((string) round((float) $result['baseline'], 1)) . '</strong>'
            . ' − human-writing signals <strong>' . e((string) round((float) $result['human_points'], 1)) . '</strong>'
            . ' = <strong>' . e((string) round((float) $result['rule_evidence'], 1)) . '</strong></p>';
    }
    $html .= '<p class="bars-note">These are points, not a probability. Every text gets starting points, and human-writing signals take them away.</p>';
    $html .= '</div>';
    return $html;
}

/** The original text with matched spans wrapped in <mark>. */
function render_marked_text(string $text, array $highlights): string
{
    if ($highlights === []) {
        return '<div class="marked-text">' . e($text) . '</div>';
    }

    usort($highlights, static fn (array $a, array $b): int => ((int) $a['start']) <=> ((int) $b['start']));

    $html = '<div class="marked-text">';
    $cursor = 0;
    $length = strlen($text);
    foreach ($highlights as $hit) {
        $start = max(0, min($length, (int) $hit['start']));
        $end = max($start, min($length, (int) $hit['end']));
        if ($start < $cursor) {
            continue;
        }
        $html .= e(substr($text, $cursor, $start - $cursor));
        $fragment = substr($text, $start, $end - $start);
        $charStart = mb_strlen(substr($text, 0, $start), 'UTF-8');
        $charEnd = $charStart + mb_strlen($fragment, 'UTF-8');
        $title = trim((string) ($hit['rule_title'] ?? ''));
        $advice = trim((string) ($hit['rule_advice'] ?? ''));
        $replacement = trim((string) ($hit['replacement'] ?? ''));
        $ruleId = (string) ($hit['rule_id'] ?? '');
        $html .= '<mark class="hl ' . e(cat_class((string) ($hit['category'] ?? 'context'))) . ' editable-hit"'
            . ' tabindex="0" role="button"'
            . ' data-start="' . $charStart . '" data-end="' . $charEnd . '"'
            . ' data-rule="' . e($ruleId) . '"'
            . ' data-title="' . e($title) . '"'
            . ' data-advice="' . e($advice) . '"'
            . ' data-replacement="' . e($replacement) . '"'
            . ' aria-label="' . e(($title !== '' ? $title . '. ' : '') . 'Activate to edit this phrase.') . '"'
            . ' title="' . e($title . ($replacement !== '' ? ' — ' . $replacement : '')) . '"'
            . '>' . e($fragment) . '</mark>';
        $cursor = $end;
    }
    $html .= e(substr($text, $cursor));
    $html .= '</div>';
    return $html;
}

/** One card in the findings list. */
function render_finding(array $finding, bool $open = false): string
{
    $count = (int) $finding['count'];
    $weight = max(0, min(10, (int) $finding['weight']));
    $html = '<details class="finding ' . e(cat_class($finding['category'])) . '"' . ($open ? ' open' : '') . '>';
    $html .= '<summary>';
    $html .= '<span class="dot ' . e(cat_class($finding['category'])) . '" aria-hidden="true"></span>';
    $html .= '<span class="finding-title">' . e($finding['title']) . '</span>';
    $html .= $count > 0 ? '<span class="pill">' . $count . '×</span>' : '';
    $html .= '<span class="weight" aria-label="Signal weight ' . $weight . ' of 10">';
    for ($i = 1; $i <= 10; $i++) {
        $html .= '<span class="weight-bar' . ($i <= $weight ? ' on' : '') . '"></span>';
    }
    $html .= '</span>';
    $html .= '</summary>';
    $html .= '<div class="finding-body">';
    $html .= '<p>' . e($finding['summary']) . '</p>';

    if ($finding['note'] !== '') {
        $html .= '<p class="finding-note">' . e($finding['note']) . '</p>';
    }

    if ($weight === 0) {
        $html .= '<p class="finding-note">Shown for editing only. In testing this did not help tell AI from human writing, so it adds nothing to the score.</p>';
    } elseif ((int) ($finding['floor'] ?? 0) > 0) {
        $html .= '<p class="finding-note">A direct trace: it sets a minimum score of ' . (int) $finding['floor'] . '.</p>';
    }

    if ($finding['hits'] !== []) {
        $html .= '<ul class="chips" aria-label="Matches">';
        foreach ($finding['hits'] as $hit) {
            $snippet = trim((string) preg_replace('~\s+~u', ' ', (string) $hit['text']));
            $snippet = mb_strimwidth($snippet, 0, 90, '…', 'UTF-8');
            if ($snippet === '') {
                continue;
            }
            $multiplier = (string) ($hit['label'] ?? '');
            $replacement = (string) ($hit['replacement'] ?? '');
            $html .= '<li><code>' . e($snippet) . '</code>';
            if ($multiplier !== '') {
                $html .= ' <span class="mult" title="' . e($multiplier . ' more frequent in AI than in human writing') . '">' . e($multiplier) . '</span>';
            }
            if ($replacement !== '') {
                $html .= ' <span class="repl">→ ' . e($replacement) . '</span>';
            }
            $html .= '</li>';
        }
        $html .= '</ul>';
    }

    $html .= '<p class="advice"><span class="advice-label">What to do</span> ' . e($finding['advice']) . '</p>';
    if (($finding['source'] ?? '') !== '') {
        $html .= '<p class="source">Guide: ' . e($finding['source']) . '</p>';
    }
    $html .= '</div></details>';
    return $html;
}

/** All findings, strongest first. */
function render_findings(array $result): string
{
    $positive = array_values(array_filter($result['findings'], static fn (array $f): bool => !$f['is_human']));
    $html = '';
    if ($positive === []) {
        $html .= '<div class="empty-state"><p><strong>No automated rule fired.</strong></p>'
            . '<p>That is consistent with ordinary human writing, but it is not a guarantee. AI text can be edited to remove every one of these signs.</p></div>';
    } else {
        foreach ($positive as $index => $finding) {
            $html .= render_finding($finding, $index < 3);
        }
    }

    if (!empty($result['human_note'])) {
        $human = $result['human_note'];
        $html .= '<div class="human-card">'
            . '<div class="human-card-head"><span class="dot cat-teal" aria-hidden="true"></span>'
            . '<strong>Counts in your favour</strong></div>'
            . '<p><strong>' . e($human['title']) . '.</strong> ' . e($human['note'] ?: $human['summary']) . '</p>'
            . '<p class="muted small">' . e($human['advice']) . '</p>'
            . '</div>';
    }

    return $html;
}

/** Every automatic rule that ran, grouped by category, with its status. */
function render_checked(array $result, string $mode): string
{
    $book = rulebook();
    $fired = [];
    foreach ($result['findings'] as $finding) {
        $fired[$finding['id']] = true;
    }

    $html = '<details class="checked-box">';
    $html .= '<summary><span class="checked-count">' . (int) $result['fired'] . '</span> checks fired against the text · ' . (int) $result['checked'] . ' ran</summary>';
    $html .= '<div class="checked-body">';
    foreach ($book['categories'] as $catId => $catMeta) {
        $rules = array_values(array_filter($book['rules'], static function (array $rule) use ($catId, $mode): bool {
            return $rule['category'] === $catId && in_array($mode, $rule['modes'] ?? ['article'], true) && empty($rule['manual']);
        }));
        if ($rules === []) {
            continue;
        }
        $html .= '<div class="checked-group">';
        $html .= '<h3><span class="dot ' . e(cat_class($catId)) . '" aria-hidden="true"></span>' . e($catMeta['label']) . '</h3>';
        $html .= '<ul>';
        foreach ($rules as $rule) {
            $isFired = isset($fired[$rule['id']]);
            $isHuman = ((int) $rule['weight']) < 0;
            $classes = ($isFired ? 'is-fired' : 'is-clear') . ($isHuman ? ' is-human' : '');
            $html .= '<li class="' . $classes . '">'
                . '<span class="status" aria-hidden="true">' . ($isFired ? '●' : '○') . '</span>'
                . '<span>' . e($rule['title']) . ($isHuman ? ' — in your favour' : '') . '</span>'
                . '<span class="sr-only"> — ' . ($isFired ? 'markers found' : 'no markers') . '</span>'
                . '</li>';
        }
        $html .= '</ul></div>';
    }
    $manualCount = count($book['manual']);
    $html .= '<p class="checked-more">This tool cannot judge ' . $manualCount . ' context-only signs, such as a sudden change of style or a dead citation. '
        . '<a href="rules.php#context">Read the context checks</a>.</p>';
    $html .= '</div></details>';
    return $html;
}

/** Scores for each section of a long text. */
function render_sections(array $sections, int $overall): string
{
    if ($sections === []) {
        return '';
    }
    $top = $sections[0];
    foreach ($sections as $section) {
        if ($section['score'] > $top['score']) {
            $top = $section;
        }
    }

    $html = '<section class="card sections-card" aria-labelledby="sections-title">'
        . '<div class="section-head"><h3 id="sections-title">Score by section</h3>'
        . '<p class="section-note">About 300 words each, scored on its own.</p></div>';
    if ($top['score'] >= 55 && $overall < 55) {
        $html .= '<p class="sections-alert"><strong>Section ' . (int) $top['index'] . ' stands out.</strong> It scores '
            . (int) $top['score'] . ', while the whole text scores ' . $overall . '. Read that part closely.</p>';
    }
    $html .= '<ol class="section-scores">';
    foreach ($sections as $section) {
        $html .= '<li class="band-' . e($section['band']['key']) . '">'
            . '<span class="section-opening">' . e($section['opening']) . '</span>'
            . '<span class="section-score">' . (int) $section['score'] . '</span>'
            . '<span class="section-track" aria-hidden="true"><span style="width:' . (int) $section['score'] . '%"></span></span>'
            . '<span class="section-meta">' . number_format((int) $section['words']) . ' words · ' . e($section['band']['label']) . '</span>'
            . '</li>';
    }
    $html .= '</ol><p class="bars-note">Short sections are less reliable than the whole text, and one human section can score high by chance.</p></section>';
    return $html;
}

/** Plain-text summary for the clipboard. */
function report_summary(array $result): string
{
    $lines = [];
    $lines[] = 'AI-signal score: ' . $result['score'] . '/100 — ' . $result['band']['label'];
    $lines[] = $result['band']['summary'];
    $lines[] = $result['fired'] . ' of ' . $result['checked'] . ' automated checks fired (' . $result['words'] . ' words).';
    $top = array_slice(array_filter($result['findings'], static fn (array $f): bool => !$f['is_human']), 0, 5);
    if ($top !== []) {
        $lines[] = 'Top signals:';
        foreach ($top as $finding) {
            $lines[] = '- ' . $finding['title'] . ' (' . $finding['count'] . ')';
        }
    }
    $lines[] = 'Signals, not proof. Style checks have high error rates.';
    return implode("\n", $lines);
}
