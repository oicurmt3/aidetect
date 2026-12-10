<?php
declare(strict_types=1);

/**
 * Edit-summary rules. They apply to edit summaries, and to comments that
 * borrow the same canned compliance language.
 */

return [
    [
        'id' => 'summary_boilerplate',
        'category' => 'summary',
        'title' => 'Canned assurance of policy compliance',
        'summary' => 'The summary congratulates itself for following the rules: “ensured it adheres to Wikipedia guidelines”, “improved neutrality and verifiability”, “refined clarity and flow”.',
        'advice' => 'Say what changed. “Copy edit”, “Added a source for Kismet” — short and concrete.',
        'weight' => 7,
        'modes' => ['summary', 'comment'],
        'source' => 'Edit summaries › Canned assurance of adherence',
        'examples' => ['Ensured the tone is neutral and complies with Wikipedia guidelines.', 'Improved clarity, flow, and readability.'],
        'patterns' => [
            '~\bensur(?:e|es|ed|ing) (?:that )?(?:the )?(?:article|content|text|tone|section|wording)\b~iu',
            '~\b(?:adheres?|complies?) (?:to|with)\b~iu',
            '~\b(?:in compliance|compliance) with\b~iu',
            '~\b(?:Wikipedia|WP)[: ](?:guidelines|policies|manual of style|MOS|NPOV|V|RS)\b~iu',
            '~\b(?:neutral|encyclopedic) tone\b~iu',
            '~\b(?:improv(?:e|es|ed|ing)|enhanc(?:e|es|ed|ing)|refin(?:e|es|ed|ing)) (?:the )?(?:clarity|readability|flow|neutrality|verifiability|tone)\b~iu',
            '~\b(?:streamlined|condensed|reorganized|rewrote) (?:the )?(?:article|section|content|draft)\b~iu',
            '~\b(?:removed|reduced) (?:redundancy|promotional|unsourced)\b~iu',
        ],
    ],
    [
        'id' => 'summary_preserved',
        'category' => 'summary',
        'title' => '“Preserved / retained / avoided” procedural statements',
        'summary' => 'The summary lists things it did not change: “while preserving references and categories”, “avoided altering sourced content”. Humans rarely narrate what they left alone.',
        'advice' => 'Describe the edit, not the non-edit. If preservation matters, say why in one clause.',
        'weight' => 8,
        'modes' => ['summary', 'comment'],
        'source' => 'Edit summaries › Specific mentions of “preserved” or “retained” information',
        'examples' => ['…while preserving existing structure and references.', 'Avoided altering the lead.'],
        'patterns' => [
            '~\b(?:preserved|preserving|retained|retaining) (?:the )?(?:existing|original|sourced|citations?|references?|structure|content|categories|lead)\b~iu',
            '~\b(?:avoided|avoiding) (?:changing|removing|altering|introducing|deleting)\b~iu',
            '~\bwithout (?:changing|altering|removing|deleting) (?:the )?(?:existing|sourced|original)\b~iu',
        ],
    ],
    [
        'id' => 'summary_sourcing',
        'category' => 'summary',
        'title' => 'Overemphasis on “sourced” material',
        'summary' => 'The summary boasts about adding “sourced content”, “verified information” or “independent secondary coverage”, often listing citation detail.',
        'advice' => 'Name the source or just say you added citations. Don’t recite the reliability guidelines.',
        'weight' => 6,
        'modes' => ['summary', 'comment'],
        'source' => 'Edit summaries › Overemphasis on presence/reliability of citations',
        'examples' => ['Added sourced information and inline citations from reliable secondary sources.'],
        'patterns' => [
            '~\badded (?:sourced|verified|cited) (?:content|information|references?|citations?|sections?)\b~iu',
            '~\b(?:improved|strengthened) (?:sourcing|attribution|citations?|references?)\b~iu',
            '~\b(?:independent|reliable|secondary|third-party|peer-reviewed) (?:sources|coverage)\b~iu',
            '~\b(?:inline citations?|internal links?)\b~iu',
        ],
    ],
    [
        'id' => 'summary_afc',
        'category' => 'summary',
        'title' => '“Addressed reviewer feedback”',
        'summary' => 'The summary explains that edits address the reviewer’s comments — usually too obvious for a human to write.',
        'advice' => 'Just describe the changes. The reviewer can see the draft.',
        'weight' => 5,
        'modes' => ['summary', 'comment'],
        'source' => 'Edit summaries › Reference to AfC review',
        'examples' => ['Addressing reviewer feedback by integrating coverage.'],
        'patterns' => [
            '~\baddress(?:ed|ing) (?:the )?reviewer(?:\'s)? feedback\b~iu',
            '~\bper (?:the )?reviewer\b~iu',
            '~\b(?:declined|resubmitted|resubmission)\b~iu',
        ],
    ],
    [
        'id' => 'summary_params',
        'category' => 'summary',
        'title' => 'Parameter and template-name detail',
        'summary' => 'The summary itemises infobox or citation parameter names, often in their original markup: “corrected image_size”, “added access-date”.',
        'advice' => 'Summarise the change, not the template internals.',
        'weight' => 5,
        'modes' => ['summary', 'comment'],
        'source' => 'Edit summaries › Overemphasis on parameter/template names',
        'examples' => ['Corrected infobox parameters (image_size) and added access-date.'],
        'patterns' => [
            '~\b(?:infobox|template|reference|cite \w+) parameters?\b~iu',
            '~\b(?:image_size|access-date|url-status|archive-url|author-link|last1|first1)\b~iu',
            '~\b(?:added|removed|corrected) (?:the )?\w+ parameter\b~iu',
        ],
    ],
];
