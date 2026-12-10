<?php
declare(strict_types=1);

/**
 * Three rules covering the 32 filler, transition and buzzword phrases.
 */

require_once __DIR__ . '/../data.php';

$groups = filler_groups();

$rules = [];
$config = [
    'filler' => [
        'title' => 'Filler and hedging phrases (12)',
        'weight' => 5,
        'summary' => 'Throat-clearing such as “it’s worth noting that”, “in the realm of” and “it goes without saying”.',
        'advice' => 'Delete the phrase and state the fact. If the sentence still works, the phrase was filler.',
        'source' => 'Frequency list · Category 2: filler and hedging',
    ],
    'transition' => [
        'title' => 'Formal transition phrases (10)',
        'weight' => 3,
        'summary' => 'Furthermore, Moreover, Additionally, Consequently, Nevertheless — the academic connectives that AI overuses at sentence starts.',
        'advice' => 'Use “also”, “so” or “but”, or start a new sentence. Transitions in isolation are a weak signal; a cluster is stronger.',
        'source' => 'Frequency list · Category 3: transition and connector phrases',
    ],
    'buzzword' => [
        'title' => 'Academic and business buzzwords (10)',
        'weight' => 5,
        'summary' => '“Foster innovation”, “drive engagement”, “harness the power of”, “navigate the complexities”, “unlock the potential”.',
        'advice' => 'Say what was actually done, and what changed. The replacement column suggests the plain-language alternative.',
        'source' => 'Frequency list · Category 4: academic and business buzzwords',
    ],
];

foreach ($config as $group => $meta) {
    $items = array_values(array_filter(ai_fillers(), static fn (array $row): bool => $row['group'] === $group));
    if ($items === []) {
        continue;
    }
    $rules[] = [
        'id' => 'filler_' . $group,
        'category' => 'fillers',
        'title' => $meta['title'],
        'summary' => $meta['summary'],
        'advice' => $meta['advice'],
        'weight' => $meta['weight'],
        'modes' => ['article', 'comment', 'summary'],
        'source' => $meta['source'],
        'examples' => array_map(static fn (array $row): string => (string) $row['phrase'], array_slice($items, 0, 4)),
        'check' => 'filler_list',
        'group' => $group,
    ];
}

return $rules;
