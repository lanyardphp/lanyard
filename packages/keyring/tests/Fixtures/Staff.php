<?php

namespace Lanyard\Keyring\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** A host's second user model, on a table of its own, for a provider that isn't Keyring's. */
class Staff extends Authenticatable
{
    protected $table = 'staff';
}
