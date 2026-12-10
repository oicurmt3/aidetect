<?php
declare(strict_types=1);

/**
 * Individual words that appear far more often in AI text than in human
 * writing, with the replacement suggested in the source list.
 *
 * "Landscape" is matched metaphorically only, and "leverage" only in
 * verb-like contexts — the literal senses are ordinary English.
 */

return [
    [
        'word' => 'Delve',
        'term' => 'delve',
        'multiple' => 48,
        'replacement' => 'dig into, explore, examine',
        'patterns' => ['~\bdelv(?:e|es|ed|ing)\b~iu'],
    ],
    [
        'word' => 'Tapestry',
        'term' => 'tapestry',
        'multiple' => 35,
        'replacement' => 'mix, combination, collection',
        'patterns' => ['~\btapestr(?:y|ies)\b~iu'],
    ],
    [
        'word' => 'Multifaceted',
        'term' => 'multifaceted',
        'multiple' => 28,
        'replacement' => 'complex, layered, varied',
        'patterns' => ['~\bmulti-?faceted\b~iu'],
    ],
    [
        'word' => 'Nuanced',
        'term' => 'nuanced',
        'multiple' => 22,
        'replacement' => 'subtle, detailed, fine-grained',
        'patterns' => ['~\bnuanced\b~iu'],
    ],
    [
        'word' => 'Landscape (metaphorical)',
        'term' => 'landscape',
        'multiple' => 19,
        'replacement' => 'field, space, world',
        'patterns' => [
            '~\b(?:cultural|political|economic|digital|media|business|social|technological|competitive|regulatory|marketing|creative|artistic|literary|musical|scientific|corporate|global) landscape\b~iu',
            '~\blandscape of\b~iu',
            '~\b(?:evolving|changing|shifting|broader|wider|current) landscape\b~iu',
        ],
    ],
    [
        'word' => 'Comprehensive',
        'term' => 'comprehensive',
        'multiple' => 17,
        'replacement' => 'full, complete, thorough',
        'patterns' => ['~\bcomprehensive\b~iu'],
    ],
    [
        'word' => 'Pivotal',
        'term' => 'pivotal',
        'multiple' => 16,
        'replacement' => 'key, critical, important',
        'patterns' => ['~\bpivotal\b~iu'],
    ],
    [
        'word' => 'Crucial',
        'term' => 'crucial',
        'multiple' => 14,
        'replacement' => 'important, key, necessary',
        'patterns' => ['~\bcrucial\b~iu'],
    ],
    [
        'word' => 'Leverage (verb)',
        'term' => 'leverage',
        'multiple' => 13,
        'replacement' => 'use, take advantage of',
        'patterns' => [
            '~\bleverag(?:e|es|ed|ing) (?:the|this|that|our|your|their|its|data|ai|technology|tools|resources|insights|platform|digital|social)\b~iu',
            '~\b(?:to|can|could|will|would|should|help|helps|helped) leverage\b~iu',
            '~\bleveraging\b~iu',
        ],
    ],
    [
        'word' => 'Robust',
        'term' => 'robust',
        'multiple' => 12,
        'replacement' => 'strong, solid, reliable',
        'patterns' => ['~\brobust\b~iu'],
    ],
    [
        'word' => 'Streamline',
        'term' => 'streamline',
        'multiple' => 11,
        'replacement' => 'simplify, speed up',
        'patterns' => ['~\bstreamlin(?:e|es|ed|ing)\b~iu'],
    ],
    [
        'word' => 'Utilize',
        'term' => 'utilize',
        'multiple' => 10,
        'replacement' => 'use',
        'patterns' => ['~\butili[sz](?:e|es|ed|ing)\b~iu'],
    ],
    [
        'word' => 'Facilitate',
        'term' => 'facilitate',
        'multiple' => 10,
        'replacement' => 'help, enable, support',
        'patterns' => ['~\bfacilitat(?:e|es|ed|ing)\b~iu'],
    ],
    [
        'word' => 'Endeavor',
        'term' => 'endeavor',
        'multiple' => 9,
        'replacement' => 'effort, attempt, try',
        'patterns' => ['~\bendeavour(?:s|ed|ing)?\b~iu', '~\bendeavor(?:s|ed|ing)?\b~iu'],
    ],
    [
        'word' => 'Paramount',
        'term' => 'paramount',
        'multiple' => 9,
        'replacement' => 'most important, top priority',
        'patterns' => ['~\bparamount\b~iu'],
    ],
];
