<?php

namespace Lanyard\Tests\Feature;

use Carbon\CarbonImmutable;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\SecurityEvents\Streams;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\RunsCommands;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** lanyard:assign adds (or updates), removes and lists a client's groups and people one at a time, through the governance API (Lanyard\Access\Assignments). */
final class AssignCommandTest extends TestCase
{
    use RunsCommands;

    private const string ID = '019a9a00-0000-7000-8000-00000000000a';

    private const string NO_BACK_CHANNEL = 'WARN  "app" has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone\'s access can only revoke their tokens, and they stay signed in to it until its own session ends.';

    private Client $client;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-22T10:00:00Z'));
        $this->client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback'], id: self::ID));
        $this->ada = User::fixture('Ada');
        app(Groups::class)->create('engineering', null, null);
    }

    public function test_the_clients_name_and_those_assigned_are_printed_as_data(): void
    {
        $this->client->forceFill(['name' => "<fg=red>a</>\npp\e[8m"])->save();
        $shown = '"<fg=red>a</>\u{000A}pp\u{001B}[8m"';
        app(Assignments::class)->assignPerson($this->client, $this->ada->email, null, null);
        ClientAssignment::query()->where('client_id', self::ID)->update(['user_id' => "ada\e]0;x\x07"]);

        $this->assertSame([0, ["INFO  Group \"engineering\" may use {$shown}, with no expiry."]], $this->runCommand('lanyard:assign', ['action' => 'add', 'client-id' => self::ID, '--group' => 'engineering']));
        $this->assertSame([0, [
            "INFO  Group \"engineering\" is no longer assigned to {$shown}.",
            "WARN  {$shown} has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone's access can only revoke their tokens, and they stay signed in to it until its own session ends.",
        ]], $this->runCommand('lanyard:assign', ['action' => 'remove', 'client-id' => self::ID, '--group' => 'engineering']));
        $this->assertContains('| person ada\u{001B}]0;x\u{0007} |         |', $this->runCommand('lanyard:assign', ['action' => 'list', 'client-id' => self::ID])[1]);
    }

    public function test_add_assigns_a_group_or_a_person_and_running_it_again_gives_them_the_new_expiry(): void
    {
        $group = ['action' => 'add', 'client-id' => self::ID, '--group' => 'engineering'];
        $person = ['action' => 'add', 'client-id' => self::ID, '--person' => $this->ada->email];

        $this->assertSame([0, ['INFO  Group "engineering" may use "app", with no expiry.']], $this->runCommand('lanyard:assign', $group));
        $this->assertSame([0, ['INFO  Group "engineering" may use "app" until 2026-11-23T10:00:00Z.']], $this->runCommand('lanyard:assign', [...$group, '--expires' => '+1 day']));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" may use \"app\" until 2026-12-01T09:00:00Z."]], $this->runCommand('lanyard:assign', [...$person, '--expires' => '2026-12-01T09:00:00Z']));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" may use \"app\", with no expiry."]], $this->runCommand('lanyard:assign', $person));

        $rows = ClientAssignment::query()->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertEquals(CarbonImmutable::parse('2026-11-23T10:00:00Z'), $rows[0]->expires_at);
        $this->assertSame([(string) $this->ada->getKey(), null], [$rows[1]->user_id, $rows[1]->expires_at]);
    }

    public function test_remove_unassigns_a_group_or_a_person_once(): void
    {
        app(Assignments::class)->assignGroup($this->client, 'engineering', null, null);
        app(Assignments::class)->assignPerson($this->client, $this->ada->email, null, null);
        $group = ['action' => 'remove', 'client-id' => self::ID, '--group' => 'engineering'];
        $person = ['action' => 'remove', 'client-id' => self::ID, '--person' => $this->ada->email];

        $this->assertSame([0, ['INFO  Group "engineering" is no longer assigned to "app".', self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:assign', $group));
        $this->assertSame([0, ['INFO  Group "engineering" wasn\'t assigned to "app".']], $this->runCommand('lanyard:assign', $group));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" is no longer assigned to \"app\".", self::NO_BACK_CHANNEL]], $this->runCommand('lanyard:assign', $person));
        $this->assertSame([0, ["INFO  \"{$this->ada->email}\" wasn't assigned to \"app\"."]], $this->runCommand('lanyard:assign', $person));

        $this->assertSame(0, ClientAssignment::query()->count());
    }

    public function test_removing_someone_where_a_stream_sends_session_revoked_warns_of_nothing(): void
    {
        app(Assignments::class)->assignPerson($this->client, $this->ada->email, null, null);
        app(Streams::class)->setByOperator($this->client, Stream::POLL, null);

        $this->assertSame(
            [0, ["INFO  \"{$this->ada->email}\" is no longer assigned to \"app\"."]],
            $this->runCommand('lanyard:assign', ['action' => 'remove', 'client-id' => self::ID, '--person' => $this->ada->email]),
        );
    }

    public function test_list_shows_the_groups_and_people_assigned_in_the_order_they_were_assigned(): void
    {
        $list = ['action' => 'list', 'client-id' => self::ID];
        $this->assertSame([0, ['INFO  Nobody is assigned to "app".']], $this->runCommand('lanyard:assign', $list));

        app(Assignments::class)->assignGroup($this->client, 'engineering', '2026-12-01T09:00:00Z', null);
        app(Assignments::class)->assignPerson($this->client, $this->ada->email, null, null);
        $table = [
            '+-------------------+----------------------+',
            '| Assigned          | Expires              |',
            '+-------------------+----------------------+',
            '| group engineering | 2026-12-01T09:00:00Z |',
            sprintf('| %-17s |                      |', "person {$this->ada->getKey()}"),
            '+-------------------+----------------------+',
        ];

        $this->assertSame([0, $table], $this->runCommand('lanyard:assign', $list));

        app(Assignments::class)->setAccess($this->client, ClientAccess::Everyone, null);
        $this->assertSame([0, ['WARN  Everyone may use "app" (lanyard:client-settings --access): those assigned matter once it admits only them.', ...$table]], $this->runCommand('lanyard:assign', $list));
    }

    /**
     * @param  array<string, string>  $parameters
     * @param  list<string>  $errors
     */
    #[DataProvider('refusals')]
    public function test_a_refusal_names_the_argument_or_option_and_assigns_nobody(array $parameters, array $errors): void
    {
        $this->assertSame([1, $errors], $this->runCommand('lanyard:assign', ['client-id' => self::ID, ...$parameters]));

        $this->assertSame(0, ClientAssignment::query()->count());
    }

    /** @return array<string, array{array<string, string>, list<string>}> */
    public static function refusals(): array
    {
        $neither = ['ERROR  Give one group (--group) or one person (--person).'];

        return [
            'a client that doesnt exist' => [['action' => 'add', 'client-id' => 'nope', '--group' => 'engineering'], ['ERROR  There is no client "nope" (client-id).']],
            'an action that isnt one' => [['action' => 'grant', '--group' => 'engineering'], ['ERROR  The action is add, remove or list, not "grant" (action).']],
            'add with neither a group nor a person' => [['action' => 'add'], $neither],
            'add with both a group and a person' => [['action' => 'add', '--group' => 'engineering', '--person' => 'ada'], $neither],
            'remove with neither a group nor a person' => [['action' => 'remove'], $neither],
            'a group that doesnt exist' => [['action' => 'add', '--group' => 'ops'], ['ERROR  There is no group "ops" (--group).']],
            'nobody signing in as the person' => [['action' => 'add', '--person' => 'nobody@example.test'], ['ERROR  Nobody signs in as "nobody@example.test" (--person).']],
            'an expiry that isnt a time' => [['action' => 'add', '--group' => 'engineering', '--expires' => 'soon'], ['ERROR  The expiry (--expires) "soon" isn\'t a time: give a moment, such as "2026-12-01T09:00:00Z", or a time from now, such as "+1 hour".']],
            'an expiry in the past' => [['action' => 'add', '--group' => 'engineering', '--expires' => '2026-11-22T09:00:00Z'], ['ERROR  The expiry (--expires) has to be in the future, and 2026-11-22T09:00:00Z isn\'t.']],
        ];
    }
}
