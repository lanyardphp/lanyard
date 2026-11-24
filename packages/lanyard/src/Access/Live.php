<?php

namespace Lanyard\Access;

use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Builder;
use Lanyard\Support\UtcDateTime;

/**
 * A membership or an assignment that hasn't expired: no expires_at, or one
 * after now, compared in UTC (UtcDateTime). One the sweep has ended never
 * is, whatever the clock says: only a renewal, which clears ended_at, gives
 * it back, so access the sweep signed the person out of can't come back
 * without the sweep acting on it again.
 */
final readonly class Live
{
    public function __construct(private DateTimeInterface $now) {}

    public function __invoke(Builder $query): void
    {
        $query->whereNull('ended_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', UtcDateTime::of($this->now)));
    }
}
