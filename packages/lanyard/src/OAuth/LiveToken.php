<?php

namespace Lanyard\OAuth;

use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Lanyard\Support\UtcDateTime;

/**
 * An access or refresh token that still works: not revoked, and expiring
 * after now, compared in UTC (UtcDateTime). Tapped onto a query of
 * either, as Live is onto memberships and assignments.
 *
 * @internal
 */
final readonly class LiveToken
{
    public function __construct(private DateTimeInterface $now) {}

    public function __invoke(Builder $query): void
    {
        $query->where('revoked', false)->where('expires_at', '>', UtcDateTime::of($this->now));
    }
}
