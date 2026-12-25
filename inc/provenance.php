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
    return '~[\x{200B}-\x{200D}\x{FEFF}\x{2060}\x{202A}-\x{202E}\x{2028}\x{2029}\x{00AD}\x{034F}\x{E0000}-\x{E007F}]~u';
}

function clean_provenance_text(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $cleaned = preg_replace(provenance_hidden_pattern(), '', $text);
    return is_string($cleaned) ? $cleaned : $text;
}
