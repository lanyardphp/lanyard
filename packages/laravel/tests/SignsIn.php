<?php

namespace Lanyard\Laravel\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Laravel\LaravelSessions;
use Lanyard\Laravel\Tests\Fixtures\User;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Subjects\Subjects;
use Lanyard\Support\Base64Url;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * People signing in to the host through its own sign-in form, in one
 * browser or several, and relying parties signing them in through Lanyard,
 * for tests that need tokens and sids but aren't about the flow itself (the
 * shared protocol suite is). Every back-channel endpoint answers 204.
 */
trait SignsIn
{
    private const string VERIFIER = 'a-code-verifier-long-enough-for-rfc-7636-forty-three-at-least';

    /** @var array<string, array<string, mixed>> each browser's session, by name, while another one is used */
    private array $browsers = [];

    private string $browser = 'first';

    protected function setUpSignsIn(): void
    {
        PremadeSigningKeys::install();

        Http::swap(new Factory);
        Http::fake(['*' => Http::response(status: 204)]);
    }

    /** @return TestResponse<Response> */
    protected function signIn(User $user, bool $remember = false): TestResponse
    {
        return $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => $remember])->assertRedirect('/dashboard');
    }

    /** Carry on in another browser (or back in one used before): its own session, which may have signed in. */
    protected function inBrowser(string $name): static
    {
        $session = $this->app['session']->driver();
        $this->browsers[$this->browser] = $session->all();

        $session->flush();
        $session->put($this->browsers[$name] ?? []);
        $this->browser = $name;
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** This browser's handle, which only its Laravel session holds. */
    protected function handle(): string
    {
        $handle = session(LaravelSessions::HANDLE);

        return is_string($handle) ? $handle : $this->fail('This browser has no host session.');
    }

    /** @return object{handle_hash: string, user_id: string, signed_in_at: int, password_verified_at: ?int, proofs: ?string, last_seen_at: int, ended_at: ?int} this browser's host session, as the table has it */
    protected function hostSession(): object
    {
        /** @var object{handle_hash: string, user_id: string, signed_in_at: int, password_verified_at: ?int, proofs: ?string, last_seen_at: int, ended_at: ?int} */
        return $this->app['db']->table('lanyard_host_sessions')->where('handle_hash', IdpSessions::hashOf($this->handle()))->first() ?? $this->fail('No row for this browser\'s handle.');
    }

    protected function registerApp(string $name): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            backchannelLogoutUri: "https://{$name}.example/backchannel",
            secret: $this->secretOf($name),
            access: ClientAccess::Everyone,
        ));
    }

    /** @return array{access_token: string, sid: string, client: Client} what the app got for the person signed in in this browser */
    protected function signInTo(Client $client): array
    {
        $location = (string) $this->get($this->authorizeUrl($client))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $tokens = $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'] ?? '',
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk();

        return ['access_token' => (string) $tokens->json('access_token'), 'sid' => $this->claim($tokens->json('id_token'), 'sid'), 'client' => $client];
    }

    protected function authorizeUrl(Client $client): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** @param  list<array{access_token: string, sid: string, client: Client}>  $signIns */
    protected function assertEnded(array $signIns): void
    {
        foreach ($signIns as $signIn) {
            $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
            $this->assertCount(1, array_keys($this->logoutTokenSids($signIn['client']), $signIn['sid'], true), 'Its app gets exactly one logout token with its sid.');
        }
    }

    /** @param  list<array{access_token: string, sid: string, client: Client}>  $signIns */
    protected function assertLive(array $signIns): void
    {
        foreach ($signIns as $signIn) {
            $this->withToken($signIn['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
            $this->assertNotContains($signIn['sid'], $this->logoutTokenSids($signIn['client']));
        }
    }

    /** @return list<string> the sid of every logout token sent to this client's back-channel URI so far */
    protected function logoutTokenSids(Client $client): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (Request $request) => $request->url() === $client->backchannel_logout_uri)
            ->map(fn (Request $request) => $this->claim($request['logout_token'], 'sid'))
            ->all());
    }

    /** An app with a push stream that the person has signed in to. */
    protected function streamedAppFor(User $user): void
    {
        $app = $this->registerApp('streamed');
        app(Streams::class)->setByOperator($app, Stream::PUSH, 'https://streamed.example/ssf');
        app(Subjects::class)->grant($app, $user);
    }

    /** @return list<array{string, string}> each credential-change pushed to the streamed app so far, as its credential and change types */
    protected function credentialChanges(): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (Request $request) => $request->url() === 'https://streamed.example/ssf')
            ->map(function (Request $request) {
                $token = (new Parser(new JoseEncoder))->parse($request->body() ?: $this->fail('An empty push.'));
                $this->assertInstanceOf(UnencryptedToken::class, $token);

                return $token->claims()->get('events')[Streams::CREDENTIAL_CHANGE] ?? null;
            })
            ->filter()
            ->map(fn (array $change) => [$change['credential_type'], $change['change_type']])
            ->all());
    }

    private function secretOf(string $name): string
    {
        return str_pad("{$name}-secret", 48, '-');
    }

    /**
     * One claim of a JWT, unverified: the protocol suite proves the signatures.
     *
     * @param  non-empty-string  $jwt
     * @param  non-empty-string  $name
     */
    private function claim(string $jwt, string $name): string
    {
        $token = (new Parser(new JoseEncoder))->parse($jwt);
        $this->assertInstanceOf(UnencryptedToken::class, $token);

        return (string) $token->claims()->get($name);
    }
}
