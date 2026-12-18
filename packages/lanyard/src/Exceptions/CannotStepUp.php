<?php

namespace Lanyard\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The host can't step this session up to what the authorize request asks
 * (Assurance::stepUp()): nothing the account has can meet it here, or the
 * host won't let it. Lanyard sends the person back to the client with
 * access_denied, as for any authentication that failed.
 */
final class CannotStepUp extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The host can\'t step this session up to what the authorize request asks.', previous: $previous);
    }
}
