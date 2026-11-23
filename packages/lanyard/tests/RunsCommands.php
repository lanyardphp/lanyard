<?php

namespace Lanyard\Tests;

use Illuminate\Support\Facades\Artisan;

/** A command run as an admin runs it, with what it printed as they read it. */
trait RunsCommands
{
    /**
     * @phpstan-impure
     *
     * @param  array<string, mixed>  $parameters
     * @return array{int, list<string>} the exit code, and the output a line each, trimmed, blank lines left out
     */
    private function runCommand(string $command, array $parameters = []): array
    {
        $exitCode = Artisan::call($command, $parameters);
        $lines = array_map(trim(...), explode("\n", Artisan::output()));

        return [$exitCode, array_values(array_filter($lines, fn (string $line) => $line !== ''))];
    }
}
