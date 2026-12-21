<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Clients\ClientKind;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The console's calls on clients: every client listed, or those of one
 * kind; a confidential client's secret made anew; and a client retired,
 * which signs everyone out of it, revokes every token there, removes its
 * stream with what it was owed, and is final.
 */
final class ClientLifecycleTest extends TestCase
{
    use RunsCommands;
    use SignsIn;

    private const string OP = 'op-7';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00:00', 'UTC'));
        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
    }

    public function test_every_client_is_listed_by_name_retired_ones_too_and_each_kind_alone(): void
    {
        $clients = app(Clients::class);
        $wiki = $this->registerApp('wiki');
        $billing = $this->registerApp('billing');
        $mobile = $clients->register(app(ClientRegistrations::class)->make(name: 'mobile', redirectUris: ['https://mobile.example/callback'], public: true));
        $agent = $clients->register(app(ClientRegistrations::class)->make(name: 'agent', redirectUris: ['https://agent.example/callback'], public: true));
        $agent->forceFill(['metadata_document' => true])->save();
        $old = $this->registerApp('old');
        $clients->retire($old, self::OP);

        $names = fn (?ClientKind $kind = null) => $clients->all($kind)->pluck('name')->all();

        $this->assertSame(['agent', 'billing', 'mobile', 'old', 'wiki'], $names());
        $this->assertSame(['billing', 'wiki'], $names(ClientKind::Confidential));
        $this->assertSame(['mobile'], $names(ClientKind::Public));
        $this->assertSame(['agent'], $names(ClientKind::MetadataDocument));
        $this->assertSame(['old'], $names(ClientKind::Retired));
        $this->assertSame(
            [$agent->id => ClientKind::MetadataDocument, $billing->id => ClientKind::Confidential, $mobile->id => ClientKind::Public, $old->id => ClientKind::Retired, $wiki->id => ClientKind::Confidential],
            $clients->all()->mapWithKeys(fn (Client $client) => [$client->id => ClientKind::of($client)])->all(),
            'Each client is of the one kind whose list it is on.',
        );
    }

    public function test_a_new_secret_is_shown_once_and_without_an_overlap_the_old_one_and_its_tokens_stop_at_once(): void
    {
        $app = $this->registerApp('app', clientCredentials: true);
        $before = $this->clientCredentials($app, $this->secretOf('app'))->assertOk()->json('access_token');
        DB::table('lanyard_audit_events')->delete();

        $secret = app(Clients::class)->rotateSecret($app, null, self::OP);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{48}$/', $secret);
        $this->clientCredentials($app, $this->secretOf('app'))->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
        $this->clientCredentials($app, $secret)->assertOk();
        $this->withToken((string) $before)->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->assertSame([[self::OP, 'client_secret_rotated', $app->id, ['previous_secret_until' => null]]], $this->auditRows());
        $this->assertStringNotContainsString($secret, (string) json_encode(DB::table('lanyard_audit_events')->get()->all()));
    }

    public function test_with_an_overlap_the_old_secret_keeps_working_until_it_ends_and_no_longer_than_config_allows(): void
    {
        $app = $this->registerApp('app', clientCredentials: true);
        $clients = app(Clients::class);
        config(['lanyard.previous_secret_max_hours' => 48]);

        try {
            $clients->rotateSecret($app, CarbonInterval::hours(49));
            $this->fail('An overlap past lanyard.previous_secret_max_hours was taken.');
        } catch (ValidationException $refusal) {
            $this->assertSame(['keep_previous_secret_for' => ['The previous secret can keep working for between a second and 48 hours (lanyard.previous_secret_max_hours).']], $refusal->errors());
        }

        $this->clientCredentials($app, $this->secretOf('app'))->assertOk();
        DB::table('lanyard_audit_events')->delete();
        $secret = $clients->rotateSecret($app, CarbonInterval::hours(2), self::OP);

        $this->clientCredentials($app, $this->secretOf('app'))->assertOk();
        $this->clientCredentials($app, $secret)->assertOk();
        $this->assertSame([[self::OP, 'client_secret_rotated', $app->id, ['previous_secret_until' => '2026-11-27T12:00:00+00:00']]], $this->auditRows());

        $this->travel(2)->hours();
        $this->travel(1)->second();

        $this->clientCredentials($app, $this->secretOf('app'))->assertUnauthorized();
        $this->clientCredentials($app, $secret)->assertOk();
    }

    public function test_a_client_without_a_secret_has_none_to_make_anew(): void
    {
        $mobile = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'mobile', redirectUris: ['https://mobile.example/callback'], public: true));

        try {
            app(Clients::class)->rotateSecret($mobile, null);
            $this->fail('A public client was given a secret.');
        } catch (ValidationException $refusal) {
            $this->assertSame(['secret' => ['"mobile" is a public client: it has no secret to make anew (secret).']], $refusal->errors());
        }

        $this->assertNull($mobile->refresh()->secret);
    }

    /**
     * Ada is signed in to app A and app B in one browser, Bob to app A in
     * another. App A also holds its own client credentials token, an
     * unredeemed code, Ada's refresh token, an agent's token for its
     * resource, and a SET waiting on its stream.
     */
    public function test_retiring_an_app_signs_everyone_out_of_it_revokes_every_token_there_and_cancels_what_its_stream_was_owed(): void
    {
        $clients = app(Clients::class);
        $appA = $this->registerApp('app-a', clientCredentials: true);
        $appB = $this->registerApp('app-b');
        $clients->setRefreshTokens($appA, true);
        app(Resources::class)->set($appA, ['https://app-a.example/mcp']);
        app(Streams::class)->setByOperator($appA, Stream::POLL, null);
        $ada = User::fixture('Ada');
        $this->host()->signIn($ada);
        $adaAtA = $this->signInTo($appA);
        $adaAtB = $this->signInTo($appB);
        $this->host()->signIn(User::fixture('Bob'));
        $bobAtA = $this->signInTo($appA);
        $unredeemed = $this->codeFor($appA);
        $own = $this->clientCredentials($appA, $this->secretOf('app-a'))->assertOk()->json('access_token');
        DB::table('lanyard_access_tokens')->insert(['id' => 'agents-token', 'user_id' => (string) $ada->id, 'client_id' => $appB->id, 'scopes' => '["mcp:use"]', 'revoked' => false, 'expires_at' => now()->addHour(), 'resource' => 'https://app-a.example/mcp']);
        app(SecurityEvents::class)->credentialChanged((string) $ada->id, 'password', 'update');
        $this->assertSame(1, DB::table('lanyard_event_deliveries')->where(['client_id' => $appA->id, 'channel' => 'ssf_poll', 'status' => 'pending'])->count());
        $this->assertGreaterThan(0, DB::table('lanyard_refresh_tokens')->where('client_id', $appA->id)->count());
        $grants = DB::table('lanyard_grants')->count();
        DB::table('lanyard_audit_events')->delete();

        $clients->retire($appA, self::OP);

        $retired = Client::query()->findOrFail($appA->id);
        $this->assertTrue($retired->revoked);
        $this->assertEquals(CarbonImmutable::parse('2026-11-27 10:00:00', 'UTC'), $retired->revoked_at);
        $this->assertNull($clients->find($appA->id));
        $this->assertNull($clients->stored($appA->id));

        $this->assertEqualsCanonicalizing([$adaAtA['sid'], $bobAtA['sid']], $this->logoutTokenSids($appA), 'One logout token for each live session there, though it is retired.');
        $this->assertSame([], $this->logoutTokenSids($appB));
        $this->assertSame(1, DB::table('lanyard_security_events')->where(['type' => 'client.retired', 'client_id' => $appA->id])->count());
        $this->assertSame(0, DB::table('lanyard_sessions')->whereNotNull('ended_at')->count(), 'Every IdP session goes on.');

        foreach ([$adaAtA['access_token'], $bobAtA['access_token'], $own] as $token) {
            $this->withToken((string) $token)->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        }

        $this->withToken($adaAtB['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        $this->assertSame(0, DB::table('lanyard_refresh_tokens')->where(['client_id' => $appA->id, 'revoked' => false])->count());
        $this->assertSame(0, DB::table('lanyard_auth_codes')->where(['client_id' => $appA->id, 'revoked' => false])->count());
        $this->assertTrue((bool) DB::table('lanyard_access_tokens')->where('id', 'agents-token')->value('revoked'));
        $this->redeem($appA, $unredeemed)->assertUnauthorized();

        $this->assertNull(Stream::query()->where('client_id', $appA->id)->first());
        $this->assertSame(['cancelled'], DB::table('lanyard_event_deliveries')->where(['client_id' => $appA->id, 'channel' => 'ssf_poll'])->pluck('status')->all());
        $this->assertSame($grants, DB::table('lanyard_grants')->count(), 'Grants stay.');
        $this->assertSame([], app(Resources::class)->of($retired));
        $this->assertEqualsCanonicalizing(
            [[self::OP, 'client_retired', $appA->id, ['name' => 'app-a']], [self::OP, 'client_settings_changed', $appA->id, ['resources' => []]], [self::OP, 'stream_removed', $appA->id, []], 'logout_delivered', 'logout_delivered'],
            array_map(fn (array $row) => $row[1] === 'logout_delivered' ? $row[1] : $row, $this->auditRows()),
        );

        app(Resources::class)->set($this->registerApp('app-a-again'), ['https://app-a.example/mcp']);

        $owed = DB::table('lanyard_event_deliveries')->where('client_id', $appA->id)->count();
        app(IdpSessions::class)->everyoneSignedOut(now()->getTimestamp());
        $this->assertSame($owed, DB::table('lanyard_event_deliveries')->where('client_id', $appA->id)->count(), 'A retired app is owed nothing more.');
    }

    public function test_a_retired_app_is_final_its_id_never_registered_again(): void
    {
        $clients = app(Clients::class);
        $app = $this->registerApp('app');
        $clients->retire($app);

        foreach ([
            'client' => [fn () => $clients->retire($app), '"app" is already retired (client).'],
            'secret' => [fn () => $clients->rotateSecret($app), '"app" is retired: it has no secret to make anew (secret).'],
            'id' => [fn () => $this->registerAgain($app), '"app" was retired, and a retired client never comes back: register a new one, with a new ID (id).'],
        ] as $field => [$refused, $message]) {
            try {
                $refused();
                $this->fail("Taken: {$message}");
            } catch (ValidationException $refusal) {
                $this->assertSame([$field => [$message]], $refusal->errors());
            }
        }

        $this->assertSame([1, ['ERROR  "app" was retired, and a retired client never comes back: register a new one, with a new ID (--id).']], $this->runCommand('lanyard:client', ['name' => 'app', '--id' => $app->id, '--redirect-uri' => ['https://app.example/callback']]));
        $this->assertTrue(Client::query()->findOrFail($app->id)->revoked);
    }

    private function registerAgain(Client $client): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(name: $client->name, redirectUris: $client->redirect_uris, id: $client->id, secret: $this->secretOf($client->name)));
    }

    /** @return TestResponse<Response> */
    private function clientCredentials(Client $client, string $secret): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => $secret,
            'scope' => 'profile',
        ]);
    }

    /** @return list<array{0: ?string, 1: string, 2: ?string, 3: array<string, mixed>}> each audit row's actor, action, client and details, oldest first */
    private function auditRows(): array
    {
        return array_values(DB::table('lanyard_audit_events')->orderBy('id')->get()->map(fn (object $row) => [
            $row->actor_id,
            $row->action,
            $row->client_id,
            json_decode((string) $row->details, true),
        ])->all());
    }
}
