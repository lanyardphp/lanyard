<?php

namespace App\Policies;

use App\Models\Team;
use App\Models\User;

/**
 * The second layer of authorization: the IdP decides what this app may see
 * about people, this decides which of it each user sees. A team's members
 * are for its members only.
 */
class TeamPolicy
{
    public function view(User $user, Team $team): bool
    {
        return $team->hasMember($user);
    }

    public function invite(User $user, Team $team): bool
    {
        return $team->hasMember($user);
    }
}
