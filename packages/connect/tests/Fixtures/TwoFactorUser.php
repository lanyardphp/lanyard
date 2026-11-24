<?php

namespace Lanyard\Connect\Tests\Fixtures;

use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/** A host's user on laravel/fortify, with its two-factor authentication. */
class TwoFactorUser extends User
{
    use Notifiable;
    use TwoFactorAuthenticatable;

    protected $table = 'users';
}
