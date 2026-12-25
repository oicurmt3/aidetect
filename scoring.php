<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/detector.php';
require __DIR__ . '/inc/render.php';

// Hidden documentation page: not linked in navigation and excluded from robots.
header('X-Robots-Tag: noindex, nofollow');

$book = rulebook();
$sensitivity = isset($_GET['sensitivity']) ? max(0, min(100, (int) $_GET['sensitivity'])) : setting_sensitivity();
$autoRules = count(array_filter($book['rules'], static fn (array $r): bool => empty($r['manual'])));
$manualRules = count($book['manual'] ?? []);

$ruleRows = [];
foreach ($book['rules'] as $rule) {
    $weight = (int) ($rule['weight'] ?? 0);
    $sign = $weight < 0 ? 'human signal' : ($weight === 0 ? 'editing advice' : 'AI signal');
    $check = $rule['check'] ?? null;
    $detector = is_string($check) && $check !== ''
        ? 'function detect_' . e($check) . '()'
        : 'run_patterns() regex engine';
    $patterns = is_array($rule['patterns'] ?? null) ? $rule['patterns'] : [];
    $aiPatterns = is_array($rule['ai_patterns'] ?? null) ? $rule['ai_patterns'] : [];
    $category = (string) ($rule['category'] ?? '');
    $id = (string) ($rule['id'] ?? '');

    $fixedFloors = fixed_signal_floors();
    if (isset($fixedFloors[$id])) {
        $use = 'sets a minimum score of ' . $fixedFloors[$id] . '; adds no points';
    } elseif ($weight < 0) {
        $use = 'takes away starting points';
    } elseif ($weight === 0) {
        $use = 'shown for editing only; adds nothing to the score';
    } elseif (!empty($rule['density'])) {
        $use = 'adds weight × strength; measured per 100 words, so not scaled for length';
    } else {
        $use = 'adds points for each match, scaled for length';
    }
    if ($category === 'summary' || $id === 'customer_service') {
        $use .= '; six or more matches across two of these rules set a minimum of 65';
    }
    if ($id === 'slop_social') {
        $use .= '; four or more matches set a minimum of 60';
    }

    $ruleRows[] = [
        'id' => $id,
        'title' => (string) ($rule['title'] ?? $id),
        'category' => $category,
        'category_label' => (string) ($book['categories'][$category]['label'] ?? $category),
        'weight' => $weight,
        'sign' => $sign,
        'modes' => implode(', ', $rule['modes'] ?? ['article']),
        'detector' => $detector,
        'summary' => (string) ($rule['summary'] ?? ''),
        'advice' => (string) ($rule['advice'] ?? ''),
        'source' => (string) ($rule['source'] ?? ''),
        'patterns' => $patterns,
        'ai_patterns' => $aiPatterns,
        'use' => $use,
    ];
}

$manualRows = [];
foreach ($book['manual'] ?? [] as $rule) {
    $manualRows[] = [
        'id' => (string) ($rule['id'] ?? ''),
        'title' => (string) ($rule['title'] ?? ''),
        'summary' => (string) ($rule['summary'] ?? ''),
        'source' => (string) ($rule['source'] ?? ''),
    ];
}

$exampleText = <<<'TXT'
In today's rapidly evolving digital landscape, the Riverside Community Arts Centre has become a pivotal institution, serving as a vibrant hub that fosters creativity, collaboration, and community. It is important to note that its comprehensive restoration in 2019 — funded by a $2.4 million grant — not only preserved the building's heritage but also cemented its role as a cornerstone of civic life. Experts agree that the centre's multifaceted programmes, which range from residencies and exhibitions to youth workshops, play a crucial role in shaping a more inclusive society. The centre boasts three galleries, a workshop space, and a small theatre, and welcomed 48,000 visitors in 2023. This seamless blend of tradition and innovation underscores the centre's enduring importance. In conclusion, the Riverside Community Arts Centre stands as a testament to the transformative power of community-driven cultural investment, highlighting the vital role of the arts in a nuanced and rapidly changing world.
TXT;

$calibration = score_calibration();
$wordModel = setting_word_patterns() ? word_pattern_model() : [];
$workflows = [
    ['Article', 'article', 0],
    ['Article', 'article', 25],
    ['Article', 'article', 50],
    ['Article', 'article', 75],
    ['Article', 'article', 100],
    ['Comment', 'comment', 0],
    ['Comment', 'comment', 50],
    ['Comment', 'comment', 100],
    ['Summary', 'summary', 50],
    ['Summary', 'summary', 100],
];

$workflowRows = [];
foreach ($workflows as $index => [$label, $mode, $workflowSensitivity]) {
    $result = analyse_text($exampleText, $mode, $workflowSensitivity);
    $humanChecked = (float) $result['baseline'] > 0;
    $gain = sensitivity_gain($workflowSensitivity, $result['word_score'] !== null
        ? $wordModel[$humanChecked ? 'with_human_signals' : 'rules_only']['anchors']
        : $calibration[$humanChecked ? 'anchors' : 'anchors_rules_only']);
    $topCategory = (string) ($result['top_category'] ?? '');
    $topLabel = $topCategory !== '' ? $topCategory : '—';
    $workflowRows[] = [
        'n' => $index + 1,
        'label' => $label,
        'sensitivity' => $workflowSensitivity,
        'gain' => number_format($gain, 2),
        'evidence' => number_format((float) $result['evidence'], 1),
        'score' => (int) $result['score'],
        'fired' => (int) $result['fired'],
        'top' => $topLabel,
    ];
}

$partLabels = [
    'first_person' => 'First person (I, my, me)',
    'everyday_words' => 'Everyday words (got, said, thing, lot)',
    'qualifiers' => 'Qualifiers (very, perhaps, just)',
    'plain_verbs' => 'Plain verbs (is, was, had)',
    'varied_rhythm' => 'Varied sentence lengths',
    'concrete' => 'Figures and bracketed details',
];

render_head('Scoring internals', '');
?>
<div class="scoring-doc">
<section class="hero compact">
    <p class="kicker">Hidden documentation</p>
    <h1>How the score is calculated and changed</h1>
    <p class="lede">The formula the webapp uses, plus what each rule and setting does to the number. Nothing on this page is checked or stored.</p>
</section>

<div class="card">
    <h2>1. Points from the rules</h2>
    <p>Each rule that finds something adds points. Repeated matches add less each time, and points are scaled so that short and long texts can be compared.</p>
    <pre>points = weight × √(matches, up to 12) ÷ 2 × √(share) × length factor
length factor = (<?= (int) $calibration['length_reference'] ?> ÷ words) ^ <?= e((string) $calibration['length_exponent']) ?>   (words counted as at least <?= (int) $calibration['length_min'] ?>)</pre>
    <p><strong>Share</strong> is the part of a rule’s matches that no stronger rule has already counted, so a word on four lists is not counted four times.</p>
    <p>Three rules measure a rate instead of counting matches: sentences that end with an “-ing” comment, flat sentence rhythm, and few concrete details. They add <code>weight × strength</code> with no length factor.</p>
</div>

<div class="card">
    <h2>2. Starting points and human signals</h2>
    <p>Every text gets up to <strong><?= e((string) $calibration['baseline']) ?></strong> starting points, fading in between <?= (int) $calibration['baseline_from'] ?> and <?= (int) $calibration['baseline_full'] ?> words. Human-writing signals take them away, and count fully from <?= (int) $calibration['human_full'] ?> words.</p>
    <pre>evidence = rule points + starting points − human signals   (never below 0)</pre>
    <table>
        <thead><tr><th>Human signal</th><th>Most it can take away</th></tr></thead>
        <tbody>
            <?php foreach ($calibration['human_parts'] as $part => $partShare): ?>
            <tr><td><?= e($partLabels[$part] ?? $part) ?></td><td><?= e(number_format($partShare * $calibration['baseline'], 1)) ?></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div class="card">
    <h2>3. From evidence to a score</h2>
    <p>The score is set against human writing. The share column is the part of the human test texts with at least that much evidence, with each type of writing counted about equally. Scores between the rows follow a straight line.</p>
    <table>
        <thead><tr><th>Evidence</th><th>Score</th><th>Human texts scoring this high</th></tr></thead>
        <tbody>
            <?php foreach (array_slice($calibration['anchors'], 0, 4) as [$anchorEvidence, $anchorScore, $anchorShare]): ?>
            <tr><td><?= e((string) $anchorEvidence) ?></td><td><?= (int) $anchorScore ?></td><td>about <?= e((string) $anchorShare) ?>%</td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <p>Detection sensitivity multiplies the evidence first. At 50 it changes nothing. The shares above are for the rules alone, at 50.</p>
    <?php if ($wordModel !== []): ?>
    <h3>Word patterns</h3>
    <p>In article mode, texts of <?= (int) $wordModel['min_words'] ?> words or more get a second check. It weighs <?= number_format(count($wordModel['terms'])) ?> common words, punctuation marks and word pairs, trained on about 83,000 human and AI texts. The two results are blended, and the blend has its own, stricter bands:</p>
    <pre>blend = evidence × <?= e((string) $wordModel['with_human_signals']['rules']) ?> + word patterns × <?= e((string) $wordModel['with_human_signals']['words']) ?> + <?= e((string) $wordModel['with_human_signals']['offset']) ?></pre>
    <table>
        <thead><tr><th>Blend</th><th>Score</th><th>Human texts scoring this high</th></tr></thead>
        <tbody>
            <?php foreach (array_slice($wordModel['with_human_signals']['anchors'], 0, 4) as [$blendAt, $blendScore, $blendShare]): ?>
            <tr><td><?= e((string) $blendAt) ?></td><td><?= (int) $blendScore ?></td><td>about <?= e((string) $blendShare) ?>%</td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <p>At sensitivity 100 the point that scores 55 moves to the 35 row, and at 0 it moves to the 75 row. Comments, summaries and shorter texts are scored by the rules alone.</p>
    <?php endif; ?>
    <p>If the human-signals rule is switched off in Admin, there are no starting points and a second set of bands applies, set the same way. In testing that version was less accurate.</p>
</div>

<div class="card">
    <h2>4. Minimum scores</h2>
    <p>Direct traces of a chatbot add no points. They set a minimum, and the score is the higher of the two.</p>
    <ul class="tight-list">
        <li><strong>88</strong> — refusal, knowledge-cutoff note, or exposed chatbot citation token. A refusal or cutoff note found only inside quotation marks does not count.</li>
        <li><strong>65</strong> — six or more canned compliance formulas across two or more rules.</li>
        <li><strong>60</strong> — four or more social-media slop matches.</li>
        <li><strong>55</strong> — VSRMark sequence or C2PA wrapper.</li>
        <li><strong>40</strong> — chatbot tracking link (<code>utm_ai</code>) or hidden Unicode tag characters.</li>
        <li><strong>15–20</strong> — other hidden characters.</li>
    </ul>
    <p>The score is kept between <strong>0 and 97</strong>. It is never presented as a probability.</p>
</div>

<div class="card">
    <h2>5. Complete rule register</h2>
    <p>Every automatic rule, how it is matched, its signed weight, and exactly how it feeds the score. Pattern lists are folded for readability; open a rule to see the full regex set.</p>

    <?php foreach ($ruleRows as $ruleIndex => $rule): ?>
    <details class="rule-details">
        <summary>
            <strong><?= e($rule['title']) ?></strong>
            <span class="muted">· <?= e($rule['id']) ?></span>
            <span class="muted">· weight <?= $rule['weight'] ?></span>
            <span class="muted">· <?= e($rule['category_label']) ?></span>
        </summary>
        <dl>
            <dt>Modes</dt><dd><?= e($rule['modes']) ?></dd>
            <dt>Sign</dt><dd><?= e($rule['sign']) ?></dd>
            <dt>Detector</dt><dd><code><?= $rule['detector'] ?></code></dd>
            <dt>Score use</dt><dd><?= e($rule['use']) ?></dd>
            <dt>Summary</dt><dd><?= e($rule['summary']) ?></dd>
            <dt>Advice</dt><dd><?= e($rule['advice']) ?></dd>
            <dt>Source</dt><dd><?= e($rule['source']) ?></dd>
        </dl>
        <details>
            <summary><?= count($rule['patterns']) ?> native pattern(s)</summary>
            <pre><?= e(implode("\n", $rule['patterns'])) ?></pre>
        </details>
        <?php if ($rule['ai_patterns'] !== []): ?>
        <details>
            <summary><?= count($rule['ai_patterns']) ?> AI-added pattern(s)</summary>
            <pre><?= e(implode("\n", $rule['ai_patterns'])) ?></pre>
        </details>
        <?php endif; ?>
    </details>
    <?php endforeach; ?>

    <h3>Manual / context checks (not scored)</h3>
    <?php foreach ($manualRows as $manual): ?>
    <details class="rule-details">
        <summary><strong><?= e($manual['title']) ?></strong> <span class="muted">· <?= e($manual['id']) ?></span></summary>
        <dl>
            <dt>Summary</dt><dd><?= e($manual['summary']) ?></dd>
            <dt>Source</dt><dd><?= e($manual['source']) ?></dd>
        </dl>
    </details>
    <?php endforeach; ?>
</div>

<div class="card">
    <h2>6. What changes the score</h2>
    <h3>Text changes</h3>
    <p>Any edit, rewrite, or pasted change re-runs the whole rulebook on the new text with the same mode and sensitivity.</p>
    <h3>Admin rule settings</h3>
    <ul class="tight-list">
        <li>Disabling a rule removes its points and any minimum score it sets. Disabling the human-signals rule also removes the starting points.</li>
        <li>Changing a rule’s weight scales its points directly, and moves the score away from the tested settings.</li>
        <li>Custom words/phrases and regex rules add new findings and points.</li>
        <li>AI rule improvements add patterns to existing rules.</li>
    </ul>
    <h3>Detection sensitivity</h3>
    <p>Multiplies the evidence only. Higher means the same evidence gives a higher score.</p>
    <h3>Humaniser, simplifier and reader-level rewrites</h3>
    <p>These produce new text, which is re-analysed. They change the score only to the extent the new text has different findings.</p>
    <ul class="tight-list">
        <li><strong>Simplifier</strong> is not score-gated: a changed rewrite is applied because its purpose is plainer style.</li>
        <li><strong>Humaniser</strong> keeps a rewrite only if it lowers the score, or keeps the same score with less evidence.</li>
        <li><strong>Reader-level</strong> keeps the best readability version and reports its own score.</li>
        <li><strong>AI fix</strong> only offers replacements that do not raise the score.</li>
    </ul>
    <h3>Settings that do NOT change the score</h3>
    <ul class="tight-list">
        <li><strong>Simplifier strictness</strong> — guides the rewrite only.</li>
        <li><strong>Share-to-AI prompt</strong> — affects the copied/share prompt only.</li>
        <li><strong>Daily limits</strong> — limit usage, never scoring.</li>
        <li><strong>Version history / restore</strong> — changes which text is shown, not the formula.</li>
    </ul>
</div>

<div class="card">
    <h2>7. Worked examples</h2>
    <p>Every row below checks the <strong>same example text</strong>. Only the mode and sensitivity change; rule weights and other settings stay at their defaults.</p>
    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>Mode</th>
                <th>Sensitivity</th>
                <th>Evidence</th>
                <th>Multiplier</th>
                <th>Score</th>
                <th>Rules fired</th>
                <th>Top category</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($workflowRows as $row): ?>
            <tr>
                <td><?= $row['n'] ?></td>
                <td><?= e($row['label']) ?></td>
                <td><?= $row['sensitivity'] ?></td>
                <td><?= e($row['evidence']) ?></td>
                <td>×<?= e($row['gain']) ?></td>
                <td><strong><?= $row['score'] ?></strong></td>
                <td><?= $row['fired'] ?></td>
                <td><?= e($row['top']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <p>Article sensitivity 50 (row 3) is the default. Higher sensitivity multiplies the evidence, so the score rises. Comment and summary modes run different rule subsets, which changes both the score and the top category.</p>
</div>

<div class="card">
    <h2>8. Rulebook size and confidence</h2>
    <p>Current automatic rules: <strong><?= $autoRules ?></strong>. Manual context checks: <strong><?= $manualRules ?></strong>. Manual checks are listed but not scored.</p>
    <p>Short samples get a lower confidence note: under <?= (int) $calibration['min_words'] ?> words is low confidence, under 200 is moderate. In Article mode, a text under <?= (int) $calibration['min_words'] ?> words that scores below 55 is labelled “Too short to judge”.</p>
</div>
</div>
<?php render_foot(); ?>
