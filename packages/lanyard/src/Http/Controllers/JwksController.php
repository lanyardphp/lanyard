<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\SigningKeys;

/**
 * GET {prefix}/jwks: the public keys ID and logout tokens are signed with, current, next and retired.
 *
 * @internal
 */
final readonly class JwksController
{
    /** How long a relying party may keep the key set it fetched. */
    public const int MAX_AGE_SECONDS = 3600;

    public function __construct(private SigningKeys $keys, private ResponseFactory $responses) {}

    public function __invoke(): JsonResponse
    {
        return $this->responses->json(
            ['keys' => $this->keys->published()->map(fn (SigningKey $key) => $key->jwk())->values()],
            headers: ['Cache-Control' => 'public, max-age='.self::MAX_AGE_SECONDS],
        );
    }
}
