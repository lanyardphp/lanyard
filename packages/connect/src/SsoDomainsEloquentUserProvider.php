<?php

namespace Lanyard\Connect;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Laravel's eloquent user provider with the password path closed for SSO
 * domains, for every password check made through it (a guard's, or
 * Fortify's login, whose two-factor step checks it here and never through
 * the guard). A login typed with an email at a configured domain is refused
 * before anyone is looked up, so the right password, a wrong one and an
 * address nobody has read the same. A user whose stored email is at such a
 * domain is refused once the password is right (a typed address MySQL's
 * collations fold onto theirs), so a wrong one still reads as wrong. A
 * subclass, not a wrapper, so code that asks whether a guard's provider is
 * an EloquentUserProvider (Lanyard's own, as it forgets a deleted user and
 * ends their sessions) still finds one.
 *
 * @internal
 */
final class SsoDomainsEloquentUserProvider extends EloquentUserProvider
{
    public function __construct(Hasher $hasher, string $model, private readonly SsoDomains $domains)
    {
        parent::__construct($hasher, $model);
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
