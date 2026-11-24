<?php

namespace Lanyard\Connect;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Laravel's eloquent user provider with the password path closed for SSO
 * domains: every password check made through it (a guard's, or Fortify's
 * login, whose two-factor step checks it here and never through the guard)
 * refuses a user whose stored email is at a configured domain. Only a right
 * password is refused, so a wrong one still reads as wrong and the refusal
 * tells no more than the person knows. A subclass, not a wrapper, so code
 * that asks whether a guard's provider is an EloquentUserProvider (Lanyard's
 * own, as it forgets a deleted user and ends their sessions) still finds one.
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
}
