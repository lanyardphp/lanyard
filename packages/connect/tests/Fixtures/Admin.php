<?php

namespace Lanyard\Connect\Tests\Fixtures;

/**
 * The app's user model, subclassed for a second user table of its own
 * (admins), whose IDs are the users table's too: a User, but not one of
 * the connector's people.
 */
class Admin extends User
{
    protected $table = 'admins';
}
