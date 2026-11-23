# Lanyard phase 2: the design

Committed 2026-11-20 on `lanyard` (after `lanyard-gate-1`). Every phase 2 step follows this document. A step that has to deviate updates it in the same commit and says why. Sources: the handoff (phase 2, Gate 2, decisions 1 to 10), PROGRESS.md at `120c16e`, spikes 0.2 and 0.3, both READMEs, every file in both repos' `app/` and the tests that touch them, and `vendor/league/oauth2-server` 9.4.1, `vendor/laravel/passport` 13.12, `vendor/keyring/keyring` 0.1.0.

_A snapshot. Phase 3 (3.2) renamed the columns and split the migrations; the names now are in `packages/lanyard/UPGRADING.md` and PROGRESS.md's "Renames (phase 3)"._

## 0. How this design was chosen

Three architects proposed a design independently: seam-first, embedding-first and v1-room-first (`~/Developer/scratchpad/tmp/lanyard-phase2-design/`). Each was checked against the code where they disagreed, then scored from 1 to 5:

| | complete | correct against the code | simple | room for v1 | embedding-safe | testable | total |
|---|---|---|---|---|---|---|---|
| seam | 4 | 3 | 4 | 4 | 4 | 5 | **24** |
| v1 room | 5 | 2 | 3 | 5 | 4 | 4 | 23 |
| embedding | 4 | 3 | 3 | 3 | 5 | 3 | 21 |

What the check found wrong:
- **seam:**
  - Its `AnswerSilentRequests` replaces every response that isn't a redirect to the client. That breaks `LogoutTest:88`, which pins the redirect back to `/oauth/authorize` after Keyring ends a dead session.
  - It renames seven `assertViewIs('oidc.logout')`, and view names aren't on the rename list.
  - `~9.4` is the same range as `^9.4`, so it pins nothing.
  - `People::findByLogin()` leaves the invitation MAC's normalisation unsolved.
- **v1 room:**
  - The same `LogoutTest:88` break.
  - It moves the views to `lanyard::` without listing the seven assertions, so they would fail.
  - It keeps Passport running in the starter, so `PruneTest`'s schedule assertion would prove Passport's purge instead of Lanyard's.
  - Its league server is a singleton.
  - Its protocol suite is an abstract Testbench class, which can't run in the starter app's `TestCase`.
- **embedding:**
  - It puts discovery at the root whatever the issuer's path, against OIDC Discovery 1.0 section 4.
  - It moves two tests to another suite.
  - It keeps a `ResourceServer` that adds nothing.
  - It decodes HTTP Basic, which reverses a Gate 1 decision.
  - Its four test hooks can't answer a step-up.
  - It adds `options.versions` pins that aren't needed.

**Seam is the base.** It has the clearest seam, the best tests and the safest order. The best ideas of the other two are grafted on, and every disagreement is settled in section 10.

Verified here in passing:
- **Composer path repos:** in the root install, path packages agree on a version with and without `.git` (both `dev-<branch>`, or both `dev-main`). A standalone package install without `.git` fails with `Root composer.json requires lanyard/lanyard 1.0.0 … found lanyard/lanyard[dev-main]`. `COMPOSER_ROOT_VERSION=dev-main` fixes that, and also works inside git. Tested on copies of the seam architect's spike.
- **League's key:** `CryptKey` takes a public key (`CryptKey.php:113-115`).
- **Keyring's middleware:** it appends `AuthenticateSession` and `RequirePasswordChange` to the `web` group (`KeyringServiceProvider.php:153-154`), and the starter appends `keyring.enrolled`. So a route middleware listed before `web` wraps all three.

## 1. What the tests pin

Gate 2 allows changes only to imports and to class, table, config and command names, and the Playwright specs must not change. Those two rules decide much of the design:

| Pin | Where | So |
|---|---|---|
| `DB::table('oidc_subjects')` | `tests/e2e/sso-enrollment.spec.ts:27` | The starter sets `lanyard.table_prefix = 'oidc_'`; the package default is `lanyard_`. The starter's tables are `oidc_clients`, `oidc_auth_codes`, `oidc_access_tokens`, `oidc_refresh_tokens`, `oidc_sessions`, `oidc_session_clients`, `oidc_subjects`, `oidc_grants`, `oidc_signing_keys` and `oidc_security_events`. The tests only rename `oauth_*` to `oidc_*` |
| Column names | `PruneTest`, `LogoutDeliveryTest`, `SessionTokensTest`, `SessionEndTestCase`, `BearerTokenErrorsTest` read and insert them | Every phase 1 column keeps its name (`oidc_session_id`, `oidc_context`, `registry_key`, `encrypted_registry_id`, `logout_*`, `revoked`, `scopes`…). That's the flag in PROGRESS.md |
| Owing a logout is an `UPDATE` of the session-client table, and a delivered row is deleted | `SessionEndTestCase` injects a failure on `/^update\W+oidc_session_clients\W/`; `PruneTest::idpSession()` inserts membership and delivery columns in one row; `LogoutTest:50` | Back-channel delivery state stays on the session-client row, and the pipeline owns it (section 6) |
| `new SendLogoutToken($rowId)`, `SendLogoutToken::ATTEMPTS` | `LogoutDeliveryTest` | The job keeps its name, its int constructor and `ATTEMPTS` (since the dependency-injection review the constructor also takes the copy's deadline, `$retryUntil`, which `LogoutDeliveries` sets three hours out) |
| Messages naming `OIDC_ISSUER` and `Set OIDC_SECRETS`; `OIDC_CLIENT_ID=` in the output | `OidcProviderTest`, `SecretsTest`, `ClientsTest` | The env var names stay `OIDC_*` |
| `assertViewIs('oidc.logout')` ×7 | `LogoutTest`, `SigningKeysTest` | View names are config (`lanyard.views.*`). The starter points them at its own `oidc.logout` and `oidc.error` |
| `is_subclass_of($m, ValidateToken::class)` and the routes `oidc.userinfo`, `directory.users`, `directory.invites` | `BearerTokenErrorsTest` | An abstract `Lanyard\Http\Middleware\ValidateToken` with two subclasses. The test changes its `use` line and three route names |
| `passport:purge --expired` hourly on one server; `Passport::authCode()->newQuery()` ×3 | `PruneTest` | A separate `lanyard:purge --expired` (a command rename) and `AuthCode::query()` (a class rename) |
| `Passport::loadKeysFrom()`, `Passport::$keyPath`, `passport.*_key` config | `SigningKeysTest`, two tests | The starter keeps `laravel/passport` in **require-dev**, listed in `extra.laravel.dont-discover`, so both tests run in place. The core never requires it |
| `oauth_refresh_tokens` count 0 with the `refresh_token` grant allowed | `SessionTokensTest:97` | The refresh-token table exists and nothing issues refresh tokens |
| Paths `/oauth/*`, `/api/directory/*`, `/.well-known/openid-configuration` | Feature tests, `sso-post.spec.ts` | The starter sets the core's route prefix to `oauth` and the directory's API path to `api/directory` |
| Static calls: `Subjects::of()`, `Tokens::issuer()`, `Secrets::*`, `SpecialUseAddresses::contains()`, `OpaqueAccessToken::idFrom()`, `Invitations::link()` and `::DAYS`; `app(AuthCodeRepository::class)->revokeAuthCode()`; `ClientRegistration` with named arguments | tests | These keep their static shape and parameters. They hold no state, so they're Octane-safe |
| `LogoutTest:88` | after Keyring ends a dead session, a silent request first goes back to `/oauth/authorize` as a guest | Section 4.5 |
| Relying party: `users` columns exactly `id, sub, created_at, updated_at`; `sso_sessions` inserted with only `sid` and `session_id`; "refuses an ID token without a session ID"; `oidc.*` session keys, the `directory.` cache prefix, `OidcClient`'s public methods | `sso-signin`, `sso-demo` and `sso-teams` specs; `BackchannelLogoutTest`, `TeamsTest`, `SignInTest` | Constraints for the connect agent (section 7.2) |

## 2. Packages and Composer

```
keyring-sso-idp/                    the starter app (the PoC IdP): requires lanyard/lanyard, lanyard/keyring, lanyard/directory @dev
  packages/lanyard/    lanyard/lanyard    Lanyard\            keyring-free OIDC core, its own OAuth stack, src/Testing (fake host, protocol suite)
  packages/keyring/    lanyard/keyring    Lanyard\Keyring\    the keyring adapter
  packages/directory/  lanyard/directory  Lanyard\Directory\  the opt-in directory API and invitations
  packages/connect/    lanyard/connect    Lanyard\Connect\    the app-side connector (separate agent); requires no other lanyard package
keyring-sso-app/                    requires lanyard/connect @dev from ../keyring-sso-idp/packages/connect
```

**Each package contains:**
- `composer.json`, `README.md`, `phpunit.xml` (which passes `DB_*` through), `phpstan.neon` (level 7, Larastan through Testbench, `tmpDir: build/phpstan`)
- `.gitignore` (`/vendor`, `/build`, `composer.lock`): libraries commit no lock
- `config/`, `database/migrations/`, `routes/`, `resources/views/`, `src/`, `tests/`

Pint runs from the root over `packages/`.

**Core `require`:**

| Dependency | Why |
|---|---|
| `php ^8.5` | the only version tested here |
| `illuminate/{auth,console,database,encryption,http,queue,routing,support,validation,view} ^13.0` (since replaced by `laravel/framework`, which defines the Foundation helpers the code calls, at `^13.9`, the first with the retry hook back-channel delivery overrides: PROGRESS, "Decisions taken, After the gates") | the skill's rule: depend on illuminate components, not `laravel/framework`. CI's `--prefer-lowest` run raises the floor to what actually passes (it didn't: Composer's refusal of versions with security advisories kept it at 13.40, above a floor that failed, until `bin/ci/package-tests` lifted that refusal for it) |
| `league/oauth2-server ^9.4` | a host's Passport shares the one league install, so a tighter pin would block the host's upgrades; the tests guard Lanyard's overrides of protected methods |
| `lcobucci/jwt ^5.6`, `symfony/psr-http-message-bridge ^7.1\|^8.0`, `guzzlehttp/psr7 ^2.9` | PSR-17 built explicitly as `new PsrHttpFactory(new HttpFactory, …)`, with no discovery plugin and no new package (laravel/framework already requires guzzle's psr7) |
| `spatie/laravel-package-tools ^1.92` | Robert's `laravel-packages` skill. If it can't do Laravel 13, use plain providers |

**Core `require-dev`:** `orchestra/testbench ^11`, `laravel/passport ^13.12` (the fixture only), `firebase/php-jwt ^7.2`, `larastan/larastan ^3.9`.

**The siblings:**
- `lanyard/keyring` requires `lanyard/lanyard: self.version` and `keyring/keyring: ^0.1` (since widened to `^0.1 || ^0.2`, then narrowed to `^0.2`: only the latest 0.x minor; now `^0.3`), with require-dev `lanyard/directory: self.version` for its listener's type.
- `lanyard/directory` requires `lanyard/lanyard: self.version`.
- Both list `{"type": "path", "url": "../lanyard"}`, plus `../directory` for keyring, and **no `options.versions`**.

**The apps:**
- The starter: `{"type": "path", "url": "packages/*"}` and `composer require lanyard/lanyard:@dev lanyard/keyring:@dev lanyard/directory:@dev`, never a blanket update. After a package's `composer.json` changes, run `composer update lanyard/<name>`.
- The relying party: a path repository to `../keyring-sso-idp/packages/connect`.

**Scripts and CI:**
- **`bin/ci/package-tests <package> [sqlite|pgsql|mysql] [--prefer-lowest]`:** `cd packages/<p> && COMPOSER_ROOT_VERSION=dev-main composer install|update --prefer-lowest`, then `bin/ci/with-database <db> vendor/bin/phpunit`.
- **`bin/ci/all`:**
  - the core on all three databases, plus `--prefer-lowest` on SQLite
  - keyring, directory and connect on SQLite
  - `bin/ci/lint`: Pint, then PHPStan for the IdP, the relying party and each package, one at a time
- **`ci.yml`:** a `packages` matrix job calling the same script.
- **Compose:** `ENV COMPOSER_MIRROR_PATH_REPOS=1` in `tests/e2e/compose/Dockerfile`.
- **Workflows:** `conformance.yml` already covers `packages/**`. The workflows keep both repos side by side, as today.

## 3. The seam

Four contracts in `Lanyard\Contracts`, each one where an adapter or host must supply behaviour. The core has a default for two of them and a missing-adapter error for the other two.

```php
/** The host's sign-in sessions, as Lanyard needs them: found, checked, ended the host's way. */
interface HostSessions
{
    /** The host session this browser request is signed in with, or null for a guest. */
    public function current(Request $request): ?HostSession;

    /** Whether the session behind this handle is still alive at $now: not ended, expired, idled out or gone, following it if it moved. */
    public function isLive(string $handle, int $now): bool;

    /** Sign this browser out the host's own way, which reports the session ended through IdpSessions. */
    public function signOut(Request $request): void;
}

/** How strongly the host verified the person, and how it asks for more. */
interface Assurance
{
    public function context(Request $request): AuthenticationContext;

    /** The host's challenge (or enrollment) page when the session falls short, or null when it meets the requirement. */
    public function stepUp(Request $request, AssuranceRequirement $requirement): ?Response;

    /** @return non-empty-list<non-empty-string> the acr values this host can establish, weakest first */
    public function levels(): array;
}

/** Every claim value the host has for a person, as this client with these granted scopes sees it. The core keeps only what the scopes and the claims request allow, and drops empty values. */
interface ClaimsResolver
{
    /** @param list<string> $scopes @return array<non-empty-string, mixed> */
    public function claims(Authenticatable $user, Client $client, array $scopes): array;
}

/** The host's people, found without knowing its user model or users table. */
interface People
{
    public function find(string $id): ?Authenticatable;

    /** @param list<string> $ids @return array<string, Authenticatable> by identifier, the gone left out */
    public function findMany(array $ids): array;

    /** The person who signs in with this login identifier (login_hint, the directory's account check), or null. */
    public function findByLogin(string $login): ?Authenticatable;
}
```

**Value objects** (`Lanyard\Sessions\HostSession`, `Lanyard\Assurance\*`):

```php
final readonly class HostSession { public function __construct(public string $handle, public int $authenticatedAt) {} }   // the handle may be a secret (Keyring's is the remember-me value)
final readonly class AuthenticationContext { /** @param list<string> $amr RFC 8176 */ public function __construct(public string $acr, public array $amr, public int $authTime) {} }
final readonly class AcrLevels
{
    public static function of(Assurance $assurance): self;
    public function weakest(): string;
    public function weakestOf(array $asked): ?string;                     // acr_values: any will do, so the weakest known
    public function meets(string $level, string $required): bool;         // replaces the PoC's 'aal1' <= 'aal3' string comparison
    public function strongestMetBy(string $level, array $values): ?string; // an essential acr answered with a value asked for (5.5.1.1)
}
final readonly class AssuranceRequirement
{
    public function __construct(public string $acr, public ?int $maxAge) {}
    public function atLeast(string $acr, AcrLevels $levels): self;        // phase 4's per-client and per-group minimums go through here, not into the contract
}
```

_Phase 4 (4.5a): `atLeast()` is built, and called only in `AuthorizeController::requirement()` (section 11)._

**The protocol logic stays in the core.** It reads `acr_values` and the essential `acr`, uses the weakest level as the default minimum, decides `prompt=login` and `max_age=0` from the arrival time (`AuthorizeController::freshness()`), and picks the ID token's `acr`. The adapter only answers "does this session meet X, and if not, here is my page".

**Defaults and errors:**
- `People` defaults to `Lanyard\People\UserProviderPeople`, built on the guard's user provider (`config('lanyard.guard')`, default `web`). It uses `retrieveById()`, `whereIn` on an Eloquent provider's model for `findMany()` (a loop otherwise), and `retrieveByCredentials(['email' => trim($login)])`.
- `ClaimsResolver` defaults to `Lanyard\Claims\AttributeClaims`, which reads `email`, `email_verified` (`MustVerifyEmail`), `name` and `updated_at`.
- `HostSessions` and `Assurance` have no default: resolving one unbound throws `Lanyard\Exceptions\MissingAdapter`, with this message:

  > Lanyard has no session adapter. For a Keyring app: `composer require lanyard/keyring`. Otherwise set `lanyard.adapter.sessions` in config/lanyard.php to a class implementing `Lanyard\Contracts\HostSessions`.

**Binding** works the same whichever provider registers first:
- `LanyardServiceProvider::register()` `bind`s whatever class `lanyard.adapter.{sessions,assurance,people}` and `lanyard.claims` name.
- The adapters `bindIf` their implementations.
- The core's `boot()` `bindIf`s its defaults and the missing-adapter closures.

**Inbound services the adapter calls** are concrete core classes, resolved from the container. They are never Laravel events, because a handle can be a secret and a queued listener would write it into the queue store (keyring proposal item 1):

```php
final class IdpSessions   // was App\Oidc\OidcSessions; stores sha256(handle) and the handle encrypted under OIDC_SECRETS, never the handle itself
{
    public function __construct(private HostSessions $host, private SecurityEvents $events) {}
    public function of(HostSession $session): string;                                   // insert-or-ignore, read back
    public function isLive(string $id): bool;                                           // locking read, then HostSessions::isLive()
    public function sid(string $id, string $clientId, string $sub): string;             // insert-or-ignore, read back the *live* row
    public function sidMatches(string $handle, string $clientId, string $sid): bool;
    public function moved(string $fromHandle, string $toHandle): void;
    /** @param iterable<string> $handles */ public function ended(iterable $handles): void;
    public function everyoneSignedOut(int $at): void;                                   // chunked by 1000
    public function sweep(): void;                                                      // an undecryptable handle is reported and left live (Gate 1)
    public function prune(DateTimeInterface $endedBefore): int;
}
```

_Phase 3 (3.3) added `endedByHash(iterable $hashes)`, with the hash public as `IdpSessions::hashOf()`, for `lanyard/laravel`, which keeps only each handle's SHA-256._

`isLive` is one rule for both the code exchange and the sweep: the sweep's stricter one (follow moves, active, not idled out). If a phase 1 test depends on the old exchange rule (`find()->isActive()`), split the contract method instead of changing the test.

**Seam events** are plain Laravel events: IDs and strings only, never a handle or a token. `Lanyard\Keyring\Listeners\RecordInSecurityLog` writes them with `SecurityLog::record()`:

| Event | Payload | Log type |
|---|---|---|
| `Lanyard\Events\TokenIssued` (`ShouldDispatchAfterCommit`) | clientId, ?userId, grantType, ?idpSessionId | `lanyard.token_issued` |
| `Lanyard\Events\LogoutDelivered` | clientId, idpSessionId, ?securityEventId | `lanyard.logout_delivered` |
| `Lanyard\Events\LogoutFailed` | clientId, idpSessionId, ?securityEventId, error | `lanyard.logout_failed` |
| `Lanyard\Directory\Events\DirectoryCalled` | clientId, clientName, action, meta | `directory.{action}` with today's meta byte for byte (`DirectoryTest` reads `keyring_events`) |

The keyring adapter listens to `DirectoryCalled::class`, a string constant that doesn't autoload the class, so a host without the directory pays nothing. Its `require-dev` on the directory exists only for PHPStan.

## 4. Lanyard's own OAuth stack

### 4.1 League, without Passport

| Need | Lanyard |
|---|---|
| Servers | `Lanyard\OAuth\Servers::authorization(Request $request): AuthorizationServer`. It's stateless, and builds a fresh server per call with repositories and `IdTokenResponse` constructed around that request. It is never bound under `AuthorizationServer::class`. Per-request state stays on the request's attributes (`CONTEXT`, `REDEEMING`, `AUTHENTICATED`, as in phase 1), never in a singleton and never through `request()` |
| League's signing key | `new CryptKey(<current key's public PEM>, keyPermissionsCheck: false)`. Access tokens are opaque (`OpaqueAccessToken::toString()`), so league never signs. If it ever tried, signing with a public key fails, and no revoked private key is ever held in memory |
| League's encryption key | `random_bytes(32)` per build. Codes are encrypted with `Secrets::AUTH_CODES` (`AuthCodeGrant::encrypt/decrypt`) and nothing else uses league's key, so an accidental use fails closed |
| Grants | `Lanyard\OAuth\AuthCodeGrant` (ignores unknown scopes, codes under `OIDC_SECRETS`, codes 10 minutes) and league's `ClientCredentialsGrant`; access tokens one hour. **No refresh grant**, and `RefreshTokenRepository::getNewRefreshToken()` returns null |
| Repositories | `Lanyard\OAuth\Repositories\{Client,Scope,AuthCode,AccessToken,RefreshToken}Repository`, built on league's interfaces and Lanyard's models. `ClientRepository::validateClient()` checks `Hash::check` against `secret`, or `previous_secret` until `previous_secret_expires_at` (1.18), and marks `AUTHENTICATED`. `finalizeScopes()` keeps known scopes the client is registered for, in request order. `AuthCodeRepository` keeps `wasIssuedFor()` and revokes on reuse |
| Entities | `Lanyard\OAuth\Entities\{Client,Scope,AuthCode,User}Entity` (league's traits) and `Lanyard\OAuth\OpaqueAccessToken` |
| Token endpoint | `Lanyard\Http\Controllers\TokenController`: PSR conversion, `respondToAccessTokenRequest()`, and errors as RFC 6749 5.2 JSON through `OAuthServerException::generateHttpResponse()` (`Concerns\RendersOAuthErrors` replaces Passport's `HandlesOAuthErrors`) |
| Resource server | **None.** `Lanyard\Http\BearerToken::of(Request): ?AccessToken` reads the token once from the `Authorization` header or a form-encoded POST body (RFC 6750 2.1/2.2; both at once is 400 `invalid_request`), resolves the row (MAC, not revoked, not expired, client not revoked) and memoises it on the request. It replaces `OpaqueTokenValidator`, `CallingClient` and `AcceptsAccessTokenInBody`, and with them the middleware-priority lines in `bootstrap/app.php` |
| Bearer middleware | abstract `Lanyard\Http\Middleware\ValidateToken`: `handle()` takes `BearerToken::of()`, calls the subclass's `accepts()`, and answers `BearerChallenge` itself (401 with a realm when no token came, `invalid_token`, 403 `insufficient_scope`). `AuthenticateUserToken` (userinfo: a user's token) and `AuthenticateClientToken::using(string ...$scopes)` (directory: a client credentials token). **No guard**: the host's default guard, `auth()->user()` and Passport's `currentAccessToken()` are never touched. Phase 5's audience check goes in `accepts()`. _Phase 5 (C1): nothing to add there: `accepts()` already takes only `resource` null, so an agent's token is refused at userinfo and the directory; introspection reads `BearerToken::find()`._ |
| Scopes | `Lanyard\Scopes`, a singleton filled from `config('lanyard.scopes')` (openid, email, profile) and extended by the directory provider through `callAfterResolving` (`directory.read`, `directory.invite`). Fixed after boot |
| Clients | `Lanyard\Clients\Clients::find(string $id): ?Client` (active only) is the one lookup: repositories, `BearerToken`, end session and the directory all use it. Phase 5's metadata-document resolver plugs in there. `register(ClientRegistration)` as today, plus `keepPreviousSecretFor: ?CarbonInterval` (`lanyard:client --keep-previous-secret-for=`). The ID rule stays `uuid` until phase 5. Registration refuses public clients until phase 5, and `Client::requiresPkce()` still never lets a public client off. _Phase 5: `find()` resolves an https client ID through `Clients::fromMetadataDocument()` (C5), its only writer; operator registration keeps `uuid` and takes `--public` (A1b)._ |
| Purge | `lanyard:purge --expired [--hours=168]`: codes and tokens a week after they expire, never revoked-but-unexpired ones (still read). Without `--expired` it refuses and says why |

### 4.2 Routes (`packages/lanyard/routes/lanyard.php`, prefix `config('lanyard.routes.prefix')`, default `oidc`; the starter uses `oauth`, the fixture the default)

| Route | Name | Middleware |
|---|---|---|
| `GET {issuer path}/.well-known/openid-configuration` | `lanyard.discovery` | none |
| `GET {p}/jwks` | `lanyard.jwks` | none |
| `POST {p}/token` | `lanyard.token` | `ThrottleTokenRequests` |
| `GET\|POST {p}/userinfo` | `lanyard.userinfo` | `ThrottleUserinfoRequests`, `AuthenticateUserToken` (in that order, which nothing re-sorts) |
| `POST {p}/authorize`, `POST {p}/logout` | (none) | none: a 303 to the GET route, no session (phase 1) |
| `GET {p}/authorize` | `lanyard.authorize` | `AnswerSilentRequests`, then `config('lanyard.routes.middleware')` (default `['web']`), then `DenyFraming` |
| `GET {p}/logout` | `lanyard.logout` | browser middleware, `DenyFraming` |
| `POST {p}/logout/confirm` | `lanyard.logout.confirm` | browser middleware (the host's CSRF check), `DenyFraming` |

Nothing is exempt from CSRF.

- **A guest at authorize** gets an `AuthenticationException` for `lanyard.guard`, which the host's own `redirectGuestsTo()` answers. No route name is assumed.
- **The Inertia hop:** a request carrying `X-Inertia` gets `Lanyard\Http\Responses\FullPageVisit::to($url)`, which is Inertia's protocol (`409` with `X-Inertia-Location`) without any `Inertia\` reference.
- **Controllers** constructor-inject only stateless services (`Servers`, `Tokens`). Laravel keeps a route's controller instance across Octane requests.

### 4.3 What `LanyardServiceProvider` (package-tools) wires

- **Config:** `config/lanyard.php`, publishable.
- **Migrations:** loaded with `loadMigrationsFrom()`, so they run with the host's `migrate` and never on install. Publishing them waits for phase 6.
- **Views:** `lanyard::logout` and `lanyard::error`, chosen through `lanyard.views.logout` and `lanyard.views.error`.
- **Commands and schedule:** `lanyard:client`, `lanyard:keys:rotate`, `lanyard:keys:revoke`, `lanyard:sweep`, `lanyard:prune` and `lanyard:purge`. The schedule goes through `callAfterResolving(Schedule::class)`, with opt-out `lanyard.schedule=false`:
  - `lanyard:sweep` every minute, `withoutOverlapping(10)`, `onOneServer()`
  - `lanyard:prune` and `lanyard:purge --expired` hourly, `onOneServer()`
  - `lanyard:keys:rotate` monthly, `onOneServer()`
- **Cross-site refusal:** `RefuseCookielessCrossSiteRequests` is prepended to the host's `lanyard.cross_site_refusal.group` (`web`). It has an `except` list of paths (for a host's own `form_post` callbacks) and opt-out `enabled=false`. The IdP's cookie *is* the host's session cookie, so a host page answering a cookieless cross-site request would sign the browser out of the IdP.
- **User deletion:** `Lanyard\Subjects\ForgetDeletedUsers` is attached to the guard provider's Eloquent model: on `deleted` without `SoftDeletes`, on `forceDeleted` with it. It deletes subjects *and* grants (grants lose their foreign key to `users`). A soft-deleted user keeps their subjects for a restore. A non-Eloquent provider calls `Subjects::forget($userId)` itself, and the README says so.
- **Never:** `Auth::extend`, `Auth::shouldUse`, a binding under league's or Passport's names, any `Passport::` static, or any write to `oauth_*`.

**Octane.** Nothing request-specific lives in a singleton: `Servers` builds per call, `BearerToken` and `Continuation` keep state on the request or the session, `Scopes` is fixed after boot, and static classes read config at call time. A test reflects over `src/` and fails on any non-constant static property. Another resolves `Servers` across two simulated requests with different config and gets the second request's behaviour.

### 4.4 Config: the keys and their defaults

`config/lanyard.php`:
- `issuer` (`OIDC_ISSUER`, else `APP_URL`), `secrets` (`OIDC_SECRETS`), `ca_bundle` (`OIDC_CA_BUNDLE`)
- `table_prefix` (`lanyard_`)
- `routes.prefix` (`oidc`), `routes.middleware` (`['web']`)
- `guard` (`web`)
- `views.logout` and `views.error`
- `scopes`
- `claims` (null, meaning `AttributeClaims`), `adapter.sessions`, `adapter.assurance` and `adapter.people` (null)
- `signing_keys.retired_retention_hours` (`OIDC_RETIRED_KEY_RETENTION_HOURS`), `id_token_ttl`, `logout_token_ttl`
- `rate_limits.*` (as phase 1)
- `queue.connection` and `queue.name` (null, meaning the host's default)
- `schedule` (true)
- `cross_site_refusal.{enabled, group, except}`

The starter publishes it with `table_prefix => 'oidc_'`, `routes.prefix => 'oauth'`, `views => ['logout' => 'oidc.logout', 'error' => 'oidc.error']` and `claims => App\Lanyard\ProfileClaims::class`.

The other config files:
- **`config/lanyard-directory.php`:**
  - `routes.api` and `routes.invitation` (null: `{core prefix}/directory` and `{core prefix}/invitations/continue`, so a package never claims a path outside its prefix; the starter sets `api/directory` and `invitations/continue`)
  - `registration_route` (`register`)
  - `max_batch`, `per_minute`, `invites_per_minute`, `invites_per_recipient_per_hour`
- **`config/lanyard-keyring.php`:** `responses` (true; opt-out for a host with its own Keyring response swaps).
- **The starter's own `config/registration.php`:** `mode` (`OIDC_REGISTRATION`) and `allowed_domains` (`OIDC_REGISTRATION_DOMAINS`).

### 4.5 `prompt=none` in one place

`Lanyard\Authorization\SilentRequests` decides the error: `login_required` for a guest or a needed re-verification, and `interaction_required` for any other page the host would show. It has two callers:
1. **`AuthorizeController`, for what it knows itself:** a guest, a `stepUp()` that returns a page, an `id_token_hint` or `login_hint` naming someone else. It calls `AuthorizationResponse::fail()` with the error from `SilentRequests`. For a step-up it first puts the session back as it was before `stepUp()` (section 18): the host readied the page it returned (Keyring's and the fake host's challenge save the authorize URL as `url.intended`, Keyring's starts a confirm attempt), and a silent request never shows it.
2. **`AnswerSilentRequests`, listed before `web` on `lanyard.authorize`,** for what the host's group middleware answers before the controller runs (Keyring's enrollment and password-change gates). It acts only on a request whose `prompt` is text containing `none`; anything else isn't silent (`StepUpTest`'s malformed `prompt`). On the way back, it lets three kinds of response through unchanged:
   - a redirect to the redirect URI league validated
   - **a redirect back to this same authorize URL** (Keyring's dead-session restart as a guest, which `LogoutTest:88` pins)
   - any 4xx or 5xx (the cross-site refusal's 403 stays a 403)

   Any other 2xx page or 3xx redirect is replaced with an error redirect to the validated redirect URI, with `state` and `iss`: `login_required` when the guard is now a guest, `interaction_required` otherwise. The cookies of the replaced response are copied across, so a session the host rotated isn't lost. If validation fails, the response passes through unchanged and the error is shown at the IdP, as league does.

What this removes:
- **Deleted:** `PromptNone`, `PasswordChangeRequiredResponse`.
- **Keyring's `EnrollmentRequiredResponse`** only remembers where the person was going (`Continuation`).
- **Keyring's `SignedOutResponse`** keeps "carry on to this authorize URL as a guest" for every authorize request, so a non-silent request reaches the login page with `url.intended` set.
- **A test** pins the gathered order (`AnswerSilentRequests` before `RefuseCookielessCrossSiteRequests` before `StartSession`); another uses a fake host middleware that redirects to `/enroll`.

## 5. Tables

Every name is `config('lanyard.table_prefix')` plus the name below, through `Lanyard\Lanyard::table('clients')` in models, query builders and migrations; the expression indexes are prefixed too. **The prefix is fixed once migrated**, and the config comment says so. There's **no foreign key to `users`**, every `user_id` is a string, and `oauth_*`, `users` and `keyring_*` are never touched.

| Table | Columns | Keys | From |
|---|---|---|---|
| `clients` | `id` string(255) PK · `name` · `secret` nullable (hash; null = public, phase 5) · `previous_secret` nullable · `previous_secret_expires_at` nullable · `redirect_uris` json · `post_logout_redirect_uris` json · `backchannel_logout_uri` nullable · `grant_types` json · `scopes` json · `sector` nullable · `require_pkce` bool default true · `revoked` bool · timestamps | | `oauth_clients` plus phase 1's columns; Passport's `owner_*` and `provider` dropped |
| `auth_codes` | `id` char(80) PK · `user_id` string · `client_id` FK clients cascade · `scopes` json · `revoked` · `expires_at` · `oidc_context` text nullable | idx `user_id` | `oauth_auth_codes` |
| `access_tokens` | `id` char(80) PK · `user_id` string nullable · `client_id` FK cascade · `scopes` json · `revoked` · `expires_at` · `oidc_session_id` string(40) nullable · `auth_code_id` char(80) nullable · `claims_request` json nullable · timestamps | idx `user_id`, `oidc_session_id`, `auth_code_id` | `oauth_access_tokens` (Passport's `name` dropped) |
| `refresh_tokens` | `id` char(80) PK · `access_token_id` char(80) · `oidc_session_id` string(40) nullable · `revoked` · `expires_at` | idx `access_token_id`, `oidc_session_id` | none issued in phase 2. _Phase 5 (A2): issued, in Lanyard's own format, with `chain_id`, `client_id`, `user_id`, `scopes`, `acr`, `context` and `used_at` added in place; the session and `resource` columns carry what this row left room for._ |
| `sessions` | `id` string(40) PK · `registry_key` char(64) nullable unique (sha256 of the handle) · `encrypted_registry_id` text nullable · `authenticated_at` ubigint · `ended_at` nullable · timestamps | | `oidc_sessions` unchanged ("registry" means the adapter's session store) |
| `session_clients` | `id` · `oidc_session_id` FK sessions cascade · `client_id` FK clients cascade · `sid` string(64) · `sub` · `logout_state` string(16) nullable · `logout_jti` uuid nullable · `logout_attempts` tinyint default 0 · `logout_error` text nullable · **`security_event_id` ulid nullable FK security_events nullOnDelete** · timestamps | **unique (`oidc_session_id`, `client_id`, `(case when logout_state is null then 1 end)`)**: one live row per session and client, any number owed or failed (an expression index like phase 1's signing-key one) · idx `sid` · idx (`logout_state`, `updated_at`) | `oidc_session_clients` |
| `subjects` | `id` · `sector` · `user_id` string · `sub` string(64) · timestamps | unique (`sector`, `user_id`), (`sector`, `sub`) · idx `user_id` | `oidc_subjects` unchanged |
| `grants` | `id` · `user_id` string · `client_id` FK cascade · `sub` · timestamps | unique (`user_id`, `client_id`), (`client_id`, `sub`) | `oidc_grants` without its FK to `users`. Phase 4 adds expiry and approval columns here. _Phase 4 (handoff 3, assumed choice 3): it doesn't; access lives in its own tables (section 11), and grants gained only `scopes` (4.6c)._ |
| `signing_keys` | `kid` string(64) PK · `state` idx · `public_key` · `private_key` (encrypted) · `retired_at` nullable · timestamps | `{prefix}signing_keys_one_current_one_next` | `oidc_signing_keys` unchanged |
| `security_events` | `id` ulid PK · `type` string(32) (`session.ended`, `access.removed`; `minimum.raised` from phase 4's 4.5b) · `target_type` string(16) (`session`, `grant`; `stream` in phase 5) · `oidc_session_id` string(40) nullable · `user_id` string nullable · `client_id` string(255) nullable · `occurred_at` · `created_at` | idx `occurred_at` | new. Phase 5 adds `txn`, `initiator` and `reason` with CAEP, once something reads them. _Phase 5 (B1): added in place with `stream_id`, and the target types `user` and `stream`._ |

The starter loses its five Passport migrations (`2026_11_18_12460*`) and phase 1's seven OIDC migrations (`2026_11_18_130000` to `2026_11_20_130000`, except `2026_11_20_120000`, which keeps only `users.profile_claims`). There's no data carry-over: nothing is deployed, and `bin/sso-demo` runs `migrate:fresh`.

## 6. The security-event pipeline

**Model** (spike 0.3, cut to what phase 2 uses):

**An event** is one `security_events` row per occurrence. Its target is one IdP session or one (user, client) pair.

**The back-channel outbox is the session-client row.** It already carries the client, the `sid`, the `sub` and phase 1's delivery columns, and `security_event_id` says which event owed it. A logout token is minted per attempt (with one `jti` per delivery), so nothing else needs freezing.

**Phase 5's SSF channels** get their own `event_deliveries` table (a SET is signed once, and needs a unique `jti`, the stream, and `held`). The `Channel` contract is extracted then, not now, since back-channel is its only implementation.

_Phase 5 (B1, B2): `event_deliveries` holds back-channel deliveries too (Robert moved them off `session_clients`), with no `held` column; no `Channel` contract: `LogoutDeliveries` and `SsfDeliveries` each own their channel's rows, and `SecurityEvents` writes both._

```php
final class SecurityEvents
{
    /** Inside the caller's transaction: a session.ended event per session, their access tokens revoked, and in ONE update of session_clients every live row of theirs set pending with its security_event_id. @param Collection<int, string> $sessionIds @return list<string> event IDs */
    public function sessionsEnded(Collection $sessionIds): array;

    /** Its own transaction, sent after commit: an access.removed event, the person's access tokens at that client revoked, that client owed one logout token (with sid) for each of their live IdP sessions, found as live rows with client_id = C and sub = Subjects::of(C, user) in sessions not ended. Phase 4 calls it. */
    public function accessRemoved(string $userId, Client $client): void;
}
```

**`IdpSessions::end()`** runs in two halves:
- In one transaction: mark each session ended with a conditional update (once per session), then call `$events->sessionsEnded($ended)`.
- After the commit: `DB::afterCommit(fn () => LogoutDeliveries::send($eventIds))`, where `send()` dispatches one `SendLogoutToken($rowId)` per pending row of those events, each inside `rescue(fn () => Bus::dispatch(...))` as today.

A failure part way rolls everything back and leaves the session live for the sweep. A send that never happens leaves the rows pending for `resendOverdue()`. `SessionEndTestCase`'s two failure injections (`update oidc_access_tokens`, `update oidc_session_clients`) keep hitting the same statements.

**`SendLogoutToken`** (moved, behaviour unchanged):
- payload: the row ID only
- the compare-and-set claim on `logout_attempts`, with the `jti` made by the first attempt
- `ATTEMPTS = 5` across the queue and the sweep; backoff `[10, 60, 300, 900]`; timeout 30 s, under `retry_after`
- any 2xx: the row is deleted and `LogoutDelivered` dispatched
- `ConnectionException` or a 5xx: thrown for a retry
- anything else (3xx, any 4xx including 429 and 408, a special-use address through `PublicConnection`) or the last attempt: `failed`, `logout_error`, `LogoutFailed`, `$this->fail()`. The 429/408 flag stands (resolved 2026-11-21, Robert's decision: 429 and 408 are retried like a 5xx, honouring `Retry-After` up to the last backoff; PROGRESS.md, "Decisions taken, After the gates")
- no `failed()` method (phase 1's reason: under the sync queue it would stop the sweep's resend)
- dispatched on `lanyard.queue.connection` and `lanyard.queue.name`

**The sweep and the clean-up:**
- **`lanyard:sweep`:** `resendOverdue()` (pending and untouched for 20 minutes: dispatch again, or fail after five attempts), then `IdpSessions::sweep()`.
- **`lanyard:prune --hours=168`:**
  - ended sessions with no pending row (their rows cascade)
  - events older than the window that no pending row points at
  - code contexts expired five minutes or more
  - expired `previous_secret`s
- **Deferred:** `ThrottlesExceptions` per client (a release spends tries, which changes the attempt counts the tests assert), and `lanyard:deliveries --failed|retry` (phase 5's volume). Both go under "Next". **Built after all** (section 14): the item for the pipeline asked for both, and neither changes an attempt count a test asserts.

## 7. Class map

### 7.1 The IdP's `app/` (every file)

| Today | Destination |
|---|---|
| `Actions/Keyring/CreateNewUser` | stays; its rule calls `App\Registration\WhoMayRegister::allows($request, $email)` |
| `Actions/Keyring/{PasswordValidationRules,ResetUserPassword,UpdateUserPassword,ValidateEmailChange}`, `Concerns/ProfileValidationRules` | stay |
| `Console/Commands/Oidc{Client,KeysRotate,KeysRevoke,Sweep,Prune}Command` | `Lanyard\Console\{ClientCommand,RotateKeysCommand,RevokeKeyCommand,SweepCommand,PruneCommand}` (`lanyard:*`; same options and output) |
| (Passport's `passport:purge`) | `Lanyard\Console\PurgeCommand` (`lanyard:purge --expired`) |
| `Http/Controllers/Oidc/AuthorizeController` | `Lanyard\Http\Controllers\AuthorizeController`: `Assurance::stepUp()` instead of running Keyring's middleware; `Assurance::context()` and `HostSessions::current()` instead of `KeyringContext`; `AcrLevels`; `FullPageVisit`; `Servers` per request; `UserEntity`; `config('lanyard.guard')`. The `skipsAuthorization`/`consent_required` branch goes (every client is first party until phase 5's consent) |
| `Http/Controllers/Oidc/{Discovery,EndSession,Jwks,Userinfo}Controller` | `Lanyard\Http\Controllers\*`. Discovery: `acr_values_supported` from `Assurance::levels()`, scopes from `Scopes`. End session: `HostSessions::current()`/`signOut()`, views from config. Userinfo: the token from `BearerToken`, the user from `People::find()` (401 `invalid_token` when gone) |
| (Passport's `AccessTokenController`) | `Lanyard\Http\Controllers\TokenController` |
| `Http/Controllers/Api/DirectoryUsersController` | `Lanyard\Directory\Http\UsersController`: grants give the user IDs, `People::findMany()` the people, `ClaimsResolver` their `name` and `email` with the calling client; no join on `users` |
| `Http/Controllers/Api/DirectoryInvitesController` | `Lanyard\Directory\Http\InvitesController` |
| `Http/Controllers/DirectoryInvitationController` | `Lanyard\Directory\Http\InvitationController`; guests go to `lanyard-directory.registration_route` |
| `Http/Controllers/{Controller,Dashboard,DemoLocation,DemoState,Welcome}Controller`, `Settings/*` | stay |
| `Http/Middleware/AcceptsAccessTokenInBody` | **deleted** (`BearerToken`) |
| `Http/Middleware/{DenyFraming,RefuseCookielessCrossSiteRequests,ThrottleTokenRequests,ThrottleUserinfoRequests}` | `Lanyard\Http\Middleware\*` (the throttles read `ClientRepository::AUTHENTICATED` and `BearerToken`) |
| (Passport's `ValidateToken`, `auth:api`, `EnsureClientIsResourceOwner`) | `Lanyard\Http\Middleware\{ValidateToken (abstract), AuthenticateUserToken, AuthenticateClientToken}` |
| (new) | `Lanyard\Http\Middleware\AnswerSilentRequests`, `Lanyard\Authorization\SilentRequests` |
| `Http/Middleware/{HandleAppearance,HandleInertiaRequests}`, `Http/Requests/*` | stay |
| `Http/Responses/AfterEnrollment` | `Lanyard\Http\Continuation` (remember, forget, pull: where the person was going when the host sent them elsewhere; used by the directory and the keyring adapter) |
| `Http/Responses/BearerChallenge` | `Lanyard\Http\Responses\BearerChallenge` (no more reading Passport's emptied header) |
| `Http/Responses/EnrollmentRequiredResponse` | `Lanyard\Keyring\Responses\EnrollmentRequiredResponse`: remembers only, for `lanyard.authorize` and `lanyard.directory.invitation` |
| `Http/Responses/{SignedOutResponse,StatusResponse}` | `Lanyard\Keyring\Responses\*` |
| `Http/Responses/{PromptNone,PasswordChangeRequiredResponse}` | **deleted** (section 4.5) |
| (Inertia's `Inertia::location()`) | `Lanyard\Http\Responses\FullPageVisit` |
| `Jobs/SendLogoutToken` | `Lanyard\SecurityEvents\SendLogoutToken` |
| `Jobs/SendDirectoryInvite` | `Lanyard\Directory\Jobs\SendDirectoryInvite`: the account check through `People::findByLogin()`; a notifiable account is notified, anyone else on demand |
| `Models/OAuthClient` | `Lanyard\Models\Client` (`confidential()`, `requiresPkce()`, `subjectSector()`, `handlesGrant()`; no Passport parent) |
| `Models/SigningKey` | `Lanyard\Models\SigningKey` |
| (Passport's `AuthCode`, `Token`, `RefreshToken`) | `Lanyard\Models\{AuthCode,AccessToken,RefreshToken}` |
| `Models/User` | stays, without `HasApiTokens` and `OAuthenticatable` |
| `Notifications/DirectoryInvitation` | `Lanyard\Directory\Notifications\DirectoryInvitation` |
| `Notifications/Keyring/*`, `Support/*` | stay |
| `Oidc/{AccessToken,AuthCode,Client}Repository`, `NoRefreshTokens` | `Lanyard\OAuth\Repositories\{AccessToken,AuthCode,Client,RefreshToken}Repository` |
| `Oidc/AuthCodeGrant`, `IdTokenResponse`, `OpaqueAccessToken` | `Lanyard\OAuth\*`. `IdTokenResponse` takes the user from `People::find()` and dispatches `TokenIssued` |
| `Oidc/OpaqueTokenValidator`, `CallingClient` | **merged** into `Lanyard\Http\BearerToken` |
| `Oidc/{AuthenticationRequest,AuthorizationResponse}` | `Lanyard\Authorization\*`. `AuthenticationRequest` gets `People::findByLogin()` instead of `Keyring::normalizeUsername()`, `AcrLevels` instead of `ACR_VALUES`, and `loginHintFor()` reads `route('lanyard.authorize')` |
| `Oidc/ClaimsRequest` | `Lanyard\Claims\ClaimsRequest` |
| `Oidc/UserClaims` | `Lanyard\Claims\UserClaims` (`BY_SCOPE`, `release()`, `mayGoTo()`, values from `ClaimsResolver`), `Lanyard\Claims\AttributeClaims` (the default resolver), and the starter's `App\Lanyard\ProfileClaims` (extends it with `STORED`, `users.profile_claims`) |
| `Oidc/{ClientRegistration,Clients}` | `Lanyard\Clients\*` |
| `Oidc/DirectoryAudit` | **deleted** (`DirectoryCalled` plus the keyring listener) |
| `Oidc/{Secrets,HttpsUrl,PublicUrl,PublicConnection,HostResolver,SpecialUseAddresses}` | `Lanyard\Security\*` |
| `Oidc/Invitations` | split: `Lanyard\Directory\Invitations` (`link()`, `accept()`, `DAYS`, `holdsInvitationFor(Request, string $email)`; the MAC is over `Str::lower(trim($email))` on both sides, which is today's normalisation) and `App\Registration\WhoMayRegister` (`allows()`, `forPage()`: the mode and domains from `config('registration')`) |
| `Oidc/KeyringContext` | `Lanyard\Keyring\KeyringAssurance` (`context()`, `stepUp()` running `RequireAssurance`/`RequireFreshVerification` as the PoC does, `levels()` `aal1..aal3`, static `amr()`) |
| `Oidc/NotifyingSessionRegistry` | `Lanyard\Keyring\NotifyingSessionRegistry` (calls `IdpSessions`) |
| `Oidc/OidcSessions` | `Lanyard\Sessions\IdpSessions` (its `isOver()` becomes `KeyringSessions::isLive()`) |
| `Oidc/OidcSubjects` | `Lanyard\Subjects\Subjects` (`of`, `matches`, `forget(string $userId)`: subjects and grants) |
| `Oidc/{LogoutDeliveries,LogoutDeliveryState}` | `Lanyard\SecurityEvents\*` |
| `Oidc/{SigningKeys,SigningKeyState,Tokens}` | `Lanyard\Signing\*` |
| `Oidc/Base64Url` | `Lanyard\Support\Base64Url` |
| `Providers/AppServiceProvider` | stays, slimmed to defaults and `TrustProxies`. The Passport configuration, repository bindings, `$app->extend(SessionRegistry)`, the `User::deleted` hook and the directory limiters leave |
| `Providers/PassportServersProvider` | **deleted** (`Servers`) |
| `Providers/KeyringServiceProvider` | stays. Its four `respondWith` swaps move to `Lanyard\Keyring\KeyringServiceProvider`; the login page calls `AuthenticationRequest::loginHintFor()`, and the register page calls `WhoMayRegister::forPage()` |
| (new, keyring adapter) | `Lanyard\Keyring\{KeyringSessions, KeyringPeople, Listeners\RecordInSecurityLog, KeyringServiceProvider}`. `KeyringSessions` takes `current()` from `Sessions::current()`, `isLive()` from the PoC's `isOver()`, and `signOut()` from `SignIn::out()` plus `LoggedOut::dispatch()`. `KeyringPeople` extends `UserProviderPeople`, finding by `Keyring::username()` and `normalizeUsername()` |
| `bootstrap/app.php` | drops the `oidc.php` `then:`, `api.php`, both priority lines, the Passport exception render and map, and the cross-site prepend. It keeps `DenyFraming` on `web` (the core's class) |
| `routes/oidc.php`, `routes/api.php` | deleted. `routes/console.php` keeps only `example:*` |
| `config/oidc.php` | split: `config/lanyard.php`, `config/lanyard-directory.php`, `config/registration.php` |
| `config/passport.php`, the `api` guard in `config/auth.php` | deleted |

Class names keep their short name unless it names Passport, Keyring or the old `Oidc` prefix. Fewer renames means fewer places to get wrong.

### 7.2 The relying party (the connect agent's to build; constraints, then recommendations)

**Constraints:**
- `users` keeps exactly `id, sub, created_at, updated_at`.
- `sso_sessions` rows inserted with only `sid` and `session_id` must still work, and a sub-only logout must still end the sessions of a user who has no connector rows.
- `sid` stays **required in the lanyard profile** ("refuses an ID token without a session ID") and is optional in the standard one.
- The `oidc.*` session keys, the `directory.` cache prefix and `OidcClient`'s public methods stay.
- Both profiles refuse HS256 and `none`.
- The standard profile accepts untyped logout tokens, so the conformance RP baseline loses `oidcc-client-test-rp-backchannel-rpinitlogout`.
- `conformance/rp/setup.sh` runs the RP on the standard profile.

**Recommendations:**
- **Shadow users** keyed by (issuer, `sub`) in a connector table, with a `subject_column` driver on `users.sub` for single-provider apps like the relying party.
- **The `sid` table** keyed by (provider, `sid`), with `provider` defaulting to `default` and `sub` nullable.
- **Logout tokens** are looked up only for the provider whose issuer signed them.
- **The session parts** (the `sid` table, back-channel route, live-session middleware, step-up check) work with any OIDC client through one `remember(provider, claims, session)` call.
- **The class map:**
  - `OidcClient` to `Lanyard\Connect\OidcClient` with `Profiles\{Standard,Lanyard}`
  - `InvalidToken`, `Directory` (lanyard only)
  - `OidcController` to `Http\Controllers\SignInController`
  - `BackchannelLogoutController`, `EnsureSsoSessionIsLive`, `RequireRecentVerification`

## 8. Tests

| Suite | Where | What |
|---|---|---|
| Core | `packages/lanyard/tests/` | Unit (`ClaimsRequest`, `Secrets`, `SpecialUseAddresses`, `AcrLevels`). Feature on the fake host: `FakeHostProtocolTest`, `SecurityEventsTest` (an event per ended session, `security_event_id` on the owed rows, the grant target with two live sessions plus a third client, a re-sign-in during a pending grant delivery getting a new `sid`), `EmbeddingTest` (a custom prefix, `lanyard.*` names, the cross-site prepend with `except` and opt-out, the schedule opt-out, `MissingAdapter`'s message, no host route name needed, an `acme_` prefix naming every table and index), `OctaneStateTest` (4.3), `SilentRequestsTest` (4.5), `PurgeTest`. Also `tests/PassportHost/*` and `tests/ArchitectureTest`. Runs on SQLite, PostgreSQL, MySQL and SQLite with `--prefer-lowest` |
| Keyring | `packages/keyring/tests/` | `KeyringProtocolTest` (the shared suite through Keyring: a fixture `User` with `HasKeyring`, Keyring's migrations, `InteractsWithKeyring::verifiedWith()` and `totpCode()`, JSON requests so no page renderer is needed); the decorator on the `database` and `cache` registries (every method announces exactly the sessions it ends, once); the response swaps; the log entries |
| Directory | `packages/directory/tests/` | on the fake host: look-ups scoped to the caller's grants, invites always 202, the invitation link and `holdsInvitationFor()`, limits, a user's token refused, `registration_route` from config, scopes only when installed |
| Connect | `packages/connect/tests/` | the connect agent's |
| Starter | `tests/` | every existing test stays where it is, with the renames below; plus a new `tests/Feature/Oidc/LanyardConformanceTest` (the shared suite against the real starter config) |

**The fake adapter, `Lanyard\Testing\FakeHost`** (in core `src/Testing`; Keyring's `src/Testing` is the precedent):
- It implements `HostSessions` and `Assurance`, with sessions in an array on a singleton. It's test-only and not Octane-safe, and says so.
- `levels()` is `['low', 'high']`, deliberately not `aal*`, so the suite proves the core never hard-codes Keyring's names.
- `current()` reads `session('fake_host.handle')`.
- `stepUp()` sets `url.intended` and redirects to `/fake-host/step-up`, a path no test follows.
- Helpers: `signIn($user, $acr = 'low', $amr = ['pwd'])`, `raise($acr)`, `move()` (calls `IdpSessions::moved()`), `endTheHostsWay()` (calls `IdpSessions::ended()`), `lapse()` (only `isLive()` changes).
- `FakeHostServiceProvider` binds it. People and claims are the core defaults on Testbench's `users`.

**The shared protocol suite, `Lanyard\Testing\ProtocolConformance`:**
- It's a trait, so it runs in Testbench and in the starter's `TestCase` alike, with PHPUnit or Pest.
- It uses route names only, verifies tokens with `lcobucci/jwt`, and calls `Http::swap()` before faking (the phase 1 pitfall).
- Its hooks:

```php
abstract protected function lanyardUser(): Authenticatable;
abstract protected function signInAt(Authenticatable $user, string $acr): void;
abstract protected function answerStepUp(TestResponse $challenge): TestResponse;  // what a person does on the host's page; returns the response that comes back to authorize
abstract protected function endHostSessionTheHostsWay(): void;
abstract protected function moveHostSession(): void;
abstract protected function lapseHostSession(): void;
```

Its 13 tests:
1. The code flow gives an ID token that verifies against the JWKS, with the adapter's `acr`, `amr` and `auth_time`, the nonce, a `sid` and the stored `sub`.
2. Userinfo answers the same `sub` and the scope's claims, and refuses an ID token as a bearer token.
3. A silent guest gets `login_required`, with `iss` and `state`.
4. `acr_values` above the session gets the host's page; answering it gives a code at that level.
5. `max_age` past the last verification gets the page; afterwards `auth_time` is fresh.
6. `prompt=login` asks again right after signing in.
7. `prompt=none` needing a step-up gets `login_required` and shows nothing.
8. The host's own sign-out revokes the tokens and sends each client one logout token with its `sid`.
9. RP-initiated logout with this session's hint signs out through `HostSessions::signOut()`, with the same effect.
10. A moved session keeps its `sid`, and its later end still reaches every client.
11. The sweep ends a lapsed session and leaves a live one alone.
12. A code redeemed after its session ended gets `invalid_grant`, and its token is revoked.
13. A code redeemed twice revokes what it gave.

It runs in the core (fake host), the keyring adapter, the starter, and phase 3's plain adapter.

_Phase 3 (3.3) added a test, run on every adapter: an essential `acr` the host doesn't list gets `access_denied`. And a signed-in user the host has no session for (`HostSessions::current()` null) gets `login_required` before any step-up, where the core threw._

**The Passport host fixture, `packages/lanyard/tests/PassportHost/`:**
- **Providers:** `PassportServiceProvider`, `LanyardServiceProvider`, `FakeHostServiceProvider`.
- **Auth:** an `api` guard on the `passport` driver; a fixture `User` with `HasApiTokens` and `OAuthenticatable`.
- **Schema and keys:** Passport's own migrations and Lanyard's (prefix `lanyard_`); Passport keys generated into a temp folder.
- **Clients:** a personal access client and a client credentials client through Passport's own repository; `Passport::tokensCan(['host.read' => …])`.
- **Routes:** host routes `GET /api/host/me` (`auth:api`) and `GET /api/host/machine` (`EnsureClientIsResourceOwner::using('host.read')`). Passport keeps `/oauth`, and Lanyard is at its default `/oidc`.

Its four tests:
1. The host's tokens still pass `auth:api`: a `createToken()` JWT on `/me`, a Passport client credentials token on `/machine`. It also asserts that `app(AuthorizationServer::class)` and `app(ResourceServer::class)` are still Passport's.
2. A Lanyard token (code flow, fake host) gets 401 from `auth:api`.
3. Both host token kinds get 401 `Bearer error="invalid_token"` at `/oidc/userinfo`.
4. A host Passport client ID gets `invalid_client` without a redirect at `/oidc/authorize`, and 401 `invalid_client` at `/oidc/token` (client credentials and a code exchange).

**The architecture test:**
- It tokenises every file under the core's `src/`, `config/`, `routes/` and `database/` (`PhpToken::tokenize`). It fails on a qualified name, a `use`, or a **string literal** starting with `Keyring\`, `Inertia\`, `Laravel\Passport\` or `App\`, reporting the file and line.
- It also fails when `composer.json`'s `require` names `keyring/keyring`, `inertiajs/*` or `laravel/passport`.
- It proves itself on a fixture file holding `use Keyring\Facades\Keyring;` and `'Inertia\\Inertia'`.
- Variants: the directory forbids the same four; the keyring adapter forbids `Inertia\`, `Laravel\Passport\` and `App\`; connect forbids `Lanyard\` outside `Lanyard\Connect\`, plus `Keyring\`, `Laravel\Passport\` and `App\`.

**The starter's renames.** Each one goes under "Renames (phase 2)" in PROGRESS.md when its step makes it:

| Kind | Old → new |
|---|---|
| Imports and classes | the section 7.1 destinations for `OAuthClient` (as a type in bodies too), `SigningKey`, `OidcSubjects`, `Tokens`, `SigningKeys`, `SigningKeyState`, `Secrets`, `HostResolver`, `SpecialUseAddresses`, `OpaqueAccessToken`, `LogoutDeliveryState`, `Clients`, `ClientRegistration`, `AuthCodeRepository`, `Invitations`, `DirectoryInvitation`, `SendLogoutToken`, `RefuseCookielessCrossSiteRequests`; `Laravel\Passport\Http\Middleware\ValidateToken` → `Lanyard\Http\Middleware\ValidateToken`; `Laravel\Passport\Passport` with `Passport::authCode()->newQuery()` (×3) → `Lanyard\Models\AuthCode` with `AuthCode::query()` |
| Tables | `oauth_access_tokens` (incl. `SessionEndTestCase`'s regex), `oauth_auth_codes`, `oauth_refresh_tokens`, `oauth_clients` → `oidc_*` |
| Config | `oidc.issuer`, `.secrets`, `.signing_keys.*`, `.rate_limits.*` and `config('oidc')` → `lanyard.*`; `oidc.directory.per_minute` → `lanyard-directory.per_minute`; `oidc.registration.*` → `registration.*` |
| Commands | `oidc:client`, `oidc:keys:rotate`, `oidc:keys:revoke`, `oidc:sweep`, `oidc:prune`, `passport:purge` → `lanyard:*` |
| Route names | `passport.authorizations.authorize` → `lanyard.authorize`; `oidc.logout`, `oidc.logout.confirm`, `oidc.userinfo` → `lanyard.*`; `directory.users`, `directory.invites` → `lanyard.directory.*` |

Not changed: column names, view names, env var names, messages, paths, the Playwright specs and their helpers. The scripts `bin/sso-demo`, `conformance/setup.sh` and `conformance/rp/setup.sh` switch to `lanyard:*` and `config("lanyard.issuer")`.

## 9. Order, with a green checkpoint at each commit

"Green" means:
- **While working:** the parts the step touches.
- **Before each commit:** `bin/ci/all`, every package suite, and the Valet browser suite (`bin/sso-demo`, the `conformance/setup.sh` line, then `npx playwright test -c playwright.sso.config.ts`; sync queue, so no worker).
- **Every commit** updates PROGRESS.md: Done, Next, Decisions taken, Blocked, Renames, Gate commands.
- **The move rule:** a class moves into `packages/` only once everything it touches is already there.

**Step 1 builds the core: interfaces, the fake adapter and the Passport fixture, in six slices.**
- **1a. Skeleton.**
  - `packages/lanyard` with `composer.json`, an empty provider, a Testbench smoke test and `ArchitectureTest`.
  - The root path repository and `composer require lanyard/lanyard:@dev`.
  - `bin/ci/package-tests` and the package lint.
  - The `ci.yml` matrix entry and `COMPOSER_MIRROR_PATH_REPOS=1`.

  It lands first, so the connect agent only adds lines.
- **1b. Primitives that touch neither Passport nor Keyring.**
  - `Secrets`, `Base64Url`, `Security\*`, `Signing\*`, the `SigningKey` model and migration (prefix), `ClaimsRequest`, the `UserClaims`/`AttributeClaims`/`ProfileClaims` split.
  - `lanyard:keys:*`, `config/lanyard.php` (the starter publishes it with prefix `oidc_`).

  Only renames in the tests.
- **1c. The seam, still on Passport.**
  - In the core: the contracts, the value objects, `AcrLevels`, `People` with its default, `ClaimsResolver`, `MissingAdapter`, `SilentRequests`, `AnswerSilentRequests`, `Continuation`, `FullPageVisit`.
  - In `app/Lanyard/Keyring/`: `KeyringSessions`, `KeyringAssurance`, `KeyringPeople` and the responses, as real implementations. They move in step 2; none is a shim, and none is left at Gate 2.
  - The `app/` controllers and `OidcSessions` switch onto the contracts. `PromptNone` and `PasswordChangeRequiredResponse` are deleted.
  - This is the riskiest behavioural change, made while Passport still carries the OAuth half, so a failure points at the seam.
- **1d. Lanyard's own OAuth stack, and Passport out.**
  - Into the core: the models, migrations, repositories, entities, `Servers`, `TokenController`, `BearerToken`, the bearer middleware, routes and views; every remaining OIDC controller, `IdpSessions`, `Subjects`, `Clients`, `LogoutDeliveries`, `SendLogoutToken`; the commands, the schedule, the cross-site prepend, `ForgetDeletedUsers`.
  - `composer remove laravel/passport`, then `composer require --dev laravel/passport` with `dont-discover`. Passport's migrations, `PassportServersProvider`, its `bootstrap/app.php` lines and `User`'s traits go.
  - The remaining test renames.
  - Run `bin/ci/conformance op` here as well as at the gate.
- **1e. The fake host, the protocol suite and the fixture.**
  - `FakeHost` and `ProtocolConformance` with its 13 tests on the fake host.
  - The Passport fixture's four tests.
  - `OctaneStateTest`, `EmbeddingTest`, `SilentRequestsTest`.
  - The starter's `LanyardConformanceTest`.
- **1f. The security-event pipeline.**
  - `security_events`, `security_event_id` and the live-row expression index (editing the core's migrations: nothing is published).
  - `SecurityEvents`, `accessRemoved()` with its tests.
  - The events and the keyring listener (in `app/Lanyard/Keyring/`).

**Step 2: `lanyard/keyring`.**
- Move `app/Lanyard/Keyring/*` to `packages/keyring/src`, changing only the namespace.
- Its provider: `$app->extend(SessionRegistry::class, …)`, the three `respondWith` swaps behind `lanyard-keyring.responses`, and the log listener.
- Its Testbench suite.
- The README page "What Keyring adds": precise `acr`/`amr`, single logout from every way a session ends, step-up pages, resuming after enrollment, the security log.

Checkpoint: nothing under `app/Lanyard/Keyring` is left.

**Step 3: `lanyard/connect`.** A separate agent builds it from 1a on, in its own worktree branch `lanyard-connect`. It owns `packages/connect`, the relying party, `conformance/rp/**` and the relying-party lines of CI. It merges once its suite, the relying party's Pest and PHPStan, and `bin/ci/conformance rp` on the reduced baseline are green on top of `lanyard`. The shared files (`bin/ci/all`, `ci.yml`, the Dockerfile, PROGRESS.md) only conflict line by line.

**Step 4: `lanyard/directory`.** The controllers, `Invitations`, the job, the notification, routes, config, limiters, scopes and `DirectoryCalled`. The starter gets `App\Registration\WhoMayRegister` and `config/registration.php`. Its suite runs on the fake host, with its architecture test.

**Step 5: Gate 2.**
- READMEs: one per package, plus the Keyring page.
- The threat model's embedding section: the cross-site prepend, no guard, separate tables and keys.
- `bin/ci/all` with the package jobs, conformance op and rp through the packages, and the Valet suite.
- Both reviews over `lanyard-gate-1..HEAD`, the fixes, then the tag (the orchestrator's).

If a step can't go green, reset to the last green commit and describe what's left under "Next".

## 10. Disagreements, settled (one line each)

1. **Passport in the starter:** require-dev with `dont-discover` (seam), so `SigningKeysTest`'s two tests stay in place. Keeping it running (v1 room) makes the starter a hybrid whose purge assertion proves Passport's purge; removing it (embedding) moves two tests out of their suite, which isn't on the rename list.
2. **Purge:** a separate `lanyard:purge --expired` (seam, embedding), because `PruneTest` pins a separate hourly purge and "the row is the purge's to delete".
3. **View names:** config, and the starter keeps `oidc.logout` and `oidc.error` (embedding), so the seven `assertViewIs` stay untouched. Seam renamed them; v1 room missed them.
4. **Route names:** `lanyard.*`, listed as renames (all three), because the handoff requires them. The directory keeps `users` and `invites`, not v1 room's `people`, since nothing needs that rename. If a reviewer reads "names" narrowly, the fallback is `lanyard.routes.names` config.
5. **Silent requests:** `AnswerSilentRequests` (seam, v1 room), but it lets a redirect back to the same authorize URL and every 4xx and 5xx through, because `LogoutTest:88` pins the guest restart (embedding's catch) and the cross-site 403 must stay a 403.
6. **League servers:** built per call by a stateless `Servers` around the request (embedding). v1 room's singleton holds keys and wiring across requests; seam's container-scoped `TokenIssuance` duplicates request attributes the throttles already read.
7. **League's private key:** the current key's public half (seam), with no new class; a signing attempt fails. Embedding's `LazySigningKey` is a class for nothing.
8. **League's encryption key:** random per build (embedding). Nothing may use it, so an accidental use fails closed; seam's HKDF key would quietly make it work.
9. **ResourceServer:** none (seam, v1 room). It would only wrap `BearerToken`'s lookup in PSR-7. Recorded as a deviation from the handoff's text.
10. **Reading the token:** `BearerToken` reads the header or the form body once (v1 room), which deletes `AcceptsAccessTokenInBody` and the priority hacks.
11. **Composer versions:** no `options.versions`, and `COMPOSER_ROOT_VERSION=dev-main` in `bin/ci/package-tests`. Verified in section 0: that's the only case that breaks without it, and it works inside git too.
12. **League constraint:** `^9.4`. Seam's `~9.4` is the same range, and the host's Passport shares the install.
13. **PSR-7:** `guzzlehttp/psr7`, explicitly. Laravel already requires it; nyholm isn't installed, and discovery is a plugin hosts may block.
14. **package-tools:** yes (embedding, v1 room, Robert's skill), with plain providers as the fallback.
15. **Framework dependency:** `illuminate/*`, not `laravel/framework` (seam, the skill's compatibility rule), with `--prefer-lowest` in CI (embedding). (Since reversed: every package requires `laravel/framework`, PROGRESS, "Decisions taken, After the gates".)
16. **PHP:** `^8.5` (embedding), the only version tested. Seam and v1 room claimed an untested `^8.4`.
17. **Contracts:** `HostSessions`, `Assurance`, `ClaimsResolver`, `People`. Seam's set, with v1 room's name for sessions and its `findMany` for the directory's batch of 50 (no n+1). Embedding's `Usernames` goes: invitations normalise inside `Invitations`, and `login_hint` uses `findByLogin`.
18. **Levels:** `AcrLevels` and `AssuranceRequirement::atLeast()` (v1 room) replace the `'aal1' <= 'aal3'` string comparison and carry phase 4's minimums.
19. **Claims resolver:** it returns every value for (user, client, scopes) (embedding, v1 room), which is the handoff's wording and lets `UserClaims` keep filtering. Seam's extra claim-names argument is dropped.
20. **`sessions.user_id`:** dropped (seam had it). The grant target finds rows by (`client_id`, `sub`) (embedding, v1 room).
21. **Session-client uniqueness:** one live row per (session, client) through an expression index (embedding). Otherwise a re-sign-in during a pending grant-target delivery would reuse a `sid` that's about to be deleted (v1 room saw this, and refused the sign-in instead).
22. **`security_events` columns:** no `txn`, `initiator` or `reason` yet (v1 room). Nothing reads them in phase 2, and phase 5 adds them with CAEP.
23. **Pipeline API:** `sessionsEnded()` and `accessRemoved()` (seam), not `record(type, targets)` (v1 room). Two callers get two methods.
24. **Revoking refresh tokens** on an empty table (v1 room): not now. Whoever enables the refresh grant adds it (section 11).
25. **`IdpSessions`:** an instance with `HostSessions` injected (seam, v1 room), not static (embedding). No test calls it, and the Gate 1 review left static locators as phase 2 input.
26. **Invitations:** in the directory, with the policy in the starter's `WhoMayRegister` (seam). v1 room left them starter-only behind a links contract; embedding put registration policy into the directory.
27. **`AfterEnrollment`:** becomes `Lanyard\Http\Continuation` in the core (embedding's name, seam's placement), because both the directory and the adapter use it.
28. **User deletion:** handled in the core (embedding), aware of `SoftDeletes` (seam), so every adapter gets it. It deletes grants too.
29. **Directory events:** `DirectoryCalled` stays in the directory (embedding), and the keyring adapter listens by class constant (seam). v1 room's core placement leaks the module into the core.
30. **Migrations:** `loadMigrationsFrom()` (seam), not published copies committed in the starter (embedding), which would drift while phase 2 edits them.
31. **Route prefix default:** `oidc` (embedding), and the fixture runs on the default, which proves the default never collides with Passport's `oauth`.
32. **Discovery:** under the issuer's path (seam), as OIDC Discovery 1.0 section 4 says.
33. **Cross-site refusal:** auto-prepended with opt-out and `except` (embedding).
34. **Class names:** short names kept unless they name Passport, Keyring or `Oidc` (`SendLogoutToken`, `LogoutDeliveries`, `DirectoryInvitation` stay), for fewer renames.
35. **Bearer base class:** `ValidateToken` (seam), so the test's rename is its import alone.
36. **HTTP Basic decoding (embedding):** rejected. Gate 1 chose form-safe secrets over decoding, which breaks a client that sends a raw `+`.
37. **`lanyard:install` (embedding) and `lanyard:deliveries` (v1 room):** deferred; nothing needs them in phase 2. (`lanyard:deliveries` was built after all with the pipeline: section 14.)
38. **Protocol suite:** a trait with six hooks and 13 tests (seam). v1 room's abstract Testbench class can't run in the starter, and embedding's four hooks can't answer a step-up.
39. **Fake adapter:** in memory (embedding), with levels that aren't `aal*` (seam): no table and no routes.
40. **Order:** in place, in slices (seam), not copy-then-switch (embedding, v1 room): no parallel copy, and one cause per red.
41. **Octane check:** a reflection test on static properties plus a servers-per-call test (embedding), instead of seam's scoped-instance test.
42. **`sid` in the connector:** required in the lanyard profile, optional in standard (v1 room), because `SignInTest` pins the refusal.
43. **Consent:** the dead `skipsAuthorization`/`consent_required` branch goes (seam); phase 5 brings consent.
44. **Directory paths:** defaults under the core's prefix, with the starter setting `api/directory` (embedding's idea, applied more tightly), so a package never claims a host path outside its prefix.

## 11. Room for v1 (the shape now, the feature later)

- **Clients:** string IDs; one `Clients::find()`; nullable secret, which league already honours (`AbstractGrant` skips the secret, `AuthCodeGrant` forces PKCE, `ClientCredentialsGrant` refuses); the previous-secret overlap built.
- **Access governance (phase 4):** `grants` is the access row; its check goes after the identity checks and before step-up in `AuthorizeController`; `accessRemoved()` exists and is tested.
  - _Phase 4 (handoff 3, assumed choice 3): access lives in its own tables (`groups`, `group_members`, `client_assignments`, `access_requests`, and `clients.access`), answered by `Lanyard\Access\Access`, not on `grants`, which stays the record of who has signed in where._
  - _Phase 4 (4.3a): every change that takes access away calls `accessRemoved()` through `Lanyard\Access\Removals`, once for each grant holder the removed path reached who may not use the client after it (`Access::peopleWhoMayUse()`), in the change's own transaction._
  - _Phase 4 (4.3b): `lanyard:sweep` does the same for each membership and assignment whose expiry has come (`Lanyard\Access\ExpiredAccess`), ending the row (`ended_at`) in the same transaction, so the sweep run twice or killed part way acts on each row once; a path the sweep ended reaches nobody in a later removal._
- **Tokens:** access and refresh tokens carry `oidc_session_id`. Whoever enables refresh tokens adds them to `SecurityEvents`' revocations and adds rotation with reuse detection. Phase 5 adds `resource` to codes and tokens; `ValidateToken::accepts()` is where IdP-audience-only goes, and `BearerToken` is what introspection reads.
- **Assurance:** `AssuranceRequirement::atLeast()` in one place, `AuthorizeController::requirement()`.
  - _Phase 4 (4.5a): built there. The requirement is the level the request asks for raised to the strictest of `lanyard.minimum_acr`, the client's `min_acr` and the person's live groups' `min_acr` (on every client, handoff 3's assumed choice 12); a minimum the host doesn't declare gets `access_denied`, never a lower level. The ID token's `acr` keeps `acrFor()`'s rule._
  - _Phase 4 (4.5b): a raised minimum applies from each person's next authorization, or now with "apply now" (`Lanyard\Access\RaisedMinimums`, through `--apply-now` and `lanyard:apply-minimum`): everyone it holds is signed out of each client they have signed in to through the (user, client) target, under its own type, `SecurityEvents::minimumRaised()` (`minimum.raised`), which revokes and owes exactly as `accessRemoved()` does; their IdP sessions stay._
- **Events:** session and grant targets now. Stream, `event_deliveries` and the `Channel` contract come in phase 5.
- **Adapters:** the shared suite and `FakeHost` are ready for phase 3's plain adapter.

## 12. Risks

| Risk | Mitigation |
|---|---|
| A reviewer reads "class, table, config and command names" narrowly (route names, `AuthCode::query()`) | every rename listed with its reason; the route-name config fallback (item 4) |
| A starter test leaned on `auth:api` switching the default guard | run the starter suite right after 1d; fix only through existing helpers (`signedIn()`), never an assertion; if a test truly needs it, that's a flag |
| `AnswerSilentRequests` wraps the host's whole `web` stack | it acts only on a validated silent request, passes errors and the self-redirect, copies cookies, and has its own tests plus an order test |
| Keyring under Testbench needs its page renderer | JSON requests, as `StepUpTest` does; `Keyring::page()` closures returning plain responses if needed |
| The adapter's `respondWith` swaps collide with a host's own | the `lanyard-keyring.responses` opt-out; the README says to extend the adapter's classes |
| League's protected API (`validateScopes`, `encrypt`, `decrypt`) moves in a minor release | the code-flow, unknown-scope and encrypted-code tests fail first |
| Larastan can't boot a package | Testbench's bootstrap; failing that, plain PHPStan with stubs for that package, recorded; never a lower level |
| The parallel connect agent edits the same CI files | 1a lands the scripts first; merges conflict line by line |
| The fake host is too lenient | levels that aren't `aal*`, handles that move and lapse, and the same 13 tests on Keyring and on the starter |

## 13. As built: step 1 (the core), and where it deviates

Step 1 was run as one item: `packages/lanyard` built whole, with its own suite, next to the starter's untouched `app/`. Where it differs from the sections above, and why:

| Section | Design | As built | Why |
|---|---|---|---|
| 9, 10.40 | in place, in slices 1a to 1f, the starter switching as each lands | the core is built whole beside `app/`, which keeps its phase 1 code until the starter switches to the packages (a later step). The root `composer.json` doesn't require `lanyard/lanyard` yet, and `COMPOSER_MIRROR_PATH_REPOS=1` waits for that step too | the run's item boundaries. A red in the starter still has one cause: nothing in the starter touches the package until it switches |
| 11 | `resource` on codes and tokens in phase 5 | a nullable `resource` column on access and refresh tokens now; `AuthenticateUserToken` and `AuthenticateClientToken` take only tokens whose `resource` is null (this provider) | the item asked for room for a resource/audience (spike 0.2) next to the session reference. _Phase 5 (C1): `auth_codes.resource` added in place; the token columns and the two `accepts()` checks were used as built._ |
| 3 | `AssuranceRequirement::atLeast()` | not built; _phase 4 (4.5a): built, and called only in `AuthorizeController::requirement()`, once for each minimum (`lanyard.minimum_acr`, the client's `min_acr`, each of the person's live groups'); it refuses a level the host doesn't declare, and the builder answers such a minimum with `access_denied` before calling it_ | nothing calls it before phase 4's minimums; phase 4 adds it where `AuthorizeController` builds the requirement |
| 4.2 | endpoints in discovery as issuer + route path | the issuer's scheme and host + each route's path | an issuer with a path (`https://idp.example/tenant`) would otherwise name endpoints under `/tenant/…`, where no route is. Same result as before for an issuer without a path |
| 4.2 | (route names) | the POST `authorize` and `logout` routes are outside the `lanyard.` name group | inside it, both were named `lanyard.`, a duplicate that breaks `route:cache` |
| 4.3 | the cross-site refusal prepended to the group | prepended through the HTTP kernel, as Keyring appends its own middleware | the router's prepend is silently skipped while the group doesn't exist yet (console, tests), and the kernel writes its groups over the router's whenever one of them changes |
| 4.4 | (config keys) | adds `previous_secret_max_hours` (168) | the overlap window is bounded and configurable (1.18) |
| 6 | one update with each row's event | one update, the event found by a correlated subquery on `security_events` | the same single statement without raw SQL built from values (Larastan only takes literal SQL in `Expression`) |
| 2 | `require`: illuminate components | adds `illuminate/bus` and `illuminate/events`; the job and events use those traits and `Event::dispatch()` instead of Foundation's `Queueable` and `Dispatchable`. `require-dev` has no `firebase/php-jwt` | no Foundation class in the core. It still calls Foundation's helpers (`config()`, `redirect()`, `route()`…), so it needs a Laravel app, which every host is. lcobucci verifies tokens in the tests |
| 8 | the core's test list | also `ClientsTest` (the secret overlap, the secret rule, public clients), `SigningKeysTest`, `EndpointsTest`, `RateLimitTest`, `CustomPrefixesTest` (its own class, migrated afresh before and after, since `RefreshDatabase` migrates once per process on PostgreSQL and MySQL) and `MissingAdapterTest` | the item's own requirements, each with a test in the package |
| 2 | Larastan through Testbench | `testbench.yaml` loads the provider, so Larastan knows the commands' arguments; `configDirectories` names the package's `config/` | without them, every `$this->option()` is mixed and `env()` in the package's config is flagged |

## 14. As built: the security-event pipeline's delivery (after step 1)

The pipeline's item asked for what 1.3 left open: a dedicated queue, `ThrottlesExceptions` per client, a seam event for failed deliveries, and a command to list and retry them. Where that differs from section 6:

| Section | Design | As built | Why |
|---|---|---|---|
| 6 | `ThrottlesExceptions` per client deferred: a release spends tries | built as `Lanyard\SecurityEvents\ThrottlePerClient` (ten failed attempts within five minutes hold the client's other deliveries back for the rest of the window; any answer closes it). `SendLogoutToken` drops `$tries` for `retryUntil()` (three hours), so a release spends no try that matters; the row's `logout_attempts` still bounds the attempts at `ATTEMPTS`. A failed attempt is released after the job's own backoff in seconds (the subclass overrides `getTimeUntilNextRetryAfterException()`; ThrottlesExceptions counts whole minutes, and `LogoutDeliveryTest` retries after 10 seconds) | the deferral's worry doesn't hold once tries stop bounding the job: no assertion counts queue tries, and the starter's `LogoutDeliveryTest` runs unchanged in the package's port of it |
| 6 | (the last attempt) `$this->fail()` | the last failed attempt throws `Lanyard\Exceptions\OutOfAttempts`, which the breaker fails the job with (`failWhen`) | a job that returns is a client that answered to ThrottlesExceptions, which would close the breaker on every delivery's last failure |
| 6 | the job claims its attempt from a fresh read | the job reads its row once, in `middleware()` (the breaker needs the client ID), and takes its attempt from that reading | the compare-and-set must be on the first read, or a copy that ran in between would let this one take a second attempt (`LogoutDeliveryTest`'s two-copies test) |
| 6 | `resendOverdue()` sends again every overdue pending row | it leaves a client's deliveries alone while the breaker holds that client back | otherwise each held delivery gets another copy every 20 minutes of an outage |
| 3, 6 | `LogoutFailed` from the job | `LogoutDeliveries::fail()` dispatches it, once (a conditional update), so the sweep's "the last attempt never finished" announces it too | every way a delivery fails reaches the seam |
| 6, 10.37 | `lanyard:deliveries` deferred | `lanyard:deliveries [id...] [--client=] [--retry]`: lists failed deliveries with client, event type, attempts, time and error; `--retry` sets them pending with five new attempts and the same `jti` (one `jti` per delivery), and dispatches them | the item asked for it; it's the only way to recover from an app's outage longer than the backoff |
| 4.4 | `queue.connection` and `queue.name` null | the same defaults, read from `LANYARD_QUEUE_CONNECTION` and `LANYARD_QUEUE`, with the README's warning | a dedicated queue as the default would send no logout token at all on a host whose worker doesn't listen to it, which nothing would report. The breaker is the bulkhead that needs no worker setup |

## 15. As built: step 2, the keyring adapter

Built whole in `packages/keyring`, from the PoC's `KeyringContext`, `NotifyingSessionRegistry` and Keyring response swaps, next to the starter's untouched `app/`; the starter switches onto both packages in the step after. Where it differs from the sections above, and why:

| Section | Design | As built | Why |
|---|---|---|---|
| 9 | step 2 moves `app/Lanyard/Keyring/*` into the package | there is no `app/Lanyard/Keyring` (section 13: the core was built beside `app/`); the adapter is written from the PoC's classes in `app/Oidc` and `app/Http/Responses`, which the starter switch deletes | the run's item boundaries, as in section 13 |
| 4.5, 7.1 | `PasswordChangeRequiredResponse` deleted | kept as a swap that only remembers where the person was going (`Lanyard\Keyring\Responses\PasswordChangeRequiredResponse`), and `StatusResponse` redirects there on `password-updated` | the item asks for resuming after a forced password change where Keyring's API allows it, and it does; the `prompt=none` conversion stays in `AnswerSilentRequests` alone |
| 7.1 | the enrollment swap remembers for `lanyard.authorize` and `lanyard.directory.invitation` | the route names are config, `lanyard-keyring.continue_routes`, with those two as the default; the starter sets `directory.invitation` until the directory package exists | no route name the adapter can't be told; the directory is step 4 |
| 3 | `RecordInSecurityLog` also writes `DirectoryCalled` | not yet: the directory package doesn't exist, and listening by class constant still needs the class for PHPStan (the design's `require-dev`). The starter's `App\Oidc\DirectoryAudit` keeps writing `directory.*` to Keyring's log, byte for byte, until step 4 adds the event and its listener here | the move rule (section 9): nothing moves before what it touches |
| 3 | (log entries) | entries name nobody: the person's ID is in `meta` (`user_id`), not the entry's owner | an owned entry shows on that person's own activity list on the security page, which Lanyard's machinery shouldn't fill |
| 3 | `NotifyingSessionRegistry` calls `IdpSessions` | it resolves `IdpSessions` when it reports, not in its constructor | `IdpSessions` needs `HostSessions`, which needs Keyring's `Sessions`, which is built on this registry: injecting it is a container cycle |
| 2 | keyring on SQLite in `bin/ci/all` | on all three databases and at `--prefer-lowest`, as the core | a minute more, and MySQL's JSON key order caught a test that compared log entries in order |
| 8 | `KeyringProtocolTest` with `verifiedWith()` and `totpCode()` | the fixture user has a password and an attested security key (the fixture registers `WebAuthn::securityKeys()->requireAttestation()`), so the suite's strongest level, `aal3`, is within reach; `answerStepUp()` answers Keyring's real challenge with `Keyring::fake()` deciding the key's proof, and the password when Keyring asks for it too | with an authenticator app only, `aal3` is out of reach and Keyring answers with its enrollment page, which the suite can't follow back |

## 16. As built: step 2, the starter on the packages

| Section | Design | As built | Why |
|---|---|---|---|
| 4.4, 7.1 | `config/oidc.php` split into `config/lanyard.php`, `config/lanyard-directory.php` and `config/registration.php` | `config/lanyard.php` and `config/lanyard-keyring.php` now; `config/oidc.php` keeps `registration` and `directory` until step 4 moves them, so `oidc.registration.*` and `oidc.directory.*` aren't renamed in the tests yet | the directory and the registration policy (`WhoMayRegister`) are step 4's |
| 7.1, 8 | the directory controllers, `Invitations`, `SendDirectoryInvite`, `DirectoryInvitation`, `DirectoryAudit` move to `lanyard/directory`; route names `lanyard.directory.*` | they stay in `app/`, rewired onto the core (`AuthenticateClientToken`, `BearerToken`, `Clients`, `Continuation`, `Secrets`, Lanyard's `Client`); `routes/api.php` stays for the API, the invitation route moved to `routes/web.php`; the route names stay `directory.*` | step 4; the directory's renames land with it |
| 7.1 | `UsersController` through `People::findMany()` and `ClaimsResolver` | still this app's controller: the client's grants, then `User::whereKey()` | a join of `users.id` with the grants' string `user_id` fails on PostgreSQL; the `People`/`ClaimsResolver` version is step 4's |
| 9, 13 | the starter switches slice by slice in step 1 | the starter switched in one step after the core and the adapter were built and green on their own | the run's item boundaries (sections 13 and 15) |
| 8 | `LanyardConformanceTest` (the shared suite against the real starter config) | as planned, with `SECURITY_KEY_ATTESTATION`'s config on and an attested security key for its user, like the adapter's suite | `aal3` needs an attested key; with an authenticator app it's out of reach |
| 5 | the starter loses phase 1's seven OIDC migrations, "except `2026_11_20_120000`, which keeps only `users.profile_claims`" | as planned, renamed `2026_11_20_120000_add_profile_claims_to_users_table.php` to say what it does now | fresh migrations: `bin/sso-demo` and the CI build every database from scratch |

## 17. As built: step 4, `lanyard/directory`

Built in `packages/directory` from the starter's directory code, which the same commit deletes from `app/`; the starter requires the package and keeps only its registration policy (`App\Registration\WhoMayRegister`, `config/registration.php`) and its configuration (`config/lanyard-directory.php`). Where it differs from the sections above, and why:

| Section | Design | As built | Why |
|---|---|---|---|
| 7.1, 10.26 | `Lanyard\Directory\Invitations` with `holdsInvitationFor(Request, string $email)`, called by the starter's `WhoMayRegister` | the starter's registration asks an interface, `Lanyard\Directory\Contracts\Invitations` (`holdsInvitation(Request)`, `holdsInvitationFor(Request, string $email)`), bound with `bindIf` to `Lanyard\Directory\Invitations`, which keeps the static `link()`, `accept()` and `DAYS` the tests call | the item asks for invitations to tie into the starter's invite-only registration through an interface, not `App\` classes; `holdsInvitation()` is what the register page's `invited` needs |
| (none) | the directory's errors as the host renders them | its own refusals are RFC 9457 problem details (`application/problem+json`, `type` `about:blank`): `422` with an `errors` member (`field`, `code` from the failed rule, `detail`; one per invalid field, `bail` on every rule list), `429` through the named limiters' `response()` with `Retry-After`. A token's refusal stays RFC 6750's, from the core's bearer middleware | a package can't count on the host's exception handler: at the default path (`oidc/directory/*`, outside the starter's `api/*` JSON rule) a client that didn't ask for JSON got a redirect for a validation failure and an HTML page for a 429. `about:blank` rather than a type URI of our own, which would be a public identifier forever before any page documents it (README "Errors") |
| 7.1 | (the limiters) | named `lanyard-directory` and `lanyard-directory-invites` (were `directory`, `directory-invites`), defined by the package's provider and applied with `ThrottleRequests::using()`; the signed route uses `ValidateSignature::class` | a host's own `directory` limiter would collide in the one registry; no reliance on the host's middleware aliases |
| 7.1 | `SendDirectoryInvite`: the account check through `People::findByLogin()`, a notifiable account notified, anyone else on demand | as planned, plus `ShouldBeEncrypted` and three tries with a 60 s and 300 s backoff; an account whose model isn't notifiable gets the app's link on demand | the address is in the payload, and invitations otherwise keep it out of every URL and log; a second email is the lesser harm next to an invitation lost to one mail-server error (the starter's worker had the default single try) |
| 7.1 | `UsersController` through `People::findMany()` and `ClaimsResolver` | as planned, the resolver asked for the `email` and `profile` scopes' claims, so `name` and `email` are what the client would get at sign in (the starter's `ProfileClaims` included) | the lookup's answer is unchanged: a grant holder's name and email, whatever scopes that person granted (see PROGRESS "Next" for phase 4) |
| 7.1 | (the session) | the opened invitation is kept under `lanyard.directory.invitation` (was `oidc.invitation`) | the package's name; no test or spec reads the key |
| 15 | the starter sets `lanyard-keyring.continue_routes` to its `directory.invitation` | the starter's override is gone: the adapter's default names `lanyard.directory.invitation` | the route now has the name the default expected |
| 2 | directory on SQLite in `bin/ci/all` | on all three databases and at `--prefer-lowest`, as the core and the adapter | the same minute's cost, and the lookup's string user IDs are what PostgreSQL is strict about |

## 18. As built: step 3, `lanyard/connect`, and the integration step

Built by the connector track in `packages/connect` (branch `lanyard-connect`), from the relying party's phase 1 code, which the same work deleted from its `app/`; merged into `lanyard` in both repos by the integration step, which also wired CI and conformance through it. Where it differs from section 7.2 and the sections above, and why:

| Section | Design | As built | Why |
|---|---|---|---|
| 7.2 | `OidcClient` with `Profiles\{Standard,Lanyard}` classes | a `Profile` enum (`standard`, `lanyard`) | the profiles differ in four yes/no rules (`sid`, an untyped logout token, the logout token's `exp`, the directory) and an `acr` default; a class per profile would hold nothing but those flags |
| 7.2 | `remember(provider, claims, session)` | `SsoSessions::remember(session, provider, claims)` | the session is what's remembered; the provider and claims say about what |
| 7.2 | (routes) | every route path is config, and `false` leaves the route out | an app signing in with another client (Socialite) keeps only the callback (step-up comes back there) and the back-channel route |
| 7.2 | (nothing on old rows) | `lanyard-connect:prune`, scheduled daily by the connector's provider (`schedule`, left out on the cookie session driver; the Gate 2 check moved it there from the relying party's `routes/console.php`, since each provider owns its schedule): forgets `sso_sessions` rows whose session the store no longer has, leaves rows younger than `session.lifetime`, and refuses to run on the cookie driver | the PoC's rows never went away |
| 7.2 | the `sid` table keyed by (issuer, `sid`) (the brief) | keyed by (provider name, `sid`), `provider` defaulting to `default` | the relying party's tests insert rows with only `sid` and `session_id`; one provider name is one issuer, and the back-channel URL names the provider, so a token is only checked against, and only ends rows of, the provider whose issuer signed it |
| 7.2 | `conformance/rp/setup.sh` runs the RP on the standard profile; the baseline loses `oidcc-client-test-rp-backchannel-rpinitlogout` | as planned (`OIDC_PROFILE=standard` in `.env.conformance`); `conformance/rp/expected-failures.json` is empty | the standard profile takes the suite's untyped logout token; no entry covered `sid` or the logout token's `exp`, so nothing else came off |
| 9 (step 1a) | `COMPOSER_MIRROR_PATH_REPOS=1` in the compose image | already there since step 2; the relying party's path repository (`../keyring-sso-idp/packages/connect`) resolves in the compose `php` service, which mounts both repos at `/src/…` | nothing to change |
| 9 (step 5) | the package jobs in `ci.yml` and `bin/ci/all` | `connect` joins the `packages` matrix and `bin/ci/all` like the others (all three databases and `--prefer-lowest`); the relying party repo gets workflows of its own (`ci.yml`: lint, `rp-tests` on three databases, e2e; `conformance.yml`: the RP plans), each checking the IdP out next to it and calling its `bin/ci/` scripts | 1.20 found that a pull request on the relying party ran no conformance plan; the connector now lives in the IdP repo, where `conformance.yml` already runs for `packages/**` (its `paths-ignore` leaves out only docs, the starter's PHP tests and Markdown) |
| 4.5 | `AuthorizeController` answers a silent step-up with `SilentRequests` | the same, after putting the session back as it was before `stepUp()` | found while writing the keyring proposal: a `prompt=none` request that needed a step-up left the authorize URL as `url.intended` (and on Keyring a confirm attempt), so the browser's next sign in at the IdP would land on that silent request; the shared protocol suite's `test_prompt_none_that_needs_a_step_up_leaves_nothing_to_come_back_to` pins it on every adapter. The proposal asks Keyring for a check without side effects |

