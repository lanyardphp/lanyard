<?php

namespace Lanyard\Agents;

use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Clients\Resources;
use Lanyard\Consent\Consents;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\OAuth\LiveToken;
use Lanyard\OAuth\Revocations;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * What acts for a person: the clients they
 * allowed (Lanyard\Consent\Consents) or that hold a live token of theirs
 * bound to an app's resource (an access token, or a refresh token, which
 * outlives it), so they can see each and take it back. A host lists them on
 * its own page (lanyard.agents_path); its revoke button posts to
 * lanyard.agents.revoke.
 */
final readonly class YourAgents
{
    /** @internal the container builds it */
    public function __construct(
        private DatabaseManager $db,
        private Tables $tables,
        private Consents $consents,
        private Resources $resources,
        private ClockInterface $clock,
        private Revocations $revocations,
        private SecurityEvents $events,
    ) {}

    /**
     * By name. A revoked client isn't listed: it gets nothing any more.
     *
     * @return list<YourAgent>
     */
    public function of(string $userId): array
    {
        $consents = $this->db->table($this->tables->name('consents'))->where('user_id', $userId)->get()->groupBy('client_id');
        $live = fn (Builder $tokens) => $tokens->where('user_id', $userId)->whereNotNull('resource')->tap(new LiveToken($this->clock->now()));
        $tokens = AccessToken::query()->where($live)->get()->toBase()->concat(RefreshToken::query()->where($live)->get())->groupBy('client_id');

        $clients = Client::query()->notRevoked()->whereIn('id', $consents->keys()->merge($tokens->keys())->unique())->orderBy('name')->get();
        $lastUsed = $this->db->table($this->tables->name('access_tokens'))
            ->where('user_id', $userId)
            ->whereIn('client_id', $clients->modelKeys())
            ->groupBy('client_id')
            ->selectRaw('client_id, max(created_at) as last_used_at')
            ->pluck('last_used_at', 'client_id');

        return array_values($clients->map(fn (Client $client) => $this->agent(
            $client,
            $consents->get($client->id, new Collection),
            $tokens->get($client->id, new Collection),
            $lastUsed->get($client->id),
        ))->all());
    }

    /**
     * Take back everything the person allowed the client, for every
     * resource, and every code and token of theirs it holds, chains whole
     * (Revocations::ofAgent()), and sign them out of it alone
     * (SecurityEvents::consentWithdrawn()): it is owed a logout token, and
     * its earlier ID tokens no longer sign them out without asking. A
     * client that isn't one of theirs is refused as an unknown one is, so
     * the answer says nothing about anyone else's agents.
     *
     * @throws ValidationException
     */
    public function withdraw(string $userId, string $clientId): void
    {
        $agent = array_find($this->of($userId), fn (YourAgent $agent) => $agent->clientId === $clientId)
            ?? throw ValidationException::withMessages(['client_id' => 'There is no agent of yours with that ID (client_id).']);

        $this->db->transaction(function () use ($userId, $agent) {
            $this->consents->withdraw($userId, $agent->clientId, $userId);
            $client = Client::query()->findOrFail($agent->clientId);
            $this->revocations->ofAgent($userId, $client);
            $this->events->consentWithdrawn($userId, $client);
        });
    }

    /**
     * @param  Collection<int, stdClass>  $consents  the person's rows at the client
     * @param  Collection<int, AccessToken|RefreshToken>  $tokens  their live resource-bound tokens there
     */
    private function agent(Client $client, Collection $consents, Collection $tokens, mixed $lastUsedAt): YourAgent
    {
        $apps = array_values($consents->pluck('resource')->merge($tokens->pluck('resource'))
            ->filter(fn (mixed $resource) => is_string($resource) && $resource !== '')
            ->unique()
            ->map(fn (string $resource) => $this->resources->owner($resource)->name ?? $resource)
            ->unique()
            ->sort()
            ->all());

        $scopes = array_values($consents->flatMap(fn (stdClass $consent) => Consents::decoded($consent->scopes ?? null))
            ->merge($tokens->flatMap(fn (AccessToken|RefreshToken $token) => $token->scopes))
            ->unique()
            ->all());

        $consentedAt = $consents->min('created_at');

        return new YourAgent(
            $client->id,
            $client->name,
            $client->metadataDocumentHost(),
            $apps,
            $scopes,
            is_string($consentedAt) ? CarbonImmutable::parse($consentedAt) : null,
            is_string($lastUsedAt) ? CarbonImmutable::parse($lastUsedAt) : null,
        );
    }
}
