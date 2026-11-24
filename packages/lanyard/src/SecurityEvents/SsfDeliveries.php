<?php

namespace Lanyard\SecurityEvents;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lanyard\Models\Client;
use Lanyard\Models\Stream;
use Lanyard\Security\Secrets;
use Lanyard\Signing\Tokens;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use stdClass;
use Throwable;

/**
 * SSF deliveries in the outbox (event_deliveries, channels ssf_push and
 * ssf_poll): one SET per event and stream, signed once when it is owed and
 * kept encrypted in token, so every attempt sends the same bytes (signed
 * again only once its key was revoked: Tokens::withPublishedKeys()), its txn
 * the event's as the stream client's pairwise sector sees it. Pushed by
 * PushSecurityEvent, a job per delivery (RFC 8935), or taken by the
 * receiver's poll (RFC 8936). Pending until the receiver takes it
 * (delivered), refuses it or every attempt failed (failed), or its stream
 * or client goes or it grows older than receivers accept (cancelled).
 */
final readonly class SsfDeliveries
{
    public const string PUSH = 'ssf_push';

    public const string POLL = 'ssf_poll';

    public const array CHANNELS = [self::PUSH, self::POLL];

    public const string VERIFICATION = 'https://schemas.openid.net/secevent/ssf/event-type/verification';

    /**
     * How old a SET receivers accept (the iat window of connect's
     * receiver), so an older one is cancelled. SigningKeys keeps a
     * retired key this long after PushSecurityEvent's last attempt.
     */
    public const int MAX_AGE_HOURS = 24;

    /** The most SETs one poll returns. */
    public const int MAX_EVENTS = 100;

    /** reason_admin when the event names none, so it's never empty (the CAEP interoperability profile). */
    private const array REASONS = [
        Streams::SESSION_REVOKED => 'The session ended at the identity provider.',
        Streams::CREDENTIAL_CHANGE => 'A credential changed at the identity provider.',
        Streams::ASSURANCE_LEVEL_CHANGE => 'The assurance level changed at the identity provider.',
    ];

    /** How long past its next attempt a push waits before the sweep sends it again: the queue lost it. */
    private const int OVERDUE_AFTER_MINUTES = 5;

    /** Longer than a push attempt can take (PushSecurityEvent's timeout). */
    private const int IN_FLIGHT_SECONDS = 30;

    private const string TOO_OLD = 'Older than the 24 hours receivers accept a SET for.';

    public function __construct(
        private DatabaseManager $db,
        private Tables $tables,
        private ClockInterface $clock,
        private Tokens $tokens,
        private Secrets $secrets,
        private Bus $bus,
        private Repository $config,
        private ExceptionHandler $handler,
        private RateLimiter $limiter,
    ) {}

    /**
     * Owe the event's SET of this type to each recipient whose client has a
     * live stream (enabled, the client not revoked) that delivers the type,
     * inside the caller's transaction; the pushed ones go once it commits.
     *
     * @param  iterable<array{client_id: string, sub: string, sid?: string|null, claims?: array<string, mixed>}>  $recipients  the client's pairwise sub for the person, for one session's event the sid the client was given in it, and claims of the event's own for that client alone
     * @param  array<string, mixed>  $claims  the event's own claims, besides event_timestamp, initiating_entity and reason_admin, which come from the security event
     * @return list<string> the clients it was owed to
     */
    public function enqueue(string $eventId, string $eventType, iterable $recipients, array $claims = []): array
    {
        if (! in_array($eventType, Streams::EVENTS, true)) {
            throw new InvalidArgumentException("Lanyard sends no {$eventType} events.");
        }

        $event = $this->event($eventId);
        $recipients = collect($recipients)->keyBy('client_id');
        $reason = json_decode((string) $event->reason, true);

        $streams = Stream::query()
            ->whereIn('client_id', $recipients->keys())
            ->where('status', Stream::ENABLED)
            ->whereIn('client_id', fn (Builder $clients) => $clients->select('id')->from($this->tables->name('clients'))->where('revoked', false))
            ->get()
            ->filter(fn (Stream $stream) => in_array($eventType, $stream->events_delivered, true));

        return $this->owe($eventId, $event->txn, $eventType, [
            'event_timestamp' => $this->timestamp($event->occurred_at),
            ...($event->initiator === null ? [] : ['initiating_entity' => $event->initiator]),
            'reason_admin' => is_array($reason) && array_filter($reason) !== [] ? $reason : ['en' => self::REASONS[$eventType]],
            ...$claims,
        ], $streams->map(fn (Stream $stream) => [$stream, $this->subject($stream, $recipients[$stream->client_id]), $recipients[$stream->client_id]['claims'] ?? []])->values()->all());
    }

    /**
     * Owe a stream its verification event (SSF 1.0 section 8.1.4.1), with
     * the state the receiver gave, inside the caller's transaction.
     */
    public function verify(string $eventId, Stream $stream, ?string $state): void
    {
        $this->owe($eventId, $this->event($eventId)->txn, self::VERIFICATION, $state === null ? [] : ['state' => $state], [
            [$stream, ['format' => 'opaque', 'id' => $stream->id], []],
        ]);
    }

    /** The push while it is owed, or null once it isn't. */
    public function pending(int $id): ?stdClass
    {
        return $this->rows()->where(['id' => $id, 'channel' => self::PUSH, 'status' => LogoutDeliveryState::Pending])->first();
    }

    /**
     * Take the next attempt at a push, as pending() read it and
     * PushSecurityEvent makes it: the delivery with its stream's endpoint,
     * authorization header and SET, or null when there is none to make. A delivery whose stream was
     * removed, disabled, paused or turned to poll, whose client was
     * revoked, or that is older than receivers accept, is cancelled; one
     * out of attempts, or of the 3 hours since signing after its first
     * attempt, fails. Two copies of the job at once take one attempt, and a
     * copy that runs before the attempt is due (next_attempt_at) takes none.
     */
    public function attempt(stdClass $delivery): ?stdClass
    {
        $stream = Stream::query()
            ->whereKey($delivery->stream_id)
            ->where(['client_id' => $delivery->client_id, 'status' => Stream::ENABLED, 'delivery_method' => Stream::PUSH])
            ->whereIn('client_id', fn (Builder $clients) => $clients->select('id')->from($this->tables->name('clients'))->where('revoked', false))
            ->first();

        if ($stream === null) {
            $this->end($delivery, LogoutDeliveryState::Cancelled, null, 'Its stream was removed, disabled, paused or turned to poll, or its client was revoked.');

            return null;
        }

        $age = $this->now()->getTimestamp() - $this->timestamp($delivery->created_at);
        $refusal = match (true) {
            $age > self::MAX_AGE_HOURS * 3600 => [LogoutDeliveryState::Cancelled, self::TOO_OLD],
            $delivery->attempts >= PushSecurityEvent::ATTEMPTS => [LogoutDeliveryState::Failed, 'The last attempt never finished.'],
            $delivery->attempts > 0 && $age > PushSecurityEvent::WITHIN_SECONDS => [LogoutDeliveryState::Failed, 'Out of time: no attempt is made more than 3 hours after the SET was signed.'],
            default => null,
        };

        if ($refusal !== null) {
            $this->end($delivery, $refusal[0], null, $refusal[1]);

            return null;
        }

        $now = $this->now();

        // Another copy's (the queue's released one beside the sweep's): this one isn't due, so the ladder holds.
        if ($delivery->next_attempt_at !== null && $this->timestamp($delivery->next_attempt_at) > $now->getTimestamp()) {
            return null;
        }

        $taken = $this->rows()->where(['id' => $delivery->id, 'status' => LogoutDeliveryState::Pending, 'attempts' => $delivery->attempts])->update([
            'attempts' => $delivery->attempts + 1,
            'next_attempt_at' => $now->add(new DateInterval('PT'.self::IN_FLIGHT_SECONDS.'S')),
            'updated_at' => $now,
        ]) === 1;

        if (! $taken) {
            return null;
        }

        $delivery = clone $delivery;
        $delivery->attempts++;
        $delivery->signed_at = $this->timestamp($delivery->created_at);
        $delivery->endpoint_url = (string) $stream->endpoint_url;
        $delivery->authorization = $stream->authorization_header === null ? null : $this->secrets->decrypt(Secrets::STREAM_AUTHORIZATION, $stream->authorization_header);
        $delivery->set = $this->tokens->withPublishedKeys([$this->secrets->decrypt(Secrets::SECURITY_EVENT_TOKENS, $delivery->token)])[0];

        return $delivery;
    }

    /** The receiver took it. */
    public function delivered(stdClass $delivery, int $status): void
    {
        $this->end($delivery, LogoutDeliveryState::Delivered, $status, null);
    }

    /** Given up on, with the receiver's answer: kept until its event is pruned, or lanyard:deliveries --retry. */
    public function fail(stdClass $delivery, ?int $status, string $error): void
    {
        $this->end($delivery, LogoutDeliveryState::Failed, $status, $error);
    }

    /** Tried again in this many seconds, the queue's release or else the sweep sending it. */
    public function retryLater(stdClass $delivery, int $seconds, ?int $status, string $error): void
    {
        $now = $this->now();

        $this->rows()->where(['id' => $delivery->id, 'status' => LogoutDeliveryState::Pending])->update([
            'next_attempt_at' => $now->add(new DateInterval("PT{$seconds}S")),
            'last_status' => $status,
            'last_error' => self::shortened($error),
            'updated_at' => $now,
        ]);
    }

    /**
     * A receiver's poll (RFC 8936 section 2.4) on its stream: acknowledge
     * (delivered) and refuse (failed, with its err) what it names of this
     * stream's pending SETs, then up to $max of the rest, oldest first, by
     * jti, and whether more are waiting. A stream that isn't enabled is
     * sent none, and what it was owed is cancelled.
     *
     * @param  list<string>  $ack
     * @param  array<array-key, array{err: string, description?: string}>  $setErrs  by jti
     * @return array{array<string, string>, bool}
     */
    public function poll(Stream $stream, array $ack, array $setErrs, int $max): array
    {
        $now = $this->now();
        $owed = fn () => $this->rows()->where(['stream_id' => $stream->id, 'client_id' => $stream->client_id, 'channel' => self::POLL, 'status' => LogoutDeliveryState::Pending]);

        $owed()->whereIn('jti', $ack)->update(['status' => LogoutDeliveryState::Delivered, 'delivered_at' => $now, 'next_attempt_at' => null, 'updated_at' => $now]);

        foreach ($setErrs as $jti => $error) {
            $owed()->where('jti', (string) $jti)->update([
                'status' => LogoutDeliveryState::Failed,
                'last_error' => self::shortened(isset($error['description']) ? "{$error['err']}: {$error['description']}" : $error['err']),
                'next_attempt_at' => null,
                'updated_at' => $now,
            ]);
        }

        if ($stream->status !== Stream::ENABLED) {
            $owed()->update(['status' => LogoutDeliveryState::Cancelled, 'last_error' => "Its stream is {$stream->status}.", 'next_attempt_at' => null, 'updated_at' => $now]);

            return [[], false];
        }

        $sets = $owed()->where('created_at', '>=', $this->maxAgeAgo())->orderBy('id')->limit($max + 1)->pluck('token', 'jti');

        return [
            $this->tokens->withPublishedKeys($sets->take($max)->map(fn (string $token) => $this->secrets->decrypt(Secrets::SECURITY_EVENT_TOKENS, $token))->all()),
            $sets->count() > $max,
        ];
    }

    /** What the client's streams were still owed goes with them. */
    public function cancelOwedTo(string $clientId): void
    {
        $now = $this->now();

        $this->rows()->where(['client_id' => $clientId, 'status' => LogoutDeliveryState::Pending])->whereIn('channel', self::CHANNELS)
            ->update(['status' => LogoutDeliveryState::Cancelled, 'last_error' => 'Its stream was removed.', 'next_attempt_at' => null, 'updated_at' => $now]);
    }

    /**
     * The failed SSF deliveries, oldest first, in the shape of
     * LogoutDeliveries::failed(), with their channel.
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
            ->whereIn("{$deliveries}.channel", self::CHANNELS)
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
     * Owe these failed SSF deliveries again, with every attempt ahead of
     * them and the SET they had, while receivers still accept it, and push
     * the pushed ones.
     *
     * @param  Collection<int, int>  $ids
     * @return int how many were failed and young enough, and are owed again
     */
    public function retry(Collection $ids): int
    {
        $now = $this->now();
        $retriable = fn () => $this->rows()->whereIn('id', $ids)->whereIn('channel', self::CHANNELS)
            ->where('status', LogoutDeliveryState::Failed)
            ->where('created_at', '>=', $this->maxAgeAgo());

        $pushed = $retriable()->where('channel', self::PUSH)->orderBy('id')->pluck('id');
        $retried = $retriable()->update([
            'status' => LogoutDeliveryState::Pending,
            'attempts' => 0,
            'next_attempt_at' => $now,
            'last_status' => null,
            'last_error' => null,
            'updated_at' => $now,
        ]);

        $pushed->each($this->dispatch(...));

        return $retried;
    }

    /**
     * lanyard:sweep's part: what receivers would no longer accept is
     * cancelled, and a push the queue lost (an attempt under the sync queue
     * has no retry of its own, a dispatch failed, a worker died) is sent
     * again a few minutes after its next attempt was due, unless its
     * receiver's breaker holds pushes back, which leaves them to their jobs.
     */
    public function sweep(): void
    {
        $now = $this->now();

        $this->rows()->whereIn('channel', self::CHANNELS)->where('status', LogoutDeliveryState::Pending)->where('created_at', '<', $this->maxAgeAgo())
            ->update(['status' => LogoutDeliveryState::Cancelled, 'last_error' => self::TOO_OLD, 'next_attempt_at' => null, 'updated_at' => $now]);

        $this->rows()->where(['channel' => self::PUSH, 'status' => LogoutDeliveryState::Pending])
            ->where('next_attempt_at', '<=', $now->sub(new DateInterval('PT'.self::OVERDUE_AFTER_MINUTES.'M')))
            ->lazyById()
            ->each(function (stdClass $delivery) use ($now) {
                if (PushSecurityEvent::holdsBack($this->limiter, $delivery->client_id)) {
                    return;
                }

                $this->rows()->where('id', $delivery->id)->update(['next_attempt_at' => $now, 'updated_at' => $now]);
                $this->dispatch($delivery->id);
            });
    }

    /**
     * @param  array<string, mixed>  $event  the event's claims
     * @param  array<int, array{Stream, array<string, mixed>, array<string, mixed>}>  $streams  each stream with the sub_id its SET names and its receiver's own claims
     * @return list<string> the streams' clients
     */
    private function owe(string $eventId, string $txn, string $eventType, array $event, array $streams): array
    {
        if ($streams === []) {
            return [];
        }

        $now = $this->now();
        $sectors = Client::query()->whereIn('id', array_map(fn (array $delivery) => $delivery[0]->client_id, $streams))->get()
            ->mapWithKeys(fn (Client $client) => [$client->id => $client->subjectSector()]);

        $this->rows()->insert(array_map(function (array $delivery) use ($eventId, $txn, $eventType, $event, $now, $sectors) {
            [$stream, $subject, $own] = $delivery;
            $jti = (string) Str::uuid();
            $txnHere = self::txnInSector($txn, $sectors[$stream->client_id]);

            return [
                'event_id' => $eventId,
                'client_id' => $stream->client_id,
                'channel' => $stream->delivery_method === Stream::PUSH ? self::PUSH : self::POLL,
                'stream_id' => $stream->id,
                'jti' => $jti,
                'token' => $this->secrets->encrypt(Secrets::SECURITY_EVENT_TOKENS, $this->tokens->securityEventToken($stream->client_id, $jti, $txnHere, $subject, $eventType, [...$event, ...$own])),
                'status' => LogoutDeliveryState::Pending->value,
                'next_attempt_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }, $streams));

        $this->db->afterCommit(fn () => $this->rows()
            ->where(['event_id' => $eventId, 'channel' => self::PUSH, 'status' => LogoutDeliveryState::Pending])
            ->orderBy('id')
            ->pluck('id')
            ->each($this->dispatch(...)));

        return array_values(array_map(fn (array $delivery) => $delivery[0]->client_id, $streams));
    }

    /**
     * The event's txn as one pairwise sector sees it: the first 128 bits of
     * SHA-256 over the event's own (random, sent to nobody) and the sector,
     * written as a UUID. Apps in one sector share it, as they share subs;
     * apps in two can't join their pairwise subs on it.
     */
    private static function txnInSector(string $txn, string $sector): string
    {
        $hash = hash('sha256', "{$txn}|{$sector}");

        return implode('-', [substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12)]);
    }

    /**
     * How the stream names the person: complex, with the session where the
     * event is one session's, or iss_sub, the person alone.
     *
     * @param  array{client_id: string, sub: string, sid?: string|null}  $recipient
     * @return array<string, mixed>
     */
    private function subject(Stream $stream, array $recipient): array
    {
        $user = ['format' => 'iss_sub', 'iss' => $this->tokens->issuer(), 'sub' => $recipient['sub']];

        if ($stream->subject_format === Stream::ISS_SUB) {
            return $user;
        }

        $sid = $recipient['sid'] ?? null;

        return ['format' => 'complex', 'user' => $user, ...($sid === null ? [] : ['session' => ['format' => 'opaque', 'id' => $sid]])];
    }

    private function end(stdClass $delivery, LogoutDeliveryState $state, ?int $status, ?string $error): void
    {
        $now = $this->now();

        $this->rows()->where(['id' => $delivery->id, 'status' => LogoutDeliveryState::Pending])->update([
            'status' => $state,
            'last_status' => $status,
            'last_error' => $error === null ? null : self::shortened($error),
            'next_attempt_at' => null,
            'delivered_at' => $state === LogoutDeliveryState::Delivered ? $now : null,
            'updated_at' => $now,
        ]);
    }

    private function event(string $eventId): stdClass
    {
        return $this->db->table($this->tables->name('security_events'))->where('id', $eventId)->first(['txn', 'occurred_at', 'initiator', 'reason'])
            ?? throw new InvalidArgumentException("No security event has the ID {$eventId}.");
    }

    /** A stored time as a Unix timestamp: written in UTC (now()). */
    private function timestamp(string $stored): int
    {
        return (new DateTimeImmutable($stored, new DateTimeZone('UTC')))->getTimestamp();
    }

    private function maxAgeAgo(): DateTimeImmutable
    {
        return $this->now()->sub(new DateInterval('PT'.self::MAX_AGE_HOURS.'H'));
    }

    /** A receiver's words, kept to a length an operator reads. */
    private static function shortened(string $error): string
    {
        return mb_strimwidth($error, 0, 500, '…');
    }

    private function rows(): Builder
    {
        return $this->db->table($this->tables->name('event_deliveries'));
    }

    /** As LogoutDeliveries dispatches: a receiver that can't be reached never stops what owed it the SET. */
    private function dispatch(int $id): void
    {
        $retryUntil = $this->now()->add(new DateInterval('PT'.self::MAX_AGE_HOURS.'H'));
        $job = (new PushSecurityEvent($id, $retryUntil))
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
