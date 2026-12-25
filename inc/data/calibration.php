<?php
declare(strict_types=1);

/**
 * Score calibration.
 *
 * Fitted by tools/accuracy/fit.py on one half of the labelled texts and
 * checked on the other half with tests/accuracy.php. Change these numbers by
 * refitting, not by hand.
 */

return [
    // Match points are scaled to a 450-word text; shorter than 150 counts as 150.
    'length_reference' => 450,
    'length_min' => 150,
    'length_exponent' => 0.75,

    // Every text starts with this many points, and human-writing signals take
    // them away. It fades in between 30 and 100 words.
    'baseline' => 29.3,
    'baseline_from' => 30,
    'baseline_full' => 100,

    // Human signals count fully from 200 words.
    'human_from' => 60,
    'human_full' => 200,
    'human_parts' => [
        'first_person' => 0.172,
        'everyday_words' => 0.049,
        'qualifiers' => 0.063,
        'plain_verbs' => 0.068,
        'varied_rhythm' => 0.269,
        'concrete' => 0.378,
    ],

    // [evidence, score, % of human test texts that score at least this].
    'anchors' => [
        [23.8, 15, 50],
        [29.0, 35, 20],
        [34.6, 55, 5],
        [40.4, 75, 1],
        [62.5, 97, 0.1],
    ],

    // The same, for when the human-signals rule is switched off.
    'anchors_rules_only' => [
        [4.9, 15, 50],
        [8.4, 35, 20],
        [12.2, 55, 5],
        [15.7, 75, 1],
        [36.2, 97, 0.1],
    ],

    // Under this many words the score cannot separate AI from human writing.
    'min_words' => 100,
];
