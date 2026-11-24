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
     * Console markup ("<fg=red>") escaped, and each control or formatting
     * character (an escape sequence, a line break, a right-to-left override)
     * shown as its code point, so it prints on one line as the data it is.
     * Whatever let it be stored, a row is printed safely.
     */
    private static function printable(?string $text): string
    {
        $visible = preg_replace_callback('/[\p{Cc}\p{Cf}]/u', fn (array $character) => sprintf('\u{%04X}', mb_ord($character[0])), mb_scrub((string) $text, 'UTF-8'));

        return OutputFormatter::escape((string) $visible);
    }
}
