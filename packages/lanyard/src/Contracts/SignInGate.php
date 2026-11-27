<?php

namespace Lanyard\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Whether the host still lets someone sign in: no for an account it has
 * disabled or banned. Lanyard asks before it lets someone hold an admin
 * role (Lanyard\Admin\AdminRoles). It's asked outside a browser request too
 * (an artisan command), so answer from the person alone.
 */
interface SignInGate
{
    public function allowsSignIn(Authenticatable $person): bool;
}
