<?php

namespace Lanyard\Directory\Tests;

use Illuminate\Testing\TestResponse;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Clients\ClientRegistration;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Directory\Tests\Fixtures\User;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Symfony\Component\HttpFoundation\Response;

/** Relying parties signing people in through the fake host, then calling the directory with tokens of their own. */
trait UsesTheDirectory
{
    private const string VERIFIER = 'a-code-verifier-long-enough-for-rfc-7636-forty-three-at-least';

    /** An app registered with both directory scopes and tokens of its own, unless it's told otherwise. */
    protected function registerApp(string $name, bool $withDirectory = true, ?string $sector = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            scopes: [...ClientRegistration::DEFAULT_SCOPES, ...($withDirectory ? ['directory.read', 'directory.invite'] : [])],
            clientCredentials: true,
            sector: $sector,
            secret: $this->secretOf($name),
            access: ClientAccess::Everyone,
        ));
    }

    /** The app admits only those assigned from now on: the members of the group, made here. */
    protected function admitOnlyMembersOf(Client $client, string $group): void
    {
        app(Assignments::class)->setAccess($client, ClientAccess::Assigned, null);
        app(Groups::class)->create($group, null, null);
        app(Assignments::class)->assignGroup($client, $group, null, null);
    }

    /** The person signs in to the app in a browser of their own, which gives them a grant there, and the app their access token. */
    protected function signInTo(Client $client, User $user, string $scope = 'openid email profile'): string
    {
        $this->inABrowserOf($user);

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

        return (string) $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'] ?? '',
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk()->json('access_token');
    }

    protected function inABrowserOf(User $user): static
    {
        $this->asGuest();
        app(FakeHost::class)->signIn($user);

        return $this;
    }

    /** A browser nobody is signed in to, or a server calling the API. */
    protected function asGuest(): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->withoutToken();
    }

    protected function subjectOf(User $user, Client $client): string
    {
        return app(Subjects::class)->of($client, $user);
    }

    protected function clientToken(Client $client): string
    {
        return (string) $this->asGuest()->post(route('lanyard.token'), [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'scope' => 'directory.read directory.invite',
        ])->assertOk()->json('access_token');
    }

    /**
     * @param  list<string>  $subs
     * @return TestResponse<Response>
     */
    protected function lookup(Client $client, array $subs): TestResponse
    {
        return $this->withToken($this->clientToken($client))->getJson(route('lanyard.directory.users', ['sub' => $subs]));
    }

    /** @return TestResponse<Response> */
    protected function invite(Client $client, string $email, string $url): TestResponse
    {
        return $this->withToken($this->clientToken($client))->postJson(route('lanyard.directory.invites'), ['email' => $email, 'invite_url' => $url]);
    }

    private function secretOf(string $name): string
    {
        return str_pad("{$name}-secret", 48, '-');
    }
}
