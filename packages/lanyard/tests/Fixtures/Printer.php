<?php

namespace Lanyard\Tests\Fixtures;

use Lanyard\Console\PrintsStoredText;

/** PrintsStoredText, open to the test. */
final class Printer
{
    use PrintsStoredText {
        printable as private stored;
    }

    public static function printable(?string $text, ?int $width = null): string
    {
        return self::stored($text, $width);
    }
}
