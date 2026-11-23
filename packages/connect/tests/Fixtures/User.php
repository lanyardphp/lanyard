<?php

namespace Lanyard\Connect\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A shadow user: nothing but an ID, and the subject when the users table
 * holds it (users.subject_column).
 *
 * @property int $id
 * @property string|null $sub
 */
class User extends Authenticatable
{
    protected $guarded = [];

    protected $rememberTokenName = '';
}
