<?php

namespace Lanyard\Tests;

use Lanyard\Tests\Fixtures\Printer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** What an operator's terminal shows for text someone else chose (Lanyard\Console\PrintsStoredText). */
final class PrintsStoredTextTest extends TestCase
{
    /** @return iterable<string, array{string|null, string}> the stored text => what prints */
    public static function texts(): iterable
    {
        yield 'nothing' => [null, ''];
        yield 'plain text' => ['Payroll', 'Payroll'];
        yield 'invalid UTF-8' => ["Pay\xFF\xC3roll", 'Pay??roll'];
        yield 'an escape sequence' => ["a\e[2Jb", 'a\u{001B}[2Jb'];
        yield 'a C1 control (CSI)' => ["a\u{009B}2Jb", 'a\u{009B}2Jb'];
        yield 'a line break and a carriage return' => ["a\nb\rc", 'a\u{000A}b\u{000D}c'];
        yield 'line and paragraph separators' => ["a\u{2028}b\u{2029}c", 'a\u{2028}b\u{2029}c'];
        yield 'a right-to-left override' => ["a\u{202E}b", 'a\u{202E}b'];
        yield 'private use and unassigned' => ["a\u{E000}b\u{0378}c", 'a\u{E000}b\u{0378}c'];
        yield 'console markup' => ['<fg=red>red</> <3', '<fg=red>red</> <3'];
        yield 'a trailing backslash' => ['C:\\', 'C:\\'];
        yield 'a backslash before markup' => ['\\<fg=red>x</>', '\\<fg=red>x</>'];
    }

    #[DataProvider('texts')]
    public function test_it_prints_as_the_data_it_is(?string $stored, string $shown): void
    {
        $this->assertSame($shown, $this->shown(Printer::printable($stored)));
    }

    public function test_given_a_width_what_prints_is_cut_to_it_after_the_code_points_are_spelled_out(): void
    {
        $printed = $this->shown(Printer::printable(str_repeat("\e", 30), 20));

        $this->assertSame(20, mb_strwidth($printed));
        $this->assertSame('\u{001B}\u{001B}\u{…', $printed);
        $this->assertSame('<fg=red>…', $this->shown(Printer::printable('<fg=red>red</>', 9)), 'Markup is escaped after the cut, so the cut never leaves half an escape.');
        $this->assertSame('short', $this->shown(Printer::printable('short', 20)));
    }

    /** As the operator reads it: through the formatter every command's output goes through, with colours on. */
    private function shown(string $printable): string
    {
        return (new OutputFormatter(true))->format($printable) ?? '';
    }
}
