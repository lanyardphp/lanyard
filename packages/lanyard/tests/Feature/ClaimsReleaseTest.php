<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\ClaimsResolver;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Signing\Tokens;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * What UserClaims releases from the host's resolver and a stored claims
 * request: only claims a scope lists, while the client is registered for
 * that scope as it is now, and never a protocol claim.
 */
final class ClaimsReleaseTest extends TestCase
{
    use SignsIn;

    /** The claims an ID token carries that aren't the person's. */
    private const array PROTOCOL = ['iss', 'jti', 'aud', 'iat', 'exp', 'nbf', 'auth_time', 'acr', 'amr', 'sid', 'azp', 'sub', 'nonce'];

    private const array UNLISTED = ['email' => null, 'name' => null, 'phone_number' => null, 'employee_id' => null, 'acr' => null];

    public function test_a_resolver_value_no_scope_lists_never_goes_out_and_never_replaces_a_protocol_claim(): void
    {
        $this->app->bind(ClaimsResolver::class, fn () => new class implements ClaimsResolver
        {
            public function claims(Authenticatable $user, Client $client, array $scopes): array
            {
                return ['email' => 'ada@example.test', 'name' => 'Ada', 'phone_number' => '+15550100', 'employee_id' => 'E-1',
                    'acr' => 'resolver-acr', 'amr' => ['resolver'], 'sid' => 'resolver-sid', 'azp' => 'resolver-azp', 'sub' => 'raw-user-'.$user->getAuthIdentifier()];
            }
        });
        $this->host()->signIn(User::fixture('Ada'));
        $asked = ['id_token' => [...self::UNLISTED, 'amr' => null, 'sid' => null, 'azp' => null], 'userinfo' => [...self::UNLISTED, 'sub' => null]];

        foreach (['first party' => true, 'third party' => false] as $kind => $firstParty) {
            $client = $this->register($firstParty ? 'own' : 'partner', ['openid']);
            app(Clients::class)->setFirstParty($client, $firstParty);
            $client = $client->fresh();

            $tokens = $this->authorizeAndRedeem($client, 'openid', $asked, consent: ! $firstParty);
            $idToken = $this->idTokenClaims($tokens['id_token']);
            $userinfo = $this->withToken($tokens['access_token'])->getJson(route('lanyard.userinfo'))->assertOk()->json();

            $this->assertSame([], array_diff_key($idToken, array_flip(self::PROTOCOL)), $kind);
            $this->assertSame(['sub' => $idToken['sub']], $userinfo, $kind);
            $this->assertSame(['low', ['pwd'], $client->id], [$idToken['acr'], $idToken['amr'], $idToken['azp']], $kind);
            $this->assertNotSame('resolver-sid', $idToken['sid'], $kind);
            $stored = AccessToken::query()->where('client_id', $client->id)->sole()->claims_request;
            // In key order: MySQL's JSON column keeps an object's keys sorted, not as written.
            $storedNames = array_map(fn (array $member) => collect($member)->keys()->sort()->values()->all(), $stored ?? []);
            ksort($storedNames);
            $this->assertSame(['id_token' => ['acr'], 'userinfo' => ['acr', 'sub']], $storedNames, "{$kind}: only sub and acr, which Lanyard checks, are stored");
        }
    }

    public function test_a_mapped_claim_comes_only_from_its_path_and_a_forced_protocol_or_standard_name_in_the_map_changes_nothing(): void
    {
        $this->app->bind(ClaimsResolver::class, fn () => new class implements ClaimsResolver
        {
            public function claims(Authenticatable $user, Client $client, array $scopes): array
            {
                return ['email' => 'ada@example.test', 'name' => 'Ada', 'department' => 'resolver-department', 'acr' => 'resolver-acr'];
            }
        });
        $client = $this->register('hr', ['openid', 'email', 'profile']);
        // Written straight to the row: Clients::mapClaims() refuses acr and email, and checks the path.
        $client->forceFill(['claim_map' => ['department' => 'no_such_attribute', 'acr' => 'email', 'email' => 'no_such_attribute']])->save();
        $this->host()->signIn(User::fixture('Ada'));

        $ask = ['email' => null, 'name' => null, 'department' => null, 'acr' => null];
        $tokens = $this->authorizeAndRedeem($client->fresh(), 'openid profile', ['id_token' => $ask, 'userinfo' => $ask]);
        $idToken = $this->idTokenClaims($tokens['id_token']);

        $this->assertSame(['email' => 'ada@example.test', 'name' => 'Ada'], $this->personal($tokens['id_token']), 'email is still the email scope\'s, from the resolver');
        $this->assertSame('low', $idToken['acr']);
        $this->assertSame(['email' => 'ada@example.test', 'name' => 'Ada'], $this->userinfo($tokens['access_token']));
    }

    public function test_a_stored_claims_request_stops_releasing_claims_once_the_client_loses_their_scopes(): void
    {
        $client = $this->register('crm', ['openid', 'email', 'profile', 'groups']);
        app(Clients::class)->setRefreshTokens($client, true);
        $bob = User::fixture('Bob');
        app(Groups::class)->create('eng', null, null);
        app(Assignments::class)->assignGroup($client, 'eng', null, null);
        app(Members::class)->add('eng', $bob->email, null, null);
        $this->host()->signIn($bob);

        $ask = ['email' => null, 'groups' => null, 'name' => null];
        $signedIn = $this->authorizeAndRedeem($client, 'openid email profile groups', ['id_token' => $ask, 'userinfo' => $ask]);
        $this->assertSame(['email', 'name', 'groups'], array_keys($this->personal($signedIn['id_token'])));
        $this->assertSame(['email', 'email_verified', 'name', 'updated_at', 'groups'], array_keys($this->userinfo($signedIn['access_token'])));

        $this->register('crm', ['openid'], $client->id);
        $client = $client->fresh();
        $this->travel(1)->minutes();

        $this->assertSame([], $this->userinfo($signedIn['access_token']), 'The access token issued before.');
        $this->assertSame([], $this->userinfo($signedIn['access_token'], post: true), 'The same, posted.');

        $refreshed = $this->refresh($client, $signedIn['refresh_token']);
        $this->assertSame([], $this->personal($refreshed['id_token']));
        $this->assertSame([], $this->userinfo($refreshed['access_token']));
    }

    public function test_a_third_partys_stored_claims_request_releases_only_claims_of_scopes_still_registered_and_granted(): void
    {
        $client = $this->register('partner', ['openid', 'email', 'profile']);
        app(Clients::class)->setFirstParty($client, false);
        app(Clients::class)->setRefreshTokens($client, true);
        $client = $client->fresh();
        $this->host()->signIn(User::fixture('Ada'));

        $ask = ['email' => null, 'name' => null];
        $tokens = $this->authorizeAndRedeem($client, 'openid email profile', ['id_token' => $ask, 'userinfo' => $ask], consent: true);
        $this->assertSame(['email', 'name'], array_keys($this->personal($tokens['id_token'])));

        $this->register('partner', ['openid', 'email'], $client->id);
        $client = $client->fresh();
        $this->travel(1)->minutes();

        $this->assertSame(['email', 'email_verified'], array_keys($this->userinfo($tokens['access_token'])), 'No name: profile is no longer registered.');

        $refreshed = $this->refresh($client, $tokens['refresh_token']);
        $this->assertSame(['email'], array_keys($this->personal($refreshed['id_token'])));
        $this->assertSame(['email', 'email_verified'], array_keys($this->userinfo($refreshed['access_token'], post: true)));
    }

    /** @param  list<string>  $scopes */
    private function register(string $name, array $scopes, ?string $id = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            scopes: $scopes,
            secret: $this->secretOf($name),
            access: ClientAccess::Everyone,
            id: $id,
        ));
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private function authorizeAndRedeem(Client $client, string $scope, array $claims, bool $consent = false): array
    {
        $response = $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => $scope,
            'state' => 'the-state',
            'claims' => json_encode($claims, JSON_THROW_ON_ERROR),
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]));

        if ($consent) {
            $html = (string) $response->assertOk()->getContent();
            $this->assertSame(1, preg_match('/<form method="post" action="'.preg_quote(e(route('lanyard.consent')), '/').'"[^>]*>(.*?)<\/form>/s', $html, $form));
            preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form[1] ?? '', $inputs, PREG_SET_ORDER);
            $fields = collect($inputs)->mapWithKeys(fn (array $input) => [html_entity_decode($input[1]) => html_entity_decode($input[2], ENT_QUOTES | ENT_HTML5)])->all();
            $back = $this->post(route('lanyard.consent'), [...$fields, 'decision' => 'approve'])->assertStatus(303);
            $response = $this->get((string) $back->headers->get('Location'));
        }

        parse_str((string) parse_url((string) $response->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);
        $code = $query['code'] ?? null;
        $this->assertIsString($code);

        return $this->redeem($client, $code)->assertOk()->json();
    }

    /** @return array<string, mixed> */
    private function refresh(Client $client, string $refreshToken): array
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
        ])->assertOk()->json();
    }

    /** @return array<string, mixed> */
    private function idTokenClaims(mixed $jwt): array
    {
        $this->assertIsString($jwt);
        $claims = app(Tokens::class)->readHint($jwt);
        $this->assertNotNull($claims, 'Signed by the IdP.');

        return $claims;
    }

    /** @return array<string, mixed> the ID token's claims about the person */
    private function personal(mixed $jwt): array
    {
        return array_diff_key($this->idTokenClaims($jwt), array_flip(self::PROTOCOL));
    }

    /** @return array<string, mixed> userinfo's answer but sub */
    private function userinfo(string $accessToken, bool $post = false): array
    {
        $response = $post ? $this->withToken($accessToken)->postJson(route('lanyard.userinfo')) : $this->withToken($accessToken)->getJson(route('lanyard.userinfo'));

        return array_diff_key($response->assertOk()->json(), ['sub' => true]);
    }
}
