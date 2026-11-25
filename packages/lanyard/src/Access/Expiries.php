<?php

namespace Lanyard\Access;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Validation\ValidationException;
use Psr\Clock\ClockInterface;

/**
 * When a membership or an assignment ends, as an admin writes it: anything
 * Carbon parses, a moment ("2026-12-01T09:00:00Z") or a time from now
 * ("+1 hour"), read on the injected clock so a test clock applies, to the
 * second, and given back in the clock's zone (app.timezone). Stored in UTC
 * (UtcDateTime), as Live and the sweep compare it with the clock's now:
 * the database compares the two as they're written, and in a zone with
 * daylight saving the wall clock repeats an hour each year. The governance
 * API reads its expiries here, and so can its commands and a console.
 */
final readonly class Expiries
{
    public function __construct(private ClockInterface $clock) {}

    /**
     * The expiry, or null for none.
     *
     * @param  string  $argument  what the caller calls it, named in the refusal
     *
     * @throws ValidationException when it isn't a time, or isn't in the future
     */
    public function parse(DateTimeInterface|string|null $given, string $argument = 'expires'): ?CarbonImmutable
    {
        if ($given === null) {
            return null;
        }

        $now = CarbonImmutable::instance($this->clock->now());
        $expiresAt = ($given instanceof DateTimeInterface ? CarbonImmutable::instance($given) : $this->read($given, $now, $argument))
            ->setTimezone($now->getTimezone())->startOfSecond();

        if ($expiresAt <= $now) {
            throw ValidationException::withMessages([$argument => "The expiry ({$argument}) has to be in the future, and {$expiresAt->toIso8601ZuluString()} isn't."]);
        }

        return $expiresAt;
    }

    /**
     * As Carbon would parse it, from the injected clock's now. modify()
     * reads a relative time from the moment it's called on, but takes the
     * time of day a string gives in that moment's zone whatever zone the
     * string names, so the moment is moved into the string's zone first.
     *
     * @throws ValidationException
     */
    private function read(string $given, CarbonImmutable $now, string $argument): CarbonImmutable
    {
        $parsed = date_parse($given);

        if ($parsed['error_count'] > 0) {
            throw ValidationException::withMessages([$argument => "The expiry ({$argument}) \"{$given}\" isn't a time: give a moment, such as \"2026-12-01T09:00:00Z\", or a time from now, such as \"+1 hour\"."]);
        }

        $zone = match ($parsed['zone_type'] ?? null) {
            1 => new DateTimeZone(sprintf('%+03d:%02d', intdiv($parsed['zone'], 3600), abs($parsed['zone']) % 3600 / 60)),
            2 => new DateTimeZone($parsed['tz_abbr']),
            3 => new DateTimeZone($parsed['tz_id']),
            default => $now->getTimezone(),
        };

        return $now->setTimezone($zone)->modify($given);
    }
}
