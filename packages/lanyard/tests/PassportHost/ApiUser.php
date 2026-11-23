<?php

namespace Lanyard\Tests\PassportHost;

use Lanyard\Tests\Fixtures\User;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/** The host's user model, set up for its own Passport API the usual way. */
class ApiUser extends User implements OAuthenticatable
{
    use HasApiTokens;
}
