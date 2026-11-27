<?php

namespace Tests\Feature\Oidc;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * The starter's copies of Lanyard's pages (consent, no access, sign out,
 * error) look like its own pages: app.css's colours in both themes, the
 * theme from the system or the appearance cookie with no script, and the
 * webfonts the build downloaded, from this origin.
 */
class PageThemeTest extends OidcTestCase
{
    private const array TOKENS = ['ink', 'soft', 'muted-ink', 'ground', 'ground-2', 'paper', 'line', 'hairline', 'field-line', 'signal', 'link', 'off-ink'];

    public function test_the_pages_use_the_starters_colours_in_both_themes()
    {
        $style = $this->styleOf($this->signedIn()->get('/oauth/logout')->assertOk());

        $this->assertStringContainsString('@media (prefers-color-scheme: dark) { :root:not(.light) {', $style, 'The system’s dark theme, unless the cookie says light.');

        foreach ([[':root', ':root {'], ['.dark', ':root:not(.light) {'], ['.dark', ':root.dark {']] as [$theme, $selector]) {
            // The block that sets the colours: the font rules may have a :root of their own.
            $this->assertMatchesRegularExpression('/'.preg_quote($selector, '/').'([^}]*--ink:[^}]*)\}/', $style);
            preg_match('/'.preg_quote($selector, '/').'([^}]*--ink:[^}]*)\}/', $style, $block);
            $block = $block[1];

            foreach (self::TOKENS as $name) {
                $this->assertStringContainsString("--{$name}: {$this->token($theme, $name)};", $block, "{$selector} sets app.css’s {$theme} --{$name}.");
            }
        }
    }

    public function test_the_appearance_cookie_picks_the_theme_without_a_script()
    {
        foreach (['dark' => ' class="dark"', 'light' => ' class="light"', 'system' => '', 'purple' => ''] as $cookie => $class) {
            $page = (string) $this->signedIn()->withUnencryptedCookie('appearance', $cookie)->get('/oauth/logout')->assertOk()->getContent();

            $this->assertMatchesRegularExpression('/<html lang="en"'.preg_quote($class, '/').'\s*>/', $page, "appearance={$cookie}");
            $this->assertStringNotContainsString('<script', $page);
        }
    }

    public function test_the_pages_get_the_webfonts_from_this_origin()
    {
        $public = storage_path('framework/testing/page-theme-'.Str::random(8));
        $fontFace = '@font-face { font-family: "Geist"; src: url("/build/assets/geist-400.woff2") format("woff2"); }';
        File::ensureDirectoryExists("{$public}/build");
        File::put("{$public}/build/fonts-manifest.json", (string) json_encode(['version' => 1, 'style' => ['inline' => $fontFace], 'families' => ['geist' => []], 'preloads' => []]));
        $this->app->usePublicPath($public);

        try {
            $response = $this->signedIn()->get('/oauth/logout')->assertOk();
        } finally {
            File::deleteDirectory($public);
        }

        $this->assertStringContainsString($fontFace, $this->styleOf($response), 'The @font-face rules are in the stylesheet the policy names by its hash.');
        $this->assertStringContainsString("font-src 'self';", (string) $response->getContent());
    }

    private function styleOf(TestResponse $response): string
    {
        preg_match('#<style>(.*?)</style>#s', (string) $response->getContent(), $style);
        $this->assertArrayHasKey(1, $style, 'The page has its stylesheet.');

        return $style[1];
    }

    /** The hex value app.css sets for the token in that theme's block, as TokenContrastTest reads it. */
    private function token(string $theme, string $name): string
    {
        $css = (string) file_get_contents(base_path('resources/css/app.css'));
        preg_match('/^'.preg_quote($theme, '/').' \{$(.*?)^\}$/ms', $css, $block);
        preg_match('/(?<![\w-])--'.preg_quote($name, '/').':\s*(#[0-9A-Fa-f]{6});/', $block[1] ?? '', $value);
        $this->assertArrayHasKey(1, $value, "app.css’s {$theme} sets no hex --{$name}.");

        return strtolower($value[1]);
    }
}
