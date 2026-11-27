<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Access;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Access\RequestState;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\Role;
use Lanyard\Admin\RoleScope;
use Lanyard\Consent\Consents;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Models\Stream;
use Lanyard\People\Offboarding;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Offboarding a person (Lanyard\People\Offboarding): signed out everywhere,
 * so each app they had a session at gets its logout token and each app with
 * a stream a session-revoked; every code and token of theirs revoked; every
 * group, assignment, consent and admin role gone, and their pending requests
 * denied, each its own audit row by whoever offboarded them (null from host
 * code), beside one person_offboarded row with the reason.
 */
final class OffboardingTest extends TestCase
{
    use SignsIn;

    private const string TABLE = 'lanyard_audit_events';

    private Client $staffApp;

    private Client $openApp;

    private Client $payroll;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204), '*.example/ssf' => Http::response('', 202)]);
        $this->staffApp = $this->registerApp('staff-app');
        app(Streams::class)->setByOperator($this->staffApp, Stream::PUSH, 'https://staff-app.example/ssf');
        $this->openApp = $this->registerApp('open-app');
        $this->payroll = $this->registerApp('payroll');
        app(Assignments::class)->setAccess($this->staffApp, ClientAccess::Assigned, null);
        app(Assignments::class)->setAccess($this->payroll, ClientAccess::Assigned, null);
        app(AccessRequests::class)->setRequestable($this->payroll, true, null);
        app(Groups::class)->create('staff', null, null);
        app(Assignments::class)->assignGroup($this->staffApp, 'staff', null, null);

        $this->ada = User::fixture('Ada');
        app(Members::class)->add('staff', $this->ada->email, null, null);
        app(Assignments::class)->assignPerson($this->staffApp, $this->ada->email, null, null);
        app(Consents::class)->remember($this->adaId(), $this->openApp, null, ['openid', 'email']);
        app(AdminRoles::class)->grant($this->adaId(), Role::AccessAdmin, RoleScope::everything(), null);
        app(AdminRoles::class)->activate($this->adaId(), Role::AccessAdmin, RoleScope::everything(), 60, 'Helping out');
        app(AccessRequests::class)->request($this->adaId(), $this->payroll->id, 'For the March run');
        DB::table(self::TABLE)->delete();
    }

    /** @return iterable<string, array{bool}> */
    public static function whoOffboards(): iterable
    {
        yield 'the host\'s code' => [false];
        yield 'an admin' => [true];
    }

    #[DataProvider('whoOffboards')]
    public function test_offboarding_signs_the_person_out_everywhere_and_takes_every_token_access_consent_role_and_request(bool $byAdmin): void
    {
        $actorId = $byAdmin ? (string) User::fixture('Sam')->getAuthIdentifier() : null;
        $this->host()->signIn($this->ada);
        $atStaffApp = $this->signInTo($this->staffApp);
        $atOpenApp = $this->signInTo($this->openApp);
        $this->codeFor($this->openApp);
        $this->host()->signIn(User::fixture('Grace'));
        $grace = $this->signInTo($this->openApp);

        app(Offboarding::class)->offboard($this->adaId(), $actorId, 'Left the company');

        $this->assertSame([$atStaffApp['sid']], $this->logoutTokenSids($this->staffApp));
        $this->assertSame([$atOpenApp['sid']], $this->logoutTokenSids($this->openApp));
        $this->assertContains(Streams::SESSION_REVOKED, $this->typesSentTo($this->staffApp));
        $this->assertSame(1, DB::table('lanyard_sessions')->whereNull('ended_at')->count(), 'Only Grace\'s IdP session is left.');
        $this->withToken($grace['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();

        foreach ([AuthCode::class, AccessToken::class, RefreshToken::class] as $model) {
            $this->assertFalse($model::query()->where('user_id', $this->adaId())->where('revoked', false)->exists(), "Every {$model} of Ada's is revoked.");
        }

        $this->assertFalse(GroupMember::query()->where('user_id', $this->adaId())->exists());
        $this->assertFalse(ClientAssignment::query()->where('user_id', $this->adaId())->exists());
        $this->assertFalse(app(Access::class)->mayUse($this->adaId(), $this->staffApp));
        $this->assertSame([], app(Consents::class)->remembered($this->adaId(), $this->openApp, null));
        $this->assertSame([], app(AdminRoles::class)->of($this->adaId()));
        $request = AccessRequest::query()->sole();
        $this->assertSame([RequestState::Denied, $actorId], [$request->state, $request->decided_by]);

        // Beside what Lanyard noticed itself: the sign ins above, the logout tokens delivered.
        $rows = DB::table(self::TABLE)->where('user_id', $this->adaId())->whereNotIn('action', ['signed_in', 'logout_delivered'])->orderBy('id')->get();
        $this->assertEqualsCanonicalizing(
            ['member_removed', 'unassigned', 'consent_withdrawn', 'admin_role_revoked', 'request_denied', 'person_offboarded'],
            $rows->pluck('action')->all(),
        );
        $this->assertSame([$actorId], $rows->pluck('actor_id')->unique()->values()->all(), 'Each row is by whoever offboarded them.');
        $offboarded = $rows->firstWhere('action', 'person_offboarded');
        $this->assertSame(['Left the company', '{}'], [$offboarded->reason, $offboarded->details]);
    }

    public function test_offboarding_again_finds_nothing_left_and_writes_only_its_own_row(): void
    {
        $offboarding = app(Offboarding::class);
        $offboarding->offboard($this->adaId(), null, 'Left the company');
        DB::table(self::TABLE)->delete();

        $offboarding->offboard($this->adaId(), null, 'Left the company');

        $this->assertSame(['person_offboarded'], DB::table(self::TABLE)->pluck('action')->all());
    }

    public function test_it_wants_a_reason_and_does_nothing_without_one(): void
    {
        foreach (['', '   ', "Left\nthe company", str_repeat('a', 501)] as $reason) {
            try {
                app(Offboarding::class)->offboard($this->adaId(), null, $reason);
                $this->fail('A reason like that is refused.');
            } catch (ValidationException $refused) {
                $this->assertArrayHasKey('reason', $refused->errors());
            }
        }

        $this->assertTrue(GroupMember::query()->where('user_id', $this->adaId())->exists());
        $this->assertCount(1, app(AdminRoles::class)->of($this->adaId()));
        $this->assertSame(0, DB::table(self::TABLE)->count());
    }

    public function test_someone_the_host_doesnt_know_is_refused(): void
    {
        try {
            app(Offboarding::class)->offboard('999999', null, 'Left the company');
            $this->fail('An unknown person is refused.');
        } catch (ValidationException $refused) {
            $this->assertArrayHasKey('person', $refused->errors());
        }

        $this->assertSame(0, DB::table(self::TABLE)->count());
    }

    private function adaId(): string
    {
        return (string) $this->ada->getAuthIdentifier();
    }

    /** @return list<string> the event type of every SET pushed to the app, in order */
    private function typesSentTo(Client $app): array
    {
        return array_values(collect(Http::recorded())
            ->map(fn (array $exchange) => $exchange[0])
            ->filter(fn (Request $request) => $request->url() === "https://{$app->name}.example/ssf")
            ->map(function (Request $request) {
                $token = (new Parser(new JoseEncoder))->parse($request->body() ?: $this->fail('An empty push.'));
                $this->assertInstanceOf(UnencryptedToken::class, $token);

                return (string) array_key_first((array) $token->claims()->get('events'));
            })
            ->all());
    }
}
