<?php

namespace Lanyard\Laravel;

use Closure;
use Illuminate\Auth\DatabaseUserProvider;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Str;
use Lanyard\Contracts\HostSessions;
use Lanyard\Contracts\People;
use Lanyard\Laravel\Assurance\Verification;
use Lanyard\People\UserProviderPeople;
use Lanyard\Sessions\HostSession;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Support\UserProviderNames;
use Lanyard\Tables;
use LogicException;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use stdClass;

/**
 * The host's sign-in sessions on Laravel's own auth: a row for each sign in
 * in {prefix}host_sessions, found by the SHA-256 of a random handle that
 * only the browser's Laravel session keeps, so the handle survives the
 * session ID regenerating and goes with the session. The handle never moves:
 * a new sign in gets a new one. Listeners\SignIns starts and ends them as
 * the guard signs people in and out, and Http\Middleware\TrackHostSession
 * marks them seen.
 *
 * A session is live until it ends or idles out: alive while the Laravel
 * session is, judged without a browser from when it was last seen, within
 * session.lifetime and the minute TrackHostSession waits between marking
 * it seen. Requests that don't pass TrackHostSession aren't seen, and a
 * session that ends with the browser (expire_on_close) can't be told apart
 * on the server from one still open.
 *
 * @internal
 */
final readonly class LaravelSessions implements HostSessions
{
    /** Where the browser's Laravel session keeps what this adapter needs. */
    private const string KEY = 'lanyard_laravel';

    /** Where the browser's Laravel session keeps its handle. */
    public const string HANDLE = self::KEY.'.handle';

    /** Whose session this browser's handle is, kept beside it so telling who else is on a guard needs no query. */
    private const string OWNER = self::KEY.'.user_id';

    /** The auth.password_confirmed_at value last seen, so a new one counts once. */
    private const string CONFIRMATION_SEEN = self::KEY.'.password_confirmed_at';

    /** Set when someone other than the session's owner was on a guard since the browser last settled as the owner's: a confirmation seen meanwhile may be theirs. */
    private const string SOMEONE_ELSE = self::KEY.'.someone_else';

    /** SOMEONE_ELSE was set in this request, by then (flashed for the request): a guard may keep its user and say so no more in it. */
    private const string SOMEONE_ELSE_NOW = self::KEY.'.someone_else_now';

    /** Set when a new auth.password_confirmed_at in this request is something proved in the password's place. */
    private const string CONFIRMED_WITHOUT_PASSWORD = self::KEY.'.confirmed_without_password';

    /** At most this often, in seconds, a session is marked seen. */
    private const int SEEN_EVERY = 60;

    /** @param  Closure(): IdpSessions  $idpSessions  made when needed, as IdpSessions asks this class about its sessions; LaravelServiceProvider gives it */
    public function __construct(
        private Factory $auth,
        private Repository $config,
        private DatabaseManager $db,
        private Tables $tables,
        private ClockInterface $clock,
        private People $people,
        private Closure $idpSessions,
    ) {}

    /** Null too when the session is someone else's: the guard's user changed without a sign in. */
    public function current(Request $request): ?HostSession
    {
        $session = $request->session();
        $handle = $this->handleIn($session);
        $hostSession = $this->liveIn($session);

        if ($handle === null || $hostSession === null) {
            return null;
        }

        return new HostSession($handle, $hostSession->signedInAt);
    }

    /** This browser's session while it's live and the guard's user's (current()'s rules), as its row. */
    public function liveIn(Session $session): ?HostSessionRecord
    {
        $user = $this->guard()->user();
        $handle = $this->handleIn($session);

        if ($user === null || $handle === null) {
            return null;
        }

        $hostSession = $this->live($handle);

        return $hostSession?->isOf($user) === true ? $hostSession : null;
    }

    /** Live, and its person still found (People::find()): one deleted, or trashed, is gone. */
    public function isLive(#[SensitiveParameter] string $handle, int $now): bool
    {
        $session = $this->live($handle, $now);

        return $session !== null && $this->people->find($session->userId) !== null;
    }

    /** As Breeze's sign out does: Listeners\SignIns hears the guard's Logout and ends the session. */
    public function signOut(Request $request): void
    {
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    /**
     * Every session of theirs ends, as logging out other devices ends the
     * rest (Listeners\SignIns): each browser is signed out on its next
     * request (TrackHostSession), and their IdP sessions end now. Their
     * "remember me" token is cycled, as Laravel's own sign out does, so a
     * copy of a "remember me" cookie can't sign back in.
     */
    public function signOutEverywhere(string $userId): void
    {
        ($this->idpSessions)()->endedByHash($this->endEveryOf($userId));

        $provider = $this->guard()->getProvider();
        $user = $provider->retrieveById($userId);

        if ($user !== null && ! empty($user->getRememberToken())) {
            $provider->updateRememberToken($user, Str::random(60));
        }
    }

    /**
     * A new session for the person the guard just signed in, its handle in
     * this browser's Laravel session alone. A password confirmed before it
     * started isn't counted later. The person's sessions that are over go:
     * one that ended, or idled out, is no different to a browser that comes
     * back from one that's gone. A Login that takes the browser back to its
     * session's owner from someone else on a guard claims no password.
     *
     * ponytail: rows of someone who never signs in again stay; a scheduled
     * prune of the sessions that are over, if the table grows.
     *
     * @param  ?int  $passwordVerifiedAt  when the sign in checked the password, or null when it checked none (a "remember me" resume, a passkey)
     * @param  list<Verification>  $proofs  what the sign in proved beyond the password (Proofs held them for it)
     */
    public function start(Session $session, Authenticatable $user, ?int $passwordVerifiedAt, array $proofs = []): void
    {
        $handle = Str::random(40);
        $userId = (string) $user->getAuthIdentifier();
        $now = $this->now();

        // Back to the owner from someone else (authenticated()) with a Login,
        // as Auth::login($original) ending an impersonation does: no password.
        if ($session->get(self::SOMEONE_ELSE) === true && $session->get(self::OWNER) === $userId) {
            $passwordVerifiedAt = null;
        }

        $this->table()->where('user_id', $userId)->whereNot(fn (Builder $live) => $this->whereLive($live, $now))->delete();
        $this->table()->insert([
            'handle_hash' => IdpSessions::hashOf($handle),
            'user_id' => $userId,
            'signed_in_at' => $now,
            'password_verified_at' => $passwordVerifiedAt,
            'proofs' => self::encode($proofs),
            'last_seen_at' => $now,
        ]);

        $session->forget(self::KEY);
        $session->put(self::HANDLE, $handle);
        $session->put(self::OWNER, $userId);
        $session->put(self::CONFIRMATION_SEEN, $session->get('auth.password_confirmed_at'));
    }

    /** This browser's handle, if its Laravel session has one. */
    public function handleIn(Session $session): ?string
    {
        $handle = $session->get(self::HANDLE);

        return is_string($handle) ? $handle : null;
    }

    /** This browser's handle, which its Laravel session no longer keeps. */
    public function pullHandle(Session $session): ?string
    {
        $handle = $this->handleIn($session);
        $session->forget(self::KEY);

        return $handle;
    }

    /** The session behind this handle, while it's live at $now (now, by default). */
    public function live(#[SensitiveParameter] string $handle, ?int $now = null): ?HostSessionRecord
    {
        $row = $this->whereLive($this->table(), $now ?? $this->now())->where('handle_hash', IdpSessions::hashOf($handle))->first();

        return $row instanceof stdClass ? HostSessionRecord::from($row) : null;
    }

    /**
     * This browser came back in its session: marked seen, at most once a
     * minute, and a password the host confirmed since it was last here
     * (outside the requests TrackHostSession sees) is a proof of the
     * password now, on the clock. Only a change of auth.password_confirmed_at
     * counts, never its value: a host's confirm may write it on PHP's clock
     * (Breeze's does), which Laravel's test time doesn't move. One seen
     * while someone else was on a guard (authenticated()) counts for nobody.
     */
    public function seen(Session $session, HostSessionRecord $hostSession): void
    {
        $now = $this->now();
        $passwordConfirmed = $this->passwordConfirmedSinceLastSeen($session);

        if (! $passwordConfirmed && $hostSession->lastSeenAt > $now - self::SEEN_EVERY) {
            return;
        }

        $this->table()->where('handle_hash', $hostSession->handleHash)->whereNull('ended_at')->update([
            'last_seen_at' => $now,
            ...($passwordConfirmed ? ['password_verified_at' => $now] : []),
        ]);
    }

    /**
     * This browser's request was handled: a password the host confirmed in
     * it is proved now, so it counts from when it was confirmed, not from
     * whenever the browser next comes back, and the Laravel session the
     * response saves holds it as seen, so a copy of that session sent again
     * brings nothing new. What stood in for the password stands in for a
     * confirmation made by now and no later one. While the guard's user is
     * someone else the confirmation waits, and counts for nobody once the
     * owner is back (authenticated()).
     */
    public function handled(Session $session): void
    {
        $hostSession = $this->confirmationIsNew($session) ? $this->liveIn($session) : null;

        if ($hostSession !== null) {
            $this->seen($session, $hostSession);
        }

        $this->settled($session, $this->guard()->user());
        $session->forget(self::CONFIRMED_WITHOUT_PASSWORD);
    }

    /**
     * Someone was on a guard in this browser (Laravel's Authenticated, which
     * a session guard fires as it finds its user and on setUser()). When it
     * isn't the session's owner, as an impersonation, a quiet login or a
     * user of another guard (staff, say) is, every password confirmation
     * seen until the browser next settles as the owner's counts for nobody:
     * auth.password_confirmed_at is one value for the whole Laravel session,
     * and says nothing of whose password was checked. Only a guard on the
     * same user provider as lanyard.guard's (sameProviderAsTheOwners()),
     * with the owner on it, is the owner: two names may be two tables. A
     * guard fires it once a request as it finds its user, so it's marked for
     * the rest of the request too: the settling before it (TrackHostSession)
     * mustn't forget someone the host's middleware found earlier in it.
     */
    public function authenticated(Store $session, string $guard, Authenticatable $user): void
    {
        $owner = $this->ownerIn($session);
        $sameProvider = $this->sameProviderAsTheOwners($guard);

        if ($owner !== null && (! $sameProvider || (string) $user->getAuthIdentifier() !== $owner)) {
            $session->put(self::SOMEONE_ELSE, true);
            $session->now(self::SOMEONE_ELSE_NOW, true);
        }
    }

    /**
     * The browser settled with $user on lanyard.guard (TrackHostSession
     * before the request, handled() after it), any new confirmation seen:
     * when that's the session's owner, someone else on a guard before now
     * no longer stops a later confirmation counting. Before the request,
     * only someone else seen in an earlier request: a confirmation later in
     * this one may be theirs, which handled() sees before it settles.
     */
    public function settled(Session $session, ?Authenticatable $user, bool $beforeTheRequest = false): void
    {
        if ($beforeTheRequest && $session->get(self::SOMEONE_ELSE_NOW) === true) {
            return;
        }

        if ($user !== null && (string) $user->getAuthIdentifier() === $this->ownerIn($session)) {
            $session->forget(self::SOMEONE_ELSE);
        }
    }

    /**
     * Add a proof to this live session. ponytail: read, add, write back, so
     * a proof a concurrent request of the same browser records can be lost
     * (asked for again); lock the row if that shows.
     */
    public function prove(HostSessionRecord $hostSession, Verification $verification): void
    {
        $this->table()->where('handle_hash', $hostSession->handleHash)->whereNull('ended_at')->update([
            'proofs' => self::encode([...$hostSession->proofs, $verification]),
        ]);
    }

    /**
     * A new auth.password_confirmed_at in this request isn't a password:
     * something proved in its place, as a passkey answers laravel/passkeys'
     * confirmation, which marks the password confirmed (handled() forgets it
     * once the request is done).
     */
    public function confirmedWithoutPassword(Session $session): void
    {
        $session->put(self::CONFIRMED_WITHOUT_PASSWORD, true);
    }

    /** End the session behind this handle, unless it ended already. */
    public function end(#[SensitiveParameter] string $handle): void
    {
        $this->table()->where('handle_hash', IdpSessions::hashOf($handle))->whereNull('ended_at')->update(['ended_at' => $this->now()]);
    }

    /**
     * End every session of this person's that hasn't ended, but the one
     * behind $exceptHandle.
     *
     * @return array<int, string> the hashes of their handles
     */
    public function endEveryOf(string $userId, #[SensitiveParameter] ?string $exceptHandle = null): array
    {
        $hashes = $this->table()->where('user_id', $userId)->whereNull('ended_at')
            ->when($exceptHandle !== null, fn (Builder $sessions) => $sessions->where('handle_hash', '!=', IdpSessions::hashOf((string) $exceptHandle)))
            ->pluck('handle_hash')->map(strval(...))->all();

        $this->table()->whereIn('handle_hash', $hashes)->whereNull('ended_at')->update(['ended_at' => $this->now()]);

        return $hashes;
    }

    /** The guard these sessions are signed in with (lanyard.guard): Laravel's session guard, whose events start and end them. */
    public function guard(): SessionGuard
    {
        $name = $this->config->get('lanyard.guard');
        $guard = $this->auth->guard($name);

        return $guard instanceof SessionGuard ? $guard : throw new LogicException(sprintf(
            'lanyard/laravel follows the sign ins of a session guard, and lanyard.guard ("%s") is a %s. Set lanyard.guard in config/lanyard.php to a guard with the session driver (config/auth.php\'s web is one), or use another Lanyard adapter.',
            is_string($name) ? $name : '',
            $guard::class,
        ));
    }

    /**
     * Whether this is one of the guard's people (lanyard.guard) as its user
     * provider loads them now, not another provider's user with the same
     * key: an ID is unique only within one table, and the events with no
     * guard (a password reset of any broker, Fortify's, laravel/passkeys')
     * may be about someone of another guard. For an Eloquent provider, a
     * record of its model (UserProviderPeople::isModelOf(): the class, the
     * connection, the table and the identifier's name), asking no database.
     * For any other, what retrieveById() loads for that ID: the same model
     * (is()), or an equal object, as two database providers both give
     * GenericUser and only their rows' content can tell them apart, so a row
     * of another table that matches in every column passes. After a
     * credential change ($credentialChanged) a GenericUser is compared
     * without its password, "remember me" token and timestamps, which a
     * reset may change before it fires, so there a row matching in every
     * other column passes.
     * Anything else that differs from what the provider loads now is not
     * theirs: the proof or the change is dropped.
     */
    public function isGuards(Authenticatable $user, bool $credentialChanged = false): bool
    {
        $provider = $this->guard()->getProvider();

        if ($provider instanceof EloquentUserProvider) {
            return UserProviderPeople::isModelOf($provider, $user);
        }

        $found = $provider->retrieveById($user->getAuthIdentifier());

        return match (true) {
            $found === null => false,
            $found instanceof Model && $user instanceof Model => $found->is($user),
            $found instanceof GenericUser && $user instanceof GenericUser && $credentialChanged => self::beforeAChange($found) == self::beforeAChange($user),
            default => $found == $user,
        };
    }

    /** Not ended, and seen within the Laravel session's lifetime and the minute between two marks. */
    private function whereLive(Builder $sessions, int $now): Builder
    {
        $idleLimit = (int) $this->config->get('session.lifetime') * 60 + self::SEEN_EVERY;

        return $sessions->whereNull('ended_at')->where('last_seen_at', '>=', $now - $idleLimit);
    }

    /**
     * Whether a guard's users are lanyard.guard's provider's. lanyard.guard
     * itself always is. A session guard (SessionGuard, whatever its driver's
     * name) is when its provider's name resolves to the owners' (one without
     * a provider has the default one, UserProviderNames) and the provider it
     * actually has holds the same people (sameUsers()): a host's own
     * Auth::extend() driver may name none and build the guard on a provider
     * of its own. Any other guard, whose provider can't be asked, is only
     * when it names that provider: one that names none may find its users
     * anywhere. A guard config/auth.php doesn't define is no one's.
     */
    private function sameProviderAsTheOwners(string $guard): bool
    {
        $ownersGuard = $this->config->get('lanyard.guard') ?? $this->config->get('auth.defaults.guard');

        if ($guard === $ownersGuard) {
            return true;
        }

        if (! is_array($this->config->get("auth.guards.{$guard}"))) {
            return false;
        }

        $owners = UserProviderNames::ofGuard($this->config, $ownersGuard);
        $theirs = $this->auth->guard($guard);

        if ($theirs instanceof SessionGuard) {
            return UserProviderNames::ofGuard($this->config, $guard) === $owners
                && self::sameUsers($theirs->getProvider(), $this->guard()->getProvider());
        }

        return $this->config->get("auth.guards.{$guard}.provider") === $owners;
    }

    /**
     * Whether two user providers hold the same people: the same instance; two
     * Eloquent providers of the same model class on the same connection and
     * table, identified by the same attribute (as UserProviderPeople::isModelOf()
     * reasons); or two database providers on the same connection (the one
     * instance the database manager gives for its name) and table.
     * Any other pair is not.
     */
    private static function sameUsers(UserProvider $theirs, UserProvider $owners): bool
    {
        if ($theirs === $owners) {
            return true;
        }

        if ($theirs instanceof EloquentUserProvider && $owners instanceof EloquentUserProvider) {
            $their = $theirs->createModel();
            $owner = $owners->createModel();

            return $their::class === $owner::class
                && $their->getConnection()->getName() === $owner->getConnection()->getName()
                && $their->getTable() === $owner->getTable()
                && $their->getAuthIdentifierName() === $owner->getAuthIdentifierName();
        }

        if ($theirs instanceof DatabaseUserProvider && $owners instanceof DatabaseUserProvider) {
            return (fn (): array => [$this->connection, $this->table])->call($theirs)
                === (fn (): array => [$this->connection, $this->table])->call($owners);
        }

        return false;
    }

    private function passwordConfirmedSinceLastSeen(Session $session): bool
    {
        if (! $this->confirmationIsNew($session)) {
            return false;
        }

        $session->put(self::CONFIRMATION_SEEN, $session->get('auth.password_confirmed_at'));

        return $session->pull(self::CONFIRMED_WITHOUT_PASSWORD) !== true && $session->get(self::SOMEONE_ELSE) !== true;
    }

    /** Whose this browser's session is: kept beside the handle, or, for one started before the adapter kept it, its row's (while live). */
    private function ownerIn(Session $session): ?string
    {
        $owner = $session->get(self::OWNER);

        if (is_string($owner)) {
            return $owner;
        }

        $handle = $this->handleIn($session);
        $owner = $handle === null ? null : $this->live($handle)?->userId;

        if ($owner !== null) {
            $session->put(self::OWNER, $owner);
        }

        return $owner;
    }

    private function confirmationIsNew(Session $session): bool
    {
        $confirmedAt = $session->get('auth.password_confirmed_at');

        return $confirmedAt !== null && $confirmedAt !== $session->get(self::CONFIRMATION_SEEN);
    }

    /** @return array<string, mixed> its attributes but those a credential change may write: the password, the "remember me" token and the timestamps */
    private static function beforeAChange(GenericUser $user): array
    {
        $attributes = (fn (): array => $this->attributes)->call($user);

        return array_diff_key($attributes, array_flip([$user->getAuthPasswordName(), $user->getRememberTokenName(), 'created_at', 'updated_at']));
    }

    /** @param  list<Verification>  $proofs */
    private static function encode(array $proofs): ?string
    {
        return $proofs === [] ? null : json_encode(array_map(fn (Verification $verification) => $verification->toArray(), $proofs), JSON_THROW_ON_ERROR);
    }

    private function table(): Builder
    {
        return $this->db->table($this->tables->name('host_sessions'));
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
