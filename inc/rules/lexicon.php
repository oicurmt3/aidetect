<?php
declare(strict_types=1);

/**
 * Curated lexicon from the large supplied list, plus specificity checks.
 * Generic everyday words are deliberately not scored here.
 */

return [
    [
        'id' => 'lexicon_words',
        'category' => 'lexicon',
        'title' => 'AI lexicon: distinctive words',
        'summary' => 'The distinctive vocabulary from the supplied list: delve, tapestry, testament, kaleidoscope, symphony, tempest, intertwine, elucidate, espouse, reverberate, and similar.',
        'advice' => 'Use the plain word you would say. One is a style choice; a cluster is the signal.',
        'weight' => 5,
        'min' => 3,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Supplied word list · distinctive terms',
        'examples' => ['delve', 'tapestry', 'testament', 'kaleidoscope'],
        'check' => 'lexicon_words',
    ],
    [
        'id' => 'lexicon_phrases',
        'category' => 'lexicon',
        'title' => 'AI lexicon: distinctive phrases',
        'summary' => 'Distinctive collocations from the supplied list: “couldn’t help but”, “heart pounding”, “paving the way”, “stark reminder”, “shed light on”, “turn of events”.',
        'advice' => 'Replace the phrase with the specific event or fact. If you can’t, cut it.',
        'weight' => 5,
        'min' => 2,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Supplied phrase list · distinctive phrases',
        'examples' => ['couldn’t help but', 'heart pounding', 'paving the way', 'stark reminder'],        'check' => 'lexicon_phrases',
    ],
    [
        'id' => 'ai_specificity',
        'category' => 'lexicon',
        'title' => 'Generic details, AI names and prompt echo',
        'summary' => 'Generic “Emily/Sarah” names, a financial advisor, a rare genetic disorder, “news article”, “paragraph 1”, “this paper presents” — the vague specifics and prompt scaffolding AI reaches for.',
        'advice' => 'Name the real person, source or detail, or remove the generic placeholders.',
        'weight' => 4,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Supplied list · specificity and prompt echo',
        'examples' => ['Emily and Sarah', 'a financial advisor', 'this paper presents'],
        'check' => 'ai_specificity',
    ],
];
