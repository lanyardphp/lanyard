<?php

namespace Lanyard\Sessions;

use DateTimeInterface;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Lanyard\Contracts\HostSessions;
use Lanyard\Security\Secrets;
use Lanyard\SecurityEvents\LogoutDeliveries;
use Lanyard\SecurityEvents\LogoutDeliveryState;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * IdP sessions: the host sessions clients were given tokens in, each under a
 * random ID of its own. A host session's handle may change when it moves to
 * a new record ("remember me", a step-up, a cookie session rotating), so
 * everything else points at this ID: the code, the access tokens, and the
 * sid each client knows the session by. The handle itself is never stored:
 * only its SHA-256, to find the session by, and an encrypted copy, to ask
 * the host about it later.
 *
 * The host's adapter tells this class what happens to its sessions:
 * moved(), ended() (or endedByHash(), for an adapter that keeps only the
 * hashes), everyoneSignedOut().
 */
final readonly class IdpSessions
{
    /** @internal the container builds it */
    public function __construct(
        private HostSessions $host,
        private SecurityEvents $events,
        private LogoutDeliveries $deliveries,
        private DatabaseManager $db,
        private Tables $tables,
        private ClockInterface $clock,
        private Secrets $secrets,
        private ExceptionHandler $handler,
    ) {}

    /**
     * The IdP session of this host session, started on its first
     * authorization. Two authorize requests at once start one: whichever
     * inserts first, the other reads it back.
     */
    public function of(HostSession $session): string
    {
        $now = UtcDateTime::now($this->clock);

        $this->db->table($this->tables->name('sessions'))->insertOrIgnore([
            'id' => Str::random(40),
            'handle_hash' => self::hashOf($session->handle),
            'encrypted_handle' => $this->secrets->encrypt(Secrets::SESSION_HANDLES, $session->handle),
            'authenticated_at' => $session->authenticatedAt,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = $this->db->table($this->tables->name('sessions'))->where('handle_hash', self::hashOf($session->handle))->value('id');

        return is_string($id) ? $id : throw new RuntimeException('The host session ended while its IdP session was being started.');
    }

    /**
     * Whether the IdP session is still on, and its host session with it.
     *
     * A locking read: it waits for an end() that is under way, so a code
     * exchange that asks after storing its token either finds the session
     * ended or asked before end() began, which then revokes that token.
     */
    public function isLive(string $id): bool
    {
        $encryptedHandle = $this->db->table($this->tables->name('sessions'))->where('id', $id)->whereNull('ended_at')->sharedLock()->value('encrypted_handle');

        if (! is_string($encryptedHandle)) {
            return false;
        }

        return $this->host->isLive($this->secrets->decrypt(Secrets::SESSION_HANDLES, $encryptedHandle), $this->clock->now()->getTimestamp());
    }

    /**
     * The sid this client knows the IdP session by: the same one for every
     * token in the session, a new random one for each client, and a new one
     * again after the client was owed a logout token in it. Two code
     * exchanges at once agree on whichever was inserted first.
     */
    public function sid(string $id, string $clientId, string $sub): string
    {
        $now = $this->clock->now();

        $this->db->table($this->tables->name('session_clients'))->insertOrIgnore([
            'idp_session_id' => $id,
            'client_id' => $clientId,
            'sid' => Str::random(43),
            'sub' => $sub,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (string) $this->db->table($this->tables->name('session_clients'))
            ->where(['idp_session_id' => $id, 'client_id' => $clientId])
            ->whereNull('security_event_id')
            ->value('sid');
    }

    /**
     * Whether the client is still signed in to the IdP session of this host
     * session, under this sid. A sid the client was signed out of (its row
     * names a security event, kept until the logout token is delivered or
     * pruned) no longer counts, though the IdP session goes on.
     */
    public function sidMatches(#[SensitiveParameter] string $handle, string $clientId, string $sid): bool
    {
        $sessions = $this->tables->name('sessions');
        $sessionClients = $this->tables->name('session_clients');

        return $this->db->table($sessionClients)
            ->join($sessions, "{$sessions}.id", '=', "{$sessionClients}.idp_session_id")
            ->where("{$sessions}.handle_hash", self::hashOf($handle))
            ->where(["{$sessionClients}.client_id" => $clientId, "{$sessionClients}.sid" => $sid])
            ->whereNull("{$sessionClients}.security_event_id")
            ->exists();
    }

    /** The host session moved to a new handle: the IdP session, and every reference to it, stays. */
    public function moved(#[SensitiveParameter] string $fromHandle, #[SensitiveParameter] string $toHandle): void
    {
        $this->db->table($this->tables->name('sessions'))->where('handle_hash', self::hashOf($fromHandle))->update([
            'handle_hash' => self::hashOf($toHandle),
            'encrypted_handle' => $this->secrets->encrypt(Secrets::SESSION_HANDLES, $toHandle),
            'updated_at' => UtcDateTime::now($this->clock),
        ]);
    }

    /**
     * These host sessions ended.
     *
     * @param  iterable<string>  $handles
     */
    public function ended(#[SensitiveParameter] iterable $handles): void
    {
        $this->endedByHash(collect($handles)->map(self::hashOf(...)));
    }

    /**
     * The host sessions with these handle hashes (hashOf()) ended: for an
     * adapter that keeps only the hash of each handle, never the handle, and
     * so can end sessions of other browsers, or a deleted user's, at once.
     *
     * @param  iterable<string>  $hashes
     */
    public function endedByHash(iterable $hashes): void
    {
        $this->end($this->db->table($this->tables->name('sessions'))->whereIn('handle_hash', collect($hashes))->pluck('id'));
    }

    /**
     * Everyone who had signed in by then was signed out: every IdP session
     * of theirs ends, whatever handle its host session has moved to since.
     */
    public function everyoneSignedOut(int $at): void
    {
        $this->db->table($this->tables->name('sessions'))->whereNull('ended_at')->where('authenticated_at', '<=', $at)
            ->chunkById(1000, fn (Collection $sessions) => $this->end($sessions->pluck('id')));
    }

    /**
     * End every IdP session whose host session is over though nothing said
     * so: idled out or expired (a host often only notices on that session's
     * next request), or gone. Live sessions are left alone.
     */
    public function sweep(): void
    {
        $now = $this->clock->now()->getTimestamp();

        $this->db->table($this->tables->name('sessions'))->whereNull('ended_at')->select(['id', 'encrypted_handle'])
            ->chunkById(1000, fn (Collection $chunk) => $this->end($chunk
                ->filter(fn (stdClass $session) => $this->isOver($session->encrypted_handle, $now))
                ->pluck('id')));
    }

    /**
     * Delete the IdP sessions that ended before then, once every client's
     * logout token is delivered or failed, with what is left of their
     * client rows: the failed deliveries, kept until now for someone to look
     * at. Their access tokens were revoked when they ended.
     *
     * ponytail: one DELETE; chunk it if a backlog ever makes that too big.
     *
     * @return int how many were deleted
     */
    public function prune(DateTimeInterface $endedBefore): int
    {
        $sessions = $this->tables->name('sessions');
        $sessionClients = $this->tables->name('session_clients');
        $eventDeliveries = $this->tables->name('event_deliveries');

        return $this->db->table($sessions)
            ->where('ended_at', '<', UtcDateTime::of($endedBefore))
            ->whereNotExists(fn (Builder $deliveries) => $deliveries->from($eventDeliveries)
                ->join($sessionClients, "{$sessionClients}.id", '=', "{$eventDeliveries}.session_client_id")
                ->whereColumn("{$sessionClients}.idp_session_id", "{$sessions}.id")
                ->where("{$eventDeliveries}.status", LogoutDeliveryState::Pending))
            ->delete();
    }

    /**
     * End these IdP sessions, each only once, whoever gets there first: the
     * pipeline revokes their access tokens and owes every client that had a
     * token in one a logout token. All of that is one transaction, so a
     * failure part way leaves the session live for the sweep, and the
     * logout tokens are sent once it commits: a send that never happens
     * leaves the delivery pending, for the sweep to send again. A code
     * exchange looks at the session again after storing its token and sid
     * (IdTokenResponse), so this finds them, or the exchange finds the
     * session ended.
     *
     * @param  Collection<int, string>  $ids
     */
    private function end(Collection $ids): void
    {
        $eventIds = $this->db->transaction(function () use ($ids) {
            $ended = $ids->filter($this->markEnded(...))->values();

            return $ended->isEmpty() ? [] : $this->events->sessionsEnded($ended);
        });

        if ($eventIds !== []) {
            $this->db->afterCommit(fn () => $this->deliveries->send($eventIds));
        }
    }

    /**
     * Whether the host session behind an IdP session is over. One that can't
     * be checked, because no configured secret opens its handle
     * (LANYARD_SECRETS lost the secret it was encrypted with) or the host's
     * check threw (a cache or database blip, an app's sign-in rule failing
     * on one user's data), is reported on every sweep and left live: ending
     * it would sign everyone out over a secret replaced by mistake or a
     * blip, and stopping would leave every other session unswept.
     */
    private function isOver(string $encryptedHandle, int $now): bool
    {
        try {
            return ! $this->host->isLive($this->secrets->decrypt(Secrets::SESSION_HANDLES, $encryptedHandle), $now);
        } catch (Throwable $exception) {
            $this->handler->report($exception);

            return false;
        }
    }

    /** False when something else ended it first. Its key goes, so a key is only ever on a live session. */
    private function markEnded(string $id): bool
    {
        $now = UtcDateTime::now($this->clock);

        return $this->db->table($this->tables->name('sessions'))->where('id', $id)->whereNull('ended_at')->update([
            'handle_hash' => null,
            'encrypted_handle' => null,
            'ended_at' => $now,
            'updated_at' => $now,
        ]) === 1;
    }

    /** What an IdP session is found by: plain SHA-256, as a handle is long and random, and no secret's rotation can orphan it. */
    public static function hashOf(#[SensitiveParameter] string $handle): string
    {
        return hash('sha256', $handle);
    }
}
