<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use SensitiveParameter;

/** A host's user provider that isn't Eloquent's or the database's: it finds people by ID its own way, and nothing else. */
final readonly class LookupProvider implements UserProvider
{
    /** @param  Closure(mixed): ?Authenticatable  $find */
    public function __construct(private Closure $find) {}

    public function retrieveById($identifier): ?Authenticatable
    {
        return ($this->find)($identifier);
    }

    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?Authenticatable
    {
        return null;
    }

    public function updateRememberToken(Authenticatable $user, #[SensitiveParameter] $token): void {}

    /** @param  array<string, mixed>  $credentials */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        return null;
    }

    /** @param  array<string, mixed>  $credentials */
    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        return false;
    }

    /** @param  array<string, mixed>  $credentials */
    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void {}
}
