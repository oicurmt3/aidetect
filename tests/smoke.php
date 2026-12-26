<?php
declare(strict_types=1);

/**
 * Smoke test. Run with: php tests/smoke.php
 * Exits non-zero if a built-in sample falls outside its expected band.
 */

require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/../inc/detector.php';
require __DIR__ . '/../inc/samples.php';
require __DIR__ . '/../inc/deepseek.php';
require __DIR__ . '/../inc/humanise.php';
require __DIR__ . '/../inc/render.php';

$failures = 0;

function check(string $label, bool $condition, string $detail = ''): void
{
    global $failures;
    if ($condition) {
        echo "  ok   $label\n";
        return;
    }
    $failures++;
    echo "  FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$audienceKeys = array_map('strval', array_keys(audience_levels()));
check(
    'reader levels are 5, 10, 15, 20, Pro and Uni',
    $audienceKeys === ['5', '10', '15', '20', 'pro', 'uni'],
    implode(', ', $audienceKeys)
);
$simpleProfile = audience_readability_profile('The cat sat on the mat. The dog ran.');
check(
    'simple text has a low readability grade',
    $simpleProfile['grade'] < 6,
    'grade ' . $simpleProfile['grade']
);

echo "Sample scores\n";
$expectations = [
    'ai' => [70, 97],
    'phrases' => [70, 97],
    // 15 is the middle score for human texts, so allow anything below 35.
    'human' => [0, 34],
    'markdown' => [70, 97],
    'comment' => [55, 97],
    'slop' => [55, 97],
    'summary' => [55, 97],
];

foreach ($expectations as $key => [$min, $max]) {
    $choice = sample_choices()[$key];
    $result = analyse_text(sample_text($key), $choice['mode']);
    check(
        sprintf('%s scores %d (expected %d–%d)', $key, $result['score'], $min, $max),
        $result['score'] >= $min && $result['score'] <= $max,
        'got ' . $result['score']
    );
}

echo "\nNear-conclusive rules\n";
$conclusive = [
    'refusal' => ['As an AI language model, I cannot help with that request.', 'refusal'],
    'cutoff' => ['As of my last knowledge update in January 2022, I do not have information about this.', 'knowledge_cutoff'],
    'artifacts' => ['The report says the opposite contentReference[oaicite:1].', 'chatbot_artifacts'],
];
foreach ($conclusive as $label => [$text, $ruleId]) {
    $result = analyse_text($text, 'article');
    $found = false;
    foreach ($result['findings'] as $finding) {
        if ($finding['id'] === $ruleId) {
            $found = true;
        }
    }
    check("$label sets a high floor", $found && $result['score'] >= 88, 'score ' . $result['score']);
}

$utm = analyse_text('See https://example.com/report?utm_source=chatgpt.com for details.', 'article');
check('utm_source sets a minimum of 40', $utm['score'] >= 40, 'score ' . $utm['score']);

echo "\nFormatting and citation checks\n";
$isbn = analyse_text('ISBN 978-0-306-40615-7 is real; ISBN 978-0-306-40615-8 is not.', 'article');
$invalid = false;
foreach ($isbn['findings'] as $finding) {
    if ($finding['id'] === 'isbn_invalid') {
        $invalid = true;
    }
}
check('invalid ISBN-13 is caught', $invalid);

$refs = analyse_text('<references><ref name="foo">https://example.org</ref></references> The article cites nothing.', 'article');
$unused = false;
foreach ($refs['findings'] as $finding) {
    if ($finding['id'] === 'refs_unused') {
        $unused = true;
    }
}
check('unused named reference is caught', $unused);

$markdown = analyse_text("## One\n\n## Two\n\n**Bold** and [link](https://example.org).\n", 'article');
$hasMarkdown = false;
foreach ($markdown['findings'] as $finding) {
    if ($finding['id'] === 'markdown') {
        $hasMarkdown = true;
    }
}
check('Markdown formatting is caught', $hasMarkdown);

// The word lists should lift the score of ordinary prose of a usable length.
$plainText = sample_text('human') . ' ' . 'The committee met on 4 May and heard from two builders. They wanted another $90,000, which was more than anyone had expected, and the vote was put off until June.';
$plainScore = analyse_text($plainText, 'article')['score'];
$lift = static fn (string $extra): int => analyse_text($plainText . ' ' . $extra, 'article')['score'] - $plainScore;

echo "\n100-phrase research list\n";
$phraseText = 'The decision left an indelible mark. The report aims to provide a valuable insight. It was a pivotal moment.';
$phraseResult = analyse_text($phraseText, 'article');
$phraseFinding = null;
foreach ($phraseResult['findings'] as $finding) {
    if ($finding['id'] === 'phrase_tier_1') {
        $phraseFinding = $finding;
    }
}
check('top-20 phrases are detected', $phraseFinding !== null, 'no phrase_tier_1 finding');
check('three research phrases raise the score', $lift($phraseText) >= 10, 'rise ' . $lift($phraseText));
check('multiplier is attached to a match', $phraseFinding !== null && ($phraseFinding['hits'][0]['label'] ?? '') !== '');

echo "\nAI Slop list\n";
$slopText = "It's worth noting that the results underscore the importance of testing. The team stands as a testament to hard work, and the work itself is a game changer in today's fast-paced world. I'm thrilled to announce that we shipped it. Read that again. No fluff, just value. Agree?";
$slopResult = analyse_text($slopText, 'comment');
$slopIds = array_map(static fn (array $f): string => $f['id'], $slopResult['findings']);
check('stock-phrase check fires', in_array('slop_stock', $slopIds, true), implode(',', $slopIds));
check('slop vocabulary check fires', in_array('slop_vocabulary', $slopIds, true));
check('social-media check fires', in_array('slop_social', $slopIds, true));
check('slop-heavy text scores high', $slopResult['score'] >= 55, 'score ' . $slopResult['score']);

echo "\n15-word frequency list\n";
$wordText = 'The comprehensive, multifaceted study offers nuanced and pivotal insights; it is crucial, paramount and robust.';
$wordResult = analyse_text($wordText, 'article');
$wordFinding = null;
foreach ($wordResult['findings'] as $finding) {
    if ($finding['id'] === 'word_frequency') {
        $wordFinding = $finding;
    }
}
check('word-frequency rule fires', $wordFinding !== null, 'no word_frequency finding');
check('replacements are attached', $wordFinding !== null && ($wordFinding['hits'][0]['replacement'] ?? '') !== '');
check('word cluster raises the score', $lift($wordText) >= 5, 'rise ' . $lift($wordText));

echo "\nFiller, transition and buzzword phrases\n";
$fillerText = "It's worth noting that the results matter. In the realm of public health, this is particularly true. Furthermore, we must foster innovation and harness the power of data.";
$fillerResult = analyse_text($fillerText, 'article');
$fillerIds = array_map(static fn (array $f): string => $f['id'], $fillerResult['findings']);
check('filler phrases fire', in_array('filler_filler', $fillerIds, true), implode(',', $fillerIds));
check('transition phrases fire', in_array('filler_transition', $fillerIds, true));
check('buzzword phrases fire', in_array('filler_buzzword', $fillerIds, true));
check('filler cluster raises the score', $lift($fillerText) >= 10, 'rise ' . $lift($fillerText));

echo "\nCurated lexicon\n";
$lexText = 'The kaleidoscope of voices seemed to intertwine and elucidate the moment, and the story began to reverberate. It was a stark reminder of what lay ahead, paving the way for a new understanding. Emily and Sarah spoke to a financial advisor.';
$lexResult = analyse_text($lexText, 'article');
$lexIds = array_map(static fn (array $f): string => $f['id'], $lexResult['findings']);
check('lexicon words fire', in_array('lexicon_words', $lexIds, true), implode(',', $lexIds));
check('lexicon phrases fire', in_array('lexicon_phrases', $lexIds, true));
check('generic details fire', in_array('ai_specificity', $lexIds, true));
check('lexicon cluster scores high', $lexResult['score'] >= 55, 'score ' . $lexResult['score']);

echo "\nHumaniser strength labels\n";
check('light, medium and full', array_map('humanise_label', [0, 33, 34, 66, 67, 100]) === ['light', 'light', 'medium', 'medium', 'full', 'full']);

echo "\nHumaniser safety checks\n";
$source = "## Results\n\nMaria Lopez said, “We never expected this result.” The trial had 3,000 people (Smith, 2019) and cost $4.5 million. See https://example.org/a for more.";
[$masked, $locks] = humanise_lock($source);
check('quotations, citations and links are locked', count($locks) === 3 && !str_contains($masked, 'example.org') && !str_contains($masked, 'never expected'), $masked);
check('unlocking restores the text', humanise_unlock($masked, $locks) === $source);
[$twoQuotes, $twoLocks] = humanise_lock('"Hi," said Phil, who had been recognized, "and welcome to the show." He sang.');
check('text between two quotations is not locked', array_values($twoLocks) === ['"and welcome to the show."'] && str_contains($twoQuotes, 'who had been recognized'), $twoQuotes);
check('an unchanged text has no fact problems', humanise_fact_problems($masked, $masked, $locks) === []);
check('a lost token is caught', humanise_fact_problems($masked, str_replace('⟦1⟧', '', $masked), $locks) !== []);
check('a changed number is caught', humanise_fact_problems($masked, str_replace('3,000', '300', $masked), $locks) !== []);
check('3,000 and 3000 count as the same', humanise_fact_problems($masked, str_replace('3,000', '3000', $masked), $locks) === []);
check('a lost name is caught', humanise_fact_problems($masked, str_replace('Lopez', 'she', $masked), $locks) !== []);
$parts = humanise_sentences($masked);
check('sentence positions match the text', array_filter($parts, static fn (array $p): bool => substr($masked, $p['start'], $p['end'] - $p['start']) !== $p['text']) === []);
check('a rewrite that drops a quotation is refused', humanise_locked($source, static fn (string $t): array => ['ok' => true, 'text' => str_replace('⟦1⟧', '', $t), 'error' => '', 'usage' => []])['ok'] === false);
check('a rewrite that keeps them is restored', humanise_locked($source, static fn (string $t): array => ['ok' => true, 'text' => $t, 'error' => '', 'usage' => []])['text'] === $source);
check('retired model names map to the current one', deepseek_model('deepseek-chat') === 'deepseek-flash');

$closing = static function (string $end): int {
    $text = 'The trial ran for six weeks. Two groups took part. ' . $end;
    return count(humanise_closers($text, humanise_sentences($text)));
};
check('a generic closing line is found', $closing('As the field continues to evolve, new methods promise to shed light on young minds.') === 1 && $closing('The arts play an important role in shaping a more inclusive society.') === 1);
$closingText = "The trial ran for six weeks. Two groups took part. The arts play an important role in shaping a more inclusive society.\n\nThe second group finished 12 days earlier. Nobody dropped out. We still do not know why the clay soil held more water.";
$closingResult = analyse_text($closingText, 'article', 50);
check('a generic closing line counts towards the score', in_array('generic_closing', array_column($closingResult['findings'], 'id'), true));
$closingTargets = humanise_targets($closingText, humanise_sentences($closingText), $closingResult);
check('a generic closing line gets one instruction, not two', substr_count(strtolower(json_encode($closingTargets, JSON_UNESCAPED_UNICODE)), 'generic closing line') === 1);
check('a specific closing line is left alone', $closing('The second group finished 12 days earlier.') === 0 && $closing('We still do not know why the clay soil held more water.') === 0);
check('the meaning check runs with thinking on', (humanise_options()['check']['thinking'] ?? '') !== '');
check('a strong adjective pass cuts decorative words', simplify_cut_adjectives('It is a pivotal and vibrant hub.', 100) === 'It is a hub.');
check('a quotation is not cut', simplify_cut_adjectives('She said ⟦1⟧ about the pivotal role.', 100) === 'She said ⟦1⟧ about the role.');
check('a low adjective pass leaves the words', simplify_cut_adjectives('It is a pivotal hub.', 20) === 'It is a pivotal hub.');
check('a comma left by a cut adjective is removed', simplify_cut_adjectives('A vibrant, local festival.', 50) === 'A local festival.');
check('a leading adverb leaves no comma', simplify_cut_adjectives('Ultimately, the hub stayed open.', 50) === 'The hub stayed open.');
check('an intensifier goes with the adjective', simplify_cut_adjectives('It shaped a more inclusive society.', 50) === 'It shaped a society.');
$cutSample = simplify_cut_adjectives(sample_text('ai'), 50);
check(
    'the default adjective pass removes the sample decorations',
    !preg_match('~\b(pivotal|vibrant|significant|vital|cultural|emerging|accessible|inclusive|enduring|broader)\b~i', $cutSample)
        && str_contains($cutSample, '1987')
        && str_contains($cutSample, '48,000'),
    $cutSample
);

echo "\nHumaniser sentence mix\n";
$stiff = 'Furthermore, the initiative underscores the importance of fostering a comprehensive understanding of community engagement.';
$plain = 'It also shows why people should know how their town works.';
$mixVersions = [0 => ['We met on Tuesday, and nobody had brought the keys.'], 1 => [$stiff, $plain], 2 => [$stiff, $plain]];
$start = [0 => 0, 1 => 0, 2 => 0];
check('the plainer versions are picked', humanise_pick($mixVersions, [], $start, -20.0, 0.0) === [0 => 0, 1 => 1, 2 => 1]);
check('nothing changes once the target is met', humanise_pick($mixVersions, [], $start, 50.0, 0.0) === $start);
check('a flagged original is swapped even below the target', humanise_pick([0 => [$stiff, $plain]], [0 => [0 => 0.3]], [0 => 0], 50.0, 0.0) === [0 => 1]);
$mixText = "## Notes\n\nThe first line stays. The second line goes.\n\n- A list item here.";
$mixParts = humanise_sentences($mixText);
$mixAt = array_search('The second line goes.', array_column($mixParts, 'text'), true);
check('a chosen version goes in the right place', humanise_assemble($mixText, $mixParts, [$mixAt => ['The second line goes.', 'Line two went.']], [$mixAt => 1]) === str_replace('The second line goes.', 'Line two went.', $mixText));
$dialogue = humanise_sentences('He nodded. ⟦1⟧ Dr. Oakes smiled. ⟦2⟧ he said. The study ⟦3⟧ Americans read was short.');
check('dialogue is split around locked quotations', array_column($dialogue, 'text') === ['He nodded.', '⟦1⟧', 'Dr. Oakes smiled.', '⟦2⟧ he said.', 'The study ⟦3⟧ Americans read was short.'], json_encode(array_column($dialogue, 'text'), JSON_UNESCAPED_UNICODE));
check('words to avoid leave everyday words out', !in_array('the', humanise_pattern_words($stiff), true) && humanise_pattern_words($stiff) !== [], implode(', ', humanise_pattern_words($stiff)));

echo "\nEditing prompts\n";
check('the adjective prompt has no verb rules', !str_contains(simplify_prompt('adjectives', 50, 50), 'Verbs:'));
check('the verb prompt has no adjective rules', !str_contains(simplify_prompt('verbs', 50, 50), 'Adjectives and adverbs:'));
$easy = str_repeat('The cat sat on the mat. ', 8);
check('a draft that is too simple is sent back', str_contains(audience_readability_feedback($easy, '20'), 'too simple'));
check('the closer draft wins, not the simplest', audience_distance($easy, '5') < audience_distance($easy, '20'));

echo "\nShort text and sections\n";
$short = analyse_text('We went to the shop. It was shut, so we walked home again.', 'article');
check('short plain text is labelled too short', $short['band']['label'] === 'Too short to judge', $short['band']['label']);
check('a short text has no sections', analyse_sections($plainText, 'article') === []);
$long = str_repeat($plainText . "\n\n", 6) . str_repeat(sample_text('ai') . "\n\n", 3);
$sections = analyse_sections($long, 'article');
$sectionScores = array_column($sections, 'score');
check('an AI section stands out in a long text', count($sections) >= 3 && max($sectionScores) >= 55 && min($sectionScores) < 35, implode(', ', $sectionScores));
check('sections keep every word', array_sum(array_column($sections, 'words')) === word_count($long));

$byLevel = array_map(static fn (int $s): int => analyse_text($plainText . ' ' . $fillerText, 'article', $s)['score'], [0, 50, 100]);
check('sensitivity raises the score step by step', $byLevel[0] < $byLevel[1] && $byLevel[1] < $byLevel[2], implode(', ', $byLevel));

echo "\nAccuracy fixes\n";
$wrapped = "We measured the height of 40 plants over\nsix weeks and compared the two soils we\nhad used. The clay soil held more water\nbut the plants in it grew more slowly at\nfirst. By week five the gap had closed and\nwe could not tell the two groups apart by\nheight alone. Leaf colour was the only\nthing that still differed between them, as\nthe photos in the appendix show clearly.";
$wrappedIds = array_column(analyse_text($wrapped, 'article')['findings'], 'id');
check('hard-wrapped text is not taken for a social post', !in_array('slop_social', $wrappedIds, true));
$quoted = analyse_text('The bot told her, “As an AI language model, I cannot help with that request.” She laughed and rang the shop.', 'article');
check('a quoted refusal does not set the minimum', $quoted['score'] < 88, 'score ' . $quoted['score']);
$capped = ['score' => 97, 'evidence' => 70.0, 'fired' => 9];
$edited = ['score' => 97, 'evidence' => 66.0, 'fired' => 9];
check('an improvement counts even at the 97 cap', result_is_better($edited, $capped) && !result_is_better($capped, $edited));

echo "\nWord patterns\n";
$ai = analyse_text(sample_text('ai'), 'article', 50);
$human = analyse_text(sample_text('human'), 'article', 50);
check('the word patterns load', word_pattern_model() !== []);
check('AI and human samples get different word scores', $ai['word_score'] >= 55 && $human['word_score'] < 35, $ai['word_score'] . ' and ' . $human['word_score']);
check('curly and straight quotes give the same terms', word_pattern_terms('It’s “fine” — 42 of them.') === word_pattern_terms('It\'s "fine" - 7 of them.'));
check('a very short text is scored by the rules alone', analyse_text('We went to the shop. It was shut.', 'article', 50)['word_score'] === null);
check('comments are scored by the rules alone', analyse_text(sample_text('comment'), 'comment', 50)['word_score'] === null);
$settingsBefore = load_settings();
$GLOBALS['__settings_cache']['word_patterns'] = false;
$rulesOnly = analyse_text(sample_text('ai'), 'article', 50);
$GLOBALS['__settings_cache'] = $settingsBefore;
check('switching word patterns off scores with the rules alone', $rulesOnly['word_score'] === null && $rulesOnly['score'] === $ai['rule_score']);
$parts = render_score_parts(['rule_score' => 20, 'word_score' => 80]);
check('a disagreement between the checks is explained', str_contains($parts, 'disagree') && !str_contains(render_score_parts(['rule_score' => 70, 'word_score' => 80]), 'disagree'));
check('zero-weight rules add nothing', array_sum(array_map(static fn (array $f): float => $f['weight'] === 0 ? abs((float) $f['points']) : 0.0, $wordResult['findings'])) === 0.0);
check('a signed-in admin skips both daily limits', str_contains((string) file_get_contents(__DIR__ . '/../inc/limits.php'), 'if ($limit === 0 || admin_signed_in())'));
check('an already started session is left in place', str_contains((string) file_get_contents(__DIR__ . '/../inc/bootstrap.php'), 'if (session_status() === PHP_SESSION_ACTIVE)'));

echo "\nShort and empty input\n";
check('empty text scores 0', analyse_text('', 'article')['score'] === 0);
check('short phrase is still analysed', analyse_text('As an AI language model, I cannot help.', 'article')['score'] >= 88);

echo "\n";
if ($failures > 0) {
    echo "$failures failure(s).\n";
    exit(1);
}
echo "All smoke tests passed.\n";
