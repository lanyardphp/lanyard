<?php

namespace Lanyard\Connect;

use Illuminate\Auth\DatabaseUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Laravel's database user provider with the password path closed for SSO
 * domains, as SsoDomainsEloquentUserProvider is the eloquent one's: a
 * subclass, so code that asks whether a guard's provider is a
 * DatabaseUserProvider still finds one.
 *
 * @internal
 */
final class SsoDomainsDatabaseUserProvider extends DatabaseUserProvider
{
    public function __construct(ConnectionInterface $connection, Hasher $hasher, string $table, private readonly SsoDomains $domains)
    {
        parent::__construct($connection, $hasher, $table);
    }

    /**
     * @param  array<string, mixed>  $credentials
     *
     * @throws ValidationException for a user at an SSO domain, as SsoDomains::assertMayUsePassword()
     */
    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        if (! parent::validateCredentials($user, $credentials)) {
            return false;
        }

        $this->domains->assertMayUsePassword($user);

        return true;
    }

    /**
     * @param  array<string, mixed>  $credentials  a login's hold a password
     *
     * @throws ValidationException for a login with an email at an SSO domain, as SsoDomains::assertMayUsePassword()
     */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        $typed = $credentials[$this->domains->emailColumn()] ?? null;

        if (array_key_exists('password', $credentials) && is_string($typed)) {
            $this->domains->assertMayUsePassword($typed);
        }

        return parent::retrieveByCredentials($credentials);
    }
}
