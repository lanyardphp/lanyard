<?php

namespace Lanyard\Laravel\Tests\Fixtures;

/** The host's user model, subclassed for its staff table (Staff::createTable()): a User, but not one of the users table's. */
class StaffUser extends User
{
    protected $table = 'staff';
}
