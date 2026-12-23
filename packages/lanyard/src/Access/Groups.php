<?php

namespace Lanyard\Access;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\ClientClaimGroup;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Admin\AdminRoles;
use Lanyard\Admin\RoleScope;
use Lanyard\Assurance\DeclaredLevel;
use Lanyard\Contracts\Assurance;
use Lanyard\Models\Client;

/**
 * Flat groups of people, which clients can be assigned to (Assignments). A
 * group's name never changes, since the groups claim sends it; a rename
 * changes its display name. Each change takes who made it (a person's ID,
 * or null for an operator or the host's code) and checks no role: the
 * host decides who may change groups.
 */
final readonly class Groups
{
    private const int LOCKING_ATTEMPTS = 3;

    /** @internal the container builds it */
    public function __construct(private DatabaseManager $db, private Removals $removals, private Factory $validation, private Dispatcher $events, private Assurance $assurance, private RaisedMinimums $minimums, private AdminRoles $adminRoles) {}

    /**
     * Make the group, or keep the one with the name, renamed when it's given
     * a different display name, so a setup script can run again. The display
     * name is the name unless given.
     *
     * @throws ValidationException
     */
    public function create(string $name, ?string $displayName, ?string $actorId): Group
    {
        $this->check(['name' => $name, 'display_name' => $displayName]);

        $group = Group::query()->firstWhere('name', $name);

        if ($group !== null) {
            return $displayName === null ? $group : $this->renamed($group, $displayName, $actorId);
        }

        $group = Group::query()->forceCreate(['name' => $name, 'display_name' => $displayName ?? $name]);
        $this->changed(AccessChanged::GROUP_CREATED, $group, $actorId);

        return $group;
    }

    /** @throws ValidationException */
    public function rename(string $name, string $displayName, ?string $actorId): Group
    {
        $this->check(['display_name' => $displayName]);

        return $this->renamed($this->named($name, 'name'), $displayName, $actorId);
    }

    /**
     * The least level the group's members sign in to any client at, one the
     * host declares, or null for none (every
     * client, not only those the group is assigned to). It applies from
     * each member's next authorization: nobody is signed out.
     *
     * @throws ValidationException
     */
    public function setMinimumAcr(string $name, ?string $acr, ?string $actorId): Group
    {
        if ($acr !== null) {
            $this->validation->make(['min_acr' => $acr], ['min_acr' => [new DeclaredLevel($this->assurance)]])->validate();
        }

        $group = $this->named($name, 'name');

        if ($group->min_acr === $acr) {
            return $group;
        }

        $group->forceFill(['min_acr' => $acr])->save();
        $this->events->dispatch(new AccessChanged(AccessChanged::GROUP_MINIMUM_SET, null, $actorId, ['group_id' => $group->id, 'group' => $group->name, 'min_acr' => $acr]));

        return $group;
    }

    /**
     * The group's display name (rename()) and minimum level
     * (setMinimumAcr()), each one given replacing its own, in one
     * transaction, so a refused level renames nothing; with $create the
     * group is made first, or kept, as create() does, and a refused level
     * makes nothing. With $applyNow the group must end up with a minimum,
     * or nothing changes, and minimum_applied (AccessChanged) follows its
     * own rows; its members are then signed out of
     * every app they have signed in to (RaisedMinimums::applyToMembersOf()),
     * once the new minimum has committed: RaisedMinimums locks each client
     * in turn, and a code issued below the minimum meanwhile redeems nothing
     * (Redemptions). Holding every client locked until the minimum commits
     * would stop every sign in and refresh at once. A run stopped part way
     * has set the minimum; applying it now again signs out the rest.
     *
     * @param  array{display_name?: string|null, min_acr?: string|null}  $settings  a display name null only with $create, for the name
     * @param  string|null  $actorId  who changed it: a person's ID, or null for an operator or the host's code
     * @return array{group: Group, signed_out: array<string, int>} the group, and with $applyNow how many were signed out of each client, by client ID
     *
     * @throws ValidationException for a refused setting, or $applyNow without a minimum (min_acr)
     */
    public function applySettings(string $name, array $settings, bool $applyNow = false, ?string $actorId = null, bool $create = false): array
    {
        $group = $this->db->transaction(function () use ($name, $settings, $applyNow, $actorId, $create) {
            $displayName = $settings['display_name'] ?? null;
            $group = $create ? $this->create($name, $displayName, $actorId) : $this->named($name, 'name');

            if (! $create && $displayName !== null) {
                $group = $this->rename($group->name, $displayName, $actorId);
            }

            $group = array_key_exists('min_acr', $settings) ? $this->setMinimumAcr($group->name, $settings['min_acr'], $actorId) : $group;

            if ($applyNow) {
                if ($group->min_acr === null) {
                    throw ValidationException::withMessages(['min_acr' => "Group \"{$group->name}\" has no minimum level to apply now: give it one first (min_acr)."]);
                }

                $this->events->dispatch(new AccessChanged(AccessChanged::MINIMUM_APPLIED, null, $actorId, ['group_id' => $group->id, 'group' => $group->name, 'min_acr' => $group->min_acr]));
            }

            return $group;
        });

        return ['group' => $group, 'signed_out' => $applyNow ? $this->minimums->applyToMembersOf($group) : []];
    }

    /**
     * The group goes, and its memberships, its assignments, its place in
     * clients' groups claims and the admin roles over it (each revoked with
     * its row) with it: deleted here, not left to the foreign
     * keys' cascade, which SQLite skips with its foreign keys off and would
     * leave a membership and an assignment that still meet. Its assignments
     * go first, so its members who can't use a client it gave them another
     * way are signed out of it while the memberships still say who they are.
     *
     * @throws ValidationException
     */
    public function delete(string $name, ?string $actorId): void
    {
        $group = $this->named($name, 'name');

        $this->withClientsLocked($group, function (Collection $clients) use ($group, $actorId) {
            ClientAssignment::query()->where('group_id', $group->id)->delete();

            foreach ($clients as $client) {
                $this->removals->afterUnassigning($client, $group);
            }

            GroupMember::query()->where('group_id', $group->id)->delete();
            ClientClaimGroup::query()->where('group_id', $group->id)->delete();
            $this->adminRoles->revokeAllOver(RoleScope::group($group->id), $actorId);
            $group->delete();
            $this->changed(AccessChanged::GROUP_DELETED, $group, $actorId);
        });
    }

    /**
     * The change, in a transaction that locks the clients the group is
     * assigned to before it reads anything (Client's lockedForUpdate()),
     * then the group, which an assignment of the group waits for
     * (Assignments), given those clients read again under the locks. They're found before the
     * transaction; when another was assigned to the group in between, the
     * transaction begins again with it, up to three times in all, and after
     * that a client it still missed is locked only when its sign outs are
     * reached (Removals).
     *
     * @template T
     *
     * @param  Closure(Collection<int, Client>): T  $change
     * @return T
     */
    public function withClientsLocked(Group $group, Closure $change): mixed
    {
        $clients = $this->clientsOf($group);
        $attempt = 0;

        do {
            $attempt++;
            // The clients it missed, to begin again with, or none and what the change returned.
            [$missed, $result] = $this->db->transaction(function () use ($group, $change, $clients, $attempt): array {
                Client::query()->lockedForUpdate($clients->map(fn (Client $client) => $client->id)->all())->get();
                // Then the group, after its clients, the order an assignment
                // of it takes the two (Assignments): none can commit after
                // the read below until this does.
                Group::query()->whereKey($group->id)->lockForUpdate()->first();
                $locked = $this->clientsOf($group);

                if ($attempt < self::LOCKING_ATTEMPTS && array_diff($locked->modelKeys(), $clients->modelKeys()) !== []) {
                    return [$locked, null];
                }

                return [null, $change($locked)];
            });
            $clients = $missed ?? $clients;
        } while ($missed !== null);

        return $result;
    }

    /**
     * The clients the group is assigned to, by assignments the sweep hasn't
     * ended: expired ones it hasn't reached yet too. In the order of their
     * IDs, so removals that lock several (Removals) lock them in one order.
     *
     * @return Collection<int, Client>
     */
    public function clientsOf(Group $group): Collection
    {
        return Client::query()->whereIn('id', ClientAssignment::query()->where('group_id', $group->id)->tap(new NotEnded)->select('client_id'))->orderBy('id')->get();
    }

    /** @return Collection<int, Group> by name */
    public function all(): Collection
    {
        return Group::query()->orderBy('name')->get();
    }

    /**
     * @param  string  $argument  what the caller calls it, named in the refusal
     *
     * @throws ValidationException when there's no group with the name
     */
    public function named(string $name, string $argument = 'group'): Group
    {
        return Group::query()->firstWhere('name', $name)
            ?? throw ValidationException::withMessages([$argument => self::missing($name, $argument)]);
    }

    /**
     * @param  list<string>  $names
     * @param  string  $argument  what the caller calls them, named in the refusal
     * @return Collection<int, Group> by ID
     *
     * @throws ValidationException naming each name no group has
     */
    public function allNamed(array $names, string $argument = 'groups'): Collection
    {
        $groups = Group::query()->whereIn('name', $names)->get();
        $missing = array_diff($names, $groups->pluck('name')->all());

        if ($missing !== []) {
            throw ValidationException::withMessages([$argument => array_map(fn (string $name) => self::missing($name, $argument), array_values($missing))]);
        }

        return $groups->keyBy('id');
    }

    private function renamed(Group $group, string $displayName, ?string $actorId): Group
    {
        $group->display_name = $displayName;

        if ($group->isDirty()) {
            $group->save();
            $this->changed(AccessChanged::GROUP_RENAMED, $group, $actorId);
        }

        return $group;
    }

    /**
     * @param  array{name?: string, display_name: string|null}  $given
     *
     * @throws ValidationException
     */
    private function check(array $given): void
    {
        $rules = [
            'name' => ['required', 'string', 'regex:/^[a-z0-9_-]{1,64}\z/', Rule::notIn(ClientAccess::cases()), 'not_regex:/^none\z/'],
            'display_name' => ['filled', 'string', 'max:255'],
        ];

        // A display name left out when null, so "filled" refuses an empty string and nothing else.
        $this->validation->make(array_filter($given, fn (?string $value) => $value !== null), array_intersect_key($rules, $given), [
            'name.not_in' => 'A group can\'t be called "everyone" or "assigned" (name): those words say who may use a client.',
            'name.not_regex' => 'A group can\'t be called "none" (name): that word says a client names no groups of its own for its groups claim.',
            'name' => 'A group\'s name (name) is 1 to 64 lowercase letters, digits, "-" and "_".',
            'display_name' => 'A group\'s display name (display_name) is 1 to 255 characters.',
        ])->validate();
    }

    private function changed(string $change, Group $group, ?string $actorId): void
    {
        $this->events->dispatch(new AccessChanged($change, null, $actorId, ['group_id' => $group->id, 'group' => $group->name, 'display_name' => $group->display_name]));
    }

    private static function missing(string $name, string $argument): string
    {
        return "There is no group \"{$name}\" ({$argument}).";
    }
}
