<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;

/** A sign in the provider starts (OIDC Core section 4), from its app launcher, say. */
class InitiateLoginTest extends TestCase
{
    #[Test]
    public function a_link_from_the_provider_signs_in_with_it_and_lands_on_the_target(): void
    {
        $idp = new FakeIdp;

        $query = $this->authorizeQuery($this->initiate(['iss' => $idp->issuer, 'target_link_uri' => url('/private?tab=1')]));
        $this->assertArrayNotHasKey('login_hint', $query);
        $this->answer($idp, $query)->assertRedirect(url('/private?tab=1'));
        $this->assertAuthenticated();

        auth()->logout();
        $this->answer($idp, $this->authorizeQuery($this->initiate(['iss' => $idp->issuer])))->assertRedirect(url('/'));
        $this->assertAuthenticated();
    }

    #[Test]
    public function it_sends_a_login_hint_on_to_the_provider(): void
    {
        $idp = new FakeIdp;

        $this->assertSame('alice@example.com', $this->authorizeQuery($this->initiate(['iss' => $idp->issuer, 'login_hint' => 'alice@example.com']))['login_hint']);
        $this->assertSame('0', $this->authorizeQuery($this->initiate(['iss' => $idp->issuer, 'login_hint' => '0']))['login_hint']);
        $this->assertArrayNotHasKey('login_hint', $this->authorizeQuery($this->initiate(['iss' => $idp->issuer, 'login_hint' => ''])));
    }

    #[Test]
    public function a_post_is_sent_on_as_the_get_with_the_same_parameters_without_a_session(): void
    {
        $idp = new FakeIdp;
        $parameters = ['iss' => $idp->issuer, 'target_link_uri' => url('/private'), 'login_hint' => 'alice@example.com'];

        $response = $this->withHeaders(['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'navigate'])->post('/auth/initiate-login', $parameters);

        $response->assertStatus(303)->assertRedirect(route('oidc.initiate-login', $parameters));
        $this->assertSame([], $response->headers->getCookies(), 'No session cookie to replace the browser\'s.');
        $router = app(Router::class);
        $this->assertSame([], $router->gatherRouteMiddleware($router->getRoutes()->match(Request::create('/auth/initiate-login', 'POST'))), 'No session and no CSRF check.');
        $this->assertSame(['web'], $router->getRoutes()->getByName('oidc.initiate-login')?->middleware());

        $this->answer($idp, $this->authorizeQuery($this->get((string) $response->headers->get('Location'))))->assertRedirect(url('/private'));
        $this->assertAuthenticated();
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function a_second_providers_issuer_starts_that_providers_sign_in(): void
    {
        new FakeIdp;
        $other = new FakeIdp('other', 'https://other.example');

        $this->answer($other, $this->authorizeQuery($this->initiate(['iss' => $other->issuer]), $other->issuer))->assertRedirect(url('/'));

        $this->assertAuthenticated();
        $this->assertSame('other', session('oidc.provider'));
    }

    #[Test]
    #[DataProvider('otherIssuers')]
    public function it_refuses_an_issuer_that_is_not_exactly_a_providers(mixed $iss): void
    {
        $idp = new FakeIdp;
        $refusal = 'Sign in failed: the link came from an identity provider this app does not use.';

        $this->initiate(['iss' => $iss, 'target_link_uri' => url('/private')])->assertRedirect(url('/'))->assertSessionHas('error', $refusal);
        $this->assertGuest();
        $this->assertSame([], session('oidc.flows', []));

        $this->signIn($idp);
        $this->initiate(['iss' => $iss, 'target_link_uri' => url('/private')])->assertRedirect(url('/'))->assertSessionHas('error', $refusal);
    }

    /** @return array<string, array{mixed}> */
    public static function otherIssuers(): array
    {
        return [
            'another issuer' => ['https://evil.example'],
            'a longer host' => ['https://idp.example.evil'],
            'a trailing slash' => ['https://idp.example/'],
            'another case' => ['https://IDP.example'],
            'another scheme' => ['http://idp.example'],
            'none' => [null],
            'empty' => [''],
            'a list' => [['https://idp.example']],
        ];
    }

    #[Test]
    public function someone_signed_in_here_goes_straight_to_the_target(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp);

        $this->initiate(['iss' => $idp->issuer, 'target_link_uri' => url('/private')])->assertRedirect(url('/private'));
        $this->initiate(['iss' => $idp->issuer])->assertRedirect(url('/'));

        $this->assertSame([], session('oidc.flows', []), 'No new sign in started.');
        $this->assertAuthenticated();
    }

    #[Test]
    #[DataProvider('targetsOffThisApp')]
    public function a_target_off_this_app_lands_at_home_instead(string $target): void
    {
        $idp = new FakeIdp;

        $this->answer($idp, $this->authorizeQuery($this->initiate(['iss' => $idp->issuer, 'target_link_uri' => $target])))->assertRedirect(url('/'));
        $this->assertAuthenticated();

        $this->initiate(['iss' => $idp->issuer, 'target_link_uri' => $target])->assertRedirect(url('/'));
    }

    /** @return array<string, array{string}> */
    public static function targetsOffThisApp(): array
    {
        return [
            'another site' => ['https://evil.example/private'],
            'protocol-relative' => ['//evil.example/private'],
            'another scheme' => ['https://localhost/private'],
            'a longer host' => ['http://localhost.evil.example/private'],
            'credentials before another host' => ['http://localhost@evil.example/private'],
            'another port' => ['http://localhost:8080/private'],
            'a script' => ['javascript:alert(1)'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return TestResponse<Response>
     */
    private function initiate(array $parameters): TestResponse
    {
        return $this->get('/auth/initiate-login?'.http_build_query($parameters));
    }
}
