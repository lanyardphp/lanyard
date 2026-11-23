<?php

namespace Lanyard\Directory\Events;

/**
 * A client called the directory: which client, what it did ("lookup",
 * "invite"), what about, and the person it was about when it was one
 * person with an account, for a host's audit log (lanyard/keyring writes it
 * to Keyring's security log).
 */
final readonly class DirectoryCalled
{
    /**
     * @param  array<string, mixed>  $meta  what the call was about: counts for a lookup, the address and whether it was sent for an invite
     * @param  string|null  $userId  the account an invite's address belongs to; null for a lookup, which is about a batch
     */
    public function __construct(
        public string $clientId,
        public string $clientName,
        public string $action,
        public array $meta,
        public ?string $userId = null,
    ) {}
}
