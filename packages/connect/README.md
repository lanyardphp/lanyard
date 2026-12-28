# lanyard/connect

The app side of OpenID Connect for Laravel: sign people in through any OpenID provider (beside the app's own login, if it has one), end their sessions when the provider logs them out (back-channel logout), send them back for a fresh verification (step-up), act on the security events a provider pushes (Shared Signals: CAEP), let agents call an MCP server with tokens the provider issued, and, with a Lanyard IdP, look people up in its directory. MIT licensed.

It knows nothing about Lanyard's core or Keyring and works with any provider. Its session parts also work when another client (Socialite, say) does the signing in.

An app with a login of its own can combine it with SSO in three ways, each a section below: an SSO button [beside the app's own login](#beside-the-apps-own-login), [linking](#linking-accounts) a local account to its SSO identity, and [SSO required per email domain](#sso-required-per-email-domain).

Requires PHP 8.5 or later (tested on 8.5 and 8.6) and Laravel 13 (13.32 or later on PHP 8.6, as Laravel itself needs there; the package requires the `illuminate/*` components it uses, not `laravel/framework`, but at runtime it needs Laravel's own HTTP kernel, whose middleware groups it adds to, as every Laravel app has), a provider that signs with RS256, and a cache store your app's servers share (discovery, keys, and the logout tokens it has already seen, which a server of its own couldn't refuse a second time). Back-channel logout ends sessions directly on the database, file, cache or Redis session drivers; on the cookie driver the browser is signed out on its next request instead.

## Install

In 0.x a patch version keeps working with code that uses what [the public API](https://github.com/lanyardphp/lanyard/blob/main/docs/public-api.md) lists, while a minor version may still break it before 1.0.0, and [`UPGRADING.md`](UPGRADING.md) says what each version asks of an app; `composer require` writes the version it installs with a caret (`^0.2.0`), which takes that minor version's patch versions and never the next minor version. The five packages are released together, at the same version.

<!-- bin/ci/release-e2e runs this block as written in a fresh Laravel app: keep it a complete install. -->
```bash
composer require lanyard/connect
php artisan vendor:publish --tag=lanyard-connect-config   # optional: the defaults work without it
php artisan migrate                                         # sso_sessions and sso_identities (named otherwise in lanyard-connect.tables)
```

Each person who signs in gets a user created empty ([shadow users](#shadow-users)), so every other column of the users table has to take null or have a default. A fresh Laravel app's users migration makes `name`, `email` and `password` required, and its first sign-in fails until they're nullable.

For one provider, set the [environment variables](#environment-variables) below. Register these with the provider:

| What | URL |
|---|---|
| redirect URI | `https://your-app/auth/callback` with one provider; with several, `https://your-app/auth/callback/{name}` for each, the default one too |
| back-channel logout URI | `https://your-app/api/oidc/backchannel-logout` for the default provider, `…/backchannel-logout/{name}` for another |
| post-logout redirect URI | your home page (`lanyard-connect.home`) |
| SSF push URL (a stream), when the provider sends security events | `https://your-app/api/ssf/events` |

### Environment variables

The first five configure the default provider (`providers.default`), and `OIDC_DOMAINS` sends people to it; another provider's keys and domains go in `config/lanyard-connect.php`.

| Variable | Sets | Unset |
|---|---|---|
| `OIDC_ISSUER` | `issuer`: the provider's discovery document must name exactly this, and every token it signs must carry it | required |
| `OIDC_CLIENT_ID` | `client_id`, this app's at the provider | required |
| `OIDC_CLIENT_SECRET` | `client_secret` | required |
| `OIDC_PROFILE` | `profile`: `standard` for any provider, `lanyard` for a Lanyard IdP ("Profiles") | `standard` |
| `OIDC_CA_BUNDLE` | `ca_bundle`: a CA bundle for calls to a provider served with a private CA | the system's |
| `OIDC_MCP_RESOURCE` | `agents.resource`: the MCP server's URL exactly as registered at the provider ("MCP servers") | none: `AuthenticateAgent` throws `ConnectMisconfigured` |
| `OIDC_DOMAINS` | `domains`: email domains whose people sign in with the default provider only, comma-separated ("SSO required per email domain") | none |

## Profiles

Each provider in `config/lanyard-connect.php` has a profile:

| | `standard` (any provider) | `lanyard` (a Lanyard IdP) |
|---|---|---|
| ID token without `sid` | taken; a back-channel logout then ends sessions by `sub` | refused |
| logout token without `typ` | taken (`logout+jwt` or none; any other `typ` is refused) | refused |
| logout token without `exp` | refused, unless the provider sets `logout_token_exp => false` | refused |
| `acr` | kept as given, or renamed by the provider's `acr` map | `aal1`, `aal2`, `aal3`; other values dropped |
| directory | none | `Lanyard\Connect\Directory` |

**Signatures are never lenient.** Both profiles accept RS256 only for ID tokens and logout tokens, with the key from the provider's JWKS (by `kid`, or the one RSA key when there is no `kid`). HS256 and `none` are refused, whatever the profile.

Every token is checked for `iss`, `aud` (and `azp` with several audiences), `exp`, `iat` (present, and at most `max_token_age` old), and for ID tokens the `nonce`, the `sub`, and `auth_time` whenever `max_age` was asked for. Authorization responses are checked for `iss` (RFC 9207). Outside `local` and `testing` the issuer has to be https (an http one throws `ConnectMisconfigured`), and so does every endpoint the provider's discovery document and SSF configuration name; no call to the provider follows a redirect, and no answer is inflated or read past 64 KB as sent (`OidcClient::MAX_BYTES`), or 2 MB for the directory's (`OidcClient::API_MAX_BYTES`), whether or not its size is announced. Discovery has to name exactly the configured issuer; when it doesn't, sign in shows a "sign in is unavailable" page (502; a render callback of your own in `bootstrap/app.php`, for `ProviderUnavailable` or for any `Throwable`, comes first). So does a provider that can't be reached or answers discovery or its keys with an error (`Lanyard\Connect\ProviderUnreachable`, a `ProviderUnavailable`), which then isn't asked again for 15 seconds, so an outage can't hold a worker per request: signing out still signs out here and says the provider couldn't be told, the back-channel route answers 503 so the provider sends the token again, and keys that fail to refresh are kept. An app can catch `ProviderUnreachable` where it can do without the provider for now, as the relying party's home page does for its silent sign in. When userinfo answers 429, the sign in goes ahead with the ID token's claims.

Several providers: add them under `providers`, by a name of your choosing. `GET /login/{name}` signs in with one. Each then has its own redirect URI, `auth/callback/{name}` (the default one's too, and every entry under `providers` counts), and an answer is taken only at the URI of the provider its sign in went to, so one provider can't be handed another's code (a mix-up); register exactly that URI at each, never a wildcard or a parent path. In code, `Lanyard\Connect\OidcClients::for($name)` gives a provider's client, and `OidcClient` from the container is the default provider's. To start a sign in yourself, `OidcClients::beginSignIn($name, $parameters, $intended)` returns where to send the browser, with the provider's own redirect URI (`OidcClients::callbackUrl()`).

Times (token ages, `max_age`, sign ins in flight) are read off a PSR-20 clock: Carbon's, where `travel()` and `Carbon::setTestNow()` put the time, unless the app binds `Psr\Clock\ClockInterface` itself.

## Tested providers

`bin/ci/providers` in the monorepo signs a test app in to each of these, in Docker, with the `standard` profile and its defaults (`tests/e2e/connector-*.spec.ts`): the code flow with PKCE, the ID token's and userinfo's claims, the `acr` map, RP-initiated logout, back-channel logout from the provider, and an SSO-required domain sent there with `login_hint`. None needs a connector option beyond `acr`.

| Provider | Version | What differs |
|---|---|---|
| Keycloak | 26.8.2 | `acr` is `1` (signed in just now) or `0` (by Keycloak's session alone, as in a silent sign in), renamed with `acr` (the test maps them to `password` and `sso`). Register your home page as the client's post-logout redirect URI, or RP-initiated logout is refused. `sub` is a UUID. |
| authentik | 2026.8.5 | `acr` is always `goauthentik.io/providers/oauth2/default`, however the person signed in, renamed with `acr` (the test maps it to `authentik`). The issuer is `https://<authentik>/application/o/<slug>/`, trailing slash included. Give the provider a signing key: without one it signs with HS256, which the connector refuses. Its own email mapping says `email_verified: false` for everyone, so a sign in from an SSO-required domain is refused until a scope mapping of yours says `true` for the addresses you vouch for. RP-initiated logout ends authentik's session only when the provider's invalidation flow logs out (`default-invalidation-flow`; the default provider invalidation flow keeps it). The back-channel logout token comes from authentik's worker a moment after its logout page; behind a private CA the worker needs `REQUESTS_CA_BUNDLE` (it doesn't read `SSL_CERT_FILE`) and a CA certificate with `keyUsage`. `sub` is the user's ID, hashed (64 hex characters). |

## Routes

| Route | Name | Notes |
|---|---|---|
| `GET login/{provider?}` | `login` | `guest`; remembers `url.intended` on this app only |
| `GET auth/initiate-login` | `oidc.initiate-login` | a sign in the provider starts (below); a `POST` to the same path gets a 303 to the GET |
| `GET auth/callback/{provider?}` | `oidc.callback` | the provider's name after it only in an app with several providers |
| `POST logout` | `logout` | `auth`; RP-initiated logout with `id_token_hint` when the provider has an end-session endpoint (https outside `local` and `testing`); a session the app's own login signed in is only signed out here |
| `POST auth/link/{provider?}` | `oidc.link` | `auth`, `password.confirm`; a signed-in user connects their SSO identity ("Linking accounts") |
| `DELETE auth/link/{provider?}` | `oidc.unlink` | `auth`, `password.confirm`; and disconnects it |
| `POST auth/email` | `oidc.email` | `guest`; email first ("SSO required per email domain") |
| `POST api/oidc/backchannel-logout/{provider?}` | `oidc.backchannel-logout` | no session, no CSRF token, no rate limit |
| `POST api/ssf/events` | `oidc.ssf-events` | security events (below); no session, no CSRF token, no rate limit |

Each path is configurable under `routes`, or `false` to leave the route out, and `routes.names` names the sign in and sign out routes. The browser routes use `routes.middleware` (`web`).

### A sign in the provider starts

A provider's app launcher (Lanyard's, say) can send someone here to sign in, as OpenID Connect Core section 4's third-party-initiated login has it. Register `https://your-app/auth/initiate-login` with the provider as the client's initiate login URI (on a Lanyard IdP, `lanyard:client-settings <client-id> --initiate-login-uri=https://your-app/auth/initiate-login`). Then:

- `iss` has to be exactly the issuer of one of the configured providers, and that provider's sign in starts. Any other value, or none, sends the person home with the flash `error` "Sign in failed: the link came from an identity provider this app does not use.", whether or not they're signed in.
- `target_link_uri` is followed only when it's an absolute URL on this app, the callback's own rule for `url.intended`. Anything else lands on the home page (`home`).
- Someone already signed in here goes straight there, without a new sign in.
- A non-empty `login_hint` is passed on to the provider.

The provider may send the same parameters by POST. That request comes from another site, so the browser leaves out the app's `SameSite=Lax` session cookie, and a session started for it would replace the person's and sign them out. So the POST is answered outside every middleware group (no session, no CSRF check, no cookie set) with a 303 to the GET with the same parameters, which the browser follows with its cookie. You edit no middleware. `routes.initiate_login` changes the path, or `false` leaves out both.

## Beside the app's own login

An app can keep its own login (Breeze, Fortify, its own) and put a "Sign in with SSO" button beside it; both sign in through the web guard. Move the connector's two routes whose path and name the app's own routes have (two routes of one name break `php artisan route:cache`):

```php
'routes' => [
    // …
    'sign_in' => 'sso/login',
    'sign_out' => 'sso/logout',
    'names' => ['sign_in' => 'oidc.login', 'sign_out' => 'oidc.logout'],
],
```

- The button links to `route('oidc.login')` (`route('oidc.login', 'company')` for another provider). The `auth` middleware still sends guests to the app's own `login`.
- Point the sign-out button at `route('oidc.logout')`: it signs out both kinds, a session of the app's own login here only and an SSO session at the provider too. The app's own logout route can stay or go.
- A user of the app's login and a person who signs in with SSO are two users until the person links them (below). `RequireRecentVerification` is for SSO sessions: one of the app's own login that it sends to the provider comes back signed in as the provider's person, the same user only once they're linked.

## Linking accounts

A signed-in user of the app's own login connects their SSO identity from a page of the app, their settings, say:

```blade
<form method="POST" action="{{ route('oidc.link') }}">
    @csrf
    <button type="submit">Connect your company account</button>
</form>
```

Both link routes want the password confirmed recently: Laravel's `password.confirm` middleware sends the person to the app's `password.confirm` route first (Breeze and Fortify have one; it brings them back to the page they came from) when they last confirmed more than `auth.password_timeout` seconds ago (three hours). `routes.link_middleware` names middleware of your own to take its place.

It sends them to the provider to sign in, bound to that user and that browser session. When the sign in comes back to them, the person's `sso_identities` row points at their user, their session is an SSO session from then on, and they land on the page they came from. It's refused, with the flash `error`, when:

- the identity is linked to another user already (one who signed in with SSO before, say: merging two users is the app's job), or this user to another person of that provider;
- it comes back to another browser session (a link someone else started), or after they signed out or another user signed in there;
- the user has no password: they can't have confirmed one, whatever their session says (show the button only to users with a password);
- the user's model implements `MustVerifyEmail` and they haven't verified their address: it may be someone else's, who would find the identity linked to their account.

A password reset disconnects every identity linked to the account and ends the sessions each signed in (the connector listens for `Illuminate\Auth\Events\PasswordReset`, which Breeze's and Fortify's resets fire): a reset proves who holds the mailbox, and whoever registered the address before its owner came may have connected their own. The owner connects theirs again.

A user disconnects an identity the same way, the person's next sign in with it being someone new. Every session it signed in ends, in other browsers and this one if it did; a session signed in another way stays:

```blade
<form method="POST" action="{{ route('oidc.unlink') }}">
    @csrf
    @method('DELETE')
    <button type="submit">Disconnect your company account</button>
</form>
```

It's refused, with the flash `error`, when it would leave them no way to sign in: no password and no other identity, or, for a user at an SSO domain, no identity at that domain's provider (no other signs them in, nor their password).

With `users.subject_column`, linking sets that column on the user when it's empty, and disconnecting empties it.

No identity is ever linked silently to a user with a password. Automatic linking is off by default: a provider you trust to verify addresses may set `link_by_verified_email`. A first sign in whose `email_verified` is exactly `true` (the `email` scope, which the provider's `scopes` have to ask for; a Lanyard IdP gives only the pairwise `sub` without it) is then linked to the one user whose email (`users.email_column`) is exactly that address, compared byte for byte (not as MySQL's collations compare), if that user has no password (`getAuthPassword()` empty: invited and never set one, say) and verified the address here (the model implements `MustVerifyEmail` and `hasVerifiedEmail()`). Never one with a password: whoever set it may have claimed the address before its owner came. Otherwise accounts go by the provider's issuer and `sub` alone.

## SSO required per email domain

```php
'domains' => ['company.com' => 'company'],   // domain => provider name
```

For the default provider alone, `OIDC_DOMAINS=company.com,eu.company.com` does the same without the config file.

People at such a domain sign in through its provider only, so its policy (access, minimum levels, single logout, signals) holds for them; other domains keep the app's own login. A domain matches in every spelling of it, configured or in an email (NFKC, then IDNA UTS #46 to ASCII, lower case, no trailing dot: `BÜCHER.example.` is `xn--bcher-kva.example`), and only itself: a look-alike is another domain, and so is a subdomain (`eu.company.com` doesn't go to `company.com`'s provider; list it as well).

What the app does on each password path:

| Password path | What the app does |
|---|---|
| Login through `Auth::attempt()`, Breeze or Fortify (two-factor on or off) | nothing: the connector replaces the user providers with subclasses of its own |
| `Fortify::authenticateUsing()`, or any login that checks the password itself | `assertMayUsePassword($user)` once the password is right |
| A reset through a password broker (Breeze's and Fortify's routes) | nothing: the connector wraps the brokers |
| A reset that saves the password itself | `assertMayUsePassword($user)` before it saves |
| Registration (Fortify's `CreateNewUser::create()`, Breeze's `RegisteredUserController::store()`) | `assertMayUsePassword($email)` first |

In detail:

- **Email first.** The login page asks for the email first and posts it to `route('oidc.email')`. An address at a configured domain goes straight to its provider, with `login_hint`; any other goes back to the page it came from, the email as old input for the password step:

  ```blade
  @if (old('email'))
      {{-- the app's own email and password form, the email filled in --}}
  @else
      <form method="POST" action="{{ route('oidc.email') }}">
          @csrf
          <input type="email" name="email" autocomplete="username" required>
          <button type="submit">Continue</button>
      </form>
  @endif
  ```

- **The provider has to vouch for the domain.** A sign in started for a domain only comes back with an email the provider verified (`email_verified` `true`) at that domain, so a provider that signs in people of many domains can't hand back someone else. A sign in or link whose email is at a domain of another provider is refused, and so is one that resolves, through an earlier link, to a user whose stored email is at another provider's domain, whatever email the token carries, or none.
- **The password path is closed.** A login with an email at a configured domain is refused with a validation error on the email field ("company.com accounts sign in with single sign-on."), before they're signed in or sent to a two-factor challenge. The address typed decides, before anyone is looked up, so the right password, a wrong one and an address nobody has all read the same. Any other password check refuses a user whose stored email is at such a domain once the password is right (a typed address MySQL's collations fold onto theirs). The connector replaces Laravel's `eloquent` and `database` user providers with subclasses of its own (still an `EloquentUserProvider` or `DatabaseUserProvider` to code that asks), so every password check through them refuses (`Auth::attempt()`, `validate()`, `once()`, HTTP basic, and Fortify's own login, two-factor on or off), and listens for `Illuminate\Auth\Events\Validated` for a guard on a provider driver of the app's own. Breeze and Fortify need no change. A login that checks the password itself, as in `Fortify::authenticateUsing()`, calls `Lanyard\Connect\SsoDomains::assertMayUsePassword($user)` with the user it found:

  ```php
  Fortify::authenticateUsing(function (Request $request) {
      $user = User::where('email', $request->email)->first();

      if ($user && Hash::check($request->password, $user->password)) {
          app(SsoDomains::class)->assertMayUsePassword($user);

          return $user;
      }
  });
  ```

  Called first with the address typed as well (`assertMayUsePassword($request->email)`), it refuses before the lookup, so a wrong password reads the same as a right one, as the user providers do.

- **Password resets are closed too.** The connector wraps Laravel's password brokers, so a reset link for an address at a configured domain is refused with the same error, and so is a reset with a token sent before the domain was configured: first by the address typed, whether or not anyone has it, so the answer tells nothing about accounts, then by the stored email of the user it finds. No token is made and nothing is sent. Breeze's and Fortify's reset routes (`Password::sendResetLink()`, `Password::reset()`, `Password::broker()`) need no change. A reset that doesn't go through a broker calls `assertMayUsePassword($user)` before it saves the password.
- **Registration calls the check.** It's the app's own code, so it calls `assertMayUsePassword()` with the email it was given, before it validates or creates anything: in Fortify's `app/Actions/Fortify/CreateNewUser.php`, first in `create()`; in Breeze's `RegisteredUserController`, first in `store()`, with `$request->string('email')->value()`:

  ```php
  public function create(array $input): User
  {
      app(SsoDomains::class)->assertMayUsePassword((string) ($input['email'] ?? ''));

      Validator::make($input, [/* … */])->validate();

      return User::create([/* … */]);
  }
  ```

  Without it, a registered password still signs nobody in (the login check above), but the account exists.
- Turning a domain on doesn't end the sessions or remember-me cookies of the app's own login those users have: end them (and clear their `remember_token`) when you do.

## Sessions

`sso_sessions` holds a row per signed-in session: provider, `sub`, `sid`, the session ID and `created_at`, written and compared in UTC whatever `app.timezone` is (on MySQL, set the connection's `timezone` to `+00:00`). A logout token from a provider is only looked up among that provider's rows:
- with a `sid`, it ends the local sessions of that `sid`; without one, every session of that `sub`.
- only sessions that began before the token's `iat` (plus `leeway`) end, so a late or repeated logout never ends a newer sign in.
- sessions end in `session_store` (default: the app's session driver), so this works on the database, file, cache and Redis drivers. On the cookie driver nothing can be ended from outside, and `EnsureSsoSessionIsLive` signs the browser out on its next request instead.
- the same token twice gets a 400. The same `jti` in a new token (a Lanyard IdP signs one per attempt, so a retry after a lost answer looks like this) gets a 200 and isn't carried out twice. If carrying it out fails, the `jti` is forgotten, so the retry goes through.

`EnsureSsoSessionIsLive` is added to the `web` group ahead of authentication (`live_sessions.groups`; add `api` when an SPA calls the app's API with its session, as Sanctum's `statefulApi()` does, since on the cookie session driver this check is what ends such a session; requests without a session are left alone). It signs out a session whose provider session was logged out, found by `sid`, or without one by the session ID. Sessions signed in some other way are left alone.

`RequireRecentVerification` sends a session the provider verified longer ago than `max_age` (or the route's own: `RequireRecentVerification::class.':60'`) back with `max_age`, and the callback checks the new `auth_time` itself, counting `max_age` as the provider does: from `max_age` seconds ago, or from when the app sent the person off when that's earlier (less `leeway`). So someone who takes longer than `max_age` to verify still gets through: the visit that sent them is let in once on that verification, while the sign in it started could still finish (10 minutes), and the next visit past `max_age` asks again.

`lanyard-connect:prune` runs daily on the app's scheduler (`schedule`; false to schedule it yourself). It forgets the rows of sessions that ended on their own. On the cookie session driver it can't tell which those are, so it stays out of the schedule.

## Security events (Shared Signals)

A provider that sends CAEP events pushes them to `POST api/ssf/events` (RFC 8935; `routes.ssf_events`, `false` leaves it out). Register that URL as the app's stream there (on a Lanyard IdP: `lanyard:client-settings <client-id> --ssf-push=https://your-app/api/ssf/events`). The SET's `iss` names the provider (one this app has no provider for is `400 invalid_issuer`), and its keys come from the provider's `/.well-known/ssf-configuration{issuer path}`, whose `issuer` has to be the provider's, through the same key lookup as ID tokens (fetched again at most once a minute). Each SET is checked for `typ` `secevent+jwt`, RS256, `iss`, `aud` exactly this client, no `sub` or `exp`, a `jti`, an `iat` within 24 hours, one event and a subject; a refusal is `400` with RFC 8935's `err`, an accepted SET `202`. The receiver acts before it answers, so a failure is a `500` and the provider sends it again.

- **session-revoked** ends the local sessions of that provider session (a complex subject naming the session by its `sid`), or every session of the person.
- **credential-change** ends every session of the person when a password is changed or deleted, or any credential revoked or deleted, but not when one is added (`signals.credential_change`: `revoked`, the default; `sign_out` on every change; `ignore`).
- **assurance-level-change** that falls (or doesn't say which way) makes `RequireRecentVerification` ask again: it refuses an `auth_time` from before the fall (`sso_sessions.step_up_lapsed_at`). One that rises does nothing. An app that reads `oidc.claims.auth_time` itself also checks `SsoSessions::stepUpLapsedAt()`.
- Every one of these also drops the cached introspection answers about the person (below). Any other event type, or a subject this app doesn't know, gets `202` and nothing.

Only sessions that began before the event are touched, so a late or repeated event never ends a newer sign in; there's no `jti` store. Back-channel logout and the receiver end sessions through one action (`SsoSessions::end()`), and a SET is never taken as a logout token, nor the other way round. A provider's SSF configuration that can't be fetched gets a `503`, so the provider sends again; junk posted under a provider without SSF doesn't mark it unreachable for signing in.

## Migrations

One migration per table, `sso_sessions` and `sso_identities` (named in `lanyard-connect.tables`), run from the package by the app's `php artisan migrate`. To change a table, run your own copies instead:

```bash
php artisan vendor:publish --tag=lanyard-connect-migrations   # copies them into database/migrations, under the same names
php artisan vendor:publish --tag=lanyard-connect-config       # then set run_migrations to false
php artisan migrate
```

With `lanyard-connect.run_migrations` false, `migrate` runs none of the connector's migrations, only your copies. A copy keeps the name of the migration it replaces, so a database that already ran the connector's counts it as run, and a copy published before the switch is turned off takes its migration's place rather than running twice. When a later version adds a migration, publish again: `vendor:publish` adds the new files and leaves your edited copies alone.

The connector reads and writes every column its migrations create, so keep each one with its type and whether it may be null; add columns of your own only nullable or with a default. Keep the unique indexes too: `session_id` in `sso_sessions` (one row per local session) and (`issuer`, `sub`) and (`issuer`, `user_id`) in `sso_identities` (one user per person and provider, one person per user and provider).

## Shadow users

The app's user for each person holds nothing but the provider's subject, unless it's a user of the app's own login that the person linked ("Linking accounts"). By default an `sso_identities` row per (issuer, `sub`) points at a user created empty, so the same `sub` from two issuers is two people. An app with one provider can keep the subject in a column of its users table instead (`users.subject_column`). The model is the web guard's, or `users.model`.

## With another OpenID client

The session parts work with any client that validates the ID token:

1. Configure the provider (issuer, client ID and secret), so logout tokens can be checked.
2. Set `routes.sign_in`, `routes.initiate_login` and `routes.sign_out` to `false` if you have your own. Keep `routes.callback`, where step-up comes back, and `routes.backchannel_logout`.
3. Once your client has signed the person in (after `Auth::login()`, which regenerates the session ID), call:

   ```php
   app(\Lanyard\Connect\SsoSessions::class)->remember($request->session(), 'default', $claims);
   ```

   with the validated ID token's claims (at least `sub`; `sid` and `auth_time` when it has them).

A step-up through the connector keeps the user the person is already signed in as, however your client signed them in.

Without a `sid`, a session is known by its ID. If you regenerate the session ID later, call `remember()` again, or the person is signed out on their next request.

## Directory (Lanyard profile)

`people($subs)` on `Lanyard\Connect\Directory` (from the container, for the default provider) names people who signed in to this app, and `invite($email, $url)` has the IdP email an invitation. It calls the IdP as the client (client credentials, `directory.read directory.invite`), caches look-ups encrypted for `directory.cache_ttl` seconds, and is refused for a standard provider. A provider that can't be reached, or answers the client token request with a 5xx, throws `ProviderUnreachable`, as sign in does.

## MCP servers

`Lanyard\Connect\Http\Middleware\AuthenticateAgent` protects a [`laravel/mcp`](https://github.com/laravel/mcp) server's route with agent tokens from the default provider: `Mcp::web('/mcp', MyServer::class)->middleware(AuthenticateAgent::class)`, after `Mcp::oauthRoutes(registration: false)`, with `config/mcp.php`'s `authorization_server` set to your provider's issuer. Set `lanyard-connect.agents.resource` (`OIDC_MCP_RESOURCE`) to the server's URL exactly as registered at the provider (on a Lanyard IdP: `lanyard:client-settings <client-id> --resource=https://your-app/mcp`); without it the middleware throws `ConnectMisconfigured`. The connector doesn't require `laravel/mcp`: your app does.

Each agent token is checked at the provider's introspection endpoint with your app's client ID and secret, and must be active, bound to exactly that resource (never one built from the request), unexpired and carry `mcp:use`. The person's shadow user (created on first use) is then the request's user, and the agent's client ID and scopes are in the request attribute `lanyard.agent`. A refusal is `401 invalid_token` (no `error` without a token) or `403 insufficient_scope`, with `WWW-Authenticate: Bearer` naming the resource's metadata; a provider that can't be reached or is limiting your app's introspections (`429`) is a `503` with the provider's `Retry-After`, any other error answer your app's `500`, never a `401`. Active answers are cached in your cache store for at most 30 seconds and never past the token's expiry, keyed by the token's SHA-256, so a revoked token can still be used for up to 30 seconds, unless a security event about the person arrives first (above), which drops theirs. Put a `throttle` on the route: every unknown token costs a call to the provider.

Known `laravel/mcp` 1.2 caveats:

- Call `Mcp::oauthRoutes(registration: false)`. Its registration route needs Passport (a `500` without it) and would let anyone register clients; agents are registered at your provider instead.
- `oauthRoutes()` also serves `/.well-known/oauth-authorization-server` and `/.well-known/oauth-authorization-server/{path}` on your app, built from Passport's routes: a `500` without Passport, and in an app that runs Passport, your Passport endpoints under your provider's issuer. Spec-following clients go to the issuer in `authorization_servers` and never read it. To serve nothing there, register your own `GET /.well-known/oauth-authorization-server` before calling `oauthRoutes()` and your own `{path}` route after it (the later route wins).
- `laravel/mcp` replaces a `401`'s `WWW-Authenticate` with `Bearer realm="mcp", resource_metadata="…"`, dropping the middleware's `error` and `scope`; clients still find the metadata, which needs `oauthRoutes()` (without it the header has no `resource_metadata` at all). A `403 insufficient_scope` keeps the middleware's header, `scope="mcp:use"` included.
- `laravel/mcp` builds the metadata's `resource` from the request's host (`url('/'.$path)`). The middleware never does: it compares the token's audience with `agents.resource`. Trust only your own host (Laravel's `TrustHosts`, or `URL::forceRootUrl(config('app.url'))`), so the metadata names the resource you registered and agents ask for a token the middleware accepts.

## Tests

```bash
composer install && vendor/bin/phpunit    # in its split, lanyardphp/lanyard-connect
vendor/bin/phpstan
```

Orchestra Testbench, against a fake provider served through `Http::fake()`. In the monorepo (`lanyardphp/lanyard`), from its root, `bin/ci/package-tests connect sqlite|pgsql|mysql [--prefer-lowest]` runs the suite as a stranger would install it. `tests/Unit/ArchitectureTest.php` fails if anything here references Lanyard's core, Keyring, Passport or `App\` (any name in a docblock included), and on any Foundation helper, facade, service lookup or time read past the injected clock (`docs/dependency-injection.md`): the connector gets what it uses through the container.
