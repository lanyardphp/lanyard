<?php

namespace Lanyard\Tests\PassportHost;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Testing\TestResponse;
use Lanyard\LanyardServiceProvider;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHostServiceProvider;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Http\Middleware\EnsureClientIsResourceOwner;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use ReflectionClass;
use ReflectionFunction;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lanyard embedded in a host that runs its own Passport API the normal way:
 * JWT access tokens, personal access tokens and a client credentials client,
 * on Passport's own /oauth routes, tables and keys. Neither side takes the
 * other's tokens or clients.
 */
final class PassportHostTest extends TestCase
{
    use SignsIn;

    public function test_the_hosts_own_tokens_still_pass_its_api_and_its_oauth_servers_are_still_passports(): void
    {
        // The client's token first: once auth:api has found a person, this
        // test's app keeps them as its default user for the next request,
        // which Passport's resource-owner check would then read instead.
        $this->withToken($this->clientCredentialsToken())->getJson('/api/host/machine')->assertOk();
        $this->withToken($this->personalAccessToken())->getJson('/api/host/me')->assertOk();

        $this->assertBoundBy(PassportServiceProvider::class, AuthorizationServer::class);
        $this->assertBoundBy(PassportServiceProvider::class, ResourceServer::class);
    }

    public function test_a_lanyard_token_is_refused_by_the_hosts_api(): void
    {
        $this->host()->signIn(ApiUser::fixture());
        $lanyardToken = $this->signInTo($this->registerApp('app'))['access_token'];

        $this->withToken($lanyardToken)->getJson('/api/host/me')->assertUnauthorized();
    }

    public function test_the_hosts_tokens_are_refused_by_lanyards_userinfo(): void
    {
        foreach ([$this->personalAccessToken(), $this->clientCredentialsToken()] as $hostToken) {
            $response = $this->withToken($hostToken)->getJson(route('lanyard.userinfo'))->assertUnauthorized();

            $this->assertStringContainsString('error="invalid_token"', (string) $response->headers->get('WWW-Authenticate'));
        }
    }

    public function test_a_host_passport_client_is_unknown_to_lanyards_authorize_and_token_endpoints(): void
    {
        $webClient = app(ClientRepository::class)->createAuthorizationCodeGrantClient('host-web', ['https://host.example/callback']);
        $machine = $this->machineClient();

        $authorize = $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $webClient->getKey(),
            'redirect_uri' => 'https://host.example/callback',
            'scope' => 'openid',
            'code_challenge' => Base64Url::encode(hash('sha256', 'a-verifier', true)),
            'code_challenge_method' => 'S256',
        ]));
        $authorize->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
        $this->assertFalse($authorize->headers->has('Location'), 'An unknown client is never redirected to.');

        $this->post(route('lanyard.token'), ['grant_type' => 'client_credentials', 'client_id' => $machine->getKey(), 'client_secret' => $machine->plainSecret])
            ->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
        $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => 'a-code',
            'redirect_uri' => 'https://host.example/callback',
            'client_id' => $webClient->getKey(),
            'client_secret' => $webClient->plainSecret,
            'code_verifier' => 'a-verifier',
        ])->assertUnauthorized()->assertJson(['error' => 'invalid_client']);
    }

    protected function getPackageProviders($app): array
    {
        return [PassportServiceProvider::class, LanyardServiceProvider::class, FakeHostServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]) ?: throw new RuntimeException('OpenSSL could not make a key for Passport.');
        $publicKey = (openssl_pkey_get_details($key) ?: throw new RuntimeException('OpenSSL could not read the key it made.'))['key'];
        openssl_pkey_export($key, $privateKey);

        $app['config']->set([
            'auth.providers.users.model' => ApiUser::class,
            'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
            'passport.private_key' => $privateKey,
            'passport.public_key' => $publicKey,
        ]);

        Passport::tokensCan(['host.read' => 'Read the host']);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(dirname((string) (new ReflectionClass(Passport::class))->getFileName(), 2).'/database/migrations');
    }

    /** @param  Router  $router */
    protected function defineRoutes($router): void
    {
        $router->get('/api/host/me', fn (Request $request) => ['id' => $request->user()?->getAuthIdentifier()])->middleware('auth:api');
        $router->get('/api/host/machine', fn () => ['machine' => true])->middleware(EnsureClientIsResourceOwner::using('host.read'));
    }

    private function personalAccessToken(): string
    {
        app(ClientRepository::class)->createPersonalAccessGrantClient('host-tokens', 'users');

        return ApiUser::fixture('Grace')->createToken('host')->accessToken;
    }

    private function clientCredentialsToken(): string
    {
        $machine = $this->machineClient();

        /** @var TestResponse<Response> $response */
        $response = $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $machine->getKey(),
            'client_secret' => $machine->plainSecret,
            'scope' => 'host.read',
        ]);

        return (string) $response->assertOk()->json('access_token');
    }

    private function machineClient(): Client
    {
        return app(ClientRepository::class)->createClientCredentialsGrantClient('host-machine');
    }

    /** @param  class-string  $provider */
    private function assertBoundBy(string $provider, string $abstract): void
    {
        $concrete = app()->getBindings()[$abstract]['concrete'];

        $this->assertInstanceOf(Closure::class, $concrete);
        $this->assertSame($provider, (new ReflectionFunction($concrete))->getClosureScopeClass()?->getName(), "{$abstract} is bound by {$provider}, and only by it.");
    }
}
