<?php

namespace Lanyard\OAuth;

use DateInterval;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Lanyard\Clients\Clients;
use Lanyard\OAuth\Repositories\AccessTokenRepository;
use Lanyard\OAuth\Repositories\AuthCodeRepository;
use Lanyard\OAuth\Repositories\ClientRepository;
use Lanyard\OAuth\Repositories\RefreshTokenRepository;
use Lanyard\OAuth\Repositories\ScopeRepository;
use Lanyard\Scopes;
use Lanyard\Security\Secrets;
use Lanyard\Signing\SigningKeys;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Grant\ClientCredentialsGrant;
use Psr\Clock\ClockInterface;

/**
 * League's authorization server, built afresh for each request around it,
 * so nothing of one request is left for the next (Octane), and never bound
 * under league's class name, which a host's Passport owns. Resolved per
 * request (the controllers' actions, AnswerSilentRequests), so each request
 * gets one with the container's services of that moment.
 *
 * League never signs: access tokens are opaque, ID tokens are Lanyard's own.
 * So it holds only the current key's public half, which a signing attempt
 * would fail with. Codes are encrypted with LANYARD_SECRETS (AuthCodeGrant),
 * refresh tokens are Lanyard's own (RefreshTokens), and nothing else may use
 * league's encryption key, so it is random: a use by mistake fails closed.
 *
 * @internal
 */
final readonly class Servers
{
    private const string CODE_TTL = 'PT10M';

    private const string ACCESS_TOKEN_TTL = 'PT1H';

    public function __construct(
        private Clients $clients,
        private Scopes $scopes,
        private SigningKeys $keys,
        private Secrets $secrets,
        private AuthCodes $codes,
        private IdTokens $idTokens,
        private Dispatcher $events,
        private ClockInterface $clock,
        private Revocations $revocations,
        private Redemptions $redemptions,
        private RefreshTokens $refreshTokens,
        private Refreshes $refreshes,
        private DatabaseManager $db,
    ) {}

    public function authorization(Request $request): AuthorizationServer
    {
        $server = new AuthorizationServer(
            new ClientRepository($this->clients, $request),
            new AccessTokenRepository($request, $this->secrets, $this->codes, $this->clock, new DateInterval(self::ACCESS_TOKEN_TTL), $this->revocations, $this->refreshTokens, $this->db),
            new ScopeRepository($this->scopes, $this->clients),
            new CryptKey($this->keys->current()->public_key, keyPermissionsCheck: false),
            bin2hex(random_bytes(32)),
            new IdTokenResponse($request, $this->codes, $this->idTokens, $this->events, $this->redemptions, $this->refreshTokens),
        );
        $refreshTokenRepository = new RefreshTokenRepository($request, $this->codes, $this->refreshTokens, $this->clock, $this->revocations);

        $server->enableGrantType(
            new AuthCodeGrant($this->secrets, new AuthCodeRepository($request, $this->revocations), $refreshTokenRepository, new DateInterval(self::CODE_TTL)),
            new DateInterval(self::ACCESS_TOKEN_TTL),
        );
        $server->enableGrantType(new ClientCredentialsGrant, new DateInterval(self::ACCESS_TOKEN_TTL));
        $server->enableGrantType(new RefreshTokenGrant($refreshTokenRepository, $request, $this->refreshes), new DateInterval(self::ACCESS_TOKEN_TTL));

        return $server;
    }
}
