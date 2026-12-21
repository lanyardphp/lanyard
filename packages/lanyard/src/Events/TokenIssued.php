<?php

namespace Lanyard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** The token endpoint issued an access token (and an ID token, for a code with openid). */
final readonly class TokenIssued implements ShouldDispatchAfterCommit
{
    /**
     * @param  string|null  $acr  for a code, the level its sign in reached, as the ID token's acr says; else null
     * @param  list<string>  $amr  for a code, how the person proved who they are, as the ID token's amr says; else none
     */
    public function __construct(
        public string $clientId,
        public ?string $userId,
        public string $grantType,
        public ?string $idpSessionId,
        public ?string $acr = null,
        public array $amr = [],
    ) {}
}
