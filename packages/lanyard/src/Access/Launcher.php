<?php

namespace Lanyard\Access;

use Lanyard\Access\Models\AccessRequest;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Models\Client;
use Lanyard\Signing\Tokens;

/**
 * What a host shows a person as their apps:
 * the apps they may use now that can be opened from here, each linking to
 * its initiate login URI with this provider as iss (OIDC Core 4), and the
 * apps they may ask to use, with where their request stands. Who may use
 * what is Access's answer.
 */
final readonly class Launcher
{
    /** @internal the container builds it */
    public function __construct(private Access $access, private Tokens $tokens) {}

    /**
     * The apps the person may use now that have an initiate login URI still
     * on the origin of one of their redirect URIs, by name. The link carries
     * iss alone: a login_hint would put the person's address in a URL.
     *
     * @return list<LauncherApp>
     */
    public function appsFor(string $userId): array
    {
        return array_values($this->access->clientsUsableBy($userId)
            ->whereNotNull('initiate_login_uri')
            ->orderBy('name')
            ->get()
            ->filter(fn (Client $client) => ClientRegistrations::isOnTheOriginOfOneOf((string) $client->initiate_login_uri, $client->redirect_uris))
            ->map(fn (Client $client) => new LauncherApp($client->id, $client->name, $this->link((string) $client->initiate_login_uri)))
            ->all());
    }

    /**
     * The apps that take requests and that the person may not use now, by
     * name, each with the state of their latest request for it, null when
     * they haven't asked.
     *
     * @return list<RequestableApp>
     */
    public function requestableBy(string $userId): array
    {
        $clients = Client::query()
            ->notRevoked()
            ->where('requestable', true)
            ->whereNotIn('id', $this->access->clientsUsableBy($userId)->select('id'))
            ->orderBy('name')
            ->get();

        // Oldest first, so keyBy() keeps each app's latest.
        $latest = AccessRequest::query()->where('user_id', $userId)->whereIn('client_id', $clients->modelKeys())->orderBy('id')->get()->keyBy('client_id');

        return array_values($clients->map(fn (Client $client) => new RequestableApp($client->id, $client->name, $latest->get($client->id)?->state))->all());
    }

    /** Read for an app to link to only, so a page with none never needs the issuer. */
    private function link(string $initiateLoginUri): string
    {
        return $initiateLoginUri.(str_contains($initiateLoginUri, '?') ? '&' : '?').http_build_query(['iss' => $this->tokens->issuer()]);
    }
}
