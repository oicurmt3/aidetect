<?php
declare(strict_types=1);

/**
 * The individual-word frequency list. One rule so the 15 words are
 * highlighted together, with their multiplier and replacement shown.
 */

require_once __DIR__ . '/../data.php';

$words = ai_words();

return [
    [
        'id' => 'word_frequency',
        'category' => 'words',
        'title' => 'High-frequency AI words (15 words)',
        'summary' => 'Individual words that appear dramatically more often in AI text: delve (48×), tapestry (35×), multifaceted (28×), nuanced (22×), comprehensive (17×), pivotal (16×), crucial (14×) and the rest.',
        'advice' => 'Swap the word for the replacement shown on each match. One is a style choice; a cluster is a pattern.',
        'weight' => 7,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Word-frequency study · AI vs human',
        'examples' => array_map(static fn (array $row): string => (string) $row['word'], array_slice($words, 0, 5)),
        'check' => 'word_frequency',
    ],
];
