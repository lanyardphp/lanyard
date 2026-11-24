<?php

namespace Lanyard\Access;

use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;

/**
 * Who is in which group, until when. People are named by what they sign
 * in with; each change takes who made it (a person's ID, or null for an
 * operator or the host's code) and checks no role.
 */
final readonly class Members
{
    public function __construct(
        private DatabaseManager $db,
        private Groups $groups,
        private Removals $removals,
        private Logins $logins,
        private Expiries $expiries,
        private Dispatcher $events,
    ) {}

    /**
     * Put the person in the group, until the expiry when one is given (any
     * time Expiries reads). Someone already in it, an expired member say,
     * gets the new expiry and who added them, and is in it again.
     *
     * @throws ValidationException
     */
    public function add(string $group, string $login, DateTimeInterface|string|null $expires, ?string $actorId): void
    {
        $group = $this->groups->named($group);
        $userId = $this->logins->userIdOf($login);
        $expiresAt = $this->expiries->parse($expires);

        GroupMember::query()->upsert(
            [['group_id' => $group->id, 'user_id' => $userId, 'expires_at' => $expiresAt, 'ended_at' => null, 'added_by' => $actorId]],
            ['group_id', 'user_id'],
            ['expires_at', 'ended_at', 'added_by'],
        );

        $this->changed(AccessChanged::MEMBER_ADDED, $group, $userId, $actorId, ['expires_at' => $expiresAt?->toIso8601ZuluString()]);
    }

    /**
     * The person leaves the group, and is signed out of each client it gave
     * them that they can't use another way, unless the sweep ended the
     * membership and signed them out then.
     *
     * @return bool whether they were in it
     *
     * @throws ValidationException
     */
    public function remove(string $group, string $login, ?string $actorId): bool
    {
        $group = $this->groups->named($group);
        $userId = $this->logins->userIdOf($login);

        // Read before the transaction, so the clients are locked before
        // anything is read in it (Removals::lockFirst()); read again once
        // they are.
        $clients = $this->groups->clientsOf($group);

        return $this->db->transaction(function () use ($group, $userId, $actorId, $clients) {
            $this->removals->lockFirst(...$clients);
            $membership = GroupMember::query()->firstWhere(['group_id' => $group->id, 'user_id' => $userId]);

            if ($membership === null) {
                return false;
            }

            $membership->delete();

            if ($membership->ended_at === null) {
                foreach ($this->groups->clientsOf($group) as $client) {
                    $this->removals->afterRemoving($client, $userId);
                }
            }

            $this->changed(AccessChanged::MEMBER_REMOVED, $group, $userId, $actorId);

            return true;
        });
    }

    /**
     * The group's members, expired ones too, in the order they were first
     * added.
     *
     * @return Collection<int, GroupMember>
     *
     * @throws ValidationException
     */
    public function of(string $group): Collection
    {
        return GroupMember::query()->where('group_id', $this->groups->named($group)->id)->orderBy('id')->get();
    }

    /** @param  array<string, string|null>  $details */
    private function changed(string $change, Group $group, string $userId, ?string $actorId, array $details = []): void
    {
        $this->events->dispatch(new AccessChanged($change, $userId, $actorId, ['group_id' => $group->id, 'group' => $group->name, ...$details]));
    }
}
