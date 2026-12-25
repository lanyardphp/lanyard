<?php

namespace Lanyard\Access;

use DateTimeInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Support\UtcDateTime;

/**
 * Who is in which group, until when. People are named by what they sign
 * in with; each change takes who made it (a person's ID, or null for an
 * operator or the host's code) and checks no role.
 */
final readonly class Members
{
    /** @internal the container builds it */
    public function __construct(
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
            [['group_id' => $group->id, 'user_id' => $userId, 'expires_at' => $expiresAt === null ? null : UtcDateTime::of($expiresAt), 'ended_at' => null, 'added_by' => $actorId]],
            ['group_id', 'user_id'],
            ['expires_at', 'ended_at', 'added_by'],
        );

        $this->changed(AccessChanged::MEMBER_ADDED, $group, $userId, $actorId, ['expires_at' => $expiresAt?->toIso8601ZuluString()]);
    }

    /**
     * Give the person's membership a new expiry, or none: an extension, say.
     * Who added them stays. Only a membership the sweep hasn't ended
     * changes; one it ended comes back through add(), as a renewal.
     *
     * @return bool whether they had a membership to change
     *
     * @throws ValidationException
     */
    public function setExpiry(string $group, string $login, DateTimeInterface|string|null $expires, ?string $actorId): bool
    {
        $group = $this->groups->named($group);
        $userId = $this->logins->userIdOf($login);
        $expiresAt = $this->expiries->parse($expires);

        $changed = GroupMember::query()->where(['group_id' => $group->id, 'user_id' => $userId])->tap(new NotEnded)
            ->update(['expires_at' => $expiresAt === null ? null : UtcDateTime::of($expiresAt)]);

        if ($changed === 0) {
            return false;
        }

        $this->changed(AccessChanged::MEMBER_EXPIRY_SET, $group, $userId, $actorId, ['expires_at' => $expiresAt?->toIso8601ZuluString()]);

        return true;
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
        return $this->removeById($this->groups->named($group), $this->logins->userIdOf($login), $actorId);
    }

    /**
     * Take the person, by their ID, out of every group they're in, an ended
     * membership too, as remove() does each: when they're offboarded.
     *
     * @return int how many groups they were in
     */
    public function removeEverywhere(string $userId, ?string $actorId): int
    {
        $groups = Group::query()->whereIn('id', GroupMember::query()->where('user_id', $userId)->select('group_id'))->orderBy('id')->get();

        return count(array_filter($groups->all(), fn (Group $group) => $this->removeById($group, $userId, $actorId)));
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

    /**
     * The person, by their ID, leaves the group, as remove() does; the
     * details go into the member_removed change with the group's (an access
     * review's review_id, say), whose group_id and group they never replace.
     *
     * @param  array<string, string|int|null>  $details
     * @return bool whether they were in it
     */
    public function removeById(Group $group, string $userId, ?string $actorId, array $details = []): bool
    {
        return $this->groups->withClientsLocked($group, function (Collection $clients) use ($group, $userId, $actorId, $details) {
            $membership = GroupMember::query()->firstWhere(['group_id' => $group->id, 'user_id' => $userId]);

            if ($membership === null) {
                return false;
            }

            $membership->delete();

            if ($membership->ended_at === null) {
                foreach ($clients as $client) {
                    $this->removals->afterRemoving($client, $userId);
                }
            }

            $this->changed(AccessChanged::MEMBER_REMOVED, $group, $userId, $actorId, $details);

            return true;
        });
    }

    /** @param  array<string, string|int|null>  $details */
    private function changed(string $change, Group $group, string $userId, ?string $actorId, array $details = []): void
    {
        $this->events->dispatch(new AccessChanged($change, $userId, $actorId, ['group_id' => $group->id, 'group' => $group->name] + $details));
    }
}
