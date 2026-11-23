<?php

namespace Lanyard\Events;

/**
 * A security event token from a registered sender was accepted
 * (Lanyard\Signals\ReceivedSignals), once per jti. By ID only: the sender's
 * issuer, its client for an app sender, the event type and the person it
 * named. That person is null when the type signs nobody out or the subject
 * names nobody Lanyard knows; when it isn't, they were signed out
 * everywhere. Dispatched inside the transaction that stores the jti, so a
 * listener that fails takes the effect back with it and the sender sends
 * again.
 */
final readonly class SignalReceived
{
    public function __construct(
        public string $issuer,
        public ?string $clientId,
        public string $eventType,
        public string $jti,
        public ?string $userId,
    ) {}
}
