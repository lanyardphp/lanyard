<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The app's user provider with the password path closed for SSO domains,
 * for every password check made through it (a guard's, or Fortify's login,
 * whose two-factor step checks it here and never through the guard). A
 * login typed with an email at a configured domain is refused before anyone
 * is looked up, so the right password, a wrong one and an address nobody
 * has read the same. A user whose stored email is at such a domain is
 * refused once the password is right (a typed address MySQL's collations
 * fold onto theirs), so a wrong one still reads as wrong. The rest is the
 * app's provider's, its own methods (getModel()) included.
 *
 * @mixin UserProvider
 */
final readonly class SsoDomainsUserProvider implements UserProvider
{
    public function __construct(
        private UserProvider $provider,
        private SsoDomains $domains,
    ) {}

    /**
     * @param  array<string, mixed>  $credentials
     *
     * @throws ValidationException for a user at an SSO domain, as SsoDomains::assertMayUsePassword()
     */
    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        if (! $this->provider->validateCredentials($user, $credentials)) {
            return false;
        }

        $this->domains->assertMayUsePassword($user);

        return true;
    }

    public function retrieveById($identifier): ?Authenticatable
    {
        return $this->provider->retrieveById($identifier);
    }

    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?Authenticatable
    {
        return $this->provider->retrieveByToken($identifier, $token);
    }

    public function updateRememberToken(Authenticatable $user, #[SensitiveParameter] $token): void
    {
        $this->provider->updateRememberToken($user, $token);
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

        return $this->provider->retrieveByCredentials($credentials);
    }

    /** @param  array<string, mixed>  $credentials */
    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        $this->provider->rehashPasswordIfRequired($user, $credentials, $force);
    }

    /** @param  array<int, mixed>  $parameters */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->provider->{$method}(...$parameters);
    }
}
