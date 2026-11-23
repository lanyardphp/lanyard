<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Lanyard\Clients\Clients;
use Lanyard\Laravel\Tests\Fixtures\OwnFactors;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;
use Lanyard\Models\Client;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The levels the host declares (lanyard-laravel.levels), each stepped up to
 * on its own route, which comes back to the authorize request: discovery
 * lists only those, a level the host lacks is answered at the session's
 * level, a client's minimum level goes to its level's route as acr_values
 * does, and a level's missing route is named by its config key.
 */
final class StepUpTest extends TestCase
{
    use SignsIn;

    public function test_discovery_lists_aal1_alone_by_default(): void
    {
        $this->assertSame(['aal1'], $this->get(route('lanyard.discovery'))->json('acr_values_supported'));
    }

    /** Robert's answer 3: a voluntary acr_values the host can't reach gets the session's level, said in acr. */
    public function test_acr_values_for_a_level_the_host_lacks_are_answered_at_aal1(): void
    {
        $app = $this->registerApp('app');
        $this->signIn(User::fixture());

        $location = (string) $this->get($this->authorizeUrl($app).'&acr_values=aal2')->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('code=', $location);
    }

    public function test_an_aal2_request_goes_to_the_aal2_route_and_comes_back_at_aal2(): void
    {
        config(['lanyard-laravel.levels' => ['aal1' => 'password.confirm', 'aal2' => 'code.confirm']]);
        $app = $this->registerApp('app');
        $this->signIn(User::fixture());
        $authorize = $this->authorizeUrl($app).'&acr_values=aal2';

        $this->get($authorize)->assertRedirect(route('code.confirm'));
        $back = $this->post('/confirm-with-code', ['password' => 'password', 'code' => OwnFactors::CODE])->assertRedirectContains('acr_values=aal2');

        $this->assertStringContainsString('code=', (string) $this->get((string) $back->headers->get('Location'))->headers->get('Location'));
    }

    /** A client's minimum level, with nothing asked: the route of that level, the weakest declared one that meets it, and back through url.intended. */
    public function test_a_client_minimum_goes_to_its_levels_route_and_comes_back_at_that_level(): void
    {
        config(['lanyard-laravel.levels' => ['aal1' => 'password.confirm', 'aal2' => 'code.confirm']]);
        $app = $this->registerApp('app');
        app(Clients::class)->setMinimumAcr($app, 'aal2', null);
        $this->signIn(User::fixture());
        $authorize = $this->authorizeUrl($app);

        $this->get($authorize)->assertRedirect(route('code.confirm'));
        $back = $this->post('/confirm-with-code', ['password' => 'password', 'code' => OwnFactors::CODE])->assertRedirect(Request::create($authorize)->fullUrl());

        $this->assertSame('aal2', $this->acrOf($this->get((string) $back->headers->get('Location'))));
    }

    /**
     * Handoff 3, assumed choice 18: what the session proved meets a minimum
     * for the rest of the session. Keyring would ask again once aal2 idled
     * out (an hour); here only max_age and prompt=login do.
     */
    public function test_a_proof_that_met_a_client_minimum_meets_it_for_the_rest_of_the_session(): void
    {
        config(['lanyard-laravel.levels' => ['aal1' => 'password.confirm', 'aal2' => 'code.confirm']]);
        $app = $this->registerApp('app');
        app(Clients::class)->setMinimumAcr($app, 'aal2', null);
        $this->signIn(User::fixture());
        $this->get($this->authorizeUrl($app))->assertRedirect(route('code.confirm'));
        $this->post('/confirm-with-code', ['password' => 'password', 'code' => OwnFactors::CODE]);

        $this->travel(90)->minutes();

        $this->assertSame('aal2', $this->acrOf($this->get($this->authorizeUrl($app))));
        $this->get($this->authorizeUrl($app).'&max_age=3600')->assertRedirect(route('code.confirm'));
    }

    /** Every authorization asks for at least the weakest declared level, so a host that declares aal2 alone asks for a second factor before any app. */
    public function test_a_host_that_declares_aal2_alone_asks_for_the_second_factor_before_any_app(): void
    {
        config(['lanyard-laravel.levels' => ['aal2' => 'code.confirm']]);
        $app = $this->registerApp('app');
        $this->signIn(User::fixture());

        $this->get($this->authorizeUrl($app))->assertRedirect(route('code.confirm'));
        $back = $this->post('/confirm-with-code', ['password' => 'password', 'code' => OwnFactors::CODE]);

        $this->assertStringContainsString('code=', (string) $this->get((string) $back->headers->get('Location'))->headers->get('Location'));
    }

    public function test_after_a_remember_me_resume_max_age_asks_for_the_password(): void
    {
        $app = $this->registerApp('app');
        $remembered = $this->signIn(User::fixture(), remember: true)->getCookie($recaller = $this->app['auth']->guard('web')->getRecallerName());
        $this->assertNotNull($remembered);
        $this->inBrowser('the same one, later');
        $this->withCookie($recaller, (string) $remembered->getValue())->get('/dashboard')->assertOk();
        $authorize = $this->authorizeUrl($app).'&max_age=3600';

        $this->get($authorize)->assertRedirect(route('password.confirm'));
        $back = $this->post('/confirm-password', ['password' => 'password'])->assertRedirectContains('max_age=3600');

        $this->assertStringContainsString('code=', (string) $this->get((string) $back->headers->get('Location'))->headers->get('Location'));
    }

    /** The guard's user changed without a sign in: no step-up, which would land on nobody's session and ask again. */
    public function test_a_browser_whose_session_is_someone_elses_gets_login_required(): void
    {
        $app = $this->registerApp('app');
        $this->signIn(User::fixture('Ada'));
        Auth::guard('web')->setUser(User::fixture('Mallory'));

        $location = (string) $this->get($this->authorizeUrl($app))->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://app.example/callback?', $location);
        $this->assertStringContainsString('error=login_required', $location);
    }

    public function test_a_level_whose_route_doesnt_exist_is_named_by_its_config_key(): void
    {
        config(['lanyard-laravel.levels' => ['aal1' => 'password.confirm', 'aal2' => 'two-factor.confirm']]);
        $app = $this->registerApp('app');
        $this->signIn(User::fixture());
        $this->withoutExceptionHandling();

        $this->assertThrows(
            fn () => $this->get($this->authorizeUrl($app).'&acr_values=aal2'),
            LogicException::class,
            'lanyard-laravel.levels.aal2 in config/lanyard-laravel.php names the route that steps a signed-in person up to aal2, and your app has no route named "two-factor.confirm".',
        );
    }

    public function test_an_unknown_level_is_named_by_the_config_key(): void
    {
        config(['lanyard-laravel.levels' => ['aal1' => 'password.confirm', 'silver' => 'code.confirm']]);
        $this->withoutExceptionHandling();

        $this->assertThrows(
            fn () => $this->get(route('lanyard.discovery')),
            fn (Throwable $exception) => $exception instanceof LogicException
                && str_starts_with($exception->getMessage(), 'lanyard-laravel.levels in config/lanyard-laravel.php declares the levels your app can reach')
                && str_contains($exception->getMessage(), '(unknown: silver)'),
        );
    }

    /** @param  TestResponse<Response>  $response  an authorize request's answer with a code: the acr of the ID token it gets */
    private function acrOf(TestResponse $response): string
    {
        parse_str((string) parse_url((string) $response->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);
        $client = Client::query()->sole();

        $tokens = $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'] ?? $this->fail('The authorize request answers with a code.'),
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk();

        return $this->claim($tokens->json('id_token'), 'acr');
    }
}
