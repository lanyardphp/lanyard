<?php

namespace Lanyard\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Lanyard\Models\Client;

/**
 * Every claim value the host has for a person, as this client with these
 * granted scopes sees it. Lanyard keeps only the claims a scope lists
 * (UserClaims::BY_SCOPE) that the client's scopes and the claims request
 * allow, and drops empty values: a value under any other name, a protocol
 * claim's (sub, acr...) or one of the host's own, is never released.
 */
interface ClaimsResolver
{
    /**
     * @param  list<string>  $scopes
     * @return array<non-empty-string, mixed>
     */
    public function claims(Authenticatable $user, Client $client, array $scopes): array;
}
