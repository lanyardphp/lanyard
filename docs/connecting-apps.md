# Connecting apps

Every app that signs in through Lanyard is one of its clients: an operator registers it, says who may use it, and it signs people in with OpenID Connect's authorization code flow. This page takes three kinds in turn:

1. [A Laravel app](#a-laravel-app), with `lanyard/connect`.
2. [Any other OpenID client](#any-other-openid-client): another framework or language, or a ready-made app with an OpenID Connect login.
3. [An MCP client](#an-mcp-client): an agent calling one of your apps' MCP servers for a person.

The commands below run in the identity provider's app, as `php artisan …`; on [the server](https://github.com/lanyardphp/server), its install guides say how (`docker compose exec app php api/artisan …` with Docker). The server's console registers apps too: Apps, then Add app. Either way a new app admits nobody until a group or a person is given access to it, or it's opened to everyone, and the command and the console say so. [`lanyard/lanyard`'s README](../packages/lanyard/README.md) is the reference for everything a client can be given ("Clients", "Access governance", "Refresh tokens and revocation", "Agents").

## A Laravel app

[`lanyard/connect`](../packages/connect/README.md) is the app side: sign in and out, back-channel logout, step-up, security events and, with a Lanyard provider, the directory. Run [its install](../packages/connect/README.md#install), then set the provider in the app's `.env`:

```dotenv
OIDC_ISSUER=https://id.example.com
OIDC_CLIENT_ID=…
OIDC_CLIENT_SECRET=…
OIDC_PROFILE=lanyard
```

`OIDC_PROFILE=lanyard` holds the provider to what Lanyard always sends (a `sid` in every ID token, a `typ` on every logout token, `acr` as `aal1` to `aal3`) and gives the app the directory ("Profiles" in connect's README).

Register the app at the provider. In the server's console: Add app, with its name, Confidential, the redirect URI `https://billing.example/auth/callback`, its home page after logout and the back-channel logout URI `https://billing.example/api/oidc/backchannel-logout`. The app's page then shows the client ID and, this once, the secret; its Access tab says who may use it. Or from the shell:

```bash
php artisan lanyard:group create staff --display-name="Staff"
php artisan lanyard:client "Billing" \
    --redirect-uri=https://billing.example/auth/callback \
    --post-logout-redirect-uri=https://billing.example \
    --backchannel-logout-uri=https://billing.example/api/oidc/backchannel-logout \
    --access=staff
```

It prints the `OIDC_CLIENT_ID=` and `OIDC_CLIENT_SECRET=` lines for the app's `.env`. The secret is stored hashed, so copy it then. `--access` takes groups, comma-separated, or `everyone`; `lanyard:member add staff ada@example.com` puts someone in the group.

Then, as the app needs them:

- **Security events** (CAEP: a session revoked, a credential changed, an assurance level that fell): `lanyard:client-settings <client-id> --ssf-push=https://billing.example/api/ssf/events`. The console shows the stream on the app's "Logout and signals" tab.
- **The directory** (looking up and inviting the people who use the app, with `lanyard/directory` at the provider, as on the server): register it with `--client-credentials --scope=openid --scope=email --scope=profile --scope=directory.read --scope=directory.invite`.
- **The launcher** (the provider's list of a person's apps): `lanyard:client-settings <client-id> --initiate-login-uri=https://billing.example/auth/initiate-login`, or Launcher link on the app's Sign-in tab.
- **Refresh tokens, the groups claim and an MCP server**: below, as for any other client.

An app with a login of its own keeps it, in one of the three setups [the install docs](install.md#connect-an-app) list.

## Any other OpenID client

Any client that speaks OpenID Connect signs in the same way. Lanyard has no dynamic registration: register the client as above, with the URIs it uses. For a wiki, much as lanyardphp/server's conformance setup registers the OpenID Foundation's test suite:

```bash
php artisan lanyard:client "Wiki" \
    --redirect-uri=https://wiki.example/oauth2/callback \
    --post-logout-redirect-uri=https://wiki.example/ \
    --backchannel-logout-uri=https://wiki.example/oauth2/backchannel-logout \
    --scope=openid --scope=email --scope=profile --scope=groups \
    --refresh-tokens --access=staff
```

Configure the client with the issuer, and let it read the rest from discovery: `{issuer}/.well-known/openid-configuration`, also served as OAuth authorization server metadata at `/.well-known/oauth-authorization-server{issuer path}`. The endpoints' paths depend on the host (`oidc/…` by default, `oauth/…` on the server), so never type them in. What the client has to do, and what it gets:

- **The code flow with PKCE.** `response_type=code` and `response_mode=query` only, with `S256` PKCE on every request (`plain` is refused). `--pkce-optional` lets a client sign in without PKCE; keep it for one that can't send it (the conformance suite's clients rarely do). `state` comes back, a `nonce` (up to 255 characters) goes into the ID token, and every answer carries `iss` (RFC 9207). There are no request objects (`request`, `request_uri`).
- **Redirect URIs** match exactly, and outside `local` and `testing` they, the post-logout and the back-channel URIs are https. A native app's `http://127.0.0.1/callback` or `http://[::1]/callback` matches on any port (RFC 8252). A private-use scheme (`com.example.app:/callback`) isn't accepted, in any environment: a phone app uses an https link it claims (Universal Links on iOS, App Links on Android; RFC 8252 section 7.2), and a desktop app the loopback redirect.
- **Client authentication**: `client_secret_basic` or `client_secret_post`. A client that can't keep a secret, a native or browser app, is registered `--public` (in the console, "Public, with PKCE"): it gets no secret, authenticates with `client_id` alone (`none`) and always sends PKCE. A secret is at least 40 characters. To change one without downtime, the console's "Make a new secret…", or registering the client again (`lanyard:client --id=<client-id>` with its options) with `--keep-previous-secret-for="24 hours"`, keeps the old one working beside the new one for that long (`previous_secret_max_hours` at most).
- **Tokens.** The ID token is signed RS256 with the key its `kid` names in the JWKS, lasts five minutes and carries `iss`, `sub`, `aud`, `azp`, `iat`, `exp`, `auth_time`, `acr`, `amr`, `sid` and the `nonce`. The keys rotate monthly, each new one in the JWKS at least an hour before it signs, so a client caching the JWKS (it may for an hour) fetches it again only for a `kid` it doesn't have. The access token is opaque, not a JWT, and lasts an hour: send it to userinfo (in the `Authorization` header or a form body), never parse it.
- **A subject per app.** `subject_types_supported` is `pairwise` alone: each client knows a person by a `sub` of its own, random and stored, so two apps can't match their users by it. Key your users by issuer and `sub`, never by email address. The apps of one product can share one: register each with the same `--sector=example.com`, fixed once anyone has signed in.
- **Levels: `acr` and `amr`.** `acr_values_supported` lists what the host can establish: `aal1`, `aal2` and `aal3` on Keyring (the server), and on `lanyard/laravel` the levels the host declares (`aal1` alone out of the box). Ask with `acr_values=aal2`, or with an essential `acr` in the `claims` parameter (one naming a level the host doesn't list gets `access_denied`). The provider holds every sign in to the strictest of what the app asks and the minimums of the provider, the app and the person's groups, so `acr` may be higher than asked; an app can't lower it. `acr_values` is a request, though: an app that needs a level checks `acr` in the ID token. `amr` names the methods as RFC 8176 does (`pwd`, `otp`, `hwk`, `swk`, `mfa`). `max_age` and `prompt=login` ask for a fresh verification, and `prompt=none` never shows a page: it answers `login_required`, `consent_required`, `interaction_required` or `access_denied` instead.
- **Scopes and claims.** `openid` is required. A new client is registered for `openid`, `email` and `profile`; `groups` (the person's groups that the client may see, "The groups claim" in the core's README), the directory's scopes and `mcp:use` are given only when named. A scope the client isn't registered for, or that the provider doesn't know, is left out of what it's granted. `email` gives `email` and `email_verified`, and `profile` the name and `updated_at`, any other standard profile claim the host's claims resolver gives, and the claims the operator mapped for the client. The ID token carries none of them: they come from userinfo, or by name through the `claims` parameter, within the client's scopes. A client registered `--third-party` (an app another organisation runs) asks each person to consent before it gets anything.
- **Refresh tokens** are off unless the client is registered for them (`--refresh-tokens`, or Refresh tokens on the app's Sign-in tab). Then every sign in gets one: Lanyard doesn't use `offline_access`, which is left out as a scope it doesn't know. Each works once, so keep the new one each refresh returns: using an old one again revokes every token of that sign in. They last 14 days at most (`LANYARD_REFRESH_TOKEN_TTL`) and never outlive the person's session at the provider, and a refresh is refused (`invalid_grant`) once the person has lost access to the app or a minimum level applies that the sign in didn't meet. Revoke them at `revocation_endpoint` (RFC 7009) when the person signs out.
- **RP-initiated logout.** Send the browser to `end_session_endpoint` with `id_token_hint` (the ID token of this sign in), `post_logout_redirect_uri` (one of those registered for the client, exactly) and `state`, which comes back with it. With a hint for the person's current session they're signed out at once; without one, Lanyard asks them first, so a plain link can't sign anyone out. Signing out there ends the session at the provider, and every app the person signed in to with it gets a back-channel logout token.
- **Back-channel logout.** With a back-channel logout URI registered (`backchannel_logout_session_supported` is true), the provider POSTs a `logout_token` form field when the person's session there ends, or when they lose access to the app: RS256, `typ` `logout+jwt`, with `sub` and `sid` (the ID token's, one per app and session, so it links nobody across apps) and a two-minute `exp`. End the app's sessions with that `sid`. Answer with any 2xx. A 5xx, a 408, a 429 or a network error is tried again, five attempts in all over about 20 minutes (longer when the answer's `Retry-After` asks, up to 15 minutes a wait), each with the same `jti` and a fresh `exp`; anything else (a redirect, another 4xx) is given up at once. So a `jti` seen before is the same logout sent again after an answer that got lost: answer it 2xx. Outside `local` and `testing` the URI has to reach a public address.

Apps that receive Shared Signals get security event tokens too ("Security event streams (SSF)" in the core's README). lanyardphp/server runs the OpenID conformance suite's provider plans for discovery, the basic code flow, RP-initiated logout and back-channel logout and fails none, and CI runs them against a fresh Breeze app with `lanyard/laravel` too (`bin/ci/conformance laravel`, [testing](testing.md)).

## An MCP client

An agent, an MCP client acting for a person, gets a token for one of your apps' MCP servers, bound to that server alone. Two sides take part.

**The app with the MCP server** registers the server's URL as its resource, exactly as agents will name it (a confidential client): `lanyard:client-settings <client-id> --resource=https://billing.example/mcp`. A Laravel app protects the route with `lanyard/connect`'s `AuthenticateAgent` and `laravel/mcp`, with `OIDC_MCP_RESOURCE` set to the same URL ("MCP servers" in connect's README). On another stack, the app answers a request without a token with a 401 whose `WWW-Authenticate` names its protected resource metadata (RFC 9728), lists the issuer under `authorization_servers` there, and checks each token at `introspection_endpoint` (RFC 7662) with its own client ID and secret: the answer is `active: true` only for a token bound to its own resource, while the person may use both the agent and the app, and the token's `scope` has to include `mcp:use`.

**The agent** is known by a client metadata document, or registered by an operator.

A metadata document (draft-ietf-oauth-client-id-metadata-document) lets an agent nobody registered use the URL of a JSON document it serves as its `client_id`. It's off by default; turn it on and name the hosts you trust, exactly:

```dotenv
LANYARD_CLIENT_METADATA_DOCUMENTS=true
LANYARD_CLIENT_METADATA_DOCUMENT_HOSTS=agents.example.com
```

The document, as the relying party's demo agent serves it (`tests/relying-party/public/demo-agent.json`):

```json
{
    "client_id": "https://agents.example.com/billing-agent.json",
    "client_name": "Billing agent",
    "redirect_uris": ["http://127.0.0.1/callback"],
    "grant_types": ["authorization_code", "refresh_token"],
    "response_types": ["code"],
    "token_endpoint_auth_method": "none"
}
```

Its URL is https, with a path, at most 255 characters, and `client_id` is that URL. It declares no authentication method but `none` and no secret, and its redirect URIs follow the rule above. Lanyard reads at most 5 KB of it, follows no redirect, and keeps it for its `Cache-Control` max-age, within 300 and 3600 seconds (`LANYARD_CLIENT_METADATA_DOCUMENT_MIN_CACHE`, `_MAX_CACHE`). Such a client is public, always asks each person to consent, is open to everyone (the app whose resource it asks for decides who may use that), knows people by a subject of its own, asks only for a registered resource with `mcp:use`, and gets refresh tokens when `grant_types` lists `refresh_token`. Taking its host out of the list, or turning documents off, refuses it at once, refreshes included. "Agents by metadata document" in the core's README has every rule.

An agent without a document is registered as any other client is (here a public one), for the `mcp:use` scope, and given access as an app is: whoever it acts for must be allowed to use both it and the app.

```bash
php artisan lanyard:client "Billing agent" --public --third-party \
    --redirect-uri=http://127.0.0.1/callback --scope=mcp:use --access=staff
```

The flow, as a client following the MCP specification makes it, and as lanyardphp/server's `tests/e2e/sso-agents.spec.ts` drives it against the demo:

1. The agent calls the MCP server without a token and gets a 401 whose `WWW-Authenticate` names `resource_metadata`.
2. That metadata names the issuer under `authorization_servers`, and the issuer's `/.well-known/oauth-authorization-server` (RFC 8414) gives the endpoints, with `client_id_metadata_document_supported: true` while documents are on.
3. The agent sends the person's browser to `authorization_endpoint` with `response_type=code`, its `client_id`, a loopback `redirect_uri` (any port), `scope=mcp:use` (and `openid` for an ID token), `resource` (the MCP server's URL, as registered), `state` and an `S256` `code_challenge`.
4. The person signs in, if they aren't already, and is asked "Allow Billing agent?", with the document's host. Since the code goes to an address on their device, where any app could be listening, the page shows on every sign in (RFC 8252 section 8.6).
5. The code comes back at the loopback address, and the agent redeems it at `token_endpoint` with `grant_type=authorization_code`, `code`, `redirect_uri`, `client_id`, `code_verifier` and the same `resource`.
6. It calls the MCP server with `Authorization: Bearer <token>`, and the app introspects the token.

The person sees and revokes their agents on the host's agents page (`LANYARD_AGENTS_PATH`, `/agents` on the server), and admins see every agent in the console's Agents. A revoke, or the person losing access to the app, stops the agent's tokens; an app on `lanyard/connect` keeps an introspection answer for up to 30 seconds.
