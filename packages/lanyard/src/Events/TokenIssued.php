<?php

namespace Lanyard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/** The token endpoint issued an access token (and an ID token, for a code with openid). */
final readonly class TokenIssued implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $clientId,
        public ?string $userId,
        public string $grantType,
        public ?string $idpSessionId,
    ) {}
}
