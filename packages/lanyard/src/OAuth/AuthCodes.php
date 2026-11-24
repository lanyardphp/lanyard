<?php

namespace Lanyard\OAuth;

use DateInterval;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Models\AuthCode;
use Lanyard\OAuth\Repositories\AuthCodeRepository;
use Lanyard\Support\UtcDateTime;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * The stored codes, as the token endpoint and the prune read them: what a
 * code was issued for, and the OpenID Connect context the authorize request
 * stored with it (AuthCodeRepository).
 */
final readonly class AuthCodes
{
    /**
     * League refuses an expired code before anything reads its context, but
     * a redemption that opened it just in time may still be reading it.
     */
    private const int CONTEXT_KEPT_AFTER_EXPIRY_MINUTES = 5;

    public function __construct(private ClockInterface $clock) {}

    /**
     * Whether the stored code was issued for what a token redeemed from it
     * is about to get: league reads the user, client, scopes and expiry from
     * the code it was sent, which whoever holds the key it's encrypted with
     * could change, so the row has the last word. Expired by league's own
     * clock, the system's, on which league sets and checks a code's expiry,
     * and which time travel in tests doesn't move.
     */
    public function wasIssuedFor(string $codeId, AccessTokenEntityInterface $accessToken): bool
    {
        $code = AuthCode::query()->find($codeId);

        return $code !== null
            && $code->user_id === (string) $accessToken->getUserIdentifier()
            && $code->client_id === $accessToken->getClient()->getIdentifier()
            && $code->expires_at->getTimestamp() >= time()
            && array_diff(AuthCodeRepository::scopeNames($accessToken->getScopes()), $code->scopes) === [];
    }

    /**
     * The context the authorize request stored on the code, checked to be
     * complete.
     *
     * @return array{nonce: string|null, acr: string, amr: list<string>, auth_time: int, session: string, claims: ClaimsRequest}
     */
    public function context(string $codeId): array
    {
        $stored = AuthCode::query()->whereKey($codeId)->value('context');
        $context = is_string($stored) ? json_decode($stored, true) : null;

        if (! is_array($context)
            || ! is_string($context['acr'] ?? null)
            || ! is_int($context['auth_time'] ?? null)
            || ! is_string($context['session'] ?? null)
            || ! is_array($context['amr'] ?? null) || ! array_is_list($context['amr'])
            || array_filter($context['amr'], fn ($value) => ! is_string($value)) !== []
            || (isset($context['nonce']) && ! is_string($context['nonce']))
            || (isset($context['claims']) && ! is_array($context['claims']))) {
            throw new RuntimeException('The code has no complete OpenID Connect context.');
        }

        return [
            'nonce' => $context['nonce'] ?? null,
            'acr' => $context['acr'],
            'amr' => $context['amr'],
            'auth_time' => $context['auth_time'],
            'session' => $context['session'],
            'claims' => ClaimsRequest::fromArray($context['claims'] ?? []),
        ];
    }

    /**
     * The level the session met when the code was issued, which the
     * minimums are held against at the token endpoint (Redemptions). Not
     * the ID token's acr: that answers what the app asked, and for an
     * essential acr can be below the session's. A code stored without it
     * falls back to its acr.
     */
    public function levelOf(string $codeId): string
    {
        $stored = AuthCode::query()->whereKey($codeId)->value('context');
        $context = is_string($stored) ? json_decode($stored, true) : null;
        $level = is_array($context) ? ($context['level'] ?? $context['acr'] ?? null) : null;

        if (! is_string($level)) {
            throw new RuntimeException('The code has no complete OpenID Connect context.');
        }

        return $level;
    }

    /** The protected resource a token redeemed from the code is bound to (RFC 8707); null for this provider itself. */
    public function resourceOf(string $codeId): ?string
    {
        $resource = AuthCode::query()->whereKey($codeId)->value('resource');

        return is_string($resource) ? $resource : null;
    }

    /**
     * Forget the context of codes nothing can redeem any more. The rows
     * stay for the purge.
     *
     * @return int how many codes
     */
    public function forgetExpiredContexts(): int
    {
        return AuthCode::query()
            ->where('expires_at', '<', UtcDateTime::of($this->clock->now()->sub(new DateInterval('PT'.self::CONTEXT_KEPT_AFTER_EXPIRY_MINUTES.'M'))))
            ->whereNotNull('context')
            ->update(['context' => null]);
    }
}
