<?php

namespace Lanyard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Everything a person allowed a client was forgotten, for every resource
 * (Lanyard\Consent\Consents::withdraw()), once committed. By ID only.
 */
final readonly class ConsentWithdrawn implements ShouldDispatchAfterCommit
{
    /** @param  string|null  $actorId  who withdrew it: the person, someone else's ID, or null for an operator or the host's code */
    public function __construct(
        public string $userId,
        public string $clientId,
        public ?string $actorId,
    ) {}
}
