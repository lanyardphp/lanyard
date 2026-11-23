<?php

namespace Lanyard\Laravel\Tests\Fixtures;

use Illuminate\Database\Eloquent\SoftDeletes;

/** A host's user model that soft deletes. */
class SoftDeletingUser extends User
{
    use SoftDeletes;
}
