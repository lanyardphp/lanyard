<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Keyboard focus shows (WCAG 2.4.7). In Tailwind v4, outline-none and
 * outline-hidden set --tw-outline-style to none, and an outline width such
 * as focus-visible:outline-2 takes its style from that variable, so an
 * element with both shows no outline when focused.
 */
class KeyboardFocusTest extends TestCase
{
    public function test_no_class_list_hides_the_outline_it_shows_on_focus()
    {
        $hidden = [];
        $root = dirname(__DIR__, 2);

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/resources/js", FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! in_array($file->getExtension(), ['ts', 'tsx'], true)) {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            // ponytail: one string literal at a time, so a pair split across cn()'s arguments
            // passes; parse the class lists if one turns up.
            preg_match_all('/"[^"\n]*"|\'[^\'\n]*\'|`[^`]*`/', $code, $literals, PREG_OFFSET_CAPTURE);

            foreach ($literals[0] as [$literal, $offset]) {
                $classes = preg_split('/\s+/', trim($literal, '"\'`')) ?: [];

                if (array_intersect(['outline-none', 'outline-hidden'], $classes)
                    && preg_grep('/:outline(-\d+|-\[[^\]]+\])?$/', $classes)
                    && ! preg_grep('/:outline-(solid|dashed|dotted|double)$/', $classes)) {
                    $hidden[] = substr($file->getPathname(), strlen($root) + 1).':'.(substr_count($code, "\n", 0, $offset) + 1);
                }
            }
        }

        sort($hidden);

        $this->assertSame([], $hidden, 'outline-none or outline-hidden beside an outline width: drop it (the browser shows no outline without :focus-visible).');
    }
}
