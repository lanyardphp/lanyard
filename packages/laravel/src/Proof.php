<?php

namespace Lanyard\Laravel;

/**
 * Something the person proved, as Keyring's rules need it to judge a level:
 * its method as an amr value (RFC 8176), its categories, and whether it was
 * a phishing-resistant key that can't leave its device and that its maker
 * vouched for (attested). Proofs records when it was made.
 */
final readonly class Proof
{
    /** @param  list<Category>  $categories  none for a step that isn't an authentication factor, such as a code sent by email */
    public function __construct(
        public string $method,
        public array $categories,
        public bool $phishingResistant = false,
        public bool $deviceBound = false,
        public bool $attested = false,
    ) {}

    public static function password(): self
    {
        return new self('pwd', [Category::Knowledge]);
    }

    /** A code from an authenticator app (TOTP), or a recovery code, as Keyring counts one. */
    public static function oneTimeCode(): self
    {
        return new self('otp', [Category::Possession]);
    }

    /**
     * Whoever can read the mailbox, which a password to it is enough for:
     * NIST doesn't take it as an authenticator, so it counts toward no level.
     */
    public static function emailedCode(): self
    {
        return new self('otp', []);
    }

    /**
     * A passkey or security key (WebAuthn). With the person verified on it
     * (a PIN, a fingerprint), it's two factors at once. Device bound is the
     * key's own report that it can't be synced (hwk; swk otherwise), and
     * attested that its maker vouched for it when it was added, which AAL3
     * needs.
     */
    public static function passkey(bool $deviceBound, bool $attested = false, bool $userVerified = true): self
    {
        return new self(
            method: $deviceBound ? 'hwk' : 'swk',
            categories: $userVerified ? [Category::Possession, Category::Inherence] : [Category::Possession],
            phishingResistant: true,
            deviceBound: $deviceBound,
            attested: $attested,
        );
    }

    public function isFactor(): bool
    {
        return $this->categories !== [];
    }

    public function isAttestedKey(): bool
    {
        return $this->phishingResistant && $this->deviceBound && $this->attested;
    }

    public function has(Category $category): bool
    {
        return in_array($category, $this->categories, true);
    }
}
