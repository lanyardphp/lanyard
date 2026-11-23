<?php

namespace Lanyard\Access;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Models\ClientAssignment;
use Lanyard\Access\Models\ClientClaimGroup;
use Lanyard\Access\Models\Group;
use Lanyard\Access\Models\GroupMember;
use Lanyard\Models\Client;
use Psr\Clock\ClockInterface;

/**
 * The groups a client's groups claim names (handoff 3, assumed choice 15):
 * those of the person's live groups the client may see, which are the
 * groups named for it (lanyard:client-settings --claim-groups), held by ID,
 * or, when it names none, the groups assigned to it now. Whether it names
 * groups is the client's own setting (claim_groups_named), not its rows, so
 * deleting the last group it names leaves it seeing none, never the groups
 * an operator kept from it.
 */
final readonly class ClaimGroups
{
    public function __construct(private DatabaseManager $db, private Groups $groups, private Dispatcher $events, private ClockInterface $clock) {}

    /**
     * The names of the person's live groups the client may see, for its
     * groups claim.
     *
     * @return list<string>
     */
    public function claimFor(string $userId, Client $client): array
    {
        $live = new Live($this->clock->now());
        $visible = $client->claim_groups_named
            ? $this->named($client)
            : ClientAssignment::query()->where('client_id', $client->id)->tap($live);

        return array_values(Group::query()
            ->whereIn('id', $visible->select('group_id'))
            ->whereIn('id', GroupMember::query()->where('user_id', $userId)->tap($live)->select('group_id'))
            ->orderBy('name')
            ->pluck('name')
            ->all());
    }

    /**
     * Name exactly these groups as the ones the client's groups claim may
     * list; none, and it lists those assigned to it.
     *
     * @param  list<string>  $groups  by name
     *
     * @throws ValidationException naming each name no group has, before anything changes
     */
    public function set(Client $client, array $groups, ?string $actorId): void
    {
        $wanted = $this->groups->allNamed(array_values(array_unique($groups)), 'claim_groups');

        $this->db->transaction(function () use ($client, $wanted, $actorId) {
            $client->forceFill(['claim_groups_named' => $wanted->isNotEmpty()])->save();
            $named = $this->of($client)->keyBy('id');
            $dropped = $named->diffKeys($wanted);

            foreach ($wanted->diffKeys($named) as $group) {
                ClientClaimGroup::query()->forceCreate(['client_id' => $client->id, 'group_id' => $group->id]);
                $this->changed(AccessChanged::CLAIM_GROUP_ADDED, $client, $group, $actorId);
            }

            $this->named($client)->whereIn('group_id', $dropped->keys())->delete();

            foreach ($dropped as $group) {
                $this->changed(AccessChanged::CLAIM_GROUP_REMOVED, $client, $group, $actorId);
            }
        });
    }

    /** @return Collection<int, Group> the groups named for the client's groups claim, by name; none when it names none */
    public function of(Client $client): Collection
    {
        return Group::query()->whereIn('id', $this->named($client)->select('group_id'))->orderBy('name')->get();
    }

    /** @return Builder<ClientClaimGroup> */
    private function named(Client $client): Builder
    {
        return ClientClaimGroup::query()->where('client_id', $client->id);
    }

    private function changed(string $change, Client $client, Group $group, ?string $actorId): void
    {
        $this->events->dispatch(new AccessChanged($change, null, $actorId, ['client_id' => $client->id, 'group_id' => $group->id, 'group' => $group->name]));
    }
}
