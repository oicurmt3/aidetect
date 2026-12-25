<?php
declare(strict_types=1);

/**
 * The complete rulebook.
 *
 * Each group file returns a list of rules. A rule is detected either by
 * its regex patterns or, if it has a "check" key, by a function in
 * inc/detector.php. Rules marked "manual" cannot be judged from text
 * alone; they are listed in the rulebook as things a person should check.
 */

$categories = [
    'content' => [
        'label' => 'Content',
        'blurb' => 'What the text claims: significance, notability, vague analysis.',
        'colour' => 'ochre',
    ],
    'language' => [
        'label' => 'Language & grammar',
        'blurb' => 'Word choice, parallelisms, sentence rhythm.',
        'colour' => 'blue',
    ],
    'phrases' => [
        'label' => 'AI-frequency phrases',
        'blurb' => '100 phrases ranked by how much more often AI uses them than human writers.',
        'colour' => 'rose',
    ],
    'words' => [
        'label' => 'AI-frequency words',
        'blurb' => '15 individual words with their multipliers and simpler replacements.',
        'colour' => 'amber',
    ],
    'fillers' => [
        'label' => 'Filler & transitions',
        'blurb' => '32 filler, hedging, transition and buzzword phrases with replacements.',
        'colour' => 'ochre',
    ],
    'lexicon' => [
        'label' => 'AI lexicon',
        'blurb' => 'Distinctive words, idioms and generic-detail patterns from the large supplied list.',
        'colour' => 'slate',
    ],
    'slop' => [
        'label' => 'AI slop patterns',
        'blurb' => 'The 120-pattern AI Slop Detection checklist, grouped into nine checks.',
        'colour' => 'slop',
    ],
    'style' => [
        'label' => 'Style & formatting',
        'blurb' => 'Headings, bold, lists, emoji, quotes, Markdown.',
        'colour' => 'violet',
    ],
    'communication' => [
        'label' => 'Meta & conversational',
        'blurb' => 'Chat pleasantries, notes to the user, placeholders, hedging.',
        'colour' => 'green',
    ],
    'markup' => [
        'label' => 'Markup & citations',
        'blurb' => 'Broken references, fake ISBNs, chatbot citation tokens.',
        'colour' => 'red',
    ],
    'summary' => [
        'label' => 'Edit summaries',
        'blurb' => 'The canned formulas AI uses when describing its own edits.',
        'colour' => 'amber',
    ],
    'historical' => [
        'label' => 'Historical tells',
        'blurb' => 'Older-model habits that still appear in copied text.',
        'colour' => 'slate',
    ],
    'provenance' => [
        'label' => 'Provenance & watermark',
        'blurb' => 'Hidden characters, Unicode tags, reserved/noncharacter code points, C2PA wrappers and VSRMark sequences.',
        'colour' => 'red',
    ],
    'human' => [
        'label' => 'Human-writing signals',
        'blurb' => 'Signs that raise the human side of the ledger.',
        'colour' => 'teal',
    ],
    'context' => [
        'label' => 'Context checks',
        'blurb' => 'Real but not text-detectable: they need a person to look.',
        'colour' => 'grey',
    ],
];

$rules = array_merge(
    require __DIR__ . '/rules/content.php',
    require __DIR__ . '/rules/language.php',
    require __DIR__ . '/rules/repetition.php',
    require __DIR__ . '/rules/jargon.php',
    require __DIR__ . '/rules/phrases.php',
    require __DIR__ . '/rules/words.php',
    require __DIR__ . '/rules/fillers.php',
    require __DIR__ . '/rules/lexicon.php',
    require __DIR__ . '/rules/slop.php',
    require __DIR__ . '/rules/style.php',
    require __DIR__ . '/rules/communication.php',
    require __DIR__ . '/rules/markup.php',
    require __DIR__ . '/rules/summary.php',
    require __DIR__ . '/rules/historical.php',
    require __DIR__ . '/rules/provenance.php'
);

/**
 * Context-only checks. "manual" tells the engine to skip them but the
 * rulebook still lists them.
 */
$manual = [
    [
        'id' => 'age_before_2022',
        'category' => 'context',
        'manual' => true,
        'title' => 'Text predates ChatGPT’s launch',
        'summary' => 'ChatGPT launched on 30 November 2022. Text written before then cannot be its output.',
        'advice' => 'Use Who Wrote That? or WikiBlame to find when the text was added.',
        'source' => 'Signs of human writing › Age of text relative to ChatGPT launch',
    ],
    [
        'id' => 'explain_choices',
        'category' => 'context',
        'manual' => true,
        'title' => 'The author can explain their editorial choices',
        'summary' => 'A person can describe why they made an edit, or how a typo happened. An AI user usually cannot.',
        'advice' => 'Ask. A clear, ordinary explanation points to human error, not a hallucination.',
        'source' => 'Signs of human writing › Ability to explain one’s own editorial choices',
    ],
    [
        'id' => 'style_shift',
        'category' => 'context',
        'manual' => true,
        'title' => 'A sudden shift in writing style',
        'summary' => 'Flawless prose appears where the same author previously wrote plainly, with no other explanation.',
        'advice' => 'Compare with their talk-page comments and older edits. Look for a change that tracks newer models.',
        'source' => 'Miscellaneous › Pronounced shift in writing style',
    ],
    [
        'id' => 'permissions_gaming',
        'category' => 'context',
        'manual' => true,
        'title' => 'Permissions gaming',
        'summary' => 'Many quick, benign-looking edits until an access level is reached. AI makes this cheap.',
        'advice' => 'Check contribution history and whether the edits form a pattern. Do not accuse on volume alone.',
        'source' => 'Miscellaneous › Permissions gaming',
    ],
    [
        'id' => 'llm_differences',
        'category' => 'context',
        'manual' => true,
        'title' => 'Which model? Differences between LLMs',
        'summary' => 'Each model has its own idiolect. ChatGPT and Grok dwell on broader context; Gemini and Claude tend to be more concise.',
        'advice' => 'Use it to narrow a suspicion, never to identify a person.',
        'source' => 'Miscellaneous › Differences between LLMs',
    ],
    [
        'id' => 'bias',
        'category' => 'context',
        'manual' => true,
        'title' => 'Content bias and gaps',
        'summary' => 'Training data skews coverage: under-represented languages and places get thinner, more generic text.',
        'advice' => 'Treat gaps as context, not as a detection rule.',
        'source' => 'Miscellaneous › Biases in content',
    ],
    [
        'id' => 'broken_links',
        'category' => 'context',
        'manual' => true,
        'title' => 'Broken external links',
        'summary' => 'Several dead links that were never archived, especially in a new draft, suggest references that never existed.',
        'advice' => 'Open the links and check an archive. This tool cannot test links for you.',
        'source' => 'Citations › Broken external links',
    ],
    [
        'id' => 'doi_unrelated',
        'category' => 'context',
        'manual' => true,
        'title' => 'DOIs that resolve to an unrelated article',
        'summary' => 'A DOI can look valid but point to a paper on something else entirely.',
        'advice' => 'Resolve the DOI and compare title, authors and year. This tool only validates ISBN checksums.',
        'source' => 'Citations › DOIs that lead to unrelated articles',
    ],
    [
        'id' => 'book_pages',
        'category' => 'context',
        'manual' => true,
        'title' => 'Cited pages do not verify the sentence',
        'summary' => 'The book exists and a page is cited, but the page does not say what the text claims.',
        'advice' => 'Check the page in an online copy. A plausible-looking citation is not a verified one.',
        'source' => 'Citations › Book citations without page numbers or URLs',
    ],
    [
        'id' => 'access_date',
        'category' => 'context',
        'manual' => true,
        'title' => 'Outdated access-date parameters',
        'summary' => 'Citations carry an access date that is much older than the edit which added them.',
        'advice' => 'Compare the access date with the page history. Older models sometimes reused defaults.',
        'source' => 'Historical indicators › Outdated access-date parameters',
    ],
    [
        'id' => 'elegant_variation',
        'category' => 'context',
        'manual' => true,
        'title' => 'Elegant variation / unusual lexical diversity',
        'summary' => 'A repetition penalty makes models swap a repeated word for a synonym, so the same thing is never named twice the same way.',
        'advice' => 'Read for “the city… the metropolis… the urban centre”. Non-native writers also avoid repetition, so use with care.',
        'source' => 'Historical indicators › Lexical diversity/elegant variation',
    ],
    [
        'id' => 'comment_downplay',
        'category' => 'context',
        'manual' => true,
        'title' => 'Comments that downplay LLM use',
        'summary' => 'The writer says they put in human effort, asks critics what to improve, or says the concern is speculation.',
        'advice' => 'Read the whole exchange. This is evidence about behaviour, not wording.',
        'source' => 'Comment-specific indicators',
    ],
    [
        'id' => 'comment_sections',
        'category' => 'context',
        'manual' => true,
        'title' => 'Long comments divided into titled sections',
        'summary' => 'A talk-page comment arrives with its own headings or Markdown structure, like a report.',
        'advice' => 'Look at the whole comment. Some humans write long structured replies too.',
        'source' => 'Comment-specific indicators',
    ],
    [
        'id' => 'policy_misquote',
        'category' => 'context',
        'manual' => true,
        'title' => 'Misquoted policy or invented shortcuts',
        'summary' => 'The text cites a Wikipedia shortcut that does not exist, or mistakes what a policy says.',
        'advice' => 'Check each shortcut. A made-up WP: link is a strong sign, but anyone can mistype one.',
        'source' => 'Comment-specific indicators',
    ],
];

/**
 * Indicators the guide explicitly says are ineffective. Listed on the
 * rulebook page so nobody uses this tool to "prove" them.
 */
$ineffective = [
    [
        'title' => 'Perfect grammar',
        'why' => 'Skilled writers exist. Many editors have professional writing backgrounds.',
    ],
    [
        'title' => 'Mixing casual and formal registers',
        'why' => 'Technical writers, younger writers, playfulness and neurodivergence all produce mixed registers.',
    ],
    [
        'title' => '“Bland” or “robotic” prose',
        'why' => 'AI output has specific traits; “it feels robotic” is not one of them.',
    ],
    [
        'title' => '“Fancy”, “academic” or “formal” prose',
        'why' => 'The correlation is with specific words, not with formality in general.',
    ],
    [
        'title' => 'Transition words on their own',
        'why' => 'Additionally, Consequently and Notably are common in human essays and accepted by style guides.',
    ],
    [
        'title' => 'Unsourced content',
        'why' => 'Hundreds of thousands of human-written articles are unsourced; modern AI often includes citations, real or not.',
    ],
    [
        'title' => 'Bizarre wikitext',
        'why' => 'Random HTML or syntax errors are more often browser extensions, VisualEditor or translation tools.',
    ],
    [
        'title' => 'Correct wikitext',
        'why' => 'Competent editors exist, and the preview button exists.',
    ],
];

return [
    'categories' => $categories,
    'rules' => $rules,
    'manual' => $manual,
    'ineffective' => $ineffective,
];
