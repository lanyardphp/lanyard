<?php

namespace Lanyard\Tests\Fixtures;

/** A host's user model that lists what it shows, so everything else is hidden. */
final class UserShowingLittle extends UserWithProfile
{
    protected $visible = ['name', 'email', 'profile'];
}
