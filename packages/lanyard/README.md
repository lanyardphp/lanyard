# lanyard/lanyard

An OpenID Connect identity provider inside an existing Laravel app. Install it, give it an adapter for the app's sign-in sessions, and the app becomes the IdP for your other apps: authorization code with PKCE (S256), ID tokens, userinfo, RP-initiated and back-channel logout, `prompt=none`, `max_age`, `acr_values` and the `claims` parameter. Opt-in on top: refresh tokens, public clients and revocation (RFC 7009), Shared Signals out and in (an SSF 1.0 transmitter sending CAEP events, and a receiver for registered senders), and tokens for agents at your apps' MCP servers (resource indicators, introspection, consent, client ID metadata documents and a "your agents" list).

It runs on its own OAuth stack (league/oauth2-server, its own tables, keys, routes and bearer-token check), so a host app's own Laravel Passport keeps working next to it: neither takes the other's tokens or clients.

## Install

In 0.x a patch version keeps working with code that uses what [the public API](https://github.com/lanyardphp/lanyard/blob/main/docs/public-api.md) lists, while a minor version may still break it before 1.0.0, and [`UPGRADING.md`](UPGRADING.md) says what each version asks of a host; `composer require` writes the version it installs with a caret (`^0.2.0`), which takes that minor version's patch versions and never the next minor version. The five packages are released together, at the same version. MIT licensed.

```bash
composer require lanyard/lanyard lanyard/laravel               # or lanyard/keyring: the core needs an adapter
echo "LANYARD_SECRETS=1:$(openssl rand -base64 32)" >> .env   # Lanyard's own secret, never APP_KEY
php artisan migrate
php artisan lanyard:keys:rotate                                # the first signing keys
```

Then a group and a client for each app, as [the install docs](https://github.com/lanyardphp/lanyard/blob/main/docs/install.md#embed-lanyard-into-an-existing-app) say.

Requires PHP 8.5 or later (tested on 8.5 and 8.6), Laravel 13.9 or later (13.32 or later on PHP 8.6, as Laravel itself needs there; the package requires the `illuminate/*` components it uses at 13.9, not `laravel/framework`, but at runtime it needs Laravel's own HTTP kernel, whose middleware groups it adds to, as every Laravel app has), libcurl 7.80 or later (for the back-channel connection check below), an adapter for the host's sign-in sessions, `LANYARD_SECRETS`, a queue worker unless the queue is `sync`, and the scheduler (`schedule:run` every minute).

## What the host provides

The core knows nothing about how people sign in. An adapter tells it, through five contracts in `Lanyard\Contracts`:

| Contract | What it answers | Default |
|---|---|---|
| `HostSessions` | the browser's sign-in session, whether a session is still alive, signing out the host's way, and signing a person out of every session they have (`signOutEverywhere()`, for a received signal: below) | none: install an adapter |
| `Assurance` | `acr`, `amr` and `auth_time`; the step-up page for `acr_values`, `max_age` and `prompt=login`, and for `prompt=none` whether the session meets them, asked without readying that page; the supported `acr` values | none: install an adapter |
| `People` | finding people by ID and by login (`login_hint`) | the guard's user provider |
| `SignInGate` | whether the host still lets a person sign in (no for an account it disabled), asked before they may hold an admin role ("Admin roles") | everyone may |
| `ClaimsResolver` | a person's claim values for one client and its granted scopes; only names a scope lists are released, and only while the client is registered for that scope | `email`, `email_verified`, `name`, `updated_at` from the user model |

`Assurance` is asked about an `AssuranceRequirement`: the `acr` to meet and `verifiedSince`, the moment the person must have verified at or after (a Unix time), or null. Lanyard sets that moment from `max_age` and `prompt=login` as Keyring's step-up docs count them, from when the request first arrived for a proof made during it, so it stays put while the person steps up. The `auth_time` an adapter reports is the oldest verification among the methods in its `amr`. When no step-up can meet the requirement here (nothing the account has can confirm it), `stepUp()` throws `Lanyard\Exceptions\CannotStepUp`, and Lanyard sends the client `access_denied`.

For a [Keyring](https://packagist.org/packages/keyring/keyring) app, `lanyard/keyring` is the adapter; for an app on Laravel's own auth, `lanyard/laravel` ([what Keyring adds](../keyring/WHAT-KEYRING-ADDS.md) sets the two side by side, job by job). Otherwise point `lanyard.adapter.sessions` and `lanyard.adapter.assurance` at your own classes ([picking an adapter](https://github.com/lanyardphp/lanyard/blob/main/docs/adapters.md) says what yours has to do, and how to test it). Using Lanyard without either throws `Lanyard\Exceptions\MissingAdapter`, which says what to install or configure.

The adapter reports what happens to its sessions to `Lanyard\Sessions\IdpSessions`: `moved()`, `ended()` and `everyoneSignedOut()`, or `endedByHash()` for an adapter that keeps only each handle's SHA-256 (`IdpSessions::hashOf()`), as `lanyard/laravel` does. Lanyard then revokes that session's tokens and sends each client one back-channel logout token. These are direct calls, never Laravel events: a session handle may be a secret, and a queued listener would write it into the queue.

## Configuration

`config/lanyard.php` works without publishing (`php artisan vendor:publish --tag=lanyard-config` to change it). What a deployment sets is mostly in the environment (the table below); the other keys you're most likely to set:

- `routes.prefix` (`oidc`) and `routes.middleware` (`['web']`). Discovery is always at the issuer's `/.well-known/openid-configuration`.
- `table_prefix` (`lanyard_`). It's fixed once migrated. The provider hands it to `Lanyard\Lanyard::useTablePrefix()` once at boot, for the Eloquent models and the migrations, which nothing can inject; services get `Lanyard\Tables`. That's the package's one static, safe under Octane since config doesn't change between requests.
- `guard` (`web`), `views.logout`, `views.error`, `views.no_access` (the page for someone who may not use the app they're signing in to: answered 403, with the app's name, a link back to it with `access_denied` and, when the app takes requests, the form to ask for access or "Request pending"; `lanyard::no-access` when a published `views` array leaves it out) and `views.consent` (the consent page, below; `lanyard::consent` when left out), `scopes`, `claims`.
- `launcher_path` (`/dashboard`): the host's page that shows a person their apps (below); asking for one there comes back to it.
- `rate_limits`: requests a minute at the token endpoint and userinfo, `access_requests_per_person_per_hour` (10), every attempt to ask for access counting, refused or not, `introspection_per_minute` (600, per client), and for pushed signals `signals_per_address_per_minute` (120, before verification) `signals_per_sender_per_minute` (60, counting only SETs that passed every check and are new), and `metadata_document_fetches_per_address_per_minute` (30: the fetches of a client's metadata document that a request which hasn't authenticated makes Lanyard do, at authorize, logout, `logout/confirm`, token and revocation; past it nothing is fetched, and at authorize and logout the browser gets the error page with 429). The last five are read with those defaults when a published `rate_limits` array leaves them out.
- `previous_secret_max_hours`: the longest a replaced client secret keeps working next to the new one.
- `schedule` and `cross_site_refusal`, both on by default with an opt-out (below).
- `admin.max_activation` (240): the longest, in minutes, someone may activate an admin role for ("Admin roles").
- `admin.standing_roles` (false): a granted admin role is active until it's revoked, with nothing to activate ("Admin roles"); read as false when a published `admin` array leaves it out.
- `interactions.frontend` (null): the path of a frontend of your own that shows the consent, no-access, logout and error pages instead of the views ("Interaction pages on a frontend of your own").

### Environment variables

| Variable | Sets | Unset |
|---|---|---|
| `LANYARD_ISSUER` | `issuer`: the exact value in discovery and in every token's `iss`, and what apps are configured with; https outside local and testing | `APP_URL` |
| `APP_URL` | Laravel's own; the issuer when `LANYARD_ISSUER` is unset | |
| `LANYARD_SECRETS` | `secrets`: `id:base64-secret` pairs, comma-separated, at least 32 random bytes each, the current one first (`openssl rand -base64 32`). They MAC access tokens and encrypt the signing keys; Lanyard never uses `APP_KEY` | required |
| `LANYARD_CA_BUNDLE` | `ca_bundle`: a CA bundle for calls to clients (back-channel logout) served with a private CA | the system's |
| `LANYARD_MINIMUM_ACR` | `minimum_acr`, the provider's minimum level ("Minimum levels") | the weakest level the host declares |
| `LANYARD_AGENTS_PATH` | `agents_path`: the host's page that lists a person's agents; revoking one there comes back to it | `/agents` |
| `LANYARD_RETIRED_KEY_RETENTION_HOURS` | `signing_keys.retired_retention_hours`: how long a retired signing key stays in the JWKS, never less than the longest delivery window plus 24 hours | 168 (a week) |
| `LANYARD_REFRESH_TOKEN_TTL` | `refresh_tokens.ttl`, in seconds ("Refresh tokens and revocation") | 1209600 (14 days) |
| `LANYARD_ADMIN_STANDING_ROLES` | `admin.standing_roles`: admin roles held standing, a grant active until it's revoked ("Admin roles"). Only `true` turns it on: any other value, `off`, `no` and `1` too, leaves roles just in time | `false` |
| `LANYARD_SIGNALS_MAX_AGE` | `signals.max_age`, in seconds: how long after its `iat` a pushed security event token is accepted, and its `jti` kept against replay ("Receiving signals") | 86400 (24 hours) |
| `LANYARD_QUEUE_CONNECTION` | `queue.connection` for back-channel logout and SSF push jobs ("Back-channel logout delivery" before giving them one of their own) | the host's default |
| `LANYARD_QUEUE` | `queue.name` for the same jobs | the host's default |
| `LANYARD_CLIENT_METADATA_DOCUMENTS` | `client_metadata_documents.enabled` ("Agents by metadata document") | `false` |
| `LANYARD_CLIENT_METADATA_DOCUMENT_HOSTS` | `client_metadata_documents.allowed_hosts`: comma-separated, exact hosts | none |
| `LANYARD_CLIENT_METADATA_DOCUMENT_MIN_CACHE` | `client_metadata_documents.min_cache_seconds` | 300 |
| `LANYARD_CLIENT_METADATA_DOCUMENT_MAX_CACHE` | `client_metadata_documents.max_cache_seconds` | 3600 |

## What it adds to the host

- **Routes**, named `lanyard.*`: discovery (also as OAuth metadata at `/.well-known/oauth-authorization-server{issuer path}`, `lanyard.oauth-authorization-server`), `jwks`, `token`, `revoke`, `introspect` and `signals` (server to server, no session), `userinfo`, `authorize` (GET, and POST answered with a 303 to the GET), `logout` (the same), `logout/confirm`, `access-requests` (POST, the no-access page's form and the launcher's: the signed-in person asks for themselves, and the browser goes back to the authorize request, or from the launcher to `launcher_path`), `consent` and `agents/revoke` (POST, the consent page's and the "your agents" page's forms), with `interactions.frontend` set `interactions/{kind}/{handle}` (GET `lanyard.interactions.show` and POST `lanyard.interactions.decide`, "Interaction pages on a frontend of your own"), and the SSF transmitter's `/.well-known/ssf-configuration{issuer path}` (`lanyard.ssf-configuration`) and `ssf/stream`, `ssf/status`, `ssf/verify` and `ssf/poll` (`lanyard.ssf.*`). Every route answers `X-Content-Type-Options: nosniff`. The browser routes also send `Referrer-Policy: same-origin` and none may be framed (no `Cross-Origin-Opener-Policy`, so a popup sign in keeps its opener); these headers come before `routes.middleware`, so an answer the host's middleware makes itself has them too. The token, revocation and introspection endpoints take only a form body (`application/x-www-form-urlencoded` or `multipart/form-data`).
- **Tables**, all named with the prefix: clients and the resources they own, auth codes, access and refresh tokens, consents, IdP sessions and their clients, subjects, grants, signing keys, security events and their deliveries, streams, signal senders and the signals received, the audit log, who may take an admin role, and for access governance groups, their members, client assignments, access requests and the groups each client's groups claim may name. Nothing points at the host's `users` table, and user IDs are kept as strings. Migrations run with the host's `php artisan migrate` (below).
- **Commands**: `lanyard:client` (register a client), `lanyard:client-settings`, `lanyard:group`, `lanyard:member` and `lanyard:assign` (who may use a client), `lanyard:access-requests` (deciding requests to use one), `lanyard:apply-minimum` (sign everyone out now to meet the provider's minimum level; these are under "Access governance" below), `lanyard:keys:rotate` (with `--if-missing`, only the first keys, when there are none yet, so a deploy can run it every time), `lanyard:keys:revoke`, `lanyard:sweep`, `lanyard:prune`, `lanyard:purge --expired`, `lanyard:deliveries`, `lanyard:signal-sender`, `lanyard:admin` and `lanyard:break-glass` (below).
- **Schedule** (unless `lanyard.schedule` is false): the sweep every minute, prune and purge hourly, key rotation monthly (`lanyard:keys:rotate --unless-too-soon`, which leaves the keys alone while the next one has been in the JWKS for less than an hour, as long as relying parties may cache it), each on one server.
- **A cross-site refusal** in front of the host's `web` group (`lanyard.cross_site_refusal`): before the session starts, it refuses (403) the requests from other sites whose new session cookie would replace the browser's and sign it out of the IdP. On the host's pages that is a request by another method than GET (a form posted from another site, which the CSRF check would refuse anyway); images, frames and fetches from other sites still reach them, since a browser never stores a `SameSite=Lax` cookie from those. On Lanyard's own pages it is anything but a top-level GET navigation. A browser without Fetch Metadata is judged by its `Origin`: any request with one from another host is refused. List the host's own cross-site endpoints (a `form_post` callback) under `except`, or turn it off and place `Lanyard\Http\Middleware\RefuseCookielessCrossSiteRequests` yourself.
- **User deletion**: when the guard's Eloquent user is deleted (force deleted, for a model that soft deletes), its subjects and grants go too, and so do its group memberships, the client assignments to it and its access requests. With any other user provider, call `forget($userId)` on `Lanyard\Subjects\Subjects` (from the container) yourself.
- **A clock**: `Psr\Clock\ClockInterface`, bound to Carbon's (`Carbon\FactoryImmutable::getDefaultInstance()`) unless the host binds its own first, so Lanyard reads whatever time Laravel has: `Carbon::setTestNow()`, `travel()` in tests, `Date::use(CarbonImmutable::class)`. Lanyard's services get it injected, as they get everything else from the container: no Foundation helper, facade or `app()` in the package's code.

It never registers a guard, never changes the default guard, never binds league's or Passport's class names, and never writes to `oauth_*` tables.

## Migrations

One migration per table, in `database/migrations`, run from the package by the host's `php artisan migrate`. To change a table, run your own copies instead:

```bash
php artisan vendor:publish --tag=lanyard-migrations   # copies them into database/migrations, under the same names
php artisan vendor:publish --tag=lanyard-config       # then set run_migrations to false
php artisan migrate
```

With `lanyard.run_migrations` false, `migrate` runs none of Lanyard's migrations, only your copies. A copy keeps the name of the migration it replaces, so a database that already ran Lanyard's counts it as run, and a copy published before the switch is turned off takes its migration's place rather than running twice. When a later version adds a migration, publish again: `vendor:publish` adds the new files and leaves your edited copies alone.

Lanyard reads and writes every column its migrations create, so keep each one with its type and whether it may be null; add columns of your own only nullable or with a default, since Lanyard's inserts don't name them. Keep the unique indexes too, which it counts on to stay correct when requests race:

| Table | Unique on | What it keeps true |
|---|---|---|
| `sessions` | `handle_hash` | one IdP session per host session |
| `session_clients` | `idp_session_id`, `client_id` while `security_event_id` is null (an expression index) | one live `sid` per session and client |
| `event_deliveries` | (`session_client_id`, `event_id`, `channel`); (`event_id`, `client_id`, `channel`) on the SSF channels only (an expression index); `jti` | one logout token per session row an event ends, and one SET per event, client and SSF channel |
| `streams` | `client_id` | one stream per client |
| `signal_senders` | `issuer` | one sender per issuer |
| `received_signals` | (`issuer`, `jti_hash`) | a SET carried out once, however often it's sent |
| `client_resources` | `resource` | each resource owned by one client |
| `consents` | (`user_id`, `client_id`, `resource`) | one consent per person, client and resource, which approving again widens |
| `subjects` | (`sector`, `user_id`), (`sector`, `sub`) | one subject per person and sector, and no two people with the same one |
| `grants` | (`user_id`, `client_id`), (`client_id`, `sub`) | one grant per person and client |
| `signing_keys` | `state` while it's `current` or `next` (an expression index) | one current and one next key |
| `groups` | `name` | one group per name |
| `group_members` | (`group_id`, `user_id`) | one membership per person and group, which adding someone again updates |
| `client_assignments` | (`client_id`, `group_id`), (`client_id`, `user_id`) | one assignment per group or person and client, which an approval updates |
| `client_claim_groups` | (`client_id`, `group_id`) | each group named once for a client's groups claim |
| `access_review_items` | (`review_id`, `user_id`) | one item per person and access review |

Keep the foreign keys as well: a client's codes, access and refresh tokens, grants, session rows, deliveries, stream, signal sender, resources, consents, assignments, access requests, claim groups and access reviews go with the client, an IdP session's client rows with the session, a security event's deliveries and the session rows it named with the event, a group's memberships, assignments, claim rows and access reviews with the group, and a review's items with the review. Expression indexes are raw SQL that SQLite, PostgreSQL and MySQL all take; on another database, write your copy's equivalent.

## Back-channel logout delivery

When an IdP session ends (or `Lanyard\SecurityEvents\SecurityEvents::accessRemoved()` takes one person's access to one client away), every client that had tokens in it is owed one logout token. The owing is a row in `event_deliveries`, the outbox SSF's security event tokens use too (below), written in the same transaction as the end, and sent by a queued job per client once it commits:

- **Any 2xx** delivers it. **A network error, a 5xx, a 408 or a 429** is tried again after 10 seconds, a minute, 5 minutes and 15 minutes, five attempts in all, every one with the same `jti`. When the answer's `Retry-After` (seconds, or an HTTP date) asks for a longer wait, the next attempt waits that long instead, but never more than 15 minutes, so no client can park a delivery for days. **Anything else** fails it at once: a redirect, any other 4xx, or (outside local and testing) a back-channel URI that has come to resolve to a private address.
- **A client that keeps failing is held back**: after ten failed attempts within five minutes (408s and 429s count, so a client asking to slow down is slowed down), its other deliveries wait out those five minutes without spending an attempt, so a dead app doesn't tie up the workers. An answer from it closes the breaker again; other clients are never held back.
- **The sweep** (`lanyard:sweep`, every minute) sends again a delivery the queue lost, which also makes delivery work, more slowly, under the `sync` queue.
- **Failed deliveries are kept** until `lanyard:prune` deletes their security event (`--hours`, a week after it). `lanyard:deliveries` lists them, failed SETs included (`--client=` and IDs narrow it), and `--retry` sends them again: a logout token with five new attempts, a SET as below.
- **Events** for your audit log: `Lanyard\Events\TokenIssued`, `LogoutDelivered` and `LogoutFailed` (IDs and the error, never a token or a model, so a queued listener puts neither on the queue). Each names the person by `userId`: who the token was issued for (null for client credentials), or whose session the logout token was for (null once a force delete has forgotten them).

A queue of their own (`LANYARD_QUEUE=lanyard`) keeps a slow client from delaying your app's other jobs, but then a worker has to listen to it (`php artisan queue:work --queue=lanyard,default`), or no logout token goes out at all. That's why it isn't the default.

## Clients

```php
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;

$client = app(Clients::class)->register(app(ClientRegistrations::class)->make(
    name: 'Billing',
    redirectUris: ['https://billing.example/callback'],
    backchannelLogoutUri: 'https://billing.example/backchannel-logout',
));
```

New clients get `openid email profile`; client credentials and module scopes (such as [lanyard/directory](../directory)'s `directory.read` and `directory.invite`) are opt-in. Secrets are at least 40 letters, digits, `.`, `_` or `-`. Registering a client again with a new secret and `keepPreviousSecretFor` keeps the old secret working until then, up to `previous_secret_max_hours` (`lanyard:client --keep-previous-secret-for="24 hours"`). Only one previous secret is kept: rotating again while one still works stops it at once, and whenever a secret that still worked stops, the client's client credentials tokens are revoked and a stream it made itself is removed.

A native or browser app that can't keep a secret is registered with `lanyard:client --public` (`ClientRegistration`'s `public`): it gets no secret, always signs people in with PKCE (S256), and can't use client credentials, so it has no directory access and no introspection, and can't be given a stream or a resource. Loopback redirect URIs (`http://127.0.0.1/callback`, `http://[::1]/callback`) match on any port, as RFC 8252 asks; `localhost` matches only exactly. Its token requests are limited per address and client together, never per client alone, since anyone can name a public client. Registering a confidential client again with `--public` drops its secret, and any previous one, at once.

For a console: `Clients::all()` lists every client by name, retired ones too, or only those of one `ClientKind` (`Confidential`, `Public`, `MetadataDocument`, `Retired`; `ClientKind::of($client)` says which one a client is). `rotateSecret($client, $keepPreviousFor, $actorId)` gives a confidential client a new secret and returns it, the only time anyone can read it; the old one keeps working for `$keepPreviousFor` (up to `previous_secret_max_hours`) or stops at once, with the consequences above. `retire($client, $actorId)` is final: the client is revoked (`revoked_at` says when), every code and token that works at it is revoked (people's, its own and agents' tokens for its resources), its resources are given up with the consents agents were given for them ("Resources", below), so a new client may own them, it's owed one logout token for each live IdP session it's in (a `client.retired` security event; the IdP sessions go on), and its stream goes with the SETs still owed on it. Its assignments, grants, the consents people gave it and its audit rows stay. Its ID is never registered again (`register()` refuses it), so a new client takes its place, and a metadata document's client is never fetched again.

Registering a client again by its ID (a seeder, a setup script) changes the access settings it gives (`access`, `requestable`, `minAcr`, `claimMap`, `initiateLoginUri`) through the same calls as the commands, in one transaction: closing it to everyone signs out whoever loses access (below), and each change dispatches its event. One left null keeps what's stored, and a given `claimMap` replaces the client's whole map.

## Access governance

Who may use which client, until when, at what assurance level, and what each client learns about them. It's all in the core, so it works the same on every adapter.

### The model

A client admits everyone (`everyone`) or only the groups and people assigned to it (`assigned`). A new client is `assigned` and admits nobody until a group or a person is assigned to it, or it's opened to everyone. Groups are flat: a group holds people, never other groups. A group's name (1 to 64 lowercase letters, digits, `-` and `_`, never `everyone`, `assigned` or `none`, the words `--access` and `--claim-groups` take) is fixed, since the groups claim sends it; its display name can change.

Someone may use a client when it admits everyone, when they're assigned to it themselves, or when they're a member of a group assigned to it. A membership and an assignment can each have an expiry, and count until that moment. A revoked client admits nobody.

One class answers every access question, `Lanyard\Access\Access`: `mayUse($userId, $client)`, `clientsUsableBy($userId)`, and `peopleWhoMayUse($client)` among those who have signed in to it. Every place that asks goes through it:

- **authorize**, once the identity checks pass and before any step-up: someone who may not use the client gets the no-access page (`views.no_access`, 403, with a link back to the app carrying `access_denied` and, when the app takes requests, the form to ask for it), and a `prompt=none` request gets `access_denied` with `state` and `iss`;
- **the token endpoint**: a code redeemed after its person lost access, or below a minimum that holds them now, gets `invalid_grant`, and the access token it would have given is revoked;
- **userinfo**: a token whose person lost access gets `invalid_token`;
- **[lanyard/directory](../directory)**: a lookup leaves out people without access, and an invite goes only to someone who could sign in;
- **the launcher**, **the groups claim** and **the sweep** (below).

Access lives in tables of its own (`groups`, `group_members`, `client_assignments`, `access_requests`, `client_claim_groups`, and `access_reviews` and `access_review_items` for reviews) and in `clients.access`. `grants` stays the record of who has signed in where, which the directory, a host's list of connected apps and the removals below read.

### Commands

```bash
php artisan lanyard:group create staff --display-name="Staff"
php artisan lanyard:member add staff ada@example.com --expires="+90 days"
php artisan lanyard:client-settings <client-id> --access=staff,ops     # exactly these groups
php artisan lanyard:assign add <client-id> --person=bob@example.com --expires=2026-12-31T17:00:00Z
php artisan lanyard:client-settings <client-id> --access=everyone
```

| Command | What it does |
|---|---|
| `lanyard:client-settings <client-id>` | Changes only the settings it's given, nothing else of the registration: `--access=everyone\|assigned\|<group>,<group>` (a group list sets `assigned` and replaces the client's groups exactly, keeping the people assigned), `--requestable` or `--not-requestable`, `--min-acr=<level>\|none` with `--apply-now`, `--claim=<name>=<path>` (repeatable; an empty path unmaps it), `--claim-groups=<group>,<group>\|none` and `--initiate-login-uri=<uri>\|none` |
| `lanyard:client` | Takes the same options when it registers a client. On an existing client (`--id`) it replaces the registration (without `--secret` it makes a new secret, and the old one stops working) and applies only the settings given |
| `lanyard:group create\|update\|delete\|list [name]` | `--display-name`, and `--min-acr=<level>\|none` with `--apply-now` |
| `lanyard:member add\|remove\|list <group> [person]` | `--expires`; adding someone again updates their expiry |
| `lanyard:assign add\|remove\|list <client-id>` | one group (`--group`) or one person (`--person`) at a time, with `--expires` |
| `lanyard:access-requests list\|approve\|deny [id]` | `--by=<login>` names who decides, `--expires` limits what an approval gives, `--reason` says why a request was denied |
| `lanyard:apply-minimum` | signs everyone out now to meet the provider's minimum level (below) |

People are named by what they sign in with (`People::findByLogin()`). An expiry is a moment (`2026-12-01T09:00:00Z`) or a time from now (`+30 days`), in the future, read in the app's timezone (Laravel's `app.timezone`, the clock's zone) and stored in UTC, as every Lanyard time compared with the clock is (on MySQL, set the connection's `timezone` to `+00:00`). A refusal names the option and changes nothing. The commands say how many of the people signed in to a client lose access, and warn while nobody can sign in to it.

### The PHP API

The commands call these classes, which a host's own admin pages can take from the container too:

| Class | Methods |
|---|---|
| `Lanyard\Access\Groups` | `create()`, `rename()`, `setMinimumAcr()`, `applySettings()`, `delete()`, `all()`, `named()`, `clientsOf()` |
| `Lanyard\Access\Members` | `add()`, `setExpiry()`, `remove()`, `removeById()`, `of()` |
| `Lanyard\Access\Assignments` | `setAccess()`, `replaceGroups()`, `assignGroup()`, `assignPerson()`, `setPersonExpiry()`, `unassignGroup()`, `unassignPerson()`, `unassignPersonById()`, `of()` |
| `Lanyard\Access\AccessRequests` | `setRequestable()`, `request()`, `approve()`, `deny()`, `hasPending()`, `listPending()` |
| `Lanyard\Access\ClaimGroups` | `set()`, `claimFor()`, `of()` |
| `Lanyard\Access\AccessReviews` | `start()`, `decide()`, `find()`, `all()`, `items()`, `item()` |
| `Lanyard\Access\RaisedMinimums` | `applyAt()`, `applyToMembersOf()`, `applyEverywhere()` |
| `Lanyard\Access\Launcher` | `appsFor()`, `requestableBy()` |
| `Lanyard\Clients\Clients` | `register()`, `setMinimumAcr()`, `mapClaims()`, `setInitiateLoginUri()`, `setRefreshTokens()`, `setFirstParty()`, `applySettings()` (several in one transaction, with apply now) |

```php
use Lanyard\Access\Assignments;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;

$groups->create('staff', 'Staff', actorId: null);
$members->add('staff', 'ada@example.com', '+90 days', actorId: null);
$assignments->assignGroup($client, 'staff', expires: null, actorId: (string) $admin->getAuthIdentifier());
```

Every change takes `$actorId`: the ID of the person who made it, or null for an operator or your own code. It's recorded in the change's event and, for a membership, in `group_members.added_by`. No role is checked. Until Lanyard has an admin console with roles of its own, whoever can run artisan or reach your code that calls these classes governs access, and your admin pages decide who may. A refusal throws a `ValidationException` naming the field.

A decision names who made it (`approve($id, $approverId, $expires)`, `deny($id, $approverId, $reason)`): someone who signs in here, never the person who asked. An approval assigns that person to the client, with an expiry only when one is given, and a person turned down may ask again. A client takes requests only while it's `requestable`. Asking for any other client the person can't use (one that takes no requests, one they can already use, a revoked or unknown one) gets the same refusal, so a closed app's name isn't given away.

### What removal promises

When a change takes a client away from someone who has signed in to it (their membership removed, their own or their group's assignment removed, a group deleted, a client closed to everyone, a group left off `--access`), Lanyard does two things for that client alone, in the change's own transaction:

- it revokes their access tokens there, at once;
- it owes the client one back-channel logout token for each of their live IdP sessions there, sent once the change commits and retried as above.

It does that once for each person who lost access, a code being redeemed for the client meanwhile included: the change and the token endpoint lock the client against each other, so that sign in either finds the access gone or is signed out with the rest. Someone who can still use the client another way loses nothing, and their IdP session and every other client stay as they were.

The limits:

- A client without a back-channel logout URI only has the tokens revoked, and the person stays signed in to it until its own session ends. `lanyard:client`, `lanyard:client-settings`, `lanyard:assign remove`, `lanyard:member remove` and `lanyard:group delete` warn about such a client. Register a back-channel logout URI for every client that admits only those assigned.
- An app that ignores the logout token keeps the person signed in. Their access token is refused at userinfo all the same.
- Someone who never signed in to the client has nothing to revoke there, and nothing is sent.

### Access reviews

`Lanyard\Access\AccessReviews` runs one-off reviews: `start($group, $actorId)` reviews a group's live members and `start($client, $actorId)` the people assigned to a client (its groups are reviewed as groups), until a deadline (`$deadline`, 14 days from now by default). The people are fixed at the start, each with their last sign in: at the client, or for a group at whichever client the group is assigned to then they signed in to last, naming it, or never. `decide($itemId, ReviewDecision::Keep|Remove, $reason, $actorId)` decides about one of them, once, before the deadline. A removal needs a reason (one line of at most 500 characters), which goes into the audit row, and takes the membership or assignment away through `Members::removeById()` or `Assignments::unassignPersonById()`, so they're signed out of what they lost ("What removal promises"), and that change's row names the review. Of two decisions at once one is made and the other refused, and nobody decides on their own access. From the deadline on nothing more is decided and the unanswered read as kept (`ReviewDecision::Keep`, decided by nobody); nothing sweeps them. `find()`, `all()` (newest first), `items()` and `item()` read reviews back. Like the rest of the API it checks no role, so a page asks `AdminRoles::allows()` with `Ability::RunAccessReviews` first. A review goes with its group or client, and a person's items with the person.

### Expiry and the sweep

A membership or an assignment counts until its `expires_at`, to the second. From that moment every check above refuses it at the next request, whether or not the sweep has run. `lanyard:sweep`, which the scheduler runs every minute, then ends each one whose expiry has come (it sets `ended_at`) and signs out of each client the people who could use it only through that row, as a removal does: the row and its sign-outs in one transaction. A sweep that runs twice or stops part way acts on each row once, and the row stays, with its expiry. So an app hears of an expiry within the sweep's minute plus the delivery, and the person's token is refused at userinfo before then. Adding the member again, or approving their next request, gives the row a new expiry, which the sweep acts on in turn.

### Minimum levels

Every authorization is held to the strictest of these:

- the level the app asks for (`acr_values`, or an essential `acr` in the `claims` parameter);
- the provider's minimum, `minimum_acr` (`LANYARD_MINIMUM_ACR`; unset, the weakest level the host declares);
- the client's (`lanyard:client-settings <client-id> --min-acr=aal2`);
- that of each group the person is a live member of (`lanyard:group update devs --min-acr=aal2`), on every client, whether or not the group gives access to it.

An app can't lower it. A weaker `acr_values`, a weaker essential `acr` or no ask at all gets the host's step-up (Keyring's challenge or enrollment, or a declared level's route on `lanyard/laravel`), and a `prompt=none` request below it gets `login_required`. A minimum has to be one of the levels the host declares (discovery's `acr_values_supported`); any other is refused when it's set, naming the option, the level and the host's levels. One stored or configured that the host no longer declares refuses every sign in it applies to with `access_denied` and an error in the log, never a lower level.

A new minimum applies from each person's next authorization at that client. To apply it now, `--apply-now` with `--min-acr` (on `lanyard:client-settings` and `lanyard:group create|update`) and `lanyard:apply-minimum` (for `minimum_acr`) sign out everyone it holds, whatever their session's level: everyone who has signed in to the client, each live member of the group at every client they've signed in to, or everyone everywhere. Each is signed out as a removal signs them out (tokens revoked, a logout token per live IdP session), under a security event of its own, `minimum.raised`, and keeps their IdP session, so their next sign in steps them up. The authorization codes it holds that haven't been redeemed yet are revoked too, and the token endpoint holds every code to the minimums in force when it's redeemed, by the level the session met at authorize, so a code issued below the new minimum just before buys nothing after it, whether or not that person had signed in before. `lanyard:group --apply-now` commits the group's minimum first and signs its members out after: a run stopped part way has set the minimum, so run it again to sign out the rest. Each apply now is a `minimum_applied` row in the audit log, by whoever applied it (none for `lanyard:apply-minimum`, which names no client or group), after the rows of what changed with it (the minimum's own included) and before the logout tokens its sign-outs deliver; `applySettings()` with `$applyNow` refuses a client or group that would end up with no minimum of its own (`min_acr`) and changes nothing. Call `RaisedMinimums::applyToMembersOf()` and `applyEverywhere()` outside a transaction of your own: each client's lock is held until it commits, so inside one every client stays locked, and every sign in and refresh waits, for the whole run.

### Custom claims

A client can get claims of its own, each read from a path on the user model of Lanyard's guard:

```bash
php artisan lanyard:client-settings <client-id> --claim=department=profile_claims.department --claim=employee_id=employee_number
```

They go with the `profile` scope, only to a client registered for it: from userinfo when `profile` is granted, and in the ID token or userinfo when the `claims` parameter asks for them by name. Discovery doesn't list them. `Lanyard\Claims\MappedClaims` holds every rule, checked when the map is set (against the guard's Eloquent model; another user provider can't map claims) and again at each read, a segment at a time:

- a name is 1 to 64 lowercase letters, digits and underscores, starting with a letter, and never a registered, protocol or standard claim (`sub`, `acr`, `email`, `groups` and the rest);
- a path starts at an attribute or accessor the model doesn't hide (in `$hidden`, or left out of `$visible` when it lists any), never `password`, `remember_token`, `two_factor_secret`, `two_factor_recovery_codes` or a relation, whatever the spelling (`recoveryHint` and `_recovery_hint` are `recovery_hint`, as Laravel finds accessors), and goes on only into an `array` or `json` cast (`encrypted:` ones included);
- only a scalar or a list of scalars is released, and an empty value is left out;
- the value comes only from its path, never from the host's `ClaimsResolver` (a value the resolver returns under the same name is dropped), so a value the resolver computes needs a model attribute or accessor first.

Hiding is what keeps an attribute from a client: hide anything sensitive on the model before you map it.

### The groups claim

It's off by default. The core adds a `groups` scope ("See which of your groups this app knows") to `scopes`, so discovery lists it, but a client gets it only when registered for it (`lanyard:client "Wiki" --redirect-uri=… --scope=openid --scope=email --scope=profile --scope=groups`). The `groups` claim then lists the names of the person's live groups that the client may see: those named for it (`lanyard:client-settings <client-id> --claim-groups=staff,ops`, held by group ID, so a group deleted and made again under the same name is one it doesn't see), or, when it names none (`--claim-groups=none`), the groups assigned to it. Deleting a group it names takes the group off its list, and once the last one goes it sees none of the person's groups until its list is cleared, never the groups you kept from it. It comes from userinfo when the scope is granted, and in the ID token or userinfo when the `claims` parameter asks for it. It's left out when the list is empty, and replaces a `groups` claim your `ClaimsResolver` gives.

### The launcher

`Lanyard\Access\Launcher` (from the container) is what a host shows someone as their apps: `appsFor($userId)` lists the apps they may use now that have an initiate login URI (`lanyard:client-settings <client-id> --initiate-login-uri=https://billing.example/auth/initiate-login`: up to 255 characters, on the origin of one of the client's redirect URIs, https outside `local` and `testing`), each a `LauncherApp` whose `url` is that URI with this provider as `iss` (OpenID Connect's third-party-initiated login, which [lanyard/connect](../connect) answers at `auth/initiate-login`); `requestableBy($userId)` lists the apps that take requests and that they may not use, each a `RequestableApp` with their latest request's `requestState` (null when they haven't asked). A form posting `_token` and the app's `client_id` to the `lanyard.access-requests` route asks for one and comes back to `launcher_path`. [lanyard/laravel's README](../laravel/README.md#your-apps) has a Blade page.

### Events

- `Lanyard\Access\Events\AccessChanged` for every change through the classes above, dispatched once it commits: `change` (one of its constants: `group_created`, `group_renamed`, `group_deleted`, `member_added`, `member_removed`, `member_expiry_set`, `client_access_set`, `assigned`, `unassigned`, `assignment_expiry_set`, `client_requestable_set`, `requested`, `request_approved`, `request_denied`, `client_minimum_set`, `group_minimum_set`, `minimum_applied`, `client_claim_mapped`, `claim_group_added`, `claim_group_removed`), `userId` (whom it's about; null for a group or a client as a whole), `actorId` and `details`. IDs and strings only, never a request's reason. [lanyard/keyring](../keyring) writes the ones about a person to that person's security log, and Lanyard's audit log records every one ("Audit log", below).
- `Lanyard\Events\AdminRoleChanged` for a change to who may take an admin role or to an activation ("Admin roles", below), dispatched inside the change's transaction: `change` (`admin_role_granted`, `admin_role_revoked`, `admin_role_activated`, `admin_role_ended`, `break_glass_activated`), `userId`, `role`, `clientId` and `groupId` (what the role is narrowed to, both null for everything), `actorId`, `reason` and `details` (`active_until`, `minutes`, `ended`).
- `Lanyard\Access\Events\AccessReviewChanged` for an access review started or decided ("Access reviews", above), dispatched inside the change's transaction: `change` (`review_started`, `review_decided`), `reviewId`, `userId` (whom a decision is about), `actorId`, `clientId` and `groupId` (what it reviews), `reason` (the reviewer's) and `details` (`deadline` and `items` for a start, `item_id` and `decision` for a decision). A removal's own `member_removed` or `unassigned` change carries `review_id` in its details.
- `Lanyard\Events\ProviderChanged` for a change to the provider's own setup, dispatched once it commits: `change` (`client_registered`, `client_settings_changed`, `client_secret_rotated`, `client_retired`, `stream_set`, `stream_removed`, `signing_key_rotated`, `signing_key_revoked`, `signal_sender_saved`, `signal_sender_removed`), `clientId`, `actorId` and `details` (names, kids and setting values, never a secret).
- `Lanyard\Events\PersonChanged` for a change about a person: `change` (`person_invited`, `sessions_ended`, `account_unlocked`, `factors_reset` and `person_enabled`, which the host's own admin pages dispatch, and `person_offboarded`, which `Offboarding` does), `userId` (null for an address with no account yet), `actorId`, `details` (`invitation`: an ID of the invitation link, never the address; `sessions`: `one` or `all`; `factors`: the kinds of sign-in method unlocked, or removed by a factors reset) and `reason` (an admin's, for an offboarding or a factors reset). Lanyard's audit log records each.
- The security events behind the sign-outs, in `security_events`: `access.removed` (`SecurityEvents::ACCESS_REMOVED`) and `minimum.raised` (`SecurityEvents::MINIMUM_RAISED`), each for one person at one client, and `client.retired` (`SecurityEvents::CLIENT_RETIRED`) for everyone at a retired one. `LogoutDelivered` and `LogoutFailed` name the one a logout token was for (`securityEventId`).

## Refresh tokens and revocation

Refresh tokens are off unless a client is registered for them (`lanyard:client --refresh-tokens`, or `lanyard:client-settings <client-id> --refresh-tokens`; `--no-refresh-tokens` turns them off and revokes those it holds, so none works again when they're turned back on). Each works once: a refresh returns a new refresh token with the access token, and using an old one again revokes every token refreshed from that sign in (its chain) at once, with no grace period. Of two refreshes with one token at the same moment, one wins and the other is that reuse. None outlives the person's session at the IdP: a refresh asks the host whether the session is still alive, so its idle and absolute limits apply, and refreshing doesn't keep it alive. Each lasts 14 days (`refresh_tokens.ttl`, `LANYARD_REFRESH_TOKEN_TTL`, seconds), on Laravel's clock. A refresh token is its row's ID and a MAC under `LANYARD_SECRETS` with a secret of its own, so it never works as an access token, nor one as the other. A reuse dispatches `Lanyard\Events\RefreshTokenReused` (IDs only), which [lanyard/keyring](../keyring) logs as a warning.

A refresh is held to today's rules: it's refused (`invalid_grant`), and the chain revoked, once the person may no longer use the app (whatever the sweep has reached) or a minimum level now applies that the sign in didn't meet, at the app or, for an agent's token, at the app whose resource it's for; they sign in again, and step up there. It may narrow the scopes; a `resource` other than the chain's is `invalid_target`. A refresh with `openid` returns a new ID token for the same sign in (same `sub`, `sid`, `auth_time`, `acr`, `amr`, `azp`), without a `nonce` (OpenID Connect Core 12.2).

Apps revoke their tokens at `POST {prefix}/revoke` (RFC 7009, `revocation_endpoint` in discovery), authenticating as at the token endpoint (Basic or form; a public client by `client_id` alone). Revoking a refresh token revokes its chain and the chain's access tokens; revoking an access token revokes only that token; `token_type_hint` is ignored. A token that isn't the app's, or isn't a token at all, gets the same empty 200 and nothing changes, so the endpoint never says whether a token exists (RFC 7009 section 2.1 would answer another client's token with an error). Revocation requests count against the token endpoint's rate limits.

## Agents

An agent (an MCP client acting for a person) gets a token for one of your apps' MCP servers, which that app checks here. The app registers its resource, the agent asks for a token bound to it, the person consents, and the app introspects the token. [lanyard/connect](../connect)'s `AuthenticateAgent` is the app's side, and `laravel/mcp` uses this provider as its authorization server.

### Resources

An app that serves an MCP server registers its resource: `php artisan lanyard:client-settings <client-id> --resource=https://app.example/mcp` (https, no fragment, matched exactly; repeat for more, `none` for none; confidential clients only). A resource the app stops owning takes the codes and tokens bound to it, chains whole, and the consents given for it, so registering the URI again, at this app or another, revives none of them. An agent registered with `--scope=mcp:use` asks with one `resource=<uri>` and `scope=mcp:use` (plus `openid` if it wants an ID token; without `openid` a request is allowed only with a resource) and gets a token good only at that resource: userinfo and the directory refuse it. An unknown resource, two of them, one given as `resource[]=` or read differently from the raw and the parsed query, a scope of another audience or a resource on a client credentials request is `invalid_target`; a client not registered for `mcp:use` gets `invalid_scope`, so an ordinary app can't get agent tokens for another app's server. The token endpoint takes the code's `resource` or none.

The person must be allowed to use both the agent's client and the app that owns the resource, and the sign in is held to the strictest of both clients' minimum levels, at authorize, at the token endpoint and at each refresh. Without access at the resource's app, the agent gets `access_denied` at its redirect URI. Someone who loses access to that app (a removal, an expiry, "apply now") loses the agent's tokens for its resources too, chains included, whether or not they ever signed in to the app themselves. The authorization server metadata is also at `/.well-known/oauth-authorization-server{issuer path}` (RFC 8414), where MCP clients look first.

### Introspection

An app that owns a resource checks an agent's token at `POST {prefix}/introspect` (RFC 7662, `introspection_endpoint` in discovery) with its own client ID and secret (Basic or form, one way only; confidential clients only), sending `token` in a form body (any other body is a 400). It gets `active: true` with `iss`, `sub` (its own subject for the person), `aud`, `client_id` (the agent), `scope`, `iat` and `exp` only for a token bound to its own resource, and only while the person may still use both the agent and the app. Anything else is `{"active": false}`: another app's token, a revoked or expired one, a refresh token, a token for this provider (userinfo's) and a client credentials token, whatever `token_type_hint` says. Answers are `no-store`; requests are limited per client (`rate_limits.introspection_per_minute`), tokens that aren't live ones of ours against a limit of their own, so junk sent to an app's resource can't use up the limit its agents' real tokens need, and failed authentication per address.

### Consent

Clients are first party by default: people sign in without being asked. Register an app another organisation runs with `--third-party` (`lanyard:client` or `lanyard:client-settings`; `--first-party` undoes it): each person is asked to allow it before it gets anything, per resource, and again for any scope beyond what they allowed. Approving is all or nothing for the scopes asked; scopes allowed before are marked. A third party gets claims the `claims` parameter asks for by name only within the scopes the request asks for, which the consent covers. `prompt=consent` always asks, at any client. A public client sending the code to a loopback address (an app on the person's device, which anyone there could impersonate, RFC 8252 section 8.6) always gets a page: the consent page for a third party, a one-click "Continue to <app>" page for a first-party one, and `prompt=none` there answers `consent_required` or `interaction_required`. Deny sends the app `access_denied`. Consents are kept in `consents` (`Lanyard\Consent\Consents`). `Consents::peopleAllowing()` counts the people who allowed each client something, by client ID, for a console's list of agents.

The page is `views.consent` (default `lanyard::consent`). A host's own view gets `client`, `clientHost` (a metadata-document client's host), `redirectHost`, `loopback`, `app` (the resource's owner, or null), `scopes` (each with `name`, `description` and `remembered`), `continue` (the one-click page), `consentUrl`, `csrfToken`, `parameters` and `appName`, and its form posts `parameters`, `_token` and `decision` (`approve` or `deny`) to `consentUrl`. The page may not be framed.

### Agents by metadata document

An MCP client may use the URL of its client metadata document (draft-ietf-oauth-client-id-metadata-document) as its `client_id`. Off by default: set `LANYARD_CLIENT_METADATA_DOCUMENTS=true` and list the hosts you trust in `LANYARD_CLIENT_METADATA_DOCUMENT_HOSTS` (comma-separated, exact hosts). The URL must be https, with a path, without a fragment, credentials or dot segments, at most 255 characters. Lanyard fetches it and keeps it for its `Cache-Control` max-age, between `min_cache_seconds` (300) and `max_cache_seconds` (3600). Redirects are never followed, it's asked for uncompressed and at most 5 KB is read as sent (never inflated), special-use addresses are refused outside local and testing, and a failed or invalid document is never kept (the reason is logged as a warning). Every fetch a request that hasn't authenticated makes counts against its address where it happens (authorize, logout, `logout/confirm`, token and revocation, however the client is named: `rate_limits.metadata_document_fetches_per_address_per_minute`, 30); past that nothing is fetched, and at authorize and logout the browser gets the error page with 429 and `Retry-After`. The document's `client_id` must be its URL; it may declare no authentication method but `none`, and no `client_secret`; its `redirect_uris` are held to the rule an operator's are (http or https without credentials or a fragment, https outside local and testing but on `127.0.0.1` or `[::1]`). Such a client is public (PKCE), third party (always asked for consent), open to everyone (the resource's app decides who may use it), in a pairwise sector of its own URL, and must ask for a registered resource with `scope=mcp:use`; it gets refresh tokens when its `grant_types` lists `refresh_token`. An operator changes neither: `lanyard:client-settings` refuses `--first-party`, `--third-party`, `--refresh-tokens` and `--no-refresh-tokens` for it. Disabling the feature or removing a host refuses stored clients at once, refreshes included. Discovery says `client_id_metadata_document_supported: true` while it's enabled.

### Your agents

`Lanyard\Agents\YourAgents::of($userId)` lists the clients a person allowed (consent) or that hold a live token of theirs for one of your apps' resources, a refresh chain included: each `YourAgent` has `clientId`, `name`, `host` (for a metadata-document client, the host of its URL), `apps` (the apps whose resources it may use), `scopes`, `consentedAt` and `lastUsedAt` (when it last got a token, while `lanyard:purge` keeps it). A revoke button posts `client_id` (in the form body: a metadata-document client's ID is a URL) with the CSRF token to `lanyard.agents.revoke`; it withdraws the signed-in person's consent there (`withdraw()`) and revokes their codes and tokens at that client, chains whole, then goes back to `agents_path`. Anything not on their list comes back with the same error under `client_id`. lanyardphp/server has a page, and [lanyard/laravel's README](../laravel/README.md#your-agents) a Blade one.

## Interaction pages on a frontend of your own

A host whose pages are a single-page app on the same site sets `interactions.frontend` to the path the app shows Lanyard's pages under, such as `/interaction`. Lanyard then renders none of its views: for the consent page, the no-access page, the logout question and the error page (a refused logout request, or the limit on metadata document fetches), it keeps what the page would show in the session under a handle of 32 random bytes and sends the browser to `{frontend}/consent`, `/no-access`, `/logout` or `/error` with `?handle=…` (303). The app reads the page with `GET {prefix}/interactions/{kind}/{handle}` and sends the person's answer with a `POST` to the same URL, from the browser with the session cookie and the CSRF token, as any form on the site does.

The GET answers `kind`, `status` (what Lanyard's own page would have answered: 403 for no access, 400 or 429 for an error) and what the page shows, with `Cache-Control: no-store`:

- consent: `client` and `app`, each `{name, host}` (`host` is set for a metadata-document client; `app` is the resource's owner, or null), `redirectHost`, `loopback`, `scopes` (each with `name`, `description` and `remembered`) and `continue` (the one-click page);
- no-access: `client`, `pending` and `requestable`;
- logout: `client`, or null;
- error: `reason`, which for the limit says how long to wait.

It never holds the CSRF token, a form URL, the authorize request's parameters or the logout request's `id_token_hint`.

The POST takes, as JSON or a form: for consent, `decision` `allow` or `deny`; for no access, an optional `reason` to ask for access (within `rate_limits.access_requests_per_person_per_hour`), or `decision` `leave`; for the logout question, nothing, since posting it is the yes. It answers `{redirect}`, where the browser goes next: back to the authorize request (which issues the code, sends the client `access_denied`, or shows the request pending), the client's `redirect_uri` with `access_denied` for `leave`, or after signing out the logout request's validated `post_logout_redirect_uri` with its `state`, else the home page. That URL comes from what the handle stored, never from the POST. A refused answer (422, or 429 past the access-request limit) leaves the handle for a corrected one, and an answer that counts uses it up. An error page takes no answer.

A handle works in the session it was made in, for the person signed in then (or nobody), for its own kind, for 600 seconds by the clock, and once; anything else is a 404. The session keeps the latest ten. Both routes carry the browser routes' headers and `routes.middleware`, so another site can neither read nor answer one. The POST takes Laravel's session lock (`block()`), so of two answers sent at once (a double click, a retry) the second waits, then gets the 404. That needs a cache store with locks: `session.block_store`, or the default store.

Boot refuses (`Lanyard\Exceptions\UnsafeInteractionsFrontend`) anything but a path that starts with a single `/` and has no query, since the browser goes there with a handle, and the two routes exist only while it's set. A recent sign-in check needs nothing from this: it is the host's own confirm page, where the authorize request waits in `url.intended` and `AuthenticationRequests::clientFor()` names the app.

## Security event streams (SSF)

Lanyard is an SSF 1.0 transmitter. Its configuration is at `/.well-known/ssf-configuration{issuer path}`: the segment goes before the issuer's path, unlike OpenID Connect discovery.

An operator gives a client a stream with `lanyard:client-settings <client-id> --ssf-push=https://app.example/ssf/events` (https outside local) or `--ssf-poll`. That stream carries every CAEP event Lanyard sends: session-revoked, credential-change and assurance-level-change. Subjects are `complex` (the person and the session) unless `--ssf-subjects=iss_sub`, for receivers that take only simple subjects; a session's event then names only the person. `--ssf=none` removes the stream, and cancels what it was still owed. A client can manage its own stream instead, through the management API: `{prefix}/ssf/stream` (create, read, delete), `{prefix}/ssf/status` and `{prefix}/ssf/verify` (at most 10 a minute per client). It needs a client credentials token with `ssf.read` (read, status, poll) or `ssf.manage` (create, delete, verify), so register it `--client-credentials --scope=ssf.read --scope=ssf.manage`. Its stream delivers what it requested and Lanyard sends; the authorization header it gives for push is stored encrypted and never shown again. One stream per client, and none for a public client. Registering a client again takes away what it no longer may have: a stream it made goes when its secret is replaced with no overlap or it loses `client_credentials` or `ssf.manage`, any stream when it becomes public, and its client credentials tokens go whenever its secret stops working at once, it becomes public, or it loses `client_credentials` or a scope; `lanyard:client` says when a run removed a stream. Back-channel logout carries on beside it. `Lanyard\SecurityEvents\Streams` is the PHP API (`of()`, `create()`, `setByOperator()`, `setSubjectFormat()`, `remove()`).

Each SET is signed once (`typ` `secevent+jwt`, with the ID-token keys; `aud` the client, its pairwise `sub` and `sid`, a `txn` that apps in one pairwise sector share for each event and apps in another can't match, one event, never `sub` or `exp`) and kept in the outbox, so a retry sends the same bytes; one still waiting when its key is revoked (`lanyard:keys:revoke`) goes out signed again with the current key, its claims unchanged. A push is tried for up to 3 hours: after 10 s, 1 min, 5 min, 15 min, 1 h and 1 h, or later when the receiver's `Retry-After` asks, never past 3 hours from signing. It's delivered by 200 or 202. 408, 429, 5xx and network errors are retried, behind a breaker of the receiver's own as back-channel logout's (ten failures within five minutes hold its other pushes back for those five minutes without spending an attempt), and anything else fails with the receiver's `err`. At most 4 KB of an answer is read, as sent (never inflated); a longer one counts by its status alone. Redirects aren't followed, and the connection is checked as a back-channel one is. A poll stream fetches its SETs at `{prefix}/ssf/poll` (RFC 8936, with `ack` and `setErrs`, at most 100 at a time, no long polling). `lanyard:sweep` cancels SETs older than the 24 hours receivers accept and sends again the pushes the queue lost. `lanyard:deliveries --retry` sends a failed SET again as the same bytes: within its 3 hours on the rest of the ladder, after that once, and never past 24 hours. Pushes run as `Lanyard\SecurityEvents\PushSecurityEvent` jobs on Lanyard's queue.

**What apps with a stream are sent:**

- session-revoked when an IdP session they were in ends (naming it by the app's `sid`, or only the person on an `iss_sub` stream); when the person loses access there or is signed out by a raised minimum (the person, no session); and when a received signal signs the person out everywhere (each app where they have a grant and may still use);
- credential-change when one of the person's credentials changes, at every app where they have a grant and may still use (an app someone lost is told that once, and nothing more about them);
- assurance-level-change when a sign in at another app shows the session's level differs from what the app was last told, up or down, with `previous_level` and `change_direction`: `NIST-AAL` for `aal1` to `aal3`, otherwise the issuer as the namespace and the acr as the level. A level that lapses with time sends nothing until a later sign in shows it, so apps use `max_age` for freshness.

The adapters report credential changes from the host's own events ([lanyard/keyring](../keyring/README.md#credential-changes), [lanyard/laravel](../laravel/README.md#credential-changes)). A host reports any other with `SecurityEvents::credentialChanged($userId, 'password', 'update')`, using CAEP's credential types (`password`, `pin`, `x509`, `fido2-platform`, `fido2-roaming`, `fido-u2f`, `verifiable-credential`, `phone-voice`, `phone-sms`, `app`) and change types (`create`, `revoke`, `update`, `delete`); anything else throws.

## Receiving signals

Apps and security vendors can tell Lanyard about a compromised account. Nobody can until registered: `php artisan lanyard:signal-sender add https://vendor.example --jwks-uri=https://vendor.example/jwks --event=https://schemas.openid.net/secevent/risc/event-type/credential-compromise --email-subjects` (a vendor names people by email address only with `--email-subjects`), or for an app, `--client=<client-id>` (it names people by their `sub` at that app, and is refused once that client is revoked) and `--jwks='<JWKS JSON>'` for inline keys. `update` changes only what it's given, `remove` stops a sender, `list` shows them; `Lanyard\Signals\Senders` is the PHP API (`save()`, `named()`, `remove()`, `all()`). Keys at a URI are fetched over https, never through a redirect, at most 32 KB, kept for an hour and fetched again on an unknown `kid` at most once a minute; RSA keys verify RS256 and P-256 keys ES256, and a set holding a symmetric or private key is refused whole.

A sender may send only the event types listed. A credential compromise (`risc` credential-compromise), a disabled account (`risc` account-disabled) or a revoked session (`caep` session-revoked) signs the person out everywhere: every session at your app (`HostSessions::signOutEverywhere()`), every IdP session and every token, and apps with a stream are sent session-revoked. Session-revoked does that even when it names one session, since Lanyard can't end one host session. **Many apps send session-revoked whenever someone signs out of them, so listing it for an app sender makes each sign out there global**; the command warns you. A verification is acknowledged; any other listed type is accepted and does nothing. `lanyard:signal-sender` prints what each listed type does.

Senders push each SET to `POST {prefix}/signals` (RFC 8935) as `application/secevent+jwt`, at most 16 KB, signed RS256 or ES256, with `aud` your issuer, an `iat` within the last 24 hours (`signals.max_age`) and at most 30 seconds ahead, a `jti`, one event and no `sub` or `exp`. An app names the person by `iss_sub` (your issuer and the `sub` it got for them) or a complex subject whose `user` is that; a vendor allowed `--email-subjects` names them by email address (`People::findByLogin()`). Accepted SETs get `202` with an empty body; refused ones `400` with RFC 8935's `err` (`invalid_issuer`, `invalid_key`, `invalid_audience`, `invalid_request`, and `access_denied` for a type or subject the sender may not use). While a JWKS URI's keys can't be had (a fetch failed less than a minute ago, or another request's is still under way, and no JWKS is kept), a SET gets `503` `temporarily_unavailable` with `Retry-After`, so the sender sends it again. A SET naming someone Lanyard doesn't know is accepted and does nothing, and one sent again within `signals.max_age` does nothing the second time. The effect, the `jti` (`received_signals`, forgotten by `lanyard:prune` after `max_age`) and the event commit together: each accepted SET is a `signal.received` security event (the person and the sender's client, IDs only) and dispatches `Lanyard\Events\SignalReceived` (`issuer`, `clientId`, `eventType`, `jti`, `userId`). A listener runs inside that transaction, so if it throws, the signal is rolled back and the sender sends it again. On a reported credential compromise the person's password still works unless the adapter or the host acts: [lanyard/keyring](../keyring/README.md#signing-out-everywhere) holds them for a new password, though the reported one still signs in and whoever signs in first chooses the new one; on [lanyard/laravel](../laravel/README.md#signing-out-everywhere) a listener of yours does.

## Audit log

Lanyard keeps one row in `audit_events` for each governance change (`AccessChanged`, its `change` as the action), change to its own setup (`ProviderChanged`, likewise: a client registered, given a new secret, retired or its settings changed, a stream set or removed, a signing key rotated or revoked, a signal sender saved or removed), app sign in (`signed_in`: a code redeemed, with its `acr`, `amr` and IdP session; a refresh or a client credentials token is none), refresh token used twice (`refresh_token_reused`), signal received (`signal_received`), logout token delivered or given up on (`logout_delivered`, `logout_failed`) and consent given or withdrawn (`consent_given`, `consent_withdrawn`) and change to who may take an admin role (`AdminRoleChanged`, likewise: granted, revoked, activated with its reason, ended, and break-glass), access review started or decided (`AccessReviewChanged`, likewise, with the reviewer's reason and the review's `review_id`), and change about a person (`PersonChanged`, likewise: an address invited, sessions ended, an account unlocked, a person's sign-in methods reset with the reason, a person offboarded with the reason or enabled again). Each row has `occurred_at` (UTC), `actor_id` (who did it: the person for a sign in, a consent or a request, the admin's ID when the caller passed one, null for an operator, the host's code or what Lanyard noticed itself), `action`, `user_id`, `client_id`, `group_id`, `details` (JSON: IDs, names and setting names) and `reason` (an admin's). Never a token, a secret or the reason a person gave in an access request. Rows keep their IDs after the person, client or group is gone. Rows one transaction wrote share its time, and their IDs needn't follow the order the changes were made in (a nested transaction's are written first). Sign ins to the IdP itself and step-ups stay in the host's own log (Keyring's security log, on lanyard/keyring). The actions that no event names (`signed_in`, `refresh_token_reused`, `signal_received`, `logout_delivered`, `logout_failed`, `consent_given`, `consent_withdrawn` and `audit_exported`) are constants on `Lanyard\Audit\AuditLog` (`AuditLog::SIGNED_IN` and so on); every other action is its event's constant (`AccessChanged::MEMBER_ADDED`, say).

`Lanyard\Audit\AuditLog` (from the container) is the only code that writes the table: `page($filter, $before, $limit)` reads newest first, a page at a time (`before` in the result is where the next page starts), and `export($filter, ExportFormat::Csv|JsonLines, $actorId)` returns the lines to stream, after writing an `audit_exported` row with the format and the filter. A CSV cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return gets a `'` in front, so a spreadsheet shows it rather than running it. `AuditFilter` takes `actions`, `actorId`, `userId`, `clientId`, `groupId`, `since` (inclusive), `until` (exclusive) and `clientIds` (any of these clients; an empty list reads none). Rows are kept for `audit.keep_for` days (365); `lanyard:prune` deletes older ones.

## Reports

`Lanyard\Reports\AppUsage::perClient()` (from the container) says how each client is used, by client ID: a `ClientUsage` with the people who signed in to it (`people`), the first and the latest of those sign ins (`firstSignInAt`, `lastSignInAt`, UTC) and how many of them signed in there in the last 30 days (`active`, `AppUsage::ACTIVE_DAYS`), on the injected clock. It reads the `grants` table, one row per person and client, so only a sign in with an ID token counts: a refresh, an agent's token without `openid` or a client's own token is none. Someone who may no longer use the client still counts there, a deleted person doesn't, and a client nobody signed in to isn't listed. Like the rest of the API it checks no role.

## Admin roles

Admin pages, such as the server's console, check what an admin may do through `Lanyard\Admin\AdminRoles` (from the container). There are three fixed roles (`Lanyard\Admin\Role`): an owner may do everything and is never narrowed; an app admin looks after apps' settings, secrets, streams, resources, minimum levels, claim mapping and delivery retries, and over everything also registers and retires apps and makes them first or third party; an access admin looks after groups' members and minimum levels, apps' assignments, who may use them and whether they take requests, access requests, access reviews and people's sessions, and over everything also creates, renames and deletes groups, resets factors, unlocks accounts, invites and offboards people. An app admin is over everything or one client (`RoleScope::everything()`, `RoleScope::client($clientId)`), an access admin also over one group (`RoleScope::group($groupId)`), and a narrowed role does only what concerns its group or client. Every active role reads the console's lists, the reports and the audit log, except who may take a role, which says whose session is worth stealing: the server's console shows its Admin roles list and the `admin_role_granted`, `admin_role_revoked`, `admin_role_activated` and `admin_role_ended` rows of its activity to an owner alone (whoever may `GrantRoles`), and a `break_glass_activated` row to every admin. Signing keys, audit export and granting roles are an owner's.

By default nobody holds a role standing (`admin.standing_roles`, below). `grant($userId, $role, $scope, $actorId)` makes someone eligible and `revoke()` takes it back (an activation with it). The eligible person activates it with `activate($userId, $role, $scope, $minutes, $reason)`: for up to `admin.max_activation` minutes (240), with a reason of at most 500 characters on one line, which goes into the audit row. It ends at its `active_until`, compared with the clock in PHP: the first read after that ends it (`allows()`, `active()`, `of()`, `all()`), as `lanyard:sweep` does each minute, and whichever comes first writes the one `admin_role_ended` row. `end()` ends one early, by the person or an owner. `allows($userId, Ability::…, $over, $onPerson)` is the check, by roles active now: over the group or client given (`$over`, null for nothing in particular), and, given a person to act on, never on oneself, and only an active owner on someone eligible for any role, active or not. The rest of the API records who acted without checking, so a page asks `allows()` before it calls it. Someone the host no longer lets sign in (`SignInGate`) is refused eligibility, an activation and break-glass.

With `admin.standing_roles` on (`LANYARD_ADMIN_STANDING_ROLES=true`), roles are held standing: `grant()` makes the role active and `revoke()` ends it, with nothing to activate. `activate()` refuses (`role`), `breakGlass()` refuses (`person`), and `end()` returns false for a grant with no activation running. Every `AdminRole` from `of()` and `all()` has `standing` true, so `isActive()` is true, and `allows()` checks it by the same rules. The setting is read at each call, so a switch counts from the next request, and nothing records it in the audit log. Switched on, every grant has its powers at once; switched off, every grant without a running activation is only eligible again. An activation from before the switch still ends at its time, with one `expired` `admin_role_ended` row, or earlier by `end()`, with an `early` one, and with standing roles the role stays active.

What standing roles give up:

- Every grant is power all the time, and `admin.max_activation` no longer limits anything.
- No reason for each use, and no `admin_role_activated` or `admin_role_ended` rows once the activations from before the switch are over: for roles, the audit log keeps who granted and who revoked them. Every change an admin makes through the console still names them as actor.
- No verification right before taking power: the server's console asks for one from the last 5 minutes to activate a role. Its 15-minute check on every console route and its 5-minute checks on the hardest-to-undo actions stay.
- A session stolen within the 15 minutes after its last verification acts with every role granted, not only the active ones. Just in time, using a role that wasn't active took a 5-minute verification and a reason the log keeps. It is still bound by the 15-minute verification, not the session's whole life.
- No break-glass, with its alert and banner (below).
- `SignInGate` is asked at the grant alone, not again at each activation, so someone the host stops letting sign in keeps their role until it's revoked: revoke it, or offboard them (`Offboarding::offboard()` revokes every role).

From the shell, `php artisan lanyard:admin grant <login> owner` makes the first owner (`revoke` and `list` too; `access-admin` or `app-admin` with `--group=<name>` or `--client=<id>` to narrow one). `php artisan lanyard:break-glass <login> --reason="…"` makes someone already eligible to be an owner one for an hour, without the console's fresh verification, for when no other owner can activate: it writes a `break_glass_activated` row with the reason and logs an alert, and nothing of it outlives the hour. The console still asks them to sign in with a second factor and verify again. Break-glass is just in time only: with standing roles it refuses, and `lanyard:admin grant <login> owner` is the way back in, an owner at once, with no alert in the log and no banner in the console.

## Offboarding

`Lanyard\People\Offboarding::offboard($userId, $actorId, $reason)` (from the container) takes away everything Lanyard gives someone, in one call: every host session of theirs ends (`HostSessions::signOutEverywhere()`, so each IdP session ends and every app is told), every code and token of theirs is revoked, and they leave every group, every client assigned to them, every consent and every admin role, and their waiting access requests are denied. Each goes through the class that owns it, so apps hear access removed and each change is an audit row by `$actorId` (null for an operator or the host's code); one `person_offboarded` row carries the reason (required, one line of at most 500 characters). Running it again finishes what a failure left.

Lanyard doesn't know whom the host turns away, so the host stops the person signing in first (with lanyard/keyring, `Keyring::allowSignInWhen()`): until then they could sign in again, and a client open to everyone would admit them. Letting them sign in again is the host's alone (Lanyard's server dispatches `PersonChanged::ENABLED`), and gives back none of it. Deleting a user revokes their admin roles too.

## Readiness

`Lanyard\Health\Readiness::response()` (from the container) is a readiness check for a load balancer: 200 when the database answers a select, the cache stores and returns a key, and there is a current signing key; 503 when any of them fails, its exception caught. The JSON body has `status` (`ready` or `not_ready`) and `checks`, each `ok` or `failing`, plus `scheduler`: `ok` when `lanyard:sweep` left its heartbeat in the cache in the last five minutes, else `late`, which never makes it 503, so one stuck scheduler doesn't take every node out. Nothing else is in it: no versions, no error text. lanyard/laravel's README shows the route.

## Testing your adapter

`Lanyard\Testing\ProtocolConformance` is the protocol end to end as a trait: the code flow, userinfo, step-up, `prompt=none`, an essential `acr` the host doesn't list (`access_denied`), every way a session ends, codes redeemed late or twice, who may use an app (the no-access page, removal, expiry, asking for access), minimum levels, mapped claims and the groups claim, refresh tokens, consent, agents, signing out everywhere, a received signal, and the CAEP events an ended session and a password change send. Use it in your adapter's test case and implement its seven hooks. With `interactions.frontend` set, it reads and answers the consent, no-access and logout pages through their handles, as the frontend does. On a host with one level, the four tests that ask for a level above the session skip, saying why. `Lanyard\Testing\FakeHost` is the in-memory adapter this package's own suite runs it on. It's for tests only.

## Developing

```bash
composer install && vendor/bin/phpunit      # in its split, lanyardphp/lanyard-core: its own Testbench suite, on SQLite in memory
vendor/bin/phpstan                          # level 7
```

In the monorepo (`lanyardphp/lanyard`), from its root, `bin/ci/package-tests lanyard sqlite|pgsql|mysql [--prefer-lowest]` runs the suite as a stranger would install it. `tests/ArchitectureTest.php` fails on any reference to `Keyring\`, `Inertia\`, `Laravel\Passport\` or `App\` in the core (any name in a docblock included), and on any Foundation helper, facade, service lookup or clock read past the injected one (views as Blade compiles them), with a short allow-list that says why. `tests/PassportHost` proves coexistence with a host's Passport.
