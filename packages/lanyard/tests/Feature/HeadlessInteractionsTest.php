<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Clients\Clients;
use Lanyard\Consent\Consents;
use Lanyard\Exceptions\UnsafeInteractionsFrontend;
use Lanyard\LanyardServiceProvider;
use Lanyard\Models\Client;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\NoCurrentSigningKey;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lanyard's pages shown by a frontend of the host's own
 * (lanyard.interactions.frontend): what each page shows waits in the
 * session under a handle the browser is sent to the frontend with, and the
 * frontend reads it and sends the person's answer as JSON. A handle works
 * in its own session, for its own person and kind, for ten minutes, once,
 * and from this site alone; where an answer sends the browser comes from
 * what was stored, never from the answer.
 */
#[DefineEnvironment('withFrontend')]
final class HeadlessInteractionsTest extends TestCase
{
    use SignsIn;

    private const array FROM_ANOTHER_SITE = ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'];

    private const array FROM_THIS_SITE = ['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'];

    private Client $third;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->third = $this->registerApp('third');
        app(Clients::class)->setFirstParty($this->third, false);
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
    }

    public function test_the_consent_page_goes_to_the_frontend_which_gets_what_it_shows_and_nothing_else(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $this->show('consent', $handle)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'kind' => 'consent',
                'status' => 200,
                'client' => ['name' => 'third', 'host' => null],
                'app' => null,
                'scopes' => [
                    ['name' => 'openid', 'description' => 'Sign you in', 'remembered' => false],
                    ['name' => 'email', 'description' => 'See your email address', 'remembered' => false],
                    ['name' => 'profile', 'description' => 'See your name', 'remembered' => false],
                ],
                'continue' => false,
                'loopback' => false,
                'redirectHost' => 'third.example',
            ]);
    }

    public function test_allowing_sends_the_browser_back_to_its_authorize_request_where_the_code_comes(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $redirect = $this->decide('consent', $handle, ['decision' => 'allow'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('redirect');

        $this->assertSame($this->authorizeUrl(), $redirect);
        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($redirect), $this->third));
        $this->assertSame(['openid', 'email', 'profile'], app(Consents::class)->remembered((string) $this->ada->getKey(), $this->third, null));
    }

    public function test_denying_sends_the_client_access_denied(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $redirect = $this->decide('consent', $handle, ['decision' => 'deny'])->assertOk()->json('redirect');

        $this->assertSame('access_denied', $this->redirectQuery($this->get($redirect), $this->third)['error'] ?? null);
        $this->assertSame([], app(Consents::class)->remembered((string) $this->ada->getKey(), $this->third, null));
    }

    public function test_the_no_access_page_goes_to_the_frontend_and_asking_or_leaving_says_where_to_go(): void
    {
        $shop = $this->requestableApp('shop');
        $url = $this->authorizeUrl(['client_id' => $shop->id, 'redirect_uri' => $shop->redirect_uris[0]]);
        $handle = $this->handleFrom($this->get($url), 'no-access');

        $this->show('no-access', $handle)
            ->assertOk()
            ->assertExactJson(['kind' => 'no-access', 'status' => 403, 'client' => ['name' => 'shop', 'host' => null], 'pending' => false, 'requestable' => true]);

        $asked = $this->decide('no-access', $handle, ['reason' => 'I run the shop'])->assertOk()->json('redirect');

        $this->assertSame($url, $asked, 'Back to the authorize request, which shows the page again.');
        $request = AccessRequest::query()->sole();
        $this->assertSame([(string) $this->ada->getKey(), $shop->id, 'I run the shop'], [$request->user_id, $request->client_id, $request->reason]);

        $pending = $this->handleFrom($this->get($url), 'no-access');
        $this->show('no-access', $pending)->assertJsonPath('pending', true);

        $left = $this->decide('no-access', $pending, ['decision' => 'leave'])->assertOk()->json('redirect');

        $this->assertStringStartsWith('https://shop.example/callback?', $left);
        $this->assertSame(['error' => 'access_denied', 'error_description' => 'The signed-in person may not use this app.', 'state' => 'the-state', 'iss' => 'https://idp.example'], $this->queryOf($left));
    }

    public function test_the_logout_question_goes_to_the_frontend_without_the_hint_and_signing_out_says_where_to_go(): void
    {
        $app = $this->registerApp('app');
        $app->forceFill(['post_logout_redirect_uris' => ['https://app.example/signed-out']])->save();
        $hint = (string) $this->redeem($app, $this->codeFor($app))->assertOk()->json('id_token');
        $this->host()->signIn($this->ada);
        $question = $this->get(route('lanyard.logout', ['id_token_hint' => $hint, 'post_logout_redirect_uri' => 'https://app.example/signed-out', 'state' => 'the-state']));

        $handle = $this->handleFrom($question, 'logout');
        $page = $this->show('logout', $handle)->assertOk()->assertExactJson(['kind' => 'logout', 'status' => 200, 'client' => ['name' => 'app', 'host' => null]]);

        $this->assertStringNotContainsString($hint, (string) $page->getContent());
        $this->assertTrue($this->app['auth']->check(), 'Asked, not signed out yet.');

        $redirect = $this->decide('logout', $handle)->assertOk()->json('redirect');

        $this->assertSame('https://app.example/signed-out?state=the-state', $redirect);
        $this->assertFalse($this->app['auth']->check());
    }

    public function test_a_refused_logout_request_shows_its_error_on_the_frontend(): void
    {
        $handle = $this->handleFrom($this->get(route('lanyard.logout', ['post_logout_redirect_uri' => 'https://evil.example/'])), 'error');

        $this->show('error', $handle)->assertOk()->assertExactJson(['kind' => 'error', 'status' => 400, 'reason' => 'post_logout_redirect_uri is not registered for this client.']);
        $this->postJson("/oidc/interactions/error/{$handle}")->assertMethodNotAllowed();
    }

    public function test_past_the_limit_on_metadata_document_fetches_the_error_goes_to_the_frontend(): void
    {
        $this->freezeSecond();
        config([
            'lanyard.client_metadata_documents.enabled' => true,
            'lanyard.client_metadata_documents.allowed_hosts' => ['agent.example'],
            'lanyard.rate_limits.metadata_document_fetches_per_address_per_minute' => 1,
        ]);
        Http::fake(['*' => Http::response('', 404)]);
        $this->get(route('lanyard.logout', ['client_id' => 'https://agent.example/one.json']));

        $handle = $this->handleFrom($this->get(route('lanyard.logout', ['client_id' => 'https://agent.example/two.json'])), 'error');

        $this->show('error', $handle)->assertOk()->assertExactJson([
            'kind' => 'error',
            'status' => 429,
            'reason' => 'Too many sign-in requests from your network for apps this site has to look up first. Try again in 60 seconds.',
        ]);
    }

    /** @param  array<string, string>  $parameters */
    #[TestWith([[]])]
    #[TestWith([['prompt' => 'none']])]
    public function test_without_a_signing_key_the_authorize_error_goes_to_the_frontend(array $parameters): void
    {
        SigningKey::query()->delete();
        Exceptions::fake();

        $handle = $this->handleFrom($this->get($this->authorizeUrl($parameters)), 'error');
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(NoCurrentSigningKey::class);

        $this->show('error', $handle)->assertOk()->assertExactJson([
            'kind' => 'error',
            'status' => 500,
            'reason' => 'This site can\'t sign you in to apps yet: it has no signing key.',
        ]);
    }

    public function test_a_handle_works_only_in_its_own_session(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $this->flushSession();
        $this->host()->signIn($this->ada);

        $this->show('consent', $handle)->assertNotFound();
        $this->decide('consent', $handle, ['decision' => 'allow'])->assertNotFound();
    }

    public function test_a_handle_works_only_for_its_own_person(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $this->host()->signIn(User::fixture('Bob'));
        $this->show('consent', $handle)->assertNotFound();
        $this->decide('consent', $handle, ['decision' => 'allow'])->assertNotFound();

        $this->app['auth']->forgetGuards();
        $this->show('consent', $handle)->assertNotFound();

        $this->host()->signIn($this->ada);
        $this->show('consent', $handle)->assertOk();
    }

    public function test_a_handle_lasts_ten_minutes(): void
    {
        $this->freezeSecond();
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $this->travel(600)->seconds();
        $this->show('consent', $handle)->assertOk();

        $this->travel(1)->second();
        $this->show('consent', $handle)->assertNotFound();
        $this->decide('consent', $handle, ['decision' => 'allow'])->assertNotFound();
    }

    public function test_a_handle_counts_once(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $this->decide('consent', $handle, ['decision' => 'allow'])->assertOk();

        $this->decide('consent', $handle, ['decision' => 'allow'])->assertNotFound();
        $this->show('consent', $handle)->assertNotFound();
    }

    public function test_a_handle_is_only_for_its_own_kind(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        foreach (['no-access', 'logout', 'error'] as $kind) {
            $this->show($kind, $handle)->assertNotFound();
        }

        $this->decide('no-access', $handle, ['reason' => 'Let me in'])->assertNotFound();
        $this->decide('logout', $handle)->assertNotFound();

        $this->assertTrue($this->app['auth']->check(), 'Not signed out by a handle for something else.');
        $this->assertSame(0, AccessRequest::query()->count());
        $this->show('consent', $handle)->assertOk();
    }

    public function test_another_site_can_neither_read_nor_answer_a_handle(): void
    {
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        $this->show('consent', $handle, self::FROM_ANOTHER_SITE)->assertForbidden();
        $this->decide('consent', $handle, ['decision' => 'allow'], self::FROM_ANOTHER_SITE)->assertForbidden();
        $this->decide('consent', $handle, ['decision' => 'allow'], ['Origin' => 'https://evil.example'])->assertForbidden();

        $this->assertSame([], app(Consents::class)->remembered((string) $this->ada->getKey(), $this->third, null));
        $this->show('consent', $handle, self::FROM_THIS_SITE)->assertOk();
        $this->decide('consent', $handle, ['decision' => 'allow'], self::FROM_THIS_SITE)->assertOk();
    }

    public function test_the_session_keeps_the_latest_ten_handles(): void
    {
        $oldest = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');
        $secondOldest = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        foreach (range(1, 9) as $page) {
            $this->handleFrom($this->get($this->authorizeUrl(['state' => "state-{$page}"])), 'consent');
        }

        $this->show('consent', $oldest)->assertNotFound();
        $this->show('consent', $secondOldest)->assertOk();
        $this->assertCount(10, session('lanyard.interactions'));
    }

    /**
     * A double click or a retry: the second answer waits for the session the
     * first holds (the route's session lock), then finds the handle used.
     */
    public function test_of_two_answers_at_once_one_counts_and_the_other_finds_no_handle(): void
    {
        $sessionId = Str::random(40);
        $this->withCredentials()->withCookie((string) config('session.cookie'), $sessionId);
        $handle = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');
        $blockStore = Cache::store(config('session.block_store'))->getStore();
        $this->assertInstanceOf(LockProvider::class, $blockStore);
        $held = $blockStore->lock("session:{$sessionId}", 10);
        $this->assertTrue($held->get(), 'The first answer holds the session.');
        $first = null;

        Sleep::fake();
        Sleep::whenFakingSleep(function () use ($held, $handle, &$first): void {
            if ($first !== null) {
                return;
            }

            $held->release();
            $waiting = $this->app->make('request');
            $first = $this->decide('consent', $handle, ['decision' => 'allow']);
            $this->app->instance('request', $waiting);
        });

        $second = $this->decide('consent', $handle, ['decision' => 'allow']);

        $this->assertInstanceOf(TestResponse::class, $first, 'The second answer waited for the session.');
        $first->assertOk();
        $second->assertNotFound();
    }

    public function test_a_refused_answer_leaves_the_handle_for_a_corrected_one(): void
    {
        $consent = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');

        foreach ([[], ['decision' => 'approve'], ['decision' => ['allow']]] as $answer) {
            $this->decide('consent', $consent, $answer)->assertUnprocessable()->assertJsonValidationErrors(['decision' => 'A decision (decision) is allow or deny.']);
        }

        $this->decide('consent', $consent, ['decision' => 'allow'])->assertOk();

        $shop = $this->requestableApp('shop');
        $noAccess = $this->handleFrom($this->get($this->authorizeUrl(['client_id' => $shop->id, 'redirect_uri' => $shop->redirect_uris[0]])), 'no-access');

        $this->decide('no-access', $noAccess, ['reason' => "Line one\nline two"])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->decide('no-access', $noAccess, ['decision' => 'stay'])->assertUnprocessable()->assertJsonValidationErrors('decision');

        $this->decide('no-access', $noAccess, ['reason' => 'Line one'])->assertOk();
        $this->assertSame('Line one', AccessRequest::query()->sole()->reason);
    }

    public function test_an_answer_counts_only_for_the_request_it_was_given_for(): void
    {
        $asked = $this->authorizeUrl();
        $this->decide('consent', $this->handleFrom($this->get($asked), 'consent'), ['decision' => 'allow'])->assertOk();

        $this->handleFrom($this->get($this->authorizeUrl(['state' => 'another-state'])), 'consent');

        $this->assertArrayHasKey('code', $this->redirectQuery($this->get($asked), $this->third), 'Its own request still finds it.');
    }

    public function test_where_an_answer_sends_the_browser_never_comes_from_the_answer(): void
    {
        $evil = [
            'redirect' => 'https://evil.example/',
            'redirect_uri' => 'https://evil.example/callback',
            'post_logout_redirect_uri' => 'https://evil.example/',
            'url' => 'https://evil.example/',
            'client_id' => 'evil',
            'state' => 'evil-state',
            '_previous' => ['url' => 'https://evil.example/'],
        ];

        $consent = $this->handleFrom($this->get($this->authorizeUrl()), 'consent');
        $this->assertSame($this->authorizeUrl(), $this->decide('consent', $consent, [...$evil, 'decision' => 'allow'])->json('redirect'));

        $shop = $this->requestableApp('shop');
        $noAccess = $this->handleFrom($this->get($this->authorizeUrl(['client_id' => $shop->id, 'redirect_uri' => $shop->redirect_uris[0]])), 'no-access');
        $left = (string) $this->decide('no-access', $noAccess, [...$evil, 'decision' => 'leave'])->json('redirect');
        $this->assertStringStartsWith('https://shop.example/callback?', $left);
        $this->assertSame('the-state', $this->queryOf($left)['state'] ?? null);

        $logout = $this->handleFrom($this->get(route('lanyard.logout')), 'logout');
        $this->assertSame(url('/'), $this->decide('logout', $logout, $evil)->json('redirect'));
    }

    public function test_boot_refuses_a_frontend_that_isnt_a_path_on_this_site(): void
    {
        foreach (['interaction', '', ' /interaction', 'https://evil.example/interaction', '//evil.example', '/\\evil.example', '/interaction?page=1', '/inter action', "/interaction\n", "/\n", 42, ['/interaction']] as $frontend) {
            config(['lanyard.interactions.frontend' => $frontend]);

            try {
                $this->app->register(LanyardServiceProvider::class, force: true);
                $this->fail('Booted with '.json_encode($frontend));
            } catch (UnsafeInteractionsFrontend $refusal) {
                $this->assertStringContainsString('lanyard.interactions.frontend', $refusal->getMessage());
            }
        }

        foreach (['/', '/interaction/', '/interaction'] as $frontend) {
            config(['lanyard.interactions.frontend' => $frontend]);
            $this->app->register(LanyardServiceProvider::class, force: true);
        }

        $this->handleFrom($this->get($this->authorizeUrl()), 'consent');
    }

    #[DefineEnvironment('withoutFrontend')]
    public function test_without_a_frontend_lanyard_shows_its_own_pages_and_adds_no_routes_for_one(): void
    {
        $this->get($this->authorizeUrl())->assertOk()->assertViewIs('lanyard::consent');
        $this->get($this->authorizeUrl(['client_id' => $this->requestableApp('shop')->id, 'redirect_uri' => 'https://shop.example/callback']))->assertForbidden()->assertViewIs('lanyard::no-access');
        $this->get(route('lanyard.logout'))->assertOk()->assertViewIs('lanyard::logout');
        $this->get(route('lanyard.logout', ['post_logout_redirect_uri' => 'https://evil.example/']))->assertBadRequest()->assertViewIs('lanyard::error');

        $this->assertFalse(Route::has('lanyard.interactions.show'));
        $this->assertFalse(Route::has('lanyard.interactions.decide'));
        $this->assertNull(session('lanyard.interactions'));
    }

    protected function withFrontend(Application $app): void
    {
        $app['config']->set('lanyard.interactions.frontend', '/interaction');
    }

    protected function withoutFrontend(Application $app): void
    {
        $app['config']->set('lanyard.interactions.frontend', null);
    }

    private function requestableApp(string $name): Client
    {
        $client = $this->registerApp($name);
        app(Assignments::class)->setAccess($client, ClientAccess::Assigned, null);
        app(AccessRequests::class)->setRequestable($client, true, null);

        return $client;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return string the handle the browser is sent to the frontend's page of this kind with
     */
    private function handleFrom(TestResponse $response, string $kind): string
    {
        $location = (string) $response->assertStatus(303)->headers->get('Location');
        $this->assertStringStartsWith("https://idp.example/interaction/{$kind}?handle=", $location);
        $handle = $this->queryOf($location)['handle'] ?? '';
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $handle, '32 random bytes.');

        return $handle;
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function show(string $kind, string $handle, array $headers = []): TestResponse
    {
        return $this->getJson(route('lanyard.interactions.show', ['kind' => $kind, 'handle' => $handle]), $headers);
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function decide(string $kind, string $handle, array $answer = [], array $headers = []): TestResponse
    {
        return $this->postJson(route('lanyard.interactions.decide', ['kind' => $kind, 'handle' => $handle]), $answer, $headers);
    }

    /** @param  array<string, string>  $parameters  the authorize request's, changed */
    private function authorizeUrl(array $parameters = []): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->third->id,
            'redirect_uri' => $this->third->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, string> the query the client's redirect URI is given
     */
    private function redirectQuery(TestResponse $response, Client $client): array
    {
        $location = (string) $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith($client->redirect_uris[0].'?', $location);

        return $this->queryOf($location);
    }

    /** @return array<string, string> */
    private function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }
}
