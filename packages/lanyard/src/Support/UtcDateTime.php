<?php

namespace Lanyard\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Psr\Clock\ClockInterface;

/**
 * A time that's compared with the clock's now, stored in UTC: the expiries
 * of codes, tokens, memberships, assignments and a replaced secret, and the
 * times of IdP sessions, security events, the outbox, received signals and
 * retired keys (UPGRADING lists them). The columns hold no zone, and
 * the database compares them as they're written, so a time written in a
 * zone with daylight saving (app.timezone) isn't in order across the hour
 * that zone repeats when its clocks go back: an expiry that has passed
 * reads as coming again. UTC never repeats an hour.
 *
 * As a cast it writes a time in UTC and reads it back, as the datetime cast
 * does, in the app's zone. A query that compares such a column binds now();
 * an update or upsert, which skips the cast, writes of() the time. parse()
 * reads back a time the query builder returned as it was stored.
 *
 * @implements CastsAttributes<Carbon, DateTimeInterface|string>
 */
final class UtcDateTime implements CastsAttributes
{
    /** The same moment in UTC, so the query builder writes it as UTC. */
    public static function of(DateTimeInterface $at): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));
    }

    /** The clock's now in UTC. */
    public static function now(ClockInterface $clock): DateTimeImmutable
    {
        return self::of($clock->now());
    }

    /** A time as the database returned it, without a zone: it was written in UTC. */
    public static function parse(string $stored): DateTimeImmutable
    {
        return new DateTimeImmutable($stored, new DateTimeZone('UTC'));
    }

    /** @param  array<string, mixed>  $attributes */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        return Carbon::parse($value, 'UTC')->setTimezone(date_default_timezone_get());
    }

    /**
     * A string without a zone is read in the app's zone, as the datetime cast reads one.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return self::of($value instanceof DateTimeInterface ? $value : Carbon::parse($value))->format($model->getDateFormat());
    }
}
