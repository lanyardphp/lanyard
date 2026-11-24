<?php

namespace Lanyard\Connect\Tests\Feature;

use Closure;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Connect\AgentTokens;
use Lanyard\Connect\Http\Controllers\SecurityEventController;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use SessionHandlerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The SSF receiver (RFC 8935 push): the receiver tests ported from the
 * relying party, and what credential-change and assurance-level-change do. Four
 * local sessions, begun a minute ago: s1 and s2 in provider session
 * idp-session-1 and s3 in idp-session-2, all of pairwise-sub-1, and s4 of
 * someone else.
 */
class SecurityEventsTest extends TestCase
{
    private const array EVERYONE = ['s1', 's2', 's3', 's4'];

    private bool $sessionsTableFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->localSession('s1', 'idp-session-1');
        $this->localSession('s2', 'idp-session-1');
        $this->localSession('s3', 'idp-session-2');
        $this->localSession('s4', 'idp-session-3', sub: 'pairwise-sub-2');
    }

    #[Test]
    public function it_ends_every_local_session_of_the_revoked_provider_session(): void
    {
        $idp = new FakeIdp;

        $this->push($idp->securityEvent())->assertStatus(202)->assertContent('');

        $this->assertSame(['s3', 's4'], $this->remaining());
        $this->assertSame(['', '', 'payload of s3'], [$this->store()->read('s1'), $this->store()->read('s2'), $this->store()->read('s3')]);
    }

    /** @param  array<string, mixed>  $subject */
    #[Test]
    #[DataProvider('personWideSubjects')]
    public function it_ends_every_session_of_the_person_when_the_subject_names_no_session(array $subject): void
    {
        $idp = new FakeIdp;

        $this->push($idp->securityEvent(['sub_id' => $subject]))->assertStatus(202);

        $this->assertSame(['s4'], $this->remaining());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function personWideSubjects(): array
    {
        $person = ['format' => 'iss_sub', 'iss' => 'https://idp.example', 'sub' => 'pairwise-sub-1'];

        return [
            'a simple iss_sub subject' => [$person],
            'a complex subject with only the user' => [['format' => 'complex', 'user' => $person]],
            'a complex subject whose session is not opaque' => [['format' => 'complex', 'user' => $person, 'session' => ['format' => 'email', 'email' => 'x@example.com']]],
        ];
    }

    #[Test]
    public function it_answers_a_redelivered_set_as_it_answered_the_first_delivery(): void
    {
        $set = (new FakeIdp)->securityEvent();

        $this->push($set)->assertStatus(202);
        $this->push($set)->assertStatus(202)->assertContent('');

        $this->assertSame(['s3', 's4'], $this->remaining());
    }

    #[Test]
    public function it_never_ends_a_session_that_began_after_the_revocation(): void
    {
        $idp = new FakeIdp;
        $revokedAnHourAgo = [SecurityEventController::SESSION_REVOKED => ['event_timestamp' => time() - 3600]];

        $this->push($idp->securityEvent(['events' => $revokedAnHourAgo]))->assertStatus(202);

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    /** @param  Closure(int): array<string, mixed>  $claims  given the time the test runs */
    #[Test]
    #[DataProvider('lateSets')]
    public function a_late_set_doesnt_end_a_newer_session(Closure $claims): void
    {
        $idp = new FakeIdp;
        $this->localSession('newer', 'idp-session-1');

        $this->push($idp->securityEvent($claims(time())))->assertStatus(202);

        $this->assertSame(['newer', 's3', 's4'], $this->remaining());
    }

    /**
     * Times relative to the test's own: PHPUnit calls a data provider before
     * the run, which can be a minute before the test.
     *
     * @return array<string, array{Closure(int): array<string, mixed>}>
     */
    public static function lateSets(): array
    {
        $revoked = fn (int $now, array $event) => ['iat' => $now - 45, 'events' => [SecurityEventController::SESSION_REVOKED => $event]];

        return [
            'by its event_timestamp' => [fn (int $now) => ['iat' => $now] + $revoked($now, ['event_timestamp' => $now - 45])],
            'by its iat without one' => [fn (int $now) => $revoked($now, [])],
            'by its iat when its event_timestamp is later' => [fn (int $now) => $revoked($now, ['event_timestamp' => $now + 60])],
        ];
    }

    /** @param  Closure(FakeIdp): string  $set */
    #[Test]
    #[DataProvider('ignoredSets')]
    public function it_acknowledges_and_ignores(Closure $set): void
    {
        $this->push($set(new FakeIdp))->assertStatus(202)->assertContent('');

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    /** @return array<string, array{Closure(FakeIdp): string}> */
    public static function ignoredSets(): array
    {
        return [
            'someone it does not know' => [fn (FakeIdp $idp) => $idp->securityEvent(['sub_id' => ['format' => 'iss_sub', 'iss' => $idp->issuer, 'sub' => 'a-stranger']])],
            'a subject at another issuer' => [fn (FakeIdp $idp) => $idp->securityEvent(['sub_id' => ['format' => 'iss_sub', 'iss' => 'https://elsewhere.example', 'sub' => 'pairwise-sub-1']])],
            'an email subject' => [fn (FakeIdp $idp) => $idp->securityEvent(['sub_id' => ['format' => 'email', 'email' => 'alice@example.com']])],
            'an event it does not act on' => [fn (FakeIdp $idp) => $idp->securityEvent(['events' => ['https://schemas.openid.net/secevent/caep/event-type/token-claims-change' => ['claims' => ['role' => 'ro']]]])],
            'a stream verification' => [fn (FakeIdp $idp) => $idp->securityEvent(['sub_id' => ['format' => 'opaque', 'id' => 'stream-1'], 'events' => ['https://schemas.openid.net/secevent/ssf/event-type/verification' => ['state' => 'abc']]])],
        ];
    }

    /** @param  Closure(FakeIdp): string  $set */
    #[Test]
    #[DataProvider('invalidSets')]
    public function it_refuses_a_security_event_token(Closure $set, string $err): void
    {
        $this->push($set(new FakeIdp))
            ->assertStatus(400)
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Content-Language', 'en')
            ->assertJson(['err' => $err])
            ->assertJsonStructure(['err', 'description']);

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    /** @return array<string, array{Closure(FakeIdp): string, string}> */
    public static function invalidSets(): array
    {
        $revoked = [SecurityEventController::SESSION_REVOKED => []];

        return [
            'from an issuer it has no provider for' => [fn (FakeIdp $idp) => $idp->securityEvent(['iss' => 'https://evil.example']), 'invalid_issuer'],
            'for another receiver' => [fn (FakeIdp $idp) => $idp->securityEvent(['aud' => 'client-b']), 'invalid_audience'],
            'for several receivers' => [fn (FakeIdp $idp) => $idp->securityEvent(['aud' => [FakeIdp::CLIENT_ID, 'client-b']]), 'invalid_audience'],
            'with a bad signature' => [fn (FakeIdp $idp) => JWT::encode(['iss' => $idp->issuer], FakeIdp::keyPair(FakeIdp::KID)[0], 'RS256', FakeIdp::KID, ['typ' => 'secevent+jwt']), 'invalid_key'],
            'signed with a key the provider does not publish' => [fn (FakeIdp $idp) => $idp->securityEvent(header: ['kid' => 'unknown-key']), 'invalid_key'],
            'signed with HS256 under the public key' => [fn (FakeIdp $idp) => $idp->forged('HS256', $idp->securityEvent()), 'invalid_key'],
            'unsigned (alg none)' => [fn (FakeIdp $idp) => $idp->forged('none', $idp->securityEvent()), 'invalid_key'],
            'that is a logout token' => [fn (FakeIdp $idp) => $idp->logoutToken(), 'invalid_request'],
            'that is an ID token' => [fn (FakeIdp $idp) => $idp->idToken(), 'invalid_request'],
            'untyped' => [fn (FakeIdp $idp) => $idp->securityEvent(header: ['typ' => null]), 'invalid_request'],
            'with a sub claim' => [fn (FakeIdp $idp) => $idp->securityEvent(['sub' => 'pairwise-sub-1']), 'invalid_request'],
            'with an exp claim' => [fn (FakeIdp $idp) => $idp->securityEvent(['exp' => time() + 60]), 'invalid_request'],
            'with an exp claim that passed' => [fn (FakeIdp $idp) => $idp->securityEvent(['exp' => time() - 60]), 'invalid_request'],
            'without a jti' => [fn (FakeIdp $idp) => $idp->securityEvent(['jti' => null]), 'invalid_request'],
            'issued too long ago' => [fn (FakeIdp $idp) => $idp->securityEvent(['iat' => time() - 86400 - 60]), 'invalid_request'],
            'issued in the future' => [fn (FakeIdp $idp) => $idp->securityEvent(['iat' => time() + 3600]), 'invalid_request'],
            'with two events' => [fn (FakeIdp $idp) => $idp->securityEvent(['events' => [...$revoked, 'https://example.com/other-event' => []]]), 'invalid_request'],
            'with an event that is not an object' => [fn (FakeIdp $idp) => $idp->securityEvent(['events' => [SecurityEventController::SESSION_REVOKED => 'revoked']]), 'invalid_request'],
            'without a subject' => [fn (FakeIdp $idp) => $idp->securityEvent(['sub_id' => null]), 'invalid_request'],
            'that is missing' => [fn () => '', 'invalid_request'],
        ];
    }

    #[Test]
    public function it_refuses_a_set_that_is_not_sent_as_application_secevent_jwt(): void
    {
        $idp = new FakeIdp;

        $this->push($idp->securityEvent(), 'application/x-www-form-urlencoded')
            ->assertStatus(400)->assertJson(['err' => 'invalid_request']);

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function its_iss_picks_the_provider_and_only_that_providers_sessions_end(): void
    {
        new FakeIdp;
        $other = new FakeIdp('other', 'https://other.example');
        $this->localSession('newer', 'idp-session-1', provider: 'other');

        $this->push($other->securityEvent())->assertStatus(202);
        $this->push($other->securityEvent(['iss' => 'https://idp.example']))->assertStatus(400)->assertJson(['err' => 'invalid_key']);

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    #[Test]
    public function a_set_is_refused_as_a_logout_token(): void
    {
        $idp = new FakeIdp;

        $this->postLogoutToken($idp->securityEvent())->assertStatus(400)
            ->assertExactJson(['error' => 'invalid_request', 'error_description' => 'Not a logout token.']);

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    #[Test]
    public function back_channel_logout_shares_the_action_and_a_sid_alone_decides(): void
    {
        $idp = new FakeIdp;

        $this->postLogoutToken($idp->logoutToken(['sub' => 42]))->assertOk();

        $this->assertSame(['s3', 's4'], $this->remaining());
    }

    #[Test]
    public function it_signs_out_a_browser_whose_provider_session_was_revoked(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['sid' => 'idp-session-9']);
        $this->get('/')->assertSee('Signed in as');

        $revoked = ['format' => 'complex', 'user' => ['format' => 'iss_sub', 'iss' => $idp->issuer, 'sub' => 'pairwise-sub-1'], 'session' => ['format' => 'opaque', 'id' => 'idp-session-9']];
        $this->push($idp->securityEvent(['sub_id' => $revoked]))->assertStatus(202);

        $this->get('/private')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    #[Test]
    public function the_route_is_in_no_middleware_group_so_it_gets_no_session_and_no_csrf_check(): void
    {
        $router = app('router');

        $this->assertSame([], $router->gatherRouteMiddleware($router->getRoutes()->getByName('oidc.ssf-events')));
    }

    #[Test]
    public function a_failure_while_acting_answers_500_and_the_set_sent_again_is_carried_out(): void
    {
        $set = (new FakeIdp)->securityEvent();
        $this->sessionsTableFails = true;
        DB::beforeExecuting(function (string $query) {
            if ($this->sessionsTableFails && preg_match('/^delete from [`"]sessions[`"]/', $query)) {
                throw new RuntimeException('The sessions table is unavailable.');
            }
        });

        $this->push($set)->assertServerError();
        $this->sessionsTableFails = false;

        $this->push($set)->assertStatus(202);
        $this->assertSame(['s3', 's4'], $this->remaining());
    }

    #[Test]
    public function it_reads_the_ssf_configuration_at_the_well_known_segment_before_the_issuers_path(): void
    {
        $idp = new FakeIdp(issuer: 'https://idp.example/tenant');

        $this->push($idp->securityEvent())->assertStatus(202);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://idp.example/.well-known/ssf-configuration/tenant');
        $this->assertSame(['s3', 's4'], $this->remaining());
    }

    #[Test]
    #[DataProvider('keySets')]
    public function it_checks_the_signature_with_the_keys_the_ssf_configuration_names(bool $ssfKeysHoldTheKey, int $status): void
    {
        $idp = new FakeIdp;
        $otherKey = FakeIdp::keyPair(FakeIdp::KID)[1];
        $idp->ssfConfiguration = ['jwks_uri' => 'https://idp.example/set-keys'];
        $idp->metadata['jwks_uri'] = 'https://idp.example/id-token-keys';
        Http::fake([
            'https://idp.example/set-keys' => Http::response(['keys' => [$ssfKeysHoldTheKey ? $idp->jwk : $otherKey]]),
            'https://idp.example/id-token-keys' => Http::response(['keys' => [$ssfKeysHoldTheKey ? $otherKey : $idp->jwk]]),
        ]);

        $this->push($idp->securityEvent())->assertStatus($status);
    }

    /** @return array<string, array{bool, int}> */
    public static function keySets(): array
    {
        return [
            'which hold its key' => [true, 202],
            'which do not, though discovery\'s keys do' => [false, 400],
        ];
    }

    #[Test]
    public function an_ssf_configuration_naming_another_issuer_is_answered_503(): void
    {
        $idp = new FakeIdp;
        $idp->ssfConfiguration = ['issuer' => 'https://evil.example'];

        $this->push($idp->securityEvent())->assertStatus(503)
            ->assertExactJson(['err' => 'temporarily_unavailable', 'description' => 'The SSF configuration names a different issuer.']);

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    #[Test]
    public function a_provider_without_an_ssf_configuration_is_asked_once_a_minute_and_still_signs_people_in(): void
    {
        $idp = new FakeIdp;
        $idp->ssfConfiguration = null;
        $asked = fn () => Http::recorded(fn (Request $request) => str_contains($request->url(), 'ssf-configuration'))->count();

        $this->push($idp->securityEvent())->assertStatus(503);
        $this->push($idp->securityEvent())->assertStatus(503);
        $this->assertSame(1, $asked());

        $this->authorizeQuery($this->get('/login'));

        $this->travel(61)->seconds();
        $this->push($idp->securityEvent())->assertStatus(503);
        $this->assertSame(2, $asked());
    }

    #[Test]
    public function unknown_keys_fetch_the_providers_keys_again_at_most_once_a_minute(): void
    {
        $idp = new FakeIdp;
        $fetched = fn () => Http::recorded(fn (Request $request) => $request->url() === 'https://idp.example/jwks')->count();
        $this->push($idp->securityEvent())->assertStatus(202);

        foreach (range(1, 3) as $attempt) {
            $this->push($idp->securityEvent(header: ['kid' => "unknown-{$attempt}"]))->assertStatus(400);
        }

        $this->assertSame(2, $fetched());

        $this->travel(61)->seconds();
        $this->push($idp->securityEvent(header: ['kid' => 'unknown-4']))->assertStatus(400);
        $this->assertSame(3, $fetched());
    }

    #[Test]
    #[DataProvider('credentialChanges')]
    public function a_credential_change_ends_every_session_of_the_person_as_the_rule_says(string $rule, string $credentialType, string $changeType, bool $signsOut): void
    {
        match ($rule) {
            'the default' => null,
            'a config without the key' => config(['lanyard-connect.signals' => null]),
            default => config(['lanyard-connect.signals.credential_change' => $rule]),
        };
        $idp = new FakeIdp;

        $this->push($idp->securityEvent(['events' => [SecurityEventController::CREDENTIAL_CHANGE => [
            'credential_type' => $credentialType, 'change_type' => $changeType, 'event_timestamp' => time(),
        ]]]))->assertStatus(202);

        $this->assertSame($signsOut ? ['s4'] : self::EVERYONE, $this->remaining());
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function credentialChanges(): iterable
    {
        foreach (['the default', 'a config without the key', 'revoked'] as $rule) {
            yield "{$rule}: a password updated" => [$rule, 'password', 'update', true];
            yield "{$rule}: a password deleted" => [$rule, 'password', 'delete', true];
            yield "{$rule}: a password created" => [$rule, 'password', 'create', false];
            yield "{$rule}: a security key revoked" => [$rule, 'fido2-roaming', 'revoke', true];
            yield "{$rule}: an authenticator app deleted" => [$rule, 'app', 'delete', true];
            yield "{$rule}: an authenticator app added" => [$rule, 'app', 'create', false];
            yield "{$rule}: a passkey updated" => [$rule, 'fido2-platform', 'update', false];
        }

        yield 'sign_out: an authenticator app added' => ['sign_out', 'app', 'create', true];
        yield 'sign_out: a passkey updated' => ['sign_out', 'fido2-platform', 'update', true];
        yield 'sign_out: a password updated' => ['sign_out', 'password', 'update', true];
        yield 'ignore: a password updated' => ['ignore', 'password', 'update', false];
        yield 'ignore: an authenticator app deleted' => ['ignore', 'app', 'delete', false];
    }

    #[Test]
    public function a_credential_change_leaves_sessions_that_began_after_it(): void
    {
        $idp = new FakeIdp;
        $this->localSession('newer', 'idp-session-1');

        $this->push($idp->securityEvent(['events' => [SecurityEventController::CREDENTIAL_CHANGE => [
            'credential_type' => 'password', 'change_type' => 'update', 'event_timestamp' => time() - 45,
        ]]]))->assertStatus(202);

        $this->assertSame(['newer', 's4'], $this->remaining());
    }

    #[Test]
    public function an_unknown_credential_change_rule_answers_500_and_ends_nothing(): void
    {
        config(['lanyard-connect.signals.credential_change' => 'sometimes']);
        $idp = new FakeIdp;

        $this->push($idp->securityEvent(['events' => [SecurityEventController::CREDENTIAL_CHANGE => ['credential_type' => 'password', 'change_type' => 'update']]]))
            ->assertServerError();

        $this->assertSame(self::EVERYONE, $this->remaining());
    }

    #[Test]
    public function a_fall_in_assurance_makes_step_up_ask_again_until_the_person_verifies(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['auth_time' => time() - 5]);
        $this->get('/danger')->assertOk();

        $this->push($this->assuranceChange($idp, 'decrease'))->assertStatus(202);

        $query = $this->authorizeQuery($this->get('/danger'));
        $this->assertSame('300', $query['max_age']);
        $this->answer($idp, $query, ['auth_time' => time()])->assertRedirect(url('/danger'));
        $this->get('/danger')->assertOk();
    }

    /** @param  Closure(int): array<string, mixed>  $change  over a decrease in the session the person signed in with, given the time the test runs */
    #[Test]
    #[DataProvider('changesThatLeaveTheStepUp')]
    public function an_assurance_change_that_leaves_the_step_up(Closure $change): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['auth_time' => time() - 200]);

        $this->push($this->assuranceChange($idp, ...$change(time())))->assertStatus(202);

        $this->get('/danger')->assertOk();
    }

    /** @return array<string, array{Closure(int): array<string, mixed>}> */
    public static function changesThatLeaveTheStepUp(): array
    {
        return [
            'an increase' => [fn () => ['direction' => 'increase']],
            'a fall in another provider session' => [fn () => ['sid' => 'idp-session-2']],
            'a fall from before the sign in, though its verification is older' => [fn (int $now) => ['at' => $now - 100]],
        ];
    }

    /** @param  array<string, mixed>  $change */
    #[Test]
    #[DataProvider('changesThatForgetTheStepUp')]
    public function an_assurance_change_that_forgets_the_step_up(array $change): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['auth_time' => time() - 5]);

        $this->push($this->assuranceChange($idp, ...$change))->assertStatus(202);

        $this->authorizeQuery($this->get('/danger'));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function changesThatForgetTheStepUp(): array
    {
        return [
            'a fall for the whole person' => [['sid' => null]],
            'a change without a direction' => [['direction' => null]],
        ];
    }

    #[Test]
    public function a_late_fall_from_earlier_keeps_the_later_one(): void
    {
        $idp = new FakeIdp;
        $this->signIn($idp, ['auth_time' => time() - 30]);

        $this->push($this->assuranceChange($idp, at: time() - 10))->assertStatus(202);
        $this->push($this->assuranceChange($idp, at: time() - 60))->assertStatus(202);

        $this->authorizeQuery($this->get('/danger'));
    }

    /** @param  Closure(FakeIdp): string  $set */
    #[Test]
    #[DataProvider('caepEvents')]
    public function a_caep_event_drops_the_cached_introspection_answers_about_its_person_and_keeps_anyone_elses(Closure $set): void
    {
        $idp = new FakeIdp;
        $idp->metadata['introspection_endpoint'] = 'https://idp.example/introspect';
        $subs = ['token-1' => 'pairwise-sub-1', 'token-2' => 'pairwise-sub-2'];
        Http::fake(['https://idp.example/introspect' => fn (Request $request) => Http::response(['active' => true, 'sub' => $subs[$request['token']], 'exp' => time() + 300])]);
        $ask = fn (string $token) => app(AgentTokens::class)->introspect(app(OidcClients::class)->for('default'), $token);
        $asked = fn (string $token) => Http::recorded(fn (Request $request) => $request->url() === 'https://idp.example/introspect' && $request['token'] === $token)->count();
        $ask('token-1');
        $ask('token-2');

        $this->push($set($idp))->assertStatus(202);
        $ask('token-1');
        $ask('token-2');

        $this->assertSame([2, 1], [$asked('token-1'), $asked('token-2')]);
    }

    /** @return array<string, array{Closure(FakeIdp): string}> each CAEP event the receiver acts on, about pairwise-sub-1 */
    public static function caepEvents(): array
    {
        return [
            'session-revoked' => [fn (FakeIdp $idp) => $idp->securityEvent()],
            'credential-change, which the rule ignores' => [fn (FakeIdp $idp) => $idp->securityEvent(['events' => [SecurityEventController::CREDENTIAL_CHANGE => ['credential_type' => 'fido2-roaming', 'change_type' => 'create']]])],
            'an assurance increase' => [fn (FakeIdp $idp) => $idp->securityEvent(['events' => [SecurityEventController::ASSURANCE_LEVEL_CHANGE => ['namespace' => 'NIST-AAL', 'current_level' => 'nist-aal2', 'previous_level' => 'nist-aal1', 'change_direction' => 'increase']]])],
        ];
    }

    #[Test]
    public function an_event_while_the_answer_is_on_its_way_isnt_lost_to_it(): void
    {
        $idp = new FakeIdp;
        $idp->metadata['introspection_endpoint'] = 'https://idp.example/introspect';
        $tokens = app(AgentTokens::class);
        $first = true;
        Http::fake(['https://idp.example/introspect' => function () use ($idp, $tokens, &$first) {
            // The person is revoked just after the provider made its first answer.
            if ($first) {
                $tokens->forget(app(OidcClients::class)->for('default')->provider, $idp->sub);
                $first = false;
            }

            return Http::response(['active' => true, 'sub' => $idp->sub, 'exp' => time() + 300]);
        }]);
        $oidc = app(OidcClients::class)->for('default');

        $tokens->introspect($oidc, 'token-1');
        $tokens->introspect($oidc, 'token-1');

        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === 'https://idp.example/introspect'));
    }

    /** An assurance-level-change SET for the person, in their provider session $sid (null: the whole person). */
    private function assuranceChange(FakeIdp $idp, ?string $direction = 'decrease', ?string $sid = 'idp-session-1', ?int $at = null): string
    {
        $person = ['format' => 'iss_sub', 'iss' => $idp->issuer, 'sub' => $idp->sub];
        $levels = $direction === 'increase' ? ['nist-aal2', 'nist-aal1'] : ['nist-aal1', 'nist-aal2'];

        return $idp->securityEvent([
            'sub_id' => $sid === null ? $person : ['format' => 'complex', 'user' => $person, 'session' => ['format' => 'opaque', 'id' => $sid]],
            'events' => [SecurityEventController::ASSURANCE_LEVEL_CHANGE => array_filter([
                'event_timestamp' => $at ?? time(),
                'namespace' => 'NIST-AAL',
                'current_level' => $levels[0],
                'previous_level' => $levels[1],
                'change_direction' => $direction,
            ])],
        ]);
    }

    /** @return TestResponse<Response> */
    private function push(string $set, string $contentType = 'application/secevent+jwt'): TestResponse
    {
        return $this->call('POST', '/api/ssf/events', server: ['CONTENT_TYPE' => $contentType, 'HTTP_ACCEPT' => 'application/json'], content: $set);
    }

    /** @return array<mixed> the session IDs of the setup's sessions and the newer one that are left */
    private function remaining(): array
    {
        return DB::table('sso_sessions')->whereIn('session_id', [...self::EVERYONE, 'newer'])->orderBy('session_id')->pluck('session_id')->all();
    }

    private function localSession(string $id, ?string $sid, string $sub = 'pairwise-sub-1', string $provider = 'default'): void
    {
        $store = $this->store();

        // The database handler takes every write after its first for an update of that one session.
        if ($store instanceof DatabaseSessionHandler) {
            $store->setExists(false);
        }

        $store->write($id, "payload of {$id}");

        DB::table('sso_sessions')->insert([
            'provider' => $provider,
            'sub' => $sub,
            'sid' => $sid,
            'session_id' => $id,
            'created_at' => now()->setTimestamp($id === 'newer' ? time() : time() - 60),
        ]);
    }

    private function store(): SessionHandlerInterface
    {
        return app('session')->driver(config('lanyard-connect.session_store'))->getHandler();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-connect.session_store', 'database');
    }
}
