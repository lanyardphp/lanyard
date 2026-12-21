<?php

namespace Lanyard\Signing;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * A rotation refused by SigningKeys::rotateUnlessTooSoon(): the next key
 * hasn't been in the JWKS for as long as relying parties may cache it, so
 * some may not have it yet. It may rotate from $rotatableAt on.
 */
final class RotationTooSoon extends RuntimeException
{
    public readonly CarbonImmutable $rotatableAt;

    public function __construct(public readonly CarbonImmutable $nextPublishedAt, int $cachedForSeconds)
    {
        $this->rotatableAt = $nextPublishedAt->addSeconds($cachedForSeconds);

        parent::__construct(sprintf(
            'Not rotated: the next signing key was published at %s, and relying parties may keep a JWKS without it for %d seconds. '
            .'Rotate at %s or later; SigningKeys::rotate() (lanyard:keys:rotate without --unless-too-soon) rotates at once.',
            $nextPublishedAt->toIso8601String(),
            $cachedForSeconds,
            $this->rotatableAt->toIso8601String(),
        ));
    }
}
