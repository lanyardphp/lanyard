<?php

namespace Lanyard\Events;

/** A back-channel logout token was given up on: the client refused it, or every attempt failed. */
final readonly class LogoutFailed
{
    /** @param  string|null  $userId  whose session it was, while Lanyard still knows them (a force delete forgets) */
    public function __construct(
        public string $clientId,
        public string $idpSessionId,
        public ?string $securityEventId,
        public string $error,
        public ?string $userId = null,
    ) {}
}
