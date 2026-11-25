<?php

namespace Lanyard\Exceptions;

use RuntimeException;

/** The token a stream was being made with no longer lets its client manage one (Streams::create()): the stream isn't kept. */
final class MayNoLongerManageStream extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The token no longer lets the client manage a stream.');
    }
}
