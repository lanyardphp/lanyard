<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Keyring\Models\Authenticator;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Security\HostResolver;
use Tests\TestCase;

/**
 * Drives the IdP like a relying party would: registered clients, a user with
 * an authenticator app, the authorize request with PKCE, the code exchange.
 */
abstract class OidcTestCase extends TestCase
{
    use RefreshDatabase;

    public const string SECRET = 'a-client-secret-of-at-least-forty-characters-long';

    /** Any address outside IANA's special-purpose ranges: what every name resolves to unless a test says otherwise. */
    public const string PUBLIC_ADDRESS = '192.0.43.8';

    protected User $user;

    protected Authenticator $totp;

    protected Client $client;

    protected string $verifier;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lanyard.issuer' => 'https://idp.example']);
        $this->resolving([]);
        PremadeSigningKeys::install();

        $this->user = User::factory()->create(['name' => 'Alice Example', 'email' => 'alice@example.test']);
        $this->totp = Authenticator::factory()->totp()->default()->for($this->user, 'authenticatable')->create();
        $this->client = $this->makeClient('App A', 'http://a.test');
    }

    /** Registered through the PHP API, as lanyard:client does; any other ClientRegistrations::make() argument can be given by name. */
    protected function makeClient(string $name, string $url, mixed ...$registration): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(...[
            'name' => $name,
            'redirectUris' => ["{$url}/callback"],
            'postLogoutRedirectUris' => ["{$url}/"],
            'backchannelLogoutUri' => "{$url}/backchannel",
            'secret' => self::SECRET,
            'access' => ClientAccess::Everyone,
            ...$registration,
        ]));
    }

    /**
     * No test asks the machine's DNS (where Valet runs, every .test name is
     * 127.0.0.1): these names resolve as given, any other to a public address.
     *
     * @param  array<string, list<string>>  $addresses
     */
    protected function resolving(array $addresses): void
    {
        $this->app->instance(HostResolver::class, new class($addresses) extends HostResolver
        {
            /** @param  array<string, list<string>>  $addresses */
            public function __construct(private readonly array $addresses) {}

            public function addresses(string $host): array
            {
                return $this->addresses[$host] ?? [OidcTestCase::PUBLIC_ADDRESS];
            }
        });
    }

    /** The subject stored for the user in the client's sector. */
    protected function storedSubject(Client $client, ?User $user = null): string
    {
        return (string) DB::table('lanyard_subjects')
            ->where(['sector' => $client->subjectSector(), 'user_id' => (string) ($user ?? $this->user)->id])
            ->value('sub');
    }

    /** @param  array<string, string|null>  $overrides  null drops a parameter */
    protected function authorizeUrl(array $overrides = [], ?Client $client = null): string
    {
        $client ??= $this->client;
        $this->verifier = Str::random(64);

        $query = array_filter([
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'nonce' => 'the-nonce',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            ...$overrides,
        ], fn ($value) => $value !== null);

        return '/oauth/authorize?'.http_build_query($query);
    }

    /** In a browser of their own, signed in at AAL2 with password and the authenticator app. */
    protected function signedIn(?User $user = null, ?Authenticator $totp = null): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAs($user ?? $this->user, 'web')->verifiedWith($totp ?? $this->totp);
    }

    /** PreventRequestForgery as it runs outside tests, where it doesn't let every request through. */
    protected function checkingCsrfTokens(): static
    {
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        return $this;
    }

    /** @return array<string, string> the redirect's query */
    protected function redirectQuery(TestResponse $response, ?Client $client = null): array
    {
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(($client ?? $this->client)->redirect_uris[0].'?', $location, "Redirected to {$location}");
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    protected function codeFor(?Client $client = null, array $overrides = []): string
    {
        $query = $this->redirectQuery($this->get($this->authorizeUrl($overrides, $client)), $client);
        $this->assertSame('the-state', $query['state']);

        return $query['code'];
    }

    /** @param  array<string, string|null>  $overrides  null drops a parameter */
    protected function exchange(string $code, ?Client $client = null, array $overrides = []): TestResponse
    {
        $client ??= $this->client;

        return $this->post('/oauth/token', array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $client->redirect_uris[0],
            'code_verifier' => $this->verifier,
            'client_id' => $client->id,
            'client_secret' => self::SECRET,
            ...$overrides,
        ], fn ($value) => $value !== null));
    }

    /** With fresh guards, as the other userinfo tests do. Afterwards auth:api is the default guard: the browser counts as signed out. */
    protected function userinfo(string $accessToken): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($accessToken)->getJson('/oauth/userinfo');
    }

    /** @return array<string, mixed> the claims, after checking the signature against the JWKS, and the times against Laravel's clock, which dates the tokens */
    protected function verify(string $jwt): array
    {
        $keys = JWK::parseKeySet($this->getJson('/oauth/jwks')->json());
        JWT::$timestamp = now()->getTimestamp();

        try {
            return json_decode(json_encode(JWT::decode($jwt, $keys)), true);
        } finally {
            JWT::$timestamp = null;
        }
    }
}
