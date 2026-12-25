# Host operations

What a host that embeds Lanyard has to keep when it runs its own copies of the migrations, how to rotate `LANYARD_SECRETS` and the signing keys, how to back up and restore, how to get an owner back into the admin console when nobody can act as one (break-glass), and which environments relax which checks. The [threat model](threat-model.md) says why each matters.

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
| `access_review_items` | `(review_id, user_id)` | One person twice in an access review |
| `groups` | `name` | Two groups of one name |
| `streams` | `client_id` | Two streams for one client |
| `client_resources` | `resource` | One resource owned by two clients |
| `signal_senders` | `issuer` | Two senders under one `iss` |

Three are expression indexes, raw SQL in the migrations (SQLite, PostgreSQL and MySQL all take them): `lanyard_session_clients_one_live`, `lanyard_signing_keys_one_current_one_next` and `lanyard_event_deliveries_one_per_client`, with the connection's own table prefix in front only when its `prefix_indexes` is on. The named `lanyard_event_deliveries_one_per_session_client` follows the same rule.

**Foreign keys.** Every `client_id` but `security_events`' (which has none, so an event outlives its client) points at `clients` and cascades on delete (codes, access and refresh tokens, session clients, grants, assignments, access requests, claim groups, signal senders, deliveries, streams, resources, consents, access reviews), so a deleted client leaves nothing that still works. `session_clients` cascades from `sessions` and from `security_events`, `event_deliveries` from `security_events` and `session_clients`, `group_members`, `client_assignments`, `client_claim_groups` and `access_reviews` from `groups`, and `access_review_items` from `access_reviews`. Nothing points at the host's `users` table (user IDs are kept as strings).

**The adapters and the connector.** `lanyard/laravel` (`lanyard-laravel.run_migrations`, `--tag=lanyard-laravel-migrations`) keys `lanyard_host_sessions` by `handle_hash`, its primary key. `lanyard/connect` (`lanyard-connect.run_migrations`, `--tag=lanyard-connect-migrations`) keeps `sso_sessions.session_id`, `sso_identities (issuer, sub)` and `sso_identities (issuer, user_id)` unique.

**Picking up changes made in place.** Before 1.0, a release may change a column or an index inside a create migration itself rather than in a migration of its own (the UTC `dateTime` columns and the new unique indexes in this one; each `UPGRADING.md` lists them). Your published copies don't change with the package, and a copy that already ran doesn't run again. So with `lanyard.run_migrations`, `lanyard-laravel.run_migrations` or `lanyard-connect.run_migrations` false, publish again with `--force` (`php artisan vendor:publish --tag=lanyard-migrations --force`, and the adapter's or connector's tag), which overwrites your copies, then diff them against what you had (`git diff`), put your own changes back, and change a database that's already built to match with a migration of your own.

## Rotating `LANYARD_SECRETS`

`LANYARD_SECRETS` is a comma-separated list of `id:base64-secret`, the current one first, each at least 32 random bytes (`openssl rand -base64 32`), never `APP_KEY`. Everything made with a secret starts with its ID and a `~`, and any listed secret is accepted, so an old one keeps working while it stays in the list.

1. Put a new entry in front: `LANYARD_SECRETS=s2:<new>,s1:<old>`. Deploy it to every server, run `php artisan config:cache` again if the host caches its config, and restart what keeps the old config in memory: queue workers (`php artisan queue:restart`) and Octane (`php artisan octane:reload`). From then on everything new is made with `s2`. On a rolling deploy, where old and new servers answer side by side, first deploy it behind the old one (`s1:<old>,s2:<new>`), so every server can read `s2` before any makes something with it, then move it to the front.
2. Run `php artisan lanyard:keys:rotate --unless-too-soon`. It encrypts every signing key's private half again under the current secret. It also rotates the signing keys (next becomes current), as the monthly schedule does, which apps already hold in the JWKS. If the keys rotated in the last hour, apps may not have the next key yet, so it changes nothing and says when to run it again.
3. Wait until nothing made with the old secret is still in use:
   - authorization codes, 10 minutes; access tokens, an hour; SETs in the outbox, 24 hours; invitation links, 7 days;
   - refresh tokens' MACs, `lanyard.refresh_tokens.ttl` (14 days by default); their sign-in context is copied unchanged to each token a refresh makes, so it lasts as long as the chain, which is as long as its IdP session;
   - IdP sessions' encrypted handles, until each session ends: `keyring.sessions.absolute` (30 days by default) on Keyring, and no fixed limit on `lanyard/laravel`, where a session lives as long as it's used;
   - a receiver's stream authorization header, until the client deletes its stream and makes a new one with its header (the management API has no update: a POST while a stream exists answers 409). Deleting cancels the SETs owed to it, and the new stream has a new `stream_id`. Nothing encrypts the header again by itself.

   To check, look for values that still start with the old ID, for example `s1~`: `lanyard_sessions.encrypted_handle`, `lanyard_refresh_tokens.context` (rows not revoked and not expired), `lanyard_event_deliveries.token` (pending rows; delivered and failed ones keep it until `lanyard:prune`, 168 hours), `lanyard_streams.authorization_header` and `lanyard_signing_keys.private_key`.
4. Remove the old entry and deploy again.

Removing a secret early, as a leak needs: access and refresh tokens made with it are refused, its codes get `invalid_grant`, an invitation it signed no longer matches its invitee, and a value encrypted with it can't be opened, so a stream's push or a SET in the outbox fails with an error naming the secret. Worst, every IdP session whose handle it encrypted can't be checked: redeeming a code or refreshing in it answers a 500 at the token endpoint, at every app, until the host session ends, and `lanyard:sweep` reports each such session every minute and leaves it live (it never signs everyone out over a secret taken out by mistake). The people in those sessions have to sign out at the IdP, or the host end their sessions, before they can sign in to an app again.

Rotating `APP_KEY` is separate: keep the old key in `APP_PREVIOUS_KEYS` until the Keyring sessions from before are over (Secret rotation, in the threat model).

## Signing keys

Lanyard signs ID tokens, logout tokens and SETs with keys of its own, in `lanyard_signing_keys`, their private halves encrypted under `LANYARD_SECRETS`. The JWKS (`lanyard.jwks`, `/oidc/jwks` by default) publishes the next key, the current one and those retired lately, with `Cache-Control: max-age=3600`, so an app may go on using its copy for an hour. `select kid, state, retired_at from lanyard_signing_keys` shows which is which.

**Rotating them.** The schedule runs `php artisan lanyard:keys:rotate --unless-too-soon` monthly: the next key becomes current, the current one is retired, and a new next key is made. A retired key stays in the JWKS for `LANYARD_RETIRED_KEY_RETENTION_HOURS` (a week), and the first rotation after that drops it. To rotate sooner, run the same command. It changes nothing while the next key has been in the JWKS for less than an hour, and says when to run it again: an app that cached the JWKS before the next key was in it, and doesn't fetch it again for a `kid` it doesn't know, would refuse what that key signs. Without `--unless-too-soon` it rotates at once.

**Revoking a key that may have leaked.**

1. Run `php artisan lanyard:keys:revoke <kid>`. The key is deleted: it leaves the JWKS, nothing signs with it again, and no `id_token_hint` it signed is accepted. A current key is replaced by the next one, which apps already have, and a current or next key gets a new next key in its place. SETs it signed that are still waiting go out signed again with the current key. The command prints the keys the JWKS now publishes, and the audit log gets a `signing_key_revoked` row.
2. Tell every app to fetch the JWKS again now. Until its copy expires, an hour at most, an app accepts ID tokens and logout tokens forged with the revoked key: whoever holds it can sign in there as anyone, or sign people out.
3. Find out how it leaked. A private half is stored encrypted, so it leaks with the database and `LANYARD_SECRETS` together, or from a running server, and then every key in the table did. `APP_KEY` did too if it leaked from a running server, or with the database where the host keeps `LANYARD_SECRETS` beside `APP_KEY`, as one `.env` holding both does, and every copy of it. In that case, in this order:
   - Put a new secret in front (Rotating `LANYARD_SECRETS`, above), revoke the next key first, so its replacement is made under the new secret, then the current one, which that replacement takes over from, then each retired one. If `APP_KEY` leaked, rotate it as well, the old key in `APP_PREVIOUS_KEYS` for now, since Keyring and your app still read what they encrypted under it.
   - Sign everyone out, as Restoring an older backup does (below).
   - If `APP_KEY` leaked, take from everyone each second factor whose secret the database keeps under it. With lanyard/keyring that's every authenticator app, whose secret Keyring encrypts with it, and every set of recovery codes, which are keyed under it and stop working once it is out anyway: `AuthenticatorChanges::forceRemoveFactor($user, 'totp')`, then `forceRemoveFactor($user, 'recovery')`, each person signed out everywhere and their tokens revoked before each round, until a round removes nothing, as Break-glass resets someone's sign-in methods (below). Keyring emails each person about what went, and whoever is left with no second factor can add one when they next sign in, and must where the host or an app requires one. Passkeys and security keys stay, as only their public halves are stored. But with a password cracked from the database and a code from a leaked authenticator app, whoever holds it could have signed in and added one, so go through those added since it may have leaked (the `keyring_authenticators` rows whose `factor` is `passkey` or `security-key`, by `created_at`) and reset the sign-in methods of anyone who didn't add theirs.
   - Have everyone choose a new password, since the database holds every password's hash. With lanyard/keyring, `Keyring::requirePasswordChange($user, $reason)` for each person holds them until they do, and a sign in to an app waits on it. Until its owner changes it, a password cracked from the database still signs in, which is enough for an account with no passkey or security key, so ask everyone to do it soon.
   - Take the old secret out as a leak needs, only now that everyone was signed out, so no live IdP session is left whose handle it encrypted (above: the token endpoint answers those with a 500, and `lanyard:sweep` can't end them). The new current key went into the JWKS moments before, so an app that doesn't fetch the JWKS again for a `kid` it doesn't know refuses its ID tokens until its copy expires.
   - Last, if `APP_KEY` leaked, take the old key out of `APP_PREVIOUS_KEYS`: while it is listed, Laravel still accepts what was signed or encrypted with it, so whoever holds it can forge signed links (Keyring's email verification and "this wasn't me" links among them), cookies and Keyring's bearer tokens. It comes out once no session from before is left (the sign-out saw to that), once your app has saved again what it encrypted under it, and once the second factors whose secrets leaked with it are gone (above).

   A database that leaked without `LANYARD_SECRETS` leaks no signing key, but it still holds every password's hash: have everyone choose a new password, as above. If `APP_KEY` leaked with it, say in a copy of an `.env` while `LANYARD_SECRETS` is kept apart, every authenticator app's secret can be read too, so do what the list does for a leaked `APP_KEY`, in its order: rotate `APP_KEY`, the old key in `APP_PREVIOUS_KEYS`; sign everyone out; take every authenticator app and set of recovery codes from everyone, and check the passkeys and security keys added since; hold everyone for a new password; and last, take the old key out of `APP_PREVIOUS_KEYS`.

## Backing up and restoring

**What to back up.** One dump of the database, taken in one transaction (`pg_dump` takes one; pass `mysqldump` `--single-transaction`), since rows in one table point at rows in another: every `lanyard_` table (under your `lanyard.table_prefix`), `lanyard_host_sessions` on lanyard/laravel, `sso_sessions` and `sso_identities` where an app uses lanyard/connect, and Keyring's tables and your own beside them. Keep the secrets that open it with your other secrets, never beside the dump:

- `LANYARD_SECRETS` as it was when the dump was taken. Every value made with a secret names it, and one whose secret is no longer in the list can't be read: the signing keys, the IdP sessions' handles, refresh tokens, streams' authorization headers. To restore a dump from before a rotation, put its secret back in the list behind the current one.
- `APP_KEY`, with `APP_PREVIOUS_KEYS`: Keyring's session handles are an HMAC under it, and Keyring and your app encrypt with it. A dump from before a rotation needs its key in `APP_PREVIOUS_KEYS`.

Export the audit log regularly too, more often than you dump the database, and keep the export off the box (`AuditLog::export()` as JSON Lines, or your console's export): a restore loses the rows written since its dump, and the export is how you know what to do again. Copy Keyring's security log (`keyring_events`) off the box on the same schedule if you can: the dump brings back that log as it was, so without a copy nothing shows who changed a password, an email address or a sign-in method, or signed out a device, after it.

**What a restore brings back.** Everything as it was at the dump:

- revoked signing keys, in the JWKS and signing again (a revoked current key as the current one);
- revoked access and refresh tokens and ended IdP sessions, so an app holding one of those tokens can use it again;
- an offboarded person's groups, assignments, consents and admin roles, and everything else taken away since: a removal (`member_removed`, `unassigned`, `group_deleted`, `claim_group_removed`, `admin_role_revoked`, `consent_withdrawn`, `stream_removed`, `signal_sender_removed`), an activation ended early (`admin_role_ended`), a setting turned off (`client_settings_changed`: an app no longer `first_party` skips consent again, one no longer given `refresh_tokens` gets them again), a claim mapping changed or removed (`client_claim_mapped`: a claim no longer released to an app is released again), an app closed to access requests (`client_requestable_set`) open to them again, a minimum raised or applied (`client_minimum_set`, `group_minimum_set`, `minimum_applied`), an app closed to all but those assigned (`client_access_set`), an expiry brought forward (`member_expiry_set`, `assignment_expiry_set`), a client's old secret (`client_secret_rotated`), a retired client (`client_retired`);
- your own rows: a password changed since is the old one again, and so is an email address, so whoever controls the old mailbox can reset the password through it; with lanyard/keyring a sign-in method removed since (by a `factors_reset`, or by its owner) is back, a device signed out since is known again, and trusted again if it was (`keyring:sign-out --all` leaves trusted devices as they are), and a recovery code used since works again.

It loses what came after: the audit rows, clients registered, and the subjects made since, so someone whose first sign in to an app came after the dump gets a new `sub` there, and the app sees a new person.

**Restoring an older backup**, before anyone signs in:

1. Run `php artisan down`, and stop the queue workers and the scheduler.
2. Restore the dump, with the secrets it needs (above).
3. Revoke again each key the export shows revoked since the dump (a `signing_key_revoked` row, its `kid` in `details`): `php artisan lanyard:keys:revoke <kid>`. Then tell the apps, as for a leak.
4. Sign everyone out: `php artisan keyring:sign-out --all --force`. Every Keyring session ends, and with each its IdP session: every access and refresh token issued in it is revoked, a code given out in it redeems nothing, and each app is owed a logout token. Every token of a person is issued in an IdP session, so none is left live. lanyard/laravel has no such command: clear your session store and your users' `remember_token`, set `ended_at` to the Unix time on every row of `lanyard_host_sessions` where it is null, and run `php artisan lanyard:sweep`, which ends the IdP session on each.
5. Do again the rest of what the export has since the dump, in the order it has it, through your console or the API that made it. Above all those that took something away, which the restore undid (above): offboard each `person_offboarded` again (`Offboarding::offboard()`), make each removal again, end again each activation an `admin_role_ended` row ended early (`ended` is `early` in its details), turn each setting off again, set each claim mapping, request setting, minimum, access and expiry again, give each `client_secret_rotated` client a new secret, retire each `client_retired` client, and reset again the sign-in methods of each person with a `factors_reset` row. If a leak was answered since the dump, answer the leak again (Revoking a key that may have leaked, above): the dump needed the leaked secret or key back in `LANYARD_SECRETS` or `APP_PREVIOUS_KEYS`, it brings back the second factors taken then, and the password holds placed then are gone, with no row in the export to show them. Rows that only record something (`signed_in`, `refresh_token_reused`, `signal_received`, `logout_delivered`, `logout_failed`, `audit_exported`) need nothing, a consent given since is asked for again at the next sign in, and activations (`admin_role_activated`, `break_glass_activated`) are made again by whoever needs one. On your side, the restored security log shows nothing after the dump either (unless you kept a copy, above), so ask everyone, or everyone those changes may concern, to change again a password or an email address they changed since, remove again a sign-in method they removed, sign out again a device they signed out, and make new recovery codes if they used one.
6. Run `php artisan up`, and start the workers and the scheduler: they send the logout tokens.

## Break-glass

When nobody can act as an owner in the admin console: the only owners lost their second factor, say, or nobody is eligible to be one any more. Whoever can run artisan on the host can already do anything Lanyard can (the threat model's "Operators and approvals"), so the way back in starts there, and the audit log keeps each part of it. For the person who'll be the owner, in this order:

1. See who may be an owner: `php artisan lanyard:admin list`. If they aren't eligible to be one, make them eligible: `php artisan lanyard:admin grant <login> owner` (an `admin_role_granted` row with no actor). It refuses someone the host no longer lets sign in (`SignInGate`).
2. If they lost their second factor, reset their sign-in methods with your host's own reset, after checking it's them asking, outside Lanyard (in person, or on a call you made): whoever has their password adds the next second factor once the methods are gone. With lanyard/keyring that's every method but the password, through Keyring's `AuthenticatorChanges::forceRemoveAll()`, with the person signed out everywhere (`HostSessions::signOutEverywhere()`) and their tokens revoked (`Revocations::ofPerson()`) before each round, until a round removes nothing, as lanyardphp/server's `php artisan factors:reset <login> --reason="…"` does.
3. They sign in with their password and add a second factor.
4. Make them an owner for an hour: `php artisan lanyard:break-glass <login> --reason="…"`. It needs the owner eligibility above, skips the console's check for a recent verification, writes `break_glass_activated` with the reason, and logs an alert; an admin console shows it to every admin while it lasts (an active `AdminRole` from `AdminRoles::all()` whose `breakGlass` is true). It signs nobody in: they sign in to the console as always, and lanyardphp/server's asks for a second factor and a recent verification.
5. In the console, fix what locked everyone out, and make a second person eligible to be an owner, so one lost phone can't do it again. The hour ends on its own, and nothing of it is left after.

On lanyardphp/server, [its operations guide](https://github.com/lanyardphp/server/blob/main/docs/operations.md#break-glass) gives these commands for Docker and for a server of your own. The threat model ("The server's admin console") says what break-glass leaves open.

## Which environments relax which checks

Three checks are relaxed outside production, and each names its own environments on purpose: each is relaxed only where it has to be, and none of them for an `APP_ENV` a host might deploy (`production`, `staging`, anything else).

| Check | Relaxed under | Why there, and not elsewhere |
|-------|---------------|------------------------------|
| `lanyard/connect`'s https requirement for the provider's issuer and endpoints (`HttpsRequirement`), and Lanyard's own https checks on issuers and registered URIs | `local`, `testing` | The packages' convention: a provider on plain http only runs on a developer's machine or as a fake in a test suite. Not `e2e`: that's lanyardphp/server's own environment name, which no package knows, and the server doesn't install connect (the test relying party, which does, runs as `local`). |
| The session cookie's `Secure` flag and `__Host-` name (lanyardphp/server's `api/config/session.php`; `SESSION_SECURE_COOKIE` overrides it) | `local`, `e2e` | Both are served to a real browser over plain http (Valet's `http://lanyard.test`, the browser tests' `tests/e2e/serve.sh`), where Safari keeps no `Secure` cookie even on `localhost`. Not `testing`: Laravel's test client sends cookies whatever their flags, so PHPUnit runs with the production cookie (`StarterCookiesTest` pins it under `testing` too). |
| A catch-all `TRUSTED_PROXIES` (`*`, `**`, a `/0` range), which otherwise stops the app booting (`AppServiceProvider::trustProxies()`) | `local` | Only a developer's machine sits behind a proxy whose hops nobody bothered to name (`tailscale serve`, Herd, Valet). The browser tests and PHPUnit have no proxy in front, so allowing it there would only hide a misconfiguration the check exists to catch. |

Aligning them would mean relaxing a check where nothing needs it (a catch-all proxy under `testing`, a non-Secure cookie under PHPUnit), so they stay as they are. A host that needs plain http elsewhere sets `SESSION_SECURE_COOKIE=false` explicitly rather than reusing one of these environment names.
