<?php
declare(strict_types=1);
require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/../inc/detector.php';
require __DIR__ . '/../inc/settings.php';

$book = require __DIR__ . '/../inc/rules.php';
$missing = [];
$with = [];
foreach ($book['rules'] as $rule) {
    $patterns = rule_effective_patterns($rule);
    if ($patterns === []) {
        $missing[] = $rule;
    } else {
        $with[] = [$rule['id'], count($patterns), $rule['check'] ?? ''];
    }
}
echo "Rules: " . count($book['rules']) . " with patterns: " . count($with) . " missing: " . count($missing) . "\n";
echo "--- MISSING ---\n";
foreach ($missing as $rule) {
    echo $rule['id'] . ' | ' . ($rule['check'] ?? 'pattern') . ' | category=' . $rule['category'] . ' | ' . $rule['title'] . "\n";
}
echo "--- WITH ---\n";
foreach ($with as $row) {
    echo implode(' | ', $row) . "\n";
}
