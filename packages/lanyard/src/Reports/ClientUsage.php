<?php

namespace Lanyard\Reports;

use DateTimeImmutable;

/** How one client is used (AppUsage::perClient()). */
final readonly class ClientUsage
{
    /**
     * @param  int  $people  everyone who signed in to it, also those who may no longer use it
     * @param  DateTimeImmutable  $firstSignInAt  the earliest of their first sign ins there, in UTC
     * @param  DateTimeImmutable  $lastSignInAt  the latest sign in there, in UTC
     * @param  int  $active  those whose latest sign in there was in the last AppUsage::ACTIVE_DAYS days
     */
    public function __construct(
        public string $clientId,
        public int $people,
        public DateTimeImmutable $firstSignInAt,
        public DateTimeImmutable $lastSignInAt,
        public int $active,
    ) {}
}
