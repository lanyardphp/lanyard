# Host operations

What a host that embeds Lanyard has to keep when it runs its own copies of the migrations, and how to rotate `LANYARD_SECRETS`. The [threat model](threat-model.md) says why each matters.

## Running your own copies of the migrations

A host that sets `lanyard.run_migrations` to false runs the copies it published (`php artisan vendor:publish --tag=lanyard-migrations`) instead. A copy keeps its migration's name, so it takes that migration's place, also in a database that already ran it. Change the copies as you like, but keep these: Lanyard counts on them when requests race.

**Unique indexes**

| Table (`lanyard_` prefix) | Unique on | What it stops |
|---|---|---|
| `sessions` | `handle_hash` | Two IdP sessions for one host session |
| `session_clients` | `(idp_session_id, client_id, (case when security_event_id is null then 1 end))`, an expression index | Two live `sid`s for one session and client (rows owed a logout token are left out, so any number of those) |
| `signing_keys` | `((case when state in ('current', 'next') then state end))`, an expression index | More than one current or one next key, whatever runs at once |
| `event_deliveries` | `(session_client_id, event_id, channel)` | Two logout tokens for one session-client row and event |
| `event_deliveries` | `(event_id, client_id, channel, (case when channel <> 'backchannel' then 1 end))`, an expression index | Two SSF deliveries of one event to one client |
| `event_deliveries` | `jti` | Two deliveries sending the same SET |
| `received_signals` | `(issuer, jti_hash)` | A signal acted on twice (replay) |
| `subjects` | `(sector, user_id)`, `(sector, sub)` | Two subjects for one person in a sector, one subject for two people |
| `grants` | `(user_id, client_id)`, `(client_id, sub)` | The same, per client |
| `consents` | `(user_id, client_id, resource)` | Two consents for one person, client and resource |
| `client_assignments` | `(client_id, group_id)`, `(client_id, user_id)` | A duplicated assignment |
| `group_members` | `(group_id, user_id)` | A duplicated membership |
| `client_claim_groups` | `(client_id, group_id)` | A group named twice for a client |
| `groups` | `name` | Two groups of one name |
| `streams` | `client_id` | Two streams for one client |
| `client_resources` | `resource` | One resource owned by two clients |
| `signal_senders` | `issuer` | Two senders under one `iss` |

The expression indexes are raw SQL in the migrations (SQLite, PostgreSQL and MySQL all take them); their names start from the connection's own table prefix.

**Foreign keys.** Every `client_id` points at `clients` and cascades on delete (codes, access and refresh tokens, session clients, grants, assignments, access requests, claim groups, signal senders, deliveries, streams, resources, consents), so a deleted client leaves nothing that still works. `session_clients` cascades from `sessions` and from `security_events`, `event_deliveries` from `security_events` and `session_clients`, and `group_members`, `client_assignments` and `client_claim_groups` from `groups`. Nothing points at the host's `users` table (user IDs are kept as strings).

**The adapters and the connector.** `lanyard/laravel` (`lanyard-laravel.run_migrations`) keys `lanyard_host_sessions` by `handle_hash`, its primary key. `lanyard/connect` (`lanyard-connect.run_migrations`, `--tag=lanyard-connect-migrations`) keeps `sso_sessions.session_id` and `sso_identities (issuer, sub)` unique.

## Rotating `LANYARD_SECRETS`

`LANYARD_SECRETS` is a comma-separated list of `id:base64-secret`, the current one first, each at least 32 random bytes (`openssl rand -base64 32`), never `APP_KEY`. Everything made with a secret starts with its ID and a `~`, and any listed secret is accepted, so an old one keeps working while it stays in the list.

1. Put a new entry in front: `LANYARD_SECRETS=s2:<new>,s1:<old>`. Deploy it to every server (and `php artisan config:cache` again if the host caches its config). From then on everything new is made with `s2`.
2. Run `php artisan lanyard:keys:rotate`. It encrypts every signing key's private half again under the current secret. It also rotates the signing keys (next becomes current), as the monthly schedule does, which apps already hold in the JWKS.
3. Wait until nothing made with the old secret is still in use:
   - authorization codes, 10 minutes; access tokens, an hour; SETs in the outbox, 24 hours; invitation links, 7 days;
   - refresh tokens (their MAC and their sign-in context), 14 days;
   - IdP sessions' encrypted handles, until each session ends: `keyring.sessions.absolute` (30 days by default) on Keyring, and no fixed limit on `lanyard/laravel`, where a session lives as long as it's used;
   - a receiver's stream authorization header, until the client saves its stream again with its header (through the management API). Nothing encrypts it again by itself.

   To check, look for values that still start with the old ID, for example `s1~`: `lanyard_sessions.encrypted_handle`, `lanyard_refresh_tokens.context` (rows not revoked and not expired), `lanyard_event_deliveries.token`, `lanyard_streams.authorization_header` and `lanyard_signing_keys.private_key`.
4. Remove the old entry and deploy again.

Removing a secret early, as a leak needs: access and refresh tokens made with it are refused, its codes get `invalid_grant`, an invitation it signed no longer matches its invitee, and a value encrypted with it can't be opened, so a refresh in such an IdP session fails, a stream's push or a SET in the outbox fails with an error naming the secret, and `lanyard:sweep` reports each such IdP session every minute and leaves it live (it never signs everyone out over a secret taken out by mistake).

Rotating `APP_KEY` is separate: keep the old key in `APP_PREVIOUS_KEYS` until the Keyring sessions from before are over (Secret rotation, in the threat model).
