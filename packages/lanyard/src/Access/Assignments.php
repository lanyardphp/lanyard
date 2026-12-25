<?php

namespace Lanyard\Access;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\Group;
use Lanyard\Models\Client;
use Lanyard\Support\UtcDateTime;

/**
 * Who may use a client: everyone, or the groups and people assigned to it,
 * each until an expiry when one is given. People are named by what they
 * sign in with; each change takes who made it (a person's ID, or null for
 * an operator or the host's code) and checks no role. A change that takes
 * someone's access away signs them out of the client (Removals), in the same
 * transaction, which locks the client before it reads anything.
 */
final readonly class Assignments
{
    /** @internal the container builds it */
    public function __construct(
        private DatabaseManager $db,
        private Access $access,
        private Removals $removals,
        private Groups $groups,
        private Logins $logins,
        private Expiries $expiries,
        private Dispatcher $events,
    ) {}

    /**
     * Open the client to everyone, or to those assigned to it only.
     *
     * @return list<string> the people signed in to it who lose access, each signed out of it
     */
    public function setAccess(Client $client, ClientAccess $access, ?string $actorId): array
    {
        return $this->db->transaction(function () use ($client, $access, $actorId) {
            Client::query()->lockedForUpdate($client->id)->get();
            $closing = $this->access->isOpenToEveryone($client) && $access === ClientAccess::Assigned;
            $this->changeAccess($client, $access, $actorId);

            return $closing ? $this->removals->afterClosing($client) : [];
        });
    }

    /**
     * Make the client admit only those assigned, with exactly these groups
     * (lanyard:client-settings --access=<group>,…). The people assigned to
     * it stay, and so does each group already assigned that's in the list,
     * row and expiry as they were.
     *
     * @param  list<string>  $groups  by name
     * @return list<string> the people signed in to it who lose access, each signed out of it
     *
     * @throws ValidationException naming each name no group has, before anything changes
     */
    public function replaceGroups(Client $client, array $groups, ?string $actorId): array
    {
        $wanted = $this->groups->allNamed(array_values(array_unique($groups)));

        return $this->db->transaction(function () use ($client, $wanted, $actorId) {
            Client::query()->lockedForUpdate($client->id)->get();
            $wasOpen = $this->access->isOpenToEveryone($client);
            $this->changeAccess($client, ClientAccess::Assigned, $actorId);

            $assignments = ClientAssignment::query()->where('client_id', $client->id)->whereNotNull('group_id')->get()->keyBy('group_id');
            $assigned = Group::query()->findMany($assignments->keys())->keyBy('id');
            $dropped = $assigned->diffKeys($wanted);

            foreach ($wanted->diffKeys($assigned) as $group) {
                $this->assignGroupTo($client, $group, null, $actorId);
            }

            foreach ($dropped as $group) {
                $this->unassignGroupFrom($assignments[$group->id], $group, $actorId);
            }

            if ($wasOpen) {
                return $this->removals->afterClosing($client);
            }

            return $this->removals->afterUnassigning($client, ...$dropped->filter(fn (Group $group) => $assignments[$group->id]->ended_at === null)->values()->all());
        });
    }

    /**
     * Let the group's members use the client, until the expiry when one is
     * given; a group already assigned, an expired one say, gets the new
     * expiry and is assigned again.
     *
     * @throws ValidationException
     */
    public function assignGroup(Client $client, string $group, DateTimeInterface|string|null $expires, ?string $actorId): void
    {
        $group = $this->groups->named($group);
        $expiresAt = $this->expiries->parse($expires);

        $this->db->transaction(function () use ($client, $group, $expiresAt, $actorId) {
            Client::query()->lockedForUpdate($client->id)->get();
            $this->assignGroupTo($client, $group, $expiresAt, $actorId);
        });
    }

    /**
     * Let the person use the client, until the expiry when one is given;
     * someone already assigned, an expired assignment say, gets the new
     * expiry and is assigned again.
     *
     * @throws ValidationException
     */
    public function assignPerson(Client $client, string $login, DateTimeInterface|string|null $expires, ?string $actorId): void
    {
        $userId = $this->logins->userIdOf($login);
        $expiresAt = $this->expiries->parse($expires);

        $this->assign($client, ['user_id' => $userId], $expiresAt);
        $this->changed(AccessChanged::ASSIGNED, $userId, $actorId, ['client_id' => $client->id, 'expires_at' => $expiresAt?->toIso8601ZuluString()]);
    }

    /**
     * Let the person use the client, as the request an approver approved
     * asked (AccessRequests::approve()), until the expiry when one is given:
     * someone already assigned, an expired assignment say, gets the new
     * expiry and is assigned again. The assignment records who asked and who
     * approved.
     */
    public function assignApproved(Client $client, string $userId, ?CarbonImmutable $expiresAt, string $approverId): void
    {
        $this->assign($client, ['user_id' => $userId], $expiresAt, ['requested_by' => $userId, 'approved_by' => $approverId]);
        $this->changed(AccessChanged::ASSIGNED, $userId, $approverId, ['client_id' => $client->id, 'expires_at' => $expiresAt?->toIso8601ZuluString()]);
    }

    /**
     * Give the person's own assignment to the client a new expiry, or none:
     * an extension, say. Who asked and who approved stay. Only an
     * assignment the sweep hasn't ended changes; one it ended comes back
     * through assignPerson() or an approval, as a renewal.
     *
     * @return bool whether they had an assignment to change
     *
     * @throws ValidationException
     */
    public function setPersonExpiry(Client $client, string $login, DateTimeInterface|string|null $expires, ?string $actorId): bool
    {
        $userId = $this->logins->userIdOf($login);
        $expiresAt = $this->expiries->parse($expires);

        $changed = ClientAssignment::query()->where(['client_id' => $client->id, 'user_id' => $userId])->tap(new NotEnded)
            ->update(['expires_at' => $expiresAt === null ? null : UtcDateTime::of($expiresAt)]);

        if ($changed === 0) {
            return false;
        }

        $this->changed(AccessChanged::ASSIGNMENT_EXPIRY_SET, $userId, $actorId, ['client_id' => $client->id, 'expires_at' => $expiresAt?->toIso8601ZuluString()]);

        return true;
    }

    /**
     * The group no longer gives its members the client: each who can't use
     * it any other way is signed out of it, unless the sweep ended the
     * assignment and signed them out then.
     *
     * @return bool whether it was assigned
     *
     * @throws ValidationException
     */
    public function unassignGroup(Client $client, string $group, ?string $actorId): bool
    {
        $group = $this->groups->named($group);

        return $this->db->transaction(function () use ($client, $group, $actorId) {
            Client::query()->lockedForUpdate($client->id)->get();
            $assignment = ClientAssignment::query()->firstWhere(['client_id' => $client->id, 'group_id' => $group->id]);

            if ($assignment === null) {
                return false;
            }

            $this->unassignGroupFrom($assignment, $group, $actorId);

            if ($assignment->ended_at === null) {
                $this->removals->afterUnassigning($client, $group);
            }

            return true;
        });
    }

    /**
     * The person is no longer assigned to the client, and is signed out of
     * it unless they can use it another way, or the sweep ended the
     * assignment and signed them out then.
     *
     * @return bool whether they were assigned
     *
     * @throws ValidationException
     */
    public function unassignPerson(Client $client, string $login, ?string $actorId): bool
    {
        return $this->unassignPersonById($client, $this->logins->userIdOf($login), $actorId);
    }

    /**
     * The person, by their ID, is no longer assigned to any client, a
     * retired one or an ended assignment too, as unassignPerson() does each:
     * when they're offboarded. Their groups' assignments are the groups'.
     *
     * @return int how many clients they were assigned to
     */
    public function unassignPersonEverywhere(string $userId, ?string $actorId): int
    {
        $clients = Client::query()->whereIn('id', ClientAssignment::query()->where('user_id', $userId)->select('client_id'))->orderBy('id')->get();

        return count(array_filter($clients->all(), fn (Client $client) => $this->unassignPersonById($client, $userId, $actorId)));
    }

    /**
     * The groups and people assigned to the client, expired ones too, in the
     * order they were first assigned, each with its group.
     *
     * @return Collection<int, ClientAssignment>
     */
    public function of(Client $client): Collection
    {
        return ClientAssignment::query()->with('group')->where('client_id', $client->id)->orderBy('id')->get();
    }

    /**
     * The person, by their ID, is no longer assigned to the client, as
     * unassignPerson() does; the details go into the unassigned change with
     * the client's (an access review's review_id, say), whose client_id they
     * never replace.
     *
     * @param  array<string, string|int|null>  $details
     * @return bool whether they were assigned
     */
    public function unassignPersonById(Client $client, string $userId, ?string $actorId, array $details = []): bool
    {
        return $this->db->transaction(function () use ($client, $userId, $actorId, $details) {
            Client::query()->lockedForUpdate($client->id)->get();
            $assignment = ClientAssignment::query()->firstWhere(['client_id' => $client->id, 'user_id' => $userId]);

            if ($assignment === null) {
                return false;
            }

            $assignment->delete();

            if ($assignment->ended_at === null) {
                $this->removals->afterRemoving($client, $userId);
            }

            $this->changed(AccessChanged::UNASSIGNED, $userId, $actorId, ['client_id' => $client->id] + $details);

            return true;
        });
    }

    private function changeAccess(Client $client, ClientAccess $access, ?string $actorId): void
    {
        if ($client->access === $access) {
            return;
        }

        $client->forceFill(['access' => $access])->save();
        $this->changed(AccessChanged::CLIENT_ACCESS_SET, null, $actorId, ['client_id' => $client->id, 'access' => $access->value]);
    }

    /**
     * Inside a transaction that has locked the client: the group is locked
     * shared after it, so a removal of a member or of the group under way
     * (Groups::withClientsLocked(), which locks the clients and then the
     * group) commits first, and the member it took out gets nothing here.
     * Unlocked, the assignment could commit after the removal read the
     * group's clients, and a sign in there before the removal commits would
     * be missed by it.
     */
    private function assignGroupTo(Client $client, Group $group, ?CarbonImmutable $expiresAt, ?string $actorId): void
    {
        Group::query()->whereKey($group->id)->sharedLock()->first();
        $this->assign($client, ['group_id' => $group->id], $expiresAt);
        $this->changed(AccessChanged::ASSIGNED, null, $actorId, ['client_id' => $client->id, 'group_id' => $group->id, 'group' => $group->name, 'expires_at' => $expiresAt?->toIso8601ZuluString()]);
    }

    private function unassignGroupFrom(ClientAssignment $assignment, Group $group, ?string $actorId): void
    {
        $assignment->delete();
        $this->changed(AccessChanged::UNASSIGNED, null, $actorId, ['client_id' => $assignment->client_id, 'group_id' => $group->id, 'group' => $group->name]);
    }

    /**
     * The client's row for the group or the person, made or, when it has
     * one, given the expiry and assigned again (ended_at cleared), with the
     * request it was approved on, or none: the row says who asked and who
     * approved only while an approval gave the access.
     *
     * @param  array{group_id: int}|array{user_id: string}  $assignee
     * @param  array{requested_by: string|null, approved_by: string|null}  $approval
     */
    private function assign(Client $client, array $assignee, ?CarbonImmutable $expiresAt, array $approval = ['requested_by' => null, 'approved_by' => null]): void
    {
        ClientAssignment::query()->upsert(
            [['client_id' => $client->id, 'group_id' => null, 'user_id' => null, ...$assignee, 'expires_at' => $expiresAt === null ? null : UtcDateTime::of($expiresAt), 'ended_at' => null, ...$approval]],
            ['client_id', array_key_first($assignee)],
            ['expires_at', 'ended_at', ...array_keys($approval)],
        );
    }

    /** @param  array<string, string|int|null>  $details */
    private function changed(string $change, ?string $userId, ?string $actorId, array $details): void
    {
        $this->events->dispatch(new AccessChanged($change, $userId, $actorId, $details));
    }
}
