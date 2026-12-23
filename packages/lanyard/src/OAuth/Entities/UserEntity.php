<?php

namespace Lanyard\OAuth\Entities;

use Illuminate\Contracts\Auth\Authenticatable;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\UserEntityInterface;
use LogicException;

/** @internal */
final class UserEntity implements UserEntityInterface
{
    use EntityTrait;

    public function __construct(Authenticatable $user)
    {
        $id = (string) $user->getAuthIdentifier();

        $this->setIdentifier($id !== '' ? $id : throw new LogicException('A user without an identifier can\'t be signed in.'));
    }
}
