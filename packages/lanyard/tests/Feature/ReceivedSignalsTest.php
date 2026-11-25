<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Lanyard\Clients\Clients;
use Lanyard\Events\SignalReceived;
use Lanyard\Http\Middleware\NoSniff;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Signals\Effects;
use Lanyard\Signals\ReceivedSignals;
use Lanyard\Signals\Senders;
use Lanyard\Signing\Tokens;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST {prefix}/signals (RFC 8935): a SET from a registered sender, checked in
 * order, signs the person it names out everywhere once; anyone else's is
 * refused with RFC 8935's error codes, and a subject naming nobody known does
 * nothing.
 */
final class ReceivedSignalsTest extends TestCase
{
    use SignsIn;

    private const string SENDER = 'https://app.example';

    /** @var array<string, array{0: string, 1: array<string, string>}> by name: a private key in PEM and its public JWK */
    private static array $keyPairs = [];

    private Client $client;

    private Client $otherApp;

    private User $ada;

    /** @var array{access_token: string, sid: string} */
    private array $adasSignIn;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->client = $this->registerApp('app');
        $this->otherApp = $this->registerApp('other-app');
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
        $this->adasSignIn = $this->signInTo($this->client);
    }

    public function test_a_credential_compromise_signs_the_person_out_of_the_host_and_revokes_every_token_and_chain(): void
    {
        app(Clients::class)->setRefreshTokens($this->otherApp, true);
        $refreshToken = (string) $this->redeem($this->otherApp, $this->codeFor($this->otherApp))->assertOk()->json('refresh_token');
        $this->host()->signIn(User::fixture('Grace'));
        $grace = $this->signInTo($this->client);
        $this->host()->signIn($this->ada);
        $this->sender();

        $this->push($this->set())->assertStatus(202)->assertContent('');

        $this->assertSignedOutOfTheHost();
        $this->assertCount(1, $this->logoutTokenSids($this->client), 'Ada\'s IdP session ended, and each app was told.');
        $this->assertCount(1, $this->logoutTokenSids($this->otherApp));
        $this->withToken($this->adasSignIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->post(route('lanyard.token'), ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $this->otherApp->id, 'client_secret' => $this->secretOf('other-app')])
            ->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertFalse(RefreshToken::query()->where('user_id', $this->ada->getKey())->where('revoked', false)->exists());
        $this->withToken($grace['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
    }

    public function test_each_accepted_signal_is_announced_by_id_once_and_a_replay_has_no_second_effect(): void
    {
        Event::fake([SignalReceived::class]);
        $this->sender();
        $set = $this->set(['jti' => 'the-jti']);

        $this->push($set)->assertStatus(202);
        $this->host()->signIn($this->ada);
        $again = $this->signInTo($this->client);
        $this->push($set)->assertStatus(202)->assertContent('');

        $this->withToken($again['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        $this->assertCount(1, $this->logoutTokenSids($this->client));
        $this->assertSame(1, DB::table('lanyard_received_signals')->count());
        Event::assertDispatchedTimes(SignalReceived::class, 1);
        Event::assertDispatched(SignalReceived::class, fn (SignalReceived $event) => get_object_vars($event) === [
            'issuer' => self::SENDER,
            'clientId' => $this->client->id,
            'eventType' => Effects::CREDENTIAL_COMPROMISE,
            'jti' => 'the-jti',
            'userId' => (string) $this->ada->getKey(),
        ]);
    }

    public function test_each_accepted_signal_is_a_signal_received_security_event_with_ids_only(): void
    {
        $this->sender(['event_types' => [Effects::CREDENTIAL_COMPROMISE, Effects::VERIFICATION]]);
        app(Senders::class)->save('https://vendor.example', ['jwks' => (string) json_encode(['keys' => [self::jwk('ec')]]), 'event_types' => [Effects::CREDENTIAL_COMPROMISE], 'email_subjects' => true]);
        $set = $this->set();

        $this->push($set)->assertStatus(202);
        $this->push($set)->assertStatus(202);
        $this->push($this->set(['events' => [Effects::VERIFICATION => []], 'sub_id' => ['format' => 'opaque', 'id' => 'stream']]))->assertStatus(202);
        $this->push($this->set(['iss' => 'https://vendor.example', 'sub_id' => ['format' => 'email', 'email' => $this->ada->email]]))->assertStatus(202);

        $this->assertSame([
            ['user', (string) $this->ada->getKey(), $this->client->id, null, null],
            ['user', null, $this->client->id, null, null],
            ['user', (string) $this->ada->getKey(), null, null, null],
        ], DB::table('lanyard_security_events')->where('type', 'signal.received')->orderBy('id')->get()
            ->map(fn (object $event) => [$event->target_type, $event->user_id, $event->client_id, $event->idp_session_id, $event->stream_id])->all(), 'One per accepted signal, none for the replay.');
    }

    public function test_jtis_that_differ_only_in_case_are_two_signals_on_every_database(): void
    {
        $this->sender(['event_types' => [Effects::VERIFICATION]]);

        foreach (['the-jti', 'THE-JTI', 'the-jti'] as $jti) {
            $this->push($this->set(['jti' => $jti, 'events' => [Effects::VERIFICATION => []]]))->assertStatus(202);
        }

        $this->assertSame(2, DB::table('lanyard_received_signals')->count());
    }

    public function test_the_effect_and_the_jti_commit_together_so_a_failure_is_sent_again(): void
    {
        $this->sender();
        $set = $this->set();
        Event::listen(SignalReceived::class, fn () => throw new RuntimeException('A listener failed.'));

        $this->push($set)->assertStatus(500);

        $this->assertSame(0, DB::table('lanyard_received_signals')->count());
        $this->assertFalse(AccessToken::query()->where('user_id', $this->ada->getKey())->where('revoked', true)->exists(), 'The revocations rolled back.');

        Event::forget(SignalReceived::class);
        $this->push($set)->assertStatus(202);
        $this->withToken($this->adasSignIn['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
    }

    /** @param  Closure(self): string  $set */
    #[DataProvider('refusals')]
    public function test_a_set_that_fails_a_check_is_refused_with_its_error_code_and_does_nothing(Closure $set, string $err): void
    {
        $this->freezeTime();
        $this->sender();

        $this->assertRefused($this->push($set($this)), $err);
        $this->assertNothingHappened();
    }

    public function test_a_refusal_cites_the_section_that_requires_it(): void
    {
        $this->sender();

        $this->assertRefused($this->push($this->set(['sub' => 'someone'])), 'invalid_request')
            ->assertJson(['description' => 'A SET has neither sub nor exp (SSF 1.0 sections 4.1.2 and 4.1.7): its subject is in sub_id.']);
        $this->assertRefused($this->push($this->set(['sub_id' => ['format' => 'iss_sub', 'iss' => app(Tokens::class)->issuer()]])), 'invalid_request')
            ->assertJson(['description' => 'An iss_sub subject has a sub (RFC 9493 section 3.2.3).']);
    }

    /** @return iterable<string, array{Closure(self): string, string}> */
    public static function refusals(): iterable
    {
        $now = fn () => now()->getTimestamp();

        yield 'not a JWT' => [fn () => 'junk', 'invalid_request'];
        yield 'two parts' => [fn (self $test) => implode('.', array_slice(explode('.', $test->set()), 0, 2)), 'invalid_request'];
        yield 'claims that aren\'t an object' => [fn (self $test) => $test->unsigned(['alg' => 'ES256', 'typ' => 'secevent+jwt'], '["not", "an", "object"]'), 'invalid_request'];
        yield 'an iat that isn\'t a number' => [fn (self $test) => $test->unsigned(['alg' => 'ES256', 'typ' => 'secevent+jwt', 'kid' => 'ec'], (string) json_encode($test->claims(['iat' => 'yesterday']))), 'invalid_request'];
        yield 'an unregistered iss' => [fn (self $test) => $test->set(['iss' => 'https://elsewhere.example']), 'invalid_issuer'];
        yield 'no iss' => [fn (self $test) => $test->set(['iss' => null]), 'invalid_issuer'];
        yield 'typ JWT' => [fn (self $test) => $test->set(header: ['typ' => 'JWT']), 'invalid_request'];
        yield 'a logout token\'s typ' => [fn (self $test) => $test->set(header: ['typ' => 'logout+jwt']), 'invalid_request'];
        yield 'no typ' => [fn (self $test) => $test->unsigned(['alg' => 'ES256', 'kid' => 'ec'], (string) json_encode($test->claims())), 'invalid_request'];
        yield 'alg none' => [fn (self $test) => $test->unsigned(['alg' => 'none', 'typ' => 'secevent+jwt', 'kid' => 'ec'], (string) json_encode($test->claims())), 'invalid_key'];
        yield 'HS256 with the public key as its secret' => [fn (self $test) => JWT::encode($test->claims(), (string) json_encode(self::keyPair('ec')[1]), 'HS256', 'ec', ['typ' => 'secevent+jwt']), 'invalid_key'];
        yield 'RS384' => [fn (self $test) => JWT::encode($test->claims(), self::keyPair('rsa')[0], 'RS384', 'rsa', ['typ' => 'secevent+jwt']), 'invalid_key'];
        yield 'RS256 under the EC key\'s kid' => [fn (self $test) => $test->set(header: ['kid' => 'ec'], pair: 'rsa', algorithm: 'RS256'), 'invalid_key'];
        yield 'an unknown kid' => [fn (self $test) => $test->set(header: ['kid' => 'unknown']), 'invalid_key'];
        yield 'a kid that isn\'t a string' => [fn (self $test) => $test->set(header: ['kid' => 7]), 'invalid_key'];
        yield 'another key under the sender\'s kid' => [fn (self $test) => $test->set(header: ['kid' => 'ec'], pair: 'other-ec'), 'invalid_key'];
        yield 'another audience' => [fn (self $test) => $test->set(['aud' => 'https://elsewhere.example']), 'invalid_audience'];
        yield 'no audience' => [fn (self $test) => $test->set(['aud' => null]), 'invalid_audience'];
        yield 'an iat a second too old' => [fn (self $test) => $test->set(['iat' => $now() - ReceivedSignals::MAX_AGE - 1]), 'invalid_request'];
        yield 'an iat 31 seconds ahead' => [fn (self $test) => $test->set(['iat' => $now() + 31]), 'invalid_request'];
        yield 'no iat' => [fn (self $test) => $test->set(['iat' => null]), 'invalid_request'];
        yield 'no jti' => [fn (self $test) => $test->set(['jti' => null]), 'invalid_request'];
        yield 'an empty jti' => [fn (self $test) => $test->set(['jti' => '']), 'invalid_request'];
        yield 'a jti over 255 characters' => [fn (self $test) => $test->set(['jti' => str_repeat('j', 256)]), 'invalid_request'];
        yield 'a sub' => [fn (self $test) => $test->set(['sub' => 'someone']), 'invalid_request'];
        yield 'an exp to come' => [fn (self $test) => $test->set(['exp' => $now() + 60]), 'invalid_request'];
        yield 'an exp gone' => [fn (self $test) => $test->set(['exp' => $now() - 60]), 'invalid_request'];
        yield 'two events' => [fn (self $test) => $test->set(['events' => [Effects::CREDENTIAL_COMPROMISE => [], Effects::SESSION_REVOKED => []]]), 'invalid_request'];
        yield 'no event' => [fn (self $test) => $test->set(['events' => []]), 'invalid_request'];
        yield 'events in a list' => [fn (self $test) => $test->set(['events' => [['type' => Effects::CREDENTIAL_COMPROMISE]]]), 'invalid_request'];
        yield 'an event that isn\'t an object' => [fn (self $test) => $test->set(['events' => [Effects::CREDENTIAL_COMPROMISE => 'compromised']]), 'invalid_request'];
        yield 'a type the sender may not send' => [fn (self $test) => $test->set(['events' => [Effects::ACCOUNT_DISABLED => []]]), 'access_denied'];
        yield 'no subject' => [fn (self $test) => $test->set(['sub_id' => null]), 'invalid_request'];
        yield 'an opaque subject' => [fn (self $test) => $test->set(['sub_id' => ['format' => 'opaque', 'id' => 'ada']]), 'access_denied'];
        yield 'an iss_sub at another issuer' => [fn (self $test) => $test->set(['sub_id' => ['format' => 'iss_sub', 'iss' => self::SENDER, 'sub' => $test->subOfAdaAt($test->client)]]), 'access_denied'];
        yield 'an iss_sub without a sub' => [fn (self $test) => $test->set(['sub_id' => ['format' => 'iss_sub', 'iss' => app(Tokens::class)->issuer()]]), 'invalid_request'];
        yield 'an email from an app sender' => [fn (self $test) => $test->set(['sub_id' => ['format' => 'email', 'email' => $test->ada->email]]), 'access_denied'];
        yield 'a complex subject without a user' => [fn (self $test) => $test->set(['sub_id' => ['format' => 'complex', 'session' => ['format' => 'opaque', 'id' => 'sid']]]), 'access_denied'];
        yield 'a complex subject in a complex subject' => [fn (self $test) => $test->set(['sub_id' => ['format' => 'complex', 'user' => ['format' => 'complex', 'user' => $test->issSub()]]]), 'access_denied'];
    }

    public function test_the_checks_run_in_order_so_nothing_but_the_iss_is_read_before_the_signature(): void
    {
        $this->sender();
        $wrong = ['aud' => 'https://elsewhere.example', 'iat' => 1, 'jti' => null, 'sub' => 'someone', 'events' => []];

        $this->assertRefused($this->push($this->set(['iss' => 'https://elsewhere.example', ...$wrong], header: ['typ' => 'JWT'])), 'invalid_issuer');
        $this->assertRefused($this->push($this->set($wrong, header: ['typ' => 'JWT'], pair: 'other-ec')), 'invalid_request');
        $this->assertRefused($this->push($this->set($wrong, pair: 'other-ec')), 'invalid_key');
        $this->assertRefused($this->push($this->set($wrong)), 'invalid_audience');
        $this->assertRefused($this->push($this->set(['aud' => app(Tokens::class)->issuer(), 'events' => [Effects::ACCOUNT_DISABLED => []], 'sub_id' => null])), 'access_denied');
    }

    public function test_while_a_jwks_uris_keys_cant_be_had_a_set_is_refused_for_now_so_the_sender_sends_it_again(): void
    {
        $this->sender(['jwks' => null, 'jwks_uri' => 'https://keys.example/jwks']);
        Http::fake(['keys.example/jwks' => Http::sequence()->push('down', 503)->push(['keys' => [self::jwk('ec'), self::jwk('rsa')]])]);
        $fetches = fn () => count(Http::recorded(fn ($request) => $request->url() === 'https://keys.example/jwks'));
        $set = $this->set();

        $this->push($set)->assertStatus(503)->assertHeader('Retry-After', '60')->assertHeader('Content-Language', 'en')->assertJson(['err' => 'temporarily_unavailable']);
        $this->travel(30)->seconds();
        $this->push($set)->assertStatus(503)->assertJson(['err' => 'temporarily_unavailable']);
        $this->assertSame(1, $fetches(), 'Fetched at most once a minute; nothing kept from the failed fetch, as a fetch still under way leaves nothing yet.');
        $this->assertNothingHappened();

        $this->travel(30)->seconds();
        $this->push($set)->assertStatus(202);
        $this->assertSignedOutOfTheHost();
    }

    public function test_with_no_sender_registered_every_set_is_refused(): void
    {
        $this->assertRefused($this->push($this->set()), 'invalid_issuer');
        $this->assertNothingHappened();
    }

    public function test_an_app_senders_set_is_refused_once_its_client_is_revoked(): void
    {
        $this->sender();
        $this->client->forceFill(['revoked' => true])->save();

        $this->assertRefused($this->push($this->set()), 'invalid_issuer');
        $this->assertSame(0, DB::table('lanyard_received_signals')->count());
    }

    public function test_a_removed_sender_is_refused_and_added_again_its_old_sets_stay_spent(): void
    {
        $this->sender();
        $set = $this->set();
        $this->push($set)->assertStatus(202);
        app(Senders::class)->remove(self::SENDER);

        $this->assertRefused($this->push($this->set()), 'invalid_issuer');

        $this->sender();
        $this->host()->signIn($this->ada);
        $again = $this->signInTo($this->client);
        $this->push($set)->assertStatus(202);
        $this->withToken($again['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
    }

    public function test_the_body_is_application_secevent_jwt_of_at_most_sixteen_kilobytes(): void
    {
        $this->sender();

        $this->assertRefused($this->push($this->set(), 'application/jwt'), 'invalid_request');
        $this->assertRefused($this->push($this->set(), 'application/x-www-form-urlencoded'), 'invalid_request');
        $this->assertRefused($this->push(''), 'invalid_request');
        $this->assertRefused($this->push($this->set(['padding' => str_repeat('p', 16384)])), 'invalid_request')->assertJsonPath('description', 'A SET sent here is at most 16384 bytes.');
        $this->assertNothingHappened();

        $this->push($this->set(), 'application/secevent+jwt; charset=utf-8')->assertStatus(202);
    }

    public function test_an_app_sender_cant_name_a_person_by_another_clients_sub(): void
    {
        $this->signInTo($this->otherApp);
        $this->sender();
        $this->assertNotSame($this->subOfAdaAt($this->client), $this->subOfAdaAt($this->otherApp));

        $this->push($this->set(['sub_id' => $this->issSub($this->otherApp)]))->assertStatus(202)->assertContent('');

        $this->assertNothingHappened();
    }

    public function test_a_subject_naming_nobody_known_is_accepted_and_does_nothing(): void
    {
        $this->sender();

        $this->push($this->set(['sub_id' => ['format' => 'iss_sub', 'iss' => app(Tokens::class)->issuer(), 'sub' => 'a-stranger']]))->assertStatus(202)->assertContent('');

        $this->assertNothingHappened();
        $this->assertSame(1, DB::table('lanyard_received_signals')->count());
    }

    public function test_a_complex_subject_names_its_person_in_its_user_member(): void
    {
        $this->sender();

        $this->push($this->set(['sub_id' => ['format' => 'complex', 'user' => $this->issSub(), 'session' => ['format' => 'opaque', 'id' => $this->adasSignIn['sid']]]]))->assertStatus(202);

        $this->assertSignedOutOfTheHost();
    }

    public function test_an_email_subject_is_refused_unless_the_vendor_sender_is_allowed_them(): void
    {
        $this->sender(['client_id' => null], 'https://vendor.example');
        $byEmail = fn (string $email) => $this->set(['iss' => 'https://vendor.example', 'sub_id' => ['format' => 'email', 'email' => $email]]);

        $this->assertRefused($this->push($byEmail($this->ada->email)), 'access_denied');
        $this->assertRefused($this->push($this->set(['iss' => 'https://vendor.example'])), 'access_denied');
        $this->assertNothingHappened();

        app(Senders::class)->save('https://vendor.example', ['email_subjects' => true]);
        $this->push($byEmail('nobody@example.test'))->assertStatus(202);
        $this->assertNothingHappened();

        $this->push($this->set(['iss' => 'https://vendor.example', 'sub_id' => ['format' => 'complex', 'user' => ['format' => 'email', 'email' => $this->ada->email]]]))->assertStatus(202);
        $this->assertSignedOutOfTheHost();
    }

    public function test_a_verification_or_a_listed_type_without_effect_is_acknowledged_and_does_nothing(): void
    {
        $this->sender(['event_types' => [Effects::VERIFICATION, 'https://vendor.example/event/other']]);

        $this->push($this->set(['events' => [Effects::VERIFICATION => ['state' => 'abc']], 'sub_id' => ['format' => 'opaque', 'id' => 'stream']]))->assertStatus(202);
        $this->push($this->set(['events' => ['https://vendor.example/event/other' => []]]))->assertStatus(202);

        $this->assertNothingHappened();
    }

    public function test_an_rs256_set_is_checked_with_the_senders_rsa_key(): void
    {
        $this->sender();

        $this->push($this->set(header: ['kid' => 'rsa'], pair: 'rsa', algorithm: 'RS256'))->assertStatus(202);

        $this->assertSignedOutOfTheHost();
    }

    public function test_an_iat_is_accepted_up_to_max_age_old_and_thirty_seconds_ahead_on_the_ids_clock(): void
    {
        config(['lanyard.signals.max_age' => 600]);
        $this->freezeTime();
        $this->sender(['event_types' => [Effects::VERIFICATION]]);
        $verification = fn (int $iat) => $this->set(['iat' => $iat, 'events' => [Effects::VERIFICATION => []]]);

        $this->assertRefused($this->push($verification(now()->getTimestamp() - 601)), 'invalid_request');
        $this->push($verification(now()->getTimestamp() - 600))->assertStatus(202);
        $this->push($verification(now()->getTimestamp() + 30))->assertStatus(202);
        $this->assertRefused($this->push($verification(now()->getTimestamp() + 31)), 'invalid_request');

        $this->travel(2)->hours();
        $this->push($verification(now()->getTimestamp() - 300))->assertStatus(202);
    }

    public function test_prune_forgets_the_jtis_of_sets_too_old_to_be_accepted(): void
    {
        config(['lanyard.signals.max_age' => 600]);
        $this->freezeTime();
        $this->sender(['event_types' => [Effects::VERIFICATION]]);
        foreach (['old' => 590, 'new' => 10] as $jti => $age) {
            $this->push($this->set(['jti' => $jti, 'iat' => now()->getTimestamp() - $age, 'events' => [Effects::VERIFICATION => []]]))->assertStatus(202);
        }

        $this->travel(11)->seconds();
        $this->assertSame(0, Artisan::call('lanyard:prune'));

        $this->assertSame([hash('sha256', 'new')], DB::table('lanyard_received_signals')->pluck('jti_hash')->all());
        $this->assertStringContainsString('Deleted the jtis of 1 received signals past their age.', Artisan::output());
    }

    public function test_junk_under_a_senders_iss_doesnt_use_up_its_limit(): void
    {
        config(['lanyard.rate_limits.signals_per_sender_per_minute' => 2]);
        $this->sender(['event_types' => [Effects::VERIFICATION]]);
        $verification = fn () => $this->set(['jti' => (string) Str::uuid(), 'events' => [Effects::VERIFICATION => []]]);

        foreach (range(1, 5) as $attempt) {
            $this->assertRefused($this->push($this->set(pair: 'other-ec'), address: '192.0.2.1'), 'invalid_key');
        }

        $this->push($verification(), address: '192.0.2.2')->assertStatus(202);
        $this->push($verification(), address: '192.0.2.3')->assertStatus(202);
        $this->push($verification(), address: '192.0.2.4')->assertStatus(429)->assertHeader('Retry-After')->assertHeader('Content-Language', 'en')->assertJson(['err' => 'invalid_request']);

        $this->travel(1)->minute();
        $this->push($verification(), address: '192.0.2.4')->assertStatus(202);
    }

    public function test_a_signed_set_refused_after_its_signature_or_replayed_doesnt_use_up_the_senders_limit(): void
    {
        config(['lanyard.rate_limits.signals_per_sender_per_minute' => 2]);
        $this->sender(['event_types' => [Effects::VERIFICATION]]);
        $verification = fn (array $claims = []) => $this->set(['jti' => (string) Str::uuid(), 'events' => [Effects::VERIFICATION => []], ...$claims]);
        $accepted = $verification();
        $this->push($accepted, address: '192.0.2.1')->assertStatus(202);

        foreach (range(1, 3) as $attempt) {
            $this->assertRefused($this->push($verification(['aud' => 'https://another-receiver.example']), address: '192.0.2.2'), 'invalid_audience');
            $this->assertRefused($this->push($verification(['iat' => now()->subDays(30)->getTimestamp()]), address: '192.0.2.3'), 'invalid_request');
            $this->assertRefused($this->push($this->set(), address: '192.0.2.4'), 'access_denied');
            $this->push($accepted, address: '192.0.2.5')->assertStatus(202);
        }

        $this->push($verification(), address: '192.0.2.6')->assertStatus(202);
        $this->push($verification(), address: '192.0.2.6')->assertStatus(429);
    }

    public function test_requests_count_per_address_before_anything_is_verified(): void
    {
        config(['lanyard.rate_limits.signals_per_address_per_minute' => 3]);
        $this->sender();

        foreach (range(1, 3) as $attempt) {
            $this->assertRefused($this->push('junk', address: '192.0.2.1'), 'invalid_request');
        }

        $this->push($this->set(), address: '192.0.2.1')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertNothingHappened();
        $this->push($this->set(), address: '192.0.2.2')->assertStatus(202);
    }

    public function test_the_route_is_outside_the_web_group_and_sets_no_cookie(): void
    {
        $this->assertSame([NoSniff::class], Route::getRoutes()->getByName('lanyard.signals')?->gatherMiddleware());

        $this->sender(['event_types' => [Effects::VERIFICATION]]);
        $this->push($this->set(['events' => [Effects::VERIFICATION => []]]))->assertStatus(202)->assertHeaderMissing('Set-Cookie');
    }

    /**
     * An app sender bound to the app, with an EC and an RSA key inline, sending a compromise, a revoked session or a verification.
     *
     * @param  array<string, mixed>  $settings
     */
    private function sender(array $settings = [], string $issuer = self::SENDER): void
    {
        app(Senders::class)->save($issuer, [
            'jwks' => (string) json_encode(['keys' => [self::jwk('ec'), self::jwk('rsa')]]),
            'event_types' => [Effects::CREDENTIAL_COMPROMISE, Effects::SESSION_REVOKED],
            'client_id' => $this->client->id,
            ...$settings,
        ]);
    }

    /**
     * A SET from the sender about Ada, signed with the named key pair under its own kid; a null claim or header member is left out.
     *
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $header
     */
    private function set(array $claims = [], array $header = [], string $pair = 'ec', string $algorithm = 'ES256'): string
    {
        $header = array_filter(['typ' => 'secevent+jwt', 'kid' => $pair, ...$header], fn (mixed $value) => $value !== null);
        $kid = $header['kid'] ?? null;
        unset($header['kid']);

        return JWT::encode($this->claims($claims), self::keyPair($pair)[0], $algorithm, is_string($kid) ? $kid : null, $header);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private function claims(array $claims = []): array
    {
        return array_filter([
            'iss' => self::SENDER,
            'aud' => app(Tokens::class)->issuer(),
            'iat' => now()->getTimestamp(),
            'jti' => (string) Str::uuid(),
            'sub_id' => $this->issSub(),
            'events' => [Effects::CREDENTIAL_COMPROMISE => ['credential_type' => 'password']],
            ...$claims,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * A JWT with this header and claims, and no signature.
     *
     * @param  array<string, mixed>  $header
     */
    private function unsigned(array $header, string $claims): string
    {
        return Base64Url::encode((string) json_encode($header)).'.'.Base64Url::encode($claims).'.';
    }

    /** @return array{format: string, iss: string, sub: string} Ada as the client knows her */
    private function issSub(?Client $client = null): array
    {
        return ['format' => 'iss_sub', 'iss' => app(Tokens::class)->issuer(), 'sub' => $this->subOfAdaAt($client ?? $this->client)];
    }

    private function subOfAdaAt(Client $client): string
    {
        return (string) DB::table('lanyard_grants')->where(['user_id' => $this->ada->getKey(), 'client_id' => $client->id])->value('sub');
    }

    /** @return TestResponse<Response> */
    private function push(string $set, string $contentType = 'application/secevent+jwt', string $address = '127.0.0.1'): TestResponse
    {
        return $this->call('POST', route('lanyard.signals'), server: ['CONTENT_TYPE' => $contentType, 'REMOTE_ADDR' => $address], content: $set);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return TestResponse<Response>
     */
    private function assertRefused(TestResponse $response, string $err): TestResponse
    {
        return $response->assertStatus(400)
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Content-Language', 'en')
            ->assertJson(['err' => $err])
            ->assertJsonStructure(['err', 'description']);
    }

    /** Ada is still signed in to the host, and to the app. */
    private function assertNothingHappened(): void
    {
        $this->withToken($this->adasSignIn['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        $this->assertSame([], $this->logoutTokenSids($this->client));
        $this->assertStringContainsString('code=', $this->silentSignIn(), 'Ada is still signed in to the host.');
    }

    /** Ada's host session is gone: a silent sign in finds nobody. */
    private function assertSignedOutOfTheHost(): void
    {
        $this->assertStringContainsString('error=login_required', $this->silentSignIn());
    }

    /** Where a silent sign in to the app sends this browser. */
    private function silentSignIn(): string
    {
        return (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid',
            'prompt' => 'none',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
    }

    /** @return array<string, string> the named key pair's public JWK, under the pair's name as its kid */
    private static function jwk(string $pair): array
    {
        return [...self::keyPair($pair)[1], 'kid' => $pair];
    }

    /** @return array{0: string, 1: array<string, string>} made once per run: an RSA or EC P-256 private key, and its public JWK */
    private static function keyPair(string $name): array
    {
        return self::$keyPairs[$name] ??= (function () use ($name) {
            $key = openssl_pkey_new($name === 'rsa'
                ? ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]
                : ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            if ($key === false || ! openssl_pkey_export($key, $pem) || ! is_string($pem) || ! is_array($details = openssl_pkey_get_details($key))) {
                throw new RuntimeException('OpenSSL made no key: '.openssl_error_string());
            }

            return [$pem, $name === 'rsa'
                ? ['kty' => 'RSA', 'n' => Base64Url::encode($details['rsa']['n']), 'e' => Base64Url::encode($details['rsa']['e'])]
                : ['kty' => 'EC', 'crv' => 'P-256', 'x' => Base64Url::encode(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => Base64Url::encode(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))]];
        })();
    }
}
