<?php

namespace Lanyard\Console;

use Lanyard\Access\ClientAccess;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;

/**
 * What taking someone's access to a client can do there (handoff 3, confirm
 * 10): without a back-channel logout URI, or a stream sending session-revoked
 * (CaepEvents), only revoke their tokens.
 */
trait WarnsWithoutBackChannel
{
    private function warnIfOnlyTokensCanBeRevoked(Client $client): void
    {
        if ($client->access === ClientAccess::Everyone || $client->backchannel_logout_uri !== null || Stream::revokesSessionsAt($client)) {
            return;
        }

        $this->components->warn("\"{$client->name}\" has no back-channel logout URI (lanyard:client --backchannel-logout-uri): removing someone's access can only revoke their tokens, and they stay signed in to it until its own session ends.");
    }
}
