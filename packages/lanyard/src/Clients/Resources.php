<?php

namespace Lanyard\Clients;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Lanyard\Consent\Consents;
use Lanyard\Models\Client;
use Lanyard\OAuth\Revocations;
use Lanyard\Tables;

/**
 * The protected resources (RFC 8707) clients own, each named by its URI: an
 * agent asks for a token bound to one (resource), good only there, and only
 * the client that owns it gets to know who the token is for. Matched
 * exactly; each is one client's.
 */
final readonly class Resources
{
    /**
     * The scopes every resource defines, by what each lets an agent do: v1
     * has laravel/mcp's one. A client asks
     * for one only with a resource, and only when it's registered for it
     * (lanyard:client --scope).
     */
    public const array SCOPES = ['mcp:use' => 'Let an AI agent use an app for you'];

    public function __construct(private DatabaseManager $db, private Tables $tables, private ClientRegistrations $registrations, private Revocations $revocations, private Consents $consents) {}

    /** The client that owns the resource, unless it's revoked. */
    public function owner(string $resource): ?Client
    {
        $row = $this->table()->where('resource', $resource)->first();

        // MySQL compares case-insensitively and ignores trailing spaces.
        if ($row === null || $row->resource !== $resource) {
            return null;
        }

        return Client::query()->notRevoked()->whereKey($row->client_id)->first();
    }

    /**
     * The client that owns the resource, unless it's revoked, read with a
     * shared lock inside the caller's transaction: a removal of access to
     * it (Removals) locks it for update, so a refresh of a token for its
     * resource (Refreshes) either waits for the removal, or commits first
     * and the removal revokes what it gave. Found with a plain read first:
     * on MySQL's repeatable read the refresh's snapshot is older than the
     * lock, but it then reads its token locked, and the removal revoked it.
     * A shared lock on the resource's row instead would deadlock with set(),
     * which locks the client and then rewrites the rows. A redemption finds
     * the owner before its transaction and locks both clients at once
     * (ownedBy()).
     */
    public function lockedOwner(string $resource): ?Client
    {
        $owner = $this->owner($resource);

        return $owner === null ? null : Client::query()->notRevoked()->whereKey($owner->id)->sharedLock()->first();
    }

    /**
     * The client, when it still owns the resource: for a caller that found
     * the owner before its transaction and has locked it since
     * (Redemptions), so the transaction reads nothing before the lock.
     */
    public function ownedBy(string $resource, ?Client $client): ?Client
    {
        return $client !== null && $this->owner($resource)?->id === $client->id ? $client : null;
    }

    /** @return list<string> the client's resources */
    public function of(Client $client): array
    {
        return array_values(array_filter($this->table()->where('client_id', $client->id)->orderBy('resource')->pluck('resource')->all(), is_string(...)));
    }

    /**
     * Replace the client's resources; none leaves it none. A public client
     * owns none: only a confidential one can prove who it is when it asks
     * who a token is for (introspection). A resource it no longer owns takes
     * the codes and tokens bound to it (Revocations::ofResources()) and what
     * people allowed agents there (Consents), so giving the URI to a client
     * again, this one or another, revives none of them. The client is
     * locked first, as a removal locks it: a refresh for its resource under
     * way (lockedOwner()) commits before anything is revoked.
     *
     * @param  list<string>  $resources  https URIs without a fragment, each no other client's
     *
     * @throws ValidationException
     */
    public function set(Client $client, array $resources): void
    {
        $resources = array_values(array_unique($resources));
        $this->registrations->checkResources($resources);

        if ($resources !== [] && ! $client->confidential()) {
            throw ValidationException::withMessages(['resources' => 'A public client can\'t own a resource (resources): only a confidential client can ask who a token is for.']);
        }

        $taken = $this->table()->whereIn('resource', $resources)->where('client_id', '!=', $client->id)->value('resource');

        if ($taken !== null) {
            throw ValidationException::withMessages(['resources' => "{$taken} is another client's resource (resources)."]);
        }

        $this->db->transaction(function () use ($client, $resources) {
            Client::query()->whereKey($client->id)->lockForUpdate()->first();
            $dropped = array_values(array_diff($this->of($client), $resources));

            $this->table()->where('client_id', $client->id)->delete();
            $this->table()->insert(array_map(fn (string $resource) => ['client_id' => $client->id, 'resource' => $resource], $resources));
            $this->revocations->ofResources($dropped);
            $this->consents->forgetResources($dropped);
        });
    }

    /**
     * Every resource parameter of the query string, or of the form body,
     * repeats included: PHP's parsing keeps only the last of a repeated
     * name. A body not read raw here (JSON, multipart, a test's request
     * built without one) is read as parsed.
     *
     * ponytail: a repeated resource in a multipart body counts once; still
     * exactly one resource is bound. Parse multipart raw if that matters.
     *
     * @return list<string>
     */
    public static function requested(Request $request, bool $inBody = false): array
    {
        $encoded = $inBody ? $request->getContent() : (string) $request->server->get('QUERY_STRING');
        $values = [];

        foreach (explode('&', $encoded) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];

            if (preg_match('/^resource(\[|$)/', urldecode($name)) === 1) {
                $values[] = urldecode($value);
            }
        }

        if ($values !== []) {
            return $values;
        }

        $parsed = ($inBody ? $request->request : $request->query)->all()['resource'] ?? [];

        return array_values(array_filter(Arr::wrap($parsed), is_string(...)));
    }

    private function table(): Builder
    {
        return $this->db->table($this->tables->name('client_resources'));
    }
}
