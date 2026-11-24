# Upgrading

## From phase 5's build (before Lanyard's phase 6)

Nothing to change in an app without a login of its own. What changes:

- **A new unique index**, (`issuer`, `user_id`) in `sso_identities`, in its create migration: nothing of the connector has been released, so build its tables afresh (`php artisan migrate:fresh`). A copy published earlier lacks it; publish again or add it.
- **Three new routes**, all on by default: `POST auth/link/{provider?}` (`oidc.link`) and `DELETE auth/link/{provider?}` (`oidc.unlink`), both `auth` and `password.confirm` (`routes.link_middleware`), which redirects to the app's `password.confirm` route, and `POST auth/email` (`oidc.email`, `guest`) (README, "Linking accounts" and "SSO required per email domain"). A published `routes` array lacks them and gets their defaults; set `routes.link` or `routes.email` to `false` to leave them out. An app without a `password.confirm` route sets `routes.link_middleware` to middleware of its own.
- **Automatic linking** (`link_by_verified_email`) needs the user's model to implement `MustVerifyEmail` and the address verified, and the provider's `scopes` to ask for `email`.
- **Signing out a session the connector didn't sign in** (one of the app's own login, without `SsoSessions::remember()`) now only signs out here. Before, it was sent on to the provider's end-session endpoint without an `id_token_hint`.
- **The `eloquent` and `database` user providers come wrapped** (`SsoDomainsUserProvider`, the password path closed for SSO domains), forwarding every other method to Laravel's provider: code that checks `Auth::getProvider() instanceof EloquentUserProvider` no longer matches, and an app that registers its own `eloquent` or `database` driver replaces the wrapper (its guard keeps the `Validated` check, Fortify's two-factor login doesn't).
- **Laravel's password brokers come wrapped** (`SsoDomainsPasswordBroker`, resets closed for SSO domains), forwarding every other method to Laravel's broker: code that type-hints `Illuminate\Auth\Passwords\PasswordBroker` rather than the contract gets the wrapper and fails, and an app that binds `auth.password` itself has it replaced by the connector's manager.
- **Registration calls `SsoDomains::assertMayUsePassword()`**, which now also takes an email address, in an app with SSO domains and a registration of its own (README, "SSO required per email domain").
- **New config keys**, each with its default when a published config lacks it: `routes.names`, `routes.link_middleware` (`password.confirm`), `domains` (none), `users.email_column` (`email`) and each provider's `link_by_verified_email` (`false`).
- **New requirements:** `illuminate/auth` and `illuminate/validation` (the password check for SSO domains), which every Laravel app has; `symfony/polyfill-intl-idn` and `symfony/polyfill-intl-normalizer` (matching domains), which use `ext-intl` where it's installed.

## Since phase 5's build

- **Each provider has its own redirect URI once there's more than one.** The callback route is `GET auth/callback/{provider?}`, still named `oidc.callback`, with its path still in `routes.callback`. An app with one provider keeps `auth/callback` and changes nothing. In an app with more, every provider, the default one too, is sent `auth/callback/{name}` (`{name}` being its key under `providers`) at sign in, initiated login and step-up, and an answer is taken only at the URI of the provider its sign in went to. One anywhere else, `auth/callback` alone included, is refused before its code is redeemed or its error acted on. So a provider that sends no `iss` (RFC 9207) can no longer have its code taken by another configured provider that forwarded the sign in to it (a mix-up).
  - **What to register**: at each provider, `https://your-app/auth/callback/{name}` exactly, and remove `auth/callback` from its registration. Never register a wildcard or a parent path: a provider that would send an answer to another provider's URI reopens the mix-up.
  - **What else changes a URI**: adding a second provider moves the first from `auth/callback` to `auth/callback/{name}`, removing all but one moves it back, and renaming a provider changes its URI. Changing which provider is the default changes none.
  - Sign ins in flight during the deploy that changes a URI are refused once, and the person signs in again.
- **For code that calls them**: `OidcClients` takes the `UrlGenerator` too. `OidcClients::callbackUrl(OidcClient)` gives a provider's redirect URI. `RequireRecentVerification`'s constructor no longer takes the `UrlGenerator`. Code that calls `OidcClient::beginSignIn()` itself must pass `callbackUrl()` as the redirect URI: with more than one provider, `route('oidc.callback')` alone is the bare path, and the answer to it is refused.

## From phase 4's build (Lanyard's phase 5)

Still unreleased and deployed nowhere, so build the connector's tables afresh (`php artisan migrate:fresh`). One change reaches every app:

- **https and no redirects to the provider.** In every environment but `local` and `testing` (a `staging` too), a provider's issuer must be https: an http one throws `ConnectMisconfigured` on the first sign in, logout token or other call. So must every endpoint its discovery document and SSF configuration name, the `end_session_endpoint` included: any other endpoint that isn't https makes the provider unavailable (the sign-in page says so), and an http `end_session_endpoint` signs people out here only, with a warning in the log. No call to the provider follows a redirect any more: a 3xx from discovery, its keys, its SSF configuration, a client token request or introspection makes the provider unavailable (as a 5xx does), and one from the code exchange, userinfo or the directory is refused as any answer but a 2xx is, so a provider that moved an endpoint has to publish the new URL. For code that builds them by hand, the constructors of `Providers`, `OidcClients` and `OidcClient` take a `Lanyard\Connect\HttpsRequirement` as their last argument, which the container gives them.

Nothing else to change unless you use what's new (README, "Security events" and "MCP servers"):

- **A column added in place**: `sso_sessions.step_up_lapsed_at` (nullable), in `2026_11_20_000000_create_sso_sessions_table` itself, not a migration of its own, so `migrate` doesn't add it to a database built before; build that one again.
- **A new route**, `POST api/ssf/events` (`oidc.ssf-events`), outside every middleware group, on by default: it acts only on SETs signed with keys from a configured provider's SSF configuration. Its path is `routes.ssf_events`; a published `routes` array lacks it and the connector reads it with its default, so add it to change the path, or set it to `false` to leave the route out.
- **Config keys**: `signals.credential_change` (`revoked`) and `agents.resource` (`OIDC_MCP_RESOURCE`, null), each filled in from the package's file when a published config lacks it.
- **For code that calls them**: `SsoSessions::end()` takes `(Provider $provider, ?string $sub, ?string $sid, int $before)`, where it took a logout token's claims; `RequireRecentVerification`'s constructor takes `SsoSessions` too.
- **Session start times are in UTC**: `sso_sessions.created_at` and `updated_at` are written in UTC whatever `app.timezone` is, in `dateTime` columns where they were `timestamp` ones (MySQL converts a `TIMESTAMP` through the connection's zone, and refuses a UTC time in a daylight-saving zone's skipped hour), changed in `2026_11_20_000000_create_sso_sessions_table` itself, and a logout token, a SET and `lanyard-connect:prune` (`SsoSessions::pruneEnded()`) compare them in UTC. Before, they were wall-clock times in `app.timezone`, so in a zone with daylight saving a logout in the hour the clocks repeat left a session that began before it, or ended one that began after it. An app in UTC sees no change in behaviour; every app builds the table afresh as above, for the column types and, outside UTC, because rows written before are in its zone. Code of an app's that writes rows itself writes `created_at` in UTC: the column has no default any more, so a row without one is refused rather than dated in the database session's zone.
- **On MySQL, set the connection's `timezone` to `+00:00`** (UTC) in `config/database.php`. The columns that are still `timestamp` (Laravel's own `created_at` and `updated_at`, as on `sso_identities`) are converted through the session's zone, and a zone with daylight saving refuses an insert in the hour its clocks skip.

## From phase 3's build (before Lanyard's phase 4)

Nothing to change in most apps. Two things change:

- **A new route for a sign in the provider starts** (OpenID Connect Core section 4): `GET auth/initiate-login` (`oidc.initiate-login`), and a POST to the same path answered outside every middleware group with a 303 to the GET, both registered by the package (README, "A sign in the provider starts"). Its path is `routes.initiate_login`. A published `config/lanyard-connect.php` lacks it, and since a published `routes` array replaces the package's whole, the connector reads it with its default, `auth/initiate-login`; add it to change the path, or set it to `false` to leave the route out. An app that signs in with another OpenID client, and so set `routes.sign_in` and `routes.sign_out` to `false`, sets `routes.initiate_login` to `false` too, or the new route starts the connector's sign in.
- **The arrival rule.** A step-up's callback accepts an `auth_time` from when `RequireRecentVerification` sent the person off, not only one within `max_age` of the callback, and the visit that sent them gets through once on it (README). Before, someone who took longer than `max_age` to verify was sent back once more.

## From an unreleased build (before Lanyard's phase 3)

Nothing of the connector has been released or deployed, so there is no upgrade path and no data carries over: build its tables afresh (`php artisan migrate:fresh`, or drop them and run `migrate`). An old database breaks on these changes:

- **One migration per table.** `2026_11_20_000000_create_sso_tables` became `2026_11_20_000000_create_sso_sessions_table` and `2026_11_20_000001_create_sso_identities_table`, with the same columns. `migrate` on a database that ran the old one tries to create tables that exist.
- **New config key:** `run_migrations` (default `true`), and the `lanyard-connect-migrations` publish tag (README, Migrations).

A host that had to keep such a database would replace the old migration's row in `migrations` with the two new names. Nothing does that for it, since no such database exists.
