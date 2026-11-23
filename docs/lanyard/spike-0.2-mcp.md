# Spike 0.2: AI agents (MCP) — findings

**Status: done.** All three questions are answered. The official TypeScript SDK client completed the whole flow (discovery, browser sign-in, code exchange, `initialize`, `tools/list`, `tools/call`) against a `laravel/mcp` server in the relying party, with our IdP as the authorization server. It needed about 40 lines of throwaway IdP changes on `spike/mcp`. Against the unchanged IdP the flow stops at the authorization request with `invalid_scope`.

## Setup (all local, nothing outward-facing)

| What | Where / version |
|---|---|
| IdP worktree | `~/Developer/scratchpad/tmp/lanyard-spikes/mcp/keyring-sso-idp`, branch `spike/mcp` (from `lanyard`), `php artisan serve` on `http://127.0.0.1:18100` (the issuer), SQLite |
| Relying party worktree | `.../mcp/keyring-sso-app`, branch `spike/mcp`, `http://localhost:18200`, SQLite, `laravel/mcp` v1.2.1 |
| Client | `.../mcp/client/agent.mjs`: `@modelcontextprotocol/sdk` 1.32.2 (`StreamableHTTPClientTransport` + an `OAuthClientProvider`), Playwright 1.65.0 for the sign-in, a loopback listener on `127.0.0.1:18300` for the callback. The TOTP code is copied from `tests/e2e/helpers.ts` (`totp`) and `sso.ts` (`nextTotp`), with its own `TMPDIR` |
| Agent client | Pre-registered and confidential: `oidc:client "Spike agent" --id=019a9a00-…-0000000000ac --redirect-uri=http://127.0.0.1:18300/callback` (`client_secret_basic`) |
| Commits (never merged) | IdP `405f727` spike(mcp): resource indicators, audience-bound tokens and RFC 7662 introspection. App `4e78b5f` spike(mcp): laravel/mcp server guarded by IdP token introspection |
| Run logs | `.../mcp/run-A.log` (unchanged IdP), `.../mcp/run-B.log` (spike IdP) |

The current MCP revision is **2026-07-28** ([versioning](https://modelcontextprotocol.io/specification/versioning)). SDK 1.32.2 negotiates the older handshake revision `2025-11-25`, which `laravel/mcp` 1.2.1 also supports (`src/Enums/ProtocolVersion.php:9-15`). The SDK v2 split packages (`@modelcontextprotocol/client` 2.4.0) exist, but the brief names `@modelcontextprotocol/sdk`, so the spike uses that. The requirements cited below are from the 2026-07-28 text.

## Q1. Can laravel/mcp point at an external authorization server and use our own token check?

**Yes to both, with caveats.** Proven end to end in run B.

The relying party's whole setup (`routes/ai.php` and one config value):

```php
// config/mcp.php: 'authorization_server' => env('OIDC_ISSUER'),
Mcp::oauthRoutes(registration: false);
Mcp::web('/mcp', SpikeServer::class)->middleware(AuthenticateAgentToken::class);
```

What `laravel/mcp` does (source in `vendor/laravel/mcp`):

- **Metadata pointing at another server works.** The protected resource metadata (PRM) builds `authorization_servers` from `config('mcp.authorization_server') ?? url('/')` (`src/Server/Registrar.php:187`; config key at `config/mcp.php:52`). Evidence: `GET /.well-known/oauth-protected-resource/mcp` returns `{"resource":"http://localhost:18200/mcp","authorization_servers":["http://127.0.0.1:18100"],"scopes_supported":["mcp:use"]}`.
- **Any middleware can guard the route.** `Mcp::web()` attaches `ValidateOrigin`, `ReorderJsonAccept`, `ValidateMcpHeaders` and `AddWwwAuthenticateHeader` (`Registrar.php:52-60`), and `->middleware(...)` appends ours inside them. Whenever our middleware returns a 401, `AddWwwAuthenticateHeader` adds `resource_metadata`, as long as `oauthRoutes()` registered the nested PRM route (`src/Server/Middleware/AddWwwAuthenticateHeader.php:22-38`). Evidence: `POST /mcp` without a token gets `401` with `WWW-Authenticate: Bearer realm="mcp", resource_metadata="http://localhost:18200/.well-known/oauth-protected-resource/mcp"`, and the SDK followed it.

Caveats (each is phase 5 connector work):

1. **`registration: false` is required.** The registration route needs Passport: `OAuthRegisterController.php:70-75` returns 500 without it, and `:82-87` creates a Passport client. Dynamic client registration is deprecated in MCP anyway.
2. **`oauthRoutes()` also registers a broken authorization-server metadata route on the app.** `Registrar.php:139-141,152-154,165-178` calls `route('passport.authorizations.authorize')`. Evidence: `GET http://localhost:18200/.well-known/oauth-authorization-server` returns 500 `RouteNotFoundException: Route [passport.authorizations.authorize] not defined`. Clients that follow the spec never fetch it, because they go to the issuer in `authorization_servers`. In a host app that does run Passport, it would advertise the host's Passport endpoints under Lanyard's issuer. The exact route is skipped when the app already has one (`Registrar.php:131-141`), but the `{path}` variant is always registered.
3. **The scope is fixed at `mcp:use`** (`Registrar.php:32,188`). The docs say custom scopes aren't supported ([laravel.com/docs/13.x/mcp](https://laravel.com/docs/13.x/mcp), "Using an Existing Passport Installation"). Lanyard v1 can live with that: `mcp:use` per resource, with the resource indicator telling resources apart.
4. **laravel/mcp owns the 401 `WWW-Authenticate` header.** It replaces whatever our middleware sets. Evidence: our middleware sent `Bearer error="invalid_token", scope="mcp:use", resource_metadata=…` and the client received only `Bearer realm="mcp", resource_metadata=…`. The header has no `scope` (the spec's scope selection SHOULD) and no `error`. The middleware is also pushed globally (`src/Server/McpServiceProvider.php:55`). Without `oauthRoutes()` it falls back to `Bearer realm="mcp", error="invalid_token"` with no `resource_metadata` at all (`AddWwwAuthenticateHeader.php:41-45`). Workarounds: keep `oauthRoutes()`, or name our own PRM route `mcp.oauth.protected-resource.nested`. 403 `insufficient_scope` responses are left alone.
5. **`resource` comes from `url('/'.$path)` on each request** (`Registrar.php:186`). The connector's audience check must compare with a configured canonical URI, never one rebuilt from the request's Host header.
6. **`ensureMcpScope()` adds `mcp:use` to a host app's own Passport scopes** whenever Passport is installed (`Registrar.php:206-220`). It's a side effect, but harmless.

## Q2. What does the IdP need?

| Capability | Required by the spec? | PoC today (evidence) | Spike |
|---|---|---|---|
| **Plain OAuth requests (no `openid`) carrying the resource's scopes** | In effect yes. Clients take scopes from the `WWW-Authenticate` `scope`, else from PRM `scopes_supported` ([authorization, Scope Selection Strategy](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization)), never `openid`. The SDK sent `scope=mcp:use` | **Refused.** Run A: the callback got `error=invalid_scope … hint=Check the mcp:use scope` (league: unknown scope). Behind that, `AuthorizeController.php:125` requires `openid`; curl on the spike IdP without `resource` gets `invalid_scope "ask for the openid scope"` | Allowed when `resource` is present; `mcp:use` added to the scope list |
| **Audience-bound tokens (RFC 8707 `resource`)** | Clients MUST send `resource` in the authorization and token requests. MCP servers MUST check that a token was issued for them and MUST NOT accept other tokens ([authorization, Resource Parameter / Token Handling](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization); [security considerations](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/security-considerations)). The AS SHOULD audience-restrict and answer `invalid_target` ([RFC 8707 §2, §2.1](https://www.rfc-editor.org/rfc/rfc8707.html)). An MCP server can only meet its MUST if Lanyard binds the token, so for us it's required | **Ignored.** league drops `resource`. Tokens carry no audience: `OpaqueTokenValidator.php:27-33` checks only ID, MAC, revoked and expiry, so an IdP token is good wherever `auth:api` is | Stored on the code, checked again at the token endpoint (`invalid_target` on a mismatch), kept in `oauth_access_tokens.resource`. An unknown resource gets `invalid_target` (curl, `resource=https://evil.example/mcp`) |
| **Consent** | Not a blanket MUST. For Client ID Metadata Documents (CIMD) and loopback redirects, the AS **MUST clearly display the redirect URI hostname**, SHOULD warn about loopback-only redirects, and SHOULD only redirect automatically to a URI it trusts ([security considerations](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/security-considerations)). The CIMD flow diagram shows a consent page ([client registration](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/client-registration)). The CIMD draft says to show the client ID's hostname ([draft-03](https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/)). So third-party agents need a screen; pre-registered first-party agents don't | **None.** A client that isn't first party gets `consent_required` (`AuthorizeController.php:100-101`), and so does `prompt=consent` (`:152`) | Not needed: the spike agent is first party (no `user_id`) |
| **Client ID metadata documents** | SHOULD, for both the AS and the client. Dynamic registration is deprecated (MAY). The AS MUST check that the document's `client_id` matches its URL and MUST match `redirect_uris` exactly ([client registration](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/client-registration)). Draft-03: never follow redirects, no shared-secret auth methods, block special-use IPs (SSRF), read at most ~5 KB, `iss` MUST be in the authorization response, advertise `client_id_metadata_document_supported` | **Not possible.** `client_id=https://agent.example/client.json` gets `401 invalid_client`. `oauth_clients.id` is a `uuid` column, and `client_id` foreign keys are `foreignUuid` (`create_oauth_clients_table.php:15`, `create_oauth_access_tokens_table.php:17`) | Not built (phase 5) |
| **Public clients** | The AS MUST implement OAuth 2.1 "for both confidential and public clients" ([authorization, Overview](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization)). CIMD forbids shared secrets, so a CIMD client is `none` (public) or `private_key_jwt` (draft-03). Example metadata uses `token_endpoint_auth_method: none` | **Not offered.** Every client gets a secret (`OidcClientCommand.php:55`). Discovery advertises only `client_secret_basic` and `client_secret_post` (`DiscoveryController.php:29`). PKCE S256 is already mandatory, which public clients need | Not needed (confidential agent) |
| **Refresh tokens** | Not required: clients MUST NOT assume one is issued (AS discretion), and the server SHOULD NOT list `offline_access` ([authorization, Refresh Tokens](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization)). If issued to public clients, they MUST rotate ([security considerations, Token Theft](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/security-considerations)) | **None.** Run B: `refresh_token=no`. league issues one only if the client has the `refresh_token` grant (`league/oauth2-server` `AbstractGrant.php:500`), and `oidc:client` never gives it (`OidcClientCommand.php:65`). Passport's refresh grant is enabled, though (`PassportServiceProvider.php:147-149`), with no session or resource binding | Not needed |
| Discovery: RFC 8414 or OIDC Discovery, with `code_challenge_methods_supported` | MUST provide one of the two. OIDC Discovery MUST include `code_challenge_methods_supported` ([authorization](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization); [security considerations](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/security-considerations)). Clients try RFC 8414 first ([AS discovery](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/authorization-server-discovery)) | **OK.** `/.well-known/openid-configuration` has `code_challenge_methods_supported: ["S256"]` (`DiscoveryController.php:28`). Run A: `/.well-known/oauth-authorization-server` returns 404, then the SDK falls back to OIDC Discovery and gets 200 | n/a |
| `iss` in the authorization response (RFC 9207) | SHOULD, with `authorization_response_iss_parameter_supported` advertised. A future MCP revision expects MUST. CIMD draft-03: MUST | **Absent.** Both run logs: `iss in authorization response: (absent)`. Already in phase 1 | n/a |
| Token introspection (RFC 7662) | Not in MCP. We need it because our tokens are opaque (Q3) | **None.** Nothing in discovery | Added, see Q3 |

## Q3. How does an app check an agent's token? Recommendation: introspection (RFC 7662)

**What the spike shows** (run B plus curl; spike `IntrospectionController`):
- **The resource's owner gets the facts.** App A (the client that owns `http://localhost:18200/mcp`) introspects the agent's token and gets `{"active":true,"iss":"http://127.0.0.1:18100","sub":"TJkI9GLD…","aud":"http://localhost:18200/mcp","client_id":"019a9a00-…-0000000000ac","scope":"mcp:use",…}`.
- **That `sub` is app A's shadow user**, not the agent's. In the app's `users` table, row 1 has `sub` `TJkI9GLD…YelcVzs`. The agent's own pairwise subject for the same person is `Gl6Lx3gL…`. Without that mapping the MCP server couldn't find its user.
- **Nobody else learns anything.** The agent client introspects the same token and gets `{"active":false}`. Without client authentication the answer is `401 invalid_client`.
- **Revocation takes effect on the next call.** After the token row is revoked (what a session end does from phase 1 on), the next `/mcp` call gets `401 invalid_token "inactive token"`.
- **Other tokens are refused.** App A's own OIDC sign-in token (no resource) at `/mcp` gets `401 "inactive token"`.

| | Introspection (RFC 7662) | JWT access tokens (RFC 9068) |
|---|---|---|
| Per-app subjects (decision 5) | The `sub` goes only to the authenticated resource server that owns the audience. The AS "MAY respond differently to different protected resources", and the RFC suggests resource-specific identifiers ([RFC 7662 §2.2, §5](https://www.rfc-editor.org/rfc/rfc7662.html)). Shown above | The `sub` has to be the resource's subject for the server to map it, and unencrypted claims are readable by the client ([RFC 9068 §6](https://www.rfc-editor.org/rfc/rfc9068.html)). The agent would hold every app's subject for the user, which breaks "an app's subject is known only to that app" unless we add JWE |
| Revocation when a session ends (phase 1), access removed (phase 4), CAEP (phase 5) | Immediate (shown). Bounded by any cache, which must not outlive `exp` ([RFC 7662 §4](https://www.rfc-editor.org/rfc/rfc7662.html)) | Self-contained and validated "without further authorization server involvement" ([RFC 9068 §1](https://www.rfc-editor.org/rfc/rfc9068.html)). Valid until `exp`, unless every server also consumes push revocations |
| Offline checks | No: one HTTP call per request or per cache window | Yes: signature, `iss`, `aud` and `exp` checked locally (RFC 9068 §4), the main advantage |
| Audience | The AS "MUST determine whether or not the token can be used at the resource server" making the call ([RFC 7662 §4](https://www.rfc-editor.org/rfc/rfc7662.html)), so the check sits in one place | `aud` SHOULD equal `resource` ([RFC 9068 §3](https://www.rfc-editor.org/rfc/rfc9068.html)). Every server must check it, plus `typ: at+jwt`, to avoid confusion with ID tokens (§4, §5) |
| Fit with decisions | Keeps opaque access tokens (a PoC decision). No access-token keys to distribute | A second token format and signing profile, alongside a host app's Passport JWTs (decision 3) |

**Recommendation:** introspection, as built in the spike.
- **Caller.** The app authenticates with the client credentials it already has for sign-in.
- **Response.** Minimal: `active`, `iss`, `sub` in the caller's sector, `aud`, `client_id`, `scope`, `iat`, `exp`, sent with `Cache-Control: no-store`. A bare `active:false` for any token the caller doesn't own.
- **Connector cache.** At most 30 seconds, keyed by the token's SHA-256 and never past `exp`. Phase 5's CAEP push can evict entries early.
- **JWT access tokens later.** Keep them as a possible opt-in per resource for high-volume servers, with short lifetimes. Not for v1.

## Design note for phase 5 (agent identity)

- **Resources are owned by clients.** An app's client record lists its resource indicators (https, no fragment, exact match) and the scopes each defines (v1: `mcp:use`). The resource's sector, the app's, decides the `sub` that introspection returns.
- **Two token audiences.** A token requested without `resource` is for the IdP itself (userinfo, directory). A token requested with one is only good at that resource. The IdP's own bearer middleware refuses resource-bound tokens, and introspection refuses IdP-audience tokens. The default for no `resource` follows [RFC 9068 §3](https://www.rfc-editor.org/rfc/rfc9068.html).
- **Agents are clients.** A pre-registered agent is first party with no consent, as in the spike. A CIMD or other third-party agent always gets consent: client name, client ID host, redirect URI host, a warning for loopback-only redirects, and the app and scopes being granted. The grant is remembered per (user, client, resource, scopes), users can revoke it, and revoking it revokes its tokens.
- **Agent tokens follow the IdP session.** They carry the phase 1 session reference, refresh tokens included, and so die when the session ends. This is conservative and matches "tokens revoked when their session ends". An agent that should outlive the browser session would need a separate `offline_access`-style grant. That's a product question for phase 5, not built here.
- **The connector side** (`lanyard/connect`):
  - It sets `mcp.authorization_server` to the issuer, calls `Mcp::oauthRoutes(registration: false)`, and supplies a middleware for `Mcp::web` routes.
  - That middleware introspects, checks the configured canonical resource URI and `mcp:use`, and resolves the shadow user by `sub` (create on first use, as at sign-in).
  - It answers 403 with `insufficient_scope` itself.
  - It documents caveats 2 and 4 from Q1. An upstream change to `laravel/mcp` (authorization-server metadata only when Passport is present, a configurable scope and challenge) would help, but don't file it: no outward-facing actions.
- **Interaction with phase 1's "ignore unknown scopes".** An MCP request must still fail when no known scope remains. Resource scopes come from the resource registry, so `mcp:use` won't be "unknown" once it's registered.

## IdP changes for phase 5 (in order)

1. **Resource registry on clients:** indicators and scopes, with an admin API.
2. **Authorize.** Accept OAuth requests without `openid` when `resource` is present. Allow one `resource`, which must be registered (`invalid_target` otherwise). Allow only that resource's scopes, plus `openid` optionally. Store the resource on the code.
3. **Token.** The `resource` in the token request must equal the code's (or be absent). Bind `aud` on the access token, and on refresh tokens. A refresh may only narrow to resources that were granted ([RFC 8707 §2.2](https://www.rfc-editor.org/rfc/rfc8707.html)).
4. **The IdP's own endpoints refuse tokens bound to a resource.** Userinfo and the directory accept only IdP-audience tokens.
5. **Introspection endpoint** (`introspection_endpoint`, `introspection_endpoint_auth_methods_supported` in discovery). Client authentication required. `active:true` only for the client that owns the token's resource, with `sub` in that client's sector. Rate limited per client.
6. **Consent screen and remembered grants** for clients that aren't first party, with revocation from the user's settings. `prompt=consent` then works.
7. **Public clients.** `token_endpoint_auth_method: none` advertised and supported. PKCE stays mandatory, and 0.1's "PKCE not required" option is never allowed for public or CIMD clients.
8. **Refresh tokens, opt-in per client.** They carry the session reference and the resource, and rotate with reuse detection (MUST for public clients).
9. **Client ID metadata documents.** Clients need string identifiers (phase 2 already leaves room for this). The fetcher:
   - refuses special-use IPs and never follows redirects
   - reads at most ~5 KB, sends `Accept: application/json`, and uses short timeouts
   - caches with a minimum and maximum lifetime, and never caches errors
   - checks that `client_id` matches the URL, that `redirect_uris` match exactly (loopback on any port), and that no shared-secret auth method is declared

   Also advertise `client_id_metadata_document_supported: true`, add an admin domain trust policy (allow/deny), and always show consent for these clients.
10. **RFC 9207 `iss`** and `authorization_response_iss_parameter_supported: true` (already phase 1; CIMD makes it a MUST).
11. **Serve the same metadata at `/.well-known/oauth-authorization-server`.** It's cheap and saves the 404 round trip that every MCP client makes first.
12. **Don't build dynamic client registration** (deprecated in MCP).

## Links relied on

- MCP versioning (current revision 2026-07-28): https://modelcontextprotocol.io/specification/versioning
- MCP authorization 2026-07-28: https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization
- MCP authorization server discovery: https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/authorization-server-discovery
- MCP client registration (CIMD, pre-registration, deprecated DCR): https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/client-registration
- MCP authorization security considerations: https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/security-considerations
- OAuth Client ID Metadata Document, draft-03 (2 November 2026): https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/
- RFC 9728 Protected Resource Metadata: https://www.rfc-editor.org/rfc/rfc9728.html
- RFC 8707 Resource Indicators: https://www.rfc-editor.org/rfc/rfc8707.html
- RFC 7662 Token Introspection: https://www.rfc-editor.org/rfc/rfc7662.html
- RFC 9068 JWT Access Tokens: https://www.rfc-editor.org/rfc/rfc9068.html
- Laravel MCP docs (Authentication): https://laravel.com/docs/13.x/mcp
- laravel/mcp v1.2.1 source: `vendor/laravel/mcp/src/Server/Registrar.php`, `src/Server/Middleware/AddWwwAuthenticateHeader.php`, `src/Server/Http/Controllers/OAuthRegisterController.php`, `src/Server/McpServiceProvider.php`, `config/mcp.php`
