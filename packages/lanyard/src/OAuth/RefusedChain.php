<?php

namespace Lanyard\OAuth;

use Lanyard\Models\RefreshToken;
use RuntimeException;

/**
 * A refresh refused in a way that revokes the token's chain. Thrown inside
 * the refresh's transaction, and caught once it has rolled back, so the
 * revocation is the one write that stays (Refreshes::refresh()).
 *
 * @internal
 */
final class RefusedChain extends RuntimeException
{
    private function __construct(public readonly RefreshToken $token, string $reason, public readonly bool $reused)
    {
        parent::__construct($reason);
    }

    public static function reused(RefreshToken $token): self
    {
        return new self($token, 'The refresh token was used already.', reused: true);
    }

    public static function sessionEnded(RefreshToken $token): self
    {
        return new self($token, 'The session this refresh token was issued in has ended.', reused: false);
    }

    public static function accessLost(RefreshToken $token): self
    {
        return new self($token, 'The user this refresh token was issued for may no longer use this client.', reused: false);
    }

    public static function resourceLost(RefreshToken $token): self
    {
        return new self($token, 'The user this refresh token was issued for may no longer use the client its resource belongs to.', reused: false);
    }

    public static function belowMinimum(RefreshToken $token): self
    {
        return new self($token, 'This client now needs a stronger sign in than the one this refresh token was issued for: the user has to sign in again.', reused: false);
    }
}
