<?php

namespace Lanyard\OAuth\Repositories;

use Illuminate\Http\Request;
use Lanyard\Clients\Clients;
use Lanyard\OAuth\Entities\ClientEntity;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use SensitiveParameter;

/**
 * Clients for league, and their authentication at the token endpoint, which
 * tells that endpoint's rate limits which client the request authenticated
 * as (ThrottleTokenRequests): the secret is checked once.
 */
final readonly class ClientRepository implements ClientRepositoryInterface
{
    /** The request attribute holding the ID of the client that authenticated. */
    public const string AUTHENTICATED = 'lanyard.authenticated_client';

    public function __construct(private Clients $clients, private Request $request) {}

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $client = $this->clients->find($clientIdentifier);

        return $client === null ? null : new ClientEntity($client);
    }

    public function validateClient(string $clientIdentifier, #[SensitiveParameter] ?string $clientSecret, ?string $grantType): bool
    {
        $client = $this->clients->find($clientIdentifier);

        if ($client === null || $clientSecret === null || $clientSecret === '' || ($grantType !== null && ! $client->handlesGrant($grantType)) || ! $this->clients->authenticates($client, $clientSecret)) {
            return false;
        }

        $this->request->attributes->set(self::AUTHENTICATED, $clientIdentifier);

        return true;
    }
}
