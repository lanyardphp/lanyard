<?php

namespace Lanyard\Access;

/** An app a person may ask to use (Launcher::requestableBy()). */
final readonly class RequestableApp
{
    /** @param  RequestState|null  $requestState  their latest request's, null when they haven't asked */
    public function __construct(public string $clientId, public string $name, public ?RequestState $requestState) {}
}
