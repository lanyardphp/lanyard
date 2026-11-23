<?php

namespace Lanyard\Exceptions;

use LogicException;

/** Lanyard was asked for a piece of the host adapter that nothing provides. */
final class MissingAdapter extends LogicException
{
    public static function for(string $contract, string $configKey, string $what): self
    {
        return new self(
            "Lanyard has no {$what} adapter. For a Keyring app: `composer require lanyard/keyring`. "
            ."Otherwise set `lanyard.{$configKey}` in config/lanyard.php to a class implementing `{$contract}`.",
        );
    }
}
