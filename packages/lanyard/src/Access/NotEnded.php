<?php

namespace Lanyard\Access;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * A membership or an assignment the sweep hasn't ended (ExpiredAccess): a
 * live one, or one that expired and whose people the sweep hasn't signed
 * out yet. A removal follows only these, since the sweep signed out those
 * an ended one reached when it ended it.
 *
 * @internal
 */
final readonly class NotEnded
{
    public function __invoke(Builder $query): void
    {
        $query->whereNull('ended_at');
    }
}
