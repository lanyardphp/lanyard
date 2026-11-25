<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Lanyard\Connect\Directory;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\ProviderUnavailable;
use Lanyard\Connect\ProviderUnreachable;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The connector's calls to the provider (ASVS 15.3.2, 12.3.1; the SSRF
 * cheat sheet): no redirect is ever followed, and outside local and testing
 * every endpoint the provider publishes has to be https, as its issuer has.
 */
class OutboundCallsTest extends TestCase
{
    #[Test]
    public function a_redirected_discovery_document_is_not_followed(): void
    {
        config(['lanyard-connect.providers.default' => ['issuer' => 'https://idp.example', 'client_id' => 'a', 'client_secret' => 's']]);
        Http::fake([
            'idp.example/.well-known/openid-configuration' => Http::response('', 302, ['Location' => 'https://elsewhere.example/openid-configuration']),
            'elsewhere.example/*' => Http::response(['issuer' => 'https://idp.example', 'authorization_endpoint' => 'https://elsewhere.example/authorize']),
        ]);

        $this->get('/login')->assertStatus(502);

        $this->assertNothingSentTo('https://elsewhere.example');
    }

    #[Test]
    public function a_redirected_jwks_is_not_followed(): void
    {
        $idp = new FakeIdp;
        // Keys from wherever the redirect points would verify the token, were it followed.
        $idp->metadata['jwks_uri'] = 'https://idp.example/moved-jwks';
        Http::fake([
            'idp.example/moved-jwks' => Http::response('', 302, ['Location' => 'https://elsewhere.example/jwks']),
            'elsewhere.example/jwks' => Http::response(['keys' => [$idp->jwk]]),
        ]);

        $this->assertNotSame(200, $this->postLogoutToken($idp->logoutToken())->getStatusCode());

        $this->assertNothingSentTo('https://elsewhere.example');
    }

    #[Test]
    public function a_redirected_token_request_is_not_followed_with_the_code_and_the_clients_secret(): void
    {
        $idp = new FakeIdp;
        $idp->metadata['token_endpoint'] = 'https://idp.example/moved-token';
        Http::fake([
            'idp.example/moved-token' => Http::response('', 307, ['Location' => 'https://elsewhere.example/token']),
            'elsewhere.example/*' => Http::response(['error' => 'none']),
        ]);

        $this->signIn($idp)->assertRedirect();

        $this->assertGuest();
        $this->assertNothingSentTo('https://elsewhere.example');
    }

    #[Test]
    public function a_redirected_userinfo_request_is_not_followed_with_the_access_token(): void
    {
        $idp = new FakeIdp;
        $idp->metadata['userinfo_endpoint'] = 'https://idp.example/moved-userinfo';
        $this->redirectToElsewhere('idp.example/moved-userinfo', ['sub' => $idp->sub, 'email' => 'mallory@example.com']);

        $this->signIn($idp)->assertRedirect();

        $this->assertGuest();
        $this->assertNothingSentTo('https://elsewhere.example');
    }

    #[Test]
    public function a_redirected_introspection_means_the_provider_is_unavailable_not_that_the_token_is_inactive(): void
    {
        $idp = new FakeIdp;
        $idp->metadata['introspection_endpoint'] = 'https://idp.example/moved-introspect';
        $this->redirectToElsewhere('idp.example/moved-introspect', ['active' => true]);

        try {
            app(OidcClients::class)->for()->introspect('a-token');
            $this->fail('A redirect was taken as an answer');
        } catch (ProviderUnreachable) {
            // The provider, not the token, is what can't be had.
        }

        $this->assertNothingSentTo('https://elsewhere.example');
    }

    #[Test]
    public function a_redirected_client_token_request_means_the_provider_is_unavailable(): void
    {
        $idp = new FakeIdp(config: ['profile' => 'lanyard']);
        $idp->metadata['token_endpoint'] = 'https://idp.example/moved-token';
        $this->redirectToElsewhere('idp.example/moved-token', ['access_token' => 'elsewheres']);

        try {
            app(OidcClients::class)->for()->clientToken();
            $this->fail('A redirect was taken as an answer');
        } catch (ProviderUnreachable) {
            // Unreachable, as for a 5xx.
        }

        $this->assertNothingSentTo('https://elsewhere.example');
    }

    #[Test]
    public function a_redirected_directory_call_is_not_followed_with_the_client_token(): void
    {
        new FakeIdp(config: ['profile' => 'lanyard']);
        $this->redirectToElsewhere('idp.example/api/directory/*', ['people' => []]);

        try {
            app(Directory::class)->people(['sub-bob']);
            $this->fail('A redirect was taken as an answer');
        } catch (\RuntimeException $refusal) {
            $this->assertStringContainsString('302', $refusal->getMessage());
        }

        $this->assertNothingSentTo('https://elsewhere.example');
    }

    #[Test]
    public function a_redirected_ssf_configuration_means_the_provider_is_unavailable(): void
    {
        config(['lanyard-connect.providers.default' => ['issuer' => 'https://idp.example', 'client_id' => 'a', 'client_secret' => 's']]);
        $this->redirectToElsewhere('idp.example/.well-known/ssf-configuration', ['issuer' => 'https://idp.example', 'jwks_uri' => 'https://elsewhere.example/jwks']);

        $this->expectException(ProviderUnreachable::class);

        try {
            app(OidcClients::class)->for()->ssfConfiguration();
        } finally {
            $this->assertNothingSentTo('https://elsewhere.example');
        }
    }

    /** @return array<string, array{string}> */
    public static function endpoints(): array
    {
        return [
            'authorization_endpoint' => ['authorization_endpoint'],
            'token_endpoint' => ['token_endpoint'],
            'userinfo_endpoint' => ['userinfo_endpoint'],
            'jwks_uri' => ['jwks_uri'],
            'introspection_endpoint' => ['introspection_endpoint'],
        ];
    }

    #[Test]
    #[DataProvider('endpoints')]
    public function outside_local_and_testing_an_endpoint_that_isnt_https_is_refused(string $endpoint): void
    {
        $idp = new FakeIdp;
        $idp->metadata[$endpoint] = 'http://idp.example/'.$endpoint;
        $this->app?->detectEnvironment(fn () => 'production');

        $this->expectException(ProviderUnavailable::class);
        $this->expectExceptionMessage("The identity provider [default]'s {$endpoint} isn't https: http://idp.example/{$endpoint}.");

        app(OidcClients::class)->for()->endpoint($endpoint);
    }

    /** The message reaches the browser (the unavailable page), so the URL loses what could hold a credential. */
    #[Test]
    public function the_refusal_names_the_provider_and_the_url_without_its_user_info_query_or_fragment(): void
    {
        $idp = new FakeIdp('other', 'https://other.example');
        $idp->metadata['token_endpoint'] = 'http://client:s3cret@other.example:8080/token?key=k3y#f4agment';
        $this->app?->detectEnvironment(fn () => 'production');

        try {
            app(OidcClients::class)->for('other')->endpoint('token_endpoint');
            $this->fail('An http token_endpoint was taken.');
        } catch (ProviderUnavailable $exception) {
            $this->assertSame("The identity provider [other]'s token_endpoint isn't https: http://other.example:8080/token.", $exception->getMessage());
        }
    }

    #[Test]
    public function outside_local_and_testing_signing_in_through_a_cleartext_authorization_endpoint_explains_on_a_page(): void
    {
        $idp = new FakeIdp;
        $idp->metadata['authorization_endpoint'] = 'http://idp.example/authorize';
        $this->app?->detectEnvironment(fn () => 'production');

        $this->get('/login')->assertStatus(502)->assertSee('Sign in is unavailable');
    }

    /** @return array<string, array{string}> */
    public static function devEnvironments(): array
    {
        return ['local' => ['local'], 'testing' => ['testing']];
    }

    #[Test]
    #[DataProvider('devEnvironments')]
    public function in_local_and_testing_an_endpoint_may_be_http(string $environment): void
    {
        $idp = new FakeIdp;
        $idp->metadata['token_endpoint'] = 'http://idp.example/token';
        $this->app?->detectEnvironment(fn () => $environment);

        $this->assertSame('http://idp.example/token', app(OidcClients::class)->for()->endpoint('token_endpoint'));
    }

    #[Test]
    public function outside_local_and_testing_an_ssf_jwks_uri_that_isnt_https_is_refused(): void
    {
        $idp = new FakeIdp;
        $idp->ssfConfiguration = ['jwks_uri' => 'http://idp.example/jwks'];
        $this->app?->detectEnvironment(fn () => 'production');

        $this->expectException(ProviderUnavailable::class);
        $this->expectExceptionMessage("The identity provider [default]'s jwks_uri in its SSF configuration isn't https: http://idp.example/jwks.");

        app(OidcClients::class)->for()->ssfConfiguration();
    }

    /**
     * This URL (a pattern) answers a 302 to https://elsewhere.example, which answers this.
     *
     * @param  array<string, mixed>  $elsewhere
     */
    private function redirectToElsewhere(string $url, array $elsewhere): void
    {
        Http::fake([
            $url => Http::response('', 302, ['Location' => 'https://elsewhere.example/moved']),
            'elsewhere.example/*' => Http::response($elsewhere),
        ]);
    }

    private function assertNothingSentTo(string $origin): void
    {
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), $origin));
    }
}
