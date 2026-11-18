<?php

/*
 * Shared input validation (SPEC.md section 9.1).
 */

declare(strict_types=1);

namespace MedAsset;

/**
 * True when the text contains at least one character that is not
 * whitespace, including Unicode spaces (for example, the no-break
 * space U+00A0, the em space U+2003 and the ideographic space U+3000)
 * and invisible zero-width characters.
 *
 * Invalid UTF-8 is rejected.
 */
function has_meaningful_text(string $text): bool
{
    // \s: ASCII whitespace. \p{Z}: Unicode space, line and paragraph
    // separators. The listed code points are invisible characters
    // that are not classified as spaces (NEL, Mongolian vowel
    // separator, zero-width space/joiners, word joiner, BOM).
    $result = preg_match(
        '/[^\s\p{Z}\x{0085}\x{180E}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u',
        $text
    );

    return $result === 1;
}
