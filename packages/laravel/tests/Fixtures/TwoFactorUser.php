<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Laravel\Fortify\TwoFactorAuthenticatable;

/** A host's user model with laravel/fortify's two-factor authentication. */
class TwoFactorUser extends User
{
    use TwoFactorAuthenticatable;
}
