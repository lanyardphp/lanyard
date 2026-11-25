# Lanyard

Lanyard is an OpenID Connect identity provider for Laravel. Install it into the Laravel app your people already sign in to, and that app becomes the single sign-on provider for your other apps: authorization code with PKCE, ID tokens, userinfo, RP-initiated and back-channel logout, step-up (`acr_values`, `max_age`, `prompt=login`), a different subject for each app by default, and groups that decide who may use which app. Opt-in on top: refresh tokens and public clients, Shared Signals (CAEP events out to your apps, and in from senders you register), and tokens for agents calling your apps' MCP servers. Your apps sign in with any OpenID client, or with `lanyard/connect`.

It runs on its own OAuth stack (league/oauth2-server, its own tables, keys and routes), so a host app's Laravel Passport keeps working beside it.

Lanyard is before 1.0: a minor version may break things, and the upgrade notes (`UPGRADING.md` in the packages that have changed) say how. It isn't on Packagist yet; until it is, add a Composer repository that serves the packages before a README's `composer require`, as [the install docs](docs/install.md#before-packagist) say.

## Packages

| Package | Folder | What |
|---|---|---|
| `lanyard/lanyard` | [`packages/lanyard`](packages/lanyard) | the core: the OpenID Connect provider inside a Laravel app, knowing nothing of how the app signs people in |
| `lanyard/keyring` | [`packages/keyring`](packages/keyring) | the adapter for an app that signs in with [Keyring](https://packagist.org/packages/keyring/keyring): its sessions, assurance levels and step-up ([what Keyring adds](packages/keyring/WHAT-KEYRING-ADDS.md)) |
| `lanyard/laravel` | [`packages/laravel`](packages/laravel) | the adapter for an app on Laravel's own auth: Breeze, Fortify, or code of its own on the session guard |
| `lanyard/directory` | [`packages/directory`](packages/directory) | an opt-in directory API: apps look up the people who signed in to them, and invite people by email |
| `lanyard/connect` | [`packages/connect`](packages/connect) | the app side, for any OpenID provider: sign in, back-channel logout, step-up and security events, beside the app's own login if it has one |

Each package is MIT licensed and has its own README and test suite. They're released together, at the same version.

## Three ways in

[The install docs](docs/install.md) take each in turn.

```bash
composer require lanyard/lanyard lanyard/laravel     # embed it into an app on Laravel's own auth
composer require lanyard/lanyard lanyard/keyring     # embed it into an app on Keyring
composer create-project lanyard/starter-kit my-idp   # a standalone identity provider
composer require lanyard/connect                     # an app that signs in through it
```

1. **Embed it into an existing app.** The core plus the adapter for how your app signs people in: [`lanyard/laravel`](packages/laravel/README.md) (its README's install block is a complete install, which CI runs as written in a fresh Breeze app) or [`lanyard/keyring`](packages/keyring/README.md). The IdP then shares your app's code and database, so a bug in your app can reach it; [the threat model](docs/threat-model.md) says what that means.
2. **A standalone identity provider.** The starter kit, `lanyard/starter-kit`: a Laravel app (React and Inertia) whose sign-in is Keyring (passwords, passkeys, security keys, two-factor), with the core, the Keyring adapter and the directory installed. The starter app at this repository's root is its source, and [its README](bin/release/starter-kit.d/README.md) has the first run.
3. **Connect an app.** [`lanyard/connect`](packages/connect/README.md) signs an app in through Lanyard or any other OpenID provider. An app with a login of its own keeps it, in one of three setups its README describes: an SSO button beside it, a local account linked to its SSO identity, or SSO required per email domain.

## This repository

| Where | What |
|---|---|
| `packages/` | the five packages, each also split into a read-only repository of its own |
| `app/`, `config/`, `database/`, `resources/`, `routes/` | the starter app: Keyring's example app (`entity/keyring-example`, on Laravel's React starter kit) with the packages installed from `packages/` through a path repository; no OpenID code of its own |
| `test-relying-party/` | a Laravel app on `lanyard/connect`, which the browser and conformance suites sign in with; never published |
| `tests/` | the starter app's PHPUnit suite; in `tests/e2e/`, the browser suites (Playwright, in docker compose) |
| `conformance/` | the OpenID conformance suite's plans, baselines and sign-in bridges, for the provider and the connector |
| `bin/ci/`, `.github/workflows/` | CI: one script per job, which the workflows call |
| `bin/release/` | the release scripts and what they name |
| `docs/` | [installing](docs/install.md), [how it works](docs/how-it-works.md), [the threat model](docs/threat-model.md), [testing](docs/testing.md), [host operations](docs/host-operations.md) and [dependency injection in the packages](docs/dependency-injection.md) |

## Development

PHP 8.5 or 8.6, Composer, Node and Docker (the databases, the browser suites and the conformance suite run in containers, on ports Docker picks).

```bash
composer install && npm ci && npm run build
(cd test-relying-party && composer install)
bin/ci/lint                          # Pint, PHPStan and composer-require-checker, the README checks
bin/ci/package-tests lanyard sqlite  # one package's suite (or pgsql, mysql)
bin/ci/all                           # everything CI runs
```

[`docs/testing.md`](docs/testing.md) lists every job.

### Accounts

Seeded by `database/seeders/DatabaseSeeder.php`, and shown on the welcome page, only with `APP_ENV` `local`, `testing` or `e2e`: anywhere else seeding refuses to run, since anyone who read this could sign in with them.

| Account                                          | Password   | Authenticator app secret                                         |
| ------------------------------------------------ | ---------- | ---------------------------------------------------------------- |
| `2fa@keyring.test` (Two-Factor User)             | `password` | `JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP` (QR code on the welcome page) |
| `second@keyring.test` (Second User), the invitee | `password` | `KRUGKIDROVUWG2ZAMJZG653OEBTG66BA`                               |
| `demo@keyring.test`                              | `password` | none: signing in asks for one first                              |

## Licence

MIT. Each package has its `LICENSE`; the identity provider at the root, `test-relying-party/`, `conformance/` and the tooling are under the root's [`LICENSE`](LICENSE), with the upstream notices of keyring-example and Laravel.
