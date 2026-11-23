<?php

namespace Lanyard\Keyring\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Keyring\Contracts\UpdatesUserPasswords;

/** A Keyring app's own password change, as small as one can be. */
final class UpdatePassword implements UpdatesUserPasswords
{
    public function update(Authenticatable&Model $user, array $input): void
    {
        $user->forceFill(['password' => $input['password']])->save();
    }
}
