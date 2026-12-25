# lanyard/laravel

The plain Laravel adapter for [Lanyard](../lanyard): an app on Laravel's own auth (Breeze, Fortify, or sign-in code of its own on the session guard) becomes an OpenID Connect provider for your other apps. It follows the guard's sign ins and sign outs as host sessions, so signing out, logging out other devices and deleting an account sign people out of every app at once. It tells your apps how each person signed in (`acr`, `amr`, `auth_time`) from what your app says was proved: a password by default, and a second factor or a passkey when your app records one, or Fortify or `laravel/passkeys` does through the adapter's hooks.

## Install

In 0.x a patch version keeps working with code that uses what [the public API](https://github.com/lanyardphp/lanyard/blob/main/docs/public-api.md) lists, while a minor version may still break it before 1.0.0, and `lanyard/lanyard`'s `UPGRADING.md` says what each version asks of a host; `composer require` writes the version it installs with a caret (`^0.2.0`), which takes that minor version's patch versions and never the next minor version. The five packages are released together, at the same version. Not on Packagist yet: until it is, add the repository [the install docs](https://github.com/lanyardphp/lanyard/blob/main/docs/install.md#before-packagist) give before the `composer require` below. MIT licensed.

Requires PHP 8.5 or later (tested on 8.5 and 8.6), Laravel 13.31 or later (13.32 or later on PHP 8.6, as Lanyard's README says; the package requires the `illuminate/*` components it uses, not `laravel/framework`). 13.31 is the first whose "remember me" cookie carries the password hash, so a browser that logging out other devices signed out can't come back with its cookie, a session guard for `lanyard.guard` (`web` by default), and `lanyard/lanyard` with its own needs (its README): `LANYARD_SECRETS`, a queue worker unless the queue is `sync`, and the scheduler.

In your app's directory:

<!-- bin/ci/breeze-app runs this block as written in a fresh Breeze app: keep it a complete install. -->
```bash
composer require lanyard/lanyard lanyard/laravel
echo "LANYARD_SECRETS=1:$(openssl rand -base64 32)" >> .env   # Lanyard's own secret, never APP_KEY
php artisan migrate
php artisan lanyard:keys:rotate                                # the first signing keys
php artisan lanyard:group create staff                         # who may use your apps
# Each app that signs in through yours (it prints the app's client ID and secret),
# for the groups given (or --access=everyone for anyone with an account here):
php artisan lanyard:client "Your app" --redirect-uri=https://your-app.example/auth/callback \
    --backchannel-logout-uri=https://your-app.example/auth/backchannel-logout --access=staff
```

Nobody can sign in to an app until someone has access, and the command says so. Put people in the group with `php artisan lanyard:member add staff someone@example.com` (`--expires=` for a time limit), give one person access with `php artisan lanyard:assign add <client-id> --person=someone@example.com`, and change an app's groups later with `php artisan lanyard:client-settings <client-id> --access=staff,contractors`. Removing someone's access signs them out of that app, through its back-channel logout URI. The rest (requests and approval, expiry, minimum levels, claims) is under "Access governance" in [Lanyard's README](../lanyard/README.md#access-governance), and works the same on this adapter.

Then run a queue worker (unless `QUEUE_CONNECTION` is `sync`) and the scheduler (`schedule:run` every minute), as Lanyard's README says. Nothing else to wire: the service provider binds `HostSessions` and `Assurance` (unless `config/lanyard.php` names classes of your own), listens to the guard's events, and adds its middleware to your `web` group. `People`, `SignInGate` (everyone may hold an admin role unless you bind your own) and `ClaimsResolver` are Lanyard's defaults. Out of the box your app declares one level, `aal1`, stepped up to on `password.confirm` (Breeze's and Fortify's password confirmation); "Assurance" below says how to declare more.

## Sessions

Each sign in on the guard (its `Login` event) starts a host session: a row in `lanyard_host_sessions` (the table takes `lanyard.table_prefix`), found by the SHA-256 of a 40-character random handle that only the browser's Laravel session keeps. The handle survives the session ID regenerating, as it does at every sign in, and goes with the session when it's invalidated. Nothing else holds it: not the table, Lanyard's tables (which keep its hash and a copy encrypted under `LANYARD_SECRETS`), an event, a log entry or a queued job.

A session ends, and with it the IdP session on it (its tokens revoked, one back-channel logout token to each app that signed in with it), when:

- the browser signs out (the guard's `Logout`, as `Auth::logout()` fires it; call it before invalidating the session, as Breeze does, or the session is left to idle out), or Laravel's `auth.session` signs it out (`CurrentDeviceLogout`, as `Auth::logoutCurrentDevice()` fires it);
- the person logs out their other devices (`Auth::logoutOtherDevices()`): every other session of theirs ends at once and this browser's stays. Those browsers are also signed out of your app on their next request, whether or not your app uses `auth.session`, so your app and Lanyard agree on who is signed in;
- the person is deleted (`eloquent.deleted` for the guard's Eloquent user model, and only a record of `lanyard.guard`'s provider: that model on the provider's connection and table), at once: a soft delete too, so a trashed person is signed out everywhere, while their subjects stay until a force delete;
- the same browser signs in again, as anyone: the session it had ends;
- it idles out: a session is alive while the Laravel session is, judged from when it was last seen (within `session.lifetime` and a minute). Lanyard's sweep (`lanyard:sweep`, every minute) ends the IdP sessions of those, and of people who are gone.

"Remember me" bringing a browser back fires `Login` too, so it starts a new session, which records no password: nobody typed one. So does a browser signed in before the adapter was installed, the first time it's seen.

**What the adapter can't see**, until the session idles out: a session store that's cleared or flushed (`php artisan cache:clear` on the cache driver, a Redis restart), a cookie the browser deleted, a session the browser ended on closing (`expire_on_close`), and a password reset or change that signs nobody out (Laravel's reset doesn't; call `Auth::logoutOtherDevices()` after a change if you want it to).

## Signing out everywhere

`HostSessions::signOutEverywhere($userId)`, Lanyard's contract method for a received signal, ends every session of the person (their rows), so each browser is signed out on its next request by the middleware below, and the IdP sessions on them end at once, each app told. It also cycles their "remember me" token, as Laravel's own logout does, so a copied cookie can't sign back in. A person the guard's provider doesn't find changes nothing.

Lanyard calls it when a registered sender reports a credential compromise, a disabled account or a revoked session ("Receiving signals" in [its README](../lanyard/README.md#receiving-signals)). Many apps send session-revoked whenever someone signs out of them, so **listing session-revoked for an app sender makes each sign out there global**, everywhere at once; `lanyard:signal-sender` warns when you do.

On a reported credential compromise Lanyard signs the person out everywhere, but their password still works. Make them choose a new one by listening for `Lanyard\Events\SignalReceived` where `eventType` is `Lanyard\Signals\Effects::CREDENTIAL_COMPROMISE` and `userId` isn't null:

```php
use Illuminate\Support\Facades\Event;
use Lanyard\Events\SignalReceived;
use Lanyard\Signals\Effects;

Event::listen(function (SignalReceived $event) {
    if ($event->eventType === Effects::CREDENTIAL_COMPROMISE && $event->userId !== null) {
        User::whereKey($event->userId)->update(['must_change_password' => true]); // your app's own hold
    }
});
```

Your listener runs inside the transaction that accepts the signal, so if it throws, the signal is rolled back and the sender sends it again.

## Offboarding

Lanyard doesn't know whom your app has disabled, so offboarding someone has two halves. Your app turns them away first: its sign in refuses them, and so does a middleware for the sessions they already have. Then `Offboarding` signs them out everywhere and takes what Lanyard gave them (groups, assignments, consents, admin roles, waiting requests; "Offboarding" in [its README](../lanyard/README.md#offboarding)):

```php
use Lanyard\People\Offboarding;

$user->forceFill(['disabled_at' => now()])->save(); // your app's own column, which its sign in checks
app(Offboarding::class)->offboard((string) $user->getKey(), (string) $admin->getKey(), 'Left the company');
```

Until your sign in refuses them, they could sign in again, and an app open to everyone would admit them. Letting them back in is your app's alone and gives none of it back.

## Credential changes

The adapter reports credential changes as CAEP credential-change to apps with a stream ("Security event streams" in [Lanyard's README](../lanyard/README.md#security-event-streams-ssf)): Laravel's `PasswordReset` (Breeze's and Fortify's resets fire it) as `password` `update`. When laravel/fortify is installed, it also reports Fortify's password update and two-factor turned on (`app` `create`: from confirmation when Fortify's `confirm` option is set, otherwise from enabling) and off (`app` `delete`). When laravel/passkeys is installed, it reports a passkey registered or deleted (`fido2-platform` or `fido2-roaming`). These stay on whatever `hooks` says. Report anything else yourself, Breeze's profile password update say (its `PasswordController@update` fires no event) or a factor of your own:

```php
app(\Lanyard\SecurityEvents\SecurityEvents::class)->credentialChanged((string) $user->getAuthIdentifier(), 'password', 'update');
```

with CAEP's credential and change types (Lanyard's README lists them). `PasswordReset` names no guard, so in an app with several user providers every provider's resets are reported, under that user's ID. Reporting a change signs nobody out here: call `Auth::logoutOtherDevices()` for that.

## The middleware

`Lanyard\Laravel\Http\Middleware\TrackHostSession` goes at the end of your `web` group (`lanyard-laravel.middleware_group`), ahead of authentication. On each request there it:

- marks the browser's session seen, at most once a minute;
- notices a password confirmed (a new `auth.password_confirmed_at`) once the request that confirmed it is done, or on the browser's next request there when a route outside the group confirmed it, and records it on the session at Laravel's clock. Your confirm controller may write that value with PHP's `time()` (Breeze's does), which is why only its change counts. The value says nothing of whose password was checked, so a confirmation counts for nobody while someone other than the session's owner has been on a guard since the browser last settled as theirs (another user on `lanyard.guard` through `Auth::setUser()` or an impersonation package, or anyone on a guard with another user provider);
- gives a browser signed in before the install a session;
- signs out a browser whose session is over (ended elsewhere, idled out or gone), keeping the person's "remember me" token so their other browsers keep theirs, as `auth.session` does.

Only routes in that group count as activity: a browser that only calls routes outside it (an API on the session, say) idles out. A browser whose guard user changed without a sign in (`Auth::setUser()`, an impersonation package) is left alone, and Lanyard treats it as having no session.

## Assurance

Open, not assumed: "Laravel's auth" can be the password alone, Fortify, a two-factor step of your own or passkeys, so the adapter assumes nothing beyond the password, and your app tells it what else was proved.

**What a session proved.** A sign in on the guard counts the password, and so does a password confirmation (`TrackHostSession` notices it). A "remember me" resume and a browser signed in before the install count none. With nothing else recorded, a session is `aal1` with `amr` `["pwd"]`.

**The levels**, judged by Keyring's rules (its `step-up.md` and `factors.md`, after NIST SP 800-63B-4) from what the session proved:

| Level | Takes | For example |
|---|---|---|
| `aal1` | one factor | the password; a passkey |
| `aal2` | two factors of different kinds (knowledge, possession, inherence), one of them something the person has | the password and a code from an authenticator app (or a recovery code); a passkey the person was verified on (a PIN, a fingerprint), which is both |
| `aal3` | the same from a phishing-resistant key that can't leave its device and that its maker vouched for (attested), beside that key's own verification or the password | a security key added with a verified attestation |

A code sent by email is no factor: it shows only that someone can read the mailbox, so it counts toward no level. Two of a kind are one factor: a password and a PIN, or two codes. `amr` lists the methods of the proofs the level stands on (at `aal1` the newest factor alone), plus `mfa` for two factors; `auth_time` is the oldest of those, since the claims say each method in `amr` was proved at or after it. With `max_age` or `prompt=login`, only what was proved since that moment counts.

**Declaring the levels your app can reach** (`lanyard-laravel.levels`), weakest first, each with the route that steps a signed-in person up to it:

```php
'levels' => [
    'aal1' => 'password.confirm',
    'aal2' => 'two-factor.confirm', // a route of yours: the password and the code
],
```

Discovery's `acr_values_supported` lists exactly these, and a session's `acr` is the strongest of them it reaches. An app asking for a level you don't declare (`acr_values=aal3`) gets the session's level, stated in `acr`; one that asks for it as essential (the `claims` parameter) gets `access_denied`. When a session falls short of what an authorization asks for (a level, `max_age`, `prompt=login`), the adapter redirects to the level's route with `url.intended` set to the authorize request, so `redirect()->intended()` brings the person back. **A level's route must prove everything that level needs at that moment**: `aal1`'s the password, `aal2`'s the password and the second factor (as Keyring's step-up asks for both), or a `max_age` asks again. A level whose route doesn't exist fails naming its config key.

**Minimum levels** (the provider's `minimum_acr`, a client's or a group's `--min-acr`: "Access governance" in [Lanyard's README](../lanyard/README.md#minimum-levels)) can only be levels you declare here. Any other is refused when it's set, with a message naming your levels. With `aal1` alone every session meets every minimum, so a minimum does something only once you declare a stronger level: then every sign in it applies to goes to that level's route first, whatever the app asks. Take a level out of `levels` while a minimum still names it, and every sign in that minimum applies to gets `access_denied`, with an error in the log, until the minimum changes; it's never met at a lower level. A proof that met a minimum keeps meeting it for the rest of the host session, since proofs don't lapse here as Keyring's levels do, so only `max_age` and `prompt=login` ask again.

**Recording a proof.** Resolve `Lanyard\Laravel\Proofs` from the container (inject it) and tell it what the person proved, in the request that proved it:

```php
use Lanyard\Laravel\Proof;
use Lanyard\Laravel\Proofs;

// Your own two-factor step, at sign in (before or after Auth::login()) or on your aal2 route:
$proofs->record($user, Proof::oneTimeCode());

// Your sign in checked the password, and asks for the code in a later request:
$proofs->passwordChecked($user);

// A passkey or security key your own WebAuthn check accepted, at sign in or as a confirmation:
$proofs->recordInsteadOfPassword($user, Proof::passkey(deviceBound: true, attested: false));
```

- `record()` is a proof beside the password. `recordInsteadOfPassword()` is one in the password's place: a passkey sign in then counts no password, and a passkey answering your password confirmation doesn't count as one either, though it sets `auth.password_confirmed_at` in the same request (only a confirmation made in that request is covered).
- `Proof::password()`, `Proof::oneTimeCode()` (`otp`: an authenticator app or a recovery code), `Proof::emailedCode()` (counts for nothing), `Proof::passkey(deviceBound, attested, userVerified)` (`hwk` for a key that can't leave its device, `swk` otherwise), or `new Proof(method, categories, phishingResistant, deviceBound, attested)` for anything else, with an `amr` value (RFC 8176) and its `Lanyard\Laravel\Category` cases.
- `passwordChecked()` is for a sign in in two requests, the password in one and a second factor in a later one, as Fortify's challenge has it: the sign in then counts the password from when it was checked, not from when the code came. It's kept in the browser's session until its next sign in.
- A proof lands on this browser's session when it's live and the person's, the guard's user. Recorded before the sign in, in the same request (a code asked for before `Auth::login()`, as Fortify does, or your own sign in of someone signed in already), it's held for that person's sign in and forgotten if the request ends without one. It never lands on another person's session, an ended one, or a sign in in a later request. Nothing a request sends records one: only your code does.
- Only for one of `lanyard.guard`'s people, as its user provider loads them now. A proof or `passwordChecked()` for anyone else (a user of another guard's table that Fortify or your own factor answered for) is dropped, and the log gets a warning naming the user's class, once a day per class (through the default cache store: on the `array` store under PHP-FPM, and on the `null` store, every drop is logged, since neither keeps anything between requests), so a factor wired to the wrong guard shows up there rather than as sign ins stuck at `aal1`.
- **A level is only as true as what your app records.** Record a proof only once you've checked it.

**Hooks**, each on only while its package is installed (and `lanyard-laravel.hooks.<name>` is true):

- `fortify`: [laravel/fortify](https://github.com/laravel/fortify)'s two-factor sign in (checked with 1.43) records a code (`otp`) for the session it starts, also when the person used a recovery code, and the password from when Fortify checked it. Fortify fires `TwoFactorAuthenticationChallenged` once the password checks out, and `ValidTwoFactorAuthenticationCodeProvided` once the code is accepted (in a later request, as late as the person likes), before the guard's `Login`. Declare `aal2` with a route that asks for the password and the code to make use of it.
- `passkeys`: [laravel/passkeys](https://github.com/laravel/passkeys-server) (checked with 0.3, which Fortify's passkeys use too) records a passkey sign in or confirmation in the password's place, from its `PasskeyVerified` (for a user of `lanyard.guard`'s provider only): `hwk` when the key reported it can't be backed up (`backupEligible` false), `swk` otherwise. The package always asks for user verification, so a passkey is `aal2` on its own; it accepts no attestation, so never `aal3`.

## What you get without Keyring

This adapter needs nothing but Laravel's session guard, so it knows less than the Keyring adapter (`lanyard/keyring`), which reads every factor Keyring verified and each level's own timeouts. Here:

- **Assurance is what your app records.** Without a call to `Proofs` or a hook, every session is a password session, `aal1`, whatever your app asked for at sign in. Keyring knows each factor itself, enrolls people into what a level needs, and lapses a level after its idle and absolute timeouts; this adapter keeps every proof for the life of the session, so a client's or a group's minimum level is met by what the session proved, and only `max_age` and `prompt=login` ask again.
- **Your app's own step-up pages.** Keyring's step-up asks for exactly what a level needs; here each declared level's route has to (above).
- **Sessions end only in the ways the adapter sees** ("Sessions" above): a cleared session store, a deleted cookie or a password reset idles out instead of ending at once.
- No security log of Lanyard's events, no risk checks, no device list: those are Keyring's.

The two adapters side by side, job by job, with the tests that show each: [What Keyring adds](../keyring/WHAT-KEYRING-ADDS.md).

## Your apps

Lanyard's launcher lists the apps someone may open from your app, and the apps they may ask to use. Give each app the URL it starts a sign in from (an app on [lanyard/connect](../connect) has one at `/auth/initiate-login`):

```bash
php artisan lanyard:client-settings <client-id> --initiate-login-uri=https://your-app.example/auth/initiate-login
```

Then hand both lists to a page, Breeze's dashboard for instance, in `routes/web.php`:

```php
use Illuminate\Http\Request;
use Lanyard\Access\Launcher;

Route::get('/dashboard', fn (Request $request, Launcher $launcher) => view('dashboard', [
    'apps' => $launcher->appsFor((string) $request->user()->id),
    'requestable' => $launcher->requestableBy((string) $request->user()->id),
]))->middleware(['auth', 'verified'])->name('dashboard');
```

and show them in `resources/views/dashboard.blade.php`:

```blade
<ul>
    @foreach ($apps as $app)
        <li><a href="{{ $app->url }}">{{ $app->name }}</a></li>
    @endforeach

    @foreach ($requestable as $app)
        <li>
            {{ $app->name }}
            @if ($app->requestState === \Lanyard\Access\RequestState::Pending)
                Request pending
            @else
                <form method="POST" action="{{ route('lanyard.access-requests') }}">
                    @csrf
                    <input type="hidden" name="client_id" value="{{ $app->clientId }}">
                    <button>Ask for access</button>
                </form>
            @endif
        </li>
    @endforeach
</ul>

@error('client_id')
    <p>You can't ask for that app now. The list above shows what you can open and ask for.</p>
@enderror
```

Each link signs the person in at that app with your app's session, as OpenID Connect's third-party-initiated login does. Asking comes back to `/dashboard` (`lanyard.launcher_path` in Lanyard's config). A refusal comes back under `client_id` in words meant for an operator, so the page says something of its own, and the list already shows where the app stands. An operator decides with `php artisan lanyard:access-requests`. An app shows among those to ask for only once it takes requests (`lanyard:client-settings <client-id> --requestable`).

## Your agents

The agents a person allowed, or that hold a live token of theirs for one of your apps' MCP servers ("Your agents" in [Lanyard's README](../lanyard/README.md#your-agents)), with a button to revoke each, in `routes/web.php`:

```php
use Illuminate\Http\Request;
use Lanyard\Agents\YourAgents;
use Lanyard\Scopes;

Route::get('/agents', fn (Request $request, YourAgents $agents, Scopes $scopes) => view('agents', [
    'agents' => $agents->of((string) $request->user()->id),
    'scopes' => $scopes,
]))->middleware(['auth', 'verified'])->name('agents');
```

and `resources/views/agents.blade.php`:

```blade
@forelse ($agents as $agent)
    <section>
        <h2>{{ $agent->name }} @if ($agent->host)<small>{{ $agent->host }}</small>@endif</h2>
        @if ($agent->apps)<p>Uses {{ implode(', ', $agent->apps) }}</p>@endif
        <ul>
            @foreach ($agent->scopes as $scope)
                <li>{{ $scopes->description($scope) }}</li>
            @endforeach
        </ul>
        <p>
            @if ($agent->consentedAt) Allowed {{ $agent->consentedAt->format('j M Y') }}. @endif
            @if ($agent->lastUsedAt) Last used {{ $agent->lastUsedAt->format('j M Y, H:i') }}. @endif
        </p>
        <form method="POST" action="{{ route('lanyard.agents.revoke') }}">
            @csrf
            <input type="hidden" name="client_id" value="{{ $agent->clientId }}">
            <button>Revoke</button>
        </form>
    </section>
@empty
    <p>Nothing acts for you yet.</p>
@endforelse

@error('client_id')
    <p>That agent isn't on your list any more. The list above is up to date.</p>
@enderror
```

Revoking withdraws the person's consent and revokes their tokens at that agent, then comes back to `/agents` (`lanyard.agents_path`). A refusal comes back under `client_id` in words meant for an operator, so the page says something of its own.

## Readiness

Laravel's `/up` says PHP answers. For a load balancer that should send people only to a node that can sign them in, route Lanyard's readiness check outside the `web` group, in `bootstrap/app.php`:

```php
->withRouting(
    web: __DIR__.'/../routes/web.php',
    health: '/up',
    then: fn () => Route::get('ready', [\Lanyard\Health\Readiness::class, 'response']),
)
```

It answers 200 with `{"status": "ready", "checks": {"database": "ok", "cache": "ok", "signing_key": "ok", "scheduler": "ok"}}`, or 503 with `"status": "not_ready"` and `failing` for the database, the cache or the signing key that doesn't work. A scheduler that hasn't swept in five minutes shows as `late` without the 503. Leave it unthrottled: it is one select, a cache write and read, and one key lookup.

## Configuration

`config/lanyard-laravel.php` (`php artisan vendor:publish --tag=lanyard-laravel-config`):

- `middleware_group` (`web`): the group `TrackHostSession` is added to. False: add it to your groups yourself, after `StartSession`.
- `levels` (`['aal1' => 'password.confirm']`): the levels your app can reach and their routes ("Assurance").
- `hooks` (`fortify` and `passkeys`, both true): each sign-in hook is on while its package is installed; false turns it off. The credential-change hooks stay on whatever it says.
- `run_migrations` (true): below.

### Environment variables

None of its own: its settings are the keys above. Lanyard's own (`LANYARD_SECRETS`, `LANYARD_ISSUER` and the rest) are in the table in lanyard/lanyard's README.

## Migrations

One migration, for `host_sessions`, run from the package by your `php artisan migrate`. To change the table, run your own copy instead:

```bash
php artisan vendor:publish --tag=lanyard-laravel-migrations   # copies it into database/migrations, under the same name
php artisan vendor:publish --tag=lanyard-laravel-config       # then set run_migrations to false
php artisan migrate
```

With `lanyard-laravel.run_migrations` false, `migrate` runs none of the adapter's migrations, only your copies, which keep the names of the migrations they replace (as Lanyard's README explains). The adapter reads and writes every column: `handle_hash` (the primary key, which keeps one session per handle), `user_id` (indexed, for a person's sessions), the Unix times `signed_in_at`, `password_verified_at` (null when no password was seen), `last_seen_at` and `ended_at`, and `proofs` (text: what your app recorded, as JSON, null for none). Keep each with its type and whether it may be null, and add columns of your own only nullable or with a default.

## Developing

```bash
composer install && vendor/bin/phpunit    # in its split, lanyardphp/lanyard-laravel: its own Testbench suite, on SQLite in memory
vendor/bin/phpstan                        # level 7
```

In the monorepo (`lanyardphp/lanyard`), from its root, `bin/ci/package-tests laravel sqlite|pgsql|mysql [--prefer-lowest]` runs the suite as a stranger would install it, its siblings from `packages/`. It runs Lanyard's shared protocol suite (`Lanyard\Testing\ProtocolConformance`) on two hosts with Breeze's sign in, sign out and password confirmation: one with the default level alone (the two tests that ask for a level above the session skip there) and one that declares `aal1` and `aal2`, with a code of its own recorded through `Proofs` (nothing skips). It also runs every way a session ends, Keyring's rules one by one, where a proof may and may not land, Fortify's real two-factor sign in and `laravel/passkeys`' sign in and confirmation (both in `require-dev`, as is `pragmarx/google2fa` for the test's codes), each hook switched off by taking its package for not installed and by config, and that no table, event, log entry or queued job holds a handle. `tests/ArchitectureTest.php` fails on any reference to `Keyring\`, `Inertia\`, `Laravel\Passport\` or `App\`, and to `Laravel\Fortify\` or `Laravel\Passkeys\` outside that package's hook (any name in a docblock included), and on any Foundation helper, facade, container lookup, `dispatch()` through Foundation's `Dispatchable`, or time not read off Lanyard's clock in `config/`, `database/` and `src/` (a migration may use `Schema`): the adapter gets what it uses through the container.
