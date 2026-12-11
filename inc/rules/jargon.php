<?php
declare(strict_types=1);

/**
 * Business and data-analysis jargon. Kept at a low weight because these terms
 * are legitimate in business writing; the rule is about clusters and filler.
 */

return [
    [
        'id' => 'business_jargon',
        'category' => 'language',
        'title' => 'Business and data-analysis jargon',
        'summary' => 'Corporate and data-speak stands in for a plain statement: “bandwidth”, “stakeholders”, “KPIs”, “actionable insights”, “data-driven decisions”, “deliverables”.',
        'advice' => 'Say what was done and what changed. Keep a technical term only when it is the precise term your reader needs.',
        'weight' => 3,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'Business jargon list · adapted from Slop Detector (MIT)',
        'examples' => ['actionable insights', 'data-driven decisions', 'stakeholders', 'bandwidth'],
        'patterns' => [
            '~\b(?:bandwidth|stakeholders?|KPIs?|ROI|MVP|POC|SLA|TCO|pain points?|touchpoints?|deliverables?|value propositions?|best practices?|thought leaders?|disruptive innovation)\b~iu',
            '~\b(?:actionable insights?|data-driven (?:decisions?|insights?|strateg(?:y|ies))|drive insightful data-driven decisions|extract meaningful insights|leverag(?:e|ing) (?:complex )?datasets? to extract)\b~iu',
        ],
    ],
];
