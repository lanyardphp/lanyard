<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Access\Access;
use Lanyard\Access\AccessRequests;
use Lanyard\Access\Models\AccessRequest;
use Lanyard\Access\RequestState;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * lanyard:access-requests: the requests waiting for a decision, listed with
 * what people typed printed safely, and each approved or denied through the
 * governance API by an approver named with --by, an
 * approval's expiry only when given.
 */
final class AccessRequestsCommandTest extends TestCase
{
    use RunsCommands;

    private Client $client;

    private User $ada;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->travelTo('2026-11-22T10:00:00Z');
        $this->client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'Payroll', redirectUris: ['https://payroll.example/callback'], requestable: true));
        $this->ada = User::fixture('Ada');
        $this->approver = User::fixture('Op');
    }

    public function test_list_shows_the_pending_requests_oldest_first_with_what_people_typed_printed_safely(): void
    {
        $this->assertSame([0, ['INFO  No access request is waiting for a decision.']], $this->runCommand('lanyard:access-requests', ['action' => 'list']));

        $bob = User::fixture('Bob');
        $first = $this->ask('<fg=red>urgent</> <3');
        $this->travel(1)->minute();
        $second = app(AccessRequests::class)->request((string) $bob->getKey(), $this->client->id, null);
        $written = AccessRequest::query()->forceCreate(['user_id' => (string) User::fixture('Cy')->getKey(), 'client_id' => $this->client->id, 'reason' => "line\nbreak\e[2J \u{202E}gnp.exe"]);

        $this->assertSame([0, [
            '+----+---------+---------+----------------------+----------------------------------------------+',
            '| ID | User ID | App     | Asked at             | Reason                                       |',
            '+----+---------+---------+----------------------+----------------------------------------------+',
            sprintf('| %-2d | %-7s | Payroll | 2026-11-22T10:00:00Z | <fg=red>urgent</> <3                         |', $first->id, $this->ada->getKey()),
            sprintf('| %-2d | %-7s | Payroll | 2026-11-22T10:01:00Z |                                              |', $second->id, $bob->getKey()),
            sprintf('| %-2d | %-7s | Payroll | 2026-11-22T10:01:00Z | line\u{000A}break\u{001B}[2J \u{202E}gnp.exe |', $written->id, $written->user_id),
            '+----+---------+---------+----------------------+----------------------------------------------+',
        ]], $this->runCommand('lanyard:access-requests', ['action' => 'list']));
    }

    public function test_approve_gives_the_person_access_with_no_expiry_unless_given_one(): void
    {
        $request = $this->ask();

        $this->assertSame([0, ["INFO  Request {$request->id} is approved: {$this->ada->getKey()} may use \"Payroll\", with no expiry."]], $this->approve($request));

        $this->assertTrue(app(Access::class)->mayUse((string) $this->ada->getKey(), $this->client));
        $this->assertSame([RequestState::Approved, (string) $this->approver->getKey()], [$request->refresh()->state, $request->decided_by]);

        $bob = User::fixture('Bob');
        $expiring = app(AccessRequests::class)->request((string) $bob->getKey(), $this->client->id, null);

        $this->assertSame([0, ["INFO  Request {$expiring->id} is approved: {$bob->getKey()} may use \"Payroll\" until 2026-11-23T10:00:00Z."]], $this->approve($expiring, ['--expires' => '+1 day']));
        $this->assertSame('2026-11-23T10:00:00Z', $expiring->refresh()->access_expires_at?->toIso8601ZuluString());
    }

    public function test_deny_leaves_the_person_without_access_and_free_to_ask_again(): void
    {
        $request = $this->ask();

        $this->assertSame([0, ["INFO  Request {$request->id} is denied: {$this->ada->getKey()} may not use \"Payroll\", and may ask again."]], $this->runCommand('lanyard:access-requests', ['action' => 'deny', 'id' => (string) $request->id, '--by' => $this->approver->email, '--reason' => 'Not in finance']));

        $this->assertSame([RequestState::Denied, 'Not in finance'], [$request->refresh()->state, $request->decision_reason]);
        $this->assertFalse(app(Access::class)->mayUse((string) $this->ada->getKey(), $this->client));
        $this->assertNotSame($request->id, $this->ask()->id);
    }

    public function test_approve_and_deny_print_the_apps_name_as_data(): void
    {
        $this->client->forceFill(['name' => "<fg=red>Pay</>\e[2Jroll\u{202E}"])->save();
        $shown = '"<fg=red>Pay</>\u{001B}[2Jroll\u{202E}"';
        $approved = $this->ask();
        $denied = app(AccessRequests::class)->request((string) User::fixture('Bob')->getKey(), $this->client->id, null);

        $this->assertSame([0, ["INFO  Request {$approved->id} is approved: {$this->ada->getKey()} may use {$shown}, with no expiry."]], $this->approve($approved));
        $this->assertSame([0, ["INFO  Request {$denied->id} is denied: {$denied->user_id} may not use {$shown}, and may ask again."]], $this->runCommand('lanyard:access-requests', ['action' => 'deny', 'id' => (string) $denied->id, '--by' => $this->approver->email]));
    }

    /**
     * @param  array<string, string>  $parameters  for Ada's request unless they name another; --by "ada" or "op" is that person's login
     * @param  list<string>  $errors
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_names_the_argument_or_option_and_decides_nothing(array $parameters, array $errors): void
    {
        $request = $this->ask();
        $parameters = ['id' => (string) $request->id, ...$parameters];

        if (isset($parameters['--by'])) {
            $parameters['--by'] = match ($parameters['--by']) {
                'ada' => $this->ada->email,
                'op' => $this->approver->email,
                default => $parameters['--by'],
            };
        }

        $this->assertSame([1, $errors], $this->runCommand('lanyard:access-requests', $parameters));

        $this->assertSame(RequestState::Pending, $request->refresh()->state);
        $this->assertFalse(app(Access::class)->mayUse((string) $this->ada->getKey(), $this->client));
    }

    /** @return array<string, array{array<string, string>, list<string>}> */
    public static function refusals(): array
    {
        return [
            'an action that isnt one' => [['action' => 'grant', '--by' => 'op'], ['ERROR  The action is list, approve or deny, not "grant" (action).']],
            'no id' => [['action' => 'approve', 'id' => '', '--by' => 'op'], ['ERROR  Name the request by its ID, as list prints it (id).']],
            'an id that isnt a number' => [['action' => 'deny', 'id' => '1 or 1=1', '--by' => 'op'], ['ERROR  Name the request by its ID, as list prints it (id).']],
            'no request with the id' => [['action' => 'approve', 'id' => '999', '--by' => 'op'], ['ERROR  There is no pending access request 999 (id).']],
            'approve without --by' => [['action' => 'approve'], ['ERROR  A decision names who made it (--by), someone who signs in here.']],
            'deny without --by' => [['action' => 'deny'], ['ERROR  A decision names who made it (--by), someone who signs in here.']],
            'nobody signs in with --by' => [['action' => 'approve', '--by' => 'nobody@example.test'], ['ERROR  Nobody signs in as "nobody@example.test" (--by).']],
            'approving ones own request' => [['action' => 'approve', '--by' => 'ada'], ['ERROR  Nobody decides their own request (--by).']],
            'denying ones own request' => [['action' => 'deny', '--by' => 'ada'], ['ERROR  Nobody decides their own request (--by).']],
            'an expiry in the past' => [['action' => 'approve', '--by' => 'op', '--expires' => '2026-11-01T00:00:00Z'], ['ERROR  The expiry (--expires) has to be in the future, and 2026-11-01T00:00:00Z isn\'t.']],
            'a reason with a line break' => [['action' => 'deny', '--by' => 'op', '--reason' => "No\nYes"], ['ERROR  A reason (--reason) is text without control characters, such as a line break.']],
        ];
    }

    public function test_a_decided_request_is_refused_by_its_id(): void
    {
        $request = $this->ask();
        $this->approve($request);

        $this->assertSame([1, ["ERROR  There is no pending access request {$request->id} (id)."]], $this->runCommand('lanyard:access-requests', ['action' => 'deny', 'id' => (string) $request->id, '--by' => $this->approver->email]));
        $this->assertSame(RequestState::Approved, $request->refresh()->state);
    }

    private function ask(?string $reason = null): AccessRequest
    {
        return app(AccessRequests::class)->request((string) $this->ada->getKey(), $this->client->id, $reason);
    }

    /**
     * @param  array<string, string>  $options
     * @return array{int, list<string>}
     */
    private function approve(AccessRequest $request, array $options = []): array
    {
        return $this->runCommand('lanyard:access-requests', ['action' => 'approve', 'id' => (string) $request->id, '--by' => $this->approver->email, ...$options]);
    }
}
