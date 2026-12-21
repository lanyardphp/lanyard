<?php

namespace Lanyard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A person allowed a client these scopes, for a resource or for none
 * (Lanyard\Consent\Consents::remember()), once committed. By ID only.
 */
final readonly class ConsentGiven implements ShouldDispatchAfterCommit
{
    /** @param  list<string>  $scopes  the ones allowed now, beside any allowed before */
    public function __construct(
        public string $userId,
        public string $clientId,
        public ?string $resource,
        public array $scopes,
    ) {}
}
