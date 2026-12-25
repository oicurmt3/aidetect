<?php
declare(strict_types=1);

/**
 * Score a file of labelled texts with the real engine.
 *
 * Usage: php tools/accuracy/score.php input.jsonl output.jsonl
 *
 * Input lines: {"id", "set", "source", "L", "text"}; source is "human" or the
 * AI model. The output leaves the text out.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../inc/bootstrap.php';
require __DIR__ . '/../../inc/detector.php';

$in = fopen($argv[1] ?? '', 'r');
$out = fopen($argv[2] ?? '', 'w');
if ($in === false || $out === false) {
    fwrite(STDERR, "Usage: php tools/accuracy/score.php input.jsonl output.jsonl\n");
    exit(1);
}
while (($line = fgets($in)) !== false) {
    $row = json_decode($line, true);
    if (!is_array($row)) {
        continue;
    }
    $text = (string) $row['text'];
    $result = analyse_text($text, 'article', 50);
    $rules = [];
    foreach ($result['findings'] as $finding) {
        if (!$finding['is_fixed'] && !$finding['is_human']) {
            $rules[$finding['id']] = [
                round($finding['strength'], 4),
                $finding['count'],
                $finding['share'] ?? 1,
                $finding['density'],
            ];
        }
    }
    unset($row['text']);
    fwrite($out, json_encode($row + [
        'words' => $result['words'],
        'score' => $result['score'],
        'floor' => $result['floor'],
        'evidence' => $result['evidence'],
        'rule_evidence' => $result['rule_evidence'],
        'points' => $result['points'],
        'human' => array_values(human_signal_levels($text, text_stats($text))),
        'rules' => (object) $rules,
    ]) . "\n");
}
