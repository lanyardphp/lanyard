<?php

namespace App\Lanyard;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Lanyard\Claims\AttributeClaims;
use Lanyard\Models\Client;

/**
 * Lanyard's claims from the user model, plus the standard profile claims
 * (OIDC Core 5.1) this app keeps as text in users.profile_claims: name and
 * updated_at have columns of their own.
 */
final class ProfileClaims extends AttributeClaims
{
    public const array STORED = ['family_name', 'given_name', 'middle_name', 'nickname', 'preferred_username', 'profile',
        'picture', 'website', 'gender', 'birthdate', 'zoneinfo', 'locale'];

    public function claims(Authenticatable $user, Client $client, array $scopes): array
    {
        $stored = $user instanceof User ? Arr::only($user->profile_claims ?? [], self::STORED) : [];

        return [
            ...parent::claims($user, $client, $scopes),
            ...array_filter($stored, fn (mixed $value) => is_string($value) && $value !== ''),
        ];
    }
}
