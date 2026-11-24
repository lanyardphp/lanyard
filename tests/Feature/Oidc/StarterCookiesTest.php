<?php

namespace Tests\Feature\Oidc;

use App\Http\Middleware\HandleAppearance;

/**
 * The starter's session cookie is Secure and host-only (__Host-) outside
 * local development (OWASP ASVS 5.0 V3.3.1), and the one cookie its pages'
 * script reads unencrypted only ever goes on as one of its three values.
 */
class StarterCookiesTest extends OidcTestCase
{
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $this->setEnv($name, $value);
        }

        parent::tearDown();
    }

    public function test_the_session_cookie_is_secure_and_host_only_outside_local_development()
    {
        foreach (['production', 'staging', 'testing', 'conformance'] as $env) {
            $session = $this->sessionConfig(['APP_ENV' => $env]);

            $this->assertTrue($session['secure'], $env);
            $this->assertSame('__Host-keyring-example-session', $session['cookie'], $env);
        }

        foreach (['local', 'e2e'] as $env) {
            $session = $this->sessionConfig(['APP_ENV' => $env]);

            $this->assertFalse($session['secure'], "{$env} is served over plain http.");
            $this->assertSame('keyring-example-session', $session['cookie'], $env);
        }
    }

    public function test_the_prefix_goes_only_where_a_browser_would_take_it()
    {
        $this->assertSame('keyring-example-session', $this->sessionConfig(['APP_ENV' => 'production', 'SESSION_DOMAIN' => '.example.com'])['cookie'], 'A cookie for a domain is not host-only.');
        $this->assertSame('keyring-example-session', $this->sessionConfig(['APP_ENV' => 'production', 'SESSION_PATH' => '/idp'])['cookie'], 'A host-only cookie is for every path.');
        $this->assertSame('keyring-example-session', $this->sessionConfig(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'false'])['cookie'], 'A host-only cookie is Secure.');
        $this->assertSame('__Host-keyring-example-session', $this->sessionConfig(['APP_ENV' => 'local', 'SESSION_SECURE_COOKIE' => 'true'])['cookie'], 'Local development over https may have it.');
        $this->assertTrue($this->sessionConfig(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => ''])['secure'], 'Left empty, it is unset.');
        $this->assertSame('__Host-keyring-example-session', $this->sessionConfig(['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => ''])['cookie']);
        $this->assertSame('my_session', $this->sessionConfig(['APP_ENV' => 'production', 'SESSION_COOKIE' => 'my_session'])['cookie'], 'A name of the host\'s own stays.');
    }

    public function test_the_appearance_cookie_goes_on_only_as_one_of_its_values()
    {
        foreach (['light', 'dark', 'system'] as $appearance) {
            $this->withUnencryptedCookie('appearance', $appearance)->get('/login')
                ->assertOk()->assertSee("const appearance = '{$appearance}';", escape: false);
        }

        $this->assertSame(['light', 'dark', 'system'], HandleAppearance::APPEARANCES);

        foreach (["dark';alert(1)//", '</script><script>alert(1)</script>', 'Dark'] as $forged) {
            $page = $this->withUnencryptedCookie('appearance', $forged)->get('/login')->assertOk()->getContent();

            $this->assertStringContainsString("const appearance = 'system';", $page, $forged);
            $this->assertStringNotContainsString('alert(1)', $page, $forged);
        }
    }

    /**
     * config/session.php as it reads with these environment variables, and
     * no session variable of the test run's own.
     *
     * @param  array<string, string>  $env
     * @return array<string, mixed>
     */
    private function sessionConfig(array $env): array
    {
        $env = ['APP_NAME' => 'Keyring Example', 'SESSION_COOKIE' => null, 'SESSION_SECURE_COOKIE' => null, 'SESSION_DOMAIN' => null, 'SESSION_PATH' => null, ...$env];

        foreach ($env as $name => $value) {
            if (! array_key_exists($name, $this->saved)) {
                $this->saved[$name] = getenv($name) === false ? null : getenv($name);
            }
            $this->setEnv($name, $value);
        }

        return require base_path('config/session.php');
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
    }
}
