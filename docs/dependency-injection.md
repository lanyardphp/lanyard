# Lanyard: dependency injection in the packages

Package code gets what it uses through the container (constructor, or the method the container calls), never from Foundation helpers, facades or service location. The packages then require `illuminate/*` (+ `illuminate/contracts`, `psr/clock`, `psr/log`) instead of `laravel/framework`. Every DI step follows this document; a step that has to deviate updates it in the same commit and says why. Inventory taken before the refactor (token scan of `packages/*/{src,routes,config,database,resources}`, then composer-require-checker 4.24.0 on each package with `laravel/framework` taken out of `require`).

## 1. Rules

| Rule | |
|---|---|
| Inject | Contracts first (`illuminate/contracts`, PSR), else the `illuminate/*` class. |
| Constructor or action (all four packages, since the review, section 16) | A controller takes in its constructor every service that holds nothing a test swaps: the framework's stateless ones (config, auth factory, URL generator, redirector, response and validation factories, database manager, rate limiter, clock), the package's built on them, and the host's `Assurance`, `People` and `ClaimsResolver`. It takes in the action (and a job, command or listener in `handle()`) what a test swaps mid-test (the events and bus dispatchers, notifications, the HTTP client factory, the logger), every service that holds one of those (`IdpSessions` and `LogoutDeliveries`, the host's `HostSessions`, `OidcClients`), `Servers`, and the request's own things (`DeferredCallbackCollection`). A route keeps its controller for a test's whole app, so only the action sees a fake made after the first request. When two action parameters may be one object (a host class that is both `Assurance` and `HostSessions`), `Assurance` goes in the constructor: Laravel skips an action parameter an earlier argument already satisfies. Middleware is built for each request, so its constructor takes anything. |
| Per request | The session from the `Request` (`$request->session()`), never a constructor. Outside a request (`OidcClient::beginSignIn()`, `FakeHost`'s sign ins in tests), the `SessionManager`, which hands out the store the request then uses. |
| Config | Inject `Config\Repository` and read on each call, as `config()` does now. Tests set config after boot; a value cached in a constructor would ignore it. |
| Lifetimes | No new singletons holding the events `Dispatcher`, `Http\Client\Factory` or `Notifications\Dispatcher`: `Event::fake()`, `Http::fake()/swap()` and `Notification::fake()` (12, 35 and 27 uses in the tests) swap the container's instance, and only objects resolved after the fake see it. |
| Statics | Pure ones stay static (`Base64Url`, `SpecialUseAddresses`, `Continuation`, `FullPageVisit`, `AcrLevels::of`, `ClaimsRequest`, `UserClaims::mayGoTo`, `ValidateToken::using`, `KeyringAssurance::amr`, `OidcClient::base64url`, `Problem`, exception named constructors, `AuthCodeRepository::scopeNames`, `SilentRequests::isSilent`, `BearerToken::sent`, `BearerChallenge` (all of it since the review: `unauthenticated()` takes the realm from its caller), `HttpsUrl::isHttps`, `ForgetDeletedUsers::eventFor`, `UserProviderPeople::isModelOf` (it takes the provider), `Psr7`, `IdpSessions::hashOf` and `lanyard/laravel`'s `HostSessionRecord::from` (section 24); `AuthorizationResponse::code` was listed here, but it puts the issuer in, so it went with the rest of that class, section 12). A static that reads config, a service or the time becomes an instance method of an injected service (section 6). |
| Parameter instead | Models and job middleware can't be injected: a method that needs a service takes it as a parameter (`SigningKey::generate(Secrets)`, `Client::acceptsSecret(Hasher, ClockInterface, …)`, `ThrottlePerClient::holdsBack(RateLimiter, …)`). What a host calls is an instance method of a service it resolves (`AuthenticationRequests::loginHintFor(Request)`, since the review). |
| Providers | The composition root: `$this->app->make()` and `callAfterResolving()` are fine there, helpers and facades are not (`config()` becomes `$this->app->make(Repository::class)->get()`). |
| Allowed helpers | `illuminate/support` and `illuminate/collections` functions that locate nothing: `collect`, `data_get`, `last`, `filled`, `class_basename`, `class_uses_recursive`, and `env()` in `config/*.php` only. `{{ }}` in Blade (compiles to `e()`). |
| Tests | Package tests keep helpers and facades. `src/Testing/ProtocolConformance.php` is a test trait: it keeps facades and `$this->app`, but its helper calls become `$this->app->make(…)` because composer-require-checker reads `src/`. |

## 2. Kinds and their targets

Short names are used in section 10.

| Found | Target (short name) | Declared by |
|---|---|---|
| `config()` | `Illuminate\Contracts\Config\Repository` (Config) | illuminate/contracts |
| `now()`, `today()`, `time()`, `Carbon::now()` | `Psr\Clock\ClockInterface` (Clock), section 4. Arithmetic on its time with a `DateInterval` in every package (`$clock->now()->sub(new DateInterval('PT20M'))`; was Carbon's in the core and connect until the review) | psr/clock |
| `app(X)`, `resolve(X)`, `$container->make(X)` | inject X | |
| `app()->environment()` | `HttpsRequirement`, bound by `LanyardServiceProvider` with a closure that asks the application's `environment()` on each call: tests switch it with `detectEnvironment()`, which `config('app.env')` doesn't follow (it held the `Application` itself until the review) | illuminate/contracts |
| `route()`, `url()`, `URL::temporarySignedRoute()` | `Illuminate\Contracts\Routing\UrlGenerator` (Urls) | illuminate/contracts |
| `redirect()`, `to_route()` | `Illuminate\Routing\Redirector` (Redirector) | illuminate/routing |
| `response()` | `Illuminate\Contracts\Routing\ResponseFactory` (Responses) | illuminate/contracts |
| `session()` | `$request->session()` | illuminate/http |
| `abort()`, `abort_if()` | `throw new HttpException($code, $message)` (what `Application::abort()` throws) | symfony/http-kernel |
| `report()`, `rescue()` | `Illuminate\Contracts\Debug\ExceptionHandler::report()` (Handler); `rescue()` becomes try/catch + `report()` | illuminate/contracts |
| `defer()` | method-injected `Illuminate\Support\Defer\DeferredCallbackCollection`, `$deferred[] = new DeferredCallback(…)` (Deferred) | illuminate/support |
| `Event::` | `Illuminate\Contracts\Events\Dispatcher` (Events) | illuminate/contracts |
| `Bus::` | `Illuminate\Contracts\Bus\Dispatcher` (Bus) | illuminate/contracts |
| `Auth::` | `Illuminate\Contracts\Auth\Factory` (Auth), `->guard($name)` per call | illuminate/contracts |
| `DB::` | `Illuminate\Database\DatabaseManager` (Db): the facade's own root, so `table()`, `transaction()`, `afterCommit()`, `connection($name)` keep their names | illuminate/database |
| `Cache::` | `Illuminate\Contracts\Cache\Repository` (Cache) | illuminate/contracts |
| `Crypt::` | `Illuminate\Contracts\Encryption\Encrypter` (Crypt) | illuminate/contracts |
| `Hash::` | `Illuminate\Contracts\Hashing\Hasher` (Hasher) | illuminate/contracts |
| `Http::` | `Illuminate\Http\Client\Factory` (Http) | illuminate/http |
| `Log::` | `Psr\Log\LoggerInterface` (Log) | psr/log |
| `Notification::route()->notify()` | `Illuminate\Contracts\Notifications\Dispatcher::send((new AnonymousNotifiable)->route(…), …)` (Notifications) | illuminate/contracts, illuminate/notifications |
| `RateLimiter::` | `Illuminate\Cache\RateLimiter` (Limiter); `RateLimiter::for()` in the provider | illuminate/cache |
| `Validator::make()` | `Illuminate\Contracts\Validation\Factory` (Validation) | illuminate/contracts |
| `app('session')->driver()` | `Illuminate\Session\SessionManager` | illuminate/session |
| `Route::` | `Illuminate\Routing\Router` in the provider (section 5) | illuminate/routing |
| `Schema::` | stays, migrations only (spot 3) | illuminate/support |
| `config()` in a migration | the `Config` facade (spot 3: connect's table names) | illuminate/support |
| `DB::` in a migration | `Schema::getConnection()->…` (`statement()`, `getTablePrefix()`, `getConfig()`) | |
| Blade `config()`, `url()`, `route()`, `@csrf` | view data from the controller: `$appName`, `$homeUrl`, `$confirmUrl`, `$csrfToken` (`<input type="hidden" name="_token" value="{{ $csrfToken }}">`) | |
| `Illuminate\Foundation\Http\Kernel` | `Illuminate\Contracts\Http\Kernel`; its group methods are Foundation's only, so call them after `method_exists()` (PHPStan narrows on it) | illuminate/contracts |
| An exception's `render()` (`ProviderUnavailable`) | The handler calls it without the container: the view response moves to a `renderable()` the provider registers on the resolved `ExceptionHandler` (behind `method_exists`) | |
| A job's `retryUntil()`, `middleware()` | The queue calls them without the container: `retryUntil` becomes a property set at dispatch from the dispatcher's Clock; `middleware()` returns a class-string, which the queue's `Pipeline` builds through the container | |

## 3. The framework-limited spots

| Spot | Where | How |
|---|---|---|
| 1. Routes | each provider's boot | `Router` passed in by `callAfterResolving()`; no route files (section 5) |
| 2. Model table prefix | `Lanyard::useTablePrefix(string)`, called once in `LanyardServiceProvider::packageBooted()`; `Lanyard::table($name)` reads it (default `lanyard_`) | The only static state. Read only by `src/Models/*`, `src/Access/Models/*` (the access models), `database/migrations/*` and host code (the starter's `DashboardController`). Octane-safe: config doesn't change per request. Documented in the docblock and the core README |
| 3. Migrations | `database/migrations/*` | Facades, such as `Schema` and `Config`: the migrator runs a migration, not the container, so nothing can inject one. Each facade a migration uses is an entry in the architecture test's allow-list; `DB::` still goes through `Schema::getConnection()`. Connect's migrations read their table names with `Config::string('lanyard-connect.tables.…')`, and its services keep injecting Config (section 22) |

Services don't read spot 2: they inject `Lanyard\Tables` (`final readonly`, `__construct(public string $prefix)`, `name(string): string`), a singleton built from `lanyard.table_prefix` in `packageRegistered()`; the boot setter takes `Tables::$prefix`, so both come from one value. `directory` injects the same `Tables`.

## 4. The clock

| | |
|---|---|
| Binding | `LanyardServiceProvider::packageRegistered()` and `ConnectServiceProvider::packageRegistered()`: `$this->app->singletonIf(ClockInterface::class, fn () => FactoryImmutable::getDefaultInstance())`. A host's own binding wins. |
| Why this one | Carbon 3's `FactoryImmutable` implements PSR-20, and `Carbon::setTestNow()` / `CarbonImmutable::setTestNow()` set the test time on exactly this default instance (`Carbon/Traits/Test.php:52`). Laravel's `travel()`/`travelTo()` and `Date::setTestNow()` end there, and so does the starter's `TestClock` (a closure, `Carbon::setTestNow(fn ($now) => $now->addSeconds($offset))`). `now()` returns a `CarbonImmutable` whatever `Date::use()` says, so the starter's `Date::use(CarbonImmutable::class)` and Laravel's default `Carbon` both mix with it. |
| Proof (tests added) | `packages/lanyard/tests/Feature/ClockTest.php` and `packages/connect/tests/Feature/ClockTest.php`: the resolved clock reads (1) `Carbon::setTestNow('2031-02-03 04:05:06')`, (2) a closure test-now that adds 90 s, (3) `travel(5)->minutes()` and `travelTo()`, (4) the same second as `Date::now()` with the default date class and after `Date::use(CarbonImmutable::class)`, (5) a host's `ClockInterface` binding wins. The starter: `tests/Feature/LanyardClockTest.php`, `TestClock::set(120)` then `apply()` moves Lanyard's clock 120 s ahead, with `AppServiceProvider`'s `Date::use()` in force. |
| Requirements | `psr/clock ^1.0` in every package that injects it; `nesbot/carbon` in `lanyard` (has it) and `connect` (adds it) for the binding. |

## 5. Routes into the providers

| Package | Now | After |
|---|---|---|
| lanyard | `routes/lanyard.php`, `->hasRoute('lanyard')` | `private function routes(Router $router): void` in `LanyardServiceProvider`, the same definitions, names, middleware and order; the two POST closures take `(Request $request, Redirector $redirector)` |
| directory | `routes/directory.php` | `DirectoryServiceProvider::routes(Router)` |
| connect | `routes/connect.php` | `ConnectServiceProvider::routes(Router)`; `whereIn('provider', …)` from the injected `Providers` |

In `packageBooted()`: `if (! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) { $this->callAfterResolving(Router::class, $this->routes(...)); }` (`CachesRoutes` is `illuminate/contracts`; the check is `loadRoutesFrom()`'s, so `route:cache` behaves as today). The `routes/` folders go, so each `ArchitectureTest` drops `routes` from its folder list (Finder and `RecursiveDirectoryIterator` throw on a missing folder).

## 6. Statics that become services

Test call sites change only how the test gets the service or builds the object.

| Static now | After | Test call sites (file × count) |
|---|---|---|
| `Secrets::{sign,verify,encrypt,decrypt}` | `Secrets` service (Config) | `app(Secrets::class)->…`: `PremadeSigningKeys` in lanyard, keyring, directory, starter (1 each), starter `SessionTokensTest` (2 encrypt, 3 decrypt) |
| `Tokens::issuer()` | instance method (Tokens gains Config, Clock, `HttpsRequirement`, Secrets) | `app(Tokens::class)->issuer()`: lanyard `SilentRequestsTest` 1, starter `LogoutTest` 1, `OidcProviderTest` 3 |
| `Subjects::{of,matches,forget}` | `Subjects` service (Db, Tables, Clock) | `app(Subjects::class)->of()`: directory `UsesTheDirectory` 1, starter `DirectoryTest`, `LogoutTest`, `SubjectsTest` 1 each |
| `OpaqueAccessToken::{format,idFrom}` | service (Secrets) | starter `SessionEndTestCase` 1 |
| `SigningKey::generate()`, `->privateKey()`, `->encryptAgain()` | take `Secrets` as a parameter | `SigningKey::generate(app(Secrets::class))`, `->privateKey(app(Secrets::class))`: `PremadeSigningKeys` ×4 (1 + 1 each), starter `SigningKeysTest` 3 |
| `Client::acceptsSecret($secret)` | `acceptsSecret(Hasher, $secret)` | lanyard `ClientsTest` 1 |
| `new ClientRegistration(…)` (validates with `app(Scopes)`, `config()`, `Validator`) | `ClientRegistrations::make(…)`, same named arguments, validates (Validation, Scopes, Config, `HttpsRequirement`, `HostResolver`); `ClientRegistration` stays the value object | `app(ClientRegistrations::class)->make(…)`: lanyard `SignsIn` 1, `ClientsTest` 2, `EmbeddingTest` 1, `PurgeTest` 1; keyring `SignsIn` 1; directory `UsesTheDirectory` 1, `LookupTest` 1, `WithoutTheModuleTest` 1; starter `OidcTestCase` 1; `ProtocolConformance` 1 |
| `HttpsUrl::required()` | `HttpsRequirement::applies()` (App); `HttpsUrl`, `PublicUrl` and `PublicConnection` take `bool $required` (and `PublicUrl` the `HostResolver`) from whoever builds them | none |
| `LogoutDeliveries::*` | service (Db, Tables, Clock, Events, Bus, Config, Handler, Limiter) | none |
| `AuthCodeRepository::{wasIssuedFor,context,forgetExpiredContexts}` | `AuthCodes` service (Clock; `wasIssuedFor()` keeps league's clock, section 12); the league repository keeps its `Request` | none |
| `BearerToken::of()` | service (Clock, Tables, `OpaqueAccessToken`, `BearerChallenge`) | none |
| `BearerChallenge::*` | `unauthenticated()` an instance method (Tokens); the rest stay static (section 12) | none |
| `AuthorizationResponse::{error,fail}`, `SilentRequests::{refuse,fail}` | instance methods (Tokens, Redirector) | none |
| `AuthenticationRequest::read()` | `AuthenticationRequests::read()` (Subjects, `AuthorizationResponse`, Tokens); the value object stays, built with `Subjects` for `isFor()` | none |
| `AuthenticationRequest::loginHintFor(Request)` | `loginHintFor(Request, UrlGenerator)` | none (open point 3: one line of the starter's `app/`) |
| `ThrottlePerClient::holdsBack()` | `holdsBack(RateLimiter, string)` | none |
| `ForgetDeletedUsers::attachTo()` | a listener class, `handle(Authenticatable)` with `Subjects` and `UserProviderPeople` (only a record of the guard's provider is forgotten, `isOwnModel()`); the provider listens through Events | none |
| `IdpSessions::{markEnded,key}` (private) | instance methods | none |
| `Lanyard::table()` | spot 2; services use `Tables` | keyring `SecurityLogTest` 3, `SessionEndTestCase` 1: unchanged |
| connect `Provider::{named,defaultName,names}` | `Providers` service (Config); `Provider` stays the value object | `app(Providers::class)->named()`: connect `ShadowUsersTest` 10, `ProviderTest` 2 |
| connect `OidcClient::for()` | `OidcClients::for()` (Providers, Cache, Clock, Log, Http) | `app(OidcClients::class)->for()`: connect `IdTokenValidationTest` 6, `SignInTest` 1 |
| connect `OidcClient::takeFlow()` | instance method taking the request's session | none |
| directory `Invitations::{link,accept}` | service (Urls, Clock, Secrets) | `app(Invitations::class)->link()`: directory `InvitationsTest` 11, starter `InviteOnlyRegistrationTest` 7, `EnrollmentResumeTest` 3 |
| directory `DirectoryServiceProvider::perClient()` | provider instance method | none |
| keyring `NotifyingSessionRegistry` → `app(IdpSessions)` (lazy: IdpSessions needs Keyring's sessions, built on this registry) | `Closure(): IdpSessions` built in `KeyringServiceProvider` | none |
| `Testing\FakeHost` → `app(IdpSessions)` (same cycle) | the same closure, from `FakeHostServiceProvider` (optional, section 12) | none |

## 7. Requirements after (composer-require-checker decides the final list)

| Package | Drops | Adds (all illuminate/* at one floor per package) |
|---|---|---|
| lanyard | `laravel/framework ^13.9` | `illuminate/{auth,bus,cache,collections,console,contracts,database,encryption,http,queue,routing,support,testing,validation} ^13.9` (one floor: the queue hook is 13.9's, and a lowest install stays on one framework version), `psr/clock ^1.0`, `symfony/http-kernel ^7.4\|^8.0` |
| keyring | `laravel/framework ^13.0` | `illuminate/{collections,contracts,database,http,routing,support} ^13.0`, `psr/clock ^1.0` |
| directory | `laravel/framework ^13.0` | `illuminate/{bus,cache,collections,contracts,database,http,notifications,queue,routing,support} ^13.0`, `psr/clock ^1.0`, `symfony/http-kernel ^7.4\|^8.0` |
| connect | `laravel/framework ^13.0` | `illuminate/{cache,collections,console,contracts,database,http,routing,session,support} ^13.0`, `psr/clock ^1.0`, `psr/log ^3.0`, `nesbot/carbon ^3.8.4` |

`illuminate/testing` in the core is for `ProtocolConformance`'s `TestResponse` (shipped test support). Foundation's `TestCase` stays a docblock `@mixin` there, which the checker doesn't read.

**The check has to run on a `--no-dev` install.** With `require-dev`, Testbench brings `laravel/framework`, which `replace`s every `illuminate/*`, and the checker can't see through `replace` (it would report all of them). `bin/ci/lint` copies `packages/` (tracked and untracked files, not ignored ones, so no `vendor/`) to a temp folder, runs `composer update --no-dev` in each package there (through `bin/ci/with-siblings`, which supplies the siblings and gives every package the version `dev-main`, so `self.version` resolves on a detached checkout too), and checks that copy. Tests keep their `laravel/framework` through Testbench, so `bin/ci/package-tests` (and `--with laravel/framework:^13.32` on 8.6) don't change.

## 8. The architecture test

One new test (plus a fixture test) in each package's existing `ArchitectureTest`, on the same tokenizer (`referencesIn()`: names read as the namespace they open, group uses, strings, names in view markup). It scans `config`, `database`, `resources`, `src` (no `routes`).

| Fails on | Detected as |
|---|---|
| A Foundation helper | a call (`T_STRING` or `\name`, then `(`, not after `->`, `?->`, `::`, `function`, `new`, `const`) to a function Foundation's `helpers.php` defines (read at test time from the file next to `ReflectionClass(Application::class)`, so new helpers count; the fixture fails if the list comes back empty), a `use function` of one, or `Illuminate\Support\{defer,now}` |
| A facade | a name under `Illuminate\Support\Facades\` (imports, group uses resolved as prefix + member, whole-namespace imports and their aliases, strings), a real-time `Facades\…` name, or a global alias written `\DB`, `\Route`… (the keys of `Facade::defaultAliases()` that point into `Illuminate\Support\Facades\`, so `\Str` and `\Arr` pass) |
| Service location | `app()`/`resolve()` (helpers above); `Illuminate\Container\Container`, `Illuminate\Contracts\Container\`, `Psr\Container\` or `Illuminate\Contracts\Foundation\Application` named outside a `*ServiceProvider.php`; `$this->app` outside a `*ServiceProvider.php` |
| Laravel itself | any `Illuminate\Foundation\` name (the checker would need `laravel/framework`) |
| Time without the clock | calls to `time`, `microtime`, `hrtime`, `date_create`, `date_create_immutable`, `date`, `gmdate`, `mktime`, `gmmktime`, `strtotime`, `gettimeofday`, `getdate`, `localtime`, `idate`; `Carbon\Carbon`, `Carbon\CarbonImmutable`, `Illuminate\Support\Carbon` `::now/today/tomorrow/yesterday`, and their `::parse/make/create` with no argument or `'now'`; `new DateTime()`, `new DateTimeImmutable()` and `new` of those Carbon classes with no argument or `'now'`; `Carbon\Factory` and `Carbon\FactoryImmutable` outside a `*ServiceProvider.php` (the rows after `date` since the review). A method on a date that reads Carbon's now (`->isPast()`) has no name a token scan can tell from any other method |
| A view helper | a `.blade.php` file is compiled first (`(new BladeCompiler(new Filesystem, sys_get_temp_dir()))->compileString()`) and the result scanned with the rows above, so `{{ route('x') }}` and every directive that compiles to a helper or facade (`@csrf` → `csrf_field()`, `@auth`, `@can`, `@env`, `@lang`, `@session`, `@vite`…) fail without a list of directives, while `{{ }}` (`e()`) passes. Lines are the compiled file's, a few off the source where `@extends` and `@section` move (checked on `logout.blade.php`: `@csrf` 14 compiles to line 12) |
| Spot 2 outside its place | `Lanyard::table(` outside `src/Models/`, `src/Access/Models/`, `database/migrations/`, `src/Lanyard.php`; `Lanyard::useTablePrefix(` outside `LanyardServiceProvider.php` |

Since keyring's step (section 13) a facade is any `Facade` subclass, and a static `dispatch…()` or `broadcast()` through Foundation's `Dispatchable` is service location; the core's copy has both since the review, and every copy checks a global alias before the subclass rule (section 15). Allow-list (a constant, each entry with its reason, asserted to be used so it can't go stale): `database/migrations/*` → `Illuminate\Support\Facades\Schema` (connect: and `Illuminate\Support\Facades\Config`, section 22); `src/OAuth/AuthCodes.php` → `time()` (section 12); `src/Testing/ProtocolConformance.php` → facades and `$this->app` (`HttpsRequirement`'s `Application` entry went with the review). Fixture `tests/Fixtures/Architecture/di.php.txt` (connect: `tests/Fixtures/di.php.txt`): one line each of `config()`, `\now()`, `use function Illuminate\Support\defer`, a facade import, `use Illuminate\Support\{Facades\DB}`, `use Illuminate\Support\Facades as F;` then `F\Cache::get()`, `Facades\Lanyard\Secrets::x()`, `\DB::table()`, `resolve()`, `Container::getInstance()`, `$this->app`, an `Illuminate\Foundation\` name, `'Illuminate\Support\Facades\Event'` in a string, `time()` and `new DateTimeImmutable()`, asserted as an exact `file:line name` list; a view fixture `di.blade.php.txt` with `{{ route('x') }}`, `@csrf` and a plain `{{ $name }}` (only the first two reported); a migration fixture under a `database/migrations/` path with `Schema` not reported. Then the plant check: each of the 16 kinds planted in a real file, each caught.

## 9. Order of work

1. `connect` (standalone): `Providers`, `OidcClients`, routes, spot 2b, clock + `ClockTest`, the renderable, arch test, requirements, `bin/ci/lint` on the `--no-dev` copy.
2. Core, the services of section 6 and their test call sites; `Tables`, spot 2, clock + `ClockTest`. The same commit moves every caller of an API it changes, in the other packages (`Invitations`' `Secrets`, directory's `BearerToken::of`) and the starter's tests, so nothing goes red.
3. Core, the rest of section 10 (controllers, middleware, job, commands, provider, routes, views, `src/Testing`); arch test; requirements; open point 3 with `loginHintFor()`.
4. `directory`, 5. `keyring`; then the starter's `LanyardClockTest` and the READMEs.

Each step: Pint, PHPStan level 7, composer-require-checker, `bin/ci/package-tests <package> sqlite` and `--prefer-lowest` on 8.5 and 8.6, `bin/ci/all`, and the Valet suite when a route, view or response changed.

## 10. Inventory

Lines before the refactor. "→" is the target in section 2's short names.

### lanyard (core)

| File | Found (line) | → |
|---|---|---|
| `config/lanyard.php` | `env()` 7, 15, 19, 69, 98, 99 | stays |
| `database/migrations/…_create_lanyard_tables.php` | `Schema` 21–187 · `DB` 139, 181, 197, 203 · `Lanyard::table` 21–203 | spot 3; `DB` → `Schema::getConnection()`; spot 2 |
| `resources/views/layout.blade.php` | `config()` 6 | `$appName` |
| `resources/views/error.blade.php` | `url()` 8 · `config()` 8 | `$homeUrl`, `$appName` |
| `resources/views/logout.blade.php` | `config()` 9 · `route()` 13 · `@csrf` 14 · `url()` 19 | `$appName`, `$confirmUrl`, `$csrfToken`, `$homeUrl` |
| `routes/lanyard.php` | `Route` 19–46 · `config()` 18, 21, 22 · `to_route()` 31, 32 | section 5 |
| `src/Lanyard.php` | `config()` 10 | spot 2 |
| `src/LanyardServiceProvider.php` | `config()` 67, 70, 101, 106, 114, 115, 117, 124 · `ForgetDeletedUsers::attachTo` 118 | Config via `$this->app`; Clock and `Tables` bindings; routes; spot 2 setter; listener through Events |
| `src/Authorization/AuthenticationRequest.php` | `route()` 138 · `AuthorizationResponse::fail` 51–111, 196 · `Subjects` 169, 173 | `loginHintFor(Request, Urls)`; `read()` → `AuthenticationRequests` |
| `src/Authorization/AuthorizationResponse.php` | `redirect()` 44 · `Tokens::issuer` 42 | Redirector, Tokens |
| `src/Authorization/SilentRequests.php` | `AuthorizationResponse::error` 28 | `AuthorizationResponse` |
| `src/Clients/ClientRegistration.php` | `app()` 67 · `config()` 69 · `Validator` 75 | `ClientRegistrations` |
| `src/Clients/Clients.php` | `DB` 39 · `now()` 66, 88 · `Hash` 79, 86 · `Lanyard::table` 39 | Db, Clock, Hasher, Tables |
| `src/Console/ClientCommand.php` | `new ClientRegistration` 32 | `handle(ClientRegistrations)` |
| `src/Console/DeliveriesCommand.php` | `LogoutDeliveries` 22, 50 | `handle(LogoutDeliveries)` |
| `src/Console/PruneCommand.php` | `now()` 19 · `AuthCodeRepository::forgetExpiredContexts` 23 | `handle(Clock, AuthCodes)` |
| `src/Console/PurgeCommand.php` | `now()` 29 | `handle(Clock)` |
| `src/Console/SweepCommand.php` | `LogoutDeliveries` 17 | `handle(LogoutDeliveries)` |
| `src/Http/BearerToken.php` | `now()` 60 · `Lanyard::table` 61 · `OpaqueAccessToken::idFrom` 55 · `BearerChallenge` 47 | service: Clock, Tables, `OpaqueAccessToken`, `BearerChallenge` |
| `src/Http/Controllers/AuthorizeController.php` | `response()` 70 · `app()` 73, 74, 93, 115, 123 · `Auth` 77 · `config()` 77, 88 · `now()` 151, 159 · statics 76, 84, 94, 107 | Responses, `Clients`, `Assurance`, `People`, `HostSessions`, `IdpSessions`, Auth, Config, Clock, `AuthenticationRequests`, `SilentRequests`, `AuthorizationResponse` |
| `src/Http/Controllers/DiscoveryController.php` | `route()` 21 · `response()` 23 · `Tokens::issuer` 20, 24 | Urls, Responses, Tokens |
| `src/Http/Controllers/EndSessionController.php` | `Auth` 34, 99 · `config()` 34, 37, 99, 120 · `response()` 37, 120 · `redirect()` 103 · `Subjects::matches` 109 | Auth, Config, Responses, Redirector, Subjects; view data |
| `src/Http/Controllers/JwksController.php` | `response()` 14 | Responses |
| `src/Http/Controllers/UserinfoController.php` | `response()` 35 · `BearerToken::of` 25 · `BearerChallenge` 30 · `Subjects::of` 36 | Responses, `BearerToken`, `BearerChallenge`, Subjects |
| `src/Http/Middleware/AnswerSilentRequests.php` | `Auth` 45 · `config()` 45 · `SilentRequests::refuse` 46 | Auth, Config, `SilentRequests` |
| `src/Http/Middleware/RefuseCookielessCrossSiteRequests.php` | `config()` 31 · `abort_if()` 33 | Config, `HttpException(403)` |
| `src/Http/Middleware/ThrottleTokenRequests.php` | `RateLimiter` 28, 36, 43, 47, 67 · `config()` 28, 43 · `response()` 69 | Limiter, Config, Responses |
| `src/Http/Middleware/ThrottleUserinfoRequests.php` | `config()` 30, 32, 33 · `RateLimiter` 37, 43, 51 · `BearerToken::of` 27 · `BearerChallenge` 53 | Limiter, Config, `BearerToken`, `BearerChallenge` |
| `src/Http/Middleware/ValidateToken.php` | `BearerToken::of` 29 · `BearerChallenge` 32, 36 | `BearerToken`, `BearerChallenge` |
| `src/Http/Responses/BearerChallenge.php` | `response()` 44, 64 · `Tokens::issuer` 44 | service: Responses, Tokens |
| `src/Models/Client.php` | `Hash` 66, 72 | `acceptsSecret(Hasher, …)` |
| `src/Models/SigningKey.php` | `Secrets` 55, 65, 77 | `Secrets` parameter |
| `src/Models/{AccessToken,AuthCode,Client,RefreshToken,SigningKey}.php` | `Lanyard::table` in `getTable()` | spot 2 |
| `src/OAuth/AuthCodeGrant.php` | `Secrets` 39, 46 | Secrets from `Servers` |
| `src/OAuth/IdTokenResponse.php` | `Event` 50 · `DB` 69 · `now()` 70 · `Lanyard::table` 69 · `AuthCodeRepository::context` 44 · `Subjects::of` 67 | Events, Db, Clock, Tables, `AuthCodes`, Subjects, from `Servers` |
| `src/OAuth/OpaqueAccessToken.php` | `Secrets` 29, 41 | service: Secrets |
| `src/OAuth/Repositories/AccessTokenRepository.php` | `AuthCodeRepository` 51, 55 | `AuthCodes` from `Servers` |
| `src/OAuth/Repositories/AuthCodeRepository.php` | `time()` 111 · `now()` 156 | `AuthCodes` (Clock) |
| `src/OAuth/Repositories/ClientRepository.php` | `->acceptsSecret` 35 | Hasher from `Servers` |
| `src/OAuth/Servers.php` | `$container->make()` 45, 50, 51, 55, 56, 58, 59 | constructor injection of each, plus what the league classes now take |
| `src/People/UserProviderPeople.php` | `config()` 60, 61 | Config |
| `src/Security/HttpsUrl.php` | `app()` 23 | `HttpsRequirement` (App); `bool $required` |
| `src/Security/PublicUrl.php` | `app()` 24 · `HttpsUrl::required` 19 | `HostResolver`, `bool $required` |
| `src/Security/PublicConnection.php` | `HttpsUrl::required` 22 | `bool $required` |
| `src/Security/Secrets.php` | `config()` 89 | service: Config |
| `src/SecurityEvents/LogoutDeliveries.php` | `now()` 70, 87, 140, 159, 172 · `Event` 91 · `DB` 109, 179 · `rescue()` 190 · `Bus` 190 · `config()` 191, 192 · `Lanyard::table` 105–107, 179 · `ThrottlePerClient::holdsBack` 168 | service: Clock, Events, Db, Handler, Bus, Config, Tables, Limiter |
| `src/SecurityEvents/SecurityEvents.php` | `DB` 42, 52, 53, 67, 70, 77, 89, 99 · `now()` 113, 123 · `Lanyard::table` 42–102 · `LogoutDeliveries::send` 89 | Db, Clock, Tables, `LogoutDeliveries` |
| `src/SecurityEvents/SendLogoutToken.php` | `now()` 64, 174 · `Event` 111 · `Http` 179 · `config()` 180 · `LogoutDeliveries` 70, 90, 110, 126, 128, 195, 202 | `retryUntil` property; `middleware()` class-string; `handle(Tokens, LogoutDeliveries, Clock, Events, Http, Config, HttpsRequirement)` |
| `src/SecurityEvents/ThrottlePerClient.php` | `app()` 49 | `holdsBack(Limiter, …)` |
| `src/Sessions/IdpSessions.php` | `DB` 44–231 (14) · `now()` 49–235 (9) · `report()` 222 · `Lanyard::table` (14) · `Secrets` 47, 73, 117, 220 · `LogoutDeliveries::send` 204 | Db, Clock, Handler, Tables, Secrets, `LogoutDeliveries` |
| `src/Signing/SigningKeys.php` | `DB` 61, 88 · `now()` 65, 71 · `config()` 104 · `SigningKey::generate` 66, 67, 96 · `->encryptAgain` 74 | Db, Clock, Config, Secrets |
| `src/Signing/Tokens.php` | `config()` 35, 53, 81 · `now()` 53, 81, 134 · `HttpsUrl::required` 37 · `->privateKey` 154 | Config, Clock, `HttpsRequirement`, Secrets |
| `src/Subjects/ForgetDeletedUsers.php` | `Event` 23 | listener with Subjects |
| `src/Subjects/Subjects.php` | `DB` 28, 35, 43, 51–53 · `now()` 31, 32 · `Lanyard::table` | service: Db, Clock, Tables |
| `src/Testing/FakeHost.php` | `Auth` 57, 98 · `config()` 57, 98 · `session()` 58, 99, 118, 140 · `app()` 61, 120, 129 · `now()` 74, 94, 107 · `redirect()` 80, 82 | Auth, Config, Clock, Redirector, `Closure(): IdpSessions`; session from the request |
| `src/Testing/ProtocolConformance.php` | `app()` 78, 420, 425 · `now()` 100, 152 · `route()` 111–406 (12) · `session()` 183 · `config()` 217, 314 · `Http` 80, 81, 321 · `Artisan` 249 · `use Illuminate\Foundation\Testing\TestCase` 6 | test trait: helpers → `$this->app->make()`; facades stay; the `use` goes, `@mixin` keeps the FQN |

### keyring

| File | Found (line) | → |
|---|---|---|
| `src/KeyringAssurance.php` | `response()` 80 · `app()` 83, 93 | Responses; inject Keyring's `RequireAssurance`, `RequireFreshVerification` |
| `src/KeyringServiceProvider.php` | `Event` 51 · `config()` 53 | Events and Config via `$this->app` |
| `src/NotifyingSessionRegistry.php` | `now()` 95 · `app()` 119 | Clock, `Closure(): IdpSessions` |
| `src/Responses/RemembersWhereTheyWereGoing.php` | `config()` 20 | Config (the responses are built by the container) |
| `src/Responses/SignedOutResponse.php` | `redirect()` 22 | Redirector |

### directory

| File | Found (line) | → |
|---|---|---|
| `config/lanyard-directory.php` | none | |
| `routes/directory.php` | `Route` 16, 17, 21, 28 · `config()` 11, 12, 13, 29 | section 5 |
| `src/DirectoryServiceProvider.php` | `RateLimiter` 43, 44 · `config()` 50 · `BearerToken::of` 51 | Limiter via `callAfterResolving`; Config; `BearerToken` |
| `src/Http/InvitationController.php` | `config()` 27, 41 · `redirect()` 30, 38, 41 · `Invitations::accept` 33 | Config, Redirector, `Invitations` |
| `src/Http/InvitesController.php` | `abort()` 30 · `Validator` 32 · `RateLimiter` 47 · `config()` 49 · `defer()` 52 · `Bus` 52 · `Event` 57 · `response()` 59 · `BearerToken::of` 30 | `HttpException(401)`, Validation, Limiter, Config, Deferred, Bus, Events, Responses, `BearerToken` |
| `src/Http/UsersController.php` | `abort()` 34 · `Validator` 36 · `config()` 37 · `DB` 48 · `Lanyard::table` 48 · `Event` 61 · `response()` 63 · `BearerToken::of` 34 | `HttpException(401)`, Validation, Config, Db, Tables, Events, Responses, `BearerToken` |
| `src/Invitations.php` | `URL` 28 · `now()` 28, 58 · `Secrets` 30, 50 | service: Urls, Clock, Secrets |
| `src/Jobs/SendDirectoryInvite.php` | `Notification` 52, 61 · `Invitations::link` 51 | `handle(Notifications, Invitations)` |

### connect

| File | Found (line) | → |
|---|---|---|
| `config/lanyard-connect.php` | `env()` 17, 21, 22, 23, 29 | stays |
| `database/migrations/…_create_sso_tables.php` | `Schema` 15, 31, 44, 45 · `config()` 15, 31, 44, 45 | spot 3; spot 2b |
| `routes/connect.php` | `Route` 12–32 · `config()` 10, 12 · `Provider::names` 15, 34 · `PreventRequestForgery` 3 | section 5; open point 1 |
| `src/ConnectServiceProvider.php` | `config()` 34, 35, 43 · `Illuminate\Foundation\Http\Kernel` 8 · `OidcClient::for` 27 | Config via `$this->app`; contract Kernel + `method_exists`; `OidcClients`; Clock binding; spot 2b setter; the renderable |
| `src/Directory.php` | `Cache` 44, 68, 79 · `Crypt` 47, 68 · `config()` 82 · `now()` 84 | Cache, Crypt, Config, Clock |
| `src/Http/Controllers/BackchannelLogoutController.php` | `Log` 32 · `response()` 63 · `OidcClient::for` 24 | Log, Responses, `OidcClients` |
| `src/Http/Controllers/SignInController.php` | `redirect()` 24, 35, 52, 76, 97, 101, 104, 128 · `route()` 25 · `Log` 41, 61 · `Auth` 70, 90 · `url()` 144, 154 · `config()` 144 · `OidcClient::for` 24, 38, 86 · `takeFlow` 32 · `Provider::defaultName` 138 | Redirector, Urls, Log, Auth, Config, `OidcClients`, `Providers`; session from the request |
| `src/Http/Middleware/EnsureSsoSessionIsLive.php` | `Auth` 30, 31 | Auth |
| `src/Http/Middleware/RequireRecentVerification.php` | `config()` 20 · `now()` 23 · `redirect()` 24 · `route()` 25 · `OidcClient::for` 24 | Config, Clock, Redirector, Urls, `OidcClients` |
| `src/OidcClient.php` | `Cache` 67–558 (12) · `now()` 102, 112, 148, 267, 335, 431, 472 · `session()` 115, 146, 154 · `Log` 220, 578 · `Http` 593 · `Provider::named` 51 | built by `OidcClients` with Cache, Clock, Log, Http; session passed in |
| `src/Provider.php` | `config()` 47, 87, 93 | `Providers` |
| `src/ProviderUnavailable.php` | `response()` 23 (in `render()`) | the provider's renderable |
| `src/ShadowUsers.php` | `DB` 49, 89 · `now()` 56, 57 · `config()` 89, 94, 106, 107 · `Provider::names` 96 | Db, Clock, Config, `Providers` |
| `src/SsoSessions.php` | `now()` 46, 47, 87, 116 · `config()` 116, 144, 151, 167 · `DB` 144, 167 · `app('session')` 151 · `Provider::defaultName` 159 | Clock, Config, Db, `SessionManager`, `Providers` |

## 11. Open points

1. **connect's `->withoutMiddleware(PreventRequestForgery::class)`** names a Foundation class. The back-channel route is registered outside every middleware group, and Laravel puts its CSRF middleware in `web` only, so the exclusion does nothing unless a host adds CSRF globally. Recommended: drop it, with a test that the route gathers no `web` middleware. Conservative alternative: whitelist that one symbol in `bin/ci/composer-require-checker.json` and allow-list it in connect's arch test.
2. **Spot 2b**, connect's table-name holder: the same kind of boot-time static as spot 2, needed because its migration reads config. Recommended: take it. **Decided otherwise**: the migration uses the `Config` facade, and spot 2b is gone (section 22).
3. **One line of the starter's `app/`** changes with the core's API: `app/Providers/KeyringServiceProvider.php:155` (in lanyardphp/server), `AuthenticationRequest::loginHintFor(request())` gains `app(UrlGenerator::class)`. Nothing else in either app's `app/` uses a changed API (`DashboardController`'s `Lanyard::table()` stays).

## 12. What the core's step changed in this plan

Steps 2 and 3 were done together for the core (one commit). Where the plan above didn't hold, this is what was done instead, and why.

| Plan | Done | Why |
|---|---|---|
| `AuthCodes::wasIssuedFor()` on the Clock (`time()` 111) | `time()` stays, allow-listed in the architecture test | League sets a code's expiry and checks it on the system's clock (`new DateTimeImmutable()`, `time()`). On Laravel's clock, a test that travels 20 minutes and then signs in (`ClientCircuitBreakerTest`) had every fresh code refused. The comment there already said so. |
| `BearerChallenge::*` a service with Responses | `unauthenticated()` an instance method with Tokens (its realm is the issuer); `insufficientScope()`, `invalidRequest()` stay static and build `new JsonResponse` / `new Response`, which is what `ResponseFactory::json()` / `make()` do | `BearerToken::sent()` stays static and answers a token sent twice with `invalidRequest()`; with both as services, BearerToken and BearerChallenge would need each other |
| `AuthorizationResponse::code()` stays static (section 1's list) | an instance method like `error()` and `fail()` | it puts `iss` in, from `Tokens::issuer()` |
| `@mixin` keeps the FQN in `ProtocolConformance` | no `@mixin`; the docblock names `Illuminate\Foundation\Testing\TestCase` in prose | Pint's `fully_qualified_strict_types` imports a docblock FQN, and the import is what composer-require-checker reads. PHPStan reads the trait in its test classes, which have the methods |
| The HTTP kernel's group method after `method_exists()` | called as before, on the kernel the container gives | Larastan resolves `HttpKernel` to the container's (Foundation's) kernel, so PHPStan calls the check always true; composer-require-checker reads names, not method calls, and every Laravel app's kernel has the method |
| `retryUntil` a property set at dispatch | an optional constructor argument, a plain `DateTimeImmutable` given by `LogoutDeliveries` (three hours from dispatch, on the Clock) | the same moment as before (the queue read `retryUntil()` when it pushed the job), readonly; a job dispatched by hand, as two delivery tests do, has no expiry and the worker's tries, which neither test reaches. Not a Carbon date: one made under a test-now closure (the starter's test clock) can't be serialized, which `bin/ci/e2e` and the back-channel conformance plan caught; `LogoutDeliveryTest::test_it_is_queued_and_delivered_on_a_clock_running_ahead` now does |
| `middleware()` returns a class-string | `[ThrottlePerClient::class]`; the container builds it with `LogoutDeliveries` and the Clock, and it reads the delivery through the job (`delivery()`, the first reading, which `handle()` then takes its attempt from) and its wait through `waitAfter()` | the breaker needs the delivery's client, which only the row knows |
| `FakeHost` gets the `Closure(): IdpSessions` from its provider | the same, contextual on `Closure`; optional (null: a clear exception if used), and its sign-ins outside a request use the `SessionManager`'s store | keyring's `AdapterTest` builds a `FakeHost` without `FakeHostServiceProvider`; `signIn()` and the others are called by tests before any request |
| `AuthenticationRequest::isFor()` reads Subjects | the value object is built with `Subjects`, so `isFor($user, $client, $people)` keeps its signature | the controller calls it as before |
| Spot 2, the only static | `OctaneStateTest::test_no_class_keeps_state_in_a_static_property` now expects exactly `Lanyard\Lanyard::$tablePrefix` | that test asserted no static property in `src/` at all; it still fails on any other one |
| `HttpsRequirement` holds the `Application` | as `$application` | the architecture test's `$this->app` rule reads the name |
| Section 4: `ClockTest` proves the host binding | `HostClockTest`: a provider registered before Lanyard's binds the host's clock | Testbench's `defineEnvironment()` and `#[DefineEnvironment]` run after the providers register, so a binding there would win over `singleton()` too and prove nothing; checked by switching `singletonIf` to `singleton` (fails) |
| Section 7: lanyard's list | adds `illuminate/session` (`FakeHost`'s `SessionManager`) | composer-require-checker |
| Section 7: the check on a `--no-dev` install | `bin/ci/lint` takes `require-dev` out of each copy (`composer config --unset require-dev`) and then installs `--no-dev` | `--no-dev` alone still resolves Testbench, so `laravel/framework` is installed and replaces every `illuminate/*` |
| Section 9: the starter's `LanyardClockTest` at the end | added with the core | it is the core's clock it proves |
| Section 8's fixtures | `di.php.txt`, `di.blade.php.txt`, and `di-migration.php.txt` read as a migration (`as` a `database/migrations/` path) | one folder for the core's architecture fixtures |


## 13. What keyring's step changed in this plan

Step 5 (`lanyard/keyring`). Where the plan above didn't hold, this is what was done instead, and why.

| Plan | Done | Why |
|---|---|---|
| Section 10's keyring inventory, 9 lookups | 12: also `Keyring\Facades\Keyring` in `KeyringPeople` and the provider, and `LoggedOut::dispatch()` in `KeyringSessions`; `KeyringManager` and the events `Dispatcher` are injected for them | A facade outside `Illuminate\Support\Facades\`, and Foundation's `Dispatchable` (its `dispatch()` calls `event()`): the token scan looked for neither, and composer-require-checker sees only Keyring's names |
| Section 8: facades as names under `Illuminate\Support\Facades\` | keyring's `ArchitectureTest` also fails on any subclass of `Facade` (Keyring's own) and on a static `dispatch…()` or `broadcast()` of a class that uses Foundation's event or bus `Dispatchable` | the two kinds above; the core's test could take both rules too |
| Section 8: scans `config`, `database`, `resources`, `src`; an allow-list; view and migration fixtures | `config` and `src`; no allow-list; one fixture (`di.php.txt`, 22 lookups as an exact list) | the adapter has no views, migrations or routes, and nothing to allow: an empty allow-list's "still used" test would assert nothing |
| Section 7: `illuminate/{collections,contracts,database,http,routing,support} ^13.0`, `psr/clock ^1.0` | `illuminate/{auth,collections,contracts,database,http,routing} ^13.0`, `psr/clock ^1.0`, `symfony/http-foundation ^7.4\|^8.0` | composer-require-checker: `KeyringPeople` hands `AuthManager` to `UserProviderPeople`, and nothing names `illuminate/support`. `symfony/http-foundation` for `KeyringAssurance::stepUp(): ?Response`: checker 4.24.0 doesn't read a nullable type (it names `Response` once the `?` goes), so the package didn't declare it before either |
| Section 7: the check on a copy without `require-dev` | that copy also gets `"replace": {"laravel/framework": "^13.0"}` when the package doesn't require `laravel/framework` itself | `keyring/keyring` requires `laravel/framework`, which replaced the `illuminate/*` packages again: the checker reported all nine `Illuminate\` names it couldn't find. `^13.0`, not `*`: `laravel/prompts` conflicts with old framework versions |
| Section 6: `NotifyingSessionRegistry` gets a `Closure(): IdpSessions` | that and the Clock, both passed by the provider's `extend()` of Keyring's registry | the registry is built there with `new`, around Keyring's own |
| Section 10: the responses get Config ("built by the container") | `RemembersWhereTheyWereGoing` declares the constructor (Config) for the two responses that use it; `SignedOutResponse` takes the `Redirector` after Keyring's `$reason` | Keyring builds a swapped response with `app($contract, $with)`: the `BUILT_WITH` names from what it passes, class-typed parameters from the container |
| Section 4's proof | keyring's `SessionEndTestCase::test_signing_everyone_out_on_a_clock_set_ahead` (both registry drivers): a session signed in on a clock set to 2031 ends when everyone is signed out | it fails with a system clock passed to the registry instead |

## 14. What directory's step changed in this plan

Step 4 (`lanyard/directory`). Where the plan above didn't hold, this is what was done instead, and why.

| Plan | Done | Why |
|---|---|---|
| Section 1: constructor for stateless services, the action for anything per request | the three controllers take everything in the action, next to the `BearerToken`, `Clients`, `People` and `ClaimsResolver` they took there already | one place per controller; and a route keeps its controller for a test's whole app (only Octane flushes it), so the events `Dispatcher` or the `Notifications\Dispatcher` that `Event::fake()` or `Notification::fake()` swap mid-test still reach it |
| Section 6: `Invitations::{link,accept}` a service | that, `final readonly` with the `UrlGenerator`, the Clock and `Secrets` by constructor; `link()`'s expiry is `$clock->now()->add(new DateInterval('P7D'))` | `temporarySignedRoute()` takes any `DateTimeInterface`, so the package needs no Carbon of its own |
| Section 10: `Notification::route()->notify()` → `Notifications::send()` | that for an address; a person whose model has `notify()` is still notified through it | the host's model may route or override its own notifications |
| Section 8: scans `config`, `database`, `resources`, `src`; an allow-list; view and migration fixtures | `config` and `src`; no allow-list; one fixture (`di.php.txt`, 25 lookups as an exact list); keyring's two extra rules (any `Facade` subclass, a static `dispatch…()` through Foundation's `Dispatchable`) | the directory has no views or migrations, and nothing to allow. The `Facade`-subclass rule needs a real class to check: none outside `Illuminate\Support\Facades\` is installed with the directory, so the fixture names `tests/Fixtures/PackageFacade.php`; the `Dispatchable` one names Laravel's `CallQueuedClosure` |
| Section 4's proof | `InvitationsTest::test_an_invitation_made_on_a_clock_running_ahead_opens_and_is_held`: a link made under a test-now closure five years ahead opens (its signature isn't expired) and is held | it fails with a system clock in `link()`; the existing `test_an_opened_invitation_is_no_longer_held_once_its_link_expires` (`travel()`) fails with one in the check on the held invitation |

## 15. What connect's step changed in this plan

Step 1 (`lanyard/connect`), done last. Where the plan above didn't hold, this is what was done instead, and why.

| Plan | Done | Why |
|---|---|---|
| Section 2: `Cache::` → the default cache `Repository` | the cache `Factory`, its `store()` on each call (`OidcClient`, `Directory`) | the relying party's `TeamsTest` switches `cache.default` mid-test, as section 1's Config rule allows; the facade reads the default store per call, while the `cache.store` singleton keeps the store it was first resolved with |
| Section 6: `OidcClient::takeFlow()` an instance method taking the request's session | `OidcClients::takeFlow(Session, $state)`, the controller passing `$request->session()`; `OidcClient::flows(Session)`, which locates nothing, reads the flows for both | a callback's state may belong to any provider, so a client of one provider is the wrong place for it (the default may not even be configured) |
| Section 10: `OidcClient` gets the session passed in | `beginSignIn($redirectUri, $parameters, $intended)` keeps its signature and writes to the `SessionManager`'s store (from `OidcClients`), the one `StartSession` gives the request | the relying party's `HomeController` (its `app/`, out of scope) calls `beginSignIn()` with those three; the same store as the core's `FakeHost` uses outside a request (section 12) |
| Section 1: the action method for anything per request | the controllers take the framework's services (auth factory, config, `Redirector`, `UrlGenerator`, `ResponseFactory`, `Providers`) by constructor, as the core's do; `OidcClients` (with the HTTP client factory), the logger and the services they took already in the action; the middleware by constructor | the core's reason (section 12's table and "Decisions taken"): Octane flushes a route's controller after each request; what a test fakes mid-test (`Http`, `Log`) is resolved per action |
| Section 2: `config()` → Config | `config()->string('lanyard-connect.home', '/')` became `(string) $config->get(…)` | the contract has no `string()`; a home that isn't a string is cast instead of refused |
| Section 2: the exception's `render()` → a renderable | as planned; an app's own `renderable()` for `ProviderUnavailable` now comes first | the handler asks the exception's `render()` before any renderable, and the app's are registered before the package's |
| Section 3, spot 2b | as planned: `Connect::useTables()` at boot, `Connect::table()` in the migration only; it takes `lanyard-connect.tables` as it is (replaced by the `Config` facade: section 22) | a published config without a key fails in the migration, as a null table name did |
| Section 4's proof | `ClockTest` (4) and `HostClockTest` (1, `tests/Fixtures/HostClockServiceProvider.php`), as the core split them (section 12) | `defineEnvironment()` runs after the providers register |
| Section 8: one fixture each in `tests/Fixtures/` | `di.php.txt` (26 lookups as an exact list), `di.blade.php.txt`, `di-migration.php.txt` (`Schema` and `Connect::table()` let through, `DB` and `config()` not), `PackageFacade.php`; keyring's two extra rules; the allow-list is `ALLOWED_LOOKUPS` (the test's `ALLOWED` names the connector's own namespace) | the test's existing constant |
| Section 8: the facade rules | the global-alias rule runs before the `Facade`-subclass rule | connect's `ArchitectureTest` (in `tests/Unit/`) runs after its feature tests, whose apps register Laravel's aliases: `\DB` is then a class alias of the facade, and the subclass rule named it `DB`. The other packages' copies run before any app boots |
| Open point 1 | taken: no `withoutMiddleware(PreventRequestForgery::class)`; `BackchannelLogoutTest::the_route_is_in_no_middleware_group_so_it_gets_no_session_and_no_csrf_check` asserts `gatherRouteMiddleware()` is empty | it fails with the route in `web` |
| Section 7 | exactly the planned list: `illuminate/{cache,collections,console,contracts,database,http,routing,session,support} ^13.0`, `psr/clock ^1.0`, `psr/log ^3.0`, `nesbot/carbon ^3.8.4` | composer-require-checker, each of the 16 declared requirements needed |

## 16. What the review of the four steps changed

A review of the four steps (21 points, two of them twice). Each was checked against the code, and what held was fixed.

| Before | After | Why |
|---|---|---|
| The checks of a client registration only in `ClientRegistrations::make()`; `Clients::register()` stored any `ClientRegistration` | `ClientRegistrations::check()` holds the rules; `make()` builds the value and checks it, and `Clients::register()` checks it again | a registration built by hand (redirect URI with a fragment, a scope not offered, an ID that isn't a UUID, a short secret) was stored; it's refused as before the steps (`ClientsTest`) |
| Providers' closures that run per request resolved through `$this->app` | through the container they're given: `bind()`'s and `extend()`'s argument, the contextual `give()`'s, `callAfterResolving()`'s second argument for the renderable and the directory's limits | under Octane `$this->app` is the app kept since boot, while each request runs in a copy with its own config (tests clone the app: connect's `OidcClient`, keyring's registry, the directory's limit). A limit's or renderable's callback gets no container, so it keeps the one that made the limiter or handler: the request's copy unless the host made it at boot |
| `Servers` with 15 services, 12 only for `IdTokenResponse` (12 too, the grants table among them) | `Servers` 7, `IdTokenResponse` 4 (request, codes, `IdTokens`, events); `IdTokens` builds the ID token (6); `Subjects::grant()` records the grant | the grant is the subject's other row, which `Subjects::forget()` already deletes. `authorization(Request)` keeps its parameter: `OctaneStateTest` passes its own requests, and the test rule keeps that call |
| Controllers: constructor in some, action in others | section 1's rule in all four packages | `AuthorizeController` held `IdpSessions` (and through it the dispatchers) in its constructor, which a fake made mid-test wouldn't reach; `Assurance` stays there for Laravel's parameter skip |
| `Client::acceptsSecret(Hasher, …)` compared on Carbon's now; time rule blind to `date()`, `strtotime()`, `new CarbonImmutable()`, `Carbon::parse('now')`, the factories | `acceptsSecret(Hasher, ClockInterface, …)`, through `Clients::authenticates()`; section 8's wider rule in all four copies | the window is set on the injected clock, which a host may bind (`ClientsTest`, a host clock in 2020) |
| `SendLogoutToken`'s deadline optional | required (`DateTimeImmutable $retryUntil`) | a job built without one had no expiry, so a worker's `--tries` (1 by default) failed it at the breaker's first release |
| `HttpsRequirement` held the `Application` | holds a `Closure(): bool` the provider binds | the allow-list entry goes |
| `AuthenticationRequest` held `Subjects`; `loginHintFor(Request, UrlGenerator)` static on it | `isFor(…, Subjects)`; `AuthenticationRequests::loginHintFor(Request)` | a value object holds no service; the host resolves a service instead of passing a `UrlGenerator` (the starter's one line) |
| Clock arithmetic in Carbon (core, connect), `DateInterval` (directory) | `DateInterval` everywhere | one style; and no Carbon date in a job |

## 17. What keyring 0.3's sessions changed

Keyring 0.3 announces every session that ends (#110) and keeps a session's handle when it moves (#105), so the adapter's registry decorator is gone, and with it two entries above (section 6's `Closure(): IdpSessions` for it, section 13's clock and closure passed by `extend()`).

| Before | After | Why |
|---|---|---|
| `NotifyingSessionRegistry`, built by the provider's `extend()` of Keyring's registry with the Clock and a `Closure(): IdpSessions` from the container it was given | `Listeners\EndIdpSessions` (IdpSessions by constructor), registered by class name with the events `Dispatcher` in the provider, so it's made when each event comes, from the container the dispatcher was made with (corrected by section 21: under Octane that's the boot container, never the request's copy) | no cycle left to break: the listener needs IdpSessions, and nothing it needs is built on it; `EveryoneSignedOut` carries its own time; nothing is kept between events, and what it holds keeps no request state |
| — | `KeyringSessions::handle(userId, keyringHandle)`, static | pure, like the statics section 1 keeps |
| — | the provider sets `keyring.sessions.sweep_every` once at boot when the app's config has none | a default written in the composition root, not a value read and cached; Keyring reads it when the schedule is resolved |

## 18. What keyring 0.3's step-up changed

Keyring 0.3 asks for step-up from a controller (#108, `StepUp::unlessMet()`) and answers it without starting one (#113, `StepUp::meets()`), so the adapter no longer runs Keyring's two middleware by hand.

| Before | After | Why |
|---|---|---|
| `KeyringAssurance` took Keyring's `RequireAssurance` and `RequireFreshVerification` and the `ResponseFactory` (a "passed" response for their `$next`) | Keyring's `StepUp` and the Clock, by constructor | `unlessMet()` and `meets()` take the level and a moment; the Clock turns the requirement's `max_age` into that moment |
| `Assurance::context(Request)` | `Assurance::context(Request, AssuranceRequirement)`, and a new `Assurance::meets(Request, AssuranceRequirement)` | the claims count what was proved within the requirement's `max_age`; a silent request asks `meets()` instead of the core copying the session around `stepUp()` |

## 19. What keyring 0.3's detours changed

Keyring 0.3 carries on after its detours by itself (#109) and asks for a page again as a guest on the routes it's told (#107), so three of the adapter's four response swaps are gone, and with them section 13's constructors for them.

| Before | After | Why |
|---|---|---|
| `SignedOutResponse` took the `Redirector` after Keyring's `$reason` | gone; the provider adds `lanyard.authorize` to `keyring.sessions.continue_as_guest` once at boot | Keyring signs the dead session out and redirects; like `sweep_every` (section 17), a value written in the composition root that Keyring reads per request |
| `RemembersWhereTheyWereGoing` declared the constructor (Config) for `EnrollmentRequiredResponse` and `PasswordChangeRequiredResponse`, which read `lanyard-keyring.continue_routes` | gone, and the config key with them | Keyring keeps the page itself, any page of the app's own |
| — | `Lanyard\Keyring\Detours`, a subclass of Keyring's `Detours` (its `KeyringManager` by Keyring's constructor), bound with `bindIf()` in the provider's register | Keyring gets `Detours` from the container wherever it uses it; the subclass adds no dependency, since `SilentRequests::isSilent()` is pure |

## 20. What keyring 0.3's security log changed

Keyring 0.3 lets a package keep its own entry types off a person's activity list (#112, `security_log.unlisted`), so Lanyard's entries are written as the person's they're about.

| Before | After | Why |
|---|---|---|
| `RecordInSecurityLog` took Keyring's `SecurityLog` | `SecurityLog` and Lanyard's `People`, by constructor (the subscriber is made at boot, each of its listeners when its event comes) | it loads the person an entry is about; neither holds anything a test swaps |
| — | the provider pushes `RecordInSecurityLog::TYPES` onto `keyring.security_log.unlisted` once at boot | a value written in the composition root, like `sweep_every` (section 17); pushed, as Keyring's docs ask of a package, so the app's own entries and other packages' stay |
| `SendLogoutToken::handle()` took the events `Dispatcher` to announce a delivery | `LogoutDeliveries::delivered()` announces it, as `fail()` announces a failure; `LogoutDeliveries` takes `Subjects` by constructor, to name whose session it was | one place for both outcomes and the person they name; `Subjects` is stateless, and `LogoutDeliveries` already held the dispatcher (section 1: it's taken in the action) |
| `InvitesController` | takes the host's `People` by constructor | to name the account an invitation's address belongs to; `People` is one of section 1's constructor services |

## 21. What the review of keyring 0.3 changed

| Before | After | Why |
|---|---|---|
| Section 17 said the listener comes "from the container that dispatches it" | it comes from the container the events `Dispatcher` was made with; under Octane that's the boot container, since Octane gives the dispatcher no new container (`vendor/laravel/octane` has no listener for it) | `AdapterTest` now models Octane (a clone of the app dispatching through the shared dispatcher): a new listener per event, its `IdpSessions` the boot container's. What it touches for `ended()` and `everyoneSignedOut()` (the database manager, which Octane does give each request's copy, the tables, `Secrets`, the pipeline) holds no request state |
| The provider pushed onto `security_log.unlisted` and set `continue_as_guest` in `packageBooted()` | both in one `booted()` callback of the provider's, each value only once, and `continue_as_guest` without entries that aren't non-empty strings | written in the composition root still, after the app's own providers, so an app that sets either list there keeps Lanyard's entries; a cached config already has them |
| `keyring.sessions.sweep_every` defaulted to `1m` whatever the driver | only on the `database` driver, and only while `lanyard-keyring.sweep` (true) says so | the opt-out an auto-registration needs; on the cache driver `keyring:sweep` has nothing to do |
| `InvitesController` dispatched `DirectoryCalled` before answering | a `DeferredCallback` in the request's `DeferredCallbackCollection` (the action parameter it already took), next to the invite's job | the account lookup for the log and the listener's own lookup ran only for account holders, before the `202` |
| `Secrets::REGISTRY_IDS` | `Secrets::SESSION_HANDLES`, the value still `registry-ids` | it holds the host's session handles; the value derives the key, so it stays |

## 22. Spot 2b: facades in migrations

Facades are fine in a migration, which the migrator runs and nothing can inject into, so the connector's second static goes.

| Before | After | Why |
|---|---|---|
| Spot 2b: `Lanyard\Connect\Connect::useTables()` set once in `ConnectServiceProvider::packageBooted()` from `lanyard-connect.tables`, `Connect::table()` read by the migration | `Connect` is gone; the migration reads `Config::string('lanyard-connect.tables.sessions')` and `…identities` when it runs | no static state in the connector; the core keeps exactly one, `Lanyard::$tablePrefix` (spot 2), which its `OctaneStateTest` expects. A published config without the key fails in the migration with Laravel's message naming the key, where a missing name failed there before too |
| Spot 3: `Schema` only | facades, each one a migration uses listed in the architecture test's allow-list with its reason: `Schema` in all of them, `Config` in connect's | `every_allowed_lookup_is_still_there` fails on an entry nothing uses, so the core lists only `Schema`. `DB` stays out: `Schema::getConnection()` does what a migration needs (section 2) |
| Connect's architecture test: `TABLE_NAME_PLACES`, `Connect::table()` only in a migration and `useTables()` only in the provider | gone with the class; the fixture's two lines for it now name the `Config` facade outside a migration (a full name, the global alias `\Config`), and its import line imports `Config`, all three still reported | services inject `Config\Repository` as before (`SsoSessions`, `ShadowUsers`); the facade stays forbidden everywhere but a migration |
| keyring's and the directory's architecture tests | unchanged | neither has migrations or an allow-list (sections 13 and 14) |

## 23. The requirement carries the moment

Keyring's step-up docs count a plain `max_age` from `min(arrival, now - max_age)`, so `AuthorizeController::verifiedSince()` works out the moment once, on the clock it already had, and hands it to the adapter.

| Before | After | Why |
|---|---|---|
| `AssuranceRequirement::$maxAge` (seconds), turned back into a moment by each adapter on its own clock | `AssuranceRequirement::$verifiedSince` (a Unix time, or null) | one clock read for the arrival and the moment, so a second ticking between two reads can't move the moment past a proof made as the request arrived |
| `KeyringAssurance` took Keyring's `StepUp` and the Clock (section 18) | Keyring's `StepUp` only; `lanyard/keyring` no longer requires `psr/clock` | it reads the moment from the requirement; section 7's rule is `psr/clock` in every package that injects it |

## 24. `lanyard/laravel`'s sessions

The plain adapter follows the rules above from its creation. Where it needed a choice the sections above don't make, this is what it does.

| What | Done | Why |
|---|---|---|
| The core's new entry point | `IdpSessions::endedByHash(iterable $hashes)`, and the hash it takes public and static as `IdpSessions::hashOf()` (was the private `key()`, section 6) | the adapter keeps only each handle's SHA-256 and ends other browsers' sessions by it; `hashOf()` is pure, like the statics section 1 keeps, so the adapter stores exactly the hash the core finds IdP sessions by |
| `Listeners\SignIns` (the guard's `Login`, `Logout`, `CurrentDeviceLogout`, `OtherDeviceLogout`, `eloquent.deleted`) | registered by class name with the events `Dispatcher` in the provider, made per event: `LaravelSessions`, `IdpSessions`, the `SessionManager` and Config by constructor | as keyring's `EndIdpSessions` (sections 17 and 21): under Octane the boot container makes it, and nothing it holds keeps request state. A listener gets no request, so the browser's session is the `SessionManager`'s store, the one the guard and the request use (section 1, "Per request", outside a request's own objects) |
| `LaravelSessions` (`HostSessions`) | auth `Factory`, Config, `DatabaseManager`, `Tables`, Clock and `People` by constructor; never `IdpSessions` | `IdpSessions` takes `HostSessions`, so the adapter's sessions can't take it back: the listener, which needs both, holds `IdpSessions` |
| The guard | `LaravelSessions::guard()` asks the auth `Factory` for `lanyard.guard` on each call and requires `Illuminate\Auth\SessionGuard` (`illuminate/auth`), failing with a message that names the key otherwise | its events are what start and end sessions, and `logoutCurrentDevice()` (which `StatefulGuard` lacks) is how the middleware signs a browser out without cycling the person's "remember me" token |
| `TrackHostSession` | appended to `lanyard-laravel.middleware_group` through the HTTP kernel in `callAfterResolving()`, and put before `AuthenticatesRequests` in the kernel's priority, as connect's `EnsureSsoSessionIsLive`; `LaravelSessions` by constructor | middleware is built per request (section 1); before authentication, so a browser signed out there is a guest to `auth` |
| The migration | `Lanyard::table('host_sessions')` (spot 2) and `Schema`, the architecture test's only allow-list entry; services get `Tables` | as the core's migrations (sections 3 and 22) |
| The architecture test | the core's copy, scanning `config`, `database` and `src` (no views, so no Blade reading), with `Laravel\Fortify\` and `Laravel\Passkeys\` forbidden too until their hooks come (section 25 allows each in its hook), and `Lanyard::table()` allowed in migrations only | packages share no test code (copied, not shared) |


## 25. `lanyard/laravel`'s assurance

The adapter's assurance follows the rules above. Where it needed a choice they don't make:

| What | Done | Why |
|---|---|---|
| `LaravelAssurance` (`Assurance`) | `LaravelSessions`, Config, `Redirector` and `Router` (`illuminate/routing`) by constructor; bound with `bindIf` beside `HostSessions` | as `FakeHost` steps up through the `Redirector`; the `Router` answers whether a declared level's route exists (`has()`), so a missing one fails naming its config key instead of `route()`'s 500. Config is read on each call (section 1), so a test sets `lanyard-laravel.levels` after boot |
| `Proofs` (the host's API) | `LaravelSessions`, the `SessionManager`, the Clock, the cache `Repository` and the `LoggerInterface` by constructor; no facade, the host injects it | the host calls it from a controller or a listener, so it takes the browser's session from the `SessionManager` (section 1, "Per request", outside a request's own objects), the store the guard and the request use. A proof held for a sign in later in the request is flashed with `now()`, so the store forgets it when the request's session is saved; a password checked for a sign in in a later request (`passwordChecked()`, Fortify's challenge) is `put()` and pulled at the next sign in. A proof dropped for another provider's user is logged once a day per user class, the cache remembering that it was (`dropped()`; on a store that keeps nothing between requests, `array` under PHP-FPM or `null`, every time); not a singleton, so a test's `Log::spy()` reaches a `Proofs` resolved after it |
| The rules | `Assurance\Level` (an enum: `isMetBy()`, `counted()`), `Assurance\Verification` (a proof and its time), `Proof` and `Category`, all pure | no service: they judge a list. `Proof`'s named constructors and `Verification::categoriesIn()` are pure statics, as section 1 keeps |
| The hooks | `Hooks\FortifyTwoFactor` and `Hooks\PasskeyVerified`, listeners registered by class name for their `EVENT` constant (and `FortifyTwoFactor::passwordChecked` for its `PASSWORD_CHECKED`), made per event, `Proofs` by constructor | as `Listeners\SignIns` (section 24). Each hook alone names its package's classes (`EVENT = …::class` needs no autoload), so nothing loads them when the package isn't there |
| Detecting a peer | `Hooks\OptionalPeers::installed()` wraps `class_exists()`, made from the container at boot, not final | `class_exists()` can't be faked: a test binds a subclass that says "not installed" before the providers boot |
| The architecture test | `Laravel\Fortify\` allowed only in `src/Hooks/FortifyTwoFactor.php`, `Laravel\Passkeys\` only in `src/Hooks/PasskeyVerified.php`, each allowance asserted still used; composer-require-checker whitelists the three event classes, and `composer.json` suggests the two packages | optional peers stay out of `require` (the test still forbids them there), and the checker reads `require` only |

## 26. The directory's sign-in listener

Binding an opened invitation to its invitee follows the rules above. Where it needed a choice they don't make:

| What | Done | Why |
|---|---|---|
| `Listeners\ForgetSomeoneElsesInvitation` (the guard's `Login`) | registered by class name with the events `Dispatcher` in `DirectoryServiceProvider::packageBooted()`, made per event: the directory's `Invitations`, the `SessionManager`, the `UrlGenerator` and Config by constructor; `lanyard/directory` now requires `illuminate/auth` and `illuminate/session` | as `lanyard/laravel`'s `SignIns` (section 24): under Octane the boot container makes it, nothing it holds keeps request state, and the browser's session is the `SessionManager`'s store, the one the guard and the request use |
| Asking and forgetting by the session | `Contracts\Invitations::holdsInvitation()` and `holdsInvitationFor()` take `Request\|Session`, `Invitations::forget(Session)`, and the core's `Continuation::forget()` takes `Request\|Session` | a listener gets no request (section 1, "Per request"); widening keeps every caller that passes the request, the host's registration among them. `Continuation` stays a pure static |

## 27. The governance API

The groups, members and client access the commands change (`Lanyard\Access\`) follow the rules above. Where it needed a choice they don't make:

| What | Done | Why |
|---|---|---|
| `Groups`, `Members`, `Assignments` | not singletons; each takes the events `Dispatcher` by constructor (and `Groups` the validation `Factory`, `Assignments` the `DatabaseManager` and `Access`), so a controller or command takes them in its action or `handle()` (section 1, "Constructor or action"), as it does `IdpSessions` | each dispatches `Events\AccessChanged`, and `Event::fake()` swaps the dispatcher mid-test |
| `Expiries` | the injected `ClockInterface`: a relative expiry ("+1 hour") is read from its `now()` with `modify()`, after moving that moment into the zone the string names (`date_parse()`), since `modify()` takes a string's time of day in the moment's own zone | `CarbonImmutable::parse()` reads Carbon's default clock, which a host's own PSR-20 binding wouldn't move, and a `Carbon\FactoryImmutable` with its own test-now is the provider's alone (the architecture test's `CARBON_FACTORIES`) |
| `Logins` | the host's `People` by constructor (`findByLogin()`) | a person named by login is found as a `login_hint` is |
| `Events\AccessChanged` | `ShouldDispatchAfterCommit`; IDs and strings only | as `TokenIssued`: a change rolled back says nothing, and nothing in it can be a secret or a model |
| The access checks | `Access` by constructor in `AuthorizeController`, `IdTokens` and `UserinfoController`, each asking `mayUse()`; the no-access page gets its data from the controller (`$appName`, `$client`, `$backUrl`, the last built by `AuthorizationResponse::errorUrl()`), and its view name is read as `config->get('lanyard.views.no_access', 'lanyard::no-access')` | `Access` holds the injected clock and nothing per request; a package view uses no helper (section 2), and the default in code is there because a host's published `views` array replaces the package's whole |
| The directory's checks | `Access` by constructor in `lanyard/directory`'s `UsersController` (a lookup's grants narrowed with `whereIn('user_id', peopleWhoMayUse())`) and `InvitesController` (`mayUse()` for an account holder, `isOpenToEveryone()` for an address without one), the invite's asked in the `DeferredCallback` that already looked up the account | only `Lanyard\Access\` decides who may use a client; the decision after the response, per request (under Octane too), is the one place a client can't time it |
| Removal | `Removals` takes the `DatabaseManager`, `Tables`, `Access` and `SecurityEvents` by constructor; `Members`, `Groups` and `Assignments` take it by constructor too, and each change that takes access away calls it inside its own transaction, which locks its clients first (`Client`'s `lockedForUpdate()` scope; `Members` goes through `Groups::withClientsLocked()` for that, so it takes no `DatabaseManager`). It reads the grants in chunks (`chunkById(1000)`) and calls `SecurityEvents::accessRemoved()` once per person who lost access, whose deliveries go after the commit | the third shape of `Access` answers "may use it now" in one place; the change, its events and its owed logout tokens commit together or not at all, and a large group never comes back as one result |
| Expiry | `ExpiredAccess` takes the `DatabaseManager`, `Groups`, `Removals` and the injected `ClockInterface` by constructor, and `lanyard:sweep` takes it in `handle()` with `IdpSessions` and `LogoutDeliveries`; it reads the clock once per run and the due rows with `lazyById()`, and each row's `ended_at` and sign-outs go in one transaction (`NotEnded` is the tappable scope for "the sweep hasn't ended it", next to `Live`) | the sweep's moment comes from the clock a host or the test clock moves, as `Access`'s does; a row is acted on by the run whose conditional update ends it, so two runs or a killed one never sign out twice |
| Access requests | `AccessRequests` takes the `DatabaseManager`, `Access`, `Assignments`, `Expiries`, the host's `People`, the injected `ClockInterface` and the events `Dispatcher` by constructor, not a singleton; an approval assigns the person through `Assignments::assignApproved()`, a decision is one conditional update (`whereKey()->pending()`, a `#[Scope]` on `AccessRequest`, the only model that has the column), and `decided_at` is the injected clock's now. `lanyard:access-requests` takes `AccessRequests` and `Logins` in `handle()` (`--by` is a login, found as the API finds people) and prints what people typed through Symfony's `OutputFormatter::escape()`, which `lanyard/lanyard` now requires (`symfony/console`) rather than relying on `illuminate/console`'s; `--requestable` on `lanyard:client` and `lanyard:client-settings` goes through `AccessRequests::setRequestable()` in `AppliesClientSettings`, and `lanyard:client-settings` takes the `DatabaseManager` now, so a refused `--access` leaves `--requestable` unapplied | the approver is checked through `People::find()`, so the same rule holds on every adapter; a decision read and then written in two statements could let two approvers both decide one request, and the conditional update lets only the first stand; the API refuses control characters in a reason, and the command still escapes what it prints, for a row the host's own code wrote |
| Asking on the page | `AccessRequestController` takes the auth `Factory`, `Repository`, the `RateLimiter` and the `Redirector` by constructor and `AccessRequests` in its action; `AuthorizeController` takes `NoAccessPage` (which takes `AccessRequests`, `Repository`, `ResponseFactory` and `UrlGenerator` by constructor) in its action. The page's form gets its data from `NoAccessPage` (`$requestUrl`, `$csrfToken`, `$parameters`, `$pending`, `$reason`, `$reasonError`, the last two read from the session's flashed input and errors), and the throttle's limit is read as `config->get('lanyard.rate_limits.access_requests_per_person_per_hour', 10)` | `AccessRequests` holds the events dispatcher, so whatever takes it comes through an action (section 1, "Constructor or action"); a package view uses no helper (section 2), so no `@csrf`, `old()` or `$errors` from the `web` group's middleware; the default in code because a host's published `rate_limits` array replaces the package's whole |
| Minimum levels | `AuthorizeController::requirement()` builds the one `AssuranceRequirement` (`new` once, then `atLeast()` for each minimum), reading `lanyard.minimum_acr` through the `Repository` it already takes (null when a published config lacks it: the weakest level), the client's `min_acr` from the model and the person's groups' through `Access::groupMinimums()`; a refusal is logged through the `LoggerInterface` the action takes, as `lanyard/connect`'s controllers take theirs. A level is checked by the `DeclaredLevel` rule, which takes the host's `Assurance` and reads `levels()` only when there is a level to check; `ClientRegistrations` and `Groups` take `Assurance` by constructor for it, and `Clients` the events `Dispatcher` for `client_minimum_set`. `lanyard/lanyard` requires `psr/log` | the logger is what a test swaps mid-test (`Log::spy()`), so it comes through the action (section 1); only `Lanyard\Access\` reads the access tables, groups' minimums included; reading the levels lazily keeps registering a client possible on a host whose levels are misdeclared until a minimum is given |
| Applying a raised minimum now | `RaisedMinimums` takes the `DatabaseManager`, `Tables`, `SecurityEvents` and the injected `ClockInterface` (for `Live`) by constructor; `lanyard:client-settings`, `lanyard:group` and `lanyard:apply-minimum` take it in `handle()`, `lanyard:client-settings` calling it inside its transaction, after the setting changes, and `lanyard:group` once its transaction has committed; `lanyard:apply-minimum` reads `lanyard.minimum_acr` through the config `Repository` and checks it with `DeclaredLevel` through the validation `Factory`, both in `handle()`. Two traits: `AppliesMinimumNow` (`--apply-now`, refused without a level in `--min-acr`) and `ReportsMinimumSignOuts` (the per-client lines and the warning without a back-channel URI), which `lanyard:apply-minimum` uses alone, since it has neither option. It reads the grants in chunks (`chunkById(1000)`), each chunk's clients once, and calls `SecurityEvents::minimumRaised()` per grant. `AccessTokenRepository` takes the `ClockInterface` and the access token's time to live (`Servers` passes both) and stores `expires_at` from the clock's `now()` | the group's live members are read from `group_members`, so the queries sit in `Lanyard\Access\` with the rest; each client's sign-outs commit together under that client's lock, inside `lanyard:client-settings`'s transaction with its setting; a group's minimum commits first, so no client is held locked for the whole command, and the token endpoint refuses a code issued below it meanwhile (`Redemptions`, which takes `Minimums` for that; `Minimums` takes the host's `Assurance` to compare levels, `allMetBy()`, which `Refreshes` asks too); the expiry is stored on the clock the bearer check reads it by |
| Mapped claims | `Lanyard\Claims\MappedClaims` takes the `AuthManager` and the config `Repository` by constructor, as `UserProviderPeople` does, and finds the guard's provider the same way to check a map against its model (`createModel()`, and the table's columns through that model's connection); it reads a claim from the `Authenticatable` the host's `People` found, with `getAttributeValue()` and array keys, never `data_get()`. `UserClaims`, `Clients` and `ClientRegistrations` take it by constructor; `lanyard:client` and `lanyard:client-settings` reach it through `Clients::mapClaims()` (`AppliesClientSettings::applyClaims()`) | `MappedClaims` holds nothing per request, so it's safe under Octane; the core can't ask `People` for the provider (the contract has no such method, and this changes no contract), so it reads `lanyard.guard` as `UserProviderPeople` does: two places, not yet worth a shared class; `data_get()`, which section 2 allows elsewhere, follows relations, which a mapped claim must never do |
| The groups claim | `Lanyard\Access\ClaimGroups` takes the `DatabaseManager`, `Groups`, the events `Dispatcher` and the injected `ClockInterface` (for `Live`) by constructor, not a singleton; `UserClaims` takes it by constructor and asks `claimFor()` only when `groups` is among the claims released; `lanyard:client` and `lanyard:client-settings` take it in `handle()` (`AppliesClientSettings::applyClaimGroups()`, inside each command's transaction). The core's `groups` scope is added with `Scopes::add()` in `callAfterResolving()`, as `lanyard/directory` adds its two | only `Lanyard\Access\` names `client_claim_groups` and the memberships it reads (the architecture test), and "live" is the one `Live` scope the access checks use; a host's published `scopes` array replaces the package's whole, so the scope can't live in `config/lanyard.php` alone |
| The commands (`lanyard:client-settings`, `lanyard:group`, `lanyard:member`, `lanyard:assign`, and `lanyard:client --access`) | each takes `Groups`, `Members`, `Assignments`, `Expiries`, `Access` and `Clients` in `handle()`, and `lanyard:client` the `DatabaseManager` too (its registration and `--access` in one transaction); the lists they print come from read methods in `Lanyard\Access\` (`Groups::all()`, `Members::of()`, `Assignments::of()`), the warning from `Access::anyoneMayUse()`; three traits in `Lanyard\Console\` share the `--access` handling (`AppliesClientSettings`), the refusals' wording (`ReportsRefusals`) and the warning that a client without a back-channel URI can only have tokens revoked (`WarnsWithoutBackChannel`: at registration, and at each removal, for the clients `Groups::clientsOf()` names) | section 1 (a command takes in `handle()` what dispatches events); only `Lanyard\Access\` names the access tables and models (the architecture test), so a command reads them through the API, and the API's rules stay in one place |

## 28. Metadata documents

`Lanyard\Clients\MetadataDocuments` takes the HTTP client `Factory` and the `LoggerInterface` by constructor, and `Clients` takes it by constructor, though controllers hold `Clients` in theirs (section 1 would put both in an action). The fetch sits behind `Clients::find()`, which a dozen call sites share; moving `Clients` into every action is the larger change. `Http::fake()` fakes the container's factory in place (`Factory::fake()` returns itself), so a fake made after the first request still reaches it; `Http::swap()` and `Log::spy()` replace the instance, so a test using them resolves `Clients` afterwards (`MetadataDocumentsTest` does).
