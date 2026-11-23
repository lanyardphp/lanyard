<?php

namespace Lanyard\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * A relying party signing the fake host's person in through Lanyard, for
 * tests that need tokens and sids but aren't about the flow itself (the
 * shared protocol suite is).
 */
trait SignsIn
{
    private const string VERIFIER = 'a-code-verifier-long-enough-for-rfc-7636-forty-three-at-least';

    protected function setUpSignsIn(): void
    {
        PremadeSigningKeys::install();
        Http::preventStrayRequests();
    }

    protected function host(): FakeHost
    {
        return app(FakeHost::class);
    }

    protected function registerApp(string $name, bool $clientCredentials = false): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            backchannelLogoutUri: "https://{$name}.example/backchannel",
            clientCredentials: $clientCredentials,
            secret: $this->secretOf($name),
            access: ClientAccess::Everyone,
        ));
    }

    protected function secretOf(string $name): string
    {
        return str_pad("{$name}-secret", 48, '-');
    }

    /** @return array{access_token: string, sid: string} what the app got for the person signed in to the fake host */
    protected function signInTo(Client $client): array
    {
        $tokens = $this->redeem($client, $this->codeFor($client))->assertOk();

        return ['access_token' => (string) $tokens->json('access_token'), 'sid' => $this->claim($tokens->json('id_token'), 'sid')];
    }

    /** The code the authorize endpoint gives the app for the person signed in to the fake host. */
    protected function codeFor(Client $client): string
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $code = $query['code'] ?? '';

        return is_string($code) ? $code : '';
    }

    /**
     * The app redeems the code at the token endpoint.
     *
     * @return TestResponse<Response>
     */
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

    /** @return list<string> the sid of every logout token sent to this client's back-channel URI so far */
    protected function logoutTokenSids(Client $client): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (Request $request) => $request->url() === $client->backchannel_logout_uri)
            ->map(fn (Request $request) => $this->claim($request['logout_token'], 'sid'))
            ->all());
    }

    /** @return list<string> the jti of every logout token sent, in order */
    protected function sentJtis(): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $this->claim($exchange[0]['logout_token'], 'jti'))
            ->all());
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
