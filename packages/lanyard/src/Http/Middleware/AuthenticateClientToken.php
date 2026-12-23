<?php

namespace Lanyard\Http\Middleware;

use Lanyard\Models\AccessToken;

/**
 * A client's own access token (client credentials), for this provider itself: the directory.
 *
 * @internal
 */
final class AuthenticateClientToken extends ValidateToken
{
    protected function accepts(AccessToken $token): bool
    {
        return ! $token->isForAUser() && $token->resource === null;
    }
}
