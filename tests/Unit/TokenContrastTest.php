<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * The theme's colours meet WCAG 2.2 AA in both themes: text at 4.5:1 on
 * every surface it sits on (1.4.3) and field borders at 3:1 against the
 * field and what's around it (1.4.11). Reads the hex tokens that
 * resources/css/app.css sets on :root and .dark.
 */
class TokenContrastTest extends TestCase
{
    private const array SURFACES = ['paper', 'ground', 'ground-2'];

    /** @return iterable<string, array{string, string, string, float}> */
    public static function pairs(): iterable
    {
        foreach ([':root', '.dark'] as $theme) {
            foreach (['ink', 'soft', 'muted-ink', 'link'] as $text) {
                foreach (self::SURFACES as $surface) {
                    yield "{$theme} {$text} on {$surface}" => [$theme, $text, $surface, 4.5];
                }
            }

            // Only ever on paper: the letters' discs and signed-out names.
            yield "{$theme} off-ink on paper" => [$theme, 'off-ink', 'paper', 4.5];

            foreach (self::SURFACES as $surface) {
                yield "{$theme} field-line on {$surface}" => [$theme, 'field-line', $surface, 3.0];
            }
        }
    }

    #[DataProvider('pairs')]
    public function test_each_colour_is_readable_on_what_it_sits_on(string $theme, string $foreground, string $background, float $minimum)
    {
        $ratio = $this->contrast($this->token($theme, $foreground), $this->token($theme, $background));

        $this->assertGreaterThanOrEqual($minimum, $ratio, sprintf('--%s on --%s in %s is %.2f:1.', $foreground, $background, $theme, $ratio));
    }

    /** An "on" status tag: link-blue text on the wash, which the tag lays over paper (ui/badge.tsx). */
    #[TestWith([':root'])]
    #[TestWith(['.dark'])]
    public function test_an_on_tag_keeps_its_text_readable(string $theme)
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');
        preg_match('/^'.preg_quote($theme, '/').' \{$(.*?)^\}$/ms', $css, $block);
        preg_match('/(?<![\w-])--wash:\s*rgba\((\d+),\s*(\d+),\s*(\d+),\s*([\d.]+)\);/', $block[1] ?? '', $wash);

        $this->assertCount(5, $wash, "{$theme} sets no rgba --wash.");

        $alpha = (float) $wash[4];
        $paper = array_map(hexdec(...), str_split(substr($this->token($theme, 'paper'), 1), 2));
        $blend = '#'.implode('', array_map(
            fn (string $colour, int|float $under): string => sprintf('%02x', (int) round($alpha * (int) $colour + (1 - $alpha) * $under)),
            [$wash[1], $wash[2], $wash[3]],
            $paper,
        ));

        $ratio = $this->contrast($this->token($theme, 'link'), $blend);

        $this->assertGreaterThanOrEqual(4.5, $ratio, sprintf('--link on --wash over --paper in %s is %.2f:1.', $theme, $ratio));
    }

    private function token(string $theme, string $name): string
    {
        $css = (string) file_get_contents(dirname(__DIR__, 2).'/resources/css/app.css');

        $this->assertMatchesRegularExpression('/^'.preg_quote($theme, '/').' \{$/m', $css, "app.css has no {$theme} block.");
        preg_match('/^'.preg_quote($theme, '/').' \{$(.*?)^\}$/ms', $css, $block);
        preg_match('/(?<![\w-])--'.preg_quote($name, '/').':\s*(#[0-9A-Fa-f]{6});/', $block[1] ?? '', $value);

        $this->assertArrayHasKey(1, $value, "{$theme} sets no hex --{$name}.");

        return $value[1];
    }

    private function contrast(string $a, string $b): float
    {
        [$light, $dark] = [max($this->luminance($a), $this->luminance($b)), min($this->luminance($a), $this->luminance($b))];

        return ($light + 0.05) / ($dark + 0.05);
    }

    private function luminance(string $hex): float
    {
        $channel = function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };

        [$r, $g, $b] = array_map($channel, str_split(substr($hex, 1), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
