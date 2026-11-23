<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * The grant holds the scopes the person's latest sign in to the client
 * granted (handoff 3, assumed choice 19): each sign in replaces them, so a
 * narrower one narrows them. What the directory tells a client by them is
 * in lanyard/directory's LookupTest.
 */
final class GrantedScopesTest extends TestCase
{
    use SignsIn;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
    }

    public function test_each_sign_in_replaces_the_grants_scopes_with_those_it_granted(): void
    {
        $client = $this->registerApp('app');

        $this->signInWith($client, 'openid email profile');
        $this->assertSame(['openid', 'email', 'profile'], $this->grantedScopes($client));

        $this->signInWith($client, 'openid email');
        $this->assertSame(['openid', 'email'], $this->grantedScopes($client));

        $this->signInWith($client, 'openid profile');
        $this->assertSame(['openid', 'profile'], $this->grantedScopes($client), 'Replaced, not added to.');

        $this->signInWith($client, 'openid');
        $this->assertSame(['openid'], $this->grantedScopes($client));
    }

    public function test_only_the_scopes_the_client_is_registered_for_are_granted_and_recorded(): void
    {
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: ['https://app.example/callback'],
            scopes: ['openid', 'email'],
            secret: $this->secretOf('app'),
            access: ClientAccess::Everyone,
        ));

        $this->signInWith($client, 'openid email profile groups');

        $this->assertSame(['openid', 'email'], $this->grantedScopes($client));
    }

    /** The person, signed in to the host, signs in to the client asking for these scopes. */
    private function signInWith(Client $client, string $scope): void
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => $scope,
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query, $location);

        $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk()->assertJsonStructure(['id_token']);
    }

    /** @return mixed the scopes Ada's grant at the client holds */
    private function grantedScopes(Client $client): mixed
    {
        $scopes = DB::table('lanyard_grants')->where(['user_id' => $this->ada->getKey(), 'client_id' => $client->id])->value('scopes');

        return json_decode((string) $scopes, true, flags: JSON_THROW_ON_ERROR);
    }
}
