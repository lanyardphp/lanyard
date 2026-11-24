<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Models\Group;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** lanyard:group creates (or updates), renames, deletes and lists groups through the governance API (Lanyard\Access\Groups). */
final class GroupCommandTest extends TestCase
{
    use RunsCommands;

    public function test_create_makes_a_group_and_running_it_again_keeps_it_renaming_it_only_when_given_a_display_name(): void
    {
        $this->assertSame([0, ['INFO  Group "staff" (staff) is ready.']], $this->runCommand('lanyard:group', ['action' => 'create', 'name' => 'staff']));
        $this->assertSame([0, ['INFO  Group "staff" (staff) is ready.']], $this->runCommand('lanyard:group', ['action' => 'create', 'name' => 'staff']));
        $this->assertSame([0, ['INFO  Group "staff" (All staff) is ready.']], $this->runCommand('lanyard:group', ['action' => 'create', 'name' => 'staff', '--display-name' => 'All staff']));

        $this->assertSame(['staff' => 'All staff'], Group::query()->pluck('display_name', 'name')->all());
    }

    public function test_update_changes_the_display_name_and_never_the_name(): void
    {
        app(Groups::class)->create('staff', null, null);

        $this->assertSame([0, ['INFO  Group "staff" is now called "Everyone on staff".']], $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'staff', '--display-name' => 'Everyone on staff']));

        $this->assertSame(['staff' => 'Everyone on staff'], Group::query()->pluck('display_name', 'name')->all());
    }

    public function test_create_and_update_set_the_minimum_level_its_members_sign_in_to_every_app_at_and_none_clears_it(): void
    {
        $this->assertSame([0, [
            'INFO  Group "staff" (staff) is ready.',
            'Members of "staff" sign in to every app at high or above, from their next sign in.',
        ]], $this->runCommand('lanyard:group', ['action' => 'create', 'name' => 'staff', '--min-acr' => 'high']));
        $this->assertSame(['staff' => 'high'], Group::query()->pluck('min_acr', 'name')->all());

        $this->assertSame([0, ['Group "staff" has no minimum level.']], $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'staff', '--min-acr' => 'none']));
        $this->assertSame(['staff' => null], Group::query()->pluck('min_acr', 'name')->all());

        $this->assertSame([0, [
            'INFO  Group "staff" is now called "All staff".',
            'Members of "staff" sign in to every app at low or above, from their next sign in.',
        ]], $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'staff', '--display-name' => 'All staff', '--min-acr' => 'low']));

        $this->assertSame([0, ['INFO  Group "staff" is now called "Staff".']], $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'staff', '--display-name' => 'Staff']));
        $this->assertSame([0, ['INFO  Group "staff" (Staff) is ready.']], $this->runCommand('lanyard:group', ['action' => 'create', 'name' => 'staff']));
        $this->assertSame([['Staff', 'low']], Group::query()->get(['display_name', 'min_acr'])->map(fn (Group $group) => [$group->display_name, $group->min_acr])->all());
    }

    public function test_delete_takes_the_group_away(): void
    {
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->create('ops', null, null);

        $this->assertSame([0, ['INFO  Group "staff" is deleted, and its memberships and its assignments to clients with it.']], $this->runCommand('lanyard:group', ['action' => 'delete', 'name' => 'staff']));

        $this->assertSame(['ops'], Group::query()->pluck('name')->all());
    }

    /** At each removal, for each app the group gave access to that only tokens can be revoked at. */
    public function test_delete_warns_for_each_app_the_group_gave_that_has_no_back_channel_logout_uri(): void
    {
        app(Groups::class)->create('staff', null, null);

        foreach (['without' => [null, ClientAccess::Assigned], 'with' => ['https://with.example/backchannel', ClientAccess::Assigned], 'open' => [null, ClientAccess::Everyone]] as $name => [$backchannelLogoutUri, $access]) {
            $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: $name, redirectUris: ["https://{$name}.example/callback"], backchannelLogoutUri: $backchannelLogoutUri, access: $access));
            app(Assignments::class)->assignGroup($client, 'staff', null, null);
        }

        $this->assertSame([0, [
            'INFO  Group "staff" is deleted, and its memberships and its assignments to clients with it.',
            'WARN  "without" has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone\'s access can only revoke their tokens, and they stay signed in to it until its own session ends.',
        ]], $this->runCommand('lanyard:group', ['action' => 'delete', 'name' => 'staff']));
    }

    public function test_a_display_name_is_printed_as_data(): void
    {
        $this->assertSame([0, ['INFO  Group "staff" (<fg=red>All</>\u{000A}staff\u{202E}) is ready.']], $this->runCommand('lanyard:group', ['action' => 'create', 'name' => 'staff', '--display-name' => "<fg=red>All</>\nstaff\u{202E}"]));
        $this->assertSame([0, ['INFO  Group "staff" is now called "<bg=red>x</>\u{001B}[2J".']], $this->runCommand('lanyard:group', ['action' => 'update', 'name' => 'staff', '--display-name' => "<bg=red>x</>\e[2J"]));
        $this->assertContains('| staff | <bg=red>x</>\u{001B}[2J |', $this->runCommand('lanyard:group', ['action' => 'list'])[1]);
    }

    public function test_list_shows_every_group_by_name(): void
    {
        $this->assertSame([0, ['INFO  There are no groups yet.']], $this->runCommand('lanyard:group', ['action' => 'list']));

        app(Groups::class)->create('staff', 'All staff', null);
        app(Groups::class)->create('ops', null, null);

        $this->assertSame([0, [
            '+-------+--------------+',
            '| Name  | Display name |',
            '+-------+--------------+',
            '| ops   | ops          |',
            '| staff | All staff    |',
            '+-------+--------------+',
        ]], $this->runCommand('lanyard:group', ['action' => 'list']));
    }

    /**
     * @param  array<string, string>  $parameters
     * @param  list<string>  $errors
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_names_the_argument_or_option_and_changes_nothing(array $parameters, array $errors): void
    {
        app(Groups::class)->create('ops', 'Operations', null);

        $this->assertSame([1, $errors], $this->runCommand('lanyard:group', $parameters));

        $this->assertSame(['ops' => 'Operations'], Group::query()->pluck('display_name', 'name')->all());
    }

    /** @return array<string, array{array<string, string>, list<string>}> */
    public static function refusals(): array
    {
        return [
            'an action that isnt one' => [['action' => 'rename', 'name' => 'ops'], ['ERROR  The action is create, update, delete or list, not "rename" (action).']],
            'create without a name' => [['action' => 'create'], ['ERROR  Name the group (name).']],
            'delete without a name' => [['action' => 'delete'], ['ERROR  Name the group (name).']],
            'a name in capitals' => [['action' => 'create', 'name' => 'Staff'], ['ERROR  A group\'s name (name) is 1 to 64 lowercase letters, digits, "-" and "_".']],
            'everyone as a name' => [['action' => 'create', 'name' => 'everyone'], ['ERROR  A group can\'t be called "everyone" or "assigned" (name): those words say who may use a client.']],
            'a display name too long' => [['action' => 'create', 'name' => 'staff', '--display-name' => str_repeat('a', 256)], ['ERROR  A group\'s display name (--display-name) is 1 to 255 characters.']],
            'update without a display name' => [['action' => 'update', 'name' => 'ops'], ['ERROR  Give the new display name (--display-name): a group\'s name never changes.']],
            'update of a group that doesnt exist' => [['action' => 'update', 'name' => 'staff', '--display-name' => 'Staff'], ['ERROR  There is no group "staff" (name).']],
            'delete of a group that doesnt exist' => [['action' => 'delete', 'name' => 'staff'], ['ERROR  There is no group "staff" (name).']],
            'create with a minimum level the host doesnt declare' => [['action' => 'create', 'name' => 'staff', '--min-acr' => 'aal2'], ['ERROR  A minimum level (--min-acr) is one of the levels this provider declares (low, high), not "aal2".']],
            'update with a minimum level the host doesnt declare' => [['action' => 'update', 'name' => 'ops', '--display-name' => 'Ops', '--min-acr' => 'aal2'], ['ERROR  A minimum level (--min-acr) is one of the levels this provider declares (low, high), not "aal2".']],
            'update of a group that doesnt exist with a minimum level' => [['action' => 'update', 'name' => 'staff', '--min-acr' => 'high'], ['ERROR  There is no group "staff" (name).']],
        ];
    }
}
