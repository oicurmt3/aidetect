<?php
declare(strict_types=1);

/**
 * Older-model tells that are less common now, plus the "human writing"
 * rule, which subtracts from the score instead of adding to it.
 */

return [
    [
        'id' => 'promotional',
        'category' => 'historical',
        'title' => 'Promotional, travel-brochure language (2023–2025)',
        'summary' => '“Nestled in the heart of”, “vibrant”, “renowned”, “boasts a rich cultural heritage” — the press-release tone of older chatbots.',
        'advice' => 'Neutral, factual prose. Remove adjectives that no source supports.',
        'weight' => 4,
        'modes' => ['article', 'comment'],
        'source' => 'Historical indicators › Promotional and advertisement-like language',
        'examples' => ['nestled in the heart of', 'a vibrant town with a rich cultural heritage', 'boasts a diverse array of'],
        'patterns' => [
            '~\b(?:boasts?|exemplifies|renowned|groundbreaking|nestled|in the heart of|natural beauty|commitment to excellence)\b~iu',
            '~\b(?:rich|vibrant|diverse) (?:history|culture|heritage|tapestry|landscape|array|attractions|experiences)\b~iu',
            '~\b(?:enhancing|showcasing)\b~iu',
            '~\bdiverse array of\b~iu',
        ],
    ],
    [
        'id' => 'em_dash',
        'category' => 'historical',
        'title' => 'Overuse of em dashes (2022–Sep 2026)',
        'summary' => 'Em dashes are used in places where commas or brackets would do, usually spaced — a stylistic habit of older chat output.',
        'advice' => 'Use commas, brackets or a new sentence. One em dash is fine.',
        'weight' => 1,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Historical indicators › Overuse of em dashes',
        'examples' => ['It isn’t just X — it’s Y.', 'The company — founded in 1998 — grew quickly.'],
        'check' => 'em_dash',
    ],
    [
        'id' => 'abrupt_cutoff',
        'category' => 'historical',
        'title' => 'Abrupt cut-off',
        'summary' => 'The text stops mid-sentence or mid-list, the way a token-limited chatbot response used to.',
        'advice' => 'Finish the sentence, or remove the fragment. Check for a copy-paste error.',
        'weight' => 2,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Historical indicators › Abrupt cut offs',
        'examples' => ['…Soviet artistic constraints / Non-conformist artists / Their creativity'],
        'check' => 'abrupt_cutoff',
    ],
    [
        'id' => 'human_signals',
        'category' => 'human',
        'title' => 'Human-writing signals',
        'summary' => 'Concrete details, varied sentence lengths, first person, plain “is/are” sentences, everyday words and qualifiers are all more common in human writing than in AI output.',
        'advice' => 'No action needed — these lower the score. They do not prove a human wrote it.',
        'weight' => -10,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Signs of human writing › Syntax',
        'examples' => ['I don’t think so.', 'It’s a small, odd building.', 'We tried it once in 2019.'],
        'check' => 'human_signals',
    ],
];
