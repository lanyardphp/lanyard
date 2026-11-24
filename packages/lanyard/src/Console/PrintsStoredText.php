<?php

namespace Lanyard\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Text someone other than the operator chose (a person's reason or user ID,
 * a client's or metadata document's name, a receiver's error, a refusal
 * that names one), printed as it reads in an operator's terminal.
 */
trait PrintsStoredText
{
    /**
     * Console markup ("<fg=red>") escaped, and each character that isn't
     * plainly visible (a control or formatting character such as an escape
     * sequence, a line break or a right-to-left override, a line or
     * paragraph separator, a private-use or unassigned code point) shown as
     * its code point, so it prints on one line as the data it is. Given a
     * width, what would print is cut to it. Whatever let it be stored, a row
     * is printed safely.
     */
    private static function printable(?string $text, ?int $width = null): string
    {
        $visible = (string) preg_replace_callback('/[\p{C}\p{Zl}\p{Zp}]/u', fn (array $character) => sprintf('\u{%04X}', mb_ord($character[0])), mb_scrub((string) $text, 'UTF-8'));

        if ($width !== null) {
            $visible = mb_strimwidth($visible, 0, $width, '…');
        }

        return OutputFormatter::escape($visible);
    }
}
