# Installing Lanyard

Three ways in, each below:

1. [Embed Lanyard into an existing app](#embed-lanyard-into-an-existing-app): the app your people already sign in to becomes the identity provider.
2. [A standalone identity provider](#a-standalone-identity-provider): the starter kit, a Laravel app that is only the IdP.
3. [Connect an app](#connect-an-app): an app that signs in through Lanyard, or any other OpenID provider, with `lanyard/connect`.

Each package's README holds its install block; where CI runs a block as written, the README marks it with a "runs this block" comment, and this page links to it rather than repeating it.

Lanyard is before 1.0: a minor version may break things, and the upgrade notes (`UPGRADING.md` in [`lanyard/lanyard`](../packages/lanyard/UPGRADING.md) and [`lanyard/connect`](../packages/connect/UPGRADING.md)) say how. The five packages and the starter kit are released together, at the same version. Requirements: PHP 8.5 or later (tested on 8.5 and 8.6) and Laravel 13; each README lists the rest.

## Before Packagist

Lanyard isn't on Packagist yet. Until it is, give Composer a repository that serves the packages before a README's `composer require`: a path repository to a clone of this repository, each package's version set to the clone's release.

```bash
git clone --branch v0.1.0 https://github.com/lanyardphp/lanyard.git ../lanyard
composer config repositories.lanyard '{"type": "path", "url": "../lanyard/packages/*", "options": {"versions": {"lanyard/lanyard": "0.1.0", "lanyard/keyring": "0.1.0", "lanyard/laravel": "0.1.0", "lanyard/directory": "0.1.0", "lanyard/connect": "0.1.0"}}}'
```

`bin/ci/breeze-app` adds the same repository (or, with `--dist`, a Composer repository of the release's zips) before it runs `lanyard/laravel`'s install block.

## Embed Lanyard into an existing app

The core, `lanyard/lanyard`, plus the adapter for how your app signs people in:

| Your app signs in with | Install | Its block |
|---|---|---|
| Laravel's own auth: Breeze, Fortify, or code of its own on the session guard | `composer require lanyard/lanyard lanyard/laravel` | [`lanyard/laravel`'s install](../packages/laravel/README.md#install), run as written in a fresh Breeze app by `bin/ci/breeze-app` |
| [Keyring](https://packagist.org/packages/keyring/keyring) | `composer require lanyard/lanyard lanyard/keyring` | [`lanyard/keyring`'s install](../packages/keyring/README.md#install) |

Then, either way: `LANYARD_SECRETS` in `.env` (Lanyard's own secret, never `APP_KEY`), `php artisan migrate`, the first signing keys (`php artisan lanyard:keys:rotate`), a group and a client for each app (`lanyard:group`, `lanyard:client`), a queue worker unless the queue is `sync`, and the scheduler. [`lanyard/lanyard`'s README](../packages/lanyard/README.md) is the reference: configuration and its environment variables, the tables it adds, clients, access governance, refresh tokens, agents and security events. `composer require lanyard/directory` adds the opt-in directory API ([its README](../packages/directory/README.md)).

**The risk of embedding.** The IdP then runs in your app's process, with its session cookie, database, queue, `.env` and deploys, so a bug in your app can reach the IdP, and through it every app that signs in there:

- script injected anywhere on your app's origin acts as the signed-in person at the IdP, and so at every first-party app;
- whoever can impersonate or edit users in your app (an admin panel, "log in as") can sign in as anyone to every app, or register a client;
- write access to the database registers clients, and remote code execution or a leaked `.env` is a compromise of the IdP;
- registration, if your app opens it, opens every app that admits everyone.

[The threat model](threat-model.md#embedding-the-idp-in-an-existing-app) lists what the packages change in the host, what the host must configure safely (the session cookie, `LANYARD_SECRETS`, trusted proxies, the queue and the scheduler), and what the host's weaknesses do to the IdP. Where that's too much to share, run a standalone IdP instead.

## A standalone identity provider

The starter kit, `lanyard/starter-kit`: a Laravel app (React and Inertia) whose sign-in is Keyring (passwords, passkeys, security keys, two-factor), with `lanyard/lanyard`, `lanyard/keyring` and `lanyard/directory` installed and nothing else running in it.

```bash
composer create-project lanyard/starter-kit my-idp
```

[The kit README's first run](https://github.com/lanyardphp/server/blob/main/bin/release/starter-kit.d/README.md#first-run) is the whole install, from `create-project` to the first account and the first app, run as written in an empty folder by `bin/ci/release-e2e`; the README then covers connecting apps, running it for real, its tests and upgrading. The kit's source is the app in [lanyardphp/server](https://github.com/lanyardphp/server), and this repository's `bin/release/starter-kit` writes the kit from a checkout of it.

## Connect an app

`lanyard/connect` signs a Laravel app in through Lanyard or any other OpenID provider, with back-channel logout, step-up and security events. [Its install](../packages/connect/README.md#install) is run as written in a fresh Laravel app by `bin/ci/release-e2e`; then set `OIDC_ISSUER`, `OIDC_CLIENT_ID` and `OIDC_CLIENT_SECRET` (and `OIDC_PROFILE=lanyard` for a Lanyard IdP) and register the app's URLs with the provider (the table under its install). Any other OpenID client works as well.

An app with a login of its own keeps it, in one of three setups, each a section of connect's README:

- [**An SSO button beside the app's own login.**](../packages/connect/README.md#beside-the-apps-own-login) Both sign in through the web guard; move the connector's `login` and `logout` routes aside (`sso/login`, `sso/logout`). A local user and an SSO person are two users until they link.
- [**Linking a local account to its SSO identity.**](../packages/connect/README.md#linking-accounts) The person signs in locally, confirms their password and connects their SSO identity. Nothing is linked silently to an account with a password; automatic linking, on a verified email from a provider you trust, is off by default.
- [**SSO required per email domain.**](../packages/connect/README.md#sso-required-per-email-domain) `OIDC_DOMAINS=company.com` (or `domains` in the config): people at the domain type their email and go straight to its provider, and the password login, password reset and registration are closed for them; other domains keep the local login. The README's table says what the app calls on each password path.

The example app (`lanyardphp/example-app`) shows all three with Laravel Fortify, and [the threat model](threat-model.md#hybrid-sign-in-lanyardconnect) lists the threats each setup closes, with their tests.

## Before you deploy

What a host of this release should know, and where it's documented:

- **A custom `HostSessions` implements `signOutEverywhere(string $userId)`**, which a received signal calls; both adapters have it ([what the host provides](../packages/lanyard/README.md#what-the-host-provides)).
- **From 0.1.0 the create migrations are frozen**: a new column or index comes in a migration of its own, so `php artisan migrate` keeps a database up to date; a database built before 0.1.0 is built again (`php artisan migrate:fresh`). The UPGRADING files of [`lanyard/lanyard`](../packages/lanyard/UPGRADING.md) and [`lanyard/connect`](../packages/connect/UPGRADING.md) say so.
- **Config keys**: refresh tokens' lifetime (`LANYARD_REFRESH_TOKEN_TTL`, 14 days), client metadata documents (off unless `LANYARD_CLIENT_METADATA_DOCUMENTS=true` and allowed hosts) and how long a received signal is accepted (`signals.max_age`, `LANYARD_SIGNALS_MAX_AGE`) are in [`lanyard/lanyard`'s environment variables](../packages/lanyard/README.md#environment-variables).
- **Session-revoked from an app sender makes each sign out there global**: many apps send it whenever someone signs out of them, so listing it for an app sender signs the person out everywhere each time ([receiving signals](../packages/lanyard/README.md#receiving-signals); `lanyard:signal-sender` warns).
- **`lanyard/connect`'s security event receiver is on by default**, at `POST api/ssf/events`, acting only on events signed with a configured provider's keys; `routes.ssf_events` set to `false` leaves the route out ([security events](../packages/connect/README.md#security-events-shared-signals)).
- **`laravel/mcp`'s caveats** for an MCP server behind `lanyard/connect`: `oauthRoutes(registration: false)`, the authorization-server metadata route it adds, the `WWW-Authenticate` header it replaces, and the resource it builds from the request's host ([MCP servers](../packages/connect/README.md#mcp-servers)).
