<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Access;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\ExpiredAccess;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\RequestState;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;

/**
 * Asking to use a client and the decision on it, through the governance API
 * (Lanyard\Access\AccessRequests): only a requestable client takes requests,
 * with one refusal for every app someone can't ask for (handoff 3, confirm
 * 5); an approver who signs in here and isn't who asked (confirm 6); an
 * approval assigns the person, with an expiry only when given (confirm 8),
 * renewing an expired assignment; a denied person may ask again (confirm 22).
 */
final class AccessRequestsTest extends TestCase
{
    private const string NOT_REQUESTABLE = 'There is no app with that ID you can ask to use (client_id).';

    private Client $client;

    private User $ada;

    private string $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
        app(AccessRequests::class)->setRequestable($this->client, true, null);
        $this->ada = User::fixture('Ada');
        $this->approver = (string) User::fixture('Op')->getKey();
    }

    public function test_a_request_gives_no_access_until_it_is_approved_and_then_lasts(): void
    {
        $this->freezeSecond();

        $request = $this->ask('I run the payroll');

        $this->assertSame([$this->adaId(), $this->client->id, 'I run the payroll', RequestState::Pending], [$request->user_id, $request->client_id, $request->reason, $request->state]);
        $this->assertFalse($this->adaMayUse());
        $this->assertSame(0, ClientAssignment::query()->count());

        $approved = app(AccessRequests::class)->approve($request->id, $this->approver, null);

        $this->assertSame([RequestState::Approved, $this->approver, null], [$approved->state, $approved->decided_by, $approved->access_expires_at]);
        $this->assertEquals(now(), $approved->decided_at);
        $this->assertTrue($this->adaMayUse());
        $assignment = ClientAssignment::query()->sole();
        $this->assertSame([$this->client->id, $this->adaId(), null, null, $this->adaId(), $this->approver], [$assignment->client_id, $assignment->user_id, $assignment->group_id, $assignment->expires_at, $assignment->requested_by, $assignment->approved_by]);

        $this->travel(10)->years();
        $this->assertTrue($this->adaMayUse());
    }

    public function test_an_approval_with_an_expiry_gives_access_until_that_moment(): void
    {
        $this->freezeSecond();

        $approved = app(AccessRequests::class)->approve($this->ask()->id, $this->approver, '+1 hour');

        $this->assertEquals(now()->addHour(), $approved->access_expires_at);
        $this->assertEquals(now()->addHour(), ClientAssignment::query()->sole()->expires_at);
        $this->travel(3599)->seconds();
        $this->assertTrue($this->adaMayUse());
        $this->travel(1)->second();
        $this->assertFalse($this->adaMayUse());
    }

    public function test_an_approval_over_an_expired_assignment_renews_that_row(): void
    {
        $this->freezeSecond();
        app(Assignments::class)->assignPerson($this->client, $this->ada->email, '+1 hour', null);
        $this->travel(2)->hours();
        app(ExpiredAccess::class)->end();
        $expired = ClientAssignment::query()->sole();
        $this->assertNotNull($expired->ended_at);

        app(AccessRequests::class)->approve($this->ask()->id, $this->approver, '+1 day');

        $renewed = ClientAssignment::query()->sole();
        $this->assertSame($expired->id, $renewed->id);
        $this->assertEquals([now()->addDay(), null, $this->adaId(), $this->approver], [$renewed->expires_at, $renewed->ended_at, $renewed->requested_by, $renewed->approved_by]);
        $this->assertTrue($this->adaMayUse());
    }

    /** The row says who asked and approved only while an approval gave the access: an operator's renewal took its place. */
    public function test_an_operators_assignment_over_an_approved_one_says_nobody_asked_or_approved(): void
    {
        $this->freezeSecond();
        app(AccessRequests::class)->approve($this->ask()->id, $this->approver, '+1 day');
        $this->travel(2)->days();
        app(ExpiredAccess::class)->end();

        app(Assignments::class)->assignPerson($this->client, $this->ada->email, null, null);

        $renewed = ClientAssignment::query()->sole();
        $this->assertEquals([null, null, null, null], [$renewed->expires_at, $renewed->ended_at, $renewed->requested_by, $renewed->approved_by]);
        $this->assertTrue($this->adaMayUse());
    }

    public function test_every_app_someone_cant_ask_for_gets_the_same_refusal_and_records_nothing(): void
    {
        $revoked = $this->registerApp('revoked');
        app(AccessRequests::class)->setRequestable($revoked, true, null);
        $revoked->forceFill(['revoked' => true])->save();
        $closed = $this->registerApp('closed');
        $open = $this->registerApp('open', ClientAccess::Everyone);
        app(AccessRequests::class)->setRequestable($open, true, null);
        $assigned = $this->registerApp('assigned');
        app(AccessRequests::class)->setRequestable($assigned, true, null);
        app(Assignments::class)->assignPerson($assigned, $this->ada->email, null, null);

        $refusals = array_map(fn (string $clientId) => $this->refusal(fn () => app(AccessRequests::class)->request($this->adaId(), $clientId, null)), [
            'unknown' => '019a9a00-0000-7000-8000-0000000000ff',
            'revoked' => $revoked->id,
            'not requestable' => $closed->id,
            'open to everyone' => $open->id,
            'assigned to them' => $assigned->id,
        ]);

        $this->assertSame(array_fill_keys(array_keys($refusals), ['client_id' => [self::NOT_REQUESTABLE]]), $refusals);
        $this->assertSame(0, AccessRequest::query()->count());
    }

    public function test_asking_again_while_a_request_is_pending_returns_that_request(): void
    {
        $first = $this->ask('first');

        $again = $this->ask('second');

        $this->assertSame([$first->id, 'first'], [$again->id, $again->reason]);
        $this->assertSame(1, AccessRequest::query()->count());
    }

    public function test_a_denial_leaves_no_access_and_the_person_may_ask_again(): void
    {
        $this->freezeSecond();
        $first = $this->ask();

        $denied = app(AccessRequests::class)->deny($first->id, $this->approver, 'Not in this team');

        $this->assertSame([RequestState::Denied, $this->approver, 'Not in this team', null], [$denied->state, $denied->decided_by, $denied->decision_reason, $denied->access_expires_at]);
        $this->assertEquals(now(), $denied->decided_at);
        $this->assertFalse($this->adaMayUse());
        $this->assertSame(0, ClientAssignment::query()->count());

        $again = $this->ask('I moved team');

        $this->assertNotSame($first->id, $again->id);
        $this->assertSame([RequestState::Pending, RequestState::Denied], [$again->state, $first->refresh()->state]);
        app(AccessRequests::class)->approve($again->id, $this->approver, null);
        $this->assertTrue($this->adaMayUse());
    }

    public function test_a_reason_is_at_most_500_characters_without_control_characters(): void
    {
        $this->assertSame(str_repeat('é', 500), $this->ask(str_repeat('é', 500))->reason);
        AccessRequest::query()->delete();
        $this->assertNull($this->ask('')->reason);
        AccessRequest::query()->delete();

        $controls = ['a line break' => "first\nsecond", 'a carriage return' => "a\rb", 'a tab' => "a\tb", 'an escape sequence' => "\e[2J", 'a nul' => "a\0", 'delete' => "a\x7f", 'a C1 control' => "a\u{85}b", 'not UTF-8' => "caf\xe9"];

        foreach ($controls as $case => $reason) {
            $this->assertSame(['reason' => ['A reason (reason) is text without control characters, such as a line break.']], $this->refusal(fn () => $this->ask($reason)), $case);
        }

        $this->assertSame(['reason' => ['A reason (reason) is at most 500 characters.']], $this->refusal(fn () => $this->ask(str_repeat('é', 501))));
        $this->assertSame(0, AccessRequest::query()->count());
    }

    public function test_a_denials_reason_holds_to_the_same_rules(): void
    {
        $request = $this->ask();

        $this->assertSame(['reason' => ['A reason (reason) is text without control characters, such as a line break.']], $this->refusal(fn () => app(AccessRequests::class)->deny($request->id, $this->approver, "No\e[31m")));
        $this->assertSame(['reason' => ['A reason (reason) is at most 500 characters.']], $this->refusal(fn () => app(AccessRequests::class)->deny($request->id, $this->approver, str_repeat('x', 501))));
        $this->assertSame(RequestState::Pending, $request->refresh()->state);
    }

    public function test_nobody_decides_their_own_request(): void
    {
        $request = $this->ask();
        $refused = ['approver' => ['Nobody decides their own request (approver).']];

        $this->assertSame($refused, $this->refusal(fn () => app(AccessRequests::class)->approve($request->id, $this->adaId(), null)));
        $this->assertSame($refused, $this->refusal(fn () => app(AccessRequests::class)->deny($request->id, $this->adaId(), null)));

        $this->assertSame(RequestState::Pending, $request->refresh()->state);
        $this->assertFalse($this->adaMayUse());
    }

    public function test_a_decision_without_an_approver_who_signs_in_here_is_refused(): void
    {
        $request = $this->ask();
        $refused = ['approver' => ['A decision names who made it (approver), someone who signs in here.']];

        $this->assertSame($refused, $this->refusal(fn () => app(AccessRequests::class)->approve($request->id, null, null)));
        $this->assertSame($refused, $this->refusal(fn () => app(AccessRequests::class)->deny($request->id, null, null)));
        $this->assertSame($refused, $this->refusal(fn () => app(AccessRequests::class)->approve($request->id, '999999', null)));
        $this->assertSame($refused, $this->refusal(fn () => app(AccessRequests::class)->deny($request->id, '999999', null)));

        $this->assertSame(RequestState::Pending, $request->refresh()->state);
        $this->assertFalse($this->adaMayUse());
    }

    public function test_a_request_is_decided_once(): void
    {
        $request = $this->ask();
        app(AccessRequests::class)->deny($request->id, $this->approver, 'No');

        $this->assertSame(['id' => ["There is no pending access request {$request->id} (id)."]], $this->refusal(fn () => app(AccessRequests::class)->approve($request->id, $this->approver, null)));
        $this->assertSame(['id' => ["There is no pending access request {$request->id} (id)."]], $this->refusal(fn () => app(AccessRequests::class)->deny($request->id, $this->approver, null)));
        $this->assertSame(['id' => ['There is no pending access request 999 (id).']], $this->refusal(fn () => app(AccessRequests::class)->approve(999, $this->approver, null)));

        $this->assertSame([RequestState::Denied, 'No'], [$request->refresh()->state, $request->decision_reason]);
        $this->assertFalse($this->adaMayUse());

        $approved = app(AccessRequests::class)->approve($this->ask()->id, $this->approver, null);

        $this->assertSame(['id' => ["There is no pending access request {$approved->id} (id)."]], $this->refusal(fn () => app(AccessRequests::class)->deny($approved->id, $this->approver, null)));
        $this->assertSame(['id' => ["There is no pending access request {$approved->id} (id)."]], $this->refusal(fn () => app(AccessRequests::class)->approve($approved->id, $this->approver, '+1 hour')));
        $this->assertSame(RequestState::Approved, $approved->refresh()->state);
        $this->assertNull(ClientAssignment::query()->sole()->expires_at);
    }

    public function test_of_two_decisions_at_once_only_the_first_stands(): void
    {
        $request = $this->ask();

        // Another approver denies it just after this approval read it.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced, $request) {
            if ($raced || ! preg_match('/^select\b.*\blanyard_access_requests\b/is', $query->sql)) {
                return;
            }

            $raced = true;
            app(AccessRequests::class)->deny($request->id, (string) User::fixture('Other')->getKey(), 'No');
        });

        $this->assertSame(['id' => ["There is no pending access request {$request->id} (id)."]], $this->refusal(fn () => app(AccessRequests::class)->approve($request->id, $this->approver, null)));

        $this->assertTrue($raced);
        $this->assertSame([RequestState::Denied, 'No'], [$request->refresh()->state, $request->decision_reason]);
        $this->assertSame(0, ClientAssignment::query()->count());
        $this->assertFalse($this->adaMayUse());
    }

    public function test_an_expiry_that_isnt_in_the_future_approves_nothing(): void
    {
        $request = $this->ask();

        $this->assertSame(['expires'], array_keys($this->refusal(fn () => app(AccessRequests::class)->approve($request->id, $this->approver, '-1 hour'))));

        $this->assertSame(RequestState::Pending, $request->refresh()->state);
        $this->assertSame(0, ClientAssignment::query()->count());
    }

    public function test_the_pending_requests_are_listed_oldest_first_with_their_app(): void
    {
        $other = $this->registerApp('other');
        app(AccessRequests::class)->setRequestable($other, true, null);
        $bob = (string) User::fixture('Bob')->getKey();
        $first = $this->ask();
        $denied = app(AccessRequests::class)->request($bob, $this->client->id, null);
        $second = app(AccessRequests::class)->request($bob, $other->id, null);
        $approved = app(AccessRequests::class)->request((string) User::fixture('Cy')->getKey(), $other->id, null);
        app(AccessRequests::class)->deny($denied->id, $this->approver, null);
        app(AccessRequests::class)->approve($approved->id, $this->approver, null);

        $pending = app(AccessRequests::class)->listPending();

        $this->assertSame([[$first->id, 'app'], [$second->id, 'other']], $pending->map(fn (AccessRequest $request) => [$request->id, $request->client->name])->all());
        $this->assertTrue($pending->every(fn (AccessRequest $request) => $request->relationLoaded('client')));
    }

    public function test_a_client_that_stops_taking_requests_refuses_new_ones_and_keeps_those_pending(): void
    {
        $request = $this->ask();

        app(AccessRequests::class)->setRequestable($this->client, false, null);

        $this->assertSame(['client_id' => [self::NOT_REQUESTABLE]], $this->refusal(fn () => app(AccessRequests::class)->request((string) User::fixture('Bob')->getKey(), $this->client->id, null)));
        $this->assertSame([$request->id], app(AccessRequests::class)->listPending()->modelKeys());
        $this->assertFalse($this->client->refresh()->requestable);
    }

    private function registerApp(string $name, ?ClientAccess $access = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(name: $name, redirectUris: ["https://{$name}.example/callback"], access: $access));
    }

    private function ask(?string $reason = null): AccessRequest
    {
        return app(AccessRequests::class)->request($this->adaId(), $this->client->id, $reason);
    }

    private function adaId(): string
    {
        return (string) $this->ada->getKey();
    }

    private function adaMayUse(): bool
    {
        return app(Access::class)->mayUse($this->adaId(), $this->client->refresh());
    }

    /** @return array<string, list<string>> the refusal's errors, by what it names */
    private function refusal(Closure $operation): array
    {
        try {
            $operation();
        } catch (ValidationException $refusal) {
            return $refusal->errors();
        }

        $this->fail('It was not refused.');
    }
}
