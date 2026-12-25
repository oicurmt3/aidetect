<?php
declare(strict_types=1);

/**
 * Text-provenance cleanup helpers.
 *
 * These remove the invisible characters that the provenance rules flag, without
 * touching visible text. Visible C2PA/VSRMark wrappers are reported by the
 * rules but are left for the reader to review because they are part of the
 * visible wording.
 */

function provenance_hidden_pattern(): string
{
    // Layer A catalog from watermarks-remover. Script joiners (U+200C/U+200D)
    // and emoji variation selectors are deliberately preserved so legitimate
    // joined-script and emoji text is not damaged.
    return '~[\x{200B}\x{FEFF}\x{2060}\x{202A}-\x{202E}\x{2028}\x{2029}\x{00AD}\x{034F}\x{2065}\x{FFF0}-\x{FFF8}\x{E0000}-\x{E007F}\x{E0080}-\x{E00FF}\x{E01F0}-\x{E0FFF}\x{FDD0}-\x{FDEF}\x{FFFE}\x{FFFF}\x{180F}\x{3164}\x{FFA0}]~u';
}

function clean_provenance_text(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    // Joiners between two Latin letters have no typographic job.
    $cleaned = preg_replace([provenance_hidden_pattern(), '~(?<=[A-Za-z])[\x{200C}\x{200D}](?=[A-Za-z])~u'], '', $text);
    return is_string($cleaned) ? $cleaned : $text;
}
