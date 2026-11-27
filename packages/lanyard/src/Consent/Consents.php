<?php

namespace Lanyard\Consent;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Lanyard\Events\ConsentGiven;
use Lanyard\Events\ConsentWithdrawn;
use Lanyard\Models\Client;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;

/**
 * Who has to say yes before a client gets a code, and what each person said yes
 * to, per client and resource. A third party (registered --third-party, or
 * known by its metadata document) asks until the person has allowed every scope
 * it asks for; a first-party one never does, unless it asks to
 * (prompt=consent). A public client sending the code to a loopback address
 * always gets an interaction: anyone on the device can listen there and start
 * its flow (RFC 8252 section 8.6), so what was allowed before only decides what
 * the page shows as allowed.
 */
final readonly class Consents
{
    public function __construct(private DatabaseManager $db, private Tables $tables, private ClockInterface $clock, private Dispatcher $events) {}

    public static function isThirdParty(Client $client): bool
    {
        return ! $client->first_party || $client->metadataDocumentHost() !== null;
    }

    /** Whether the code goes to a public client on this device, which can't prove it is the client it names. */
    public static function mustInteract(Client $client, string $redirectUri): bool
    {
        return ! $client->confidential() && self::isLoopback($redirectUri);
    }

    /**
     * 127.0.0.0/8, [::1] and localhost, the names RFC 8252 7.3 and 8.3 give
     * a native app's loopback redirect, whatever the scheme.
     */
    public static function isLoopback(string $uri): bool
    {
        $host = strtolower((string) parse_url($uri, PHP_URL_HOST));

        return $host === '[::1]' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($host, '127.'));
    }

    /**
     * The scopes the person allowed the client, for the resource or for none.
     *
     * @return list<string>
     */
    public function remembered(string $userId, Client $client, ?string $resource): array
    {
        return self::decoded($this->of($userId, $client, $resource)->value('scopes'));
    }

    /**
     * Remember that the person allowed these scopes, beside those allowed
     * before, and say so (ConsentGiven). Two approvals at once both count:
     * the second waits for the first under the row's lock.
     *
     * @param  list<string>  $scopes
     */
    public function remember(string $userId, Client $client, ?string $resource, array $scopes): void
    {
        $now = $this->clock->now();

        $this->table()->insertOrIgnore([
            'user_id' => $userId,
            'client_id' => $client->id,
            'resource' => $resource ?? '',
            'scopes' => '[]',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->db->transaction(function () use ($userId, $client, $resource, $scopes, $now) {
            $allowed = self::decoded($this->of($userId, $client, $resource)->lockForUpdate()->value('scopes'));

            $this->of($userId, $client, $resource)->update([
                'scopes' => json_encode(array_values(array_unique([...$allowed, ...$scopes]))),
                'updated_at' => $now,
            ]);

            $this->events->dispatch(new ConsentGiven($userId, $client->id, $resource, $scopes));
        });
    }

    /**
     * Forget everything the person allowed the client, for every resource
     * (YourAgents::withdraw()), and say so (ConsentWithdrawn).
     *
     * @param  string|null  $actorId  who withdrew it: the person, someone else's ID, or null for an operator or the host's code
     */
    public function withdraw(string $userId, string $clientId, ?string $actorId = null): void
    {
        $this->table()->where(['user_id' => $userId, 'client_id' => $clientId])->delete();
        $this->events->dispatch(new ConsentWithdrawn($userId, $clientId, $actorId));
    }

    /**
     * Forget everything the person allowed any client, as withdraw() does
     * each: when they're offboarded.
     *
     * @param  string|null  $actorId  who withdrew it: a person's ID, or null for an operator or the host's code
     * @return int how many clients they had allowed something
     */
    public function withdrawAll(string $userId, ?string $actorId): int
    {
        $clientIds = $this->table()->where('user_id', $userId)->distinct()->orderBy('client_id')->pluck('client_id');

        foreach ($clientIds as $clientId) {
            $this->withdraw($userId, (string) $clientId, $actorId);
        }

        return $clientIds->count();
    }

    /**
     * How many people have allowed each client something, by client ID,
     * whatever the resources: for an admin's list of agents.
     *
     * @return array<string, int>
     */
    public function peopleAllowing(): array
    {
        return $this->table()->groupBy('client_id')->selectRaw('client_id, count(distinct user_id) as people')
            ->pluck('people', 'client_id')->map(fn (mixed $people) => (int) $people)->all();
    }

    /**
     * Forget everything anyone allowed any client for these resources, once
     * their client no longer owns them (Resources::set()).
     *
     * @param  list<string>  $resources
     */
    public function forgetResources(array $resources): void
    {
        $this->table()->whereIn('resource', $resources)->delete();
    }

    /** @return list<string> a row's scopes column, read */
    public static function decoded(mixed $scopes): array
    {
        return is_string($scopes) ? array_values(array_filter((array) json_decode($scopes, true), is_string(...))) : [];
    }

    private function of(string $userId, Client $client, ?string $resource): Builder
    {
        return $this->table()->where(['user_id' => $userId, 'client_id' => $client->id, 'resource' => $resource ?? '']);
    }

    private function table(): Builder
    {
        return $this->db->table($this->tables->name('consents'));
    }
}
