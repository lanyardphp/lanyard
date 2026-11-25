<?php

namespace Lanyard\Clients;

use Lanyard\Models\Client;

/** What a registration did (Clients::registerWithOutcome()): the client as stored, and whether its stream went with it. */
final readonly class RegistrationOutcome
{
    /** @param  bool  $streamRemoved  whether the client's stream was removed, and the events still owed on it cancelled (Clients::narrowClientCredentials()) */
    public function __construct(public Client $client, public bool $streamRemoved) {}
}
