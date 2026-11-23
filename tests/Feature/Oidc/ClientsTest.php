<?php

namespace Tests\Feature\Oidc;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Lanyard\Models\Client;
use Lanyard\Security\HostResolver;
use Lanyard\Security\SpecialUseAddresses;

/**
 * Registering clients (Lanyard\Clients\Clients, and lanyard:client on top of it):
 * signing people in is all a new client can do, its URIs are checked
 * strictly, and only an admin puts it in a sector, before anyone signs in.
 */
class ClientsTest extends OidcTestCase
{
    public function test_a_new_client_can_only_sign_people_in()
    {
        $client = $this->makeClient('App C', 'https://c.test');

        $this->assertSame(['openid', 'email', 'profile'], $client->scopes);
        $this->assertSame(['authorization_code'], $client->grant_types);
        $this->clientToken($client, 'directory.read')->assertStatus(400)->assertJson(['error' => 'unauthorized_client']);
    }

    public function test_client_credentials_and_the_directory_scopes_are_opt_in()
    {
        $client = $this->makeClient('App C', 'https://c.test', scopes: ['openid', 'directory.read'], clientCredentials: true);

        $this->assertSame(['openid', 'directory.read'], $client->scopes);
        $this->assertSame(['authorization_code', 'client_credentials'], $client->grant_types);
        $this->clientToken($client, 'directory.read')->assertOk();
    }

    public function test_uris_have_to_be_absolute_without_a_fragment_or_credentials()
    {
        $invalid = ['', '/callback', 'c.test/callback', '//c.test/callback', 'https://c.test/callback#', 'https://c.test/callback#top',
            'https://user:password@c.test/callback', 'https://c.test@evil.test/callback', 'https://c.test:99999/callback',
            'ftp://c.test/callback', 'javascript:alert(1)'];

        foreach ($invalid as $uri) {
            foreach (['redirectUris' => [$uri], 'postLogoutRedirectUris' => [$uri], 'backchannelLogoutUri' => $uri] as $argument => $value) {
                $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.test', ...[$argument => $value]), ValidationException::class);
            }
        }

        $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.test', redirectUris: []), ValidationException::class);

        $client = $this->makeClient('App C', 'https://c.test', redirectUris: ['https://c.test/callback?from=idp', 'http://127.0.0.1:8000/callback']);
        $this->assertSame(['https://c.test/callback?from=idp', 'http://127.0.0.1:8000/callback'], $client->redirect_uris);
    }

    public function test_outside_local_and_testing_uris_have_to_be_https_unless_a_redirect_comes_back_to_this_device()
    {
        $this->app->detectEnvironment(fn () => 'production');

        foreach (['http://c.test/callback', 'http://localhost:8000/callback', 'http://127.0.0.2:8000/callback'] as $uri) {
            foreach (['redirectUris' => [$uri], 'postLogoutRedirectUris' => [$uri], 'backchannelLogoutUri' => $uri] as $argument => $value) {
                $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.test', ...[$argument => $value]), ValidationException::class, 'https');
            }
        }

        // A logout token goes server to server: never in the clear.
        foreach (['http://127.0.0.1:8000/backchannel', 'http://[::1]:8000/backchannel'] as $loopback) {
            $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.test', backchannelLogoutUri: $loopback), ValidationException::class, 'https');
        }

        $loopbacks = ['http://127.0.0.1:8000/callback', 'http://[::1]:8000/callback'];
        $client = $this->makeClient('App C', 'https://c.test', redirectUris: ['https://c.test/callback', ...$loopbacks], postLogoutRedirectUris: $loopbacks);

        $this->assertSame(['https://c.test/callback', ...$loopbacks], $client->redirect_uris);
        $this->assertSame($loopbacks, $client->post_logout_redirect_uris);
    }

    public function test_outside_local_and_testing_a_backchannel_uri_cant_be_or_resolve_to_a_special_use_address()
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->resolving([
            'intranet.example.com' => ['10.0.0.5'],
            'metadata.example.com' => ['169.254.169.254'],
            'partly.example.com' => [self::PUBLIC_ADDRESS, 'fd00::5'],
            'nowhere.example.com' => [],
        ]);

        $special = ['127.0.0.1', '127.8.9.10', '[::1]', '0.0.0.0', '10.1.2.3', '172.16.0.1', '192.168.1.1', '100.64.0.1',
            '169.254.169.254', '[fd00:ec2::254]', '[fe80::1]', '[::ffff:127.0.0.1]', '[::ffff:a9fe:a9fe]', '[64:ff9b::a00:5]',
            '192.0.2.1', '224.0.0.1', '255.255.255.255', 'intranet.example.com', 'metadata.example.com', 'partly.example.com'];

        foreach ($special as $host) {
            $this->assertThrows(
                fn () => $this->makeClient('App C', 'https://c.example.com', backchannelLogoutUri: "https://{$host}/backchannel"),
                ValidationException::class,
                'special-use',
            );
        }

        // Public, or not resolving at all yet (nothing to reach; every delivery checks again).
        foreach ([self::PUBLIC_ADDRESS, '[2001:4860:4860::8888]', 'c.example.com', 'nowhere.example.com'] as $host) {
            $uri = "https://{$host}/backchannel";

            $this->assertSame($uri, $this->makeClient('App C', 'https://c.example.com', backchannelLogoutUri: $uri)->backchannel_logout_uri);
        }

        // Only the IdP's own requests: a browser redirect to an intranet app is the browser's to make.
        $intranet = $this->makeClient('Intranet', 'https://intranet.example.com', backchannelLogoutUri: null);
        $this->assertSame(['https://intranet.example.com/callback'], $intranet->redirect_uris);
    }

    public function test_names_are_resolved_as_the_system_resolves_them()
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->app->instance(HostResolver::class, new HostResolver);

        $this->assertContains('127.0.0.1', app(HostResolver::class)->addresses('localhost'));
        $this->assertContains('127.0.0.1', app(HostResolver::class)->addresses('2130706433'), 'A number is an IPv4 address to the resolver, and to curl');
        $this->assertSame([], app(HostResolver::class)->addresses('nowhere.invalid'));

        foreach (['localhost', '2130706433', '0x7f.1'] as $host) {
            $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.example.com', backchannelLogoutUri: "https://{$host}/backchannel"), ValidationException::class, 'special-use');
        }
    }

    public function test_anything_but_an_ip_address_counts_as_special_use()
    {
        foreach (['fe80::1%en0', 'localhost', ''] as $address) {
            $this->assertTrue(SpecialUseAddresses::contains($address), $address);
        }

        $this->assertFalse(SpecialUseAddresses::contains(self::PUBLIC_ADDRESS));
    }

    public function test_locally_and_in_tests_a_backchannel_uri_may_be_on_this_machine()
    {
        $this->resolving(['c.test' => ['127.0.0.1']]);

        foreach (['local', 'testing'] as $environment) {
            $this->app->detectEnvironment(fn () => $environment);

            foreach (['http://c.test/backchannel', 'http://127.0.0.1:8000/backchannel', 'http://[::1]:8000/backchannel'] as $uri) {
                $this->assertSame($uri, $this->makeClient('App C', 'http://c.test', backchannelLogoutUri: $uri)->backchannel_logout_uri);
            }
        }
    }

    public function test_locally_uris_may_be_plain_http()
    {
        $this->app->detectEnvironment(fn () => 'local');

        $client = $this->makeClient('App C', 'http://c.test');

        $this->assertSame(['http://c.test/callback'], $client->redirect_uris);
        $this->assertSame('http://c.test/backchannel', $client->backchannel_logout_uri);
    }

    public function test_a_sector_is_a_host_name_which_no_client_id_can_be()
    {
        foreach (['', 'example', 'Example.com', 'example.com.', 'https://example.com', 'example.com/apps', '-example.com', (string) Str::uuid7()] as $sector) {
            $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.test', sector: $sector), ValidationException::class);
        }

        $this->assertSame('apps.example.co.uk', $this->makeClient('App C', 'https://c.test', sector: 'apps.example.co.uk')->sector);
    }

    public function test_the_sector_can_change_until_someone_signs_in()
    {
        $client = $this->makeClient('App C', 'https://c.test', sector: 'example.com');
        $client = $this->makeClient('App C', 'https://c.test', sector: 'example.org', id: $client->id);
        $this->assertSame('example.org', $client->sector);

        $this->signedIn()->exchange($this->codeFor($client), $client)->assertOk();

        foreach (['example.net', null] as $sector) {
            $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.test', sector: $sector, id: $client->id),
                ValidationException::class, 'The sector can\'t change once someone has signed in to the client.');
        }

        $this->assertSame('example.org', $client->fresh()?->sector);
        $this->assertSame('Renamed', $this->makeClient('Renamed', 'https://c.test', sector: 'example.org', id: $client->id)->name);
    }

    public function test_a_client_without_a_sector_gets_one_only_until_someone_signs_in()
    {
        $this->signedIn()->exchange($this->codeFor())->assertOk();

        $this->assertThrows(fn () => $this->makeClient('App A', 'http://a.test', sector: 'example.com', id: $this->client->id), ValidationException::class);
        $this->assertNull($this->client->fresh()?->sector);
    }

    public function test_a_secret_holds_only_characters_that_form_encoding_leaves_alone()
    {
        // HTTP Basic carries the ID and secret form-encoded (RFC 6749 2.3.1),
        // which league never decodes.
        $encodable = ['abc+def/ghi=jkl+mno/pqr=stu+vwx/yz01234567==', 'a secret of at least forty characters with spaces',
            'a-secret-of-at-least-forty-characters%2Bpercent', 'a-secret-of-at-least-forty-characters~tilde'];

        foreach ($encodable as $secret) {
            $this->assertThrows(fn () => $this->makeClient('App C', 'https://c.test', secret: $secret), ValidationException::class);
        }

        $secret = 'Az09._-'.Str::random(40);
        $client = $this->makeClient('App C', 'https://c.test', scopes: ['openid', 'directory.read'], clientCredentials: true, secret: $secret);

        $this->withBasicAuth(urlencode($client->id), urlencode($secret))
            ->post('/oauth/token', ['grant_type' => 'client_credentials', 'scope' => 'directory.read'])
            ->assertOk();
    }

    public function test_the_command_registers_through_the_api()
    {
        $id = (string) Str::uuid7();
        $options = [
            'name' => 'App C',
            '--id' => $id,
            '--secret' => self::SECRET,
            '--redirect-uri' => ['https://c.test/callback'],
            '--post-logout-redirect-uri' => ['https://c.test/'],
            '--backchannel-logout-uri' => 'https://c.test/backchannel',
            '--scope' => ['openid', 'directory.read'],
            '--client-credentials' => true,
            '--sector' => 'example.com',
            '--pkce-optional' => true,
            '--access' => 'everyone',
        ];

        $this->artisan('lanyard:client', $options)->expectsOutputToContain("OIDC_CLIENT_ID={$id}")->assertSuccessful();

        $client = Client::query()->findOrFail($id);
        $this->assertSame(['App C', ['https://c.test/callback'], ['https://c.test/'], 'https://c.test/backchannel', ['openid', 'directory.read'], ['authorization_code', 'client_credentials'], 'example.com', false],
            [$client->name, $client->redirect_uris, $client->post_logout_redirect_uris, $client->backchannel_logout_uri, $client->scopes, $client->grant_types, $client->sector, $client->require_pkce]);

        $this->signedIn()->exchange($this->codeFor($client), $client)->assertOk();

        $this->artisan('lanyard:client', [...$options, '--sector' => 'example.org'])
            ->expectsOutputToContain('The sector can\'t change once someone has signed in to the client.')
            ->assertFailed();
    }

    public function test_the_command_gives_a_new_client_the_least_and_shows_its_new_secret()
    {
        $this->artisan('lanyard:client', ['name' => 'App C', '--redirect-uri' => ['https://c.test/callback']])
            ->expectsOutputToContain('OIDC_CLIENT_SECRET=')
            ->assertSuccessful();

        $client = Client::query()->where('name', 'App C')->sole();
        $this->assertSame([['openid', 'email', 'profile'], ['authorization_code'], null, true], [$client->scopes, $client->grant_types, $client->sector, $client->require_pkce]);
    }

    private function clientToken(Client $client, string $scope): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => self::SECRET,
            'scope' => $scope,
        ]);
    }
}
