<?php
declare(strict_types=1);

/**
 * Accuracy test. Run with: php tests/accuracy.php
 *
 * Scores the held-out half of the labelled texts and fails if accuracy has
 * dropped since tests/accuracy-baseline.json was saved. Takes a few minutes.
 *
 *   --update   save the current figures as the new baseline
 *
 * The texts are not in the repository because they are copyrighted. Rebuild
 * them with tools/accuracy/build.py. If tests/corpus/extra.jsonl exists, all of
 * it is tested too: learner essays, news, school essays and DeepSeek texts that
 * played no part in fitting.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/../inc/detector.php';

const FLAG_AT = 55;
const TOLERANCE_SEPARATION = 0.01;
const TOLERANCE_PERCENT = 3.0;

$file = __DIR__ . '/corpus/texts.jsonl';
$baselineFile = __DIR__ . '/accuracy-baseline.json';
$in = is_file($file) ? fopen($file, 'r') : false;
if ($in === false) {
    fwrite(STDERR, "No test texts at tests/corpus/texts.jsonl. Build them with tools/accuracy/build.py.\n");
    exit(2);
}

/** Chance that a random AI text has more evidence than a random human text. */
function separation(array $human, array $ai): float
{
    $all = [];
    foreach ($human as $value) {
        $all[] = [$value, 0];
    }
    foreach ($ai as $value) {
        $all[] = [$value, 1];
    }
    usort($all, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
    $rankSum = 0.0;
    $total = count($all);
    for ($i = 0; $i < $total; $i = $j) {
        for ($j = $i; $j < $total && $all[$j][0] === $all[$i][0]; $j++) {
        }
        for ($k = $i; $k < $j; $k++) {
            $rankSum += $all[$k][1] * ($i + $j + 1) / 2;
        }
    }
    $n = count($ai);
    return ($rankSum - $n * ($n + 1) / 2) / ($n * count($human));
}

$extraFile = __DIR__ . '/corpus/extra.jsonl';
$extra = is_file($extraFile) ? fopen($extraFile, 'r') : false;
$groups = [];
$essays = [];
while (true) {
    $line = fgets($in);
    $isExtra = false;
    if ($line === false) {
        $line = $extra !== false ? fgets($extra) : false;
        $isExtra = true;
        if ($line === false) {
            break;
        }
    }
    $row = json_decode($line, true);
    // Texts with an even hash were used for fitting; test only on the others.
    if (!is_array($row) || (!$isExtra && hexdec(substr(md5('s' . $row['id']), -1)) % 2 === 0)) {
        continue;
    }
    $length = (int) ($row['L'] ?? 0);
    $group = $length > 0 ? $length . ' words' : (string) preg_replace('~_(?:human|ai)$~', '', (string) $row['set']);
    $group = ['readme' => 'formatted', 'deepseek_fmt' => 'formatted'][$group] ?? $group;
    // The learner essays include near-copies of the same essay; count each once.
    if ($group === 'toefl') {
        $letters = (string) preg_replace('~[^a-z ]~', '', strtolower((string) $row['text']));
        foreach ($essays as $essay) {
            similar_text($letters, $essay, $alike);
            if ($alike > 80) {
                continue 2;
            }
        }
        $essays[] = $letters;
    }
    $result = analyse_text((string) $row['text'], 'article', 50);
    $side = $row['source'] === 'human' ? 'human' : 'ai';
    $groups[$group][$side]['evidence'][] = (float) $result['evidence'];
    $groups[$group][$side]['flagged'][] = $result['score'] >= FLAG_AT ? 1 : 0;
}
fclose($in);
if ($extra !== false) {
    fclose($extra);
}
ksort($groups, SORT_NATURAL);

$metrics = [];
foreach ($groups as $group => $sides) {
    foreach (['human' => 'human_flagged', 'ai' => 'ai_caught'] as $side => $name) {
        if (isset($sides[$side])) {
            $flags = $sides[$side]['flagged'];
            $metrics[$group][$name] = round(array_sum($flags) / count($flags) * 100, 1);
            $metrics[$group][$side . '_texts'] = count($flags);
        }
    }
    if (isset($sides['human'], $sides['ai'])) {
        $metrics[$group]['separation'] = round(separation($sides['human']['evidence'], $sides['ai']['evidence']), 3);
    }
}

$baseline = is_file($baselineFile) ? json_decode((string) file_get_contents($baselineFile), true) : [];
$problems = [];
printf("%-22s %12s %14s %12s\n", 'Texts', 'Separation', 'Human flagged', 'AI caught');
foreach ($metrics as $group => $m) {
    printf(
        "%-22s %12s %14s %12s\n",
        $group,
        isset($m['separation']) ? number_format($m['separation'], 3) : '-',
        isset($m['human_flagged']) ? $m['human_flagged'] . '%' : '-',
        isset($m['ai_caught']) ? $m['ai_caught'] . '%' : '-'
    );
    $old = $baseline[$group] ?? [];
    if (isset($old['separation'], $m['separation']) && $m['separation'] < $old['separation'] - TOLERANCE_SEPARATION) {
        $problems[] = "$group: separation fell from {$old['separation']} to {$m['separation']}";
    }
    if (isset($old['human_flagged'], $m['human_flagged']) && $m['human_flagged'] > $old['human_flagged'] + TOLERANCE_PERCENT) {
        $problems[] = "$group: human texts flagged rose from {$old['human_flagged']}% to {$m['human_flagged']}%";
    }
    if (isset($old['ai_caught'], $m['ai_caught']) && $m['ai_caught'] < $old['ai_caught'] - TOLERANCE_PERCENT) {
        $problems[] = "$group: AI texts caught fell from {$old['ai_caught']}% to {$m['ai_caught']}%";
    }
}

if (in_array('--update', $argv, true)) {
    file_put_contents($baselineFile, json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    echo "\nBaseline saved.\n";
    exit(0);
}
if ($baseline === []) {
    echo "\nNo baseline yet. Save one with --update.\n";
    exit(2);
}
if ($problems !== []) {
    echo "\n" . count($problems) . " drop(s) in accuracy:\n  " . implode("\n  ", $problems) . "\n";
    exit(1);
}
echo "\nAccuracy is no worse than the baseline.\n";
