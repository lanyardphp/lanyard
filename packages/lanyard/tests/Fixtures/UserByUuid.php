<?php

namespace Lanyard\Tests\Fixtures;

/** A host user known by a uuid column, next to its integer key. */
final class UserByUuid extends User
{
    public function getAuthIdentifierName(): string
    {
        return 'uuid';
    }
}
