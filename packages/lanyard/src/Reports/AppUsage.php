<?php

namespace Lanyard\Reports;

use DateInterval;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;

/**
 * How each client is used, from the grants (Subjects::grant()): one per
 * person and client, made at their first sign in there with an ID token and
 * moved on by each later one. So a refresh, an agent's token without openid
 * and a client's own token are no sign in; someone who may no longer use
 * the client still counts, and a deleted person doesn't (Subjects::forget()).
 * Read-only, no table of its own; like the rest of the API it checks no
 * role.
 */
final readonly class AppUsage
{
    /** How recent a latest sign in is for its person to count as active. */
    public const int ACTIVE_DAYS = 30;

    public function __construct(private DatabaseManager $db, private Tables $tables, private ClockInterface $clock) {}

    /**
     * Each client someone signed in to, a retired one too, by client ID, in
     * that order. A grant's times are written in the clock's zone, so the
     * cutoff is bound in it too.
     *
     * @return array<string, ClientUsage>
     */
    public function perClient(): array
    {
        $now = $this->clock->now();
        $since = $now->sub(new DateInterval('P'.self::ACTIVE_DAYS.'D'));
        $read = fn (mixed $stored) => UtcDateTime::of(new DateTimeImmutable((string) $stored, $now->getTimezone()));

        return $this->db->table($this->tables->name('grants'))
            ->selectRaw('client_id, count(*) as people, min(created_at) as first_sign_in_at, max(updated_at) as last_sign_in_at, sum(case when updated_at >= ? then 1 else 0 end) as active', [$since])
            ->groupBy('client_id')
            ->orderBy('client_id')
            ->get()
            ->mapWithKeys(fn (stdClass $row) => [(string) $row->client_id => new ClientUsage(
                (string) $row->client_id,
                (int) $row->people,
                $read($row->first_sign_in_at),
                $read($row->last_sign_in_at),
                (int) $row->active,
            )])
            ->all();
    }
}
