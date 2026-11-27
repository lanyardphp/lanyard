<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Clients\MetadataDocuments;
use Lanyard\Clients\Resources;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Signing\Tokens;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\AnswersOverTheWire;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Clients known by the URL of their metadata document
 * (draft-ietf-oauth-client-id-metadata-document-03): every refusal, the cache's
 * lifetime on Carbon's clock, the row the document makes, the resource it has
 * to name at authorize, and discovery.
 */
final class MetadataDocumentsTest extends TestCase
{
    use AnswersOverTheWire;
    use RunsCommands;
    use SignsIn;

    private const string URL = 'https://agent.example/oauth/client.json';

    private const string RESOURCE = 'https://app.example/mcp';

    private const int MINIMUM = 300;

    private const int MAXIMUM = 3600;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        config([
            'lanyard.client_metadata_documents.enabled' => true,
            'lanyard.client_metadata_documents.allowed_hosts' => ['agent.example'],
            'lanyard.client_metadata_documents.min_cache_seconds' => self::MINIMUM,
            'lanyard.client_metadata_documents.max_cache_seconds' => self::MAXIMUM,
        ]);
    }

    public function test_a_document_makes_a_public_third_party_client_open_to_everyone_in_the_sector_of_its_url(): void
    {
        $this->serve(self::document(), headers: ['Cache-Control' => 'public, max-age=600']);

        $client = $this->find();

        $this->assertNotNull($client);
        $this->assertTrue($client->metadata_document);
        $this->assertNull($client->secret);
        $this->assertFalse($client->confidential());
        $this->assertFalse($client->first_party);
        $this->assertSame(ClientAccess::Everyone, $client->access);
        $this->assertNull($client->sector);
        $this->assertSame(self::URL, $client->subjectSector());
        $this->assertSame('Agent', $client->name);
        $this->assertSame(['https://agent.example/callback', 'http://127.0.0.1/callback'], $client->redirect_uris);
        $this->assertSame(['authorization_code'], $client->grant_types);
        $this->assertSame(['openid', 'mcp:use'], $client->scopes);
        $this->assertSame(now()->getTimestamp(), $client->metadata_document_fetched_at?->getTimestamp());
        $this->assertSame(now()->addSeconds(600)->getTimestamp(), $client->metadata_document_expires_at?->getTimestamp(), 'Its max-age, between the minimum and the maximum.');
        $this->assertSame(1, Client::query()->count());
    }

    public function test_it_is_fetched_with_accept_json_uncompressed_without_redirects_within_5_kb_and_a_short_timeout(): void
    {
        Http::fake(function (Request $request, array $options) {
            $this->assertSame('GET', $request->method());
            $this->assertSame(self::URL, $request->url());
            $this->assertTrue($request->hasHeader('Accept', 'application/json'));
            $this->assertTrue($request->hasHeader('Accept-Encoding', 'identity'), 'Asked for uncompressed, as it is never inflated.');
            $this->assertFalse($options['decode_content']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($options['progress'](MetadataDocuments::MAX_BYTES + 1, 0), 'An announced size over the limit stops it.');
            $this->assertTrue($options['progress'](0, MetadataDocuments::MAX_BYTES + 1), 'So does reading past it.');
            $this->assertFalse($options['progress'](MetadataDocuments::MAX_BYTES, MetadataDocuments::MAX_BYTES));
            // Guzzle 7 reads on whatever progress answers: the sink takes nothing past the limit, which stops curl.
            $this->assertSame(MetadataDocuments::MAX_BYTES, $options['sink']->write(str_repeat('x', MetadataDocuments::MAX_BYTES)));
            $this->assertSame(0, $options['sink']->write('x'), 'Writing past the limit stops it on any Guzzle.');
            $this->assertLessThanOrEqual(5, $options['timeout']);

            return Http::response(self::document());
        });

        $this->assertNotNull($this->find());
        Http::assertSentCount(1);
    }

    public function test_the_refresh_token_grant_only_when_the_document_lists_it(): void
    {
        $this->serve(self::document(['grant_types' => ['authorization_code', 'refresh_token', 'client_credentials', 'implicit']]));
        $this->assertSame(['authorization_code', 'refresh_token'], $this->find()?->grant_types);

        $this->serve(self::document(['grant_types' => null]), url: 'https://agent.example/plain.json', clientId: 'https://agent.example/plain.json');
        $this->assertSame(['authorization_code'], $this->find('https://agent.example/plain.json')?->grant_types, 'Without grant_types: the code grant.');
    }

    public function test_its_name_is_its_host_when_the_document_gives_none(): void
    {
        $this->serve(self::document(['client_name' => null]));

        $this->assertSame('agent.example', $this->find()?->name);
    }

    public function test_outside_local_and_testing_nothing_is_sent_once_the_connection_turns_out_to_reach_a_special_use_address(): void
    {
        $this->app?->detectEnvironment(fn () => 'production');
        Http::fake(function (Request $request, array $options) {
            // What curl does once connected (PublicConnection): ask, and abort before sending.
            $this->assertSame(CURL_PREREQFUNC_ABORT, $options['curl'][CURLOPT_PREREQFUNCTION](curl_init(), '10.0.0.7'));

            return Http::failedConnection('cURL error 42: operation aborted by pre-request callback');
        });
        $log = Log::spy();

        $this->assertNull($this->find());
        $this->assertSame(0, Client::query()->count());
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, '10.0.0.7, a special-use address'));
    }

    public function test_on_a_real_connection_curl_takes_the_options_and_nothing_is_sent_to_a_special_use_address(): void
    {
        // Fakes never reach curl, whose Guzzle handler refuses options outside its allow-list.
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($listener);
        $port = (int) parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
        Http::allowStrayRequests();
        $this->app?->detectEnvironment(fn () => 'production');
        $log = Log::spy();

        $this->assertNull(app(MetadataDocuments::class)->fetch("http://localhost:{$port}/client.json"));

        $log->shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'a special-use address'));
        $connection = stream_socket_accept($listener, 1);
        $this->assertNotFalse($connection, 'curl never connected');
        stream_set_timeout($connection, 1);
        $this->assertSame('', stream_get_contents($connection), 'The request was sent');
    }

    public function test_on_a_real_connection_an_error_answer_over_5_kb_is_refused_not_thrown(): void
    {
        // Fakes never reach curl, whose aborted read of an error answer Laravel throws as a RequestException.
        $server = proc_open([PHP_BINARY, '-r', <<<'PHP'
            $listener = stream_socket_server('tcp://127.0.0.1:0');
            echo parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT), "\n";
            $connection = stream_socket_accept($listener, 10);
            fread($connection, 8192);
            @fwrite($connection, "HTTP/1.1 404 Not Found\r\nContent-Type: text/html\r\nContent-Length: 20000\r\nConnection: close\r\n\r\n".str_repeat('x', 20000));
            PHP], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($server);
        $port = (int) fgets($pipes[1]);
        Http::allowStrayRequests();
        $log = Log::spy();

        try {
            $this->assertNull(app(MetadataDocuments::class)->fetch("http://127.0.0.1:{$port}/client.json"));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $log->shouldHaveReceived('warning')->with("Lanyard refused the client metadata document at http://127.0.0.1:{$port}/client.json: it answered 404, not 200 (redirects aren't followed).");
    }

    public function test_on_a_real_connection_a_compressed_document_is_never_inflated_past_5_kb(): void
    {
        // About a kilobyte as sent, a mebibyte inflated: curl isn't asked to inflate it, so it stays a kilobyte, which isn't JSON.
        $inflated = (string) gzencode(str_repeat(' ', 1 << 20), 9);
        $this->assertLessThan(MetadataDocuments::MAX_BYTES, strlen($inflated));
        [$server, $port] = $this->answeringOnce(self::rawAnswer('200 OK', $inflated, "Content-Encoding: gzip\r\n"));
        $sizes = [];
        $this->recordBufferedSizes($sizes);
        $log = Log::spy();

        try {
            $this->assertNull(app(MetadataDocuments::class)->fetch("http://127.0.0.1:{$port}/client.json"));
        } finally {
            proc_close($server);
        }

        $this->assertSame([strlen($inflated)], $sizes, 'The answer was inflated');
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'it isn\'t a JSON object of at most 5120 bytes'));
    }

    public function test_a_redirect_is_refused_never_followed(): void
    {
        Http::fake([
            self::URL => Http::response('', 302, ['Location' => 'https://agent.example/elsewhere.json']),
            'https://agent.example/elsewhere.json' => Http::response(self::document()),
        ]);

        $this->assertNull($this->find());
        Http::assertSentCount(1);
        $this->assertSame(0, Client::query()->count());
    }

    public function test_a_document_of_exactly_5_kb_is_read_and_one_byte_more_is_refused(): void
    {
        $this->serve(self::padded(MetadataDocuments::MAX_BYTES));
        $this->assertNotNull($this->find());

        $this->serve(self::padded(MetadataDocuments::MAX_BYTES + 1, 'https://agent.example/big.json'), url: 'https://agent.example/big.json');
        $this->assertNull($this->find('https://agent.example/big.json'));
        $this->assertSame(1, Client::query()->count());
    }

    /** @param  array<string, mixed>|string  $body */
    #[DataProvider('refusedDocuments')]
    public function test_a_document_that_doesnt_hold_up_is_refused(array|string $body, int $status = 200): void
    {
        $this->serve($body, $status);

        $this->assertNull($this->find());
        Http::assertSentCount(1);
        $this->assertSame(0, Client::query()->count());
    }

    /** @return array<string, array{0: array<string, mixed>|string, 1?: int}> */
    public static function refusedDocuments(): array
    {
        return [
            'an error' => [self::document(), 500],
            'another success than 200' => [self::document(), 203],
            'not JSON' => ['<html>an agent</html>'],
            'a JSON string' => ['"'.self::URL.'"'],
            'a mismatched client_id' => [self::document(['client_id' => 'https://agent.example/oauth/other.json'])],
            'the client_id in other case' => [self::document(['client_id' => 'https://agent.example/oauth/Client.json'])],
            'no client_id' => [self::document(['client_id' => null])],
            'a shared-secret method' => [self::document(['token_endpoint_auth_method' => 'client_secret_basic'])],
            'a shared-secret method among those supported' => [self::document(['token_endpoint_auth_method' => null, 'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post']])],
            'a method other than none' => [self::document(['token_endpoint_auth_method' => 'private_key_jwt'])],
            'a secret' => [self::document(['client_secret' => 'a-secret-anyone-can-read'])],
            'no redirect URIs' => [self::document(['redirect_uris' => []])],
            'a redirect URI that isn\'t a string' => [self::document(['redirect_uris' => [['https://agent.example/callback']]])],
            // Held to an operator's rule (ClientRegistrations::redirectUriRules()): league matches it exactly, and pages link to it.
            'a javascript: redirect URI among good ones' => [self::document(['redirect_uris' => ['https://agent.example/callback', 'javascript:alert(document.domain)//']])],
            'a private-use scheme redirect URI' => [self::document(['redirect_uris' => ['com.example.agent:/callback']])],
            'a redirect URI with a fragment' => [self::document(['redirect_uris' => ['https://agent.example/callback#fragment']])],
            'a redirect URI with credentials' => [self::document(['redirect_uris' => ['https://ada:secret@agent.example/callback']])],
            'a redirect URI with a backslash' => [self::document(['redirect_uris' => ['https://evil.example\\@agent.example/callback']])],
            'an empty name' => [self::document(['client_name' => ''])],
        ];
    }

    public function test_outside_local_and_testing_a_redirect_uri_is_https_or_http_on_a_loopback_ip_as_an_operators_is(): void
    {
        $this->app?->detectEnvironment(fn () => 'production');
        Http::fakeSequence(self::URL)
            ->push(self::document(['redirect_uris' => ['http://agent.example/callback']]))
            ->push(self::document(['redirect_uris' => ['http://[::ffff:127.0.0.1]/callback']]))
            ->push(self::document());

        $this->assertNull($this->find(), 'Plain http to another host.');
        $this->assertNull($this->find(), 'A loopback address other than 127.0.0.1 or [::1].');
        $this->assertSame(['https://agent.example/callback', 'http://127.0.0.1/callback'], app(Clients::class)->find(self::URL)?->redirect_uris);
    }

    public function test_without_an_authentication_method_it_is_none(): void
    {
        $this->serve(self::document(['token_endpoint_auth_method' => null, 'token_endpoint_auth_methods_supported' => ['none']]));

        $this->assertNotNull($this->find(), 'Draft-03 section 5: never RFC 7591\'s default, client_secret_basic.');
    }

    public function test_why_a_document_is_refused_is_logged(): void
    {
        $this->serve(self::document(['client_id' => 'https://agent.example/oauth/other.json']));
        $log = Log::spy();

        $this->find();

        $log->shouldHaveReceived('warning')->with('Lanyard refused the client metadata document at '.self::URL.': its client_id isn\'t its URL.');
    }

    #[DataProvider('badUrls')]
    public function test_a_client_id_that_isnt_a_url_draft_03_allows_is_no_client_and_nothing_is_fetched(string $url): void
    {
        Http::fake();

        $this->assertFalse(MetadataDocuments::isClientIdUrl($url));
        $this->assertNull($this->find($url));
        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function badUrls(): array
    {
        return [
            'http' => ['http://agent.example/oauth/client.json'],
            'no path' => ['https://agent.example'],
            'the path /' => ['https://agent.example/'],
            'a fragment' => ['https://agent.example/oauth/client.json#agent'],
            'an empty fragment' => ['https://agent.example/oauth/client.json#'],
            'a user name' => ['https://ada@agent.example/oauth/client.json'],
            'a user name and password' => ['https://ada:secret@agent.example/oauth/client.json'],
            'a dot segment' => ['https://agent.example/oauth/./client.json'],
            'a double-dot segment' => ['https://agent.example/oauth/../client.json'],
            'an encoded double-dot segment' => ['https://agent.example/oauth/%2E%2e/client.json'],
            'a space' => ['https://agent.example/oauth/client .json'],
            'over 255 characters' => ['https://agent.example/'.str_repeat('a', 256 - strlen('https://agent.example/'))],
        ];
    }

    public function test_a_client_id_of_255_characters_with_a_port_and_a_query_is_fetched(): void
    {
        $url = 'https://agent.example:8443/client.json?v=';
        $url .= str_repeat('1', 255 - strlen($url));
        $this->serve(self::document(), url: $url, clientId: $url);

        $this->assertSame($url, $this->find($url)?->id);
    }

    #[DataProvider('hostsNotAllowed')]
    public function test_a_host_not_allowed_is_no_client_and_nothing_is_fetched(string $url): void
    {
        Http::fake();

        $this->assertNull($this->find($url));
        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function hostsNotAllowed(): array
    {
        return [
            'another host' => ['https://evil.example/oauth/client.json'],
            'a subdomain' => ['https://evil.agent.example/oauth/client.json'],
            'a longer host ending in it' => ['https://agent.example.evil.example/oauth/client.json'],
            'the loopback address' => ['https://127.0.0.1/oauth/client.json'],
        ];
    }

    public function test_while_disabled_no_document_is_fetched_and_discovery_doesnt_offer_them(): void
    {
        config(['lanyard.client_metadata_documents.enabled' => false]);
        Http::fake();

        $this->assertNull($this->find());
        Http::assertNothingSent();
        $this->getJson('/.well-known/openid-configuration')->assertOk()->assertJsonMissingPath('client_id_metadata_document_supported');
    }

    public function test_discovery_offers_them_while_enabled(): void
    {
        $this->getJson('/.well-known/openid-configuration')->assertJsonPath('client_id_metadata_document_supported', true);
    }

    public function test_a_stored_document_client_is_refused_once_disabled_or_its_host_no_longer_allowed(): void
    {
        $this->serve(self::document());
        $this->assertNotNull($this->find());

        config(['lanyard.client_metadata_documents.enabled' => false]);
        $this->assertNull($this->find(), 'Disabled.');

        config(['lanyard.client_metadata_documents.enabled' => true, 'lanyard.client_metadata_documents.allowed_hosts' => ['other.example']]);
        $this->assertNull($this->find(), 'Its host no longer allowed.');

        config(['lanyard.client_metadata_documents.allowed_hosts' => ['other.example', 'AGENT.example']]);
        $this->assertNotNull($this->find(), 'Allowed again, without regard to case: its stored document.');
        Http::assertSentCount(1);
    }

    public function test_a_revoked_document_client_stays_revoked_and_isnt_fetched_again(): void
    {
        $this->serve(self::document());
        $this->find()?->forceFill(['revoked' => true])->save();

        $this->travel(self::MAXIMUM + 1)->seconds();

        $this->assertNull($this->find());
        Http::assertSentCount(1);
        $this->assertTrue(Client::query()->sole()->revoked);
    }

    public function test_a_document_client_retired_while_its_document_is_fetched_again_stays_retired(): void
    {
        $fetches = 0;
        Http::fake([self::URL => function () use (&$fetches) {
            if (++$fetches === 2) {
                app(Clients::class)->retire(Client::query()->sole());
            }

            return Http::response(self::document());
        }]);
        $this->assertNotNull($this->find());

        $this->travel(self::MAXIMUM + 1)->seconds();

        $this->assertNull($this->find());
        Http::assertSentCount(2);
        $this->assertTrue(Client::query()->sole()->revoked);
    }

    public function test_it_never_touches_a_client_it_didnt_store_and_registration_refuses_a_url_as_id(): void
    {
        Http::fake();
        Client::query()->forceCreate([
            'id' => self::URL,
            'name' => 'Stored',
            'secret' => null,
            'redirect_uris' => ['https://agent.example/callback'],
            'post_logout_redirect_uris' => [],
            'grant_types' => ['authorization_code'],
            'scopes' => ['openid'],
        ]);
        $before = Client::query()->sole()->getAttributes();
        $this->travel(self::MAXIMUM + 1)->seconds();

        $this->assertSame('Stored', $this->find()?->name);
        config(['lanyard.client_metadata_documents.enabled' => false]);
        $this->assertSame('Stored', $this->find()->name, 'Found as before, the feature on or off.');
        Http::assertNothingSent();
        $this->assertSame($before, Client::query()->sole()->getAttributes());

        try {
            app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'agent', redirectUris: ['https://agent.example/callback'], id: 'https://agent.example/oauth/mine.json'));
            $this->fail('A URL registered as a client ID.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('id', $exception->errors());
        }
    }

    public function test_an_id_matching_a_stored_one_only_without_regard_to_case_isnt_that_client(): void
    {
        $this->serve(self::document());
        $this->assertNotNull($this->find());
        Http::fake(['*' => Http::response('', 404)]);

        $this->assertNull($this->find('https://agent.example/oauth/Client.json'));
        $this->assertSame([self::URL], Client::query()->pluck('id')->all());
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('heldToTheMinimum')]
    public function test_a_document_is_kept_at_least_the_minimum(array $headers): void
    {
        $this->serve(self::document(), headers: $headers);
        $this->find();

        $this->travel(self::MINIMUM - 1)->seconds();
        $this->assertNotNull($this->find());
        Http::assertSentCount(1);

        $this->travel(1)->second();
        $this->assertNotNull($this->find());
        Http::assertSentCount(2);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function heldToTheMinimum(): array
    {
        return [
            'no Cache-Control' => [[]],
            'a shorter max-age' => [['Cache-Control' => 'max-age=10']],
            'no-store' => [['Cache-Control' => 'no-store']],
            'no-cache beside a max-age' => [['Cache-Control' => 'no-cache, max-age=600']],
            'a max-age that isn\'t a number' => [['Cache-Control' => 'max-age=soon']],
        ];
    }

    public function test_a_document_is_kept_at_most_the_maximum_and_fetched_again_after(): void
    {
        Http::fakeSequence(self::URL)
            ->push(self::document(), 200, ['Cache-Control' => 'max-age=31536000'])
            ->push(self::document(['client_name' => 'Agent 2', 'grant_types' => ['authorization_code', 'refresh_token']]));
        $this->find();

        $this->travel(self::MAXIMUM - 1)->seconds();
        $this->assertSame('Agent', $this->find()?->name);
        Http::assertSentCount(1);

        $this->travel(1)->second();
        $client = app(Clients::class)->find(self::URL);
        Http::assertSentCount(2);
        $this->assertNotNull($client);
        $this->assertSame('Agent 2', $client->name);
        $this->assertSame(['authorization_code', 'refresh_token'], $client->grant_types);
        $this->assertSame(now()->getTimestamp(), $client->metadata_document_fetched_at?->getTimestamp());
        $this->assertSame(1, Client::query()->count());
    }

    /**
     * Stored the way an operator's public client is (Clients::store()): no
     * secret of any kind, PKCE always. Its refresh tokens follow its
     * document under refresh tokens' rules: a document that drops the grant
     * revokes those it holds, so none works again if it comes back.
     */
    public function test_it_is_stored_as_a_public_client_and_its_refresh_tokens_follow_its_document(): void
    {
        Http::fakeSequence(self::URL)
            ->push(self::document(['grant_types' => ['authorization_code', 'refresh_token']]))
            ->push(self::document());
        $client = $this->find();
        $this->assertNotNull($client);
        $this->assertSame([null, null, null, true], [$client->secret, $client->previous_secret, $client->previous_secret_expires_at, $client->require_pkce]);
        $this->assertTrue($client->handlesGrant('refresh_token'));
        (new RefreshToken)->forceFill(['id' => 'a-refresh-token', 'access_token_id' => 'an-access-token', 'client_id' => self::URL, 'revoked' => false, 'expires_at' => now()->addDay()])->save();

        $this->travel(self::MINIMUM)->seconds();

        $this->assertSame(['authorization_code'], $this->find()?->grant_types);
        $this->assertTrue(RefreshToken::query()->sole()->revoked);
    }

    /** An operator's change would only seem to hold: consent goes by the host, and the next fetch writes both back. */
    public function test_whether_it_is_first_party_and_gets_refresh_tokens_is_its_documents_to_say_not_an_operators(): void
    {
        $this->serve(self::document());
        $client = $this->find();
        $this->assertNotNull($client);

        foreach (['first party' => fn () => app(Clients::class)->setFirstParty($client, true), 'refresh tokens' => fn () => app(Clients::class)->setRefreshTokens($client, true)] as $setting => $change) {
            try {
                $change();
                $this->fail("An operator set its {$setting}.");
            } catch (ValidationException) {
            }
        }

        [$exitCode, $lines] = $this->runCommand('lanyard:client-settings', ['client-id' => self::URL, '--first-party' => true, '--no-refresh-tokens' => true]);
        $this->assertSame(1, $exitCode);
        $this->assertSame(['ERROR  "Agent" is known by its metadata document, whose grant_types say whether it gets refresh tokens.'], $lines);
        [$exitCode, $lines] = $this->runCommand('lanyard:client-settings', ['client-id' => self::URL, '--first-party' => true]);
        $this->assertSame(1, $exitCode);
        $this->assertSame(['ERROR  "Agent" is known by its metadata document, so it is always third party: each person is asked to consent.'], $lines);
        $this->assertSame([false, ['authorization_code']], [Client::query()->sole()->first_party, Client::query()->sole()->grant_types]);
    }

    public function test_errors_and_documents_that_dont_hold_up_are_never_kept(): void
    {
        Http::fakeSequence(self::URL)
            ->push('', 503)
            ->push(self::document(['client_id' => 'https://agent.example/oauth/other.json']))
            ->push(self::document());

        $this->assertNull($this->find());
        $this->assertNull($this->find());
        $this->assertNotNull($this->find());
        Http::assertSentCount(3);
    }

    public function test_a_stored_client_whose_document_fails_when_fetched_again_is_refused_until_it_is_fetched(): void
    {
        Http::fakeSequence(self::URL)
            ->push(self::document())
            ->push('', 503)
            ->push(self::document());
        $this->find();
        $this->travel(self::MINIMUM)->seconds();

        $this->assertNull($this->find());
        $this->assertNotNull($this->find(), 'The failure wasn\'t kept.');
        Http::assertSentCount(3);
    }

    /**
     * The token endpoint's throttle reads the stored row, never fetching: a
     * client that isn't stored can't authenticate there (an agent's row is
     * stored at authorize), so an address over its failure limit is refused
     * before anything is fetched for it, and a stored document client is a
     * public client, never held to that limit.
     */
    public function test_the_token_and_revocation_endpoints_fetch_a_document_once_and_not_for_an_address_over_its_failure_limit(): void
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 1]);
        Http::fake([
            self::URL => Http::sequence()->push('', 503)->push(self::document()),
            '*' => Http::response('', 503),
        ]);

        $this->post(route('lanyard.token'), $this->redemption(self::URL))->assertUnauthorized();
        Http::assertSentCount(1);

        $this->post(route('lanyard.token'), $this->redemption('https://agent.example/other.json'))->assertTooManyRequests();
        $this->post(route('lanyard.revoke'), ['token' => 'a-token', 'client_id' => 'https://agent.example/third.json'])->assertTooManyRequests();
        Http::assertSentCount(1);

        $this->assertNotNull($this->find());
        $this->post(route('lanyard.token'), $this->redemption(self::URL))->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        Http::assertSentCount(2);
    }

    /**
     * Anyone can name a client at authorize and logout without
     * authenticating, and a failed fetch is never kept, so the fetches those
     * requests make count against their address: past the limit the browser
     * gets a page saying so (429, Retry-After) and nothing is fetched. A
     * stored client whose document is kept costs no fetch and isn't counted,
     * another address isn't held back, and a minute later the address may
     * fetch again.
     */
    public function test_at_authorize_and_logout_the_fetches_an_address_makes_are_limited_and_past_that_it_gets_a_page_saying_so(): void
    {
        config(['lanyard.rate_limits.metadata_document_fetches_per_address_per_minute' => 2]);
        $this->serve(self::document());
        $this->assertNotNull($this->find());
        Http::fake(['*' => Http::response('', 404)]); // a new fake forgets what was sent

        $this->get($this->authorizeUrl(['client_id' => 'https://agent.example/one.json']))->assertUnauthorized();
        $this->get(route('lanyard.logout', ['client_id' => 'https://agent.example/two.json']))->assertRedirect();
        Http::assertSentCount(2);

        $this->get(route('lanyard.logout', ['client_id' => self::URL]))->assertRedirect();
        Http::assertSentCount(2);

        $this->get($this->authorizeUrl(['client_id' => 'https://agent.example/three.json']))
            ->assertTooManyRequests()->assertHeader('Retry-After', '60')->assertViewIs('lanyard::error')
            ->assertSeeText('Too many sign-in requests from your network for apps this site has to look up first. Try again in 60 seconds.');
        $this->get(route('lanyard.logout', ['client_id' => 'https://agent.example/four.json']))->assertTooManyRequests();
        Http::assertSentCount(2);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.7'])->get($this->authorizeUrl(['client_id' => 'https://agent.example/five.json']))->assertUnauthorized();
        Http::assertSentCount(3);

        $this->travel(60)->seconds();
        $this->get(route('lanyard.logout', ['client_id' => 'https://agent.example/six.json']))->assertRedirect();
        Http::assertSentCount(4);
    }

    /**
     * The fetch is counted where it happens, so every way a request that
     * hasn't authenticated names a client is held to its address's limit:
     * logout's confirmation form, a JSON body on GET logout, a hint naming
     * a client whose document has run out, the token and revocation
     * endpoints (which answer 429 past it). Code outside a request (a
     * command) isn't counted.
     */
    public function test_every_fetch_a_request_that_hasnt_authenticated_makes_counts_against_its_address_however_it_names_the_client(): void
    {
        config(['lanyard.rate_limits.metadata_document_fetches_per_address_per_minute' => 2]);
        $this->serve(self::document());
        $this->assertNotNull($this->find());
        $hint = app(Tokens::class)->idToken(self::URL, 'a-sub', 'a-sid', [], ['acr' => '1', 'amr' => ['pwd'], 'auth_time' => time()]);
        $this->travel(self::MAXIMUM + 1)->seconds();
        Http::fake(['*' => Http::response('', 404)]);

        $this->post(route('lanyard.logout.confirm'), ['client_id' => 'https://agent.example/confirm-1.json'])->assertRedirect();
        $this->call('GET', route('lanyard.logout'), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['client_id' => 'https://agent.example/json-1.json'], JSON_THROW_ON_ERROR))->assertRedirect();
        Http::assertSentCount(2);

        $this->post(route('lanyard.logout.confirm'), ['client_id' => 'https://agent.example/confirm-2.json'])->assertTooManyRequests()->assertViewIs('lanyard::error');
        $this->call('GET', route('lanyard.logout'), server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['client_id' => 'https://agent.example/json-2.json'], JSON_THROW_ON_ERROR))->assertTooManyRequests();
        $this->get(route('lanyard.logout', ['id_token_hint' => $hint]))->assertRedirect();
        // 429, not invalid_client: a client behind a shared address would take that as its own failure.
        $this->post(route('lanyard.token'), $this->redemption('https://agent.example/token.json'))->assertTooManyRequests()->assertHeader('Retry-After')->assertJson(['error' => 'invalid_request']);
        $this->post(route('lanyard.revoke'), ['token' => 'a-token', 'client_id' => 'https://agent.example/revoke.json'])->assertTooManyRequests()->assertHeader('Retry-After');
        Http::assertSentCount(2);

        $this->assertNull(app(Clients::class)->find('https://agent.example/command.json'));
        Http::assertSentCount(3);
    }

    public function test_introspection_never_fetches_a_document_a_public_client_cant_introspect(): void
    {
        Http::fake();

        $this->post(route('lanyard.introspect'), ['token' => 'a-token', 'client_id' => self::URL])->assertUnauthorized()->assertJson(['error' => 'invalid_client']);

        Http::assertNothingSent();
    }

    public function test_at_authorize_it_has_to_name_a_resource_and_then_gets_the_consent_page(): void
    {
        app(Resources::class)->set($this->registerApp('app'), [self::RESOURCE]);
        $this->host()->signIn(User::fixture('Ada'));
        $this->serve(self::document());

        $refused = $this->get($this->authorizeUrl(['scope' => 'openid']));
        $location = (string) $refused->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://agent.example/callback?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('invalid_target', $query['error'] ?? null);

        $this->get($this->authorizeUrl(['scope' => 'mcp:use', 'resource' => self::RESOURCE]))
            ->assertOk()->assertViewIs('lanyard::consent')
            ->assertSeeTextInOrder(['Published by', 'agent.example', 'Sends you back to', 'agent.example']);
        Http::assertSentCount(1);
    }

    public function test_at_authorize_while_disabled_the_error_is_shown_here_not_sent_to_the_agent(): void
    {
        $this->host()->signIn(User::fixture('Ada'));
        config(['lanyard.client_metadata_documents.enabled' => false]);
        Http::fake();

        $response = $this->get($this->authorizeUrl(['scope' => 'mcp:use', 'resource' => self::RESOURCE]));

        $this->assertFalse($response->isRedirect());
        $this->assertSame(401, $response->getStatusCode());
        Http::assertNothingSent();
    }

    private function find(string $id = self::URL): ?Client
    {
        return app(Clients::class)->find($id);
    }

    /**
     * @param  array<string, mixed>|string  $body
     * @param  array<string, string>  $headers
     */
    private function serve(array|string $body, int $status = 200, array $headers = [], string $url = self::URL, ?string $clientId = null): void
    {
        if (is_array($body) && $clientId !== null) {
            $body['client_id'] = $clientId;
        }

        Http::fake([$url => Http::response($body, $status, $headers)]);
    }

    /**
     * The document an agent publishes, changed: a null value leaves that member out.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private static function document(array $changes = []): array
    {
        return array_filter([
            'client_id' => self::URL,
            'client_name' => 'Agent',
            'redirect_uris' => ['https://agent.example/callback', 'http://127.0.0.1/callback'],
            'grant_types' => ['authorization_code'],
            'token_endpoint_auth_method' => 'none',
            ...$changes,
        ], fn (mixed $value) => $value !== null);
    }

    /** A valid document of exactly this many bytes. */
    private static function padded(int $bytes, string $url = self::URL): string
    {
        $document = self::document(['client_id' => $url, 'padding' => '']);
        $document['padding'] = str_repeat('x', $bytes - strlen((string) json_encode($document)));

        return (string) json_encode($document);
    }

    /** @return array<string, string> a code redeemed at the token endpoint by the client, a code nobody issued */
    private function redemption(string $clientId): array
    {
        return [
            'grant_type' => 'authorization_code',
            'code' => 'not-a-code',
            'redirect_uri' => 'https://agent.example/callback',
            'client_id' => $clientId,
            'code_verifier' => self::VERIFIER,
        ];
    }

    /**
     * @param  array<string, string>  $parameters
     * @return string the agent's authorize request
     */
    private function authorizeUrl(array $parameters): string
    {
        return route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => self::URL,
            'redirect_uri' => 'https://agent.example/callback',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]);
    }
}
