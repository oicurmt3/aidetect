<?php
declare(strict_types=1);

/**
 * Pattern-level positive/negative checks for the rules added in this pass.
 * Run with: php tests/patterns.php
 */

require __DIR__ . '/../inc/bootstrap.php';
require __DIR__ . '/../inc/detector.php';

$failures = 0;
function check_pattern(string $label, bool $condition, string $detail = ''): void
{
    global $failures;
    if ($condition) {
        echo "  ok   {$label}\n";
    } else {
        $failures++;
        echo "  FAIL {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

function rule_fired(array $result, string $id): bool
{
    foreach ($result['findings'] as $finding) {
        if (($finding['id'] ?? '') === $id) {
            return true;
        }
    }
    return false;
}

echo "Repeated phrases\n";
$repeated = str_repeat('The evolving landscape shapes the discussion. ', 5);
$result = analyse_text($repeated, 'article');
check_pattern('repeated sentence fires repetition rule', rule_fired($result, 'repetition_ngrams'));

$varied = 'The council met on Tuesday to discuss the bridge repair. Engineers inspected the eastern span, and residents asked about the closure timetable. '
    . 'A second meeting will cover drainage, lighting and the pedestrian diversion. '
    . 'The project manager said the work should finish before winter.';
$result = analyse_text($varied, 'article');
check_pattern('varied prose does not fire repetition rule', !rule_fired($result, 'repetition_ngrams'));

echo "\nPlaceholder templates\n";
$result = analyse_text('Replace this with [TOPIC]. Contact John Doe and use TBD for the date.', 'article');
check_pattern('placeholder forms fire the placeholder rule', rule_fired($result, 'placeholder'));

$result = analyse_text('John Smith met the engineer on Tuesday and reviewed the bridge plans.', 'article');
check_pattern('ordinary names do not fire the placeholder rule', !rule_fired($result, 'placeholder'));

echo "\nBusiness and data jargon\n";
$result = analyse_text('We need actionable insights and data-driven decisions for our stakeholders.', 'article');
check_pattern('business/data jargon fires the jargon rule', rule_fired($result, 'business_jargon'));

$result = analyse_text('The bridge carries traffic across the river and was inspected on Tuesday.', 'article');
check_pattern('ordinary prose does not fire the jargon rule', !rule_fired($result, 'business_jargon'));

echo "\nRulebook version\n";
check_pattern('rulebook version is configured', (string) cfg('rulebook_version', '') !== '');

echo "\n" . ($failures === 0 ? 'All pattern tests passed.' : "{$failures} pattern test(s) failed.") . "\n";
exit($failures === 0 ? 0 : 1);
