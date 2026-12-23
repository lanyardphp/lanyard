<?php

namespace Lanyard\Connect\Console;

use Illuminate\Console\Command;
use Lanyard\Connect\SsoSessions;

/** @internal */
class PruneCommand extends Command
{
    protected $signature = 'lanyard-connect:prune';

    protected $description = 'Forget which provider session a local session belonged to, once that local session has ended';

    public function handle(SsoSessions $sessions): int
    {
        $this->components->info("Forgot {$sessions->pruneEnded()} ended sessions.");

        return self::SUCCESS;
    }
}
