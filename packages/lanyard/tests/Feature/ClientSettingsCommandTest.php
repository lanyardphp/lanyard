<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClaimGroups;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Subjects\Subjects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may use a client, set with lanyard:client-settings --access and
 * lanyard:client --access through the governance API: the group list
 * replaced exactly with how many lose access, the
 * stored setting kept when --access is left out, and a warning
 * while nobody can sign in or a removal can only revoke tokens.
 * The other settings too: --requestable, --min-acr and --claim.
 * And --claim-groups, and --initiate-login-uri.
 */
final class ClientSettingsCommandTest extends TestCase
{
    use RunsCommands;

    private const string ID = '019a9a00-0000-7000-8000-00000000000a';

    private const string SECRET = 'a-fixed-secret-for-the-tests-of-at-least-forty-characters';

    private const string EVERYONE = 'INFO  Everyone may use "app".';

    private const string ASSIGNED = 'INFO  Only those assigned to "app" may use it (lanyard:assign list '.self::ID.').';

    private const string READY = 'INFO  Client "app" is ready.';

    private const string CLIENT_ID = 'OIDC_CLIENT_ID='.self::ID;

    private const string NOBODY_CAN_SIGN_IN = 'WARN  Nobody can sign in to "app" yet: assign a group or a person to it (lanyard:assign), or open it to everyone (--access=everyone).';

    private const string MAY_ASK = 'Those it doesn\'t admit may ask to use "app" (lanyard:access-requests list).';

    private const string AT_LEAST_HIGH = 'Signing in to "app" takes at least high, from each person\'s next sign in.';

    private const string NO_MINIMUM = '"app" has no minimum level of its own.';

    private const string NO_CLAIMS = '"app" maps no claims of its own.';

    private const string SEES_OPS_AND_STAFF = 'With the groups scope, "app" learns which of ops, staff each person is in.';

    private const string SEES_THOSE_ASSIGNED = 'With the groups scope, "app" learns which of the groups assigned to it each person is in.';

    private const string OPENS_AT_LOGIN = 'The launcher signs those who may use "app" in at https://app.example/auth/initiate-login.';

    private const string NOT_IN_THE_LAUNCHER = 'The launcher doesn\'t link to "app".';

    private const string OTHER_ID = '019a9a00-0000-7000-8000-00000000000b';

    private const string NO_BACK_CHANNEL = 'WARN  "app" has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone\'s access can only revoke their tokens, and they stay signed in to it until its own session ends.';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['staff', 'ops', 'sales'] as $group) {
            app(Groups::class)->create($group, null, null);
        }
    }

    public function test_a_new_client_warns_that_nobody_can_sign_in_yet_and_what_removing_access_can_do(): void
    {
        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::NOBODY_CAN_SIGN_IN, self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client', $this->registration()));

        $this->assertSame(ClientAccess::Assigned, $this->client()->access);
    }

    public function test_the_clients_name_is_printed_as_data(): void
    {
        $shown = '"<fg=red>app</>\u{000A}\u{202E}"';

        [, $lines] = $this->runCommand('lanyard:client', [...$this->registration(), 'name' => "<fg=red>app</>\n\u{202E}"]);
        $this->assertSame("INFO  Client {$shown} is ready.", $lines[0]);

        $this->assertSame([0, [
            "INFO  Only those assigned to {$shown} may use it (lanyard:assign list ".self::ID.').',
            "{$shown} has no minimum level of its own.",
            "{$shown} gets no refresh tokens, and those it had are revoked.",
            "WARN  Nobody can sign in to {$shown} yet: assign a group or a person to it (lanyard:assign), or open it to everyone (--access=everyone).",
            "WARN  {$shown} has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone's access can only revoke their tokens, and they stay signed in to it until its own session ends.",
        ]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--min-acr' => 'none', '--no-refresh-tokens' => true]));
    }

    public function test_a_new_client_gets_the_access_it_is_given(): void
    {
        $this->assertSame([0, [self::READY, self::CLIENT_ID]], $this->runCommand('lanyard:client', [...$this->registration(), '--access' => 'everyone']));
        $this->assertSame(ClientAccess::Everyone, $this->client()->access);

        $withGroups = [...$this->registration(), '--id' => '019a9a00-0000-7000-8000-00000000000b', '--backchannel-logout-uri' => 'https://app.example/backchannel', '--access' => 'staff, ops'];
        $this->assertSame([0, [self::READY, 'OIDC_CLIENT_ID=019a9a00-0000-7000-8000-00000000000b', self::NOBODY_CAN_SIGN_IN]], $this->runCommand('lanyard:client', $withGroups));

        $client = Client::query()->findOrFail('019a9a00-0000-7000-8000-00000000000b');
        $this->assertSame(ClientAccess::Assigned, $client->access);
        $this->assertEqualsCanonicalizing(['staff', 'ops'], $this->groupsAssignedTo($client));
    }

    public function test_registering_a_client_again_replaces_its_registration_and_applies_only_the_access_given(): void
    {
        $client = $this->register(ClientAccess::Everyone);
        $this->signedIn('Bob');
        app(Members::class)->add('staff', $this->signedIn('Staffer')->email, null, null);
        $again = [...$this->registration(), '--redirect-uri' => ['https://app.example/other-callback']];

        $this->assertSame([0, [self::READY, self::CLIENT_ID]], $this->runCommand('lanyard:client', $again));
        $this->assertSame([ClientAccess::Everyone, ['https://app.example/other-callback']], [$client->refresh()->access, $client->redirect_uris]);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, '1 person who has signed in to "app" loses access.', self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client', [...$again, '--access' => 'staff']));
        $this->assertSame([ClientAccess::Assigned, ['staff']], [$client->refresh()->access, $this->groupsAssignedTo($client)]);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client', $again));
        $this->assertSame([ClientAccess::Assigned, ['staff']], [$client->refresh()->access, $this->groupsAssignedTo($client)]);
    }

    public function test_access_replaces_the_groups_exactly_keeping_the_people_assigned_and_says_how_many_lose_access(): void
    {
        $this->freezeSecond();
        $client = $this->register(ClientAccess::Everyone);
        $assigned = $this->signedIn('Assigned');
        app(Members::class)->add('staff', $this->signedIn('Staffer')->email, null, null);
        app(Members::class)->add('sales', $this->signedIn('Sales')->email, null, null);
        $this->signedIn('Nobody');
        app(Assignments::class)->assignPerson($client, $assigned->email, null, null);
        app(Assignments::class)->assignGroup($client, 'staff', '+1 day', null);
        app(Assignments::class)->assignGroup($client, 'sales', null, null);
        $staffRow = ClientAssignment::query()->where('group_id', $this->groupId('staff'))->sole();
        $settings = ['client-id' => self::ID, '--access' => 'staff,ops'];

        $this->assertSame([0, [self::ASSIGNED, '2 people who have signed in to "app" lose access.', self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client-settings', $settings));

        $rows = ClientAssignment::query()->orderBy('id')->get();
        $this->assertSame(ClientAccess::Assigned, $client->refresh()->access);
        $this->assertEqualsCanonicalizing(['staff', 'ops'], $this->groupsAssignedTo($client));
        $this->assertTrue($staffRow->is($rows->firstWhere('group_id', $this->groupId('staff'))));
        $this->assertEquals(now()->addDay(), $staffRow->refresh()->expires_at);
        $this->assertSame((string) $assigned->getKey(), $rows->whereNotNull('user_id')->sole()->user_id);

        $this->assertSame([0, [self::ASSIGNED, 'Nobody who has signed in to "app" loses access.', self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client-settings', $settings));
        $this->assertSame($rows->modelKeys(), ClientAssignment::query()->orderBy('id')->pluck('id')->all());
    }

    /** The count it prints is the number it signed out, each once. */
    public function test_those_it_says_lose_access_are_each_signed_out_of_the_client(): void
    {
        $this->register(ClientAccess::Everyone);
        $bob = $this->signedIn('Bob');
        $cy = $this->signedIn('Cy');
        app(Members::class)->add('staff', $this->signedIn('Staffer')->email, null, null);

        $this->assertSame([0, [self::ASSIGNED, '2 people who have signed in to "app" lose access.', self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--access' => 'staff']));
        $this->assertEqualsCanonicalizing([[(string) $bob->getKey(), self::ID], [(string) $cy->getKey(), self::ID]], $this->accessRemoved());

        $this->assertSame([0, [self::ASSIGNED, 'Nobody who has signed in to "app" loses access.', self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--access' => 'staff']));
        $this->assertCount(2, $this->accessRemoved());
    }

    public function test_leaving_access_out_keeps_it_and_opening_a_client_and_closing_it_again_keeps_who_is_assigned(): void
    {
        $client = $this->register();
        $this->signedIn('Bob');
        app(Members::class)->add('staff', $this->signedIn('Staffer')->email, null, null);
        app(Assignments::class)->assignGroup($client, 'staff', null, null);

        $this->assertSame([0, [self::ASSIGNED, self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
        $this->assertSame([ClientAccess::Assigned, ['staff']], [$client->refresh()->access, $this->groupsAssignedTo($client)]);

        $this->assertSame([0, [self::EVERYONE, 'Nobody who has signed in to "app" loses access.']], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--access' => 'everyone']));
        $this->assertSame([ClientAccess::Everyone, ['staff']], [$client->refresh()->access, $this->groupsAssignedTo($client)]);

        $this->assertSame([0, [self::ASSIGNED, '1 person who has signed in to "app" loses access.', self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--access' => 'assigned']));
        $this->assertSame([ClientAccess::Assigned, ['staff']], [$client->refresh()->access, $this->groupsAssignedTo($client)]);
    }

    public function test_it_changes_who_may_use_the_client_and_nothing_else_of_its_registration(): void
    {
        $client = $this->register(backchannelLogoutUri: 'https://app.example/backchannel');
        $registration = Arr::except($client->refresh()->getAttributes(), ['access', 'updated_at']);

        $this->assertSame([0, [self::EVERYONE, 'Nobody who has signed in to "app" loses access.']], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--access' => 'everyone']));

        $this->assertSame(ClientAccess::Everyone, $client->refresh()->access);
        $this->assertSame($registration, Arr::except($client->getAttributes(), ['access', 'updated_at']));
    }

    /** @param  Closure(Client, User): void  $setUp */
    #[DataProvider('whoIsAssigned')]
    public function test_it_warns_while_nobody_can_sign_in(Closure $setUp, bool $warned): void
    {
        $this->freezeSecond();
        $client = $this->register(backchannelLogoutUri: 'https://app.example/backchannel');
        $setUp($client, User::fixture('Ada'));
        $this->travel(1)->hour();

        $this->assertSame([0, $warned ? [self::ASSIGNED, self::NOBODY_CAN_SIGN_IN] : [self::ASSIGNED]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
    }

    /** @return array<string, array{Closure(Client, User): void, bool}> each set up an hour before the command runs */
    public static function whoIsAssigned(): array
    {
        return [
            'nobody assigned' => [function () {}, true],
            'a group without members' => [function (Client $client) {
                app(Assignments::class)->assignGroup($client, 'staff', null, null);
            }, true],
            'a group whose only member expired' => [function (Client $client, User $ada) {
                app(Members::class)->add('staff', $ada->email, '+1 hour', null);
                app(Assignments::class)->assignGroup($client, 'staff', null, null);
            }, true],
            'a group with a member whose assignment expired' => [function (Client $client, User $ada) {
                app(Members::class)->add('staff', $ada->email, null, null);
                app(Assignments::class)->assignGroup($client, 'staff', '+1 hour', null);
            }, true],
            'a person whose assignment expired' => [function (Client $client, User $ada) {
                app(Assignments::class)->assignPerson($client, $ada->email, '+1 hour', null);
            }, true],
            'a person assigned' => [function (Client $client, User $ada) {
                app(Assignments::class)->assignPerson($client, $ada->email, null, null);
            }, false],
            'a group with a member' => [function (Client $client, User $ada) {
                app(Members::class)->add('staff', $ada->email, '+2 hours', null);
                app(Assignments::class)->assignGroup($client, 'staff', null, null);
            }, false],
        ];
    }

    public function test_a_client_that_doesnt_exist_is_refused_by_its_id(): void
    {
        $this->assertSame([1, ['ERROR  There is no client "nope" (client-id).']], $this->runCommand('lanyard:client-settings', ['client-id' => 'nope', '--access' => 'everyone']));
    }

    /** @param  list<string>  $errors */
    #[DataProvider('accessNamingNoGroup')]
    public function test_access_that_names_no_group_is_refused_and_changes_nothing(string $access, array $errors): void
    {
        $client = $this->register(ClientAccess::Everyone);
        app(Assignments::class)->assignGroup($client, 'sales', null, null);

        $this->assertSame([1, $errors], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--access' => $access]));

        $this->assertSame([ClientAccess::Everyone, ['sales']], [$client->refresh()->access, $this->groupsAssignedTo($client)]);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function accessNamingNoGroup(): array
    {
        $noGroups = ['ERROR  --access takes "everyone", "assigned" or the groups who may use the client, comma-separated (--access=staff,ops).'];

        return [
            'nothing' => ['', $noGroups],
            'only commas and spaces' => [' , ,', $noGroups],
            'groups that dont exist' => ['staff,devs,qa', ['ERROR  There is no group "devs" (--access).', 'ERROR  There is no group "qa" (--access).']],
            'everyone among groups' => ['everyone,staff', ['ERROR  There is no group "everyone" (--access).']],
            'a group called 0 that doesnt exist' => ['0', ['ERROR  There is no group "0" (--access).']],
        ];
    }

    public function test_a_registration_whose_access_is_refused_stores_nothing(): void
    {
        $refused = [1, ['ERROR  There is no group "devs" (--access).']];

        $this->assertSame($refused, $this->runCommand('lanyard:client', [...$this->registration(), '--access' => 'devs']));
        $this->assertSame(0, Client::query()->count());

        $client = $this->register(ClientAccess::Everyone);
        $this->assertSame($refused, $this->runCommand('lanyard:client', [...$this->registration(), '--redirect-uri' => ['https://app.example/other-callback'], '--access' => 'devs']));
        $this->assertSame([ClientAccess::Everyone, ['https://app.example/callback']], [$client->refresh()->access, $client->redirect_uris]);
    }

    public function test_requestable_lets_those_it_doesnt_admit_ask_and_not_requestable_stops_them(): void
    {
        $this->register(backchannelLogoutUri: 'https://app.example/backchannel');
        app(Assignments::class)->assignGroup($this->client(), 'staff', null, null);
        app(Members::class)->add('staff', User::fixture('Ada')->email, null, null);

        $this->assertSame([0, [self::ASSIGNED, self::MAY_ASK]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--requestable' => true]));
        $this->assertTrue($this->client()->requestable);

        $this->assertSame([0, [self::ASSIGNED, self::MAY_ASK]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
        $this->assertTrue($this->client()->requestable);

        $this->assertSame([0, [self::ASSIGNED, 'Nobody may ask to use "app".']], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--not-requestable' => true]));
        $this->assertFalse($this->client()->requestable);

        $this->assertSame([0, [self::ASSIGNED]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
    }

    public function test_a_new_client_takes_requests_only_when_given_requestable_and_registering_it_again_keeps_it(): void
    {
        $warnings = [self::NOBODY_CAN_SIGN_IN, self::NO_BACK_CHANNEL];

        $other = '019a9a00-0000-7000-8000-00000000000b';
        $this->assertSame([0, [self::READY, "OIDC_CLIENT_ID={$other}"]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => $other, '--access' => 'everyone']));
        $this->assertFalse(Client::query()->findOrFail($other)->requestable);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::MAY_ASK, ...$warnings]], $this->runCommand('lanyard:client', [...$this->registration(), '--requestable' => true]));
        $this->assertTrue($this->client()->requestable);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::MAY_ASK, ...$warnings]], $this->runCommand('lanyard:client', $this->registration()));
        $this->assertTrue($this->client()->requestable);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, 'Nobody may ask to use "app".', ...$warnings]], $this->runCommand('lanyard:client', [...$this->registration(), '--not-requestable' => true]));
        $this->assertFalse($this->client()->requestable);
    }

    public function test_requestable_and_not_requestable_together_are_refused_and_change_nothing(): void
    {
        $both = ['--requestable' => true, '--not-requestable' => true, '--access' => 'everyone'];
        $refused = [1, ['ERROR  Give --requestable or --not-requestable, not both.']];
        $client = $this->register();

        $this->assertSame($refused, $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, ...$both]));
        $this->assertSame([false, ClientAccess::Assigned], [$client->refresh()->requestable, $client->access]);

        $this->assertSame($refused, $this->runCommand('lanyard:client', [...$this->registration(), '--id' => '019a9a00-0000-7000-8000-00000000000b', ...$both]));
        $this->assertNull(Client::query()->find('019a9a00-0000-7000-8000-00000000000b'));
    }

    public function test_a_refused_access_leaves_requestable_as_it_was(): void
    {
        $client = $this->register();

        $this->assertSame([1, ['ERROR  There is no group "devs" (--access).']], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--requestable' => true, '--access' => 'devs']));
        $this->assertFalse($client->refresh()->requestable);
    }

    public function test_min_acr_sets_the_clients_minimum_level_and_none_clears_it_and_nothing_else_changes(): void
    {
        $client = $this->register(ClientAccess::Everyone);

        $this->assertSame([0, [self::EVERYONE, self::AT_LEAST_HIGH]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--min-acr' => 'high']));
        $this->assertSame('high', $client->refresh()->min_acr);

        $this->assertSame([0, [self::EVERYONE]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
        $this->assertSame('high', $client->refresh()->min_acr);

        $this->assertSame([0, [self::EVERYONE, self::NO_MINIMUM]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--min-acr' => 'none']));
        $this->assertSame([null, ClientAccess::Everyone, false, ['https://app.example/callback']], [$client->refresh()->min_acr, $client->access, $client->requestable, $client->redirect_uris]);
    }

    public function test_a_new_client_takes_a_minimum_level_only_when_given_one_and_registering_it_again_keeps_it(): void
    {
        $other = '019a9a00-0000-7000-8000-00000000000b';
        $this->assertSame([0, [self::READY, "OIDC_CLIENT_ID={$other}"]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => $other, '--access' => 'everyone']));
        $this->assertNull(Client::query()->findOrFail($other)->min_acr);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::AT_LEAST_HIGH]], $this->runCommand('lanyard:client', [...$this->registration(), '--access' => 'everyone', '--min-acr' => 'high']));
        $this->assertSame('high', $this->client()->min_acr);

        $this->assertSame([0, [self::READY, self::CLIENT_ID]], $this->runCommand('lanyard:client', $this->registration()));
        $this->assertSame('high', $this->client()->min_acr);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::NO_MINIMUM]], $this->runCommand('lanyard:client', [...$this->registration(), '--min-acr' => 'none']));
        $this->assertNull($this->client()->min_acr);
    }

    public function test_a_min_acr_the_host_doesnt_declare_is_refused_naming_the_option_and_the_hosts_levels_and_changes_nothing(): void
    {
        $refused = [1, ['ERROR  A minimum level (--min-acr) is one of the levels this provider declares (low, high), not "aal2".']];
        $client = $this->register();

        $this->assertSame($refused, $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--min-acr' => 'aal2', '--requestable' => true, '--access' => 'everyone']));
        $this->assertSame([null, false, ClientAccess::Assigned], [$client->refresh()->min_acr, $client->requestable, $client->access]);

        $this->assertSame($refused, $this->runCommand('lanyard:client', [...$this->registration(), '--id' => '019a9a00-0000-7000-8000-00000000000b', '--min-acr' => 'aal2']));
        $this->assertNull(Client::query()->find('019a9a00-0000-7000-8000-00000000000b'));
    }

    public function test_claim_maps_claims_an_empty_path_unmaps_one_and_nothing_else_changes(): void
    {
        $client = $this->register(ClientAccess::Everyone);

        $this->assertSame([0, [self::EVERYONE, 'With the profile scope, "app" gets full_name (name), work_email (email).']], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--claim' => ['work_email=email', 'full_name=name']]));
        $this->assertEqualsCanonicalizing(['full_name=name', 'work_email=email'], $this->mappings($client));

        $this->assertSame([0, [self::EVERYONE]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
        $this->assertEqualsCanonicalizing(['full_name=name', 'work_email=email'], $this->mappings($client));

        $this->assertSame([0, [self::EVERYONE, 'With the profile scope, "app" gets full_name (name).']], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--claim' => ['work_email=']]));
        $this->assertSame([0, [self::EVERYONE, self::NO_CLAIMS]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--claim' => ['full_name=']]));
        $this->assertSame([[], ClientAccess::Everyone, null, ['https://app.example/callback']], [$client->refresh()->claim_map, $client->access, $client->min_acr, $client->redirect_uris]);
    }

    public function test_a_new_client_maps_claims_only_when_given_them_and_registering_it_again_keeps_them(): void
    {
        $this->assertSame([0, [self::READY, 'OIDC_CLIENT_ID='.self::OTHER_ID]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => self::OTHER_ID, '--access' => 'everyone']));
        $this->assertNull(Client::query()->findOrFail(self::OTHER_ID)->claim_map);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, 'With the profile scope, "app" gets work_email (email).']], $this->runCommand('lanyard:client', [...$this->registration(), '--access' => 'everyone', '--claim' => ['work_email=email']]));
        $this->assertSame(['work_email' => 'email'], $this->client()->claim_map);

        $this->assertSame([0, [self::READY, self::CLIENT_ID]], $this->runCommand('lanyard:client', $this->registration()));
        $this->assertSame(['work_email' => 'email'], $this->client()->claim_map);
    }

    public function test_claims_mapped_for_a_client_without_the_profile_scope_come_with_a_warning(): void
    {
        $this->assertSame([0, [
            self::READY,
            self::CLIENT_ID,
            'With the profile scope, "app" gets work_email (email).',
            'WARN  "app" isn\'t registered for the profile scope, so it gets none of them (lanyard:client --scope).',
        ]], $this->runCommand('lanyard:client', [...$this->registration(), '--scope' => ['openid', 'email'], '--access' => 'everyone', '--claim' => ['work_email=email']]));
    }

    public function test_a_claim_refused_names_the_option_and_changes_nothing(): void
    {
        $client = $this->register(ClientAccess::Everyone);
        app(Clients::class)->mapClaims($client, ['work_email' => 'email'], null);

        foreach ([
            'a protocol name' => ['sub=email', 'ERROR  The claim "sub" can\'t be mapped to "email" (--claim): it is a registered, protocol or standard claim.'],
            'a secret' => ['secret=password', 'ERROR  The claim "secret" can\'t be mapped to "password" (--claim): "password" is never released.'],
            'no path' => ['full_name', 'ERROR  --claim takes a claim\'s name and its path on the user model, as --claim=department=profile_claims.department, or an empty path to unmap it (--claim=department=).'],
        ] as $what => [$claim, $error]) {
            $this->assertSame([1, [$error]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--min-acr' => 'high', '--claim' => ['full_name=name', $claim]]), $what);
            $this->assertSame([['work_email' => 'email'], null], [$client->refresh()->claim_map, $client->min_acr], $what);

            $this->assertSame([1, [$error]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => self::OTHER_ID, '--claim' => [$claim]]), $what);
            $this->assertNull(Client::query()->find(self::OTHER_ID), $what);
        }
    }

    public function test_claim_is_refused_naming_the_option_when_the_guards_people_dont_come_from_an_eloquent_model(): void
    {
        config(['auth.providers.users' => ['driver' => 'database', 'table' => 'users']]);
        $client = $this->register(ClientAccess::Everyone);

        $this->assertSame(
            [1, ['ERROR  Mapped claims (--claim) are read from an Eloquent user model, and the user provider of Lanyard\'s guard "web" (lanyard.guard) isn\'t Eloquent.']],
            $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--claim' => ['work_email=email']]),
        );
        $this->assertNull($client->refresh()->claim_map);
    }

    public function test_claim_groups_names_the_groups_its_claim_may_name_none_goes_back_to_those_assigned_and_nothing_else_changes(): void
    {
        $this->runCommand('lanyard:client', [...$this->registration(), '--scope' => ['openid', 'groups'], '--access' => 'everyone']);
        $client = $this->client();

        $this->assertSame([0, [self::EVERYONE, self::SEES_OPS_AND_STAFF]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--claim-groups' => 'staff, ops']));
        $this->assertSame(['ops', 'staff'], $this->claimGroups($client));

        $this->assertSame([0, [self::EVERYONE]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
        $this->assertSame(['ops', 'staff'], $this->claimGroups($client));

        $this->assertSame([0, [self::EVERYONE, self::SEES_THOSE_ASSIGNED]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--claim-groups' => 'none']));
        $this->assertSame([], $this->claimGroups($client));
        $this->assertSame([ClientAccess::Everyone, null, null, [], ['https://app.example/callback']], [$client->refresh()->access, $client->min_acr, $client->claim_map, $this->groupsAssignedTo($client), $client->redirect_uris]);
    }

    public function test_a_new_client_names_claim_groups_only_when_given_them_and_registering_it_again_keeps_them(): void
    {
        $this->assertSame([0, [self::READY, 'OIDC_CLIENT_ID='.self::OTHER_ID]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => self::OTHER_ID, '--scope' => ['openid', 'groups'], '--access' => 'everyone']));
        $this->assertSame([], $this->claimGroups(Client::query()->findOrFail(self::OTHER_ID)));

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::SEES_OPS_AND_STAFF]], $this->runCommand('lanyard:client', [...$this->registration(), '--scope' => ['openid', 'groups'], '--access' => 'everyone', '--claim-groups' => 'ops,staff']));
        $this->assertSame(['ops', 'staff'], $this->claimGroups($this->client()));

        $this->assertSame([0, [self::READY, self::CLIENT_ID]], $this->runCommand('lanyard:client', [...$this->registration(), '--scope' => ['openid', 'groups']]));
        $this->assertSame(['ops', 'staff'], $this->claimGroups($this->client()));
    }

    public function test_claim_groups_for_a_client_without_the_groups_scope_come_with_a_warning(): void
    {
        $this->assertSame([0, [
            self::READY,
            self::CLIENT_ID,
            self::SEES_OPS_AND_STAFF,
            'WARN  "app" isn\'t registered for the groups scope, so it gets no groups claim (lanyard:client --scope).',
        ]], $this->runCommand('lanyard:client', [...$this->registration(), '--access' => 'everyone', '--claim-groups' => 'staff,ops']));
    }

    public function test_claim_groups_refused_names_the_option_and_changes_nothing(): void
    {
        $client = $this->register(ClientAccess::Everyone);
        $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--claim-groups' => 'staff']);

        foreach ([
            'a group that doesn\'t exist' => ['ops,qa', 'ERROR  There is no group "qa" (--claim-groups).'],
            'no group' => [' , ', 'ERROR  --claim-groups takes the groups the client\'s groups claim may name, comma-separated (--claim-groups=staff,ops), or "none" for those assigned to it.'],
        ] as $what => [$groups, $error]) {
            $this->assertSame([1, [$error]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--min-acr' => 'high', '--claim-groups' => $groups]), $what);
            $this->assertSame([['staff'], null], [$this->claimGroups($client), $client->refresh()->min_acr], $what);

            $this->assertSame([1, [$error]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => self::OTHER_ID, '--claim-groups' => $groups]), $what);
            $this->assertNull(Client::query()->find(self::OTHER_ID), $what);
        }
    }

    public function test_initiate_login_uri_sets_where_the_launcher_opens_the_client_none_clears_it_and_nothing_else_changes(): void
    {
        $client = $this->register(ClientAccess::Everyone);

        $this->assertSame([0, [self::EVERYONE, self::OPENS_AT_LOGIN]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--initiate-login-uri' => 'https://app.example/auth/initiate-login']));
        $this->assertSame('https://app.example/auth/initiate-login', $client->refresh()->initiate_login_uri);

        $this->assertSame([0, [self::EVERYONE]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID]));
        $this->assertSame('https://app.example/auth/initiate-login', $client->refresh()->initiate_login_uri);

        $this->assertSame([0, [self::EVERYONE, self::NOT_IN_THE_LAUNCHER]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--initiate-login-uri' => 'none']));
        $this->assertSame([null, ClientAccess::Everyone, null, ['https://app.example/callback']], [$client->refresh()->initiate_login_uri, $client->access, $client->min_acr, $client->redirect_uris]);
    }

    public function test_a_new_client_takes_an_initiate_login_uri_only_when_given_one_and_registering_it_again_keeps_it(): void
    {
        $this->assertSame([0, [self::READY, 'OIDC_CLIENT_ID='.self::OTHER_ID]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => self::OTHER_ID, '--access' => 'everyone']));
        $this->assertNull(Client::query()->findOrFail(self::OTHER_ID)->initiate_login_uri);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::OPENS_AT_LOGIN]], $this->runCommand('lanyard:client', [...$this->registration(), '--access' => 'everyone', '--initiate-login-uri' => 'https://app.example/auth/initiate-login']));
        $this->assertSame('https://app.example/auth/initiate-login', $this->client()->initiate_login_uri);

        $this->assertSame([0, [self::READY, self::CLIENT_ID]], $this->runCommand('lanyard:client', $this->registration()));
        $this->assertSame('https://app.example/auth/initiate-login', $this->client()->initiate_login_uri);

        $this->assertSame([0, [self::READY, self::CLIENT_ID, self::NOT_IN_THE_LAUNCHER]], $this->runCommand('lanyard:client', [...$this->registration(), '--initiate-login-uri' => 'none']));
        $this->assertNull($this->client()->initiate_login_uri);
    }

    public function test_an_initiate_login_uri_refused_names_the_option_and_changes_nothing(): void
    {
        $error = 'ERROR  The initiate login URI (--initiate-login-uri) is a URL of up to 255 characters on the origin of one of the client\'s redirect URIs, https outside local and testing, without a user name, password or fragment.';
        $client = $this->register();

        foreach ([
            'another site' => 'https://evil.example/auth/initiate-login',
            'a fragment' => 'https://app.example/login#top',
            'empty' => '',
            'longer than the column holds' => str_pad('https://app.example/auth/initiate-login?tenant=', 256, '7'),
        ] as $what => $uri) {
            $this->assertSame([1, [$error]], $this->runCommand('lanyard:client-settings', ['client-id' => self::ID, '--min-acr' => 'high', '--initiate-login-uri' => $uri]), $what);
            $this->assertSame([null, null], [$client->refresh()->initiate_login_uri, $client->min_acr], $what);

            $this->assertSame([1, [$error]], $this->runCommand('lanyard:client', [...$this->registration(), '--id' => self::OTHER_ID, '--initiate-login-uri' => $uri]), $what);
            $this->assertNull(Client::query()->find(self::OTHER_ID), $what);
        }
    }

    /** Refused naming the option, rather than failing at the write on PostgreSQL and MySQL. */
    public function test_a_backchannel_logout_uri_longer_than_its_column_is_refused_naming_the_option(): void
    {
        $uri = str_pad('https://app.example/backchannel?tenant=', 256, '7');

        $this->assertSame(
            [1, ['ERROR  The back-channel logout URI (--backchannel-logout-uri) field must not be greater than 255 characters.']],
            $this->runCommand('lanyard:client', [...$this->registration(), '--backchannel-logout-uri' => $uri]),
        );
        $this->assertNull(Client::query()->find(self::ID));
    }

    /**
     * The client's stored map as --claim gives it, in no order: MySQL keeps
     * a JSON object's keys in an order of its own.
     *
     * @return list<string>
     */
    private function mappings(Client $client): array
    {
        $map = $client->refresh()->claim_map ?? [];

        return array_map(fn (string $name, string $path) => "{$name}={$path}", array_keys($map), $map);
    }

    /** @return array<string, mixed> lanyard:client's options for the app, as registered by register() */
    private function registration(): array
    {
        return ['name' => 'app', '--id' => self::ID, '--secret' => self::SECRET, '--redirect-uri' => ['https://app.example/callback']];
    }

    private function register(?ClientAccess $access = null, ?string $backchannelLogoutUri = null): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: ['https://app.example/callback'],
            backchannelLogoutUri: $backchannelLogoutUri,
            id: self::ID,
            secret: self::SECRET,
            access: $access,
        ));
    }

    private function client(): Client
    {
        return Client::query()->findOrFail(self::ID);
    }

    /** Someone signed in to the app, whom losing access counts. */
    private function signedIn(string $name): User
    {
        $person = User::fixture($name);
        app(Subjects::class)->grant($this->client(), $person);

        return $person;
    }

    /** @return list<array{string, string}> the person and the client of each access.removed event */
    private function accessRemoved(): array
    {
        return array_values(DB::table('lanyard_security_events')->where('type', SecurityEvents::ACCESS_REMOVED)->get()
            ->map(fn (object $event) => [(string) $event->user_id, (string) $event->client_id])
            ->all());
    }

    /** @return list<string> by name */
    private function groupsAssignedTo(Client $client): array
    {
        $groups = Group::query()->whereIn('id', ClientAssignment::query()->where('client_id', $client->id)->select('group_id'))->orderBy('id')->get();

        return array_values($groups->map(fn (Group $group) => $group->name)->all());
    }

    /** @return list<string> the groups named for the client's groups claim, by name */
    private function claimGroups(Client $client): array
    {
        return array_values(app(ClaimGroups::class)->of($client)->pluck('name')->all());
    }

    private function groupId(string $name): int
    {
        return Group::query()->where('name', $name)->sole()->id;
    }
}
