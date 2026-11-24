# Upgrading

Upgrade notes for `lanyard/connect`. Before 1.0 a minor version may break things; each one that does gets a section here, newest first.

## Migrations, from 0.1.0

From 0.1.0 the create migrations are frozen: a released migration never changes. A new table, column or index comes in a migration of its own, so `php artisan migrate` brings a database built on an earlier release up to date. An app that runs its own copies (`run_migrations` false) publishes again (`vendor:publish --tag=lanyard-connect-migrations`), which adds the new files and leaves its copies alone (README, Migrations).

## 0.1.0

The first release. Builds before it were never released and changed their tables in place, so a database built from one is built again: `php artisan migrate:fresh`.
