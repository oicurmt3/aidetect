<?php
declare(strict_types=1);

/**
 * Provenance and watermark rules for pasted text.
 *
 * These port the text-identify signals from wiltodelta/remove-ai-watermarks
 * into plain PHP: hidden zero-width steganography, Unicode Tag characters,
 * VSRMark sequences, and C2PA text/HTML wrappers.
 */

return [
    [
        'id' => 'zero_width_steg',
        'category' => 'provenance',
        'title' => 'Zero-width or invisible characters embedded in the text',
        'summary' => 'The text contains zero-width, bidi-control, or other invisible characters. These can carry hidden provenance data or alter how the visible text copies, pastes, or sorts.',
        'advice' => 'Strip the invisible characters and re-check the visible wording. Normal prose should not contain them. Joiners used by emoji and joined scripts are ignored.',
        'weight' => 10,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'remove-ai-watermarks › text identify › zero-width steganography',
        'examples' => ['U+200B zero-width space', 'U+FEFF byte-order mark', 'U+202E right-to-left override'],
        'patterns' => [
            // Not flagged, because each has an ordinary cause: a byte-order mark
            // at the very start (saved files), soft hyphens (web and PDF
            // copies), and joiners inside emoji or joined scripts.
            '~[\x{200B}\x{2060}\x{202A}-\x{202E}\x{2028}\x{2029}\x{034F}]|(?<!\A)\x{FEFF}~u',
            '~(?<=[A-Za-z])[\x{200C}\x{200D}](?=[A-Za-z])~u',
        ],
    ],
    [
        'id' => 'reserved_ignorable',
        'category' => 'provenance',
        'title' => 'Reserved default-ignorable characters present',
        'summary' => 'The text contains reserved Default_Ignorable code points (U+2065, U+FFF0–U+FFF8, U+E0080–U+E00FF, or U+E01F0–U+E0FFF). These are invisible format/metadata characters, not prose.',
        'advice' => 'Remove the reserved characters. Ordinary text does not need them.',
        'weight' => 8,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'watermarks-remover › Layer A › reserved Default_Ignorable',
        'examples' => ['U+2065', 'U+FFF0–U+FFF8', 'U+E0080–U+E00FF'],
        'patterns' => [
            '~[\x{2065}\x{FFF0}-\x{FFF8}\x{E0080}-\x{E00FF}\x{E01F0}-\x{E0FFF}]~u',
        ],
    ],
    [
        'id' => 'noncharacter',
        'category' => 'provenance',
        'title' => 'Unicode noncharacters present',
        'summary' => 'The text contains Unicode noncharacters (U+FDD0–U+FDEF, U+FFFE, or U+FFFF). Noncharacters are reserved and should never appear in ordinary prose.',
        'advice' => 'Remove the noncharacters and re-read the visible text.',
        'weight' => 8,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'watermarks-remover › Layer A › noncharacters',
        'examples' => ['U+FDD0', 'U+FFFE', 'U+FFFF'],
        'patterns' => [
            '~[\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}]~u',
        ],
    ],
    [
        'id' => 'blank_carrier',
        'category' => 'provenance',
        'title' => 'Blank-rendering carrier characters present',
        'summary' => 'The text contains blank-rendering carriers (U+180F, U+3164, or U+FFA0) that display like whitespace but are not ordinary spaces.',
        'advice' => 'Replace them with an ordinary space, or remove them, as the layout requires.',
        'weight' => 6,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'watermarks-remover › Layer A › blank-rendering carriers',
        'examples' => ['U+180F MONGOLIAN FREE VARIATION SELECTOR', 'U+3164 HANGUL FILLER', 'U+FFA0 HALFWIDTH HANGUL FILLER'],
        'patterns' => [
            '~[\x{180F}\x{3164}\x{FFA0}]~u',
        ],
    ],
    [
        'id' => 'unicode_tags',
        'category' => 'provenance',
        'title' => 'Unicode Tag characters present',
        'summary' => 'The text contains Unicode Tag block characters (U+E0000–U+E007F). These are invisible metadata characters, not ordinary prose, and can be used to embed identifiers invisibly.',
        'advice' => 'Remove the Tag characters. If the text needs a visible identifier, use ordinary text instead.',
        'weight' => 8,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'remove-ai-watermarks › text identify › Unicode Tags',
        'examples' => ['U+E0001 LANGUAGE TAG', 'U+E0020–U+E007E tag payload characters'],
        'patterns' => [
            '~[\x{E0000}-\x{E007F}]~u',
        ],
    ],
    [
        'id' => 'vsrmark',
        'category' => 'provenance',
        'title' => 'VSRMark watermark sequence detected',
        'summary' => 'The text contains a VSRMark identifier (for example "VSR1" or the com.cognitive-proof.vsrmark.1 label). VSRMark is a text watermark that hides its payload in interleaved variation selectors.',
        'advice' => 'Remove the VSR1 marker and any adjacent variation selectors. This is provenance metadata, not part of the article text.',
        'weight' => 10,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'remove-ai-watermarks › text identify › VSRMark',
        'examples' => ['VSR1', 'com.cognitive-proof.vsrmark.1'],
        'patterns' => [
            '~VSR1~',
            '~com\.cognitive-proof\.vsrmark\.1~i',
            '~VSR1[\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]+~u',
        ],
    ],
    [
        'id' => 'c2pa_wrapper',
        'category' => 'provenance',
        'title' => 'C2PA text or HTML wrapper present',
        'summary' => 'The text contains a C2PA provenance wrapper: a C2PATXT marker, a "-----BEGIN C2PA MANIFEST-----" ASCII block, or an HTML script/link carrying a C2PA manifest.',
        'advice' => 'Remove the wrapper. It is provenance metadata, not article content.',
        'weight' => 8,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'remove-ai-watermarks › text identify › C2PA text/HTML wrappers',
        'examples' => ['C2PATXT', '-----BEGIN C2PA MANIFEST-----', '<script type="application/c2pa">'],
        'patterns' => [
            '~C2PATXT~i',
            '~-----BEGIN C2PA MANIFEST-----~i',
            '~<script[^>]*application/c2pa~i',
            '~<link[^>]*c2pa-manifest~i',
        ],
    ],
];
