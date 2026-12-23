<?php

namespace Lanyard\OAuth\Repositories;

use Lanyard\Clients\Clients;
use Lanyard\Clients\Resources;
use Lanyard\OAuth\Entities\ScopeEntity;
use Lanyard\Scopes;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * Lanyard's scopes for league: a client only ever gets those it is
 * registered for, and a resource's scopes (Resources::SCOPES) only on a
 * token bound to it, never on a client's own token. The authorize request
 * binds them (AuthorizeController).
 *
 * @internal
 */
final readonly class ScopeRepository implements ScopeRepositoryInterface
{
    public function __construct(private Scopes $scopes, private Clients $clients) {}

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return $identifier !== '' && $this->scopes->has($identifier) ? new ScopeEntity($identifier) : null;
    }

    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array
    {
        $client = $this->clients->find($clientEntity->getIdentifier());

        return array_values(array_filter(
            $scopes,
            fn (ScopeEntityInterface $scope) => $client?->hasScope($scope->getIdentifier()) === true
                && ! ($grantType === 'client_credentials' && isset(Resources::SCOPES[$scope->getIdentifier()])),
        ));
    }
}
