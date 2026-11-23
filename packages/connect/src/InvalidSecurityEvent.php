<?php

namespace Lanyard\Connect;

use RuntimeException;

/** A pushed security event token that failed validation: $err is RFC 8935 2.4's code, the message says why. */
class InvalidSecurityEvent extends RuntimeException
{
    public function __construct(public readonly string $err, string $description)
    {
        parent::__construct($description);
    }
}
