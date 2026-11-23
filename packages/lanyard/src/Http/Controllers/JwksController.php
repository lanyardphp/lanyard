<?php

namespace Lanyard\Http\Controllers;

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\JsonResponse;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\SigningKeys;

/** GET {prefix}/jwks: the public keys ID and logout tokens are signed with, current, next and retired. */
final readonly class JwksController
{
    public function __construct(private SigningKeys $keys, private ResponseFactory $responses) {}

    public function __invoke(): JsonResponse
    {
        return $this->responses->json(
            ['keys' => $this->keys->published()->map(fn (SigningKey $key) => $key->jwk())->values()],
            headers: ['Cache-Control' => 'public, max-age=3600'],
        );
    }
}
