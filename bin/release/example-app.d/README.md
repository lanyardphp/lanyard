# Lanyard example app

A plain Laravel app that signs people in through an OpenID provider with [`lanyard/connect`](https://github.com/lanyardphp/lanyard/tree/main/packages/connect), beside a login of its own. Copy from it what your app needs.

It requires `lanyard/connect` at the release it was last updated to, with a caret (`^0.2.0` for 0.2.0), which takes that minor version's patch versions alone: before 1.0.0 a minor version may break what it uses. Connect's `UPGRADING.md` (in `vendor/lanyard/connect`) says what each version asks of an app.

## What it shows

- **Its own login beside "Sign in with SSO".** Laravel Fortify, with this app's Blade views, for registration, password login, password reset and two-factor authentication (turned on from the home page). The login page asks for the email first.
- **SSO required per email domain.** An address at a domain in `OIDC_DOMAINS` goes straight to the provider, and the password login, password reset and registration are closed for it.
- **Linking.** A user with a password connects their SSO identity from the home page ("Connect your company account", after confirming their password) and can then sign in either way. Nothing is linked by email on its own.
- **Step-up.** The danger zone wants a verification at the provider from the last 5 minutes and sends the person back to it when theirs is older.
- **Single logout.** Signing out of the provider ends the app's sessions too (back-channel logout), and signing out here signs out at the provider.
- **Teams through the directory.** Members are named by the provider's directory, and invitations go out through it (a Lanyard provider only).
- **An MCP server** at `/mcp` for agents holding a token the provider issued for it, with one tool, `WhoAmI`.

## Requirements

PHP 8.5 or later (tested on 8.5 and 8.6), Composer, and an OpenID provider. A Lanyard provider ([Lanyard's server](https://github.com/lanyardphp/server) is one) shows all of the above. Any other works with `OIDC_PROFILE=standard`, without the directory: teams then show no names and send no invitations.

## Run it

```bash
git clone https://github.com/lanyardphp/example-app.git
cd example-app
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
```

Register the app with the provider. With Lanyard's server on `http://localhost:8000`, in its Laravel app's folder:

```bash
php artisan lanyard:client "Example app" --redirect-uri=http://127.0.0.1:8001/auth/callback \
    --post-logout-redirect-uri=http://127.0.0.1:8001 \
    --backchannel-logout-uri=http://127.0.0.1:8001/api/oidc/backchannel-logout \
    --scope=openid --scope=email --scope=profile --scope=directory.read --scope=directory.invite \
    --client-credentials --access=staff
```

It prints the app's client ID and secret. Put them in this app's `.env` as `OIDC_CLIENT_ID` and `OIDC_CLIENT_SECRET` (`OIDC_ISSUER` is already the server's `http://localhost:8000`), then:

```bash
php artisan serve --port=8001   # http://127.0.0.1:8001, APP_URL in .env
```

The app is on `127.0.0.1` and the server on `localhost`: two hosts, so the browser keeps their cookies apart. On one host, two ports would share them.

## Configuration

Everything about the provider is one of `lanyard/connect`'s variables (its README, "Environment variables"), in `.env`:

| Variable | Here |
|---|---|
| `OIDC_ISSUER` | the provider's issuer, exactly as its discovery document names it |
| `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET` | this app's client at the provider |
| `OIDC_PROFILE` | `lanyard` (as `.env.example` has it) for a Lanyard provider, `standard` for any other |
| `OIDC_DOMAINS` | email domains that sign in with SSO only, comma-separated: try your own |
| `OIDC_MCP_RESOURCE` | the MCP server's https URL as registered at the provider (Lanyard: `php artisan lanyard:client-settings <client-id> --resource=https://your-app.example/mcp`); no MCP server without it |
| `OIDC_CA_BUNDLE` | a CA bundle, when the provider is served with a private CA |

## Where things are

| Where | What |
|---|---|
| `config/lanyard-connect.php` | the connector: one provider, the subject in `users.sub`, sessions in the database (so back-channel logout can end them), the danger zone's 5 minutes |
| `app/Providers/FortifyServiceProvider.php`, `config/fortify.php`, `app/Actions/Fortify/`, `resources/views/auth/` | the app's own login; `AUTH_LOCAL_LOGIN=false` turns it off, leaving SSO alone, and the connector's routes then take `login` and `logout` back from `sso/login` and `sso/logout` |
| `app/Actions/Fortify/CreateNewUser.php` | registration asks the connector first whether the address may have a password |
| `database/migrations/local-login/` | the own login's columns on `users` (`sub` nullable: a local user has none until they connect SSO) and `password_reset_tokens`, migrated only while it's on |
| `app/Http/Controllers/HomeController.php` | the home page: a guest is first sent to the provider with `prompt=none`, so someone signed in there comes straight back signed in |
| `routes/web.php`, `resources/views/danger-zone.blade.php` | the danger zone, behind the connector's `RequireRecentVerification` |
| `app/Http/Controllers/Team*.php`, `app/Policies/TeamPolicy.php` | teams and invitations, through the connector's `Directory` |
| `routes/ai.php`, `app/Mcp/`, `config/mcp.php` | the MCP server, behind the connector's `AuthenticateAgent` |
| `tests/` | the Pest suite, against a fake provider (`tests/FakeIdp.php`) |

## Tests

```bash
php artisan test
```

After the first block of "Run it" (they need `.env`'s `APP_KEY`), on SQLite in memory (`phpunit.xml`, which also fixes the switches and `OIDC_*` variables they depend on, whatever `.env` says). They need no provider or network: `tests/FakeIdp.php` signs tokens with its own key and serves discovery and its keys through `Http::fake()`. `vendor/bin/pint --test` and `vendor/bin/phpstan` check the style and the types.

## Known gaps

- Team members who never connected SSO have no subject for the directory to name.
- An invitation link is a bearer credential: whoever opens it first, signed in, joins. It's single use and expires after 7 days.
- The danger zone is for SSO sessions: a session of the app's own login that it sends to the provider comes back as the provider's person, the same user only once they're linked.

## Licence

MIT. The app began as Laravel's application skeleton; `LICENSE` holds both notices.
