<?php

namespace Lanyard\Connect;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Validation\Factory as Validation;
use Illuminate\Validation\ValidationException;
use Normalizer;

/**
 * SSO required per email domain (lanyard-connect.domains, domain =>
 * provider): people at such a domain sign in through its provider only,
 * which keeps that provider's policy (access, levels, logout) in force for
 * them. A domain matches in every spelling of it (normalised()), and
 * only itself: list subdomains too.
 */
final readonly class SsoDomains
{
    public function __construct(
        private Repository $config,
        private Validation $validation,
    ) {}

    /** The name of the provider this email has to sign in through; null when its domain may use the app's own login. */
    public function providerFor(string $email): ?string
    {
        $domain = self::domainOf($email);

        foreach ((array) $this->config->get('lanyard-connect.domains', []) as $configured => $provider) {
            if (self::normalised((string) $configured) === $domain) {
                return $provider;
            }
        }

        return null;
    }

    /** The name of the provider this user has to sign in through, by the email the app stores; null when they may use the app's own login. */
    public function providerOf(Authenticatable $user): ?string
    {
        return $this->providerFor($this->emailOf($user) ?? '');
    }

    /** The email's domain, normalised; empty for text that isn't an email address. */
    public static function domainOf(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false ? '' : self::normalised(substr($email, $at + 1));
    }

    /**
     * A domain as mail reaches it: NFKC, then IDNA UTS #46 to ASCII
     * (nontransitional, as browsers and IDNA2008), lower case, without the
     * root's trailing dot. A look-alike stays another domain; a spelling
     * IDNA refuses is kept as it is and matches no valid domain.
     */
    private static function normalised(string $domain): string
    {
        $domain = (string) Normalizer::normalize(trim($domain), Normalizer::FORM_KC);
        $ascii = $domain === '' ? false : idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46);

        return rtrim(strtolower($ascii === false ? $domain : $ascii), '.');
    }

    /**
     * Only a domain's own provider vouches for its people: a sign in whose
     * email is at a domain of another provider is refused, and one started
     * for a domain (email first) has to come back with an email the
     * provider verified at that domain.
     *
     * @param  array<string, mixed>  $claims  the sign in's
     *
     * @throws InvalidToken
     */
    public function assertProviderVouches(Provider $provider, array $claims, ?string $domain): void
    {
        $email = is_string($claims['email'] ?? null) ? $claims['email'] : '';
        $this->assertOwnProvider($provider, $email);

        if ($domain !== null && (self::domainOf($email) !== $domain || ($claims['email_verified'] ?? null) !== true)) {
            throw new InvalidToken("The identity provider did not confirm an email address at {$domain}.");
        }
    }

    /**
     * The same for the user a sign in or link resolves to, by the email the
     * app stores: whatever the token says, someone at a domain signs in
     * through its provider only.
     *
     * @throws InvalidToken
     */
    public function assertProviderSignsIn(Provider $provider, Authenticatable $user): void
    {
        $this->assertOwnProvider($provider, $this->emailOf($user) ?? '');
    }

    /** @throws InvalidToken when the email's domain is another provider's */
    private function assertOwnProvider(Provider $provider, string $email): void
    {
        $required = $this->providerFor($email);

        if ($required !== null && $required !== $provider->name) {
            throw new InvalidToken(self::domainOf($email).' accounts sign in through their own identity provider.');
        }
    }

    /**
     * The password path is closed for a user whose email is at an SSO
     * domain. The connector runs this on every password check made through
     * Laravel's eloquent and database user providers
     * (SsoDomainsEloquentUserProvider, SsoDomainsDatabaseUserProvider:
     * Auth::attempt(), validate(), once(), Fortify's login) and its guards
     * (the Validated event), and on every reset through Laravel's password
     * brokers (SsoDomainsPasswordBroker); a login that checks the password
     * itself, such as one in Fortify::authenticateUsing(), calls it with the
     * user it found, and registration with the email it was given.
     *
     * @param  Authenticatable|string  $user  a user, or an email address
     *
     * @throws ValidationException on the email column, as a login form names it
     */
    public function assertMayUsePassword(Authenticatable|string $user): void
    {
        $email = is_string($user) ? $user : $this->emailOf($user);

        if ($email === null || $this->providerFor($email) === null) {
            return;
        }

        $validator = $this->validation->make([], []);
        $validator->errors()->add($this->emailColumn(), self::domainOf($email).' accounts sign in with single sign-on.');

        throw new ValidationException($validator);
    }

    private function emailOf(Authenticatable $user): ?string
    {
        $email = data_get($user, $this->emailColumn());

        return is_string($email) ? $email : null;
    }

    /** The users' email column (users.email_column), which also names the email in credentials and forms. */
    public function emailColumn(): string
    {
        return (string) $this->config->get('lanyard-connect.users.email_column', 'email');
    }
}
