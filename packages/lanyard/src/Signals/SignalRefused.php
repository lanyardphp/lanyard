<?php

namespace Lanyard\Signals;

use RuntimeException;

/**
 * A pushed SET the IdP won't take: its RFC 8935 (2.4) error code, and why
 * in words its sender can act on. With $retryAfter, refused only for now
 * (a 503 with Retry-After, as connect's receiver answers), so its sender
 * sends it again.
 *
 * @internal
 */
final class SignalRefused extends RuntimeException
{
    public function __construct(public readonly string $err, string $description, public readonly ?int $retryAfter = null)
    {
        parent::__construct($description);
    }
}
