<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Keyring\Contracts\SessionRegistry;
use Lanyard\Agents\YourAgents;
use Lanyard\Consent\Consents;
use Lanyard\Models\Client;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Signing\Tokens;
use Lanyard\Subjects\Subjects;

/**
 * Single logout: whenever a Keyring session ends, every client that had a
 * token in it gets a back-channel logout token. RP-initiated logout ends
 * the session through Keyring.
 */
class LogoutTest extends OidcTestCase
{
    private Client $other;

    /** @var array<string, string> ID tokens by client ID */
    private array $idTokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->other = $this->makeClient('App B', 'http://b.test');

        Http::fake(['*' => Http::response('', 200)]);

        // Signed in to both clients in one IdP session.
        $this->signedIn();
        foreach ([$this->client, $this->other] as $client) {
            $this->idTokens[$client->id] = $this->exchange($this->codeFor($client), $client)->json('id_token');
        }
    }

    public function test_signing_out_of_the_idp_sends_each_client_a_logout_token()
    {
        $this->post(route('logout'))->assertRedirect('/');

        $this->assertGuest();
        $this->assertLoggedOutAtBothClients();
        $this->assertSame(0, DB::table('lanyard_session_clients')->count());
    }

    public function test_ending_the_session_from_elsewhere_logs_its_clients_out()
    {
        // As "End session" on another device does: Sessions::revoke().
        app(SessionRegistry::class)->revoke(session('keyring.session'));

        $this->assertLoggedOutAtBothClients();
    }

    public function test_signing_out_everywhere_else_logs_out_the_clients_of_those_sessions()
    {
        app(SessionRegistry::class)->revokeAll($this->user);

        $this->assertLoggedOutAtBothClients();
    }

    public function test_a_session_that_moves_keeps_its_sids()
    {
        $registry = app(SessionRegistry::class);
        $old = $registry->find(session('keyring.session'));
        // As Keyring moves one: the new record names the one the session started on.
        $registry->replace($old->id, $old->with(['id' => 'the-new-registry-id', 'origin' => $old->origin()]));

        Http::assertNothingSent();

        $registry->revoke('the-new-registry-id');
        $this->assertLoggedOutAtBothClients();
    }

    public function test_a_silent_sign_in_after_the_session_was_ended_elsewhere_gets_login_required()
    {
        app(SessionRegistry::class)->revoke(session('keyring.session'));

        $response = $this->get($this->authorizeUrl(['prompt' => 'none']));

        // Keyring signs the dead session out, then the request starts over as a guest.
        $this->assertGuest();
        $this->assertStringContainsString('/oauth/authorize', $response->headers->get('Location'));

        $this->assertSame('login_required', $this->redirectQuery($this->get($response->headers->get('Location')))['error']);
        // Nothing for the next sign in to come back to: a code for a state the client gave up on.
        $this->assertNull(session('url.intended'));
    }

    public function test_a_code_redeemed_after_its_session_ended_gets_nothing()
    {
        $code = $this->codeFor();
        app(SessionRegistry::class)->revoke(session('keyring.session'));
        $usableTokens = fn () => DB::table('lanyard_access_tokens')->where('revoked', false)->count();
        $before = [$usableTokens(), DB::table('lanyard_session_clients')->count()];

        $this->exchange($code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        // The access token it made on the way is revoked, and no client was
        // recorded for the dead session.
        $this->assertSame($before, [$usableTokens(), DB::table('lanyard_session_clients')->count()]);
    }

    public function test_a_client_that_cannot_be_reached_does_not_stop_the_sign_out()
    {
        config(['queue.default' => 'sync']);
        Http::swap(new HttpFactory); // without setUp's stubs
        Http::fake(['a.test/*' => Http::response('down', 503), 'b.test/*' => Http::response('', 200)]);

        $this->post(route('logout'))->assertRedirect('/');

        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect(route('login'));
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'http://a.test/backchannel');
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'http://b.test/backchannel' && $request['logout_token'] !== null);
    }

    public function test_rp_initiated_logout_with_a_hint_signs_out_and_returns_to_the_client()
    {
        $this->get('/oauth/logout?'.http_build_query([
            'id_token_hint' => $this->idTokens[$this->client->id],
            'post_logout_redirect_uri' => 'http://a.test/',
            'state' => 'bye',
        ]))->assertRedirect('http://a.test/?state=bye');

        $this->assertGuest();
        $this->assertLoggedOutAtBothClients();
    }

    public function test_a_post_logout_redirect_uri_must_be_registered_for_the_client()
    {
        foreach (['http://evil.test/', 'http://b.test/', 'http://a.test/elsewhere'] as $uri) {
            $this->get('/oauth/logout?'.http_build_query([
                'id_token_hint' => $this->idTokens[$this->client->id],
                'post_logout_redirect_uri' => $uri,
            ]))->assertStatus(400);
        }

        $this->get('/oauth/logout?'.http_build_query(['post_logout_redirect_uri' => 'http://a.test/']))->assertStatus(400);
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_the_hint_and_client_id_have_to_agree()
    {
        $this->get('/oauth/logout?'.http_build_query([
            'id_token_hint' => $this->idTokens[$this->client->id],
            'client_id' => $this->other->id,
        ]))->assertStatus(400);

        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_hint_for_someone_else_asks_before_signing_out_even_with_this_sessions_sid()
    {
        $bob = User::factory()->create();
        $sid = $this->verify($this->idTokens[$this->client->id])['sid'];
        $hint = app(Tokens::class)->idToken($this->client->id, app(Subjects::class)->of($this->client, $bob), $sid, [], ['auth_time' => time(), 'acr' => 'aal2', 'amr' => ['pwd']]);

        $this->get('/oauth/logout?'.http_build_query(['id_token_hint' => $hint]))->assertOk()->assertViewIs('oidc.logout');

        $this->assertAuthenticatedAs($this->user);
    }

    public function test_a_hint_from_a_client_already_signed_out_of_this_session_asks_while_its_logout_token_is_refused()
    {
        config(['queue.default' => 'sync']);
        Http::swap(new HttpFactory); // without setUp's stubs
        Http::fake(['a.test/*' => Http::response('no', 400), 'b.test/*' => Http::response('', 200)]);

        $this->assertHintFromSignedOutClientAsks();
        $this->assertSame('failed', DB::table('lanyard_event_deliveries')->value('status'));
    }

    public function test_a_hint_from_a_client_already_signed_out_of_this_session_asks_while_its_logout_token_is_pending()
    {
        Queue::fake();

        $this->assertHintFromSignedOutClientAsks();
        $this->assertSame('pending', DB::table('lanyard_event_deliveries')->value('status'));
    }

    public function test_a_hint_from_a_client_signed_out_by_a_raised_minimum_asks()
    {
        Queue::fake();

        $this->assertHintFromSignedOutClientAsks(fn () => app(SecurityEvents::class)->minimumRaised((string) $this->user->getAuthIdentifier(), $this->client));
    }

    public function test_a_hint_from_a_client_the_person_took_back_asks()
    {
        Queue::fake();
        app(Consents::class)->remember((string) $this->user->getAuthIdentifier(), $this->client, null, ['openid']);

        $this->assertHintFromSignedOutClientAsks(fn () => app(YourAgents::class)->withdraw((string) $this->user->getAuthIdentifier(), $this->client->id));
        $this->assertSame(SecurityEvents::CONSENT_WITHDRAWN, DB::table('lanyard_security_events')->value('type'));
        $this->assertSame(1, DB::table('lanyard_event_deliveries')->count(), 'App A is owed a logout token.');
    }

    public function test_after_signing_in_to_the_app_again_only_its_new_hint_signs_out_at_once()
    {
        Queue::fake();
        $this->assertHintFromSignedOutClientAsks();

        $hint = $this->exchange($this->codeFor($this->client), $this->client)->json('id_token');
        $this->assertNotSame($this->verify($this->idTokens[$this->client->id])['sid'], $this->verify($hint)['sid']);

        $this->get('/oauth/logout?'.http_build_query(['id_token_hint' => $this->idTokens[$this->client->id]]))->assertOk()->assertViewIs('oidc.logout');
        $this->assertAuthenticatedAs($this->user);

        $this->get('/oauth/logout?'.http_build_query(['id_token_hint' => $hint]))->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_an_expired_hint_for_this_session_still_signs_out()
    {
        // Checked with exp before the travel; RP-Initiated Logout 1.0 takes an expired hint all the same.
        $exp = $this->verify($this->idTokens[$this->client->id])['exp'];
        $this->travel(config('lanyard.id_token_ttl') + 60)->seconds();
        $this->assertLessThan(now()->getTimestamp(), $exp);

        $this->get('/oauth/logout?'.http_build_query(['id_token_hint' => $this->idTokens[$this->client->id]]))->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_a_hint_that_is_not_our_id_token_is_not_used_but_signing_out_is_still_offered()
    {
        $forged = substr($this->idTokens[$this->client->id], 0, -10).'AAAAAAAAAA';

        foreach ([['client_id' => $this->client->id], []] as $client) {
            $parameters = ['id_token_hint' => $forged, ...$client, 'post_logout_redirect_uri' => 'http://a.test/', 'state' => 'bye'];

            $this->get('/oauth/logout?'.http_build_query($parameters))->assertOk()->assertViewIs('oidc.logout');
            $this->assertAuthenticatedAs($this->user);
        }
        Http::assertNothingSent();

        // Never back to the client after a hint that failed (RP-Initiated Logout 1.0, section 4).
        $this->post(route('lanyard.logout.confirm'), [...$parameters, '_token' => session()->token()])->assertRedirect('/');
        $this->assertGuest();
        $this->assertLoggedOutAtBothClients();
    }

    public function test_without_a_hint_it_asks_before_signing_out()
    {
        $this->get('/oauth/logout?'.http_build_query(['client_id' => $this->client->id, 'post_logout_redirect_uri' => 'http://a.test/']))
            ->assertOk()->assertViewIs('oidc.logout')->assertSee('App A asked to sign you out')
            ->assertSee('action="'.route('lanyard.logout.confirm').'"', false);

        $this->assertAuthenticatedAs($this->user);
        Http::assertNothingSent();

        // Posted from elsewhere, without this session's token: asks again.
        $this->followingRedirects()->post('/oauth/logout', ['client_id' => $this->client->id, 'post_logout_redirect_uri' => 'http://a.test/'])
            ->assertOk()->assertViewIs('oidc.logout');
        $this->assertAuthenticatedAs($this->user);

        $this->post(route('lanyard.logout.confirm'), ['client_id' => $this->client->id, 'post_logout_redirect_uri' => 'http://a.test/', '_token' => session()->token()])
            ->assertRedirect('http://a.test/');

        $this->assertGuest();
        $this->assertLoggedOutAtBothClients();
    }

    public function test_a_logout_posted_by_a_client_is_the_same_request_by_get()
    {
        $parameters = ['id_token_hint' => $this->idTokens[$this->client->id], 'post_logout_redirect_uri' => 'http://a.test/', 'state' => 'bye'];

        $response = $this->post('/oauth/logout', $parameters)->assertStatus(303)->assertRedirect(route('lanyard.logout', $parameters));
        $this->assertAuthenticatedAs($this->user);

        $this->get((string) $response->headers->get('Location'))->assertRedirect('http://a.test/?state=bye');
        $this->assertGuest();
        $this->assertLoggedOutAtBothClients();
    }

    public function test_only_the_confirmation_form_with_this_sessions_token_signs_out()
    {
        $this->checkingCsrfTokens();
        $parameters = ['client_id' => $this->client->id, 'post_logout_redirect_uri' => 'http://a.test/'];

        $this->post(route('lanyard.logout.confirm'), $parameters)->assertStatus(419);
        $this->post(route('lanyard.logout.confirm'), [...$parameters, '_token' => 'not-this-sessions'])->assertStatus(419);
        $this->assertAuthenticatedAs($this->user);
        Http::assertNothingSent();

        $this->post(route('lanyard.logout.confirm'), [...$parameters, '_token' => session()->token()])->assertRedirect('http://a.test/');
        $this->assertGuest();
        $this->assertLoggedOutAtBothClients();
    }

    public function test_the_confirmation_form_still_checks_where_it_sends_the_browser()
    {
        $this->post(route('lanyard.logout.confirm'), ['client_id' => $this->client->id, 'post_logout_redirect_uri' => 'http://evil.test/'])->assertStatus(400);
        $this->post(route('lanyard.logout.confirm'), ['post_logout_redirect_uri' => 'http://a.test/'])->assertStatus(400);

        $this->assertAuthenticatedAs($this->user);
    }

    public function test_no_route_takes_posts_without_a_csrf_token()
    {
        $this->assertSame([], app(PreventRequestForgery::class)->getExcludedPaths());

        foreach (Route::getRoutes() as $route) {
            $this->assertNotContains(PreventRequestForgery::class, $route->excludedMiddleware(), $route->uri());
        }
    }

    /**
     * The IdP signs the person out of App A alone (access removed, unless
     * $signOut does it another way); App A's earlier ID token then only gets
     * the question.
     */
    private function assertHintFromSignedOutClientAsks(?callable $signOut = null): void
    {
        $signOut === null ? app(SecurityEvents::class)->accessRemoved((string) $this->user->getAuthIdentifier(), $this->client) : $signOut();
        $this->assertNotNull(DB::table('lanyard_session_clients')->where('client_id', $this->client->id)->value('security_event_id'));

        $this->get('/oauth/logout?'.http_build_query(['id_token_hint' => $this->idTokens[$this->client->id]]))
            ->assertOk()->assertViewIs('oidc.logout');

        $this->assertAuthenticatedAs($this->user);
        $this->assertSame(0, DB::table('lanyard_sessions')->whereNotNull('ended_at')->count());
    }

    private function assertLoggedOutAtBothClients(): void
    {
        foreach ([$this->client, $this->other] as $client) {
            $idToken = $this->verify($this->idTokens[$client->id]);

            Http::assertSent(function (HttpRequest $request) use ($client, $idToken) {
                if ($request->url() !== $client->backchannel_logout_uri) {
                    return false;
                }

                [$header] = explode('.', $request['logout_token']);
                $claims = $this->verify($request['logout_token']);

                $this->assertSame('logout+jwt', json_decode(base64_decode(strtr($header, '-_', '+/')), true)['typ']);
                $this->assertSame(app(Tokens::class)->issuer(), $claims['iss']);
                $this->assertSame($client->id, $claims['aud']);
                $this->assertSame($this->storedSubject($client), $claims['sub']);
                $this->assertSame($idToken['sid'], $claims['sid']);
                $this->assertSame([Tokens::BACKCHANNEL_LOGOUT_EVENT => []], $claims['events']);
                $this->assertNotEmpty($claims['jti']);
                $this->assertArrayNotHasKey('nonce', $claims);
                $this->assertLessThanOrEqual(120, $claims['exp'] - $claims['iat']);

                return true;
            });
        }
    }
}
