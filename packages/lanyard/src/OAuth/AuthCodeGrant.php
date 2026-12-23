<?php

namespace Lanyard\OAuth;

use DateInterval;
use InvalidArgumentException;
use Lanyard\Security\Secrets;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Grant\AuthCodeGrant as LeagueAuthCodeGrant;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use RuntimeException;

/**
 * League's authorization code grant, leaving out the scopes it doesn't know
 * instead of refusing the request: "Scope values used that are not
 * understood by an implementation SHOULD be ignored" (OIDC Core 3.1.2.1).
 * A request left without openid is still refused, unless it asks for a
 * token bound to a resource (Lanyard\Http\Controllers\AuthorizeController).
 *
 * Its codes are encrypted with Lanyard's own secret, not APP_KEY: league
 * takes the user and scopes from the code, and an embedding host shares
 * APP_KEY with whatever else holds it.
 *
 * @internal
 */
class AuthCodeGrant extends LeagueAuthCodeGrant
{
    public function __construct(
        private readonly Secrets $secrets,
        AuthCodeRepositoryInterface $authCodeRepository,
        RefreshTokenRepositoryInterface $refreshTokenRepository,
        DateInterval $authCodeTTL,
    ) {
        parent::__construct($authCodeRepository, $refreshTokenRepository, $authCodeTTL);
    }

    /**
     * @param  string|list<string>|null  $scopes
     * @return list<ScopeEntityInterface>
     */
    public function validateScopes(string|array|null $scopes, ?string $redirectUri = null): array
    {
        $requested = is_string($scopes) ? explode(self::SCOPE_DELIMITER_STRING, $scopes) : $scopes ?? [];

        return array_values(array_filter(array_map(
            fn (string $scope) => $this->scopeRepository->getScopeEntityByIdentifier($scope),
            $requested,
        )));
    }

    protected function encrypt(string $unencryptedData): string
    {
        return $this->secrets->encrypt(Secrets::AUTH_CODES, $unencryptedData);
    }

    /** @throws InvalidArgumentException which league answers with invalid_grant */
    protected function decrypt(string $encryptedData): string
    {
        try {
            return $this->secrets->decrypt(Secrets::AUTH_CODES, $encryptedData);
        } catch (RuntimeException $exception) {
            throw new InvalidArgumentException('Not an authorization code from this provider.', previous: $exception);
        }
    }
}
