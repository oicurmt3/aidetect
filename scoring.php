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
    $sign = $weight < 0 ? 'human signal (negative weight)' : 'AI signal (positive weight)';
    $check = $rule['check'] ?? null;
    $detector = is_string($check) && $check !== ''
        ? 'function detect_' . e($check) . '()'
        : 'run_patterns() regex engine';
    $patterns = is_array($rule['patterns'] ?? null) ? $rule['patterns'] : [];
    $aiPatterns = is_array($rule['ai_patterns'] ?? null) ? $rule['ai_patterns'] : [];
    $category = (string) ($rule['category'] ?? '');
    $id = (string) ($rule['id'] ?? '');

    $floors = [];
    if ($category === 'phrases') { $floors[] = 'phrase floors (40 / 45 / 55 / 65)'; }
    if ($category === 'words') { $floors[] = 'word floors (40 / 50 / 60 / 70)'; }
    if ($category === 'fillers') { $floors[] = 'filler/buzzword/transition floors'; }
    if ($category === 'lexicon') { $floors[] = 'lexicon word/phrase/specificity floors'; }
    if ($category === 'summary' || $id === 'customer_service') { $floors[] = 'compliance formula stack (65)'; }
    if ($id === 'slop_social') { $floors[] = 'social slop floor (60)'; }
    if (in_array($id, ['knowledge_cutoff', 'refusal', 'chatbot_artifacts'], true)) { $floors[] = 'conclusive floor (88)'; }
    if ($id === 'utm_ai') { $floors[] = 'vendor tracking floor (80)'; }
    if ($weight < 0) { $floors[] = 'feeds human damping (bucket human_points)'; }
    if ($floors === []) { $floors[] = 'adds weighted points only (no floor)'; }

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
        'floors' => implode('; ', $floors),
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
    $divisor = max(6.0, min(36.0, 32.0 - ($workflowSensitivity / 100.0) * 24.0));
    $topCategory = (string) ($result['top_category'] ?? '');
    $topLabel = $topCategory !== '' ? (string) ($book['categories'][$topCategory]['label'] ?? $topCategory) : '—';
    $workflowRows[] = [
        'n' => $index + 1,
        'label' => $label,
        'sensitivity' => $workflowSensitivity,
        'divisor' => number_format($divisor, 1),
        'score' => (int) $result['score'],
        'fired' => (int) $result['fired'],
        'top' => $topLabel,
    ];
}

render_head('Scoring internals', '');
?>
<div class="scoring-doc">
<section class="hero compact">
    <p class="kicker">Hidden documentation</p>
    <h1>How the score is calculated and changed</h1>
    <p class="lede">The formula the webapp uses, plus what each rule and setting does to the number. Nothing on this page is checked or stored.</p>
</section>

<div class="card">
    <h2>1. Raw weighted points</h2>
    <p>For each automatic rule that applies to the selected mode, the engine finds matches and gives them a <strong>strength</strong> (usually <code>1.0</code> for a plain regex hit; some detectors return a partial strength).</p>
    <pre>weighted points = rule weight × match strength</pre>
    <p>Positive weights add to <strong>AI points</strong>. Negative weights are the human-writing signals; their absolute value goes into a separate <strong>human points</strong> bucket instead.</p>
    <p>AI-added patterns (custom/AI-improved rules) are run in addition to a rule’s native patterns and contribute at least <code>0.45</code> strength when they match.</p>
</div>

<div class="card">
    <h2>2. Human damping</h2>
    <p>Human signals soften the raw AI total rather than subtracting point-for-point.</p>
    <pre>damp = max(0.6, 1.0 − min(0.4, human_points ÷ 30))
effective = AI_points × damp</pre>
    <p>Damping never goes below <code>0.6</code>, so strong AI evidence cannot be washed out entirely by a few human signals.</p>
</div>

<div class="card">
    <h2>3. Sensitivity and the score curve</h2>
    <p>Detection sensitivity changes only the curve divisor, not which rules fire.</p>
    <pre>divisor = 32 − (sensitivity ÷ 100) × 24   (clamped 6 … 36)
score = round(100 × (1 − e^(−effective ÷ divisor)))</pre>
    <p>The result is an exponential curve: a little evidence moves the score quickly, then each additional point of evidence has diminishing effect.</p>
    <table>
        <thead><tr><th>Sensitivity</th><th>Divisor</th><th>Effect</th></tr></thead>
        <tbody>
            <tr><td>0</td><td>32</td><td>Gentlest curve — needs the most evidence</td></tr>
            <tr><td>25</td><td>26</td><td></td></tr>
            <tr><td>50</td><td>20</td><td>Default</td></tr>
            <tr><td>75</td><td>14</td><td></td></tr>
            <tr><td>100</td><td>8</td><td>Strictest curve — small evidence scores high</td></tr>
        </tbody>
    </table>
</div>

<div class="card">
    <h2>4. Hard floors</h2>
    <p>After the curve, several patterns impose a minimum score regardless of the curve result. The score is the <strong>higher</strong> of the curve value and any floor.</p>
    <ul class="tight-list">
        <li><strong>88</strong> — refusal, knowledge-cutoff note, or exposed chatbot citation token.</li>
        <li><strong>80</strong> — vendor tracking URL parameter (<code>utm_ai</code>).</li>
        <li><strong>65</strong> — six or more canned compliance formulas across two or more rules.</li>
        <li><strong>60</strong> — four or more social slop hits.</li>
        <li><strong>65 / 55 / 40</strong> — 3+, 2, or 1 top-tier 100-phrase hits (higher tier raises the floor).</li>
        <li><strong>70 / 60 / 50 / 40</strong> — 5+, 4, 3, or 2 of the fifteen high-frequency words.</li>
        <li><strong>55 / 45</strong> — 3+ or 2 filler or buzzword phrases.</li>
        <li><strong>40</strong> — four or more formal-transition phrases.</li>
        <li><strong>55 / 45</strong> — 5+/3+ lexicon words, or 3+/2+ lexicon phrases.</li>
        <li><strong>40</strong> — two or more generic-detail/specificity markers.</li>
    </ul>
    <p>Finally the score is clamped to <strong>0–97</strong>. It is never presented as a probability.</p>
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
            <dt>Score use</dt><dd><?= e($rule['floors']) ?></dd>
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
        <li>Disabling a rule removes its points and its possible floors.</li>
        <li>Changing a rule’s weight scales its contribution directly.</li>
        <li>Custom words/phrases and regex rules add new findings and points.</li>
        <li>AI rule improvements add patterns to existing rules.</li>
    </ul>
    <h3>Detection sensitivity</h3>
    <p>Changes the curve divisor only. Higher = same evidence produces a higher score.</p>
    <h3>Humaniser, simplifier and reader-level rewrites</h3>
    <p>These produce new text, which is re-analysed. They change the score only to the extent the new text has different findings.</p>
    <ul class="tight-list">
        <li><strong>Simplifier</strong> is not score-gated: a changed rewrite is applied because its purpose is plainer style.</li>
        <li><strong>Humaniser</strong> keeps a rewrite only if it improves the score, or keeps the same score with fewer rules fired.</li>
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
                <th>Divisor</th>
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
                <td><?= e($row['divisor']) ?></td>
                <td><strong><?= $row['score'] ?></strong></td>
                <td><?= $row['fired'] ?></td>
                <td><?= e($row['top']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <p>Article sensitivity 50 (row 3) is the default. Higher sensitivity lowers the divisor, so the same evidence produces a higher score. Comment and summary modes run different rule subsets, which changes both the score and the top category.</p>
</div>

<div class="card">
    <h2>8. Rulebook size and confidence</h2>
    <p>Current automatic rules: <strong><?= $autoRules ?></strong>. Manual context checks: <strong><?= $manualRules ?></strong>. Manual checks are listed but not scored.</p>
    <p>Short samples get a lower confidence note: under 60 words is low confidence, under 220 is moderate. Density and rhythm claims need enough text.</p>
</div>
</div>
<?php render_foot(); ?>
