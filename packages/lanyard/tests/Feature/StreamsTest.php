<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonInterval;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\Security\Secrets;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\SsfDeliveries;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Support\Base64Url;
use Lanyard\Testing\FakeHost;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\PremadeSigningKeys;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The SSF transmitter's configuration and its stream management API: each
 * client manages its own stream only, with a client credentials token carrying
 * ssf.read or ssf.manage, and another client's stream is as good as missing.
 */
final class StreamsTest extends TestCase
{
    use RunsCommands;

    private const string PUSH = 'https://receiver.example/ssf/events';

    private const string VERIFIER = 'a-code-verifier-long-enough-for-rfc-7636-forty-three-at-least';

    protected function setUp(): void
    {
        parent::setUp();

        PremadeSigningKeys::install();
    }

    public function test_the_configuration_names_the_management_api_the_id_token_keys_and_both_delivery_methods(): void
    {
        $this->getJson('/.well-known/ssf-configuration')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=3600, public')
            ->assertExactJson([
                'spec_version' => '1_0',
                'issuer' => 'https://idp.example',
                'jwks_uri' => 'https://idp.example/oidc/jwks',
                'delivery_methods_supported' => ['urn:ietf:rfc:8935', 'urn:ietf:rfc:8936'],
                'configuration_endpoint' => 'https://idp.example/oidc/ssf/stream',
                'status_endpoint' => 'https://idp.example/oidc/ssf/status',
                'verification_endpoint' => 'https://idp.example/oidc/ssf/verify',
                'authorization_schemes' => [['spec_urn' => 'urn:ietf:rfc:6749']],
                'default_subjects' => 'ALL',
            ]);
    }

    public function test_a_client_creates_a_push_stream_and_gets_its_configuration_without_the_authorization_header(): void
    {
        $app = $this->registerReceiver('app');

        $response = $this->create($app, [
            'delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => self::PUSH, 'authorization_header' => 'Bearer for-the-receiver'],
            'events_requested' => [Streams::SESSION_REVOKED, Streams::CREDENTIAL_CHANGE, Streams::SESSION_REVOKED],
        ]);

        $stream = $this->streamOf($app);
        $response->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
            'stream_id' => $stream->id,
            'iss' => 'https://idp.example',
            'aud' => $app->id,
            'delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => self::PUSH],
            'events_supported' => Streams::EVENTS,
            'events_requested' => [Streams::SESSION_REVOKED, Streams::CREDENTIAL_CHANGE],
            'events_delivered' => [Streams::SESSION_REVOKED, Streams::CREDENTIAL_CHANGE],
        ]);
        $this->assertSame([Stream::RECEIVER, Stream::COMPLEX, Stream::ENABLED], [$stream->created_by, $stream->subject_format, $stream->status]);
        $this->assertNotSame('Bearer for-the-receiver', $stream->authorization_header);
        $this->assertSame('Bearer for-the-receiver', app(Secrets::class)->decrypt(Secrets::STREAM_AUTHORIZATION, (string) $stream->authorization_header));
    }

    public function test_events_lanyard_doesnt_send_are_requested_but_not_delivered(): void
    {
        $app = $this->registerReceiver('app');
        $risc = 'https://schemas.openid.net/secevent/risc/event-type/account-disabled';

        $this->create($app, ['events_requested' => [$risc, Streams::CREDENTIAL_CHANGE]])
            ->assertCreated()
            ->assertJsonPath('events_requested', [$risc, Streams::CREDENTIAL_CHANGE])
            ->assertJsonPath('events_delivered', [Streams::CREDENTIAL_CHANGE]);
    }

    public function test_without_a_delivery_method_the_stream_is_polled_and_without_events_requested_it_delivers_none(): void
    {
        $app = $this->registerReceiver('app');

        $this->create($app, [])->assertCreated()
            ->assertJsonPath('delivery.method', 'urn:ietf:rfc:8936')
            ->assertJsonPath('events_requested', [])
            ->assertJsonPath('events_delivered', []);

        $this->assertSame([Stream::POLL, null, null], [$this->streamOf($app)->delivery_method, $this->streamOf($app)->endpoint_url, $this->streamOf($app)->authorization_header]);
    }

    public function test_a_poll_stream_keeps_no_endpoint_or_authorization_header_the_receiver_sends(): void
    {
        $app = $this->registerReceiver('app');

        $this->create($app, ['delivery' => ['method' => 'urn:ietf:rfc:8936', 'endpoint_url' => self::PUSH, 'authorization_header' => 'Bearer x']])->assertCreated();

        $this->assertSame([Stream::POLL, null, null], [$this->streamOf($app)->delivery_method, $this->streamOf($app)->endpoint_url, $this->streamOf($app)->authorization_header]);
    }

    public function test_a_second_stream_is_refused_with_409_and_the_first_stays_as_it_was(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => self::PUSH]])->assertCreated();
        $first = $this->streamOf($app)->toArray();

        $this->create($app, [])->assertStatus(409)->assertJsonPath('error', 'conflict');

        $this->assertSame($first, $this->streamOf($app)->toArray());
        $this->assertSame(1, Stream::query()->count());
    }

    public function test_a_client_reads_its_own_stream_by_its_id_or_as_a_list_of_one(): void
    {
        $app = $this->registerReceiver('app');
        $this->read($app)->assertOk()->assertExactJson([]);

        $this->create($app, ['events_requested' => [Streams::SESSION_REVOKED]])->assertCreated();
        $stream = $this->streamOf($app);
        $configuration = [
            'stream_id' => $stream->id,
            'iss' => 'https://idp.example',
            'aud' => $app->id,
            'delivery' => ['method' => 'urn:ietf:rfc:8936', 'endpoint_url' => 'https://idp.example/oidc/ssf/poll'],
            'events_supported' => Streams::EVENTS,
            'events_requested' => [Streams::SESSION_REVOKED],
            'events_delivered' => [Streams::SESSION_REVOKED],
        ];

        $this->read($app, $stream->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson($configuration);
        $this->read($app)->assertOk()->assertExactJson([$configuration]);
        $this->read($app, 'not-a-stream')->assertNotFound()->assertJsonPath('error', 'not_found');
    }

    public function test_a_client_deletes_its_own_stream(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();

        $this->withToken($this->tokenFor($app))->deleteJson(route('lanyard.ssf.stream.delete', ['stream_id' => $this->streamOf($app)->id]))->assertNoContent();

        $this->assertNull(app(Streams::class)->of($app));
        $this->read($app)->assertOk()->assertExactJson([]);
    }

    public function test_a_client_reads_its_own_streams_status_with_a_reason_when_it_has_one(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();
        $stream = $this->streamOf($app);

        $this->readStatus($app, $stream->id)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['stream_id' => $stream->id, 'status' => 'enabled']);

        $stream->forceFill(['status' => Stream::DISABLED, 'status_reason' => 'Its endpoint kept refusing SETs.'])->save();
        $this->readStatus($app, $stream->id)->assertOk()->assertExactJson(['stream_id' => $stream->id, 'status' => 'disabled', 'reason' => 'Its endpoint kept refusing SETs.']);
    }

    public function test_a_client_asks_for_verification_on_its_own_stream(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();
        $id = $this->streamOf($app)->id;

        $this->verify($app, ['stream_id' => $id, 'state' => 'the-state'])->assertNoContent();
        $this->verify($app, ['stream_id' => $id])->assertNoContent();
        $this->verify($app, ['stream_id' => $id, 'state' => ['not' => 'a string']])->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    }

    /**
     * Verification is limited per client: a receiver that deletes its
     * stream and makes another gets a new stream ID, never a fresh limit.
     * Another client isn't held back, and a minute later it may ask again.
     */
    public function test_verification_is_limited_per_client_so_a_new_stream_doesnt_reset_it(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();
        $first = $this->streamOf($app)->id;

        for ($i = 0; $i < 10; $i++) {
            $this->verify($app, ['stream_id' => $first])->assertNoContent();
        }
        $this->verify($app, ['stream_id' => $first])->assertTooManyRequests()->assertHeader('Retry-After');

        $this->withToken($this->tokenFor($app))->deleteJson(route('lanyard.ssf.stream.delete', ['stream_id' => $first]))->assertNoContent();
        $this->create($app, [])->assertCreated();
        $second = $this->streamOf($app)->id;
        $this->assertNotSame($first, $second);

        $this->verify($app, ['stream_id' => $second])->assertTooManyRequests()->assertJsonPath('error', 'too_many_requests');

        $other = $this->registerReceiver('other');
        $this->create($other, [])->assertCreated();
        $this->verify($other, ['stream_id' => $this->streamOf($other)->id])->assertNoContent();

        $this->travel(61)->seconds();
        $this->verify($app, ['stream_id' => $second])->assertNoContent();
    }

    public function test_another_clients_stream_is_answered_as_one_that_doesnt_exist_and_stays_as_it_is(): void
    {
        $app = $this->registerReceiver('app');
        $other = $this->registerReceiver('other');
        $this->create($other, ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => self::PUSH]])->assertCreated();
        $theirs = $this->streamOf($other);

        $this->create($app, [])->assertCreated();

        // One with a stream of its own, and one without.
        foreach ([$app, $this->registerReceiver('third')] as $caller) {
            $this->read($caller, $theirs->id)->assertNotFound()->assertJsonPath('error', 'not_found');
            $this->readStatus($caller, $theirs->id)->assertNotFound();
            $this->verify($caller, ['stream_id' => $theirs->id])->assertNotFound();
            $this->withToken($this->tokenFor($caller))->deleteJson(route('lanyard.ssf.stream.delete', ['stream_id' => $theirs->id]))->assertNotFound();
        }

        $this->read($app)->assertOk()->assertJsonCount(1)->assertJsonPath('0.stream_id', $this->streamOf($app)->id);
        $this->assertSame($theirs->toArray(), $this->streamOf($other)->toArray());
    }

    public function test_a_request_that_names_no_stream_is_refused_where_one_has_to_be_named(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();

        $this->readStatus($app, null)->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $this->verify($app, [])->assertStatus(400);
        $this->withToken($this->tokenFor($app))->deleteJson(route('lanyard.ssf.stream.delete'))->assertStatus(400);
        $this->assertNotNull(app(Streams::class)->of($app));
    }

    public function test_a_stream_lanyard_cant_deliver_or_a_malformed_request_is_refused_and_nothing_is_stored(): void
    {
        $app = $this->registerReceiver('app');

        $push = fn (string $endpointUrl) => ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => $endpointUrl]];

        foreach ([
            'an unsupported delivery method' => [['delivery' => ['method' => 'urn:example:carrier-pigeon']], 'The delivery method (delivery_method) is urn:ietf:rfc:8935 (push) or urn:ietf:rfc:8936 (poll).'],
            'push without an endpoint' => [['delivery' => ['method' => 'urn:ietf:rfc:8935']], 'The push endpoint (endpoint_url) field must have a value.'],
            'a push endpoint that isn\'t a URL' => [$push('receiver.example/events'), 'The push endpoint (endpoint_url) field must be a valid URL.'],
            'a push endpoint with credentials in it' => [$push('https://receiver.example@evil.example/events'), 'The push endpoint (endpoint_url) field must be a valid URL without a user name or password.'],
            'a push endpoint with a fragment' => [$push(self::PUSH.'#top'), 'The push endpoint (endpoint_url) field format is invalid.'],
            'a push endpoint longer than the column holds' => [$push(str_pad(self::PUSH.'?', 256, 'x')), 'The push endpoint (endpoint_url) field must not be greater than 255 characters.'],
            'a delivery that isn\'t an object' => [['delivery' => 'push'], 'The delivery field must be an array.'],
            'a delivery without a method' => [['delivery' => ['endpoint_url' => self::PUSH]], 'The delivery.method field is required when delivery is present.'],
            'events that aren\'t a list' => [['events_requested' => Streams::SESSION_REVOKED], 'The events requested field must be an array.'],
            'an empty authorization header' => [['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => self::PUSH, 'authorization_header' => '']], 'The delivery.authorization header field must have a value.'],
        ] as $what => [$body, $description]) {
            $this->create($app, $body)->assertStatus(400)->assertJsonPath('error', 'invalid_request')->assertJsonPath('error_description', $description);
            $this->assertNull(app(Streams::class)->of($app), $what);
        }

        foreach (['not json', '["a list"]', '"a string"'] as $body) {
            $this->call('POST', route('lanyard.ssf.stream.create'), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokenFor($app)], content: $body)
                ->assertStatus(400)->assertJsonPath('error_description', 'The body is a JSON object.');
            $this->assertNull(app(Streams::class)->of($app), $body);
        }
    }

    public function test_outside_local_and_testing_a_push_endpoint_has_to_be_https_on_a_public_address(): void
    {
        $app = $this->registerReceiver('app');
        $this->app?->detectEnvironment(fn () => 'production');

        $this->create($app, ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => 'http://receiver.example/events']])
            ->assertStatus(400)->assertJsonPath('error_description', 'The push endpoint (endpoint_url) field must be an https URL.');
        $this->create($app, ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => 'https://127.0.0.1/events']])
            ->assertStatus(400)->assertJsonPath('error_description', 'The push endpoint (endpoint_url) field must reach a public address, not a special-use one (loopback, private, link-local and the like).');
        // A client isn't told where a name resolves inside the IdP's network.
        $this->create($app, ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => 'https://localhost/events']])
            ->assertStatus(400)->assertDontSee('127.0.0.1')->assertDontSee('::1');
        $this->assertNull(app(Streams::class)->of($app));

        $this->app?->detectEnvironment(fn () => 'local');
        $this->create($app, ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => 'http://receiver.test/events']])->assertCreated();
    }

    public function test_reading_takes_ssf_read_and_changing_takes_ssf_manage(): void
    {
        $readOnly = $this->registerReceiver('reader', ['ssf.read']);
        $manageOnly = $this->registerReceiver('manager', ['ssf.manage']);

        foreach ([[$readOnly, 'ssf.manage'], [$manageOnly, 'ssf.read']] as [$client, $missing]) {
            $token = $this->tokenFor($client, $client === $readOnly ? 'ssf.read' : 'ssf.manage');
            $requests = $missing === 'ssf.manage'
                ? ['POST' => route('lanyard.ssf.stream.create'), 'DELETE' => route('lanyard.ssf.stream.delete', ['stream_id' => 'x']), 'POST ' => route('lanyard.ssf.verify')]
                : ['GET' => route('lanyard.ssf.stream.read'), 'GET ' => route('lanyard.ssf.status', ['stream_id' => 'x'])];

            foreach ($requests as $method => $url) {
                $this->withToken($token)->json(trim($method), $url, ['stream_id' => 'x'])
                    ->assertForbidden()
                    ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="'.$missing.'"');
            }
        }

        $this->assertSame(0, Stream::query()->count());
    }

    public function test_a_request_without_a_clients_own_token_is_refused_as_bearer_tokens_are(): void
    {
        $app = $this->registerReceiver('app');
        $userToken = $this->userTokenFor($app);

        foreach (['GET' => route('lanyard.ssf.stream.read'), 'POST' => route('lanyard.ssf.stream.create'), 'DELETE' => route('lanyard.ssf.stream.delete'), 'GET ' => route('lanyard.ssf.status'), 'POST ' => route('lanyard.ssf.verify')] as $method => $url) {
            $this->withoutToken()->json(trim($method), $url)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer realm="https://idp.example"');
            $this->withToken($userToken)->json(trim($method), $url)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
        }

        $this->assertSame(0, Stream::query()->count());
    }

    public function test_a_secret_replaced_with_no_overlap_takes_the_stream_its_holder_made_and_the_tokens_minted_with_it(): void
    {
        $app = $this->registerReceiver('app');
        $old = $this->tokenFor($app);
        $this->withToken($old)->postJson(route('lanyard.ssf.stream.create'), ['events_requested' => Streams::EVENTS])->assertCreated();
        $owed = $this->oweOneSet($app);

        $this->registerAgain($app, secret: $this->secretOf('rotated'));

        $this->assertNull(app(Streams::class)->of($app));
        $this->assertSame(['cancelled', 'Its stream was removed.'], array_values((array) DB::table('lanyard_event_deliveries')->where('id', $owed)->sole(['status', 'last_error'])));
        $this->withToken($old)->postJson(route('lanyard.ssf.stream.create'), [])->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
        $this->assertNull(app(Streams::class)->of($app));
        $this->withToken($this->tokenFor($app, secret: $this->secretOf('rotated')))->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated();
    }

    public function test_a_secret_replaced_with_an_overlap_keeps_the_stream_and_the_tokens(): void
    {
        $app = $this->registerReceiver('app');
        $token = $this->tokenFor($app);
        $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated();

        $this->registerAgain($app, secret: $this->secretOf('rotated'), keepPreviousSecretFor: CarbonInterval::hour());

        $this->assertNotNull(app(Streams::class)->of($app));
        $this->withToken($token)->getJson(route('lanyard.ssf.stream.read'))->assertOk()->assertJsonCount(1);
    }

    public function test_a_previous_secret_replaced_inside_its_window_takes_the_stream_its_holder_made_and_the_tokens(): void
    {
        $app = $this->registerReceiver('app');
        $this->registerAgain($app, secret: $this->secretOf('rotated'), keepPreviousSecretFor: CarbonInterval::hour());
        $leaked = $this->tokenFor($app);
        $this->withToken($leaked)->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated();
        $current = $this->tokenFor($app, secret: $this->secretOf('rotated'));

        // The old secret leaks: rotating again, with an overlap, keeps the
        // current one working but stops the leaked one at once.
        $this->registerAgain($app, secret: $this->secretOf('rotated-again'), keepPreviousSecretFor: CarbonInterval::hour());

        $this->assertNull(app(Streams::class)->of($app));
        $this->withToken($leaked)->postJson(route('lanyard.ssf.stream.create'), [])->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
        $this->withToken($current)->getJson(route('lanyard.ssf.stream.read'))->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
        $this->assertSame(0, AccessToken::query()->where('client_id', $app->id)->where('revoked', false)->count());
        $this->post(route('lanyard.token'), ['grant_type' => 'client_credentials', 'client_id' => $app->id, 'client_secret' => $this->secretOf('app'), 'scope' => 'ssf.read'])->assertUnauthorized();
        $this->withToken($this->tokenFor($app, secret: $this->secretOf('rotated')))->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated();
    }

    public function test_a_previous_secret_replaced_after_its_window_closed_keeps_the_stream_and_the_tokens(): void
    {
        $app = $this->registerReceiver('app');
        $this->registerAgain($app, secret: $this->secretOf('rotated'), keepPreviousSecretFor: CarbonInterval::hour());
        $this->travel(2)->hours();
        $token = $this->tokenFor($app, secret: $this->secretOf('rotated'));
        $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated();

        $this->registerAgain($app, secret: $this->secretOf('rotated-again'), keepPreviousSecretFor: CarbonInterval::hour());

        $this->assertNotNull(app(Streams::class)->of($app));
        $this->withToken($token)->getJson(route('lanyard.ssf.stream.read'))->assertOk()->assertJsonCount(1);
        $this->assertSame(0, AccessToken::query()->where('client_id', $app->id)->where('revoked', true)->count());
    }

    public function test_a_client_registered_again_as_public_keeps_no_stream_an_operators_included(): void
    {
        foreach ([Stream::RECEIVER, Stream::OPERATOR] as $i => $createdBy) {
            $app = $this->registerReceiver("app-{$i}");
            $token = $this->tokenFor($app);
            $createdBy === Stream::RECEIVER
                ? $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated()
                : app(Streams::class)->setByOperator($app, Stream::POLL, null);

            $app = $this->registerAgain($app, scopes: ['openid'], clientCredentials: false, secret: null, public: true);

            $this->assertFalse($app->confidential());
            $this->assertNull(app(Streams::class)->of($app), "A public client keeps its {$createdBy} stream.");
            $this->assertTrue(AccessToken::query()->where('client_id', $app->id)->sole()->revoked);
        }
    }

    public function test_a_client_that_may_no_longer_manage_a_stream_loses_the_one_it_made_and_its_tokens(): void
    {
        foreach (['without ssf.manage' => [['openid', 'ssf.read'], true], 'without client credentials' => [['openid', 'ssf.read', 'ssf.manage'], false]] as $case => [$scopes, $clientCredentials]) {
            $app = $this->registerReceiver(Str::slug($case));
            $token = $this->tokenFor($app);
            $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated();

            $this->registerAgain($app, scopes: $scopes, clientCredentials: $clientCredentials);

            $this->assertNull(app(Streams::class)->of($app), $case);
            $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [])->assertUnauthorized();
            $this->assertNull(app(Streams::class)->of($app), $case);
        }
    }

    public function test_an_operators_stream_stays_when_the_client_may_no_longer_manage_one_or_its_secret_is_replaced(): void
    {
        $app = $this->registerReceiver('app');
        app(Streams::class)->setByOperator($app, Stream::POLL, null);

        $this->registerAgain($app, scopes: ['openid'], clientCredentials: false, secret: $this->secretOf('rotated'));

        $this->assertSame(Stream::OPERATOR, app(Streams::class)->of($app)?->created_by);
    }

    /**
     * A registration that lands between a create's checks and its insert:
     * the create reads the client again, locked, once the stream is saved,
     * and keeps nothing. One connection here, so the registration (made in
     * the insert's own event) is rolled back with it; across two, the lock
     * orders them (Clients::register()).
     */
    public function test_a_stream_made_while_the_secret_is_replaced_is_refused_and_not_kept(): void
    {
        $app = $this->registerReceiver('app');
        $old = $this->tokenFor($app);
        $replaced = false;
        Stream::creating(function () use ($app, &$replaced) {
            if (! $replaced) {
                $replaced = true;
                $this->registerAgain($app, secret: $this->secretOf('rotated'));
            }
        });

        $this->withToken($old)->postJson(route('lanyard.ssf.stream.create'), ['delivery' => ['method' => 'urn:ietf:rfc:8935', 'endpoint_url' => self::PUSH]])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_token');

        $this->assertTrue($replaced);
        $this->assertSame(0, Stream::query()->count());
    }

    /** As above, for a client credentials token minted while the secret is replaced: it isn't stored. */
    public function test_a_client_token_minted_while_the_secret_is_replaced_is_refused_and_not_stored(): void
    {
        $app = $this->registerReceiver('app');
        $replaced = false;
        AccessToken::creating(function () use ($app, &$replaced) {
            if (! $replaced) {
                $replaced = true;
                $this->registerAgain($app, secret: $this->secretOf('rotated'));
            }
        });

        $this->post(route('lanyard.token'), ['grant_type' => 'client_credentials', 'client_id' => $app->id, 'client_secret' => $this->secretOf('app'), 'scope' => 'ssf.read ssf.manage'])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_client');

        $this->assertTrue($replaced);
        $this->assertSame(0, AccessToken::query()->count());
    }

    /**
     * A registration, by the API or the command, reads the client's stream
     * only with a lock, after the client's: under MySQL's repeatable read a
     * plain read would see the snapshot of the transaction's first read and
     * miss a stream made while it waited. A create reads the token it was
     * made with locked as well, after the client.
     */
    public function test_a_registration_and_a_create_read_the_stream_and_the_token_locked(): void
    {
        $locks = match (DB::connection()->getDriverName()) {
            'pgsql' => ['shared' => ' for share', 'update' => ' for update'],
            'mysql', 'mariadb' => ['shared' => ' lock in share mode', 'update' => ' for update'],
            default => $this->markTestSkipped('SQLite takes no row locks: it lets one writer in at a time.'),
        };
        $app = $this->registerReceiver('app');
        $token = $this->tokenFor($app);
        $isClient = fn (array $query) => str_contains($query['sql'], 'lanyard_clients') && str_starts_with($query['sql'], 'select');
        $isStream = fn (array $query) => str_contains($query['sql'], 'lanyard_streams') && str_starts_with($query['sql'], 'select');

        $create = $this->queriesDuring(fn () => $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated());
        $inserted = $this->firstOf($create, fn (array $query) => str_starts_with($query['sql'], 'insert') && str_contains($query['sql'], 'lanyard_streams'));
        $lockedClient = $this->firstOf(array_slice($create, $inserted), fn (array $query) => $isClient($query) && str_ends_with($query['sql'], $locks['shared']));
        $this->firstOf(array_slice($create, $inserted + $lockedClient), fn (array $query) => str_contains($query['sql'], 'lanyard_access_tokens') && str_ends_with($query['sql'], $locks['shared']));

        foreach ([
            'register()' => fn () => $this->registerAgain($app),
            'lanyard:client' => fn () => $this->assertSame(0, $this->runCommand('lanyard:client', ['name' => 'app', '--id' => $app->id, '--redirect-uri' => $app->redirect_uris, '--scope' => ['openid', 'ssf.read', 'ssf.manage'], '--client-credentials' => true, '--secret' => $this->secretOf('app')])[0]),
        ] as $how => $register) {
            $queries = $this->queriesDuring($register);
            $client = $this->firstOf($queries, fn (array $query) => $isClient($query) && str_ends_with($query['sql'], $locks['update']));

            $this->assertSame([], array_values(array_filter(array_slice($queries, 0, $client), $isStream)), "{$how} reads the stream before it locks the client.");
            $first = array_slice($queries, $client)[$this->firstOf(array_slice($queries, $client), $isStream)];
            $this->assertStringEndsWith($locks['update'], $first['sql'], "{$how} first reads the stream locked.");
        }
    }

    public function test_lanyard_client_says_when_registering_again_removed_the_stream(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();
        $registration = ['name' => 'app', '--id' => $app->id, '--redirect-uri' => $app->redirect_uris, '--scope' => ['openid', 'ssf.read', 'ssf.manage'], '--client-credentials' => true];
        $removed = 'WARN  "app"\'s security event stream was removed, and the events still owed on it cancelled: a secret that still worked stopped, or it may no longer have that stream. lanyard:client-settings --ssf-push=<url> or --ssf-poll gives it an operator\'s.';

        [$exitCode, $lines] = $this->runCommand('lanyard:client', [...$registration, '--secret' => $this->secretOf('app')]);
        $this->assertSame(0, $exitCode);
        $this->assertNotContains($removed, $lines);

        [$exitCode, $lines] = $this->runCommand('lanyard:client', [...$registration, '--secret' => $this->secretOf('rotated')]);
        $this->assertSame(0, $exitCode);
        $this->assertContains($removed, $lines);
        $this->assertNull(app(Streams::class)->of($app));
    }

    public function test_a_registration_says_whether_it_removed_the_stream(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();
        $again = fn (string $secret) => app(Clients::class)->registerWithOutcome(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: $app->redirect_uris,
            scopes: ['openid', 'ssf.read', 'ssf.manage'],
            clientCredentials: true,
            id: $app->id,
            secret: $this->secretOf($secret),
        ));

        $this->assertFalse($again('app')->streamRemoved, 'The same secret keeps it.');

        $rotated = $again('rotated');
        $this->assertTrue($rotated->streamRemoved);
        $this->assertSame($app->id, $rotated->client->id);
        $this->assertNull(app(Streams::class)->of($app));

        $this->assertFalse($again('rotated-again')->streamRemoved, 'There was none left to remove.');
    }

    public function test_lanyard_client_prints_the_name_of_a_client_whose_stream_it_removed_as_data(): void
    {
        $app = $this->registerReceiver('app');
        $this->create($app, [])->assertCreated();
        $hostile = "app\e[2J";

        [$exitCode, $lines] = $this->runCommand('lanyard:client', ['name' => $hostile, '--id' => $app->id, '--redirect-uri' => $app->redirect_uris, '--scope' => ['openid', 'ssf.read', 'ssf.manage'], '--client-credentials' => true, '--secret' => $this->secretOf('rotated')]);

        $this->assertSame(0, $exitCode);
        $this->assertNotEmpty(array_filter($lines, fn (string $line) => str_starts_with($line, 'WARN  "app\\u{001B}[2J"\'s security event stream was removed')));
        $this->assertSame([], array_values(array_filter($lines, fn (string $line) => str_contains($line, "\e"))));
    }

    public function test_registering_a_client_again_as_it_was_keeps_its_stream_and_tokens(): void
    {
        $app = $this->registerReceiver('app');
        $token = $this->tokenFor($app);
        $this->withToken($token)->postJson(route('lanyard.ssf.stream.create'), [])->assertCreated();

        $this->registerAgain($app);

        $this->assertNotNull(app(Streams::class)->of($app));
        $this->withToken($token)->getJson(route('lanyard.ssf.stream.read'))->assertOk()->assertJsonCount(1);
    }

    /**
     * The queries the closure runs, lowercased.
     *
     * @return list<array{sql: string}>
     */
    private function queriesDuring(Closure $run): array
    {
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries[] = ['sql' => strtolower($query->sql)];
        });

        $run();

        return $queries;
    }

    /**
     * @param  list<array{sql: string}>  $queries
     * @param  Closure(array{sql: string}): bool  $matches
     */
    private function firstOf(array $queries, Closure $matches): int
    {
        foreach ($queries as $index => $query) {
            if ($matches($query)) {
                return $index;
            }
        }

        $this->fail('No such query among: '.implode("\n", array_column($queries, 'sql')));
    }

    /**
     * A confidential client with tokens of its own and the management API's scopes.
     *
     * @param  list<string>  $scopes
     */
    private function registerReceiver(string $name, array $scopes = ['ssf.read', 'ssf.manage']): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            scopes: ['openid', ...$scopes],
            clientCredentials: true,
            secret: $this->secretOf($name),
            access: ClientAccess::Everyone,
        ));
    }

    /**
     * The receiver registered again under its ID, as registerReceiver() did unless told otherwise.
     *
     * @param  list<string>  $scopes
     */
    private function registerAgain(
        Client $client,
        array $scopes = ['openid', 'ssf.read', 'ssf.manage'],
        bool $clientCredentials = true,
        ?string $secret = 'unchanged',
        ?CarbonInterval $keepPreviousSecretFor = null,
        bool $public = false,
    ): Client {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $client->name,
            redirectUris: $client->redirect_uris,
            scopes: $scopes,
            clientCredentials: $clientCredentials,
            id: $client->id,
            secret: $secret === 'unchanged' ? $this->secretOf($client->name) : $secret,
            keepPreviousSecretFor: $keepPreviousSecretFor,
            public: $public,
        ));
    }

    /** @return string the ID of the SET now owed to the client's (poll) stream */
    private function oweOneSet(Client $client): string
    {
        $eventId = (string) Str::ulid();
        DB::table('lanyard_security_events')->insert(['id' => $eventId, 'type' => SecurityEvents::CREDENTIAL_CHANGED, 'target_type' => SecurityEvents::USER_TARGET, 'txn' => (string) Str::uuid(), 'occurred_at' => now(), 'created_at' => now()]);
        $this->assertSame([$client->id], app(SsfDeliveries::class)->enqueue($eventId, Streams::CREDENTIAL_CHANGE, [['client_id' => $client->id, 'sub' => 'a-pairwise-sub']], ['credential_type' => 'password', 'change_type' => 'update']));

        return (string) DB::table('lanyard_event_deliveries')->where('client_id', $client->id)->where('channel', SsfDeliveries::POLL)->value('id');
    }

    private function tokenFor(Client $client, string $scope = 'ssf.read ssf.manage', ?string $secret = null): string
    {
        $this->withoutToken();

        return (string) $this->post(route('lanyard.token'), [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => $secret ?? $this->secretOf($client->name),
            'scope' => $scope,
        ])->assertOk()->json('access_token');
    }

    /** A person's access token at the client, with the management API's scopes. */
    private function userTokenFor(Client $client): string
    {
        app(FakeHost::class)->signIn(User::fixture());

        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid ssf.read ssf.manage',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $tokens = $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'] ?? '',
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk();
        $this->assertSame(['openid', 'ssf.read', 'ssf.manage'], AccessToken::query()->whereNotNull('user_id')->sole()->scopes);

        return (string) $tokens->json('access_token');
    }

    private function secretOf(string $name): string
    {
        return str_pad("{$name}-secret", 48, '-');
    }

    private function streamOf(Client $client): Stream
    {
        return app(Streams::class)->of($client) ?? throw new RuntimeException("{$client->name} has no stream.");
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function create(Client $client, array $body): TestResponse
    {
        return $this->withToken($this->tokenFor($client))->postJson(route('lanyard.ssf.stream.create'), $body);
    }

    /** @return TestResponse<Response> */
    private function read(Client $client, ?string $streamId = null): TestResponse
    {
        return $this->withToken($this->tokenFor($client))->getJson(route('lanyard.ssf.stream.read', array_filter(['stream_id' => $streamId])));
    }

    /** @return TestResponse<Response> */
    private function readStatus(Client $client, ?string $streamId): TestResponse
    {
        return $this->withToken($this->tokenFor($client))->getJson(route('lanyard.ssf.status', array_filter(['stream_id' => $streamId])));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    private function verify(Client $client, array $body): TestResponse
    {
        return $this->withToken($this->tokenFor($client))->postJson(route('lanyard.ssf.verify'), $body);
    }
}
