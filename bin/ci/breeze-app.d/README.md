# The Breeze app's pins and additions

`bin/ci/breeze-app` builds a fresh Laravel app with Breeze's Blade stack and installs Lanyard into it with `packages/laravel/README.md`'s install block, run as written. It's built from pins every run rather than committed, so CI proves the README's steps: `bin/ci/breeze-tests` runs Lanyard's shared protocol suite in it, and `bin/ci/conformance laravel` the provider plans against it.

## Pins

- `laravel/laravel` v13.11.0 and `laravel/breeze` v2.4.2, in `bin/ci/breeze-app`.
- `composer.lock` and `package-lock.json` here: the built app's own, so every other package is the version they name. Composer's leaves out Lanyard's two packages, which the README's `composer require` takes at the release version from the repository the build adds before it: a path repository to `packages/*`, or with `--dist <dist>` `bin/release/dist`'s folder. A build that would resolve any other version fails. To move them, run `bin/ci/breeze-app --refresh-locks <directory>` (in a directory named `lanyard-breeze`, which npm writes into its lock as the name) and commit the new locks.

## What the build adds beyond the README

Before the README's block, the one Composer repository above, standing in for Packagist. After it, a check: every key the build added to `.env` or changed from `laravel/laravel`'s `.env.example` (but `APP_KEY`, which `create-project` sets) is a row in the env table of `packages/laravel/README.md` or `packages/lanyard/README.md`.

Copied from `overlay/` after the README's steps, for the tests and the conformance suite only:

- `tests/Feature/LanyardConformanceTest.php`: the shared suite (`Lanyard\Testing\ProtocolConformance`), its hooks driving Breeze's own sign-in form, password confirmation and sign out, plus a check that discovery lists `aal1` alone. The two tests that ask for a level above the session skip: Breeze adds no second factor, so the app declares one level.
- The starter's test clock: `app/Support/TestClock.php`, `app/Console/Commands/TestClockCommand.php` (`php artisan test-clock`) and `app/Providers/TestClockServiceProvider.php`, added to `bootstrap/providers.php`. Honoured only under `APP_ENV=local`, so never under PHPUnit (`testing`) or in production.
- The conformance bridge's accounts: `database/seeders/ConformanceSeeder.php`, which `conformance/setup.sh` runs, seeding the addresses in `conformance/accounts.json` (copied to `database/seeders/conformance-accounts.json`) with the password `password`, under `APP_ENV=local` or `testing` only.

`conformance/laravel/prepare` then gives the copy in the compose environment its host (`APP_URL=https://lanyard-breeze.test`) and the sync queue, as the demo apps have.
