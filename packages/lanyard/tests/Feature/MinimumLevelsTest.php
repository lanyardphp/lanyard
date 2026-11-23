<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\Group;
use Lanyard\Clients\Clients;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * The minimum levels an authorization is held to (AuthorizeController::requirement()):
 * the provider's (lanyard.minimum_acr), the client's and the strictest of
 * the person's live groups', on every client (handoff 3, assumed choice 12).
 * The strictest wins, and one the host doesn't declare is refused, never
 * lowered. The shared suite (ProtocolConformance) has a client's and a
 * group's against what the app asks, on every host.
 */
final class MinimumLevelsTest extends TestCase
{
    use SignsIn;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
    }

    /** @param  array<string, string>  $groups  each group the person is in, with its minimum */
    #[DataProvider('oneStrictMinimum')]
    public function test_the_strictest_of_the_providers_the_clients_and_the_groups_minimums_wins(string $provider, string $client, array $groups): void
    {
        $ada = User::fixture('Ada');
        config(['lanyard.minimum_acr' => $provider]);
        app(Clients::class)->setMinimumAcr($this->client, $client, null);

        foreach ($groups as $group => $minimum) {
            app(Groups::class)->create($group, null, null);
            app(Groups::class)->setMinimumAcr($group, $minimum, null);
            app(Members::class)->add($group, $ada->email, null, null);
        }

        $this->host()->signIn($ada, 'low');

        $this->get($this->authorizeUrl())->assertRedirect(FakeHost::STEP_UP_PATH);

        $this->host()->raise('high');
        $this->assertSame('high', $this->acrOf($this->get($this->authorizeUrl())));
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function oneStrictMinimum(): array
    {
        return [
            'the providers' => ['high', 'low', ['staff' => 'low']],
            'the clients' => ['low', 'high', ['staff' => 'low']],
            'one of the groups' => ['low', 'low', ['staff' => 'low', 'devs' => 'high']],
        ];
    }

    public function test_minimums_the_session_meets_ask_for_nothing_more(): void
    {
        $ada = User::fixture('Ada');
        config(['lanyard.minimum_acr' => 'low']);
        app(Clients::class)->setMinimumAcr($this->client, 'low', null);
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->setMinimumAcr('staff', 'low', null);
        app(Members::class)->add('staff', $ada->email, null, null);
        $this->host()->signIn($ada, 'low');

        $this->assertSame('low', $this->acrOf($this->get($this->authorizeUrl())));
    }

    /** "An app can ask for more than its policy, never for less": minimums below what the app asks lower nothing. */
    public function test_minimums_below_what_the_app_asks_lower_nothing(): void
    {
        $ada = User::fixture('Ada');
        config(['lanyard.minimum_acr' => 'low']);
        app(Clients::class)->setMinimumAcr($this->client, 'low', null);
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->setMinimumAcr('staff', 'low', null);
        app(Members::class)->add('staff', $ada->email, null, null);
        $this->host()->signIn($ada, 'low');

        $this->get($this->authorizeUrl(['acr_values' => 'high']))->assertRedirect(FakeHost::STEP_UP_PATH);
    }

    /** Handoff 3, assumed choice 12: on an app open to everyone, which the group isn't assigned to, for as long as the membership lives. */
    public function test_a_group_minimum_holds_its_members_on_every_app_while_they_are_members(): void
    {
        $this->freezeSecond();
        $ada = User::fixture('Ada');
        app(Groups::class)->create('devs', null, null);
        app(Groups::class)->setMinimumAcr('devs', 'high', null);
        app(Members::class)->add('devs', $ada->email, '+10 minutes', null);

        $this->host()->signIn(User::fixture('Bob'), 'low');
        $this->assertSame('low', $this->acrOf($this->get($this->authorizeUrl())), 'Someone outside the group isn\'t held to it.');

        $this->host()->signIn($ada, 'low');
        $this->travel(599)->seconds();
        $this->get($this->authorizeUrl())->assertRedirect(FakeHost::STEP_UP_PATH);

        $this->travel(1)->seconds();
        $this->assertSame('low', $this->acrOf($this->get($this->authorizeUrl())), 'Once the membership expires, before any sweep.');
    }

    /** A silent request is asked through Assurance::meets() alone: no page, nothing to come back to. */
    public function test_a_silent_request_below_a_minimum_gets_login_required_and_leaves_nothing_to_come_back_to(): void
    {
        app(Clients::class)->setMinimumAcr($this->client, 'high', null);
        $this->host()->signIn(User::fixture('Ada'), 'low');

        $query = $this->redirectQuery($this->get($this->authorizeUrl(['prompt' => 'none'])));

        $this->assertSame(['login_required', 'the-state'], [$query['error'] ?? null, $query['state'] ?? null]);
        $this->assertNull(session('url.intended'));
        $this->assertSame(0, AuthCode::query()->count());
    }

    public function test_a_providers_minimum_the_host_doesnt_declare_refuses_every_sign_in_and_logs_why(): void
    {
        $log = Log::spy();
        config(['lanyard.minimum_acr' => 'aal2']);
        $this->host()->signIn(User::fixture('Ada'), 'high');

        foreach ([[], ['prompt' => 'none']] as $parameters) {
            $this->assertRefused(
                $this->get($this->authorizeUrl($parameters)),
                'The provider\'s minimum level (lanyard.minimum_acr) is one it doesn\'t offer: an operator has to correct it.',
            );
        }

        $log->shouldHaveReceived('error')->twice()->with("Lanyard refused a sign in to client {$this->client->id}: lanyard.minimum_acr is \"aal2\", which isn't one of the levels the host declares (low, high).");
    }

    /** The host's levels changed since the client's minimum was set: the app is told the level it needs, and the log which setting holds it. */
    public function test_a_clients_stored_minimum_the_host_no_longer_declares_is_refused_naming_the_level(): void
    {
        $log = Log::spy();
        $this->client->forceFill(['min_acr' => 'medium'])->save();
        $this->host()->signIn(User::fixture('Ada'), 'high');

        $this->assertRefused($this->get($this->authorizeUrl()), 'Signing in to this app needs at least medium, which this provider no longer offers.');

        $log->shouldHaveReceived('error')->once()->with("Lanyard refused a sign in to client {$this->client->id}: the client's minimum level (lanyard:client-settings {$this->client->id} --min-acr) is \"medium\", which isn't one of the levels the host declares (low, high).");
    }

    /** The app learns the level, never the group: which groups someone is in is the provider's to know. */
    public function test_a_groups_stored_minimum_the_host_no_longer_declares_is_refused_naming_the_level(): void
    {
        $log = Log::spy();
        $ada = User::fixture('Ada');
        Group::query()->forceCreate(['name' => 'devs', 'display_name' => 'Developers', 'min_acr' => 'medium']);
        app(Members::class)->add('devs', $ada->email, null, null);
        $this->host()->signIn($ada, 'high');

        $this->assertRefused($this->get($this->authorizeUrl()), 'Signing in to this app needs at least medium, which this provider no longer offers.');

        $log->shouldHaveReceived('error')->once()->with("Lanyard refused a sign in to client {$this->client->id}: group \"devs\"'s minimum level (lanyard:group update devs --min-acr) is \"medium\", which isn't one of the levels the host declares (low, high).");
    }

    /** Nobody is told about a level for an app they may not use. */
    public function test_access_is_asked_before_any_minimum(): void
    {
        app(Assignments::class)->setAccess($this->client, ClientAccess::Assigned, null);
        $this->client->forceFill(['min_acr' => 'medium'])->save();
        $this->host()->signIn(User::fixture('Ada'), 'low');

        $this->get($this->authorizeUrl())->assertForbidden()->assertViewIs('lanyard::no-access');
    }

    /** @param  TestResponse<Response>  $response */
    private function assertRefused(TestResponse $response, string $description): void
    {
        $this->assertStringStartsWith('https://app.example/callback?', (string) $response->headers->get('Location'));
        $query = $this->redirectQuery($response);

        $this->assertSame(['access_denied', $description, 'the-state'], [$query['error'] ?? null, $query['error_description'] ?? null, $query['state'] ?? null]);
        $this->assertSame(0, AuthCode::query()->count());
    }

    /** @param  TestResponse<Response>  $response  an authorize request's answer with a code: the acr of the ID token it gets */
    private function acrOf(TestResponse $response): string
    {
        $code = $this->redirectQuery($response)['code'] ?? $this->fail('The authorize request answers with a code.');

        $tokens = $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->client->redirect_uris[0],
            'client_id' => $this->client->id,
            'client_secret' => $this->secretOf($this->client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk();

        return $this->claim($tokens->json('id_token'), 'acr');
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, string>
     */
    private function redirectQuery(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /** @param  array<string, string>  $parameters */
    private function authorizeUrl(array $parameters = []): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]);
    }
}
