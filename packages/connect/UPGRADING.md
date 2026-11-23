# Upgrading

## From phase 4's build (Lanyard's phase 5)

Still unreleased and deployed nowhere, so build the connector's tables afresh (`php artisan migrate:fresh`). Nothing else to change unless you use what's new (README, "Security events" and "MCP servers"):

- **A column added in place**: `sso_sessions.step_up_lapsed_at` (nullable), in `2026_11_20_000000_create_sso_sessions_table` itself, not a migration of its own, so `migrate` doesn't add it to a database built before; build that one again.
- **A new route**, `POST api/ssf/events` (`oidc.ssf-events`), outside every middleware group, on by default: it acts only on SETs signed with keys from a configured provider's SSF configuration. Its path is `routes.ssf_events`; a published `routes` array lacks it and the connector reads it with its default, so add it to change the path, or set it to `false` to leave the route out.
- **Config keys**: `signals.credential_change` (`revoked`) and `agents.resource` (`OIDC_MCP_RESOURCE`, null), each filled in from the package's file when a published config lacks it.
- **For code that calls them**: `SsoSessions::end()` takes `(Provider $provider, ?string $sub, ?string $sid, int $before)`, where it took a logout token's claims; `RequireRecentVerification`'s constructor takes `SsoSessions` too.

Nothing to change in most apps. Two things change:

- **A new route for a sign in the provider starts** (OpenID Connect Core section 4): `GET auth/initiate-login` (`oidc.initiate-login`), and a POST to the same path answered outside every middleware group with a 303 to the GET, both registered by the package (README, "A sign in the provider starts"). Its path is `routes.initiate_login`. A published `config/lanyard-connect.php` lacks it, and since a published `routes` array replaces the package's whole, the connector reads it with its default, `auth/initiate-login`; add it to change the path, or set it to `false` to leave the route out. An app that signs in with another OpenID client, and so set `routes.sign_in` and `routes.sign_out` to `false`, sets `routes.initiate_login` to `false` too, or the new route starts the connector's sign in.
- **The arrival rule.** A step-up's callback accepts an `auth_time` from when `RequireRecentVerification` sent the person off, not only one within `max_age` of the callback, and the visit that sent them gets through once on it (README). Before, someone who took longer than `max_age` to verify was sent back once more.

## From an unreleased build (before Lanyard's phase 3)

Nothing of the connector has been released or deployed, so there is no upgrade path and no data carries over: build its tables afresh (`php artisan migrate:fresh`, or drop them and run `migrate`). An old database breaks on these changes:

- **One migration per table.** `2026_11_20_000000_create_sso_tables` became `2026_11_20_000000_create_sso_sessions_table` and `2026_11_20_000001_create_sso_identities_table`, with the same columns. `migrate` on a database that ran the old one tries to create tables that exist.
- **New config key:** `run_migrations` (default `true`), and the `lanyard-connect-migrations` publish tag (README, Migrations).

A host that had to keep such a database would replace the old migration's row in `migrations` with the two new names. Nothing does that for it, since no such database exists.
