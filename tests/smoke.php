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
    'human' => [0, 10],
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
check('utm_source sets a high floor', $utm['score'] >= 80, 'score ' . $utm['score']);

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
check('three research phrases set a strong floor', $phraseResult['score'] >= 65, 'score ' . $phraseResult['score']);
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
check('word cluster sets a strong floor', $wordResult['score'] >= 55, 'score ' . $wordResult['score']);

echo "\nFiller, transition and buzzword phrases\n";
$fillerText = "It's worth noting that the results matter. In the realm of public health, this is particularly true. Furthermore, we must foster innovation and harness the power of data.";
$fillerResult = analyse_text($fillerText, 'article');
$fillerIds = array_map(static fn (array $f): string => $f['id'], $fillerResult['findings']);
check('filler phrases fire', in_array('filler_filler', $fillerIds, true), implode(',', $fillerIds));
check('transition phrases fire', in_array('filler_transition', $fillerIds, true));
check('buzzword phrases fire', in_array('filler_buzzword', $fillerIds, true));
check('filler cluster scores high', $fillerResult['score'] >= 55, 'score ' . $fillerResult['score']);

echo "\nCurated lexicon\n";
$lexText = 'The kaleidoscope of voices seemed to intertwine and elucidate the moment, and the story began to reverberate. It was a stark reminder of what lay ahead, paving the way for a new understanding. Emily and Sarah spoke to a financial advisor.';
$lexResult = analyse_text($lexText, 'article');
$lexIds = array_map(static fn (array $f): string => $f['id'], $lexResult['findings']);
check('lexicon words fire', in_array('lexicon_words', $lexIds, true), implode(',', $lexIds));
check('lexicon phrases fire', in_array('lexicon_phrases', $lexIds, true));
check('generic details fire', in_array('ai_specificity', $lexIds, true));
check('lexicon cluster scores high', $lexResult['score'] >= 55, 'score ' . $lexResult['score']);

echo "\nHumaniser strength labels\n";
check('minimal label', humanise_label(0) === 'minimal' && humanise_label(20) === 'minimal');
check('balanced label', humanise_label(41) === 'balanced' && humanise_label(60) === 'balanced');
check('maximum label', humanise_label(81) === 'maximum' && humanise_label(100) === 'maximum');

echo "\nShort and empty input\n";
check('empty text scores 0', analyse_text('', 'article')['score'] === 0);
check('short phrase is still analysed', analyse_text('As an AI language model, I cannot help.', 'article')['score'] >= 88);

echo "\n";
if ($failures > 0) {
    echo "$failures failure(s).\n";
    exit(1);
}
echo "All smoke tests passed.\n";
