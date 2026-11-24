<?php

namespace Lanyard\OAuth;

use DateInterval;
use Illuminate\Contracts\Config\Repository;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Models\RefreshToken;
use Lanyard\Security\Secrets;

/**
 * Refresh tokens as Lanyard writes them, not league's: league encrypts its
 * payload with the server's key, which Servers makes random per request, so
 * no later request could read it. A token is its row's ID plus a MAC of it
 * under LANYARD_SECRETS, as an access token is (OpaqueAccessToken), and
 * what a refresh hands on of the sign in is stored with the row, encrypted.
 */
final readonly class RefreshTokens
{
    private const int DEFAULT_TTL_SECONDS = 14 * 24 * 60 * 60;

    public function __construct(private Secrets $secrets, private Repository $config) {}

    public function format(string $id): string
    {
        return $id.'.'.$this->secrets->sign(Secrets::REFRESH_TOKENS, $id);
    }

    /** The token's ID, or null when it isn't one of ours. */
    public function idFrom(string $token): ?string
    {
        $parts = explode('.', $token);

        if (count($parts) !== 2 || preg_match('/^[a-f0-9]{80}$/', $parts[0]) !== 1) {
            return null;
        }

        return $this->secrets->verify(Secrets::REFRESH_TOKENS, $parts[0], $parts[1]) ? $parts[0] : null;
    }

    /** How long each token lasts (lanyard.refresh_tokens.ttl, in seconds): a refresh replaces it with one that lasts as long again. */
    public function timeToLive(): DateInterval
    {
        return new DateInterval('PT'.(int) $this->config->get('lanyard.refresh_tokens.ttl', self::DEFAULT_TTL_SECONDS).'S');
    }

    /**
     * What a refresh token keeps of the sign in, encrypted for its row: the
     * level the session met at authorize among it (AuthCodes::levelOf()).
     *
     * @param  array{amr: list<string>, auth_time: int, claims: ClaimsRequest}  $context
     */
    public function seal(array $context, string $level): string
    {
        return $this->secrets->encrypt(Secrets::REFRESH_TOKEN_CONTEXTS, json_encode([
            'amr' => $context['amr'],
            'auth_time' => $context['auth_time'],
            'claims' => $context['claims']->toArray(),
            'level' => $level,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The level the session met when the chain's code was issued, which a
     * refresh is held to the minimums by (Refreshes). Not the token's acr:
     * that answers what the app asked, and for an essential acr can be below
     * the session's. A chain sealed without it falls back to its acr.
     */
    public function levelOf(RefreshToken $token): string
    {
        $sealed = json_decode($this->secrets->decrypt(Secrets::REFRESH_TOKEN_CONTEXTS, $token->context), true, flags: JSON_THROW_ON_ERROR);
        $level = is_array($sealed) ? $sealed['level'] ?? null : null;

        return is_string($level) ? $level : $token->acr;
    }

    /**
     * The sign in the token was issued for, as AuthCodes::context() gives a
     * code's, without a nonce (OIDC Core 12.2).
     *
     * @return array{acr: string, amr: list<string>, auth_time: int, session: string, claims: ClaimsRequest}
     */
    public function contextOf(RefreshToken $token): array
    {
        /** @var array{amr: list<string>, auth_time: int, claims: array<mixed>} $sealed */
        $sealed = json_decode($this->secrets->decrypt(Secrets::REFRESH_TOKEN_CONTEXTS, $token->context), true, flags: JSON_THROW_ON_ERROR);

        return [
            'acr' => $token->acr,
            'amr' => $sealed['amr'],
            'auth_time' => $sealed['auth_time'],
            'session' => (string) $token->idp_session_id,
            'claims' => ClaimsRequest::fromArray($sealed['claims']),
        ];
    }
}
