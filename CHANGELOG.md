# Changelog

The five packages (`lanyard/lanyard`, `lanyard/keyring`, `lanyard/laravel`, `lanyard/directory`, `lanyard/connect`) are released together, at one version. This changelog covers them; the server's is lanyardphp/server's. The versions are semantic, as 0.x versions are: a patch version fixes and keeps what [`docs/public-api.md`](docs/public-api.md) lists, while a minor version adds and, before 1.0.0, may also remove or break a part of it, which its `UPGRADING.md` section says ([RELEASING.md](RELEASING.md#deprecations)). Security fixes go into the newest minor version ([SECURITY.md](SECURITY.md)). `UPGRADING.md` in `lanyard/lanyard` and `lanyard/connect` says what each version asks of a host or an app.

## Unreleased

### `lanyard/lanyard`

- Before the first `lanyard:keys:rotate`, the token endpoint answers `server_error` (500, JSON as RFC 6749 5.2 says, whatever the client accepts) and the authorization endpoint shows its error page (or the frontend's), never sending the browser on to a redirect URI nothing has checked. Both used to answer with the host's page for an uncaught exception. The missing key is still reported, as the new `Lanyard\Signing\NoCurrentSigningKey`, which `SigningKeys::current()` now throws (a `RuntimeException`, as before). League's errors at the token, revocation and authorization endpoints are `no-store`, as the endpoints' other answers are.
- Admin roles can be held standing: with `admin.standing_roles` on (`LANYARD_ADMIN_STANDING_ROLES=true`), a grant is active until it's revoked, with nothing to activate, and `activate()` and `lanyard:break-glass` refuse. It's off by default, so roles stay just in time. `AdminRole::$standing` says which a role is, and `lanyard:admin list` shows a standing role as `standing`. The README's "Admin roles" says what standing roles give up.

### `lanyard/keyring`

- The adapter's `StatusResponse` carries on after a `second-factor-skipped` status as it does after `authenticator-added`: an invitation Lanyard kept for the guest goes out as `continue` in the data, in place of the one the host gave, once. It's the status lanyardphp/server answers with where a second factor is optional and someone skips it, so an invitation opened before registering is still where they land.

## 0.2.0 (2026-12-26)

0.2.0, the first release. 0.1.0 named an internal line, which `main` carried from 2026-11-24, and was never published, so 0.2.0 is the first version anyone can install: each package's first list is what it offers, and the list after it what changed since that line, which `UPGRADING.md` says how to take.

### `lanyard/lanyard`

- An OpenID Connect provider inside an existing Laravel app, on its own OAuth stack (league/oauth2-server, its own tables, keys and routes), so a host's Laravel Passport keeps working beside it.
- Authorization code with PKCE (S256), ID tokens, userinfo, discovery, and signing keys rotated on a schedule; `prompt=none`, `max_age`, `acr_values` and the `claims` parameter; a different `sub` for each app by default.
- RP-initiated and back-channel logout, the logout tokens delivered from the queue and retried.
- Access governance: groups, who may use which app, access requests, expiry, minimum assurance levels for the provider, an app or a group, claims mapped from the user model, a `groups` claim, and a launcher listing the apps a person may open.
- Opt-in: refresh tokens with reuse detection, public clients, revocation (RFC 7009).
- Opt-in: Shared Signals, an SSF 1.0 transmitter sending CAEP events (push and poll), and a receiver for signals from senders you register.
- Opt-in: tokens for agents at your apps' MCP servers: resource indicators, introspection (RFC 7662), consent, client ID metadata documents.
- A shared conformance suite an adapter runs against itself.

Since the 0.1.0 line:

- `docs/public-api.md` lists what the five packages offer: the classes and members not marked `@internal`, config keys and their defaults with the env vars they read, routes with their default paths, commands and their options, tables with their columns and indexes, and the values they store or send (audit actions and export columns, Keyring security-log types, scopes and the discovery document). A patch version keeps it, and a minor version changes it only as its `UPGRADING.md` says. `bin/ci/lint` holds it to the code.
- `docs/host-operations.md` has runbooks for the signing keys (rotating them, and revoking one that may have leaked: where `APP_KEY` leaked with the database, as it does where the host keeps `LANYARD_SECRETS` beside it, or can in a copy of an `.env` where `LANYARD_SECRETS` is kept apart, `APP_KEY` is rotated and every authenticator app and set of recovery codes goes from everyone; after any leak of the database everyone chooses a new password) and for backing up and restoring a host: what to back up and where to keep its secrets, what a restore of an older backup brings back, and what to do then, the app down to all but the browser that opened `php artisan down --with-secret`'s link: revoke keys again, sign everyone out, and do again what the restore undid (offboardings, removals, settings turned off, minimums raised, factors reset, a leak answered) from an audit export kept off the box.
- The threat model covers the server's admin console: the gate in front of its routes, its fresh checks, roles, access reviews, break-glass, resetting someone's sign-in methods, offboarding and the audit log, each with what it leaves open. `docs/host-operations.md` has the break-glass procedure, and no longer has a section on the app's Content Security Policy, which the server's web server now sends, always enforced.
- `docs/connecting-apps.md` says how an app connects: a Laravel app with `lanyard/connect`, any other OpenID client (discovery, registration, PKCE and client authentication, the subject per app, `acr` and `amr`, scopes and claims, refresh tokens, RP-initiated and back-channel logout) and an MCP client, by a client metadata document or registered. `docs/adapters.md` sets `lanyard/keyring`, `lanyard/laravel` and an adapter of your own side by side, with the contracts yours implements and `ProtocolConformance` to test it.
- An audit log in its own table, `audit_events` (`php artisan migrate`): governance changes, app sign ins (with `acr` and `amr`), refresh tokens used twice, signals received, logout tokens delivered or given up on, and consent given or withdrawn, with who did each, by ID. `Lanyard\Audit\AuditLog` reads it a page at a time and exports it as CSV or JSON Lines, filtered by action, person, app (or any of several), group or time; `lanyard:prune` deletes rows past `audit.keep_for` (365 days).
- `TokenIssued` carries the code's `acr` and `amr`; `ConsentGiven` and `ConsentWithdrawn` are new events.
- `AuditLog` names the audit actions no event names (`AuditLog::SIGNED_IN`, `CONSENT_GIVEN` and the rest), so code reading the log needn't reach into its internal listener.
- The audit log also records clients registered and their settings changed, security event streams set or removed, signing keys rotated or revoked and signal senders saved or removed, through the new `ProviderChanged` event; the API calls behind them take who made the change (`?string $actorId = null`).
- `Clients::applySettings()` and `Groups::applySettings()` change several settings in one transaction, with "apply now"; `lanyard:client`, `lanyard:client-settings` and `lanyard:group` use them.
- Apply now for a minimum level is in the audit log as `minimum_applied`, by whoever applied it, also when the level was already set; `lanyard:apply-minimum` writes one by nobody. The row comes before the logout tokens apply now sends, and so do the rows of a client's settings changed in the same call, which used to come after them. Apply now for a client or group with no minimum of its own is refused (`min_acr`): it used to sign people out with no minimum to meet, a group's every member out of every app.
- `Clients::retire()` retires a client for good, with the time in the new column `clients.revoked_at` (`php artisan migrate`): every code and token that works there revoked, its resources given up, a logout token for each live session there, its stream removed with what it was still owed, and its ID never registered again. `Clients::rotateSecret()` makes a confidential client a new secret, shown once, and `Clients::all()` lists clients by kind.
- `Consents::peopleAllowing()` counts the people who allowed each client, by client ID.
- Admin roles held just in time: an owner, an app admin or an access admin, over everything or one group or app, made eligible with `lanyard:admin` (or `Lanyard\Admin\AdminRoles`), activated for at most four hours with a reason, ended at their time, and checked by `AdminRoles::allows()`. They live in a new table, `admin_roles` (`php artisan migrate`). `lanyard:break-glass` makes an eligible owner one for an hour from the shell. Each change dispatches the new `Lanyard\Events\AdminRoleChanged` event, which the audit log records.
- `AuthenticationRequests::clientFor()` gives the client of the authorize request a person was sent away from to sign in or confirm it's them, as stored, so those pages can name the app.
- Access reviews: `Lanyard\Access\AccessReviews` reviews a group's members or an app's people once, until a deadline (14 days by default). The reviews live in two new tables, `access_reviews` and `access_review_items` (`php artisan migrate`). The people are fixed at the start with their last sign in, and each is kept or removed once, a removal with a reason and signed out of what they lost as any removal is; nobody decides on their own access, and from the deadline on the unanswered are kept. Each start and decision dispatches the new `Lanyard\Access\Events\AccessReviewChanged` event, which the audit log records (`review_started`, `review_decided`), and the removal is in the log too, with the review's ID. `Members::removeById()` and `Assignments::unassignPersonById()` are now public.
- `Lanyard\Reports\AppUsage` reports how each app is used: the people who signed in to it, the first and the latest sign in, and how many signed in there in the last 30 days. Only a sign in with an ID token counts, and someone who lost access since still does.
- `Members::setExpiry()` and `Assignments::setPersonExpiry()` give a membership or a person's own assignment a new end, or none, without renewing one the sweep has ended; each is in the audit log (`member_expiry_set`, `assignment_expiry_set`).
- `PersonChanged` is a new event for a change about a person, which the audit log records: an address invited (`person_invited`), by an ID of the invitation link, never the address; a person's sessions ended (`sessions_ended`, one or all); their account unlocked (`account_unlocked`, with the kinds of sign-in method unlocked); their sign-in methods reset (`factors_reset`, with the kinds removed and the admin's reason); a person offboarded (`person_offboarded`, with the admin's reason) or enabled again (`person_enabled`).
- `Lanyard\People\Offboarding::offboard()` offboards someone in one call: signed out everywhere, every code and token revoked, and every group, assignment, consent and admin role taken and every waiting access request denied, each in the audit log by whoever did it. Deleting a user revokes their admin roles too.
- The monthly key rotation (`lanyard:keys:rotate --unless-too-soon`) waits until the next key has been in the JWKS for as long as relying parties may cache it (an hour), so a rotation from the console just before doesn't promote a key they may not have. `SigningKeys::rotateUnlessTooSoon()` checks it under the rotation's lock and throws `RotationTooSoon` until then.
- `Lanyard\Health\Readiness` answers a load balancer's readiness probe: 200 while the database, the cache and a current signing key work, 503 when one doesn't, with the scheduler's heartbeat (left by `lanyard:sweep`) reported as `ok` or `late` without deciding it.
- A frontend of the host's own, such as a single-page app on the same site, can show the consent, no-access, logout and error pages: with `interactions.frontend` set, Lanyard sends the browser there with a short-lived handle, and the app reads the page and sends the person's answer through two JSON routes. Lanyard's own pages stay the default. `Lanyard\Testing\ProtocolConformance` runs against such a host too, reading and answering each page through its handle.
- A step-up the host can't make (`Assurance::stepUp()` throws the new `CannotStepUp`) sends the client `access_denied` instead of leaving the person on an error page at the provider.
- `lanyard:keys:rotate --if-missing` makes the first signing keys only when there are none yet, so a deploy can run it every time without rotating them.
- Classes that are how the packages work rather than what they offer (controllers, commands, middleware, responses, listeners, the OAuth server's grants, entities and repositories, the adapters' implementations and helpers) are marked `@internal` in all five packages, and so are the constructors the container calls; `UPGRADING.md` lists them. A test fails when a public class's public signature names an internal one.

### `lanyard/keyring`

- The adapter for an app that signs in with Keyring (`keyring/keyring` `^0.8.2`): its sessions, assurance levels and step-up, signing out everywhere, credential changes, and governance changes in Keyring's security log.

Since the 0.1.0 line:

- A new minor version of Keyring comes with a new minor version of all five packages, as the README now says (this release requires `keyring/keyring` `^0.8.2`).
- Answers Lanyard's new `SignInGate` from `Keyring::allowSignInWhen()`, so someone the app turns away can't hold an admin role.
- A new end for someone's membership or assignment goes in their security log, off their activity list, as the other changes to their access do.
- Adding an emailed code no longer sends someone on to the page they were sent from to add a second factor: the code isn't one, so they were only sent back, and the page lost its "added" message. The page waits for a method that is a second factor.
- Requires `keyring/keyring` `^0.8.2`, which fixes GHSA-w55q-fgxg-w3gg (a sign-in method added from a stolen session or password could approve account changes at once), and so Laravel 13.46.0 and Keyring's three new migrations. A password reset that takes off a key added within the week, as 0.8.2 does, reports it as a credential-change `delete`.
- `auth_time` is when the oldest verification behind `amr` was proved, as Keyring's step-up docs say, which an identity provider's sign in may put before Keyring checked it; before, it was when Keyring checked it. With `max_age`, `acr`, `amr` and `auth_time` count only what was proved since its moment, so `auth_time` is never before it, and a verification that can't say when it was proved counts for nothing. Where Keyring asks the level and the `max_age` in turn (an account that can't prove the level afresh), `acr` stands on what still counts toward the level, as Keyring's step-up lets it through, so the code meets the client's minimum level, and `amr` names only what was proved since the moment, so every method in it was proved at or after `auth_time` and such a code can say `aal2` with `otp` alone and no `mfa`.
- A password removed (`DELETE /user/password`, or `PasswordChanges::forceRemove()`) goes to apps with a stream as a CAEP credential-change, `password` `delete`.
- A step-up Keyring refuses with a 403 (nothing the account counts on can confirm it, an impersonation, or no enrollment page) sends the client `access_denied`, where Keyring's 403 page used to show.

### `lanyard/laravel`

- The adapter for an app on Laravel's own auth (Breeze, Fortify, or code of its own on the session guard): its sign ins and sign outs as host sessions, `acr`, `amr` and `auth_time` from what the app says was proved, with hooks for Fortify's two-factor login and `laravel/passkeys`.

### `lanyard/directory`

- An opt-in directory API: an app looks up the names and email addresses of the people who signed in to it, and invites people by email, without learning whether an address has an account.

### `lanyard/connect`

- The app side, for any OpenID provider: sign in with PKCE, back-channel logout, step-up, security events (CAEP), tokens for an MCP server, and the directory with a Lanyard IdP. Tested against Lanyard, Keycloak and authentik.
- Beside the app's own login: an SSO button, a local account linked to its SSO identity (by the person, after confirming their password; automatic linking only on a verified email from a trusted provider, off by default), and SSO required per email domain, which closes the password login, reset and registration for that domain.

Since the 0.1.0 line:

- A password reset disconnects identities only for a user of the connector's user model and table: a reset on another user table's broker (an admins table, even of a subclass of the user model) no longer disconnects the identities, and ends the sessions, of the user with the same ID. With `users.subject_column`, it no longer fails on a table without the column.
- Its controllers, command, user providers, password brokers and helpers, and the constructors the container calls, are marked `@internal` (`UPGRADING.md` lists them).

### `lanyard/starter-kit`

Not released: the 0.1.0 line's starter kit is now lanyardphp/server, the standalone identity provider, released from its own repository, with its changes in [its changelog](https://github.com/lanyardphp/server/blob/main/CHANGELOG.md).
