<?php
declare(strict_types=1);

/**
 * Repetition: the same distinctive two-to-four word phrase recurring in a
 * short piece. This is structural rather than regex-based.
 */

return [
    [
        'id' => 'repetition_ngrams',
        'category' => 'language',
        'title' => 'Repeated phrases and n-grams',
        'summary' => 'The same distinctive two-to-four word phrase recurs several times: repeated “this highlights the importance”, “the evolving landscape”, or another stock pair.',
        'advice' => 'Vary the sentence or say the thing once. Names, quotations and technical terms can legitimately repeat — check the context before changing them.',
        'weight' => 3,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Repeated-phrasing check',
        'examples' => ['the same phrase appears three times', 'a repeated stock phrase in every paragraph'],
        'check' => 'repetition_ngrams',
    ],
];
