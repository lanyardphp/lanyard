<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\RaisedMinimums;
use Lanyard\Agents\YourAgents;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Consent\Consents;
use Lanyard\Contracts\Assurance;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * The CAEP mapping: which events a
 * client with a stream is sent, naming whom and which session, and that a
 * client without one is sent none while its back-channel logout goes on.
 */
final class CaepEventsTest extends TestCase
{
    use SignsIn;

    private const string ISSUER = 'https://idp.example';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/ssf' => Http::response('', 202), '*.example/backchannel' => Http::response()]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function refusedCredentialChanges(): array
    {
        return [
            'a credential type' => ['passport', 'update', '"passport"'],
            'a change type' => ['password', 'reset', '"reset"'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function subjectFormats(): array
    {
        return ['complex' => [Stream::COMPLEX], 'iss_sub' => [Stream::ISS_SUB]];
    }

    /** @return array<string, array{string, string}> */
    public static function signOutsOfOneApp(): array
    {
        return [
            'access removed' => [SecurityEvents::ACCESS_REMOVED, 'The person may no longer use this app.'],
            'minimum raised' => [SecurityEvents::MINIMUM_RAISED, 'The minimum assurance level for this app was raised.'],
            'consent withdrawn' => [SecurityEvents::CONSENT_WITHDRAWN, 'The person took back what they allowed this app.'],
        ];
    }

    public function test_an_ended_session_sends_each_app_session_revoked_naming_the_session_by_its_own_sid(): void
    {
        [$a, $b] = [$this->appWithStream('app-a'), $this->appWithStream('app-b')];
        $this->host()->signIn(User::fixture());
        $sids = [$this->signInTo($a)['sid'], $this->signInTo($b)['sid']];

        $this->host()->endTheHostsWay();

        foreach ([$a, $b] as $i => $app) {
            $sets = $this->setsTo($app);
            $this->assertCount(1, $sets);
            $this->assertSame([
                'format' => 'complex',
                'user' => $this->person($app),
                'session' => ['format' => 'opaque', 'id' => $sids[$i]],
            ], $sets[0]['sub_id']);
            $this->assertSame(['event_timestamp', 'reason_admin'], array_keys($sets[0]['events'][Streams::SESSION_REVOKED]));
            $this->assertSame([$sids[$i]], $this->logoutTokenSids($app), 'Back-channel logout goes on beside the stream.');
        }
    }

    public function test_an_iss_sub_stream_is_told_an_ended_session_person_wide(): void
    {
        $app = $this->appWithStream('app', Stream::ISS_SUB);
        $this->host()->signIn(User::fixture());
        $this->signInTo($app);

        $this->host()->endTheHostsWay();

        $this->assertSame($this->person($app), $this->setsTo($app)[0]['sub_id']);
    }

    #[DataProvider('signOutsOfOneApp')]
    public function test_a_sign_out_of_one_app_sends_it_session_revoked_for_the_person_and_no_session(string $type, string $reason): void
    {
        foreach (self::subjectFormats() as [$format]) {
            $app = $this->appWithStream("app-{$format}", $format);
            $other = $this->appWithStream("other-{$format}");
            $user = User::fixture();
            $this->host()->signIn($user);
            $this->signInTo($app);
            $this->signInTo($other);

            $userId = (string) $user->getAuthIdentifier();
            match ($type) {
                SecurityEvents::ACCESS_REMOVED => app(SecurityEvents::class)->accessRemoved($userId, $app),
                SecurityEvents::MINIMUM_RAISED => app(SecurityEvents::class)->minimumRaised($userId, $app),
                SecurityEvents::CONSENT_WITHDRAWN => $this->withdraw($userId, $app),
                default => throw new LogicException("No sign-out of one app is {$type}."),
            };

            $set = $this->setsTo($app)[0];
            $person = $this->person($app);
            $this->assertSame($format === Stream::COMPLEX ? ['format' => 'complex', 'user' => $person] : $person, $set['sub_id']);
            $this->assertSame(['en' => $reason], $set['events'][Streams::SESSION_REVOKED]['reason_admin']);
            $this->assertCount(1, $this->logoutTokenSids($app));
            $this->assertSame([], $this->setsTo($other), 'Signed out of that app alone.');
        }
    }

    public function test_an_app_without_a_stream_gets_no_set_and_still_its_logout_token(): void
    {
        $plain = $this->registerApp('plain');
        $streamed = $this->appWithStream('streamed');
        $user = User::fixture();
        $this->host()->signIn($user);
        $this->signInTo($plain);
        $this->signInTo($streamed);

        app(SecurityEvents::class)->accessRemoved((string) $user->getAuthIdentifier(), $plain);
        $this->signInTo($plain);
        $this->host()->endTheHostsWay();

        $this->assertCount(2, $this->logoutTokenSids($plain));
        $this->assertSame([], $this->setsTo($plain));
        $this->assertSame(0, DB::table('lanyard_event_deliveries')->where('client_id', $plain->id)->where('channel', '<>', 'backchannel')->count());
        $this->assertCount(1, $this->setsTo($streamed));
    }

    public function test_a_credential_change_goes_to_every_app_with_a_stream_the_person_has_a_grant_at(): void
    {
        [$a, $b, $plain, $notTheirs] = [$this->appWithStream('app-a'), $this->appWithStream('app-b', Stream::ISS_SUB), $this->registerApp('plain'), $this->appWithStream('not-theirs')];
        $user = User::fixture();
        $this->host()->signIn($user);
        $this->signInTo($a);
        $this->signInTo($b);
        $this->signInTo($plain);
        $this->host()->signIn(User::fixture('Someone else'));
        $this->signInTo($notTheirs);

        app(SecurityEvents::class)->credentialChanged((string) $user->getAuthIdentifier(), 'fido2-roaming', 'create');

        $this->assertSame(['format' => 'complex', 'user' => $this->person($a)], $this->setsTo($a)[0]['sub_id']);
        $this->assertSame($this->person($b), $this->setsTo($b)[0]['sub_id']);
        foreach ([$a, $b] as $app) {
            $change = $this->setsTo($app)[0]['events'][Streams::CREDENTIAL_CHANGE];
            $this->assertSame(['fido2-roaming', 'create'], [$change['credential_type'], $change['change_type']]);
        }
        $this->assertSame([[], []], [$this->setsTo($plain), $this->setsTo($notTheirs)]);
        $this->assertSame([], $this->logoutTokenSids($a), 'A credential change signs nobody out at the IdP.');
        $this->assertSame([SecurityEvents::USER_TARGET, (string) $user->getAuthIdentifier()], array_values((array) DB::table('lanyard_security_events')
            ->where('type', SecurityEvents::CREDENTIAL_CHANGED)->sole(['target_type', 'user_id'])));
    }

    public function test_an_app_the_person_was_removed_from_hears_nothing_more_about_them_until_they_may_use_it_again(): void
    {
        [$removed, $kept] = [$this->appWithStream('removed'), $this->appWithStream('kept')];
        app(Assignments::class)->setAccess($removed, ClientAccess::Assigned, null);
        $user = User::fixture();
        $userId = (string) $user->getAuthIdentifier();
        app(Assignments::class)->assignPerson($removed, $user->email, null, null);
        $this->host()->signIn($user);
        $this->signInTo($removed);
        $this->signInTo($kept);

        $this->assertTrue(app(Assignments::class)->unassignPerson($removed, $user->email, null));
        $this->assertSame([Streams::SESSION_REVOKED], $this->typesSentTo($removed), 'The removal itself is told once.');

        app(SecurityEvents::class)->credentialChanged($userId, 'password', 'update');
        DB::transaction(fn () => app(SecurityEvents::class)->signalReceived($userId, null, true));

        $this->assertSame([Streams::SESSION_REVOKED], $this->typesSentTo($removed));
        $this->assertSame([Streams::CREDENTIAL_CHANGE], array_values(array_diff($this->typesSentTo($kept), [Streams::SESSION_REVOKED])));

        app(Assignments::class)->assignPerson($removed, $user->email, null, null);
        $this->host()->signIn($user);
        $this->signInTo($removed);
        app(SecurityEvents::class)->credentialChanged($userId, 'password', 'update');

        $sets = $this->setsTo($removed);
        $this->assertSame([Streams::SESSION_REVOKED, Streams::CREDENTIAL_CHANGE], $this->typesSentTo($removed));
        $this->assertSame(['format' => 'complex', 'user' => $this->person($removed)], $sets[1]['sub_id']);
    }

    public function test_applying_a_raised_minimum_now_tells_the_app_about_its_members_and_not_about_those_removed_from_it(): void
    {
        $app = $this->appWithStream('app');
        app(Assignments::class)->setAccess($app, ClientAccess::Assigned, null);
        [$member, $former] = [User::fixture(), User::fixture('Someone else')];
        foreach ([$member, $former] as $user) {
            app(Assignments::class)->assignPerson($app, $user->email, null, null);
            $this->host()->signIn($user);
            $this->signInTo($app);
        }
        app(Assignments::class)->unassignPerson($app, $former->email, null);
        $sub = fn (User $user) => (string) DB::table('lanyard_grants')->where(['client_id' => $app->id, 'user_id' => (string) $user->getAuthIdentifier()])->value('sub');
        $before = count($this->setsTo($app));

        app(RaisedMinimums::class)->applyAt($app);

        $this->assertSame([$sub($member)], array_map(fn (array $set) => $set['sub_id']['user']['sub'] ?? $set['sub_id']['sub'], array_slice($this->setsTo($app), $before)));
    }

    public function test_withdrawing_consent_at_an_app_the_person_was_removed_from_tells_its_stream_nothing_more(): void
    {
        $app = $this->appWithStream('app');
        app(Assignments::class)->setAccess($app, ClientAccess::Assigned, null);
        $user = User::fixture();
        $userId = (string) $user->getAuthIdentifier();
        app(Assignments::class)->assignPerson($app, $user->email, null, null);
        $this->host()->signIn($user);
        $this->signInTo($app);

        app(Assignments::class)->unassignPerson($app, $user->email, null);
        $this->assertSame([Streams::SESSION_REVOKED], $this->typesSentTo($app), 'The removal itself is told once.');

        app(SecurityEvents::class)->consentWithdrawn($userId, $app);

        $this->assertSame([Streams::SESSION_REVOKED], $this->typesSentTo($app));
        $this->assertSame(2, DB::table('lanyard_security_events')->where('client_id', $app->id)->where('user_id', $userId)->count(), 'The withdrawal is still recorded.');
    }

    public function test_an_assignment_that_expired_before_the_sweep_ended_it_stops_the_person_wide_events_at_once(): void
    {
        $app = $this->appWithStream('app');
        app(Assignments::class)->setAccess($app, ClientAccess::Assigned, null);
        $user = User::fixture();
        app(Assignments::class)->assignPerson($app, $user->email, now()->addHour(), null);
        $this->host()->signIn($user);
        $this->signInTo($app);

        $this->travel(2)->hours();
        app(SecurityEvents::class)->credentialChanged((string) $user->getAuthIdentifier(), 'password', 'update');

        $this->assertSame([], $this->typesSentTo($app));
    }

    #[DataProvider('refusedCredentialChanges')]
    public function test_a_credential_change_caep_doesnt_define_is_refused_and_records_nothing(string $credentialType, string $changeType, string $named): void
    {
        try {
            app(SecurityEvents::class)->credentialChanged('someone', $credentialType, $changeType);
            $this->fail('It was taken.');
        } catch (InvalidArgumentException $refusal) {
            $this->assertStringContainsString($named, $refusal->getMessage());
        }

        $this->assertSame(0, DB::table('lanyard_security_events')->count());
    }

    public function test_a_redemption_at_a_higher_level_tells_each_other_app_in_the_session_once(): void
    {
        [$a, $b, $plain] = [$this->appWithStream('app-a'), $this->appWithStream('app-b'), $this->registerApp('plain')];
        $this->host()->signIn(User::fixture(), 'low');
        $sidAtA = $this->signInTo($a)['sid'];
        $this->signInTo($plain);

        $this->host()->raise('high');
        $this->signInTo($b);

        $this->assertSame([[
            'namespace' => self::ISSUER,
            'current_level' => 'high',
            'previous_level' => 'low',
            'change_direction' => 'increase',
        ]], $this->levelChangesTo($a));
        $this->assertSame(['format' => 'complex', 'user' => $this->person($a), 'session' => ['format' => 'opaque', 'id' => $sidAtA]], $this->setsTo($a)[0]['sub_id']);
        $this->assertSame([], $this->setsTo($b), 'The app redeeming is told by its ID token.');
        $this->assertSame(['app-a' => 'high', 'app-b' => 'high', 'plain' => 'low'], $this->levelsLastTold(), 'An app without a stream was told nothing new.');

        $this->signInTo($a);
        $this->signInTo($b);

        $this->assertCount(1, $this->setsTo($a), 'Nothing changed since.');
        $this->assertSame([], $this->setsTo($b));
    }

    public function test_a_redemption_at_a_lower_level_tells_the_others_it_fell(): void
    {
        [$a, $b] = [$this->appWithStream('app-a'), $this->appWithStream('app-b')];
        $this->host()->signIn(User::fixture(), 'high');
        $this->signInTo($a);

        $this->host()->raise('low');
        $this->signInTo($b);

        $this->assertSame([[
            'namespace' => self::ISSUER,
            'current_level' => 'low',
            'previous_level' => 'high',
            'change_direction' => 'decrease',
        ]], $this->levelChangesTo($a));
        $this->assertSame(['app-a' => 'low', 'app-b' => 'low'], $this->levelsLastTold());
    }

    public function test_an_acr_picked_from_essential_values_shows_a_rise_but_never_a_fall(): void
    {
        [$a, $b] = [$this->appWithStream('app-a'), $this->appWithStream('app-b')];
        $this->host()->signIn(User::fixture(), 'high');
        $this->signInTo($a);

        $this->redeem($b, $this->codeWithEssentialAcr($b, ['low']))->assertOk();

        $this->assertSame([], $this->setsTo($a), 'The session is still high: low is only what app B asked for.');
        $this->assertSame(['app-a' => 'high', 'app-b' => 'low'], $this->levelsLastTold());

        $this->redeem($a, $this->codeWithEssentialAcr($a, ['high']))->assertOk();

        $this->assertSame([[
            'namespace' => self::ISSUER,
            'current_level' => 'high',
            'previous_level' => 'low',
            'change_direction' => 'increase',
        ]], $this->levelChangesTo($b), 'B was told low, and the session meets high.');
    }

    public function test_aal1_to_aal3_go_out_in_the_nist_aal_namespace(): void
    {
        [$a, $b] = [$this->appWithStream('app-a'), $this->appWithStream('app-b')];
        $this->host()->signIn(User::fixture());
        $this->signInTo($a);
        $this->signInTo($b);
        $session = (string) DB::table('lanyard_session_clients')->where('client_id', $a->id)->value('idp_session_id');
        DB::table('lanyard_session_clients')->where('client_id', $a->id)->update(['acr' => 'aal3']);
        $this->app->instance(Assurance::class, $this->aalHost());

        app(SecurityEvents::class)->levelTold($b->id, ['acr' => 'aal2', 'session' => $session, 'claims' => ClaimsRequest::fromArray([])]);

        $this->assertSame([[
            'namespace' => 'NIST-AAL',
            'current_level' => 'nist-aal2',
            'previous_level' => 'nist-aal3',
            'change_direction' => 'decrease',
        ]], $this->levelChangesTo($a));
    }

    public function test_a_level_the_host_no_longer_declares_is_below_every_other(): void
    {
        [$a, $b] = [$this->appWithStream('app-a'), $this->appWithStream('app-b')];
        $this->host()->signIn(User::fixture());
        $this->signInTo($a);
        DB::table('lanyard_session_clients')->where('client_id', $a->id)->update(['acr' => 'aal1']);

        $this->signInTo($b);

        $this->assertSame([[
            'namespace' => self::ISSUER,
            'current_level' => 'low',
            'previous_level' => 'aal1',
            'change_direction' => 'increase',
        ]], $this->levelChangesTo($a));
    }

    private function appWithStream(string $name, string $subjectFormat = Stream::COMPLEX): Client
    {
        $app = $this->registerApp($name);
        app(Streams::class)->setByOperator($app, Stream::PUSH, "https://{$name}.example/ssf");
        app(Streams::class)->setSubjectFormat($app, $subjectFormat);

        return $app;
    }

    /** @return array{format: string, iss: string, sub: string} how the app's SETs name the person: by its own pairwise sub */
    private function person(Client $app): array
    {
        return ['format' => 'iss_sub', 'iss' => self::ISSUER, 'sub' => (string) DB::table('lanyard_grants')->where('client_id', $app->id)->value('sub')];
    }

    /** @return list<array<string, mixed>> the claims of every SET pushed to the app, in order */
    private function setsTo(Client $app): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (Request $request) => $request->url() === "https://{$app->name}.example/ssf")
            ->map(function (Request $request) {
                $token = (new Parser(new JoseEncoder))->parse($request->body() ?: $this->fail('An empty push.'));
                $this->assertInstanceOf(UnencryptedToken::class, $token);

                return $token->claims()->all();
            })
            ->all());
    }

    /** @return list<string> the event type of every SET pushed to the app, in order */
    private function typesSentTo(Client $app): array
    {
        return array_map(fn (array $set) => (string) array_key_first($set['events']), $this->setsTo($app));
    }

    /** @return list<array<string, mixed>> the assurance-level-change events pushed to the app */
    private function levelChangesTo(Client $app): array
    {
        $changes = array_filter(array_map(fn (array $set) => $set['events'][Streams::ASSURANCE_LEVEL_CHANGE] ?? null, $this->setsTo($app)));

        return array_values(array_map(fn (array $change) => array_diff_key($change, ['event_timestamp' => true, 'reason_admin' => true]), $changes));
    }

    /** @return array<string, string|null> by app name, on each live session row */
    private function levelsLastTold(): array
    {
        return DB::table('lanyard_session_clients')
            ->join('lanyard_clients', 'lanyard_clients.id', '=', 'lanyard_session_clients.client_id')
            ->whereNull('security_event_id')
            ->orderBy('lanyard_clients.name')
            ->pluck('lanyard_session_clients.acr', 'lanyard_clients.name')
            ->all();
    }

    /** @param  list<string>  $values */
    private function codeWithEssentialAcr(Client $client, array $values): string
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            'claims' => json_encode(['id_token' => ['acr' => ['essential' => true, 'values' => $values]]]),
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return is_string($query['code'] ?? null) ? $query['code'] : $this->fail("No code: {$location}");
    }

    /** A host whose levels are NIST's, for the mapping alone: it signs nobody in. */
    private function aalHost(): Assurance
    {
        return new class implements Assurance
        {
            public function context(HttpRequest $request, AssuranceRequirement $requirement): AuthenticationContext
            {
                throw new LogicException('Not for signing in.');
            }

            public function stepUp(HttpRequest $request, AssuranceRequirement $requirement): ?Response
            {
                throw new LogicException('Not for signing in.');
            }

            public function meets(HttpRequest $request, AssuranceRequirement $requirement): bool
            {
                throw new LogicException('Not for signing in.');
            }

            public function levels(): array
            {
                return ['aal1', 'aal2', 'aal3'];
            }
        };
    }

    /** The person takes back what they allowed the app, through your agents. */
    private function withdraw(string $userId, Client $app): void
    {
        app(Consents::class)->remember($userId, $app, null, ['openid']);
        app(YourAgents::class)->withdraw($userId, $app->id);
    }
}
