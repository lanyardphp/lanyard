<?php

namespace Lanyard\OAuth\Entities;

use Lanyard\Models\Client;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/** @internal */
final class ClientEntity implements ClientEntityInterface
{
    use ClientTrait, EntityTrait;

    /** @var list<string> */
    private array $grantTypes;

    public function __construct(Client $client)
    {
        $this->setIdentifier($client->id);
        $this->name = $client->name;
        $this->redirectUri = $client->redirect_uris;
        $this->isConfidential = $client->confidential();
        $this->grantTypes = $client->grant_types;
    }

    /** League asks before any grant is used. */
    public function supportsGrantType(string $grantType): bool
    {
        return in_array($grantType, $this->grantTypes, true);
    }
}
