# Keyring SSO: the relying party

A plain Laravel app that signs people in through the Keyring identity provider next door (`../lanyard`) with standard OpenID Connect. One codebase, served by Valet as two apps with their own configuration, database and session cookie:

| Host | Env file | Artisan |
|---|---|---|
| `test-relying-party.test` (app A) | `.env` | `php artisan …` |
| `test-relying-party-b.test` (app B) | `.env.b` | `php artisan … --env=b` |

The host switch is a demo hack in `bootstrap/app.php` (marked `ponytail:`). Real deployments are separate apps.

The OpenID Connect side is **`lanyard/connect`**, the connector package in the IdP repo (`../packages/connect`, required `@dev` through a Composer path repository; its `README.md` has the details). This app keeps what is demo-specific: the home page's silent sign in, teams and invitations, the danger zone, and the host switch.

| Where | What |
|---|---|
| `config/lanyard-connect.php` | the connector, configured: the Lanyard profile (`OIDC_PROFILE=standard` takes any provider), the subject in `users.sub`, back-channel logout ending sessions in the `database` session store, the danger zone's `max_age` |
| `app/Http/Controllers` | the home page (`HomeController`), teams and invitations (`TeamController`, `TeamInviteController`, with `TeamPolicy`) |
| `routes/web.php` | this app's pages |
| `routes/ai.php`, `app/Mcp/`, `config/mcp.php` | app A's demo MCP server at `/mcp` (`laravel/mcp`, one tool, `WhoAmI`), behind the connector's `AuthenticateAgent`; only when `OIDC_MCP_RESOURCE` is set, so app B has none |
| `public/demo-agent.json` | the demo agent's client metadata document, which the IdP fetches as the agent's client ID |
| `bootstrap/app.php` | the host switch between app A and app B |
| `app/Providers/FortifyServiceProvider.php`, `app/Actions/Fortify/`, `config/fortify.php`, `resources/views/auth/`, `database/migrations/local-login/` | the app's own login, off unless `AUTH_LOCAL_LOGIN=true` (below) |
| `tests/` | the Pest suite, against a fake IdP |
| `.github/workflows/` | CI for this repo's own pull requests, run from the IdP's `bin/ci/` scripts (below) |

## What it does

- **Sign in** (the connector's `SignInController` and `OidcClient`): authorization code flow with PKCE (S256), `state` and `nonce`; the client authenticates at the token endpoint with HTTP Basic (`client_secret_basic`, RFC 6749 2.3.1), never with its secret in the body. The callback first checks `iss` (RFC 9207): a code or error naming another issuer is refused, and so is one without `iss` when the IdP's discovery says it sends one; like every refused answer, it stops the home page's silent sign in for that session. The ID token is validated completely: RS256 only, signed by a key from the IdP's JWKS (picked by `kid`, refetched at most once a minute on an unknown one, RSA keys for RS256 only; a token without a `kid` is checked with the one such key the IdP publishes, and refused when it publishes more), `iss`, `aud`/`azp`, `exp`, `iat` (present, and not older than 10 minutes), `nonce`, `sid` (the Lanyard profile requires it), and `auth_time` whenever `max_age` was asked for. HS256 and `none` are refused in every profile. Endpoints come from discovery, which has to name exactly the configured issuer; when it names another, `/login` and the home page say sign in is unavailable (a 502 page) instead of failing.
- **Silent sign-in**: a guest on the home page is sent to the IdP with `prompt=none` first. With an IdP session they come straight back signed in (that's the single sign-on); without one they come back with `login_required` and see the "Sign in" button. A sign-in the IdP answered that fails here (an error, a token that fails validation, no `sid`) also stops the silent sign-in for that session, so an IdP that answers wrongly can't keep the browser going back and forth; the person sees why and the button.
- **A shadow user with nothing but a subject**: the `users` table is `id`, `sub` (unique), timestamps. Each app gets a different, pairwise `sub` for the same person. `acr`, `amr`, `sid` and `auth_time` come from the ID token, name and email from userinfo at sign-in (with an access token, that's where the claims the scopes ask for come from, OIDC Core 5.4; only when its `sub` is the ID token's; when userinfo answers 429, the ID token's claims alone), and they live in the session only; `auth()->user()->name` and `->email` read them for the signed-in user.
- **Step-up** (the connector's `RequireRecentVerification`): the danger zone needs a verification at the IdP from the last 5 minutes (`OIDC_DANGER_ZONE_MAX_AGE`). Older, and the browser goes back to the IdP with `max_age`; on return the app checks `auth_time` itself and never trusts that the IdP honoured it.
- **Single logout**: `POST /api/oidc/backchannel-logout` (not rate limited: every logout token comes from the IdP's one address, often many at once, and one refused is never sent again) takes the IdP's back-channel logout tokens (signature, `iss`, `aud`, `iat`, `exp`, `typ: logout+jwt`, the logout event, `sid` or `sub`, no `nonce`, a `jti`) and deletes every local session of that IdP session that began before the token was issued (`sso_sessions` maps the IdP's `sid` and `sub` to session IDs). The same token twice is refused; a logout already carried out that the IdP sends again as a new token with the same `jti` (its answer got lost) gets a 200 and isn't carried out twice; if carrying it out fails, the `jti` is forgotten again, so the IdP's retry goes through. `lanyard-connect:prune` (daily, scheduled by the connector) forgets the rows of sessions that ended on their own. The connector's `EnsureSsoSessionIsLive` (ahead of `auth`) also checks the session's `sid` against that table on every request, so a request in flight can't bring a logged-out session back. Nothing calls the IdP per request. "Sign out" is RP-initiated logout with `id_token_hint`.
- **Security events** (the connector's receiver, `POST /api/ssf/events`): `bin/sso-demo` gives app A and app B each a push stream at the IdP, so an ended IdP session, a password change or a registered sender's signal signs people out here through CAEP as well as back-channel logout; an assurance level that falls makes the danger zone ask again.
- **An MCP server for agents** (app A only): `/mcp` takes only an agent token bound to `OIDC_MCP_RESOURCE`, checked at the IdP's introspection endpoint with app A's credentials and cached at most 30 seconds; `WhoAmI` answers the person's `sub`, teams and the agent. The demo agent is `public/demo-agent.json`, a public client with a loopback redirect, consented on the IdP's page and revocable from its "Your agents".
- **Teams** (`TeamController`, `TeamInviteController`, `TeamPolicy`): only members see a team. Inviting by email goes through the IdP's directory API, which emails the link and never says whether the address has an account. This app keeps only a SHA-256 of the link's token (`team_invites` has no email column). Accepting needs an SSO sign-in, is single use, and expires after 7 days. Member names come from the IdP's directory (the connector's `Directory`, Lanyard profile only, client credentials), cached for 5 minutes, encrypted, with expired entries cleared out (the database cache store would leave them).
- **What this app stores about you**: the home page shows your `users` row as it is.
- **Its own login beside SSO** (`AUTH_LOCAL_LOGIN=true`; off in app A, app B, the compose e2e and conformance): Laravel Fortify, headless with this app's Blade views, for login, registration and password reset, two-factor on (turned on from the home page, confirmed with a code). Fortify then has `login` and `logout`, and the connector's routes move to `sso/login` and `sso/logout` (`oidc.login`, `oidc.logout`; the sign-out button posts there, ending both kinds of session). `database/migrations/local-login/` runs only then: `users` gains `name`, `email`, `password` and the two-factor columns, `sub` becomes nullable (a local user has none until they connect SSO from the home page, after confirming their password), and `password_reset_tokens`. An address at a domain in `lanyard-connect.domains` can't register (`CreateNewUser` asks the connector first), sign in with a password or reset one.

## Setup

PHP 8.5 or 8.6, Composer, and Laravel Valet serving the IdP (park the folder that holds its checkout). `composer install` takes `lanyard/connect` from `../packages/connect`. In this folder:

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/a.sqlite database/b.sqlite
ln -s "$PWD" ~/.config/valet/Sites/test-relying-party     # app A; what `valet link` does, without sudo
ln -s "$PWD" ~/.config/valet/Sites/test-relying-party-b   # app B
curl -sI http://test-relying-party-b.test
```

In `.env`: `APP_NAME="App A"`, `APP_URL=http://test-relying-party.test`, `DB_DATABASE=<absolute path>/database/a.sqlite`, `SESSION_COOKIE=sso_app_a_session`, `APP_COLOR="#2563eb"` (quoted: an unquoted `#` starts a comment), `SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=sync`, `SESSION_DOMAIN=null` (host-only cookies) and `OIDC_ISSUER=http://lanyard.test`.

Copy it to `.env.b` and change `APP_NAME="App B"`, `APP_URL=http://test-relying-party-b.test`, `DB_DATABASE=…/database/b.sqlite`, `SESSION_COOKIE=sso_app_b_session`, `APP_COLOR="#16a34a"`, and give it its own `APP_KEY`. Keep `APP_ENV=local`, as in `.env`: the browser tests move both apps' clock forward together (`php artisan test-clock`, local only).

Then run `bin/sso-demo` in the IdP's checkout, which finds this app as `bin/ci/sso-app-path` does. It registers both apps there, writes `OIDC_CLIENT_ID` and `OIDC_CLIENT_SECRET` (plus `APP_URL`, `OIDC_ISSUER` and `OIDC_CA_BUNDLE`, following how Valet serves each host) into `.env` and `.env.b`, and rebuilds all three databases.

Use the Valet hostnames, never `localhost:port`: cookies aren't scoped by port, so ports would share a session and fake the single sign-on.

## The demo

The script is in the IdP's `README.md`. It runs end to end as `tests/e2e/sso-demo.spec.ts` there.

## Tests

```bash
./vendor/bin/pest
vendor/bin/pint --test
vendor/bin/phpstan        # level 7 (Larastan), cache in storage/phpstan
```

They run against a fake IdP (`tests/FakeIdp.php`: its own RSA key, with discovery and JWKS served through `Http::fake()`). They cover every way an ID token or logout token can be wrong, the flow state, silent sign-in, step-up, single logout, teams and invitations, through the connector. The connector's own suite (both profiles, several providers, any session store) runs inside `../packages/connect`: `composer install && vendor/bin/phpunit`.

CI runs them from the IdP next to this repo, on SQLite, PostgreSQL and MySQL: `bin/ci/rp-tests sqlite|pgsql|mysql` there, and `bin/ci/all` for every job (see its `README.md`, "As CI runs them"). This repo's own workflows do the same for its pull requests, with the IdP checked out next to it: `ci.yml` runs `bin/ci/lint`, `bin/ci/rp-tests` on the three databases and the browser suite (`bin/ci/e2e`), and `conformance.yml` the OpenID conformance suite's relying-party plans (`bin/ci/conformance rp`) for any change but docs and tests. The workflow checks the IdP out from `lanyardphp/lanyard`, a placeholder: neither repo is on GitHub yet.

## Known gaps

- An invitation link is a bearer credential: whoever opens it first (signed in) joins. It's single use, expires, and only goes to the address the IdP mailed; binding it to that person would mean this app knowing their email.
- Names in team lists can be up to 5 minutes stale (the directory cache).
- `auth()->user()->email` and `->name` only work for the signed-in user; anyone else's come from the directory.
