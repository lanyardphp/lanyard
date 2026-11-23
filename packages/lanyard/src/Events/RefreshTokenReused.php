<?php

namespace Lanyard\Events;

/**
 * A refresh token was used a second time, by its client or by whoever took
 * it from the client, and its chain was revoked (Refreshes). By ID only.
 */
final readonly class RefreshTokenReused
{
    public function __construct(
        public string $clientId,
        public string $userId,
        public string $chainId,
        public ?string $idpSessionId,
    ) {}
}
