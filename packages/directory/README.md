# lanyard/directory

The directory API for [Lanyard](../lanyard), as an opt-in module: a relying party looks up the names and email addresses of the people who signed in to it, and invites people to it by email, through the identity provider. Nothing else about anyone is exposed, and an invite never says whether an address has an account.

## Install

In 0.x a patch version keeps working with code that uses what [the public API](https://github.com/lanyardphp/lanyard/blob/main/docs/public-api.md) lists, while a minor version may still break it before 1.0.0, and `lanyard/lanyard`'s `UPGRADING.md` says what each version asks of a host; `composer require` writes the version it installs with a caret (`^0.2.0`), which takes that minor version's patch versions and never the next minor version. The five packages are released together, at the same version. Not on Packagist yet: until it is, add the repository [the install docs](https://github.com/lanyardphp/lanyard/blob/main/docs/install.md#before-packagist) give before the `composer require` below. MIT licensed.

Requires PHP 8.5 or later (tested on 8.5 and 8.6), Laravel 13.9 or later (Lanyard's floor; 13.32 on PHP 8.6, as Lanyard's README says; the package itself requires the `illuminate/*` components it uses, not `laravel/framework`) and `lanyard/lanyard` with an adapter, a mailer, and a queue worker unless the queue is `sync` (invitations are queued).

```bash
composer require lanyard/directory
```

Installing it is opting in. It adds two scopes to Lanyard's list, which a client only gets when registered with them, and needs tokens of its own (client credentials):

```bash
php artisan lanyard:client "Shop" --redirect-uri=https://shop.example/callback \
    --scope=openid --scope=email --scope=profile --scope=directory.read --scope=directory.invite \
    --client-credentials
```

## The API

Under `{lanyard.routes.prefix}/directory` (`/oidc/directory` by default). Every call takes a client credentials access token from Lanyard's token endpoint, as a bearer token, with the call's scope. A person's token, a token without the scope, or none at all is refused by Lanyard's bearer middleware as RFC 6750 says (`401` with `WWW-Authenticate: Bearer …`, or `403 insufficient_scope`).

### `GET /users?sub[]=…` (`directory.read`)

```json
{"data": [{"sub": "…", "name": "Ada Lovelace", "email": "ada@example.com"}]}
```

Name and email for each subject asked about, but only for people who signed in to the calling client (they have a grant there) and may still use it (Lanyard's access: the client is open to everyone, or they're assigned to it, in person or through a group), by the subject that client knows them by. Anything else is left out without saying why: someone who never signed in to this client, someone who no longer has access to it (a former member shows as a deleted person does), a subject another client knows them by (even in the same sector), someone whose account is gone. Exact matches only, no search, at most `max_batch` (50) subjects a call, so there is nothing to page through. The values come from Lanyard's claims resolver for those of the `email` and `profile` scopes both registered for the client and granted at the person's latest sign in there, so they are no more than the client got at that sign in: `email` is null unless the client has the `email` scope and the person granted it, `name` the same for `profile`, and someone whose latest sign in asked for `openid` alone comes back with their `sub` and nothing else. A lookup never carries the `groups` claim or a claim the client maps to the user model: those come only with a sign in or userinfo.

### `POST /invites {email, invite_url}` (`directory.invite`)

```json
{"status": "accepted"}
```

Always `202`, whether or not the address has an account and whether or not it's sent, so it tells the client nothing about who has an account or access. It's sent only to someone who could sign in to the client: an account holder who may use it, or an address without an account when the client is open to everyone (a new account has no group yet, so a client open only to those assigned can't invite a new person; an operator makes the account and gives it access first). Nothing that depends on the address runs before the answer: whose it is and whether they could sign in are decided after the response, then the email goes out (a queued `SendDirectoryInvite`) and the invite is announced (`DirectoryCalled`, with the account and whether it was sent), so every case takes the same time. `invite_url` has to be on one of the client's redirect origins (scheme, host and port), so the provider's email can't be made to send people anywhere else.

- An account holder (found through Lanyard's `People::findByLogin()`) is emailed the client's link.
- Any other address is emailed a signed link to the provider, which names the address only by a MAC under `LANYARD_SECRETS`, so it isn't in any URL or log, nor can a guess be checked against it. Opened by a guest, it sends them to your registration (`registration_route`) and keeps the invitation in their session for 7 days; once they're signed in, it carries on to the client's link.

One client sends one address at most `invites_per_recipient_per_hour` (5) invitations an hour, counting those not sent for want of access; more are still answered `202` and not sent.

### Errors

The directory answers its own refusals as [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457.html) problem details (`application/problem+json`), whatever the request accepts. Each has `type` `about:blank`: the status says what went wrong.

- `422`: an invalid request, with each invalid field, the rule it failed as a `code`, and a message:

  ```json
  {"type": "about:blank", "title": "Unprocessable Content", "status": 422, "detail": "The request has 1 invalid field.",
   "errors": [{"field": "invite_url", "code": "own_origin", "detail": "The invite link has to point at one of the app's own redirect origins."}]}
  ```

  Codes: `required`, `array`, `list`, `max`, `string`, `email`, `url`, and `own_origin` for an invite link off the client's origins.
- `429`: too many calls from this client this minute (`per_minute`, and `invites_per_minute` for invites), with `Retry-After`.

Consumers should ignore members they don't know: new ones may be added.

## Registration

The module doesn't register anyone: your registration does, and decides who may. Let it ask the module whether the browser holds an invitation for the address being registered:

```php
use Lanyard\Directory\Contracts\Invitations;

public function allows(Request $request, string $email): bool
{
    return app(Invitations::class)->holdsInvitationFor($request, $email);
}
```

`holdsInvitation($request)` says whether it holds one at all, for the page to say so. Both also take the browser's session instead of the request, for code that has no request (a listener). `link($email, $to)` on `Lanyard\Directory\Invitations` (from the container) makes an invitation link yourself, for an admin's invite.

An invitation carries on only for its invitee. When someone else signs in with Lanyard's guard (`lanyard.guard`) in a browser that opened one, a shared one say, the module forgets it: the invitation held for registering, the page Lanyard keeps to carry on to, and `url.intended` when that's the invitation link. The invitee is the account whose `email` attribute is the address invited.

## Events

Every call dispatches `Lanyard\Directory\Events\DirectoryCalled` (client ID, client name, `lookup` or `invite`, what it was about: counts asked and found, or the address and whether it was sent; and `userId`, the account an invitation's address belongs to, null when there is none and for a lookup). An invite's is dispatched after the response. It carries IDs, not models, so a queued listener puts no user on the queue. [lanyard/keyring](../keyring) writes it to Keyring's security log, as an invited account holder's entry; listen to it yourself for any other audit log.

## Configuration

`config/lanyard-directory.php` (`php artisan vendor:publish --tag=lanyard-directory-config`):

- `routes.api` (null: `{lanyard.routes.prefix}/directory`) and `routes.invitation` (null: `{lanyard.routes.prefix}/invitations/continue`): the paths, which never leave Lanyard's prefix unless you say so.
- `registration_route` (`register`): the route name a guest with an invitation is sent to.
- `max_batch` (50), `per_minute` (60), `invites_per_minute` (10), `invites_per_recipient_per_hour` (5).

The invitation route runs in `lanyard.routes.middleware` (the host's `web` group), so it has the session.

### Environment variables

None of its own: its settings are the keys above. Lanyard's own (`LANYARD_SECRETS`, `LANYARD_ISSUER` and the rest) are in the table in lanyard/lanyard's README.

## Developing

```bash
composer install && vendor/bin/phpunit    # in its split, lanyardphp/lanyard-directory: its own Testbench suite, on Lanyard's fake host, SQLite in memory
vendor/bin/phpstan                        # level 7
```

In the monorepo (`lanyardphp/lanyard`), from its root, `bin/ci/package-tests directory sqlite|pgsql|mysql [--prefer-lowest]` runs the suite as a stranger would install it, its siblings from `packages/`. `tests/ArchitectureTest.php` fails on any reference to `Keyring\`, `Inertia\`, `Laravel\Passport\` or `App\` (any name in a docblock included), and on any Foundation helper, facade, service lookup or time read past the injected clock (`docs/dependency-injection.md`).
