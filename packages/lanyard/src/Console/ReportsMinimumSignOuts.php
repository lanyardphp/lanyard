<?php

namespace Lanyard\Console;

use Lanyard\Models\Client;
use Lanyard\Models\Stream;

/**
 * Whom "apply now" for a raised minimum level signed out (RaisedMinimums), at
 * which app, and where only their tokens could go: for --apply-now
 * (AppliesMinimumNow) and lanyard:apply-minimum.
 *
 * @internal
 */
trait ReportsMinimumSignOuts
{
    use PrintsStoredText;

    /**
     * How many were signed out of each client, and where only their tokens
     * could go.
     *
     * @param  array<string, int>  $signedOut  by client ID
     */
    private function reportSignedOut(array $signedOut): void
    {
        if ($signedOut === []) {
            $this->line('Nobody it holds has signed in to an app, so nobody was signed out.');

            return;
        }

        foreach (Client::query()->findMany(array_keys($signedOut))->sortBy('name') as $client) {
            $people = $signedOut[$client->id] === 1 ? '1 person' : "{$signedOut[$client->id]} people";
            $app = self::printable($client->name);
            $this->line("Signed {$people} out of \"{$app}\": each keeps their IdP session and meets the new minimum at their next sign in there.");

            if ($client->backchannel_logout_uri === null && ! Stream::revokesSessionsAt($client)) {
                $this->components->warn("\"{$app}\" has no back-channel logout URI (lanyard:client --backchannel-logout-uri): only their tokens there were revoked, and they stay signed in to it until its own session ends.");
            }
        }
    }
}
