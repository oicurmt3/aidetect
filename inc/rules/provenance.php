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
        'summary' => 'The text contains zero-width, soft-hyphen, bidi-control, or other invisible characters. These can carry hidden provenance data or alter how the visible text copies, pastes, or sorts.',
        'advice' => 'Strip the invisible characters and re-check the visible wording. Normal prose should not contain them. Be aware that some emoji or script sequences legitimately use U+200D, so review before assuming a watermark.',
        'weight' => 10,
        'modes' => ['article', 'comment', 'summary'],
        'source' => 'remove-ai-watermarks › text identify › zero-width steganography',
        'examples' => ['U+200B zero-width space', 'U+FEFF byte-order mark', 'U+202E right-to-left override'],
        'patterns' => [
            '~[\x{200B}-\x{200D}\x{FEFF}\x{2060}\x{202A}-\x{202E}\x{2028}\x{2029}\x{00AD}\x{034F}]~u',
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
