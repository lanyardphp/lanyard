<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Validation\Factory as Validation;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\RaisedMinimums;
use Lanyard\Assurance\DeclaredLevel;
use Lanyard\Contracts\Assurance;

#[Signature('lanyard:apply-minimum')]
#[Description('Sign everyone out of every app now, keeping their IdP sessions, so each meets the provider\'s minimum level (lanyard.minimum_acr) at once, not at their next sign in')]
final class ApplyMinimumCommand extends Command
{
    use ReportsMinimumSignOuts;
    use ReportsRefusals;

    private const string MINIMUM_ACR = 'lanyard.minimum_acr';

    /**
     * Each client's sign outs commit on their own, under that client's lock
     * (RaisedMinimums), as the deliveries do: a run stopped part way signs
     * out the rest when it runs again, and those it reached
     * already again (their tokens are revoked, and only a sign in since
     * gets another logout token).
     */
    public function handle(Config $config, Validation $validation, Assurance $assurance, RaisedMinimums $minimums): int
    {
        $minimum = $config->get(self::MINIMUM_ACR);

        if ($minimum === null) {
            $this->components->error('There is no minimum level to apply: set lanyard.minimum_acr (LANYARD_MINIMUM_ACR) first.');

            return self::FAILURE;
        }

        try {
            $validation->make(['minimum_acr' => $minimum], ['minimum_acr' => [new DeclaredLevel($assurance)]])->validate();
        } catch (ValidationException $refusal) {
            return $this->refused($refusal, ['minimum_acr' => self::MINIMUM_ACR]);
        }

        $this->line("Everyone signs in to every app at {$minimum} or above (lanyard.minimum_acr).");
        $this->reportSignedOut($minimums->applyEverywhere());

        return self::SUCCESS;
    }
}
