<?php

namespace Lanyard\Access;

use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Builder;

/** A membership or an assignment that hasn't expired: no expires_at, or one after now. */
final readonly class Live
{
    public function __construct(private DateTimeInterface $now) {}

    public function __invoke(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $this->now));
    }
}
