<?php

namespace Lanyard\Events;

/** A client confirmed a back-channel logout token. */
final readonly class LogoutDelivered
{
    /** @param  string|null  $userId  whose session it was, while Lanyard still knows them (a force delete forgets) */
    public function __construct(
        public string $clientId,
        public string $idpSessionId,
        public ?string $securityEventId,
        public ?string $userId = null,
    ) {}
}
