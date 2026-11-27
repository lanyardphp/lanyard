# Changelog

The five packages (`lanyard/lanyard`, `lanyard/keyring`, `lanyard/laravel`, `lanyard/directory`, `lanyard/connect`) and the starter kit (`lanyard/starter-kit`) are released together, at one version, so this one changelog covers them. Before 1.0 a minor version may break things; `UPGRADING.md` in `lanyard/lanyard` and `lanyard/connect` says how to move to it.

## Unreleased

### `lanyard/lanyard`

- An audit log in its own table: governance changes, app sign ins (with `acr` and `amr`), refresh tokens used twice, signals received, logout tokens delivered or given up on, and consent given or withdrawn, with who did each, by ID. `Lanyard\Audit\AuditLog` reads it a page at a time and exports it as CSV or JSON Lines, filtered by action, person, app (or any of several), group or time; `lanyard:prune` deletes rows past `audit.keep_for` (365 days).
- `TokenIssued` carries the code's `acr` and `amr`; `ConsentGiven` and `ConsentWithdrawn` are new events.
- The audit log also records clients registered and their settings changed, security event streams set or removed, signing keys rotated or revoked and signal senders saved or removed, through the new `ProviderChanged` event; the API calls behind them take who made the change (`?string $actorId = null`).
- `Clients::applySettings()` and `Groups::applySettings()` change several settings in one transaction, with "apply now"; `lanyard:client`, `lanyard:client-settings` and `lanyard:group` use them.
- `Clients::retire()` retires a client for good: every code and token that works there revoked, its resources given up, a logout token for each live session there, its stream removed with what it was still owed, and its ID never registered again. `Clients::rotateSecret()` makes a confidential client a new secret, shown once, and `Clients::all()` lists clients by kind.
- `Consents::peopleAllowing()` counts the people who allowed each client, by client ID.
- Admin roles held just in time: an owner, an app admin or an access admin, over everything or one group or app, made eligible with `lanyard:admin` (or `Lanyard\Admin\AdminRoles`), activated for at most four hours with a reason, ended at their time, and checked by `AdminRoles::allows()`. `lanyard:break-glass` makes an eligible owner one for an hour from the shell. Each change is in the audit log.
- `AuthenticationRequests::clientFor()` gives the client of the authorize request a person was sent away from to sign in or confirm it's them, as stored, so those pages can name the app.
- `Members::setExpiry()` and `Assignments::setPersonExpiry()` give a membership or a person's own assignment a new end, or none, without renewing one the sweep has ended; each is in the audit log (`member_expiry_set`, `assignment_expiry_set`).

- `PersonChanged` is a new event for a change about a person, which the audit log records: an address invited (`person_invited`), by an ID of the invitation link, never the address; a person's sessions ended (`sessions_ended`, one or all); their account unlocked (`account_unlocked`, with the kinds of sign-in method unlocked); a person offboarded (`person_offboarded`, with the admin's reason) or enabled again (`person_enabled`).
- `Lanyard\People\Offboarding::offboard()` offboards someone in one call: signed out everywhere, every code and token revoked, and every group, assignment, consent and admin role taken and every waiting access request denied, each in the audit log by whoever did it. Deleting a user revokes their admin roles too.

### `lanyard/keyring`

- Answers Lanyard's new `SignInGate` from `Keyring::allowSignInWhen()`, so someone the app turns away can't hold an admin role.
- A new end for someone's membership or assignment goes in their security log, off their activity list, as the other changes to their access do.
- Adding an emailed code no longer sends someone on to the page they were sent from to add a second factor: the code isn't one, so they were only sent back, and the page lost its "added" message. The page waits for a method that is a second factor.

### `lanyard/starter-kit`

- With `BREACHED_PASSWORD_CHECK=true`, the check at sign in asks the `UncompromisedVerifier` bound when someone signs in, so one bound in another provider's `boot()` is used too.
- Its tests run on PHPUnit 13, and ParaTest is a dev dependency, so `php artisan test --parallel` runs them in parallel.
- Lanyard's design: a cool ground with ink and paper, one blue for what's verified, current or focused; Geist, Funnel Display for headings and JetBrains Mono, served from the app's own origin; Lanyard's mark and favicon in place of the key. A test holds the colours to WCAG AA contrast in both themes.
- Buttons are 38 px with a 44 px size for touch; fields, checkboxes and every control show keyboard focus as a blue outline; status tags come in two kinds, plain and "on". New components for the pages to come: a table that scrolls in its own labelled region, tabs and filter chips as links marked with `aria-current`, a dark "on the wire" strip, a textarea and a copy button. Settings uses the tabs, and its theme switch is a pill of three icon buttons. With reduced motion, one rule finishes every transition and animation at once.
- Nothing is red, amber or green any more. A refused field says why in ink words after a glyph, and is marked `aria-invalid` and described by that message; notices are ink on paper; the security page's assurance is a plain tag for one factor and an "on" tag for two; buttons for actions that can't be undone are outline buttons whose confirmation says what happens. Shield icons are gone.
- New layouts. A person's own pages have a header instead of the sidebar: the app's name beside its initial, links to their apps, security and agents with the open one marked `aria-current`, the theme switch and their menu; breadcrumbs are gone. The sign-in pages put the same name and theme switch above a plain card and "Runs on Lanyard" below it, and only the login page stands on a field of the mark's arches. Pages under `admin/` get an admin layout: Lanyard's mark and the host in the header, a grouped nav from the shared `adminNav` prop beside the page, which opens as a sheet on a phone.
- The admin console starts at `/admin`. Every page wants a second factor, a verification from the last 15 minutes and an admin role active now: someone eligible with none active is sent to `/admin/activate`, which lists the roles they may take, and anyone else gets a 403. Each console route that changes something names the ability it needs, checked over the group or app it names (`App\Admin\ConsoleAuthorizer`). The header shows each active role with its end, the nav only what the admin's roles reach, and every admin page says so while an owner is activated from the shell (`lanyard:break-glass`).
- The console lists the apps at `/admin/apps`: each with its kind, minimum level, who may use it, how it hears that someone signed out and when someone last signed in, with a chip for each kind (confidential, public with PKCE, metadata document, retired). Beside the list are the access requests waiting for the admin and the signing key in use. Agents (`/admin/agents`) lists the apps known by their metadata document, each with how many people allowed it. "Add app" shows to an owner or an app admin over every app.
- Each app has a page in the console (`/admin/apps/{id}`), with tabs for an overview, who may use it, how people sign in to it, logout and signals, and its activity. "Add app" registers one, which nobody may use until an access admin opens it. The access tab sets who may use it and whether others may ask; the sign-in tab its minimum level (applied at once if asked), its launcher link, refresh tokens and whether people are asked to consent. Each setting is checked against the admin's roles on its own: who may use an app is an access admin's, whether people consent an app admin's over every app. "Make a new secret…" shows the secret once, in the response that made it, never in the session or the browser's cache; "Retire app…" says what retiring ends. Each change names the admin in the audit log.
- Signing in asks for the work email first: Continue shows the password field on the same form, and nothing is sent before the person signs in, so no account is looked up. The page and its second step say which app it's for (an agent known by its metadata document by that document's host), and an app's step-up says the app needs a recent check. Without open registration or an allowed domain, the page tells people to ask their admin for an invite. `APP_NAME` defaults to Lanyard, and the welcome page no longer links to keyring-example's code.
- Registering, the password reset pages and the pages emailed links open are built like the sign-in page: 44 px fields and buttons (the show-password toggle and the sign-out links too), "Work email", and "Sign in" and "Sign out" where they said "Log in" and "Log out".
- The launcher ("Your apps") greets the person and says when this session signed in, with which factors and at what level. Each app they can open is a letter saying when they last signed in there, and the apps to ask for and the apps signed in to are panels beside each other. Security and agents use 44 px buttons and fields, and the agents page is a panel list.
- The consent, no-access, sign-out and error pages that Lanyard shows from the app's own views look like its other pages: the app's name above a paper card, Lanyard's colours in light and dark, chosen by the system or by the appearance setting without a script, and the webfonts, which their policy now allows from the app's own origin (`font-src 'self'`). Their buttons and fields are 44 px; the consent page's scopes are a list with ticks and its warning is ink, never amber; the no-access page says the decision shows on the person's apps page.
- Access requests in the console (`/admin/requests`): a chip each for those waiting, approved, declined and ended, and a card for each request with the person's reason, the app's minimum level and the person's sign-in methods. An access admin over the app (or over every app) approves one, until the end of a day if they choose, or declines it; nobody decides their own, and only an owner decides an admin's. Below, the access that ends in the next 30 days, people's own and through a group, each with "Extend". A retired app's requests no longer wait for anyone. Each decision and extension names the admin in the audit log.
- Activity in the console (`/admin/activity`): the audit log newest first, one line a row with what happened, to whom, at which app or group and who did it, a hundred rows a page, with a chip each for sign-ins, access, logout, signals and agents. Beside it each app's stream with its last signal delivered and any waiting or failed, and each signal sender with the last signal taken from it. An owner exports every row a chip reads as CSV or JSON Lines, after a verification in the last 5 minutes; the export is a row of its own. An app's activity tab names each action the same way.
- People in the console (`/admin/people`): everyone by name, found by a part of their name or email address, with their groups and sign-in methods. A person's page has their groups, the apps they're assigned to themselves and have signed in to, where they're signed in, their sign-in methods and Keyring's log of their account; every active role reads anyone's. An access admin over everything, or an owner, invites an address from there as `php artisan invite` does: the link is shown once, nothing is emailed, and the audit log records the invitation, never the address. Invitations show under Activity's Access chip.
- Groups in the console (`/admin/groups`): each with how many are in it, the apps it's assigned to and its minimum level. A group's page lists its members, with when each membership ends, and its apps; every active role reads it. An access admin over everything, or an owner, creates a group (a name already taken is refused, never renamed), renames it (the name the groups claim sends stays) and deletes it, after a confirmation that says who leaves it and what they lose. Each change names the admin in the audit log.
- Changing who has access, in the console. On a group's page an access admin over that group (or over every group) adds someone by the address they sign in with, until the end of a day or for good, and removes a member, who is signed out of each app the group gave them that they can't use another way. On an app's page ("Give access") an access admin over that app gives it to a group or a person, until the end of a day or for good, and takes either away; an access admin over a group can't change an app's access, even for their group. Nobody changes their own access, and only an owner changes an admin's. Each change names the admin in the audit log.
- Minimum levels in the console (`/admin/minimum-levels`): the provider's, read only with the variable that sets it (`LANYARD_MINIMUM_ACR`), and each app's and group's, each leading to where it changes. On a group's page an access admin over that group (or over every group) sets its minimum level, and "Apply now" signs its members out of every app they're signed in to, so each signs in again at it.
- A person's sessions in the console: on their page an access admin ends one of them, or signs them out everywhere (their "remember me" and trusted devices too); one over a group, only its members'. Lockouts (`/admin/lockouts`) lists who is refused a way of signing in for too many failures in a row, and an access admin over everything, or an owner, unlocks them, which lifts a risk check's lock too. Nobody does either to themselves, and only an owner to an admin; each is in the audit log.
- Offboarding in the console: on a person's page an access admin over everything, or an owner (only an owner for an admin), offboards them with a reason, after a verification in the last five minutes. They can't sign in from then on (a new migration adds `users.disabled_at`, which the sign-in gate refuses), and Lanyard signs them out everywhere and takes every group, app, consent, admin role and waiting request, each in the audit log by the admin. "Let them sign in again…" gives none of it back. Both show under Activity's Access chip.

## 0.1.0 (2026-11-24)

The first release.

### `lanyard/lanyard`

- An OpenID Connect provider inside an existing Laravel app, on its own OAuth stack (league/oauth2-server, its own tables, keys and routes), so a host's Laravel Passport keeps working beside it.
- Authorization code with PKCE (S256), ID tokens, userinfo, discovery, and signing keys rotated on a schedule; `prompt=none`, `max_age`, `acr_values` and the `claims` parameter; a different `sub` for each app by default.
- RP-initiated and back-channel logout, the logout tokens delivered from the queue and retried.
- Access governance: groups, who may use which app, access requests, expiry, minimum assurance levels for the provider, an app or a group, claims mapped from the user model, a `groups` claim, and a launcher listing the apps a person may open.
- Opt-in: refresh tokens with reuse detection, public clients, revocation (RFC 7009).
- Opt-in: Shared Signals, an SSF 1.0 transmitter sending CAEP events (push and poll), and a receiver for signals from senders you register.
- Opt-in: tokens for agents at your apps' MCP servers: resource indicators, introspection (RFC 7662), consent, client ID metadata documents.
- A shared conformance suite an adapter runs against itself.

### `lanyard/keyring`

- The adapter for an app that signs in with Keyring (`keyring/keyring` `^0.3`): its sessions, assurance levels and step-up, signing out everywhere, credential changes, and governance changes in Keyring's security log.

### `lanyard/laravel`

- The adapter for an app on Laravel's own auth (Breeze, Fortify, or code of its own on the session guard): its sign ins and sign outs as host sessions, `acr`, `amr` and `auth_time` from what the app says was proved, with hooks for Fortify's two-factor login and `laravel/passkeys`.

### `lanyard/directory`

- An opt-in directory API: an app looks up the names and email addresses of the people who signed in to it, and invites people by email, without learning whether an address has an account.

### `lanyard/connect`

- The app side, for any OpenID provider: sign in with PKCE, back-channel logout, step-up, security events (CAEP), tokens for an MCP server, and the directory with a Lanyard IdP. Tested against Lanyard, Keycloak and authentik.
- Beside the app's own login: an SSO button, a local account linked to its SSO identity (by the person, after confirming their password; automatic linking only on a verified email from a trusted provider, off by default), and SSO required per email domain, which closes the password login, reset and registration for that domain.

### `lanyard/starter-kit`

- A standalone identity provider: a Laravel app (React and Inertia) signing in with Keyring (passwords, passkeys, security keys, two-factor), with `lanyard/lanyard`, `lanyard/keyring` and `lanyard/directory` installed, and `php artisan invite` for the first account.
