<?php
declare(strict_types=1);

/**
 * Three rules covering all 100 phrases in the frequency study.
 * Each tier is scored separately so the strongest phrases carry more weight.
 */

require_once __DIR__ . '/../data.php';

$all = ai_phrases();

$tiers = [
    1 => [
        'title' => 'Top 20 AI-frequency phrases (42×–182×)',
        'summary' => 'The phrases most disproportionately used by AI in a study of 3.3 million texts. One is a strong signal; two is a pattern.',
        'weight' => 10,
        'note' => 'Ranks 1–20. Any one of these lifts the score.',
    ],
    2 => [
        'title' => 'Next 30 AI-frequency phrases (28×–41×)',
        'summary' => 'Phrases 21–50 from the same study. Still far more common in AI text than in human writing, but a little less distinctive.',
        'weight' => 8,
        'note' => 'Ranks 21–50.',
    ],
    3 => [
        'title' => 'Long-tail AI-frequency phrases (22×–27×)',
        'summary' => 'Phrases 51–100 from the study. Individually weak; a cluster of them is meaningful, especially alongside the other rules.',
        'weight' => 6,
        'note' => 'Ranks 51–100.',
    ],
];

$rules = [];
foreach ($tiers as $tier => $meta) {
    $items = array_values(array_filter($all, static fn (array $row): bool => (int) $row['tier'] === $tier));
    if ($items === []) {
        continue;
    }
    $rules[] = [
        'id' => 'phrase_tier_' . $tier,
        'category' => 'phrases',
        'title' => $meta['title'],
        'summary' => $meta['summary'],
        'advice' => 'Replace the phrase with the specific fact. If you can’t name the fact, cut the sentence.',
        'weight' => $meta['weight'],
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Frequency study of 3.3 million texts · ranks ' . $items[0]['rank'] . '–' . $items[count($items) - 1]['rank'],
        'examples' => array_map(static fn (array $row): string => (string) $row['phrase'], array_slice($items, 0, 4)),
        'check' => 'phrase_list',
        'tier' => $tier,
        'phrase_note' => $meta['note'],
    ];
}

return $rules;
