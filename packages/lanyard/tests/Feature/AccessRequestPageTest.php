<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asking for access on the no-access page (handoff 3, 4.4, confirm 5):
 * POST {prefix}/access-requests records a request for the signed-in person
 * alone, refuses every app they can't ask for alike, refuses a reason with
 * a control character, is limited per person, and goes back to the
 * authorize request built from its own parameters, or from the launcher to
 * the host's launcher page (4.7, confirm 16). The shared suite
 * (ProtocolConformance) has the way from the form to a code; the starter's
 * NoAccessTest the CSRF check.
 */
final class AccessRequestPageTest extends TestCase
{
    use SignsIn;

    private const string CLIENT_ID = '019a9a00-0000-7000-8000-0000000000aa';

    private Client $client;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->register(requestable: true);
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
    }

    public function test_a_requestable_apps_page_offers_the_form_carrying_the_authorize_requests_parameters(): void
    {
        $page = $this->get($this->authorizeUrl(['nonce' => 'the-nonce', 'not_a_parameter' => 'dropped']));

        $page->assertForbidden()
            ->assertViewIs('lanyard::no-access')
            ->assertViewHas('parameters', [...$this->authorizeParameters(), 'nonce' => 'the-nonce'])
            ->assertViewHas('pending', false)
            ->assertSeeText('You can ask whoever looks after it.')
            ->assertSee('<form method="post" action="'.route('lanyard.access-requests').'">', false)
            ->assertSee('<input type="hidden" name="_token" value="'.session()->token().'" autocomplete="off">', false)
            ->assertSee('<input type="hidden" name="client_id" value="'.self::CLIENT_ID.'">', false)
            ->assertSee('<input type="hidden" name="nonce" value="the-nonce">', false)
            ->assertDontSee('not_a_parameter')
            ->assertSeeText('Back to shop');

        app(AccessRequests::class)->setRequestable($this->client, false, null);

        $this->get($this->authorizeUrl())->assertForbidden()->assertDontSee('<form', false)->assertSeeText('Back to shop');
    }

    /** Nothing in the form says who the request is for: whatever it names, it's the signed-in person's. */
    public function test_asking_records_a_request_for_the_signed_in_person_alone_and_the_page_then_says_it_is_pending(): void
    {
        $bob = User::fixture('Bob');

        $back = $this->ask(['reason' => 'I run the shop', 'user_id' => (string) $bob->getKey(), 'sub' => (string) $bob->getKey(), 'email' => $bob->email, 'person' => $bob->email]);

        $back->assertStatus(303)->assertSessionHasNoErrors();
        $this->assertSame($this->authorizeUrl(), $back->headers->get('Location'));
        $request = AccessRequest::query()->sole();
        $this->assertSame([(string) $this->ada->getKey(), self::CLIENT_ID, 'I run the shop'], [$request->user_id, $request->client_id, $request->reason]);

        $this->get($this->authorizeUrl())
            ->assertForbidden()
            ->assertViewHas('pending', true)
            ->assertSeeText('Request pending')
            ->assertSeeText('You’ve asked for access to shop.')
            ->assertSeeText('Back to shop')
            ->assertDontSee('<form', false);
    }

    /**
     * One client ID through each state someone can't ask for an app in:
     * unknown, hidden, already theirs (open to everyone, assigned to them),
     * revoked. Every answer is the unknown app's, to the byte.
     */
    public function test_every_app_someone_cant_ask_for_gets_the_same_answer_as_an_unknown_one(): void
    {
        $this->client->delete();
        $unknown = $this->answer($this->ask());
        $this->assertSame([303, $this->authorizeUrl(), ['client_id' => ['There is no app with that ID you can ask to use (client_id).']]], [$unknown['status'], $unknown['location'], $unknown['errors']]);

        $hidden = $this->register(requestable: false);
        $this->assertSame($unknown, $this->answer($this->ask()), 'hidden');

        app(AccessRequests::class)->setRequestable($hidden, true, null);
        app(Assignments::class)->setAccess($hidden, ClientAccess::Everyone, null);
        $this->assertSame($unknown, $this->answer($this->ask()), 'open to everyone');

        app(Assignments::class)->setAccess($hidden, ClientAccess::Assigned, null);
        app(Assignments::class)->assignPerson($hidden, $this->ada->email, null, null);
        $this->assertSame($unknown, $this->answer($this->ask()), 'assigned to them');

        app(Assignments::class)->unassignPerson($hidden, $this->ada->email, null);
        $hidden->forceFill(['revoked' => true])->save();
        $this->assertSame($unknown, $this->answer($this->ask()), 'revoked');

        $this->assertSame(0, AccessRequest::query()->count());
    }

    /** lanyard:access-requests list prints the reason in an operator's terminal. */
    public function test_a_reason_with_a_control_character_is_refused_and_the_page_says_so(): void
    {
        foreach (["Line one\nline two", "Red \e[31malert", "Tab\there"] as $reason) {
            $back = $this->ask(['reason' => $reason]);

            $back->assertStatus(303)->assertSessionHasErrors(['reason' => 'A reason (reason) is text without control characters, such as a line break.']);
            $this->assertSame($this->authorizeUrl(), $back->headers->get('Location'));
        }

        $this->ask(['reason' => ['an', 'array']])->assertStatus(303)->assertSessionHasErrors(['reason' => 'A reason (reason) is text.']);
        $this->assertSame(0, AccessRequest::query()->count());

        $this->ask(['reason' => "Tab\there"]);
        $this->get($this->authorizeUrl())
            ->assertForbidden()
            ->assertViewHas('pending', false)
            ->assertSee('aria-invalid="true" aria-describedby="reason-error"', false)
            ->assertSeeText('A reason (reason) is text without control characters, such as a line break.')
            ->assertSee('value="'.e("Tab\there").'"', false);
    }

    /** Every attempt counts, refused or not, so the route can't be used to try app after app. */
    public function test_asking_is_limited_per_person(): void
    {
        $this->freezeSecond();
        config(['lanyard.rate_limits.access_requests_per_person_per_hour' => 2]);

        $this->ask(['client_id' => 'no-such-app'])->assertStatus(303);
        $this->ask(['client_id' => 'no-such-app'])->assertStatus(303);
        $this->ask()->assertTooManyRequests()->assertHeader('Retry-After', '3600');
        $this->assertSame(0, AccessRequest::query()->count());

        $bob = User::fixture('Bob');
        $this->host()->signIn($bob);
        $this->ask()->assertStatus(303);
        $this->assertSame((string) $bob->getKey(), AccessRequest::query()->sole()->user_id, 'Someone else may still ask.');

        $this->host()->signIn($this->ada);
        $this->travel(3599)->seconds();
        $this->ask()->assertTooManyRequests()->assertHeader('Retry-After', '1');
        $this->travel(1)->second();
        $this->ask()->assertStatus(303);
        $this->assertSame(2, AccessRequest::query()->count(), 'An hour on, Ada may ask again.');
    }

    /** The default holds when a host's published rate_limits array, which replaces the package's whole, leaves the key out. */
    public function test_a_host_whose_rate_limits_leave_the_key_out_gets_ten_an_hour(): void
    {
        config(['lanyard.rate_limits' => ['token_per_minute' => 600]]);

        foreach (range(1, 10) as $attempt) {
            $this->ask()->assertStatus(303);
        }

        $this->ask()->assertTooManyRequests();
    }

    public function test_a_guest_is_sent_to_sign_in_and_nothing_is_recorded(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->ask()->assertRedirect(FakeHost::LOGIN_PATH);

        $this->assertSame(0, AccessRequest::query()->count());
    }

    /** Never a URL the form or the browser gives: Lanyard's authorize route, with the authorize parameters given once as text. */
    public function test_the_way_back_is_the_authorize_route_built_from_its_own_parameters_alone(): void
    {
        $back = $this->withHeader('Referer', 'https://evil.example/')->post(route('lanyard.access-requests'), [
            ...$this->authorizeParameters(),
            'state' => ['the-state', 'another'],
            'redirect_to' => 'https://evil.example/',
            'url' => 'https://evil.example/',
            '_previous' => ['url' => 'https://evil.example/'],
        ]);

        $back->assertStatus(303);
        $this->assertSame(route('lanyard.authorize', array_diff_key($this->authorizeParameters(), ['state' => true])), $back->headers->get('Location'));
    }

    /**
     * The launcher (Lanyard\Access\Launcher) sends the app's client_id
     * alone: no authorize request to go back to, so the way back is the
     * host's launcher page, a path from config, never one from the request.
     */
    public function test_from_the_launcher_the_way_back_is_the_hosts_launcher_page_whatever_the_request_says(): void
    {
        $fromTheLauncher = fn (string $clientId) => $this->answer($this->withHeader('Referer', 'https://evil.example/')->post(route('lanyard.access-requests'), [
            '_token' => session()->token(),
            'client_id' => $clientId,
            'redirect_to' => 'https://evil.example/',
            'url' => 'https://evil.example/',
            '_previous' => ['url' => 'https://evil.example/'],
        ]));

        $asked = $fromTheLauncher(self::CLIENT_ID);
        $this->assertSame([303, url('/dashboard'), null], [$asked['status'], $asked['location'], $asked['errors']]);
        $this->assertSame([[(string) $this->ada->getKey(), self::CLIENT_ID]], AccessRequest::query()->get(['user_id', 'client_id'])->map(fn (AccessRequest $request) => [$request->user_id, $request->client_id])->all());

        config(['lanyard.launcher_path' => '/apps']);
        $refused = $fromTheLauncher('019a9a00-0000-7000-8000-0000000000bb');
        $this->assertSame([303, url('/apps'), ['client_id' => ['There is no app with that ID you can ask to use (client_id).']]], [$refused['status'], $refused['location'], $refused['errors']]);
        $this->assertSame(1, AccessRequest::query()->count());
    }

    private function register(bool $requestable): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'shop',
            redirectUris: ['https://shop.example/callback'],
            id: self::CLIENT_ID,
            secret: $this->secretOf('shop'),
            access: ClientAccess::Assigned,
            requestable: $requestable,
        ));
    }

    /**
     * The page's form, as it sends it.
     *
     * @param  array<string, mixed>  $fields
     * @return TestResponse<Response>
     */
    private function ask(array $fields = []): TestResponse
    {
        return $this->post(route('lanyard.access-requests'), ['_token' => session()->token(), ...$this->authorizeParameters(), ...$fields]);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array{status: int, location: string|null, body: string|false, errors: array<string, list<string>>|null}
     */
    private function answer(TestResponse $response): array
    {
        $errors = session('errors');

        return [
            'status' => $response->getStatusCode(),
            'location' => $response->headers->get('Location'),
            'body' => $response->getContent(),
            'errors' => $errors instanceof ViewErrorBag ? $errors->getBag('default')->toArray() : null,
        ];
    }

    /** @param  array<string, string>  $parameters */
    private function authorizeUrl(array $parameters = []): string
    {
        return route('lanyard.authorize', [...$this->authorizeParameters(), ...$parameters]);
    }

    /** @return array<string, string> */
    private function authorizeParameters(): array
    {
        return [
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => 'https://shop.example/callback',
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ];
    }
}
