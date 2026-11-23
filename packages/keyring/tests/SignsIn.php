<?php

namespace Lanyard\Keyring\Tests;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Keyring\Contracts\SessionRegistry;
use Keyring\Enums\Assurance;
use Keyring\Sessions\RegisteredSession;
use Keyring\Sessions\Sessions;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Relying parties signing Keyring's people in through Lanyard, for tests
 * that need tokens and sids but aren't about the flow itself (the shared
 * protocol suite is). Every back-channel endpoint answers 204.
 */
trait SignsIn
{
    private const string VERIFIER = 'a-code-verifier-long-enough-for-rfc-7636-forty-three-at-least';

    protected function setUpSignsIn(): void
    {
        PremadeSigningKeys::install();

        Http::swap(new Factory);
        Http::fake(['*' => Http::response(status: 204)]);
    }

    /** In a browser of their own, signed in to Keyring with a password, its session registered on the next request. */
    protected function inABrowserOf(User $user): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAs($user)->withAssurance(Assurance::AAL1);
    }

    /** This browser's Keyring session. */
    protected function currentSession(): RegisteredSession
    {
        $id = session(Sessions::KEY);

        return (is_string($id) ? app(SessionRegistry::class)->find($id) : null) ?? $this->fail('This browser has no Keyring session.');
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

    /** @return array{access_token: string, sid: string} what the app got for the person signed in in this browser */
    protected function signInTo(Client $client): array
    {
        $tokens = $this->redeem($client, $this->codeFor($client))->assertOk();

        return ['access_token' => (string) $tokens->json('access_token'), 'sid' => $this->claim($tokens->json('id_token'), 'sid')];
    }

    /** The code the app gets for the person signed in in this browser. */
    protected function codeFor(Client $client): string
    {
        return $this->redirectQuery($this->get($this->authorizeUrl($client)))['code'] ?? '';
    }

    /** @return TestResponse<Response> the token endpoint's answer to the app redeeming the code */
    protected function redeem(Client $client, string $code): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ]);
    }

    /**
     * As the request sees it (its query sorted), so it compares with the
     * URLs Lanyard and Keyring remember.
     *
     * @param  array<string, string>  $parameters
     */
    protected function authorizeUrl(Client $client, array $parameters = []): string
    {
        return HttpRequest::create(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]))->fullUrl();
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, string> the query of a redirect
     */
    protected function redirectQuery(TestResponse $response): array
    {
        parse_str((string) parse_url((string) $response->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        /** @var array<string, string> $query */
        return $query;
    }

    /** @return list<string> the sid of every logout token sent so far, in order */
    protected function logoutTokenSids(): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (Request $request) => str_ends_with($request->url(), '/backchannel'))
            ->map(fn (Request $request) => $this->claim($request['logout_token'], 'sid'))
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
