<?php

namespace Lanyard\Http\Middleware;

use Lanyard\Models\AccessToken;

/**
 * A person's access token, for this provider itself: userinfo.
 *
 * @internal
 */
final class AuthenticateUserToken extends ValidateToken
{
    protected function accepts(AccessToken $token): bool
    {
        return $token->isForAUser() && $token->resource === null;
    }
}
