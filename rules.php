<?php
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/detector.php';
require __DIR__ . '/inc/render.php';

$book = rulebook();
$modeLabels = ['article' => 'Article', 'comment' => 'Comment', 'summary' => 'Summary'];
$autoCount = count(array_filter($book['rules'], static fn (array $r): bool => empty($r['manual'])));
$manualCount = count($book['manual']);

$grouped = [];
foreach ($book['rules'] as $rule) {
    $grouped[$rule['category']][] = $rule;
}

function weight_meter(int $weight): string
{
    $negative = $weight < 0;
    $abs = min(10, abs($weight));
    $html = '<span class="weight' . ($negative ? ' weight-human' : '') . '" aria-label="Signal weight ' . abs($weight) . ' of 10">';
    for ($i = 1; $i <= 10; $i++) {
        $html .= '<span class="weight-bar' . ($i <= $abs ? ' on' : '') . '"></span>';
    }
    $html .= '</span>';
    return $html;
}

render_head('All the rules', 'rules');
?>
<section class="hero compact">
    <p class="kicker">The complete rulebook</p>
    <h1>Every sign in the guide</h1>
    <p class="lede">
        These are the signs from Wikipedia’s <em>Signs of AI writing</em>
        field guide, the 100-phrase frequency study, the 15-word frequency list,
        the 32 filler/transition/buzzword phrases, the curated AI lexicon and
        the 120-pattern <em>AI Slop</em> list. <?= $autoCount ?> are checked
        automatically; <?= $manualCount ?> need a person to look at context.
    </p>
    <nav class="toc" aria-label="Jump to a category">
        <?php foreach ($book['categories'] as $catId => $catMeta): ?>
            <a href="#<?= e($catId) ?>"><?= e($catMeta['label']) ?></a>
        <?php endforeach; ?>
        <a href="#phrases-list">The 100 phrases</a>
        <a href="#words-list">The 15 words</a>
        <a href="#fillers-list">The 32 fillers</a>
        <a href="#lexicon-list">AI lexicon</a>
        <a href="#slop-list">The 120 slop patterns</a>
        <a href="#ineffective">Ineffective signs</a>
    </nav>
</section>

<section class="panel scoring-note" aria-labelledby="scoring-title">
    <h2 id="scoring-title">How the score is calculated</h2>
    <div class="cols-2">
        <div>
            <p>
                Each automatic rule has a weight from 1 to 10. One match only
                counts partly; repeated or clustered matches count more. The
                weighted evidence is turned into a 0–100 score with a curve, so
                early signals move the number a lot and extra duplicates tail off.
            </p>
        </div>
        <div>
            <p>
                Human-writing signals — contractions, plain verbs, varied sentence
                lengths, <em>is/are</em> sentences — subtract a little. A refusal,
                a knowledge-cutoff line or an exposed chatbot citation token
                raises the score to at least 88 on its own, because those are
                almost conclusive.
            </p>
        </div>
    </div>
    <p class="callout-line">
        Several stacked canned-compliance formulas in a comment or edit summary
        set a floor of 65. A vendor tracking parameter such as
        <code>utm_source=chatgpt.com</code> sets a floor of 80: it proves a
        chatbot supplied the link, not that it wrote the prose. Two phrases from
        the 100-phrase research list set a floor of 45 (55 with a top-20
        phrase); three set 55 (65 with a top-20).
    </p>    <p class="callout-line">
        The score is <strong>not a probability</strong> that AI wrote the text.
        It is a weighted count of visible signs, and it is easy to game in both
        directions.
    </p>
</section>

<?php foreach ($book['categories'] as $catId => $catMeta): ?>
    <?php
    $rules = $grouped[$catId] ?? [];
    if ($catId === 'context') {
        $rules = array_values(array_filter($book['manual'], static fn (array $r): bool => $r['category'] === 'context'));
    }
    if ($rules === []) {
        continue;
    }
    ?>
    <section class="rules-section" id="<?= e($catId) ?>" aria-labelledby="<?= e($catId) ?>-title">
        <div class="rules-head">
            <span class="dot <?= e(cat_class($catId)) ?>" aria-hidden="true"></span>
            <h2 id="<?= e($catId) ?>-title"><?= e($catMeta['label']) ?></h2>
            <p><?= e($catMeta['blurb']) ?></p>
        </div>
        <div class="rule-grid">
            <?php foreach ($rules as $index => $rule): ?>
                <article class="rule-card<?= !empty($rule['manual']) ? ' is-manual' : '' ?>" id="rule-<?= e($rule['id']) ?>">
                    <div class="rule-top">
                        <span class="rule-num"><?= e(strtoupper(substr($catId, 0, 1))) ?><?= (int) ($index + 1) ?></span>
                        <h3><?= e($rule['title']) ?></h3>
                    </div>
                    <div class="rule-badges">
                        <?php if (!empty($rule['manual'])): ?>
                            <span class="badge manual">Context check</span>
                        <?php else: ?>
                            <span class="badge auto">Automatic</span>
                            <?= weight_meter((int) $rule['weight']) ?>
                        <?php endif; ?>
                    </div>
                    <p class="rule-summary"><?= e($rule['summary']) ?></p>
                    <?php if (!empty($rule['examples'])): ?>
                        <p class="rule-examples-label">Seen as</p>
                        <ul class="chips">
                            <?php foreach ($rule['examples'] as $example): ?>
                                <li><code><?= e($example) ?></code></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <p class="advice"><span class="advice-label">What to do</span> <?= e($rule['advice']) ?></p>
                    <div class="rule-foot">
                        <?php if (!empty($rule['source'])): ?>
                            <span class="rule-source"><?= e($rule['source']) ?></span>
                        <?php endif; ?>
                        <?php if (empty($rule['manual'])): ?>
                            <span class="rule-modes">Runs in:
                                <?php
                                $labels = [];
                                foreach (($rule['modes'] ?? ['article']) as $m) {
                                    $labels[] = $modeLabels[$m] ?? $m;
                                }
                                echo e(implode(', ', $labels));
                                ?>
                            </span>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>

<?php
$phraseRows = ai_phrases();
$phraseTiers = [];
foreach ($phraseRows as $row) {
    $phraseTiers[(int) $row['tier']][] = $row;
}
ksort($phraseTiers);
$tierRanges = [1 => '42×–182×', 2 => '28×–41×', 3 => '22×–27×'];
?>
<section class="rules-section" id="phrases-list" aria-labelledby="phrases-list-title">
    <div class="rules-head">
        <span class="dot cat-rose" aria-hidden="true"></span>
        <h2 id="phrases-list-title">The 100-phrase frequency list</h2>
        <p>
            Ranked by how much more often each phrase appears in AI documents
            than in human documents, from a study of 3.3 million texts. The
            three phrase rules above score these by tier. A single top-20
            phrase lifts the score; two phrases set a floor of 45 (55 if one is
            top-20), and three set a floor of 55 (65 with a top-20 phrase).
        </p>
    </div>
    <?php foreach ($phraseTiers as $tier => $rows): ?>
        <details class="phrase-tier"<?= $tier === 1 ? ' open' : '' ?>>
            <summary>
                <strong>Tier <?= (int) $tier ?></strong>
                <span class="phrase-range"><?= e($tierRanges[$tier] ?? '') ?></span>
                <span class="phrase-total"><?= count($rows) ?> phrases</span>
            </summary>
            <ol class="phrase-list">
                <?php foreach ($rows as $row): ?>
                    <li class="phrase-item">
                        <span class="phrase-rank">#<?= (int) $row['rank'] ?></span>
                        <span class="phrase-word"><code><?= e((string) $row['phrase']) ?></code></span>
                        <span class="phrase-mult"><?= (int) $row['multiple'] ?>×</span>
                        <p class="phrase-example"><?= e((string) $row['example']) ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
        </details>
    <?php endforeach; ?>
</section>

<?php
$wordRows = ai_words();
?>
<section class="rules-section" id="words-list" aria-labelledby="words-list-title">
    <div class="rules-head">
        <span class="dot cat-amber" aria-hidden="true"></span>
        <h2 id="words-list-title">The 15-word frequency list</h2>
        <p>
            Individual words that appear dramatically more often in AI text than
            in human writing. The rule above highlights them and shows the
            replacement. One is a style choice; two set a floor of 40, three 50,
            four 60, and five or more 70.
        </p>
    </div>
    <ol class="word-list">
        <?php foreach ($wordRows as $index => $row): ?>
            <li class="word-item">
                <span class="word-rank">#<?= (int) ($index + 1) ?></span>
                <span class="word-term"><code><?= e((string) $row['word']) ?></code></span>
                <span class="word-mult"><?= (int) $row['multiple'] ?>×</span>
                <span class="word-repl">→ <?= e((string) $row['replacement']) ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
</section>

<?php
$fillerRows = ai_fillers();
$fillerMeta = filler_groups();
$fillersByGroup = [];
foreach ($fillerRows as $row) {
    $fillersByGroup[$row['group']][] = $row;
}
?>
<section class="rules-section" id="fillers-list" aria-labelledby="fillers-list-title">
    <div class="rules-head">
        <span class="dot cat-ochre" aria-hidden="true"></span>
        <h2 id="fillers-list-title">Filler, transition and buzzword phrases</h2>
        <p>
            Three frequency categories: filler and hedging phrases, formal
            transitions, and academic/business buzzwords. The rules above
            highlight them and show the replacement. Two filler or buzzword
            phrases set a floor of 45; three set 55. Formal transitions only
            set a floor at four, because human academic prose uses them too.
        </p>
    </div>
    <?php foreach ($fillersByGroup as $group => $rows): ?>
        <h3 class="filler-group-title"><?= e($fillerMeta[$group]['label'] ?? $group) ?></h3>
        <ol class="word-list">
            <?php foreach ($rows as $index => $row): ?>
                <li class="word-item">
                    <span class="word-rank">#<?= (int) ($index + 1) ?></span>
                    <span class="word-term"><code><?= e((string) $row['phrase']) ?></code></span>
                    <span class="word-mult"><?= (int) $row['multiple'] ?>×</span>
                    <span class="word-repl">→ <?= e((string) $row['replacement']) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endforeach; ?>
</section>

<?php
$lexicon = ai_lexicon();
?>
<section class="rules-section" id="lexicon-list" aria-labelledby="lexicon-list-title">
    <div class="rules-head">
        <span class="dot cat-slate" aria-hidden="true"></span>
        <h2 id="lexicon-list-title">The large supplied lexicon</h2>
        <p>
            A curated subset of the supplied word and phrase list. Everyday
            human words in the source — value, role, support, health, life,
            change — are deliberately not scored on their own; scoring them
            would flag ordinary writing. The style notes at the bottom cover
            the qualitative observations from the same list.
        </p>
    </div>

    <h3 class="filler-group-title">Distinctive words (scored)</h3>
    <ul class="lexicon-chips">
        <?php foreach (($lexicon['words'] ?? []) as $row): ?>
            <li><code><?= e((string) $row['term']) ?></code></li>
        <?php endforeach; ?>
    </ul>

    <h3 class="filler-group-title">Distinctive phrases (scored)</h3>
    <ul class="lexicon-chips">
        <?php foreach (($lexicon['phrases'] ?? []) as $phrase): ?>
            <li><code><?= e((string) $phrase) ?></code></li>
        <?php endforeach; ?>
    </ul>

    <h3 class="filler-group-title">Generic details and prompt echo (scored)</h3>
    <ul class="lexicon-chips">
        <?php foreach (($lexicon['specificity'] ?? []) as $row): ?>
            <li><code><?= e((string) $row['label']) ?></code></li>
        <?php endforeach; ?>
    </ul>

    <h3 class="filler-group-title">Style, structure and specificity notes</h3>
    <ul class="style-notes">
        <?php foreach (($lexicon['style_notes'] ?? []) as $note): ?>
            <li class="style-note">
                <span class="badge <?= $note['status'] === 'Scored' ? 'auto' : 'manual' ?>"><?= e((string) $note['status']) ?></span>
                <span class="style-note-body">
                    <strong><?= e((string) $note['title']) ?></strong>
                    <span><?= e((string) $note['note']) ?></span>
                </span>
                <?php if (!empty($note['rule'])): ?>
                    <a class="style-note-link" href="#rule-<?= e((string) $note['rule']) ?>">rule</a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<?php
$slopRows = ai_slop();
$slopMeta = slop_groups();
$slopByGroup = [];
foreach ($slopRows as $row) {
    $slopByGroup[$row['group']][] = $row;
}
?>
<section class="rules-section" id="slop-list" aria-labelledby="slop-list-title">
    <div class="rules-head">
        <span class="dot cat-slop" aria-hidden="true"></span>
        <h2 id="slop-list-title">The 120-pattern AI Slop list</h2>
        <p>
            Simon Hoiberg’s <em>AI Slop Detector</em> list, as reproduced in
            User:Guy Macon’s essay (MIT licence). The nine checks above score
            these by family; this is the full reference, with the original
            bad/better examples.
        </p>
    </div>
    <?php $firstGroup = true; ?>
    <?php foreach ($slopByGroup as $groupId => $rows): ?>
        <details class="slop-tier"<?= $firstGroup ? ' open' : '' ?>>
            <summary>
                <strong><?= e($slopMeta[$groupId]['label'] ?? $groupId) ?></strong>
                <span class="phrase-total"><?= count($rows) ?> patterns</span>
            </summary>
            <ol class="slop-list">
                <?php foreach ($rows as $row): ?>
                    <li class="slop-item">
                        <span class="slop-id"><?= e((string) $row['id']) ?></span>
                        <div class="slop-main">
                            <h3><?= e((string) $row['title']) ?></h3>
                            <?php if (($row['description'] ?? '') !== ''): ?>
                                <p class="slop-desc"><?= e((string) $row['description']) ?></p>
                            <?php endif; ?>
                            <?php if (($row['bad'] ?? '') !== '' || ($row['better'] ?? '') !== ''): ?>
                                <p class="slop-examples">
                                    <?php if (($row['bad'] ?? '') !== ''): ?>
                                        <span class="slop-label bad">Bad</span> <?= e((string) $row['bad']) ?>
                                    <?php endif; ?>
                                    <?php if (($row['better'] ?? '') !== ''): ?>
                                        <span class="slop-label better">Better</span> <?= e((string) $row['better']) ?>
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
        </details>
        <?php $firstGroup = false; ?>
    <?php endforeach; ?>
</section>

<section class="rules-section" id="ineffective" aria-labelledby="ineffective-title">
    <div class="rules-head">
        <span class="dot cat-grey" aria-hidden="true"></span>
        <h2 id="ineffective-title">Signs the guide says are ineffective</h2>
        <p>Do not use these as evidence. Several of them may even point the other way.</p>
    </div>
    <div class="ineffective-grid">
        <?php foreach ($book['ineffective'] as $item): ?>
            <div class="ineffective-card">
                <h3><?= e($item['title']) ?></h3>
                <p><?= e($item['why']) ?></p>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="rules-section" id="caveats" aria-labelledby="caveats-title">
    <div class="rules-head">
        <span class="dot cat-grey" aria-hidden="true"></span>
        <h2 id="caveats-title">Caveats, repeated on purpose</h2>
    </div>
    <div class="caveat-grid">
        <div class="caveat-card">
            <h3>Detectors are unreliable</h3>
            <p>The guide cites studies showing AI-detection tools perform only somewhat better than chance, and degrade when text is paraphrased or formatted differently.</p>
        </div>
        <div class="caveat-card">
            <h3>People are worse</h3>
            <p>Several 2025 studies found that untrained readers do little better than random chance. Expertise helps, but confidence does not equal accuracy.</p>
        </div>
        <div class="caveat-card">
            <h3>Style spreads</h3>
            <p>Human writing is picking up LLM habits. Some of these signs will become less useful over time, and the guide says so.</p>
        </div>
        <div class="caveat-card">
            <h3>Context beats patterns</h3>
            <p>A single em dash means nothing. Ten signs in one paragraph, plus a fabricated citation, is a different matter. Read the text, check the sources.</p>
        </div>
    </div>
    <p class="attribution">
        Rule descriptions here are paraphrased for clarity. The source is
        <a href="<?= e((string) cfg('guide_url')) ?>" rel="noopener"><?= e((string) cfg('guide_title')) ?></a>
        by Wikipedia contributors, licensed CC BY-SA 4.0, plus the
        <a href="https://en.wikipedia.org/wiki/User:Guy_Macon/AI_Slop_Detection" rel="noopener">AI slop detection</a> essay.
        This project is not affiliated with Wikipedia.
    </p>
</section>
<?php render_foot(); ?>
