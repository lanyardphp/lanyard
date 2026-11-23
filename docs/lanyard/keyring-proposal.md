# A step-up check that starts nothing, unlisted log entries, session-ended events and a timeout sweep

Lanyard is an OpenID Connect provider for Laravel that we're building on Keyring. A Laravel app installs it and becomes the identity provider for its other apps, and Keyring does the signing in. Lanyard talks to Keyring through a small adapter package. Lanyard isn't public yet. I can share the adapter if it helps.

An OIDC provider has to tell apps when the user's session at the provider ends. In Back-Channel Logout 1.0 the provider keeps track of which apps are logged in to each session and posts each one a logout token with the `sid` it gave that app ([sections 2.3 and 2.4](https://openid.net/specs/openid-connect-backchannel-1_0.html)). The CAEP session-revoked event ([section 3.1](https://openid.net/specs/openid-caep-1_0-final.html)) needs the same thing. For both we need Keyring to tell us which session ended, whatever ended it. Some authorize requests must also get an answer without the user seeing any page at all.

Thanks for #105 to #109. They cover most of what we'd drafted, so these are left out here:

- Documenting the reads an integration needs: #108 documents reading what a session proved and replaces running the step-up middleware by hand with `StepUp::unlessMet()`, and #105's `Sessions::stillSignedIn()` replaces the session reads.
- Carrying on after enrollment and after a forced password change: #109.
- Carrying on as a guest when a dead session is found on chosen routes: #107.
- Following a session when it moves to a new record: #105's stable handles, in place of the "session moved" event.

What's left is four changes on top of those PRs. Until they land, the adapter decorates the `SessionRegistry` binding, runs a sweep of its own and writes its security log entries with no user, and Lanyard puts the session back after running Keyring's step-up for a request that mustn't show a page. It works on v0.1.0 with both registry drivers. Items 1 and 2 stand alone, though item 1 builds on #108. Item 3 builds on #106 and on #105's handles, and item 4 needs item 3. Items 1 to 3 change nothing unless an app uses them. Item 4 changes a few things apps can see, listed under its Backwards compatibility.

Links and line numbers are for v0.1.0 (1a891b9), which Lanyard runs. v0.2.0 changes none of the code cited here, though lines move in `CacheSessionRegistry.php`, `KeyringServiceProvider.php`, `RiskEngine.php` and `SecurityLog.php`, and in the docs. The open PRs move some lines too.

1. Ask whether a request meets a step-up without starting one (a `meets()` method beside #108's `StepUp::unlessMet()`).
2. Security log entries about a user that stay off their activity list (a config key and one where clause).
3. An event for each session that ends, naming it (two events and a registry decorator, on #106's return values).
4. `keyring:sweep` for sessions that timed out (an optional driver interface, a method, a command, a config key and a migration; needs 3).

Happy to send any of these as a PR; tell me which you'd take.

## 1. Asking whether a request meets a step-up, without starting one

### Problem

Some authorize requests must be answered without showing anything. With `prompt=none`, a session that falls short of `acr_values` or `max_age` gets `login_required` back at the app instead of a challenge page ([OIDC Core 3.1.2.1](https://openid.net/specs/openid-connect-core-1_0.html#AuthRequest), [3.1.2.6](https://openid.net/specs/openid-connect-core-1_0.html#AuthError)). So the provider has to know whether Keyring would step the user up, without Keyring starting to.

The only way to find out is to run the middleware, or with #108 `StepUp::unlessMet()`, and see whether a response comes back. When one does, the step-up has already begun. `StepUp::require()` starts a confirm attempt in the session ([`StepUp.php:38`](https://github.com/entity/keyring/blob/v0.1.0/src/Login/StepUp.php#L38), [`StepUp.php:59-73`](https://github.com/entity/keyring/blob/v0.1.0/src/Login/StepUp.php#L59-L73)), and `ConfirmationRequiredResponse` saves the request as `url.intended` ([`ConfirmationRequiredResponse.php:20`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Responses/ConfirmationRequiredResponse.php#L20)). For an account that can't meet it, `require()` calls `enrollFirst()` instead, and with #109 that saves the request as the page to carry on to after enrolling ([`StepUp.php:34-36`](https://github.com/entity/keyring/blob/v0.1.0/src/Login/StepUp.php#L34-L36)). For a request that shows nothing, that's left behind. For the next 10 minutes a visit to `/confirm` continues that attempt and asks for what the silent request needed instead of one factor, and the next confirmation the user starts there, or an email verification, lands on the silent request ([`ChallengeController.php:53-54`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Controllers/ChallengeController.php#L53-L54), [`AuthenticatedResponse.php:16`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Responses/AuthenticatedResponse.php#L16), [`VerifiedResponse.php:24`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Responses/VerifiedResponse.php#L24)). Lanyard saves the session before asking and puts it back afterwards. That works, but it means restoring a session around someone else's code.

For a level alone, the documented `SessionAssurance::level()` gives the same answer with the default limits ([`step-up.md:52-58`](https://github.com/entity/keyring/blob/v0.1.0/docs/step-up.md#L52-L58)). Freshness is the part an integration can't repeat without copying `unlessFresh()`, which #108 marks `@internal`. #108's example controller would need this check to answer `prompt=none`, since it returns `unlessMet()`'s response as it is.

### Proposed API

A boolean sibling of `unlessMet()` on `StepUp`, with the same arguments and the same exceptions:

```php
// Keyring\Login\StepUp
public function meets(Request $request, ?Assurance $level = null, ?DateTimeInterface $since = null): bool
```

`unlessMet()` returns `null` when `meets()` is true, and otherwise answers as it does now. For that, `unlessReached()` and `unlessFresh()` split at the check: each asks a boolean first and calls `require()` only when it's false. The check reads the session's verifications and builds `freshRequirement()`, whose `Attempt` values aren't stored, so `meets()` changes nothing in the session. It could also go into #108 itself, if you'd rather.

### Backwards compatibility

One new public method.

### How Lanyard would use it

The adapter asks `meets()`, and calls `unlessMet()` for Keyring's page only when a request fails it and isn't silent. Nothing is saved for a silent request, so Lanyard stops restoring the session around it.

## 2. Security log entries about a user that stay off their activity list

### Problem

`SecurityLog::record()` is documented for entry types of an app's own ([`security-log-and-emails.md:113-122`](https://github.com/entity/keyring/blob/v0.1.0/docs/security-log-and-emails.md#L113-L122)). Passing `$user` makes the entry that user's. `Keyring::activity()`, which the app calls for its security page ([`security-log-and-emails.md:181-194`](https://github.com/entity/keyring/blob/v0.1.0/docs/security-log-and-emails.md#L181-L194)), lists it ([`SecurityLog.php:123-126`](https://github.com/entity/keyring/blob/v0.1.0/src/Activity/SecurityLog.php#L123-L126), through `query()`, [`SecurityLog.php:304-307`](https://github.com/entity/keyring/blob/v0.1.0/src/Activity/SecurityLog.php#L304-L307)), and deleting the user for good deletes it ([`HasKeyring.php:68`](https://github.com/entity/keyring/blob/v0.1.0/src/Concerns/HasKeyring.php#L68)).

Some of Lanyard's entries are about a person but aren't something they did: a token issued to an app's server, or a back-channel logout an app accepted for their session. On the person's activity list they'd read as activity they don't recognise, from a server's address. The app writes that page, so it would have to know every installed package's types to leave them out. Lanyard is installed into apps it doesn't control, and those build the page the way the docs show. So Lanyard records these entries with no user, and puts the user's ID in `meta` for token entries. A force delete removes the person's own entries because they "hold the IP addresses and browsers they used" ([`HasKeyring.php:47-53`](https://github.com/entity/keyring/blob/v0.1.0/src/Concerns/HasKeyring.php#L47-L53)), but it leaves Lanyard's behind, and the token entries still hold the user's ID.

Lanyard could clean up with what's documented: hook the host's user model and, on a force delete, delete `Keyring::securityEventModel()::query()->where('meta->user_id', $id)` ([`configuration.md:469`](https://github.com/entity/keyring/blob/v0.1.0/docs/configuration.md#L469), [`security-log-and-emails.md:26`](https://github.com/entity/keyring/blob/v0.1.0/docs/security-log-and-emails.md#L26)). Every integration would then hook a model it doesn't own and run a JSON query on `meta`, and the entries would still be invisible to whatever reads a user's entries, such as `ownedBy()` and the `user` on the log channel's line ([`SecurityLog.php:254`](https://github.com/entity/keyring/blob/v0.1.0/src/Activity/SecurityLog.php#L254)).

Any package that logs what a server did about a user, such as an API token being used or a provisioning sync, has the same choice: show up on a page it didn't write, or record with no user and outlive them.

### Proposed API

```php
// config/keyring.php, under 'security_log'

// Entry types activity() leaves out: entries an integration writes about a
// user that aren't something the user did. They're still the user's, so
// they go when the user does.
'unlisted' => [],
```

`activity()` adds `->whereNotIn('type', config('keyring.security_log.unlisted'))`. Alerts come from their own list (`security_log.alerts`), so nothing else changes. The docs get a line about `security_log.unlisted` under Showing Recent Activity in `security-log-and-emails.md`.

### Backwards compatibility

A new config key, empty by default.

### How Lanyard would use it

The adapter adds its entry types to the list when it boots, and records each entry with the user it's about, where there is one. Token entries already know the user, and for a back-channel logout the adapter looks up whose session it was. A force delete then removes them with the rest.

## 3. An event for each session that ends, naming the session

### Problem

Four events are about sessions ending, and none of them says which session:

| Event | Payload |
|---|---|
| `LoggedOut` | `user` ([`LoggedOut.php:19-21`](https://github.com/entity/keyring/blob/v0.1.0/src/Events/LoggedOut.php#L19-L21)) |
| `SessionEnded` | `user`, `reason` ([`SessionEnded.php:23-26`](https://github.com/entity/keyring/blob/v0.1.0/src/Events/SessionEnded.php#L23-L26)) |
| `SessionsRevoked` | `user`, `count` ([`SessionsRevoked.php:20-23`](https://github.com/entity/keyring/blob/v0.1.0/src/Events/SessionsRevoked.php#L20-L23)) |
| `DeviceRevoked` | `user`, `device`, `reported` ([`DeviceRevoked.php:20-24`](https://github.com/entity/keyring/blob/v0.1.0/src/Events/DeviceRevoked.php#L20-L24)). A device can have several sessions, and a session can have no device. |

`RememberMeReused` carries the record it ended ([`RememberMeReused.php:23-26`](https://github.com/entity/keyring/blob/v0.1.0/src/Events/RememberMeReused.php#L23-L26)), but only in that one case. Anything an app keeps per session (a token minted for that browser, a websocket channel, a cached permission set) has the same need as Lanyard's logout tokens, and today neither the events nor the security log say which session ended.

Several ways a session ends fire no session event at all:

- A browser that signs in while it's signed in has its previous session revoked ([`Sessions.php:81-83`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/Sessions.php#L81-L83)).
- `sessions.max` revokes the sessions unused longest ([`Sessions.php:108-116`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/Sessions.php#L108-L116)).
- The device limit revokes the sessions of the devices it forgets ([`DeviceManager.php:129-131`](https://github.com/entity/keyring/blob/v0.1.0/src/Devices/DeviceManager.php#L129-L131)).
- A password change or reset ([`PasswordChanges.php:88-89`](https://github.com/entity/keyring/blob/v0.1.0/src/Changes/PasswordChanges.php#L88-L89), [`PasswordChanges.php:111`](https://github.com/entity/keyring/blob/v0.1.0/src/Changes/PasswordChanges.php#L111)) and an email change that applies or is undone ([`EmailChanges.php:388`](https://github.com/entity/keyring/blob/v0.1.0/src/Changes/EmailChanges.php#L388), [`EmailChanges.php:250`](https://github.com/entity/keyring/blob/v0.1.0/src/Changes/EmailChanges.php#L250)) end sessions too. What they fire is `PasswordChanged`, `PasswordReset`, `EmailChanged` or `EmailChangeReverted`.
- A risk response that revokes sessions ([`RiskEngine.php:141-143`](https://github.com/entity/keyring/blob/v0.1.0/src/Risk/RiskEngine.php#L141-L143)) fires `RiskAssessed`.
- Deleting a user, soft or for good ([`HasKeyring.php:58`](https://github.com/entity/keyring/blob/v0.1.0/src/Concerns/HasKeyring.php#L58), [`HasKeyring.php:63`](https://github.com/entity/keyring/blob/v0.1.0/src/Concerns/HasKeyring.php#L63)).
- `keyring:sign-out --all`, through `revokeEveryone()` ([`SignOutCommand.php:60`](https://github.com/entity/keyring/blob/v0.1.0/src/Console/SignOutCommand.php#L60)).
- The record a "remember me" cookie belongs to, ended for `not_allowed` or `risk` ([`AuthenticateSession.php:351-353`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Middleware/AuthenticateSession.php#L351-L353)).

All of these go through the `SessionRegistry` contract's `revoke()`, `revokeAll()`, `revokeDevice()` or `revokeEveryone()` ([`SessionRegistry.php:37-64`](https://github.com/entity/keyring/blob/v0.1.0/src/Contracts/SessionRegistry.php#L37-L64)). The registry is the one place where every ending can be seen, which is why Lanyard hooks it today. #106 already has the first three return the records they revoked, as groundwork for this.

### Proposed API

Two events, dispatched by a decorator that Keyring puts around whichever driver is configured.

```php
namespace Keyring\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A registered session ended: its record was revoked, by whatever route.
 * At least once per record, after the revocation is committed, so
 * listeners should be idempotent.
 */
class RegisteredSessionEnded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  non-empty-list<string>  $handles  the session's handles, as Sessions::handles() gives them
     */
    public function __construct(
        public readonly string $userType,
        public readonly string $userId,
        public readonly array $handles,
    ) {}
}

/**
 * revokeEveryone() ran: every session that signed in before the call started
 * has ended. One that signed in while it ran may also match $at and still be
 * live.
 */
class EveryoneSignedOut implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $at,
    ) {}
}
```

The events carry the user's type and ID, as `RegisteredSession` does, where other events carry `user`. `revoke($id)` only has the record, and after a force delete ([`HasKeyring.php:63`](https://github.com/entity/keyring/blob/v0.1.0/src/Concerns/HasKeyring.php#L63)) a queued listener using `SerializesModels` couldn't restore the user. It also keeps the events free of models.

The event names a session by its handle, Keyring's public name for a session, which with #105 stays the same when the session moves. The registry ID is the "remember me" cookie's value, and the docs say it never leaves the server any other way ([`devices-and-sessions.md:256`](https://github.com/entity/keyring/blob/v0.1.0/docs/devices-and-sessions.md#L256)). An event can take it out of the process: a queued listener serializes its event into the queue store. `handles` is a list because the handle still changes when APP_KEY rotates. #105's `Sessions::handles()` gives the handle under the current key and every previous one, so a listener that stored a handle before a rotation still finds it.

The decorator, say `Keyring\Sessions\DispatchingSessionRegistry`, wraps `$manager->driver()` in the binding at [`KeyringServiceProvider.php:93`](https://github.com/entity/keyring/blob/v0.1.0/src/KeyringServiceProvider.php#L93):

- `revoke($id)` dispatches for the record it returns (#106), unless that record had been replaced, since its session carries on under the same handle. A record that's gone or already revoked comes back as `null`, so nothing is dispatched. Records that go without being revoked are item 4.
- `revokeAll()` and `revokeDevice()` dispatch once per record they return.
- `revokeEveryone()` dispatches one `EveryoneSignedOut`. The cache driver can't list its records ([`CacheSessionRegistry.php:184-187`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/CacheSessionRegistry.php#L184-L187) stores a single timestamp), so one event with the time works for both drivers. The decorator takes the time after the call returns, so nothing revoked is left out. At worst, sessions that signed in while the call ran are announced too, and on the database driver, which revokes a thousand at a time until none are left ([`DatabaseSessionRegistry.php:106-121`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/DatabaseSessionRegistry.php#L106-L121)), that can be longer than a second with many sessions. Announcing too many is the safe side. If you'd rather be exact, the contract's `revokeEveryone()` could return the time it used. A listener ends whatever signed in at or before `at`, the rule both drivers apply ([`DatabaseSessionRegistry.php:114`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/DatabaseSessionRegistry.php#L114), [`CacheSessionRegistry.php:78`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/CacheSessionRegistry.php#L78)).
- Every other method passes straight through.

Both events implement `ShouldDispatchAfterCommit`, which holds an event until the open transaction commits and drops it on a rollback ([Laravel docs](https://laravel.com/docs/13.x/events#dispatching-events-after-database-transactions)). `signOutEverywhere()` revokes while holding the user's row ([`Sessions.php:577`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/Sessions.php#L577)), and `RowLock::hold()` does that in a transaction ([`RowLock.php:29-32`](https://github.com/entity/keyring/blob/v0.1.0/src/Support/RowLock.php#L29-L32)).

We also looked at having each driver dispatch the events. Every custom driver would then have to do the same, and the decorator leaves the contract as it is.

### Backwards compatibility

New classes and a decorator around the configured driver. The existing events don't change, and custom drivers need nothing beyond what #106 asks of them. Code that calls `driver()` or registry methods on `SessionRegistryManager` itself would bypass the decorator. Keyring makes no such call outside the binding above.

### How Lanyard would use it

Lanyard keeps one row per session and app, holding the `sid` it gave that app and the session's handle. On `RegisteredSessionEnded` it finds the rows with `whereIn('handle', $event->handles)`, deletes them and queues a logout token for each app. On `EveryoneSignedOut` it does the same for every row whose session signed in at or before `at`. It stores `authenticatedAt` on the row for that. These listeners replace its decorator.

## 4. A sweep that ends sessions that timed out

### Problem

Keyring ends an idle or expired session when its browser next makes a request. `AuthenticateSession` checks the record on every request ([`AuthenticateSession.php:95-101`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Middleware/AuthenticateSession.php#L95-L101), [`AuthenticateSession.php:129-139`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Middleware/AuthenticateSession.php#L129-L139)). Nothing writes "idle" into a record: `Sessions::idledOut()` works it out from `lastActivityAt` ([`Sessions.php:541-546`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/Sessions.php#L541-L546)), and the docblock of `Sessions::active()` says the record "only says so once something comes across it" ([`Sessions.php:276-290`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/Sessions.php#L276-L290)). When the browser doesn't come back:

- an idle session is never revoked, and stays in the registry until it expires, 30 days after sign in by default ([`keyring.php:261-263`](https://github.com/entity/keyring/blob/v0.1.0/config/keyring.php#L261-L263));
- `keyring:prune` then deletes the expired record without revoking it ([`DatabaseSessionRegistry.php:123-129`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/DatabaseSessionRegistry.php#L123-L129), [`PruneCommand.php:19-26`](https://github.com/entity/keyring/blob/v0.1.0/src/Console/PruneCommand.php#L19-L26));
- on the cache driver the record runs out with its TTL and no code runs at all ([`CacheSessionRegistry.php:106-112`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/CacheSessionRegistry.php#L106-L112), [`CacheSessionRegistry.php:239-242`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/CacheSessionRegistry.php#L239-L242)).

None of this fires anything, and once the record is gone nothing can announce it later: a `revoke()` for it returns `null` on either driver (#106). The security log shows these sessions signing in and never ending, and a listener for item 3's event never hears of them. For Lanyard it means an app keeps its user signed in after the provider's session timed out, until the app's own session ends. Keyring's docs describe the same limit for accounts the app has stopped letting in ([`owasp-asvs.md:287`](https://github.com/entity/keyring/blob/v0.1.0/docs/owasp-asvs.md#L287)).

### Proposed API

An optional registry capability, a method on `Sessions`, and a scheduled command.

```php
namespace Keyring\Contracts;

use Illuminate\Support\Collection;
use Keyring\Sessions\RegisteredSession;

/**
 * A registry that can find sessions that timed out without their browser
 * coming back.
 */
interface FindsTimedOutSessions
{
    /**
     * Records neither revoked nor replaced that expired by $now, or were last
     * active before the idle cutoff for their kind (remembered or not). A
     * null cutoff means no idle limit. At most $limit of them.
     *
     * @return Collection<int, RegisteredSession>
     */
    public function timedOut(int $now, ?int $idleBefore, ?int $rememberedIdleBefore, int $limit): Collection;
}
```

```php
// Keyring\Sessions\Sessions

/**
 * End sessions that timed out without coming back, $limit at a time until
 * none are left. Returns how many.
 */
public function sweep(int $limit = 1000): int;
```

```php
// config/keyring.php, under 'sessions'
'sweep_every' => '5m', // null to schedule keyring:sweep yourself
```

- `DatabaseSessionRegistry` implements `timedOut()` as one query. `expires_at` already has an index ([`2026_11_08_000003_create_keyring_sessions_table.php:27`](https://github.com/entity/keyring/blob/v0.1.0/database/migrations/2026_11_08_000003_create_keyring_sessions_table.php#L27)); `last_activity_at` would want one in a new migration.
- `sweep()` takes the time and the cutoffs once, from `sessions.idle` and `sessions.remember_idle` as `idledOut()` does. The registry `Sessions` holds comes from the container ([`Sessions.php:47-51`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/Sessions.php#L47-L51)), so it may be item 3's decorator or an app's own wrapper, and an `instanceof` check on it would fail. So `sweep()` asks the configured driver itself (`SessionRegistryManager::driver()`) for `timedOut()`, and revokes each record through the registry it holds, so item 3's decorator dispatches `RegisteredSessionEnded` for each. A revoked record drops out of the next batch, and the sweep stops when `timedOut()` returns none.
- `keyring:sweep` runs it. Keyring schedules it every `sweep_every` the way `schedulePruning()` schedules `keyring:prune` ([`KeyringServiceProvider.php:304-316`](https://github.com/entity/keyring/blob/v0.1.0/src/KeyringServiceProvider.php#L304-L316)).
- `keyring:prune` runs the sweep before `prune()`, so no record is deleted without an event, except one that expires in the moment between the two.

The sweep can run at any time, because both conditions are final. The middleware would sign out an expired or idled-out record on its next request anyway ([`AuthenticateSession.php:133`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Middleware/AuthenticateSession.php#L133), [`AuthenticateSession.php:136`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Middleware/AuthenticateSession.php#L136)), and `register()` already treats an idled-out session as over ([`Sessions.php:111`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/Sessions.php#L111)). Replaced records are left alone: they're kept until they expire so a used "remember me" cookie is still recognised ([`SessionRegistry.php:66-71`](https://github.com/entity/keyring/blob/v0.1.0/src/Contracts/SessionRegistry.php#L66-L71)).

`sessions.end_on_lapse` stays out of scope. Whether a level has lapsed depends on verification times kept in Laravel's session ([`SessionAssurance.php:181-196`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/SessionAssurance.php#L181-L196)), which the registry can't see, so those sessions still end on their next request.

The cache driver keeps an index per user and no global one ([`CacheSessionRegistry.php:214-237`](https://github.com/entity/keyring/blob/v0.1.0/src/Sessions/CacheSessionRegistry.php#L214-L237)), so it wouldn't implement the interface and the sweep would do nothing there. The docs would say so.

### Backwards compatibility

The interface is optional: custom drivers keep working and the sweep skips them. The new config key has a default, so on upgrade the sweep runs every five minutes, as pruning already runs daily by default. One thing changes that apps can see: a swept record is revoked and later pruned, so a browser that comes back after that is signed out with the reason `revoked` ([`AuthenticateSession.php:82-84`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Middleware/AuthenticateSession.php#L82-L84)), or `expired` when "remember me" brings it ([`AuthenticateSession.php:201-203`](https://github.com/entity/keyring/blob/v0.1.0/src/Http/Middleware/AuthenticateSession.php#L201-L203)), where today it gets `idle` or `expired`. That reason ends up in `SessionEnded::$reason` and in the security log's `session_ended` entry ([`RecordSecurityEvents.php:176`](https://github.com/entity/keyring/blob/v0.1.0/src/Activity/RecordSecurityEvents.php#L176)), which would then say `revoked` for a session nobody revoked. The sweep could record `session_ended` with `idle` or `expired` itself when it revokes, which would also put these endings in the log. If you'd rather not turn it on for everyone, `sweep_every` could default to `null`, with `keyring:prune` sweeping only when it's set; Lanyard's adapter would set it. The sessions list is unchanged, since `active()` already leaves out idled-out sessions.

### How Lanyard would use it

Swept sessions arrive as item 3's `RegisteredSessionEnded`. On the database driver Lanyard can then drop its own sweep and stop keeping each session's registry ID for it. On the cache driver it keeps its own.

## What Lanyard does until then

The adapter decorates the contract itself:

```php
$this->app->extend(SessionRegistry::class, fn (SessionRegistry $registry) => new NotifyingSessionRegistry($registry));
```

It sees every driver, since everything that ends a session resolves the contract, but it has the gaps items 3 and 4 describe, and a sweep of its own.

When a request that mustn't show a page would be stepped up, Lanyard puts the session back as it was (item 1). The adapter's security log entries have no user, and its token entries carry the user's ID in `meta` (item 2).

It also swaps four responses with `Keyring::respondWith()` and reads a few methods the docs don't describe. #105, #107, #108 and #109 replace those.

Related: #105 to #109 (above), #65 (records that move, `replace()`), #76 (`sessions.max`, the idle default, `revokeEveryone()`, session handles), #72 (scheduled pruning).

---

## Not part of the issue: notes for Robert

Draft only. Nothing was posted: no issue, comment or pull request anywhere.

**Status, 2026-11-21: merged and released.** Everything the proposal asked for is in keyring v0.3.0: Charlie's #105 to #111 (after his review of the seven-item version you sent; items 3 and 4 here became #110 and #111), your #112 (item 2, `security_log.unlisted`) and #113 (item 1, `StepUp::meets()`), and #114 and #115 from the reviews. Lanyard's adapter requires `^0.3`, and of what "What Lanyard does until then" describes only the invitation's `StatusResponse` is left, which only Lanyard needs (the IdP's PROGRESS.md, "Done, After the gates", keyring 0.3: checked end to end). The notes below are from before the release.

Sources:

- Keyring: `~/Developer/keyring` on `main` at 1a891b9 (tag v0.1.0), read only and not fetched. The IdP's `vendor/keyring/keyring` is v0.1.0 at 1a891b9 (`composer.lock`), and its `src/` and `config/` are identical to the checkout (`diff -rq`). On GitHub, v0.2.0 (commit bfda8c3) came out on 2026-11-20 and is `main`. `gh api repos/entity/keyring/compare/1a891b9...main`: 35 commits. In `src/` they add the opt-in `CredentialStuffing` signal (#103) with `SecurityLog::accountsFrom()` and a notify rule in `RiskEngine`, drop a `class_exists` guard in `KeyringServiceProvider::registerAboutSection()`, and change comments and coverage markers in nine other files. None touches cited code. Cited lines move in `CacheSessionRegistry` (+1 from 163), `KeyringServiceProvider` (-4 from 291, so `:304-316` is `:300-312`), `RiskEngine` (+3, `:144-146`) and `Requirement` (-1 from 209, `:250-253`; nothing in the issue cites it now). Almost every docs page was reworded too, so docs lines move; "What's Stable" says the same in v0.2.0. `ChallengeController`, `AuthenticatedResponse`, `VerifiedResponse`, `AttemptStore` and `Attempt`, newly cited in item 1, are untouched in v0.2.0.
- README "What's Stable" (`README.md:105-109`) and `tests/Feature/PublicApiTest.php` decided what the old item 1 listed; #105 and #108 now cover it. `Keyring::normalizeUsername()` is in the facade table (`configuration.md:452`), so it was never one of its asks.
- Issues: `gh issue list -R entity/keyring --state all` (one issue, #102, about PHP 8.6's `Duration`; none covers this). Pull requests (`gh pr list --state all`, `gh pr view`, `gh pr diff`, checked 2026-11-20 19:08Z): five open, all by `entity` (Charlie J), opened 17:48Z to 18:56Z, each crediting your proposal, none merged, no comments or reviews. #105 keeps a session's handle across moves (`origin` column, new migration, `Sessions::handles()`) and adds `Sessions::stillSignedIn($user, $handle)`; #106 has `revoke()` return the revoked record or null and `revokeAll()`/`revokeDevice()` return the revoked records (a contract change; the database driver still revokes expired rows, on purpose); #107 adds `sessions.continue_as_guest`; #108 adds `StepUp::unlessMet()`, moves both middleware checks into `StepUp` (`unlessReached()`/`unlessFresh()` marked `@internal`, `freshRequirement()` public) and documents reading what was proved; #109 adds `Keyring\Login\Detours` (continue after enrolling and after a held password change, saved on top-level navigations only). `replace()` came in #65 (commit f226b4f adds `SessionRegistry::replace()`); #45 only tied the remember cookie to its record.
- The adapter, IdP branch `lanyard` after the connect merge (5593cfe; `packages/keyring` is as it was at 2674e9d but for `RecordInSecurityLog`'s directory entries, 476a802), `packages/keyring`: `src/NotifyingSessionRegistry.php` (the decorator; lazy lookup at `:116-120`), `src/KeyringServiceProvider.php:49` (`extend`) and `:53-58` (the four swaps), `src/KeyringSessions.php:31-36` (`isLive()`: `latest`, `isActive`, `idledOut`), `src/KeyringAssurance.php` (`level`, `all`, `countingToward`, `Verification`, `isMetBy`; the middleware run by hand at `:54-72`, with a bare level name at `:59`), `src/KeyringPeople.php:14` (`username()`, `normalizeUsername()`), `src/Responses/*` (`RemembersWhereTheyWereGoing.php:20` remembers GETs to the listed routes only), `src/Listeners/RecordInSecurityLog.php` (`SecurityLog::record()`), `config/lanyard-keyring.php`. Core: `packages/lanyard/src/Sessions/IdpSessions.php` (`sweep()` at `:148`, `isLive()` at `:64`, `encrypted_registry_id`). Phase 1's decorator, `app/Oidc/NotifyingSessionRegistry.php` at `lanyard-gate-1`, has the same logic with static `OidcSessions` calls, so it needed no lazy lookup. The IdP repo has no remote, so nothing of Lanyard is public.
- Item 1's side effect, seen in a test before Lanyard's fix: a `prompt=none` request with `max_age=60` two minutes after signing in got `login_required`, and the session then held the silent authorize URL as `url.intended` and Keyring's confirm attempt under `keyring.attempt.confirm` (`AttemptStore::key()`, `src/Login/AttemptStore.php:118-121`) (the adapter's suite, Keyring v0.1.0). Lanyard now puts the session back in `packages/lanyard/src/Http/Controllers/AuthorizeController.php:91-101` (b2635b0). The shared protocol suite's `test_prompt_none_that_needs_a_step_up_leaves_nothing_to_come_back_to` pins `url.intended` only; the attempt key is restored but not asserted, so ask the core owner to add `assertNull(session('keyring.attempt.confirm'))`. Where the leftovers land: never at a sign in, since the login routes are guest-only (`routes/keyring.php:33`) and every sign out invalidates the session (`SignIn.php:197`, also through `AuthenticateSession::signOut()`, `:355`), and a real step-up overwrites `url.intended` first. They're picked up by a `/confirm` visit the user wasn't sent to (`ChallengeController.php:53-54` takes the leftover attempt in place of the one-factor confirm `step-up.md:89` promises, until `pending_logins.keep_for`, 10m, runs out) and by the next completed confirm or email verification (`AuthenticatedResponse.php:16`, `VerifiedResponse.php:24`; `url.intended` doesn't expire). With #109, `enrollFirst()` (`StepUp.php:34-36`) also saves the silent request through `Detours::remember()`, kept an hour for the same user. `Attempt::start()` (`src/Login/Attempt.php:79-100`) only builds a value, and `DeviceManager::find()` only reads, so `freshRequirement()` stores nothing. `level()` matching `keyring:{level}` for a bare name: `level()` is the highest L whose requirement `countingToward(L)` meets (`Assurance.php:57-63`), aal3 is aal2 plus an attested key (`Requirement.php:67-70`), and with the default limits (aal3 12h, aal2 24h) plus lapses that carry upward (`SessionAssurance.php:96-99`), reaching a level means the ones below are met. #108's example controller reads `prompt` only for `login`. v0.2.0 doesn't touch `RequireAssurance.php`, `RequireFreshVerification.php`, `StepUp.php`, `ConfirmationRequiredResponse.php`, `HasKeyring.php` or `config/keyring.php`; `SecurityLog.php` gains `accountsFrom()` (+2 lines after line 10, +36 after 172, so `:123-126` is `:125-128`, `:254` is `:292` and `:304-307` is `:342-345`), from `gh api repos/entity/keyring/compare/1a891b9...v0.2.0`.
- Item 2: `RecordInSecurityLog` in the adapter records every entry with no user. Only `lanyard.token_issued` puts `user_id` in `meta` (`:37-42`). `lanyard.logout_delivered` and `lanyard.logout_failed` carry `client_id`, `idp_session_id` and `security_event_id`, their events (`LogoutDelivered`, `LogoutFailed`) have no user, and Lanyard's `sessions` table has no user column, so the adapter would have to look the user up (Lanyard's `security_events.user_id` is nullable). `directory.lookup` holds counts (`asked`, `found`, `packages/directory/src/Http/UsersController.php:58`) for a batch of subs and `directory.invite` the invited address (`InvitesController.php:57`), so they stay with no user and the issue leaves them out. Keyring renders no security page (its `render()` pages are login, challenge/confirm, register, password reset, email verification and change, device report); `Keyring::activity()` is the app's call, and `securityEventModel()` and direct `SecurityEvent` queries are documented (`configuration.md:469`, `security-log-and-emails.md:127`, `:135`). `SecurityLog::record()` signature at `src/Activity/SecurityLog.php:50`; `entry()` records the request's IP and user agent (`:187-188`); the log channel line's `user` is at `:254`; `pullAlerts()` and `count()` filter by type, and v0.2.0's `accountsFrom()` takes a type, so unlisted types change nothing there.
- PROGRESS.md: phase 2 step 2 "From phase 1's leftovers" and its Decisions (password change built, not proposed; the password case can join item 2); 1.5's decisions (only authorize and invitation URLs remembered, own session key, why `continue` is data).
- Specs and docs opened: [OIDC Back-Channel Logout 1.0](https://openid.net/specs/openid-connect-backchannel-1_0.html) (2.3, 2.4), [CAEP 1.0](https://openid.net/specs/openid-caep-1_0-final.html) (3.1), [OIDC Core 1.0](https://openid.net/specs/openid-connect-core-1_0.html) (3.1.2.1, 3.1.2.6), Laravel 13 [events after commit](https://laravel.com/docs/13.x/events#dispatching-events-after-database-transactions) and [extending bindings](https://laravel.com/docs/13.x/container#extending-bindings).

Choices made in the draft:

- Events name sessions by handle (a list, for APP_KEY rotation, as `Sessions::handles()` from #105 gives it), never by registry ID, because queued listeners serialize their events. They carry `userType`/`userId` instead of `user`, and aren't `final`, like Keyring's other events.
- Keyring dispatches from a decorator in its own binding, so custom drivers don't change beyond #106. Drivers dispatching was the alternative.
- The decorator dispatches from what #106's `revoke()`/`revokeAll()`/`revokeDevice()` return, and skips a returned record that had been replaced, because with #105 its successor has the same handle.
- `revokeEveryone()` gets one `EveryoneSignedOut` event with a timestamp, since the cache driver can't list records. It may over-announce sessions that signed in during the call; returning the time from the contract is offered.
- The sweep is an optional driver interface, asked of the raw driver so decorators don't hide it. The cache driver can't support it, so timeouts there stay lazy. It's on by default, like pruning; opt-in is offered.
- The database driver fix (bulk revokes skipping expired records, the old item 6) is dropped: with #106 the decorator no longer reads `forUser()` before revoking, and #106 keeps revoking expired rows on purpose.
- `revoke()` of a record that's gone stays silent (no user to name, and #106 returns null); items 3 and 4 say why that's fine once the sweep runs before pruning.
- The step-up check is `StepUp::meets()` beside #108's `unlessMet()`, with the same arguments and exceptions, since #108 moved both middleware checks into `StepUp`. The old `passes()` on the middleware and the throwing alternative are gone. You could post it as a review comment on #108 instead of an issue item; the issue says it could go into #108.
- The security log ask is about where entries show, not about writing them (`record()` is documented): a config list of types `activity()` leaves out, so integration entries can belong to the user and go with them. The issue names the documented `meta` cleanup and why it's worse.
- The asks now in #105, #107, #108 and #109 are one line each, pointing to the PR.

Changed since the 2026-11-20 18:05 draft (items 4 and 5 checked against Keyring's source and the adapter, then the issue rebuilt around the open PRs):

- Items 4 and 5 are verified. Item 4 (now 1): the leftovers reach `/confirm` and the next confirm or email verification, never a sign in; `enrollFirst()` and #109 are named; `level()` covers a bare level, so freshness is what can't be repeated; `begin()` cited as `:59-73`. Item 5 (now 2): token and back-channel logout entries as the examples, the directory left out, the user's ID in `meta` for token entries only, `Keyring::activity()` as the app's call, the documented `meta` cleanup and why it's worse, a sentence on uses beyond Lanyard, a docs line, no type names, "with no user" throughout.
- Rebuilt around Charlie's five open PRs: the docs, enrollment/password and guest items and the moved event are one line each in the intro; the database driver fix is dropped; the events item builds on #106's return values and #105's handles, and loses the read-then-revoke gap paragraph; the sweep needs only the events item. Renumbered: 4 to 1, 5 to 2, 7 to 3, 9 to 4. Title, intro, overview, "What Lanyard does until then" and Related follow.
- Not applied: a `passes()` on the middleware (replaced by `meets()`); item 1's line about `passes()` and item 2's line about forgetting the key for silent requests (both items are now PR pointers); the "app's server looking them up through Lanyard's API" example (directory lookups name no person).

Changed since the 2026-11-20 16:35 draft (after the starter, the directory and the connector were built on the adapter):

- Two new standalone items, placed before the session items: 4, asking whether a request meets a step-up without starting one (found while writing the core's `prompt=none` handling: running the middleware leaves `url.intended` and a confirm attempt behind, which Lanyard now undoes), and 5, security log entries about a user that stay off their activity list (the old "found along the way" note on force deletes leaving Lanyard's entries behind, turned into an ask). The session items move from 4 to 7 to 6 to 9, with every cross-reference.
- The intro and overview count nine items, and name the session restore and the ownerless log entries among what the adapter does today. "What Lanyard does until then" says both.
- The versions line adds `SecurityLog.php`, which item 5 cites and v0.2.0 moves.
- Reading session assurance stays item 1's docs ask (`level()` is documented; `all()`, `countingToward()`, `Verification` and `isMetBy()` would be): building the starter and the directory on the adapter needed nothing more. Writing security log entries stays unasked (`record()` is documented); item 5 is about where they show.

Changed since the 2026-11-19 draft (item numbers as in the 16:35 draft):

- The title names the asks instead of "for an OIDC provider". The context describes the adapter (decorating the contract on both drivers) instead of the proof of concept's `DatabaseSessionRegistry` subclass, drops the PoC's commit and the CAEP roadmap line, and says Lanyard isn't public yet.
- The intro says which items stand alone and which change defaults (2, 4 and 7), and a numbered overview with sizes and dependencies follows it, ending with an offer to send PRs.
- Seven items, reordered: 1 docs (new), 2 enrollment and forced password change (was 4), 3 guest (new), 4 database driver fix (split out of the events item), 5 session-ended events (was 2, first draft 1), 6 moved event (was 3), 7 sweep (was 6, first draft 3). Cross-references follow.
- Item 1 lists `Keyring::username()`/`normalizeUsername()` as documented and notes the four response classes the swaps extend.
- Item 2's problem uses a generic deep link (`/invoices/42`) with `keyring.enrolled` in `web` per `policies.md`; OIDC is one line. The sketch only remembers `GET` page visits and never writes null, so a held user's JSON or post requests can't overwrite the saved URL. It says when the key is cleared, that the default responses would work too, and that the security page is the app's.
- Item 3 notes `$next` as an alternative to the redirect.
- Item 5: event classes aren't `final`, with a line on why IDs instead of `user`; "at least once per record"; the `revokeEveryone()` window is the whole call, not one second; the lock gap names force delete and non-Eloquent users; the bypass note covers registry calls on the manager; a sentence on non-OIDC uses; Lanyard's container cycle is gone.
- Item 6: the `SessionResumed` aside is gone (see below); the problem cites the docs on handles changing.
- Item 7: `sweep()` reads `timedOut()` from the raw driver, `$limit` is a batch size, the prune claim allows the one-moment race, and BC covers `expired`, the `SessionEnded`/security log reason, an opt-in default and the log gap.
- "What Lanyard does until then" is cut to the `extend()` line, one sentence on its gaps, and the swap collision.
- Related cites #65 for `replace()` (not #45) and no longer describes the tracker. The versions line lists `Requirement.php` instead of `SecurityLog.php`, which nothing cites.
- Looked at and not asked for: a public way to append security-log entries (`SecurityLog::record()` is documented for an app's own types, `security-log-and-emails.md:113-122`); reading assurance through a new API (`level()` is documented, the rest is item 1); soft deletes (`HasKeyring.php:54-61` signs a soft-deleted user out through `revokeAll()`, which the decorator sees); attestation for AAL3 (`Requirement::aal3()` needs an attested key, `Requirement.php:60-70`, set up with the documented `requireAttestation()`, `step-up.md:44`); resuming after a forced password change as an item of its own (it works today through `respondWith()`, so it joins item 2 as the same shape); signing out through `SignIn::out()` plus `LoggedOut` (documented, and it's what `AuthenticatedSessionController::destroy()` does).

Found along the way:

- `SessionResumed` (`src/Events/SessionResumed.php`) uses `SerializesModels` and carries the new `RegisteredSession`, a plain readonly object, so a queued listener for it writes the record's `id`, a live "remember me" value, into the queue store in full. It came out of the issue because SECURITY.md asks for security problems to stay out of public issues. If it's worth raising, report it privately through the repo's Security tab (Report a vulnerability).
- The draft's three PoC findings (`revokeEveryone()` missing moved sessions, rows keyed with `APP_KEY`, database driver only) were all fixed in phase 1: the decorator replaced the subclass (1.2) and rows are keyed under `OIDC_SECRETS` (1.1).
- `packages/keyring/composer.json` requires `keyring/keyring: ^0.1`, which leaves out v0.2.0. Its upgrade guide says there's nothing to change, so the constraint can widen to `^0.1 || ^0.2`.
- `docs/lanyard/keyring-proposal.md` in the IdP repo is a copy of the 18:05 draft (nine items), so it's behind this file now.
- Lanyard's security log entries have no user, and the token entries carry `user_id` in `meta`, so a force delete, which removes the user's own entries (`HasKeyring.php:68`), leaves those behind. Item 2 asks for what would fix it; until then, deciding whether that's fine is yours (Lanyard could also delete its own token entries by `meta->user_id` when a user is force deleted).
- #105's `stillSignedIn()` answers `false` for a user who hasn't verified their email address whenever registration hides taken addresses (the default), unless asked from the browser that followed the verification link (`KeyringManager::allowsSignIn()`, `src/KeyringManager.php:389-399`). Lanyard's token endpoint is a server-to-server call, so moving `isLive()` onto `stillSignedIn()` would refuse the code exchange for such a user. The adapter's `isLive()` doesn't check `allowsSignIn()` today. Worth a review comment on #105, or a check in the adapter, before relying on it.
