<?php

namespace Lanyard\OAuth;

use Lanyard\Security\Secrets;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * An opaque access token instead of league's JWT, which would show every
 * client the raw user ID as sub and so undo the per-sector subjects. The
 * token is the database ID plus a MAC of it under the OIDC secret (with that
 * secret's ID, so it survives a rotation), so the access tokens table alone
 * is not enough to forge one. Also the service that reads one back (idFrom()).
 *
 * @internal
 */
final class OpaqueAccessToken implements AccessTokenEntityInterface
{
    use AccessTokenTrait, EntityTrait, TokenEntityTrait;

    public function __construct(private readonly Secrets $secrets) {}

    public function toString(): string
    {
        return $this->format($this->getIdentifier());
    }

    public function format(string $id): string
    {
        return $id.'.'.$this->secrets->sign(Secrets::ACCESS_TOKENS, $id);
    }

    /** The token's ID, or null when it isn't one of ours. */
    public function idFrom(string $token): ?string
    {
        $parts = explode('.', $token);

        if (count($parts) !== 2 || preg_match('/^[a-f0-9]{80}$/', $parts[0]) !== 1) {
            return null;
        }

        return $this->secrets->verify(Secrets::ACCESS_TOKENS, $parts[0], $parts[1]) ? $parts[0] : null;
    }
}
