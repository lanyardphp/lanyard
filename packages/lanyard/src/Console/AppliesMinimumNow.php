<?php

namespace Lanyard\Console;

use Illuminate\Validation\ValidationException;

/**
 * --apply-now on lanyard:client-settings and lanyard:group (handoff 3,
 * assumed choice 11): signing out now those the minimum given with it holds
 * (RaisedMinimums), and saying whom, at which app.
 */
trait AppliesMinimumNow
{
    use ReportsMinimumSignOuts;

    /**
     * Whether --apply-now was given: only with a minimum level, given with
     * it in --min-acr, for it to apply.
     *
     * @throws ValidationException when it's given without one
     */
    private function appliesNow(): bool
    {
        if (! $this->option('apply-now')) {
            return false;
        }

        if (in_array($this->option('min-acr'), [null, 'none'], true)) {
            throw ValidationException::withMessages(['--apply-now' => '--apply-now signs people out to meet a minimum level given with it: give the level with --min-acr.']);
        }

        return true;
    }
}
