<?php

namespace Lanyard\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Claims\ClaimsRequest;
use Lanyard\Contracts\People;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;

/**
 * The OpenID Connect side of one authorize request (OIDC Core 3.1.2.1),
 * as AuthenticationRequests::read() finds it once league has checked the
 * client, its redirect URI and the scopes.
 */
final readonly class AuthenticationRequest
{
    /**
     * @param  list<string>  $prompt
     * @param  string|null  $acr  the level to require: any of those asked for will do, so the lowest
     * @param  ClaimsRequest  $claims  the claims parameter, without what the client isn't registered for
     * @param  list<string>  $essentialAcr  the acr values the ID token has to carry one of
     * @param  string|null  $hintedSubject  who the id_token_hint names, as the client knows them
     *
     * @internal built by AuthenticationRequests::read()
     */
    public function __construct(
        public ?string $nonce,
        public array $prompt,
        public ?int $maxAge,
        public ?string $acr,
        public ClaimsRequest $claims,
        private array $essentialAcr,
        private ?string $hintedSubject,
        private ?string $loginHint,
        private AcrLevels $levels,
    ) {}

    public function isSilent(): bool
    {
        return in_array('none', $this->prompt, true);
    }

    public function asksToSignInAgain(): bool
    {
        return in_array('login', $this->prompt, true);
    }

    public function asksForConsent(): bool
    {
        return in_array('consent', $this->prompt, true);
    }

    /**
     * Whether the request may be answered for this user. Never for anyone
     * but the person its id_token_hint names (OIDC Core 3.1.2.1: "MUST
     * return an error"), or whose subject a claims request asks for (5.5.1:
     * "a mismatch MUST cause the authentication to fail"). Both compare
     * values the client already holds; the login_hint is asked separately
     * (loginHintNames()). Only an existing subject is read, so asking makes
     * none: someone who has none at the client yet is no one it names.
     */
    public function isFor(Authenticatable $user, Client $client, Subjects $subjects): bool
    {
        if ($this->hintedSubject !== null && ! $subjects->matches($client, $user, $this->hintedSubject)) {
            return false;
        }

        return $this->claims->acceptsSubject(fn () => $subjects->existing($client, $user));
    }

    /**
     * Whether a silent request's login_hint names this user. A login_hint is
     * for signing in "if necessary", so it only counts when there's no
     * asking: a silent request whose login_hint names someone else isn't
     * answered with a code for this one. It is an address the client chose,
     * looked up among everyone, so it is asked only where a code would
     * otherwise go, once access, step-up and consent have passed, and only
     * when the request is granted the email scope: a client that won't get
     * the address can't confirm it either, and the hint is ignored, as OIDC
     * Core 3.1.2.1 allows ("the OP MAY choose to ignore this hint").
     *
     * @param  list<string>  $scopes  the request's granted scopes
     */
    public function loginHintNames(Authenticatable $user, People $people, array $scopes): bool
    {
        return ! $this->isSilent() || $this->loginHint === null || ! in_array('email', $scopes, true)
            || $people->findByLogin($this->loginHint)?->getAuthIdentifier() === $user->getAuthIdentifier();
    }

    /**
     * The acr the ID token gives for a session at this level. Asked for as
     * essential, it is one of the values asked for (OIDC Core 5.5.1.1): the
     * highest the session meets, as a level meets every one below it.
     */
    public function acrFor(string $level): string
    {
        return $this->levels->strongestMetBy($level, $this->essentialAcr) ?? $level;
    }
}
