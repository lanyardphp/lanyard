<?php

namespace Lanyard\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Every attempt at a back-channel logout delivery failed: the client never took its logout token.
 *
 * @internal
 */
final class OutOfAttempts extends RuntimeException
{
    public static function delivering(int $deliveryId, string $clientId, int $attempts, Throwable $lastFailure): self
    {
        return new self(
            "Back-channel logout delivery {$deliveryId} to client {$clientId} failed on all {$attempts} attempts, the last with: {$lastFailure->getMessage()} "
            ."Once the client's backchannel_logout_uri answers again, send it again with `php artisan lanyard:deliveries {$deliveryId} --retry`.",
            previous: $lastFailure,
        );
    }
}
