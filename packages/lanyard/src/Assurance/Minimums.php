<?php

namespace Lanyard\Assurance;

use Illuminate\Contracts\Config\Repository;
use Lanyard\Access\Access;
use Lanyard\Models\Client;

/**
 * The minimum levels a person is held to at a client today, read here for
 * each sign in (AuthorizeController::requirement()) and each refresh
 * (Refreshes), so a refresh is held to what a sign in would be. An agent's
 * token for a resource is held to the resource's client's too (handoff 4,
 * assumed choice 39): it acts there.
 */
final readonly class Minimums
{
    /** The provider-wide minimum level: null, the weakest level the host declares. */
    public const string MINIMUM_ACR = 'lanyard.minimum_acr';

    public function __construct(private Access $access, private Repository $config) {}

    /**
     * Every minimum level this sign in is held to, by the setting that holds
     * it: the provider's, the client's, the resource's client's for a token
     * bound to its resource, and each of the person's live groups'.
     *
     * @return array<string, mixed>
     */
    public function of(Client $client, string $userId, ?Client $resourceOwner = null): array
    {
        $groups = collect($this->access->groupMinimums($userId))
            ->mapWithKeys(fn (string $acr, string $group) => ["group \"{$group}\"'s minimum level (lanyard:group update {$group} --min-acr)" => $acr]);

        return array_filter([
            self::MINIMUM_ACR => $this->config->get(self::MINIMUM_ACR),
            "the client's minimum level (lanyard:client-settings {$client->id} --min-acr)" => $client->min_acr,
            ...($resourceOwner === null ? [] : ["the resource's client's minimum level (lanyard:client-settings {$resourceOwner->id} --min-acr)" => $resourceOwner->min_acr]),
            ...$groups->all(),
        ], fn (mixed $acr) => $acr !== null);
    }
}
