<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** lanyard:member adds (or updates), removes and lists a group's members through the governance API (Lanyard\Access\Members). */
final class MemberCommandTest extends TestCase
{
    use RunsCommands;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-22T10:00:00Z'));
        $this->ada = User::fixture('Ada');
        app(Groups::class)->create('staff', null, null);
    }

    public function test_add_puts_someone_in_the_group_and_running_it_again_gives_them_the_new_expiry(): void
    {
        $add = ['action' => 'add', 'group' => 'staff', 'person' => $this->ada->email];

        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" is in \"staff\", with no expiry."]], $this->runCommand('lanyard:member', $add));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" is in \"staff\" until 2026-11-23T10:00:00Z."]], $this->runCommand('lanyard:member', [...$add, '--expires' => '+1 day']));

        $member = GroupMember::query()->sole();
        $this->assertSame((string) $this->ada->getKey(), $member->user_id);
        $this->assertEquals(CarbonImmutable::parse('2026-11-23T10:00:00Z'), $member->expires_at);

        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" is in \"staff\", with no expiry."]], $this->runCommand('lanyard:member', $add));
        $this->assertNull(GroupMember::query()->sole()->expires_at);
    }

    public function test_remove_takes_someone_out_once(): void
    {
        app(Members::class)->add('staff', $this->ada->email, null, null);
        $remove = ['action' => 'remove', 'group' => 'staff', 'person' => $this->ada->email];

        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" is out of \"staff\"."]], $this->runCommand('lanyard:member', $remove));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" wasn't in \"staff\"."]], $this->runCommand('lanyard:member', $remove));

        $this->assertSame(0, GroupMember::query()->count());
    }

    /** At each removal, for each app the group gives access to that only tokens can be revoked at. */
    public function test_remove_warns_for_each_app_the_group_gives_that_has_no_back_channel_logout_uri(): void
    {
        app(Members::class)->add('staff', $this->ada->email, null, null);

        foreach (['without' => [null, ClientAccess::Assigned], 'with' => ['https://with.example/backchannel', ClientAccess::Assigned], 'open' => [null, ClientAccess::Everyone]] as $name => [$backchannelLogoutUri, $access]) {
            $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: $name, redirectUris: ["https://{$name}.example/callback"], backchannelLogoutUri: $backchannelLogoutUri, access: $access));
            app(Assignments::class)->assignGroup($client, 'staff', null, null);
        }

        $this->assertSame([0, [
            "INFO  \"{$this->ada->email}\" is out of \"staff\".",
            'WARN  "without" has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone\'s access can only revoke their tokens, and they stay signed in to it until its own session ends.',
        ]], $this->runCommand('lanyard:member', ['action' => 'remove', 'group' => 'staff', 'person' => $this->ada->email]));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" wasn't in \"staff\"."]], $this->runCommand('lanyard:member', ['action' => 'remove', 'group' => 'staff', 'person' => $this->ada->email]));
    }

    public function test_list_prints_a_user_id_as_data(): void
    {
        app(Members::class)->add('staff', $this->ada->email, null, null);
        GroupMember::query()->update(['user_id' => "<fg=red>ada</>\e[8m"]);

        $this->assertContains('| <fg=red>ada</>\u{001B}[8m |         |', $this->runCommand('lanyard:member', ['action' => 'list', 'group' => 'staff'])[1]);
    }

    public function test_list_shows_the_members_by_user_id_with_their_expiry_in_the_order_they_were_added(): void
    {
        $this->assertSame([0, ['INFO  Nobody is in "staff".']], $this->runCommand('lanyard:member', ['action' => 'list', 'group' => 'staff']));

        $bob = User::fixture('Bob');
        app(Members::class)->add('staff', $this->ada->email, null, null);
        app(Members::class)->add('staff', $bob->email, '2026-12-01T09:00:00Z', null);

        $this->assertSame([0, [
            '+---------+----------------------+',
            '| User ID | Expires              |',
            '+---------+----------------------+',
            sprintf('| %-7s |                      |', $this->ada->getKey()),
            sprintf('| %-7s | 2026-12-01T09:00:00Z |', $bob->getKey()),
            '+---------+----------------------+',
        ]], $this->runCommand('lanyard:member', ['action' => 'list', 'group' => 'staff']));
    }

    /**
     * @param  array<string, string>  $parameters
     * @param  list<string>  $errors
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_names_the_argument_or_option_and_adds_nobody(array $parameters, array $errors): void
    {
        $this->assertSame([1, $errors], $this->runCommand('lanyard:member', [...$parameters, 'person' => $parameters['person'] ?? $this->ada->email]));

        $this->assertSame(0, GroupMember::query()->count());
    }

    /** @return array<string, array{array<string, string>, list<string>}> each for Ada unless it names someone else */
    public static function refusals(): array
    {
        return [
            'an action that isnt one' => [['action' => 'join', 'group' => 'staff'], ['ERROR  The action is add, remove or list, not "join" (action).']],
            'a group that doesnt exist' => [['action' => 'add', 'group' => 'ops'], ['ERROR  There is no group "ops" (group).']],
            'nobody signing in as the person' => [['action' => 'add', 'group' => 'staff', 'person' => 'nobody@example.test'], ['ERROR  Nobody signs in as "nobody@example.test" (person).']],
            'an expiry that isnt a time' => [['action' => 'add', 'group' => 'staff', '--expires' => 'soon'], ['ERROR  The expiry (--expires) "soon" isn\'t a time: give a moment, such as "2026-12-01T09:00:00Z", or a time from now, such as "+1 hour".']],
            'an expiry in the past' => [['action' => 'add', 'group' => 'staff', '--expires' => '-1 minute'], ['ERROR  The expiry (--expires) has to be in the future, and 2026-11-22T09:59:00Z isn\'t.']],
        ];
    }

    public function test_adding_or_removing_without_a_person_is_refused_by_the_argument(): void
    {
        foreach (['add', 'remove'] as $action) {
            $this->assertSame([1, ['ERROR  Name the person, by what they sign in with (person).']], $this->runCommand('lanyard:member', ['action' => $action, 'group' => 'staff']));
        }
    }
}
