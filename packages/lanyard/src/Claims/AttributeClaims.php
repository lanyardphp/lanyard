<?php

namespace Lanyard\Claims;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Lanyard\Contracts\ClaimsResolver;
use Lanyard\Models\Client;

/**
 * The claims a Laravel user model has without any help: its email, name and
 * updated_at attributes, and whether the address is verified when it
 * implements MustVerifyEmail. Extend it for more of the claims a scope
 * lists (UserClaims::BY_SCOPE): only those are ever released.
 */
class AttributeClaims implements ClaimsResolver
{
    public function claims(Authenticatable $user, Client $client, array $scopes): array
    {
        $updatedAt = data_get($user, 'updated_at');

        return [
            'email' => data_get($user, 'email'),
            'email_verified' => $user instanceof MustVerifyEmail ? $user->hasVerifiedEmail() : null,
            'name' => data_get($user, 'name'),
            'updated_at' => $updatedAt instanceof DateTimeInterface ? $updatedAt->getTimestamp() : null,
        ];
    }
}
