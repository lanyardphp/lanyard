<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonInterval;
use DateTimeImmutable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistration;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Tests\PremadeSigningKeys;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;

final class ClientsTest extends TestCase
{
    private const string OLD_SECRET = 'the-old-secret-of-at-least-forty-characters-long';

    private const string NEW_SECRET = 'the-new-secret-of-at-least-forty-characters-long';

    protected function setUp(): void
    {
        parent::setUp();

        PremadeSigningKeys::install();
    }

    public function test_the_replaced_secret_keeps_working_next_to_the_new_one_until_its_window_closes(): void
    {
        $client = $this->register(self::OLD_SECRET);
        $this->register(self::NEW_SECRET, $client->id, CarbonInterval::hours(2));

        $this->clientCredentials($client, self::OLD_SECRET)->assertOk();
        $this->clientCredentials($client, self::NEW_SECRET)->assertOk();

        $this->travel(2)->hours();
        $this->travel(1)->second();

        $this->clientCredentials($client, self::OLD_SECRET)->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
        $this->clientCredentials($client, self::NEW_SECRET)->assertOk();
    }

    public function test_without_a_window_the_replaced_secret_stops_at_once(): void
    {
        $client = $this->register(self::OLD_SECRET);
        $this->register(self::NEW_SECRET, $client->id);

        $this->clientCredentials($client, self::OLD_SECRET)->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
        $this->clientCredentials($client, self::NEW_SECRET)->assertOk();
    }

    public function test_the_window_is_bounded_by_config(): void
    {
        config(['lanyard.previous_secret_max_hours' => 1]);
        $client = $this->register(self::OLD_SECRET);

        try {
            $this->register(self::NEW_SECRET, $client->id, CarbonInterval::minutes(61));
            $this->fail('An overlap longer than lanyard.previous_secret_max_hours was accepted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('lanyard.previous_secret_max_hours', $exception->getMessage());
        }

        $this->clientCredentials($client, self::OLD_SECRET)->assertOk();
    }

    public function test_the_window_may_last_as_long_as_config_allows(): void
    {
        config(['lanyard.previous_secret_max_hours' => 1]);
        $client = $this->register(self::OLD_SECRET);

        $this->register(self::NEW_SECRET, $client->id, CarbonInterval::hour());

        $this->clientCredentials($client, self::OLD_SECRET)->assertOk();
        $this->clientCredentials($client, self::NEW_SECRET)->assertOk();
    }

    public function test_the_command_keeps_the_previous_secret_for_the_time_given(): void
    {
        $client = $this->register(self::OLD_SECRET);

        $this->assertSame(0, Artisan::call('lanyard:client', [
            'name' => 'app',
            '--redirect-uri' => ['https://app.example/callback'],
            '--client-credentials' => true,
            '--id' => $client->id,
            '--secret' => self::NEW_SECRET,
            '--keep-previous-secret-for' => '1 hour',
        ]));

        $this->clientCredentials($client, self::OLD_SECRET)->assertOk();
        $this->clientCredentials($client, self::NEW_SECRET)->assertOk();

        $this->assertSame(1, Artisan::call('lanyard:client', ['name' => 'app', '--redirect-uri' => ['https://app.example/callback'], '--keep-previous-secret-for' => 'soon']));
        $this->assertStringContainsString('--keep-previous-secret-for takes a length of time', Artisan::output());
    }

    public function test_prune_forgets_a_replaced_secret_once_it_stops_working(): void
    {
        $client = $this->register(self::OLD_SECRET);
        $this->register(self::NEW_SECRET, $client->id, CarbonInterval::hour());

        $this->assertSame(0, Artisan::call('lanyard:prune'));
        $this->assertNotNull($client->refresh()->previous_secret);

        $this->travel(61)->minutes();
        $this->assertSame(0, Artisan::call('lanyard:prune'));

        $this->assertNull($client->refresh()->previous_secret);
        $this->assertNull($client->previous_secret_expires_at);
    }

    public function test_the_replaced_secret_keeps_working_on_a_clock_the_host_binds(): void
    {
        $this->app->instance(ClockInterface::class, new class implements ClockInterface
        {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2020-01-02 03:04:05');
            }
        });
        $client = $this->register(self::OLD_SECRET);
        $this->register(self::NEW_SECRET, $client->id, CarbonInterval::hours(2));

        $this->clientCredentials($client, self::OLD_SECRET)->assertOk();
        $this->clientCredentials($client, self::NEW_SECRET)->assertOk();
    }

    public function test_a_registration_built_by_hand_is_checked_before_it_is_stored(): void
    {
        try {
            app(Clients::class)->register(new ClientRegistration(
                name: 'app',
                redirectUris: ['https://app.example/callback#fragment'],
                postLogoutRedirectUris: [],
                backchannelLogoutUri: null,
                scopes: ['openid', 'not-offered'],
                clientCredentials: true,
                sector: null,
                pkceOptional: true,
                id: 'not-a-uuid',
                secret: 'short',
                keepPreviousSecretFor: null,
                access: null,
                requestable: null,
                minAcr: null,
                claimMap: null,
                initiateLoginUri: null,
            ));
            $this->fail('A registration that was never checked was stored.');
        } catch (ValidationException $exception) {
            $this->assertEqualsCanonicalizing(['redirect_uris.0', 'scopes.1', 'id', 'secret'], array_keys($exception->errors()));
        }

        $this->assertSame(0, Client::query()->count());
    }

    public function test_a_secret_holds_only_characters_every_form_encoder_leaves_alone(): void
    {
        $this->expectExceptionMessage('The secret may only hold letters, digits, ".", "_" and "-".');

        $this->register(str_repeat('a+b/', 12));
    }

    public function test_a_client_without_a_secret_is_public_and_never_let_off_pkce(): void
    {
        $client = $this->register(self::OLD_SECRET);
        $client->forceFill(['secret' => null, 'require_pkce' => false])->save();

        $this->assertFalse($client->confidential());
        $this->assertTrue($client->requiresPkce());
        $this->assertFalse($client->acceptsSecret(app(Hasher::class), app(ClockInterface::class), ''));
        $this->clientCredentials($client, self::OLD_SECRET)->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
    }

    public function test_a_new_client_admits_only_those_assigned_and_registering_it_again_keeps_its_access_unless_given(): void
    {
        $register = fn (?string $id = null, ?ClientAccess $access = null) => app(Clients::class)->register(
            app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], id: $id, access: $access),
        );

        $client = $register();
        $this->assertSame(ClientAccess::Assigned, $client->access);

        $this->assertSame(ClientAccess::Everyone, $register($client->id, ClientAccess::Everyone)->access);
        $this->assertSame(ClientAccess::Everyone, $register($client->id)->access);
        $this->assertSame(ClientAccess::Everyone, Client::query()->sole()->access);

        $this->assertSame(ClientAccess::Assigned, $register($client->id, ClientAccess::Assigned)->access);
        $this->assertSame(ClientAccess::Assigned, Client::query()->sole()->access);
    }

    public function test_a_new_client_takes_no_requests_and_registering_it_again_keeps_whether_it_does_unless_given(): void
    {
        $register = fn (?string $id = null, ?bool $requestable = null) => app(Clients::class)->register(
            app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], id: $id, requestable: $requestable),
        );

        $client = $register();
        $this->assertFalse($client->requestable);

        $this->assertTrue($register($client->id, true)->requestable);
        $this->assertTrue($register($client->id)->requestable);
        $this->assertTrue(Client::query()->sole()->requestable);

        $this->assertFalse($register($client->id, false)->requestable);
        $this->assertFalse(Client::query()->sole()->requestable);
    }

    public function test_a_new_client_has_no_minimum_level_and_registering_it_again_keeps_its_own_unless_given_one(): void
    {
        $register = fn (?string $id = null, ?string $minAcr = null) => app(Clients::class)->register(
            app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], id: $id, minAcr: $minAcr),
        );

        $client = $register();
        $this->assertNull($client->min_acr);

        $this->assertSame('high', $register($client->id, 'high')->min_acr);
        $this->assertSame('high', $register($client->id)->min_acr);
        $this->assertSame('high', Client::query()->sole()->min_acr);
    }

    public function test_a_clients_minimum_level_is_set_and_cleared_on_its_own(): void
    {
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));

        app(Clients::class)->setMinimumAcr($client, 'high', null);
        $this->assertSame('high', $client->refresh()->min_acr);

        app(Clients::class)->setMinimumAcr($client, null, null);
        $this->assertNull($client->refresh()->min_acr);
    }

    /** The host's own levels, named in the refusal: here the fake host's. */
    public function test_a_minimum_level_the_host_doesnt_declare_is_refused_and_nothing_is_stored(): void
    {
        $refusal = ['min_acr' => ['A minimum level (min_acr) is one of the levels this provider declares (low, high), not "aal2".']];
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], minAcr: 'low'));

        foreach ([
            'setting it' => fn () => app(Clients::class)->setMinimumAcr($client, 'aal2', null),
            'registering it again' => fn () => app(Clients::class)->register(new ClientRegistration(
                name: 'app',
                redirectUris: ['https://app.example/callback'],
                postLogoutRedirectUris: [],
                backchannelLogoutUri: null,
                scopes: ['openid'],
                clientCredentials: false,
                sector: null,
                pkceOptional: false,
                id: $client->id,
                secret: str_repeat('s', 48),
                keepPreviousSecretFor: null,
                access: null,
                requestable: null,
                minAcr: 'aal2',
                claimMap: null,
                initiateLoginUri: null,
            )),
        ] as $how => $refused) {
            try {
                $refused();
                $this->fail("{$how}: a level the host doesn't declare was taken.");
            } catch (ValidationException $exception) {
                $this->assertSame($refusal, $exception->errors(), $how);
            }
        }

        $this->assertSame('low', $client->refresh()->min_acr);
    }

    public function test_a_new_client_has_no_initiate_login_uri_and_registering_it_again_keeps_its_own_unless_given_one(): void
    {
        $register = fn (?string $id = null, ?string $uri = null) => app(Clients::class)->register(
            app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], id: $id, initiateLoginUri: $uri),
        );

        $client = $register();
        $this->assertNull($client->initiate_login_uri);

        $this->assertSame('https://app.example/login', $register($client->id, 'https://app.example/login')->initiate_login_uri);
        $this->assertSame('https://app.example/login', $register($client->id)->initiate_login_uri);
        $this->assertSame('https://app.example/login', Client::query()->sole()->initiate_login_uri);
    }

    public function test_a_clients_initiate_login_uri_is_set_and_cleared_on_its_own(): void
    {
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));

        app(Clients::class)->setInitiateLoginUri($client, 'https://app.example/auth/initiate-login?from=idp');
        $this->assertSame('https://app.example/auth/initiate-login?from=idp', $client->refresh()->initiate_login_uri);

        app(Clients::class)->setInitiateLoginUri($client, null);
        $this->assertNull($client->refresh()->initiate_login_uri);
    }

    /**
     * On the origin (scheme, host and port) of one of the client's redirect
     * URIs, so the launcher links only to the client's own site.
     */
    public function test_an_initiate_login_uri_is_on_the_origin_of_one_of_the_redirect_uris(): void
    {
        $redirectUris = ['https://app.example/callback', 'https://other.example:8443/auth/callback'];

        foreach ([
            'https://app.example/auth/initiate-login',
            'https://APP.example:443/auth/initiate-login?tenant=7',
            'https://other.example:8443/',
            str_pad('https://app.example/auth/initiate-login?tenant=', 255, '7'),
        ] as $uri) {
            $this->assertSame($uri, $this->registerWithInitiateLoginUri($uri, $redirectUris)->initiate_login_uri, $uri);
        }

        foreach ([
            'another site' => 'https://evil.example/auth/initiate-login',
            'a subdomain' => 'https://login.app.example/',
            'a longer host' => 'https://app.example.evil.example/',
            'another port' => 'https://app.example:8443/',
            'the other host\'s default port' => 'https://other.example/',
            'another scheme' => 'http://app.example/',
            'another scheme on the same port' => 'http://app.example:443/',
            'credentials before another host' => 'https://app.example@evil.example/',
            'credentials on the right host' => 'https://user:secret@app.example/',
            'a fragment' => 'https://app.example/login#top',
            'protocol-relative' => '//app.example/login',
            'a path' => '/auth/initiate-login',
            'javascript' => 'javascript:alert(1)',
            'empty' => '',
            'longer than the column holds' => str_pad('https://app.example/auth/initiate-login?tenant=', 256, '7'),
        ] as $what => $uri) {
            $this->assertRefusedAsAnInitiateLoginUri($uri, $redirectUris, $what);
        }
    }

    /** At most the 255 characters its column holds, refused by name rather than at the write. */
    public function test_a_backchannel_logout_uri_is_at_most_255_characters(): void
    {
        $uri = fn (int $length) => str_pad('https://app.example/backchannel?tenant=', $length, '7');
        $register = fn (string $uri) => app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], backchannelLogoutUri: $uri));

        $this->assertSame($uri(255), $register($uri(255))->backchannel_logout_uri);

        try {
            $register($uri(256));
            $this->fail('A 256-character back-channel logout URI was taken.');
        } catch (ValidationException $exception) {
            $this->assertSame(['backchannel_logout_uri' => ['The back-channel logout URI (backchannel_logout_uri) field must not be greater than 255 characters.']], $exception->errors());
        }

        $this->assertSame(1, Client::query()->count());
    }

    /** Not even on a loopback redirect URI's origin, which a redirect may use. */
    public function test_outside_local_and_testing_an_initiate_login_uri_has_to_be_https(): void
    {
        $this->app?->detectEnvironment(fn () => 'production');
        $redirectUris = ['https://app.example/callback', 'http://127.0.0.1:8000/callback'];

        $this->assertRefusedAsAnInitiateLoginUri('http://127.0.0.1:8000/login', $redirectUris, 'production');
        $this->assertSame('https://app.example/login', $this->registerWithInitiateLoginUri('https://app.example/login', $redirectUris)->initiate_login_uri);

        $this->app?->detectEnvironment(fn () => 'local');
        $this->assertSame('http://app.example/login', $this->registerWithInitiateLoginUri('http://app.example/login', ['http://app.example/callback'])->initiate_login_uri);
    }

    #[DefineEnvironment('withoutTheProfileScope')]
    public function test_a_client_registered_without_scopes_gets_the_default_ones_the_host_offers(): void
    {
        $this->assertSame(0, Artisan::call('lanyard:client', ['name' => 'app', '--redirect-uri' => ['https://app.example/callback']]), Artisan::output());

        $this->assertSame(['openid', 'email'], Client::query()->sole()->scopes);
        $this->assertSame(['openid', 'email'], app(ClientRegistrations::class)->make(name: 'other', redirectUris: ['https://other.example/callback'])->scopes);
    }

    public function test_clients_are_locked_by_id_and_a_shared_read_leaves_out_revoked_ones(): void
    {
        $b = $this->register(self::OLD_SECRET, 'bbbbbbbb-0000-4000-8000-000000000000');
        $a = $this->register(self::OLD_SECRET, 'aaaaaaaa-0000-4000-8000-000000000000');
        $b->forceFill(['revoked' => true])->save();

        $this->assertSame([$a->id, $b->id], Client::query()->lockedForUpdate([$b->id, $a->id])->pluck('id')->all());
        $this->assertSame([$a->id], Client::query()->sharedLocked([$b->id, $a->id])->pluck('id')->all());
        $this->assertSame([$b->id], Client::query()->lockedForUpdate($b->id)->pluck('id')->all());
        $this->assertSame([$a->id, $b->id], Client::query()->lockedForUpdate(Client::query()->select('id'))->pluck('id')->all(), 'A subquery of IDs.');
        $this->assertFalse(Client::query()->lockedForUpdate([])->exists());
        $this->assertFalse(Client::query()->sharedLocked([])->exists());
    }

    protected function withoutTheProfileScope(Application $app): void
    {
        $app['config']->set('lanyard.scopes', ['openid' => 'Sign you in', 'email' => 'See your email address']);
    }

    /** @param  list<string>  $redirectUris */
    private function registerWithInitiateLoginUri(string $uri, array $redirectUris): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: $redirectUris, initiateLoginUri: $uri));
    }

    /**
     * Refused when registered and when set on its own, by the same rule,
     * naming what it refused; nothing stored.
     *
     * @param  list<string>  $redirectUris
     */
    private function assertRefusedAsAnInitiateLoginUri(string $uri, array $redirectUris, string $what): void
    {
        $refusal = ['initiate_login_uri' => ['The initiate login URI (initiate_login_uri) is a URL of up to 255 characters on the origin of one of the client\'s redirect URIs, https outside local and testing, without a user name, password or fragment.']];
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'kept', redirectUris: $redirectUris));

        foreach ([
            'registering' => fn () => $this->registerWithInitiateLoginUri($uri, $redirectUris),
            'setting it' => fn () => app(Clients::class)->setInitiateLoginUri($client, $uri),
        ] as $how => $refused) {
            try {
                $refused();
                $this->fail("{$what}, {$how}: {$uri} was taken.");
            } catch (ValidationException $exception) {
                $this->assertSame($refusal, $exception->errors(), "{$what}, {$how}");
            }
        }

        $this->assertNull($client->refresh()->initiate_login_uri, $what);
        $this->assertSame(0, Client::query()->where('initiate_login_uri', $uri)->count(), $what);
        $client->delete();
    }

    private function register(string $secret, ?string $id = null, ?CarbonInterval $keepPreviousSecretFor = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: ['https://app.example/callback'],
            clientCredentials: true,
            id: $id,
            secret: $secret,
            keepPreviousSecretFor: $keepPreviousSecretFor,
        ));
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
}
