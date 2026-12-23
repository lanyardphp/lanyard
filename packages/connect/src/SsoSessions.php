<?php

namespace Lanyard\Connect;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Psr\Clock\ClockInterface;
use SessionHandlerInterface;
use stdClass;

/**
 * Which local sessions belong to which provider session: a row per signed-in
 * session (provider, sub, sid, session ID, created_at, in sso_sessions or
 * lanyard-connect.tables.sessions), so a back-channel logout finds them on
 * any session driver, and only among the rows of the provider that signed
 * it. Works with any OpenID client: call remember() once the person is
 * signed in.
 *
 * created_at and updated_at are written, and compared, in UTC (utc()),
 * whatever app.timezone is: the column holds no zone and the database
 * compares it as written, so in a zone with daylight saving a session begun
 * in the hour the clocks repeat would read as newer than a logout up to an
 * hour after it, or older than one before it.
 */
final readonly class SsoSessions
{
    /** The claims kept in the session for the signed-in person. */
    public const array CLAIMS = ['sub', 'email', 'email_verified', 'name', 'acr', 'amr', 'sid', 'auth_time'];

    /** @internal the container builds it */
    public function __construct(
        private ShadowUsers $users,
        private Providers $providers,
        private DatabaseManager $db,
        private SessionManager $sessions,
        private Repository $config,
        private ClockInterface $clock,
    ) {}

    /**
     * Tie this (just signed in) session to the provider session its claims
     * name: sub, and sid when the provider gave one. Call it after the
     * session ID was regenerated for the sign in, as Auth::login() does.
     *
     * @param  array<string, mixed>  $claims  the validated ID token's, at least sub
     */
    public function remember(Session $session, string $provider, array $claims): void
    {
        $session->put('oidc.provider', $provider);
        $session->put('oidc.claims', Arr::only($claims, self::CLAIMS));
        $now = self::utc($this->clock->now());

        $this->rows()->insert([
            'provider' => $provider,
            'sub' => $claims['sub'],
            'sid' => $claims['sid'] ?? null,
            'session_id' => $session->getId(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Whether this session's provider session is still on: no back-channel
     * logout ended it. Found by sid, or without one by this session's ID.
     */
    public function isLive(Session $session): bool
    {
        return $this->ofProviderSession($session)->exists();
    }

    /** This local session is about to be tied to another sign in: its row goes. */
    public function forget(Session $session): void
    {
        $this->rows()->where('session_id', $session->getId())->delete();
    }

    /**
     * This browser's provider session is over (signing out): its rows go,
     * which with a sid are those of every local session it had.
     */
    public function forgetProviderSession(Session $session): void
    {
        $this->ofProviderSession($session)->delete();
    }

    /**
     * End local sessions the provider says are over (a logout token, a
     * pushed SET): those of its session (sid), or without one every session
     * of the person (sub). Only sessions that began before the event (plus
     * the leeway) end, so a late or repeated message never ends a newer
     * sign in, and carrying one out twice is harmless.
     *
     * @param  string|null  $sub  required without a sid
     * @param  int  $before  when the event happened, a Unix time on the provider's clock
     */
    public function end(Provider $provider, ?string $sub, ?string $sid, int $before): void
    {
        $this->destroy($this->begunBefore($provider, $sub, $sid, $before)->pluck('session_id'));
    }

    /**
     * The person's identity at the provider (its name) was disconnected:
     * every local session it signed in ends.
     */
    public function endSignedInBy(string $provider, string $sub): void
    {
        $this->destroy($this->rows()->where('provider', $provider)->where('sub', $sub)->pluck('session_id'));
    }

    /** @param  Collection<int, string>  $sessionIds */
    private function destroy(Collection $sessionIds): void
    {
        $store = $this->store();
        $sessionIds->each(fn (string $id) => $store->destroy($id));

        $this->rows()->whereIn('session_id', $sessionIds)->delete();
    }

    /**
     * The provider says the assurance of these sessions fell (CAEP
     * assurance-level-change): a verification from before then no longer
     * counts, so RequireRecentVerification sends the person back. Matched
     * as end() matches them.
     *
     * @param  int  $at  when the level fell, a Unix time on the provider's clock
     */
    public function forgetStepUp(Provider $provider, string $sub, ?string $sid, int $at): void
    {
        $this->begunBefore($provider, $sub, $sid, $at)
            ->where(fn (Builder $rows) => $rows->whereNull('step_up_lapsed_at')->orWhere('step_up_lapsed_at', '<', $at))
            ->update(['step_up_lapsed_at' => $at]);
    }

    /** When the provider last said this session's assurance fell, on its clock; null if it never did. */
    public function stepUpLapsedAt(Session $session): ?int
    {
        $lapsedAt = $this->ofProviderSession($session)->max('step_up_lapsed_at');

        return $lapsedAt === null ? null : (int) $lapsedAt;
    }

    /**
     * Forget the rows of local sessions that ended on their own (expired, or
     * signed out some other way). Rows younger than the session lifetime
     * stay: their session can't have expired, and may not be written yet.
     *
     * @return int how many rows went
     */
    public function pruneEnded(): int
    {
        if (! $this->canPrune()) {
            throw ConnectMisconfigured::cannotPruneCookieSessions();
        }

        $store = $this->store();
        $ended = $this->rows()
            ->where('created_at', '<', self::utc($this->clock->now())->sub(new DateInterval('PT'.(int) $this->config->get('session.lifetime', 120).'M')))
            ->lazyById()
            ->filter(fn (stdClass $row) => $store->read($row->session_id) === '')
            ->pluck('id');

        return $ended->chunk(500)->sum(fn ($ids) => $this->rows()->whereIn('id', $ids->all())->delete());
    }

    /** Whether pruneEnded() can tell which sessions ended: not on the cookie driver, which keeps them in the browser. */
    public function canPrune(): bool
    {
        return ! $this->store() instanceof CookieSessionHandler;
    }

    /**
     * The person's sessions in the database session store, for rows written
     * without sub. Other stores can't be searched by user.
     *
     * @return array<int, string>
     */
    private function storedSessionsOf(Provider $provider, string $sub): array
    {
        $userId = $this->users->idOf($provider, $sub);

        if (! $this->store() instanceof DatabaseSessionHandler || $userId === null) {
            return [];
        }

        return $this->db->connection($this->config->get('session.connection'))->table($this->config->get('session.table', 'sessions'))
            ->where('user_id', $userId)->pluck('id')->map(strval(...))->all();
    }

    /** Where a back-channel logout ends sessions: lanyard-connect.session_store, else the app's session driver. */
    private function store(): SessionHandlerInterface
    {
        return $this->sessions->driver($this->config->get('lanyard-connect.session_store'))->getHandler();
    }

    private function begunBefore(Provider $provider, ?string $sub, ?string $sid, int $before): Builder
    {
        return $this->rows()
            ->where('provider', $provider->name)
            ->where('created_at', '<=', self::utc($this->clock->now()->setTimestamp($before + $provider->leeway)))
            ->when($sid !== null,
                fn (Builder $rows) => $rows->where('sid', $sid),
                fn (Builder $rows) => $rows->where(fn (Builder $rows) => $rows
                    ->where('sub', $sub)
                    ->orWhereIn('session_id', $this->storedSessionsOf($provider, (string) $sub))));
    }

    private function ofProviderSession(Session $session): Builder
    {
        $sid = $session->get('oidc.claims.sid');

        return $this->rows()
            ->where('provider', $session->get('oidc.provider', $this->providers->defaultName()))
            ->when(is_string($sid),
                fn (Builder $rows) => $rows->where('sid', $sid),
                fn (Builder $rows) => $rows->where('session_id', $session->getId()));
    }

    /** The moment in UTC, as created_at is kept: the query builder writes a date in its own zone. */
    private static function utc(DateTimeInterface $at): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));
    }

    private function rows(): Builder
    {
        return $this->db->table((string) $this->config->get('lanyard-connect.tables.sessions'));
    }
}
