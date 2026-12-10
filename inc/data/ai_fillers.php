<?php
declare(strict_types=1);

/**
 * Filler/hedging, formal transition and buzzword phrases from the supplied
 * frequency categories 2–4, with the recommended replacement.
 */

return [
    // Category 2: filler and hedging.
    ['group' => 'filler', 'phrase' => "It's worth noting that", 'multiple' => 31, 'replacement' => 'just state the fact directly', 'patterns' => ["~\\b(?:it'?s|it is) worth noting(?: that)?\\b~iu"]],
    ['group' => 'filler', 'phrase' => "It's important to note", 'multiple' => 27, 'replacement' => 'remove entirely, or say "note:"', 'patterns' => ["~\\b(?:it'?s|it is) important to note(?: that)?\\b~iu"]],
    ['group' => 'filler', 'phrase' => "In today's digital age", 'multiple' => 24, 'replacement' => 'delete — adds nothing', 'patterns' => ["~\\bin today'?s digital age\\b~iu"]],
    ['group' => 'filler', 'phrase' => 'In the realm of', 'multiple' => 22, 'replacement' => 'in, within, for', 'patterns' => ['~\\bin the realm of\\b~iu']],
    ['group' => 'filler', 'phrase' => 'It is important to understand', 'multiple' => 20, 'replacement' => 'remove — just explain', 'patterns' => ['~\\bit is important to understand\\b~iu']],
    ['group' => 'filler', 'phrase' => 'This is particularly true', 'multiple' => 18, 'replacement' => 'especially, this matters most', 'patterns' => ['~\\bthis is particularly true\\b~iu']],
    ['group' => 'filler', 'phrase' => 'One might argue that', 'multiple' => 15, 'replacement' => 'just make the argument', 'patterns' => ['~\\bone might argue(?: that)?\\b~iu']],
    ['group' => 'filler', 'phrase' => 'It goes without saying', 'multiple' => 14, 'replacement' => 'if it goes without saying, don’t say it', 'patterns' => ['~\\bit goes without saying\\b~iu']],
    ['group' => 'filler', 'phrase' => 'At the end of the day', 'multiple' => 12, 'replacement' => 'ultimately, in practice', 'patterns' => ['~\\bat the end of the day\\b~iu']],
    ['group' => 'filler', 'phrase' => 'In an era where', 'multiple' => 11, 'replacement' => 'now that, since', 'patterns' => ['~\\bin an era (?:where|in which)\\b~iu']],
    ['group' => 'filler', 'phrase' => 'When it comes to', 'multiple' => 10, 'replacement' => 'for, with, regarding', 'patterns' => ['~\\bwhen it comes to\\b~iu']],
    ['group' => 'filler', 'phrase' => 'On the other hand', 'multiple' => 9, 'replacement' => 'but, however, then again', 'patterns' => ['~\\bon the other hand\\b~iu']],

    // Category 3: formal transitions.
    ['group' => 'transition', 'phrase' => 'Furthermore', 'multiple' => 15, 'replacement' => 'also, plus, and', 'patterns' => ['~\\bfurthermore\\b~iu']],
    ['group' => 'transition', 'phrase' => 'Moreover', 'multiple' => 14, 'replacement' => 'also, on top of that', 'patterns' => ['~\\bmoreover\\b~iu']],
    ['group' => 'transition', 'phrase' => 'Additionally', 'multiple' => 12, 'replacement' => 'also, and', 'patterns' => ['~\\badditionally\\b~iu']],
    ['group' => 'transition', 'phrase' => 'Consequently', 'multiple' => 11, 'replacement' => 'so, as a result', 'patterns' => ['~\\bconsequently\\b~iu']],
    ['group' => 'transition', 'phrase' => 'Nevertheless', 'multiple' => 10, 'replacement' => 'still, but, even so', 'patterns' => ['~\\bnevertheless\\b~iu']],
    ['group' => 'transition', 'phrase' => 'In conclusion', 'multiple' => 9, 'replacement' => 'just conclude — don’t announce it', 'patterns' => ['~\\bin conclusion\\b~iu']],
    ['group' => 'transition', 'phrase' => 'To summarize', 'multiple' => 8, 'replacement' => 'just summarize', 'patterns' => ['~\\bto summari[sz]e\\b~iu']],
    ['group' => 'transition', 'phrase' => 'That being said', 'multiple' => 8, 'replacement' => 'but, still, however', 'patterns' => ['~\\bthat being said\\b~iu']],
    ['group' => 'transition', 'phrase' => 'With that in mind', 'multiple' => 7, 'replacement' => 'so, given that', 'patterns' => ['~\\bwith that in mind\\b~iu']],
    ['group' => 'transition', 'phrase' => 'In light of this', 'multiple' => 7, 'replacement' => 'because of this, so', 'patterns' => ['~\\bin light of this\\b~iu']],

    // Category 4: academic and business buzzwords.
    ['group' => 'buzzword', 'phrase' => 'Foster innovation', 'multiple' => 20, 'replacement' => 'encourage new ideas, build', 'patterns' => ['~\\bfoster(?:s|ed|ing)? innovation\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Drive engagement', 'multiple' => 18, 'replacement' => 'get people involved', 'patterns' => ['~\\bdriv(?:e|es|ing) engagement\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Harness the power of', 'multiple' => 17, 'replacement' => 'use', 'patterns' => ['~\\bharness(?:es|ed|ing)? the power of\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Navigate the complexities', 'multiple' => 16, 'replacement' => 'deal with, handle, figure out', 'patterns' => ['~\\bnavigat(?:e|es|ed|ing) the complexities\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Unlock the potential', 'multiple' => 15, 'replacement' => 'make the most of, improve', 'patterns' => ['~\\bunlock(?:s|ed|ing)? the potential\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Elevate your', 'multiple' => 14, 'replacement' => 'improve, boost', 'patterns' => ['~\\belevat(?:e|es|ed|ing) your\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Empower individuals', 'multiple' => 13, 'replacement' => 'help people', 'patterns' => ['~\\bempower(?:s|ed|ing)? individuals\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Resonate with audiences', 'multiple' => 12, 'replacement' => 'connect with people', 'patterns' => ['~\\bresonat(?:e|es|ed|ing) with audiences\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'A testament to', 'multiple' => 11, 'replacement' => 'proof of, shows that', 'patterns' => ['~\\b(?:a )?testament to\\b~iu']],
    ['group' => 'buzzword', 'phrase' => 'Shed light on', 'multiple' => 10, 'replacement' => 'explain, show, reveal', 'patterns' => ['~\\bshed(?:s|ding)? light on\\b~iu']],
];
