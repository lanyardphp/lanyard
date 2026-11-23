<?php

namespace Lanyard\Directory\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** A host's user model that can't be notified, on the same users table. */
class UnnotifiableUser extends Authenticatable
{
    protected $table = 'users';
}
