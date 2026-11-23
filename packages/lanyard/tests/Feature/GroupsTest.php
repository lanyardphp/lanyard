<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Validation\ValidationException;
use Lanyard\Access\Assignments;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Groups through the governance API (Lanyard\Access\Groups): made, renamed and deleted by name, which never changes. */
final class GroupsTest extends TestCase
{
    public function test_a_group_is_created_with_its_name_as_its_display_name_unless_given_one(): void
    {
        $groups = app(Groups::class);

        $groups->create('staff', null, null);
        $groups->create('dev-ops_2', 'DevOps', null);

        $this->assertSame(['dev-ops_2' => 'DevOps', 'staff' => 'staff'], Group::query()->orderBy('name')->pluck('display_name', 'name')->all());
    }

    public function test_creating_a_group_again_keeps_it_and_renames_it_only_when_given_a_display_name(): void
    {
        $groups = app(Groups::class);
        $staff = $groups->create('staff', 'Staff', null);

        $groups->create('staff', null, null);
        $this->assertSame('Staff', $staff->refresh()->display_name);

        $this->assertTrue($groups->create('staff', 'All staff', null)->is($staff));
        $this->assertSame('All staff', $staff->refresh()->display_name);
        $this->assertSame(1, Group::query()->count());
    }

    public function test_a_rename_changes_the_display_name_and_never_the_name(): void
    {
        $groups = app(Groups::class);
        $staff = $groups->create('staff', 'Staff', null);

        $groups->rename('staff', 'Everyone on staff', null);

        $this->assertSame(['staff', 'Everyone on staff'], [$staff->refresh()->name, $staff->display_name]);
    }

    public function test_a_groups_minimum_level_is_set_and_cleared_by_its_name(): void
    {
        $staff = app(Groups::class)->create('staff', null, null);

        $this->assertSame('high', app(Groups::class)->setMinimumAcr('staff', 'high', null)->min_acr);
        $this->assertSame('high', $staff->refresh()->min_acr);

        $this->assertNull(app(Groups::class)->setMinimumAcr('staff', null, null)->min_acr);
        $this->assertNull($staff->refresh()->min_acr);
    }

    public function test_a_groups_minimum_level_the_host_doesnt_declare_is_refused_and_nothing_is_stored(): void
    {
        $staff = app(Groups::class)->create('staff', null, null);
        app(Groups::class)->setMinimumAcr('staff', 'low', null);

        try {
            app(Groups::class)->setMinimumAcr('staff', 'aal2', null);
            $this->fail('A level the host doesn\'t declare was taken.');
        } catch (ValidationException $exception) {
            $this->assertSame(['min_acr' => ['A minimum level (min_acr) is one of the levels this provider declares (low, high), not "aal2".']], $exception->errors());
        }

        $this->assertSame('low', $staff->refresh()->min_acr);
    }

    public function test_deleting_a_group_takes_its_memberships_and_assignments_with_it(): void
    {
        $ada = User::fixture('Ada');
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));
        app(Groups::class)->create('staff', null, null);
        app(Groups::class)->create('other', null, null);
        app(Members::class)->add('staff', $ada->email, null, null);
        app(Members::class)->add('other', $ada->email, null, null);
        app(Assignments::class)->assignGroup($client, 'staff', null, null);
        app(Assignments::class)->assignGroup($client, 'other', null, null);

        app(Groups::class)->delete('staff', null);

        $other = Group::query()->sole();
        $this->assertSame('other', $other->name);
        $this->assertSame([$other->id], GroupMember::query()->pluck('group_id')->all());
        $this->assertSame([$other->id], ClientAssignment::query()->pluck('group_id')->all());
    }

    /** @param  'rename'|'delete'  $operation */
    #[DataProvider('operationsOnAGroup')]
    public function test_a_group_that_doesnt_exist_is_refused_by_its_name(string $operation): void
    {
        $this->assertRefused('name', 'There is no group "staff" (name).', fn (Groups $groups) => match ($operation) {
            'rename' => $groups->rename('staff', 'Staff', null),
            'delete' => $groups->delete('staff', null),
        });
    }

    /** @return array<string, array{'rename'|'delete'}> */
    public static function operationsOnAGroup(): array
    {
        return ['a rename' => ['rename'], 'a delete' => ['delete']];
    }

    #[DataProvider('namesThatArentGroupNames')]
    public function test_a_name_that_isnt_lowercase_letters_digits_dashes_and_underscores_is_refused(string $name): void
    {
        $this->assertRefused('name', 'A group\'s name (name) is 1 to 64 lowercase letters, digits, "-" and "_".', fn (Groups $groups) => $groups->create($name, null, null));
    }

    /** @return array<string, array{string}> */
    public static function namesThatArentGroupNames(): array
    {
        return [
            'empty' => [''],
            'capitals' => ['Staff'],
            'a space' => ['all staff'],
            'a dot' => ['staff.eu'],
            'a newline at the end' => ["staff\n"],
            '65 characters' => [str_repeat('a', 65)],
        ];
    }

    #[DataProvider('accessWords')]
    public function test_everyone_and_assigned_are_refused_as_group_names(string $name): void
    {
        $this->assertRefused('name', 'A group can\'t be called "everyone" or "assigned" (name): those words say who may use a client.', fn (Groups $groups) => $groups->create($name, null, null));
    }

    /** @return array<string, array{string}> */
    public static function accessWords(): array
    {
        return ['everyone' => ['everyone'], 'assigned' => ['assigned']];
    }

    public function test_none_is_refused_as_a_group_name(): void
    {
        $this->assertRefused('name', 'A group can\'t be called "none" (name): that word says a client names no groups of its own for its groups claim.', fn (Groups $groups) => $groups->create('none', null, null));
        $this->assertSame(0, Group::query()->count());
    }

    public function test_a_display_name_that_is_empty_or_too_long_is_refused(): void
    {
        app(Groups::class)->create('staff', null, null);
        $message = 'A group\'s display name (display_name) is 1 to 255 characters.';

        $this->assertRefused('display_name', $message, fn (Groups $groups) => $groups->create('other', '', null));
        $this->assertRefused('display_name', $message, fn (Groups $groups) => $groups->rename('staff', str_repeat('a', 256), null));
        $this->assertSame(['staff' => 'staff'], Group::query()->pluck('display_name', 'name')->all());
    }

    /** @param  callable(Groups): mixed  $operation */
    private function assertRefused(string $argument, string $message, callable $operation): void
    {
        try {
            $operation(app(Groups::class));
            $this->fail('Not refused.');
        } catch (ValidationException $refusal) {
            $this->assertSame([$argument => [$message]], $refusal->errors());
        }
    }
}
