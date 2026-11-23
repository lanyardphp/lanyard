<?php

namespace Lanyard\Connect;

/**
 * How strictly a provider's tokens are read. Standard takes any OpenID
 * provider, lenient where the specs allow; Lanyard takes a Lanyard IdP,
 * strictly, with its assurance levels and its directory. Signing algorithms
 * are never lenient: both accept RS256 only.
 */
enum Profile: string
{
    case Standard = 'standard';
    case Lanyard = 'lanyard';

    /** Lanyard always sends sid, and back-channel logout finds sessions by it. */
    public function requiresSid(): bool
    {
        return $this === self::Lanyard;
    }

    /** Back-Channel Logout 1.0 2.4 recommends typ logout+jwt; Lanyard always sends it. */
    public function requiresTypedLogoutTokens(): bool
    {
        return $this === self::Lanyard;
    }

    public function hasDirectory(): bool
    {
        return $this === self::Lanyard;
    }

    /** @return array<string, string>|null the acr values kept when the provider maps none; null keeps every value */
    public function acrValues(): ?array
    {
        return $this === self::Lanyard ? ['aal1' => 'aal1', 'aal2' => 'aal2', 'aal3' => 'aal3'] : null;
    }
}
