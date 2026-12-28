# Lanyard

Lanyard is an OpenID Connect identity provider for Laravel. Install it into the Laravel app your people already sign in to, and that app becomes the single sign-on provider for your other apps. [The quickstart](docs/quickstart.md) takes you from nothing to one working sign-in on your own machine.

Every package, `lanyard/connect` included, requires PHP 8.5 or later and Laravel 13; each package's README gives the exact versions. An app on an older stack signs in to Lanyard with any other OpenID client.

Three ways in: [embed it into an existing app](docs/install.md#embed-lanyard-into-an-existing-app), run [the server](https://github.com/lanyardphp/server) as a standalone identity provider, or [connect an app](docs/install.md#connect-an-app), which signs in with any OpenID client or with `lanyard/connect`.

## What it does

It gives your apps authorization code with PKCE, ID tokens, userinfo, RP-initiated and back-channel logout, step-up (`acr_values`, `max_age`, `prompt=login`), a different subject for each app by default, and groups that decide who may use which app. Opt-in on top: refresh tokens and public clients, Shared Signals (CAEP events out to your apps, and in from senders you register), and tokens for agents calling your apps' MCP servers.

It runs on its own OAuth stack (league/oauth2-server, its own tables, keys and routes), so a host app's Laravel Passport keeps working beside it.

## Packages

| Package | Folder | What |
|---|---|---|
| `lanyard/lanyard` | [`packages/lanyard`](packages/lanyard) | the core: the OpenID Connect provider inside a Laravel app, knowing nothing of how the app signs people in |
| `lanyard/keyring` | [`packages/keyring`](packages/keyring) | the adapter for an app that signs in with [Keyring](https://packagist.org/packages/keyring/keyring): its sessions, assurance levels and step-up ([what Keyring adds](packages/keyring/WHAT-KEYRING-ADDS.md)) |
| `lanyard/laravel` | [`packages/laravel`](packages/laravel) | the adapter for an app on Laravel's own auth: Breeze, Fortify, or code of its own on the session guard |
| `lanyard/directory` | [`packages/directory`](packages/directory) | an opt-in directory API: apps look up the people who signed in to them, and invite people by email |
| `lanyard/connect` | [`packages/connect`](packages/connect) | the app side, for any OpenID provider: sign in, back-channel logout, step-up and security events, beside the app's own login if it has one |

Each package is MIT licensed and has its own README and test suite. They're released together, at the same version, and [the install docs](docs/install.md) say what a 0.x version promises and where the upgrade notes are.

## Three ways in

[The install docs](docs/install.md) take each in turn.

```bash
composer require lanyard/lanyard lanyard/laravel     # embed it into an app on Laravel's own auth
composer require lanyard/lanyard lanyard/keyring     # embed it into an app on Keyring
composer require lanyard/connect                     # an app that signs in through it
```

1. **Embed it into an existing app.** The core plus the adapter for how your app signs people in: [`lanyard/laravel`](packages/laravel/README.md) (its README's install block is a complete install, which CI runs as written in a fresh Breeze app) or [`lanyard/keyring`](packages/keyring/README.md). The IdP then shares your app's code and database, so a bug in your app can reach it; [the threat model](docs/threat-model.md) says what that means.
2. **A standalone identity provider.** The server, [lanyardphp/server](https://github.com/lanyardphp/server): a Laravel app whose sign-in is Keyring (passwords, passkeys, security keys, two-factor), with the core, the Keyring adapter and the directory installed. It ships as releases of that repository, not as a Composer package, and its README says how to run it.
3. **Connect an app.** [`lanyard/connect`](packages/connect/README.md) signs an app in through Lanyard or any other OpenID provider, and any other OpenID client or MCP client signs in to Lanyard too ([connecting apps](docs/connecting-apps.md)). An app with a login of its own keeps it, in one of three setups its README describes: an SSO button beside it, a local account linked to its SSO identity, or SSO required per email domain.

## This repository

| Where | What |
|---|---|
| `packages/` | the five packages, each also split into a read-only repository of its own |
| `tests/relying-party/` | a Laravel app on `lanyard/connect`, which the browser and conformance suites sign in with, here and in lanyardphp/server; never published |
| `tests/e2e/` | the browser suites (Playwright, in docker compose): the connector against Keycloak and authentik, and the release as a stranger installs it |
| `conformance/` | the OpenID conformance suite's plans, baselines and bridges, for the connector and the Breeze app with Lanyard |
| `bin/ci/`, `.github/workflows/` | CI: one script per job, which the workflows call; ci.yml's ci-ok has none and fails when another job failed or was cancelled |
| `bin/release/` | the release scripts and what they name |
| `docs/` | [the quickstart](docs/quickstart.md), [installing](docs/install.md), [connecting apps](docs/connecting-apps.md), [picking an adapter](docs/adapters.md), [how it works](docs/how-it-works.md), [the threat model](docs/threat-model.md), [testing](docs/testing.md), [host operations](docs/host-operations.md), [the public API](docs/public-api.md) and [dependency injection in the packages](docs/dependency-injection.md) |

## Development

PHP 8.5 or 8.6, Composer, Node and Docker (the databases, the browser suites and the conformance suite run in containers, on ports Docker picks).

```bash
composer install && npm ci
(cd tests/relying-party && composer install)
bin/ci/lint                          # Pint, PHPStan and composer-require-checker, the README checks
bin/ci/package-tests lanyard sqlite  # one package's suite (or pgsql, mysql)
bin/ci/all                           # everything CI runs
```

[`docs/testing.md`](docs/testing.md) lists every job.

The identity provider app, its demo and its accounts are in [lanyardphp/server](https://github.com/lanyardphp/server), which takes these packages from a checkout of this repository beside it.

## Licence

MIT. Each package has its `LICENSE`; `tests/relying-party/`, `conformance/` and the tooling are under the root's [`LICENSE`](LICENSE), with the upstream notices of keyring-example and Laravel.
