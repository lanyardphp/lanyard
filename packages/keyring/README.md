# lanyard/keyring

The [Keyring](https://packagist.org/packages/keyring/keyring) adapter for [Lanyard](../lanyard): a Keyring app becomes an OpenID Connect provider for your other apps, with Keyring's sessions, assurance levels and step-up behind Lanyard's contracts.

## Install

In 0.x a patch version keeps working with code that uses what [the public API](https://github.com/lanyardphp/lanyard/blob/main/docs/public-api.md) lists, while a minor version may still break it before 1.0.0, and `lanyard/lanyard`'s `UPGRADING.md` says what each version asks of a host; `composer require` writes the version it installs with a caret (`^0.2.0`), which takes that minor version's patch versions and never the next minor version. The five packages are released together, at the same version. MIT licensed.

Requires PHP 8.5 or later (tested on 8.5 and 8.6), Laravel 13.46.0 or later (Keyring's floor; the package itself requires the `illuminate/*` components it uses, not `laravel/framework`), `keyring/keyring` ^0.8.2 (either session registry driver; on `database`, with Keyring's migrations up to 0.8.2 run, as its UPGRADE.md says) and `lanyard/lanyard`, with Lanyard's own needs (its README): `LANYARD_SECRETS`, a queue worker unless the queue is `sync`, and the scheduler.

`lanyard/keyring` requires `keyring/keyring` `^0.8.2`. A new minor version of Keyring comes with a new minor version of all five Lanyard packages.

It uses Keyring's public API only: none of what Keyring 0.8.2 marks `@internal`, such as `SweepsSessions`, `Confirming`, `StepUp`'s `unlessReached()`, `unlessFresh()`, `unlessOwner()` and `cannotConfirm()`, `Requirement`'s `withoutDowngrades()`, `withoutRecoveryCodes()`, `freshlyProved()` and `limitedTo()`, `Verification::isOf()`, and parts of `UserKeyring`, `SessionAssurance` and `Sessions`. Tested with `keyring/keyring` 0.8.2, on the newest and the lowest install alike.

```bash
composer require lanyard/lanyard lanyard/keyring
echo "LANYARD_SECRETS=1:$(openssl rand -base64 32)" >> .env   # Lanyard's own secret, never APP_KEY
php artisan migrate
php artisan lanyard:keys:rotate                                # the first signing keys
```

Then a group and a client for each app, as [the install docs](https://github.com/lanyardphp/lanyard/blob/main/docs/install.md#embed-lanyard-into-an-existing-app) say.

Nothing else to wire: the service provider binds `HostSessions`, `Assurance` and `People` (unless `config/lanyard.php` names classes of your own), and `SignInGate`, which answers who may hold an admin role as `Keyring::allowSignInWhen()` answers who may sign in, and does everything [WHAT-KEYRING-ADDS.md](WHAT-KEYRING-ADDS.md) describes. Keyring's guard (`keyring.guard`), its password broker (`keyring.passwords.broker`) and `lanyard.guard` must use one user provider, since Keyring's events name people by ID: otherwise every request and command fails at boot with a `LogicException` naming the mismatch.

## What Keyring adds

Precise assurance (`acr` as `aal1`..`aal3`, `amr` per RFC 8176, naming with `max_age` only what was proved since its moment, `auth_time` as when the oldest verification among the factors `amr` lists was proved, step-up through Keyring's own pages, and `prompt=none` answered without starting one), single logout from every way a Keyring session ends (reliably on the `database` registry driver only: below), carrying on to the app after enrollment or a forced password change, Lanyard's minimum levels met by Keyring's own step-up and enrollment (below), signing a person out everywhere and holding a compromised password (below), every password and authenticator change reported to apps with a stream (below), and Lanyard's events in Keyring's security log, each the person's it's about and off their activity list: tokens, a reused refresh token, received signals, logouts and directory calls, and the changes to their access (below). [WHAT-KEYRING-ADDS.md](WHAT-KEYRING-ADDS.md) sets this adapter beside the plain Laravel one ([`lanyard/laravel`](../laravel)), job by job, with the tests that show each.

## Minimum levels

Lanyard's minimum levels (the provider's `minimum_acr`, a client's and a group's `--min-acr`: "Access governance" in [its README](../lanyard/README.md#minimum-levels)) can be any of Keyring's three, `aal1`, `aal2` and `aal3`, which the adapter always declares. Keyring meets a minimum as it meets `acr_values`. Its step-up asks for what the level needs, whatever the app asked for. Someone whose account can't reach the level yet, with a password alone under an `aal2` minimum say, goes to Keyring's enrollment page (`enroll-first`) to add the factor and then carries on to the app, with no code of yours. Keyring's levels lapse after their idle and absolute limits, so a session that met a minimum an hour ago may be asked again. `prompt=none` below a minimum gets `login_required`, and shows neither page. A step-up Keyring refuses (nothing the account counts on can confirm it, or there's no enrollment page to send the person to) sends the app `access_denied`.

## Signing out everywhere

`HostSessions::signOutEverywhere($userId)`, Lanyard's contract method for a received signal, is Keyring's `Sessions::signOutEverywhere()`: every Keyring session of the person ends, and it's in their activity as signing out everywhere. Keyring announces each ended session, so each IdP session ends and every app gets its logout token, as for any other ending. A person Keyring's guard can't load (trashed) is skipped: deleting them ended their sessions already.

Lanyard calls it when a registered sender reports a credential compromise, a disabled account or a revoked session ("Receiving signals" in [its README](../lanyard/README.md#receiving-signals)). Many apps send session-revoked whenever someone signs out of them, so **listing session-revoked for an app sender makes each sign out there global**, everywhere at once; `lanyard:signal-sender` warns when you do. A reported credential compromise also holds the person for a new password (`Keyring::requirePasswordChange()`, so set `keyring.password_change_url`). **The hold doesn't refuse the reported password**: it still signs in (with the account's second factor, if it has one), and every page then sends whoever signed in to choose a new one, so on an account without a second factor whoever has the password and signs in first keeps the account. Keyring 0.8.2 gives the adapter no way to refuse a password outright. The hold runs in the transaction that accepts the signal, so if it fails, the signal is rolled back and the sender sends it again. Each received signal is in the security log as `lanyard.signal_received`, off the activity list: a warning in the person's log when it signed them out, else about nobody.

## Credential changes

The adapter reports Keyring's password changes, resets and removals, and every authenticator added or removed, as CAEP credential-change to apps with a stream ("Security event streams" in [Lanyard's README](../lanyard/README.md#security-event-streams-ssf)): a password changed or reset is `password` `update` and one removed (by the person, where Keyring lets them, or with `PasswordChanges::forceRemove()`) `password` `delete`, an authenticator added `create` and removed `delete`. An authenticator app is `app`; a security key or passkey is `fido2-platform` when it reported the `internal` transport, otherwise `fido2-roaming`. Recovery codes and email codes send nothing: CAEP has no type for them, and recovery codes only go with a factor that does send.

## Governance in the security log

Each change to a person's access goes in that person's Keyring security log, by ID, never with a request's reason: `lanyard.access.member_added`, `lanyard.access.member_removed` and `lanyard.access.member_expiry_set` (a group's), `lanyard.access.assigned`, `lanyard.access.unassigned` and `lanyard.access.assignment_expiry_set` (to a client, themselves rather than through a group), each with `by`, who made the change (null for an operator), and `lanyard.access.requested`, `lanyard.access.request_approved` and `lanyard.access.request_denied` (their request, by them, and the decision on it, by its approver). They're unlisted like Lanyard's other entries, so they stay off the person's activity list: an operator or an approver made them, not the person. So are `lanyard.refresh_token_reused` (a warning: an app's refresh token was used twice, and its chain revoked) and `lanyard.signal_received` (above). A change to a group or a client as a whole (a group created or renamed, a minimum level set, a claim mapped) is about nobody, and isn't logged there; listen to `Lanyard\Access\Events\AccessChanged` for those.

## Use the `database` registry driver

On Keyring's `cache` session registry driver, single logout is best effort. A cache store that's cleared (`php artisan cache:clear`, a flush on deploy, a Redis restarted without persistence) or that evicts records when it's full ends Keyring sessions without any event, and Keyring can't sweep a cache. Lanyard then hears of those sessions only at its next `lanyard:sweep`, within a minute with the scheduler running, and until then the apps keep those people signed in and their access tokens work. The `database` driver is the only one on which every ending reaches Lanyard.

## Configuration

`config/lanyard-keyring.php` (`php artisan vendor:publish --tag=lanyard-keyring-config`):

- `responses` (true): the adapter swaps Keyring's `StatusResponse` with `Keyring::respondWith()`, so adding a sign-in method or choosing a new password carries on to an invitation opened before registering, and so does a host's own `second-factor-skipped` status (`Keyring::response(StatusResponse::class, status: 'second-factor-skipped', data: [...])`), for a host that lets someone go on without a second factor. If your app swaps it itself, set it to false and extend `Lanyard\Keyring\Responses\StatusResponse` in yours.
- `sweep` (true): Keyring's `keyring:sweep` every minute on the `database` registry driver, unless your config sets `keyring.sessions.sweep_every` (below). False leaves Keyring's setting as your config has it (`null`: off).

Three of Keyring's settings, and one of its services:

- `keyring.sessions.sweep_every` is `1m` on the `database` registry driver unless your config sets it or `lanyard-keyring.sweep` is false, which turns on Keyring's `keyring:sweep` (off by default). On that driver the sweep is how every ended session reaches Lanyard at least once, the timed-out ones included ([WHAT-KEYRING-ADDS.md](WHAT-KEYRING-ADDS.md)). It needs the scheduler, as Lanyard's own sweep does. On the `cache` driver it has nothing to sweep, so the adapter leaves it off.
- `keyring.sessions.continue_as_guest` gets `lanyard.authorize` added to whatever your config lists, so a dead session on an authorize request is asked for again as a guest instead of going to the login page, and a `prompt=none` request there saves no URL for the next sign in to come back to. Any entry that isn't a non-empty string is dropped, since Keyring ignores the whole list for one.
- `keyring.security_log.unlisted` gets Lanyard's entry types pushed onto it (`Lanyard\Keyring\Listeners\RecordInSecurityLog::TYPES`), so `Keyring::activity()` leaves them off people's activity list.
- The adapter adds to both lists once every provider has booted, your app's included, and only what isn't there yet (a cached config has them already), so setting either list in a service provider of yours keeps its entries. Replacing a list later than that (a `booted()` callback of yours, or at runtime) drops them.
- `Keyring\Login\Detours` is bound to `Lanyard\Keyring\Detours`, which never keeps a `prompt=none` authorize request for Keyring to carry on to after enrolling or a new password. If your app binds its own `Detours`, extend the adapter's.

### Environment variables

None of its own: its settings are the keys above. Lanyard's own (`LANYARD_SECRETS`, `LANYARD_ISSUER` and the rest) are in the table in lanyard/lanyard's README.

## Upgrading from the keyring 0.2 adapter

Lanyard now knows a Keyring session by its handle, not its registry ID, so an IdP session stored before the upgrade matches no announcement, and the first `lanyard:sweep` ends it while its Keyring session is still live: everyone signed in to an app before the upgrade is signed out of every app within a minute of it (each app gets a back-channel logout token), and signs in again on their next visit. Nothing re-keys the old rows, as no released version of Lanyard stored them; deploy it when that's acceptable.

## Developing

```bash
composer install && vendor/bin/phpunit    # in its split, lanyardphp/lanyard-keyring: its own Testbench suite, on SQLite in memory
vendor/bin/phpstan                        # level 7
```

In the monorepo (`lanyardphp/lanyard`), from its root, `bin/ci/package-tests keyring sqlite|pgsql|mysql [--prefer-lowest]` runs the suite as a stranger would install it, its siblings from `packages/`. It runs Lanyard's shared protocol suite (`Lanyard\Testing\ProtocolConformance`) through Keyring, every way a session ends on both registry drivers, Keyring's detours and guest pages on an authorize request, the security log entries (whose they are, off the activity list, gone with a force delete), and that nothing it queues holds a registry ID or a password hash. `tests/ArchitectureTest.php` fails on any reference to `Inertia\`, `Laravel\Passport\` or `App\` (any name in a docblock included), and on any Foundation helper, facade (Keyring's too), container lookup, `dispatch()` through Foundation's `Dispatchable`, or time not read off Lanyard's clock in `config/` and `src/`: the adapter gets what it uses through the container.
