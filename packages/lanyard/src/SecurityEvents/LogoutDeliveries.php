<?php

namespace Lanyard\SecurityEvents;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Lanyard\Events\LogoutDelivered;
use Lanyard\Events\LogoutFailed;
use Lanyard\Subjects\Subjects;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;
use Throwable;

/**
 * Back-channel logout deliveries: once a security event owes a client a
 * logout token (SecurityEvents), the outbox (event_deliveries) holds a
 * delivery for the client's session row, so nothing is forgotten before the
 * client has it: pending, with the jti every attempt carries; deleted with
 * that row once the client confirmed it; failed when it refused or every
 * attempt failed (LogoutDeliveryState), until lanyard:deliveries --retry
 * owes it again.
 */
final readonly class LogoutDeliveries
{
    public const string CHANNEL = 'backchannel';

    /**
     * Longer than the longest wait between two attempts (SendLogoutToken's
     * last backoff, 15 minutes, which also caps a client's Retry-After) plus
     * an attempt, so the sweep never sends again a delivery whose retry the
     * queue still holds, or before the wait its client asked for.
     */
    private const int OVERDUE_AFTER_MINUTES = 20;

    /**
     * How long a copy of the job may wait, bounded by time instead of
     * tries, since the breaker's waits are releases and every release
     * counts as a try; the delivery's row bounds the attempts. A copy still
     * waiting after this fails, and the sweep sends the delivery again. A
     * plain date: a Carbon one made under a test-now closure (the starter's
     * test clock) can't be serialized with the job.
     */
    private const int RETRY_HOURS = 3;

    public function __construct(
        private DatabaseManager $db,
        private Tables $tables,
        private ClockInterface $clock,
        private Events $events,
        private Bus $bus,
        private Repository $config,
        private ExceptionHandler $handler,
        private RateLimiter $limiter,
        private Subjects $subjects,
    ) {}

    /**
     * Owe each of these session-client rows a logout token by the event it
     * names, inside the caller's transaction: a pending delivery each, in
     * the rows' order, which send() sends in that order once that commits.
     */
    public function owe(Builder $sessionClients): void
    {
        $now = $this->now();

        $this->db->table($this->tables->name('event_deliveries'))->insertUsing(
            ['event_id', 'client_id', 'session_client_id', 'channel', 'status', 'created_at', 'updated_at'],
            $sessionClients->select(['security_event_id', 'client_id', 'id'])->selectRaw('?, ?, ?, ?', [self::CHANNEL, LogoutDeliveryState::Pending->value, $now, $now])->orderBy('id'),
        );
    }

    /**
     * Send the logout tokens these security events owe.
     *
     * @param  iterable<string>  $eventIds
     */
    public function send(iterable $eventIds): void
    {
        $this->deliveries()->whereIn('event_id', collect($eventIds))
            ->where('status', LogoutDeliveryState::Pending)
            ->orderBy('id')
            ->pluck('id')
            ->each($this->dispatch(...));
    }

    /** The delivery while it is owed, or null once it was delivered or failed, or its session is gone. */
    public function pending(int $id): ?stdClass
    {
        $deliveries = $this->tables->name('event_deliveries');

        return $this->withSessionClients()->where(["{$deliveries}.id" => $id, "{$deliveries}.status" => LogoutDeliveryState::Pending])->first();
    }

    /**
     * Take the next attempt at a delivery, as it was read: the delivery with
     * this attempt counted and the jti every attempt carries (made by the
     * first), or null when it is out of attempts, its next attempt isn't due
     * yet (another copy of the job has it: the queue's released one beside
     * the sweep's), or another worker took an attempt since it was read.
     */
    public function attempt(stdClass $delivery): ?stdClass
    {
        if ($delivery->attempts >= SendLogoutToken::ATTEMPTS) {
            return null;
        }

        if ($delivery->next_attempt_at !== null && new DateTimeImmutable($delivery->next_attempt_at, new DateTimeZone('UTC')) > $this->now()) {
            return null;
        }

        $attempt = clone $delivery;
        $attempt->attempts++;
        $attempt->jti ??= (string) Str::uuid();

        $taken = $this->deliveries()
            ->where(['id' => $delivery->id, 'status' => LogoutDeliveryState::Pending, 'attempts' => $delivery->attempts])
            ->update(['attempts' => $attempt->attempts, 'jti' => $attempt->jti, 'updated_at' => $this->now()]) === 1;

        return $taken ? $attempt : null;
    }

    /** An attempt failed: the next one is due in this many seconds, when the queue runs the job's released copy. */
    public function retryLater(stdClass $delivery, int $seconds): void
    {
        $this->deliveries()->where('id', $delivery->id)->update(['next_attempt_at' => $this->now()->add(new DateInterval("PT{$seconds}S"))]);
    }

    /** The client has its logout token, or takes none any more: the delivery goes, with the session row it was for. */
    public function done(stdClass $delivery): void
    {
        $this->deliveries()->where('id', $delivery->id)->delete();
        $this->db->table($this->tables->name('session_clients'))->where('id', $delivery->session_client_id)->delete();
    }

    /** The client confirmed its logout token: done, and announced (LogoutDelivered). */
    public function delivered(stdClass $delivery): void
    {
        $this->done($delivery);
        $this->events->dispatch(new LogoutDelivered($delivery->client_id, $delivery->idp_session_id, $delivery->event_id, $this->whose($delivery)));
    }

    /** Given up on: kept with the reason until lanyard:prune, and announced once (LogoutFailed). */
    public function fail(stdClass $delivery, string $error): void
    {
        $failed = $this->deliveries()->where('id', $delivery->id)->where('status', LogoutDeliveryState::Pending)->update([
            'status' => LogoutDeliveryState::Failed,
            'last_error' => $error,
            'updated_at' => $this->now(),
        ]) === 1;

        if ($failed) {
            $this->events->dispatch(new LogoutFailed($delivery->client_id, $delivery->idp_session_id, $delivery->event_id, $error, $this->whose($delivery)));
        }
    }

    /** Whose session the delivery is for, while Lanyard still knows them. */
    private function whose(stdClass $delivery): ?string
    {
        return $this->subjects->userOf($delivery->client_id, $delivery->sub);
    }

    /**
     * The failed deliveries, oldest first, with their client's name and the
     * type of the event that owed them.
     *
     * @param  list<string>  $ids  only these
     * @param  string|null  $clientId  only this client's
     * @return Collection<int, stdClass>
     */
    public function failed(array $ids = [], ?string $clientId = null): Collection
    {
        $deliveries = $this->tables->name('event_deliveries');
        $clients = $this->tables->name('clients');
        $events = $this->tables->name('security_events');

        return $this->db->table($deliveries)
            ->join($clients, "{$clients}.id", '=', "{$deliveries}.client_id")
            ->leftJoin($events, "{$events}.id", '=', "{$deliveries}.event_id")
            ->where("{$deliveries}.channel", self::CHANNEL)
            ->where("{$deliveries}.status", LogoutDeliveryState::Failed)
            ->when($ids !== [], fn (Builder $query) => $query->whereIn("{$deliveries}.id", $ids))
            ->when($clientId !== null, fn (Builder $query) => $query->where("{$deliveries}.client_id", $clientId))
            ->orderBy("{$deliveries}.id")
            ->get([
                "{$deliveries}.id",
                "{$deliveries}.client_id",
                "{$clients}.name as client_name",
                "{$events}.type as event_type",
                "{$deliveries}.channel",
                "{$deliveries}.attempts",
                "{$deliveries}.last_error",
                "{$deliveries}.updated_at as failed_at",
            ]);
    }

    /**
     * Owe these failed deliveries again, with every attempt ahead of them and
     * the jti they had, and send them.
     *
     * @param  Collection<int, int>  $ids
     * @return int how many were failed, and are owed again
     */
    public function retry(Collection $ids): int
    {
        $retried = $this->deliveries()->whereIn('id', $ids)->where('status', LogoutDeliveryState::Failed)->update([
            'status' => LogoutDeliveryState::Pending,
            'attempts' => 0,
            'next_attempt_at' => null,
            'last_error' => null,
            'updated_at' => $this->now(),
        ]);

        $ids->each($this->dispatch(...));

        return $retried;
    }

    /**
     * The safety net under the queue: a pending delivery nothing has touched
     * for a while was lost (an attempt under the sync queue has no retry of
     * its own, a dispatch failed, a worker died), so it's sent again, unless
     * its client's breaker holds deliveries back, which leaves them to their
     * jobs. One whose last attempt never finished has failed.
     */
    public function resendOverdue(): void
    {
        $deliveries = $this->tables->name('event_deliveries');

        $this->withSessionClients()
            ->where("{$deliveries}.status", LogoutDeliveryState::Pending)
            ->where("{$deliveries}.updated_at", '<=', $this->now()->sub(new DateInterval('PT'.self::OVERDUE_AFTER_MINUTES.'M')))
            ->lazyById(column: "{$deliveries}.id", alias: 'id')
            ->each(function (stdClass $delivery) {
                if ($delivery->attempts >= SendLogoutToken::ATTEMPTS) {
                    $this->fail($delivery, 'The last attempt never finished.');

                    return;
                }

                if (ThrottlePerClient::holdsBack($this->limiter, $delivery->client_id)) {
                    return;
                }

                $this->deliveries()->where('id', $delivery->id)->update(['next_attempt_at' => $this->now(), 'updated_at' => $this->now()]);
                $this->dispatch($delivery->id);
            });
    }

    /** The outbox's back-channel rows. */
    private function deliveries(): Builder
    {
        return $this->db->table($this->tables->name('event_deliveries'))->where('channel', self::CHANNEL);
    }

    /** Each back-channel delivery with the IdP session, sid and sub of the session row it is for. */
    private function withSessionClients(): Builder
    {
        $deliveries = $this->tables->name('event_deliveries');
        $sessionClients = $this->tables->name('session_clients');

        return $this->deliveries()
            ->join($sessionClients, "{$sessionClients}.id", '=', "{$deliveries}.session_client_id")
            ->select(["{$deliveries}.*", "{$sessionClients}.idp_session_id", "{$sessionClients}.sid", "{$sessionClients}.sub"]);
    }

    /**
     * A client that can't be reached never stops what ended the session: the
     * bus runs a sync job right here, inside the catch;
     * SendLogoutToken::dispatch() would only run it once its PendingDispatch
     * is destroyed, outside of it. The row stays pending either way.
     */
    private function dispatch(int $id): void
    {
        $retryUntil = $this->now()->add(new DateInterval('PT'.self::RETRY_HOURS.'H'));
        $job = (new SendLogoutToken($id, $retryUntil))
            ->onConnection($this->config->get('lanyard.queue.connection'))
            ->onQueue($this->config->get('lanyard.queue.name'));

        try {
            $this->bus->dispatch($job);
        } catch (Throwable $exception) {
            $this->handler->report($exception);
        }
    }

    /**
     * The clock's now in UTC, as the outbox's times (event_deliveries) and
     * security events' are written and compared: UtcDateTime.
     */
    private function now(): DateTimeImmutable
    {
        return UtcDateTime::of($this->clock->now());
    }
}
