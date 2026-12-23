<?php

namespace Lanyard\Connect;

use Closure;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\PasswordBroker as PasswordBrokerContract;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The app's password broker with resets closed for SSO domains: a reset
 * link for an email at a configured domain is refused, and so is a reset
 * with a token sent before the domain was. First by the email typed, so the
 * refusal says nothing about whether anyone has it, then by the stored
 * email of the user it finds (MySQL's collations may find bob@company.com
 * for another domain's bob@compäny.com). No token is made and nothing is
 * sent. The rest is the app's broker's.
 *
 * @mixin PasswordBroker
 *
 * @internal
 */
final readonly class SsoDomainsPasswordBroker implements PasswordBrokerContract
{
    public function __construct(
        private PasswordBroker $broker,
        private SsoDomains $domains,
    ) {}

    /**
     * @param  array<string, mixed>  $credentials
     *
     * @throws ValidationException for an email at an SSO domain, as SsoDomains::assertMayUsePassword()
     */
    public function sendResetLink(#[SensitiveParameter] array $credentials, ?Closure $callback = null): mixed
    {
        $this->assertMayReset($credentials);

        return $this->broker->sendResetLink($credentials, $callback);
    }

    /**
     * @param  array<string, mixed>  $credentials
     *
     * @throws ValidationException for an email at an SSO domain, as SsoDomains::assertMayUsePassword()
     */
    public function reset(#[SensitiveParameter] array $credentials, Closure $callback): mixed
    {
        $this->assertMayReset($credentials);

        return $this->broker->reset($credentials, $callback);
    }

    /** @param  array<string, mixed>  $credentials */
    private function assertMayReset(#[SensitiveParameter] array $credentials): void
    {
        $typed = $credentials[$this->domains->emailColumn()] ?? null;
        $this->domains->assertMayUsePassword(is_string($typed) ? $typed : '');

        if ($user = $this->broker->getUser($credentials)) {
            $this->domains->assertMayUsePassword($user->getEmailForPasswordReset());
        }
    }

    /** @param  array<int, mixed>  $parameters */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->broker->{$method}(...$parameters);
    }
}
