# Spike 0.3: security signals (SSF/CAEP)

Agent 0.3, 2026-11-19. The question: can the IdP send one CAEP "session revoked" event to the relying party over the Shared Signals Framework (a Security Event Token, push delivery), with the relying party acting on it? And what does one general pipeline for security events to apps look like?

**Answer: yes.** It works end to end between two `php artisan serve` instances. The IdP signs one CAEP session-revoked SET per app whenever an IdP session ends, and pushes it per RFC 8935. The relying party validates it, ends the local sessions of that IdP session, and answers `202`. For the live run, app A's back-channel logout URI was removed, so only the SET could have signed the browser out. An open SSF inspector (shared-signals.dev, which needs no account and makes no inbound calls) passed every check on our SET with one warning, covered under F5.

Everything below is marked **Verified** (run, tested, or read in a spec I opened) or **Recommendation** (my proposal for phase 2 or 5).

## Where the spike lives

| What | Where |
|---|---|
| IdP spike (branch `spike/signals`, never merged) | `~/Developer/scratchpad/tmp/lanyard-spikes/signals/keyring-sso-idp`, commit `70b0163` |
| Relying-party spike (branch `spike/signals`) | `~/Developer/scratchpad/tmp/lanyard-spikes/signals/keyring-sso-app`, commits `d5260f3`, `8ea1bfa` |
| Live-run script (Playwright, own TMPDIR) | `~/Developer/scratchpad/tmp/lanyard-spikes/signals/live-run.mjs` |
| Captured wire data (SET, JWKS, inspector request/response) | `~/Developer/scratchpad/tmp/lanyard-spikes/signals/tmp/wire/` |

IdP changes:
- `Tokens::sessionRevokedEvent()`, the SET
- `App\Jobs\PushSecurityEvent`, RFC 8935 push
- a hook in `SessionClients::ended()`
- `oauth_clients.ssf_endpoint_url` plus `oidc:client --ssf-endpoint-url`, a static stream per client
- `GET /.well-known/ssf-configuration`
- `tests/Feature/Oidc/SecurityEventTest.php`, 8 tests

Relying-party changes:
- `OidcClient::validateSecurityEvent()`
- `InvalidSecurityEvent`, which carries the RFC 8935 `err` code
- `POST /api/ssf/events` (`SecurityEventController`)
- `FakeIdp::securityEvent()`
- `tests/Feature/SecurityEventTest.php`, 25 tests
- one new case in `BackchannelLogoutTest`: a SET is refused as a logout token

## Evidence

**Tests.** Both suites are green on `spike/signals`:
- IdP: `php artisan test`, 220 tests (212 before), 1650 assertions
- Relying party: `./vendor/bin/pest --testsuite=Feature`, 82 tests (56 before)

I checked by hand that the key tests fail without the code they cover:
- Retrying a 4xx fails `test_a_refusal_fails_without_a_retry`.
- Dropping the time cutoff fails `never ends a session that began after the revocation`.
- Not acting on the event fails 5 tests.

**Live run** (`W=… TMPDIR=… node live-run.mjs`). The IdP ran on `127.0.0.1:18300` and the relying party on `localhost:18400`, each with its own SQLite database and `QUEUE_CONNECTION=sync`:
```
1. Signed in at the app as "Two-Factor User"
   app before: {"sso_sessions":[{"sid":"4jaY67DUfSQ5j5VQViuhLi5GVUNgMXLjmVwyRrlGdY7",...}],"sessions":1}
2. IdP: php artisan keyring:sign-out 2fa@keyring.test -> INFO Signed out 2fa@keyring.test (ID 2): 1 session ended.
   app after:  {"sso_sessions":[],"sessions":0}
3. The app shows the browser signed out: PASS
```
The relying party's server log shows `POST /api/ssf/events` at the moment of the sign-out, and no back-channel call.

**The SET on the wire**, as the spike IdP signs it:
```
header: {"typ":"secevent+jwt","alg":"RS256","kid":"2EjHEglwxHi7njPqeIBDyYOK3HMjVz3yeXO-G9S3Yco"}
{
 "iss": "http://127.0.0.1:18300",
 "jti": "e671c035-…", "iat": 1795118268,
 "aud": "019a9a00-0000-7000-8000-00000000000a",
 "txn": "b5cb636e-…",
 "sub_id": {"format": "complex",
   "user": {"format": "iss_sub", "iss": "http://127.0.0.1:18300", "sub": "<the sub this client knows>"},
   "session": {"format": "opaque", "id": "<the sid this client was given>"}},
 "events": {"https://schemas.openid.net/secevent/caep/event-type/session-revoked": {
   "event_timestamp": 1795118268, "reason_admin": {"en": "The session ended at the identity provider."}}}
}
```
POST `Content-Type: application/secevent+jwt`, `Accept: application/json`. The relying party's live answers:

| Request | Answer |
|---|---|
| a valid SET | `202 Accepted`, empty body |
| the same SET again | `202 Accepted` |
| a SET for another audience | `400`, `Content-Language: en`, `{"err":"invalid_audience","description":"Issued for another receiver."}` |
| the SET sent as a form | `400 {"err":"invalid_request",…}` |

**External check.** At https://shared-signals.dev/playground/inspector/ I sent `POST /api/inspect` with a SET holding only synthetic values, the throwaway spike public JWKS pasted in, and the expected issuer and audience. Nothing inbound was needed and no account. The verdict was `warn`:
- These checks passed: format, typ, alg, kid, iss, aud, iat, jti, no sub or exp, exactly one event, event type, reason_admin, and the signature (verified with our kid).
- The one warning (`iop-subject`): "The CAEP Interoperability Profile (§2.5) allows only "email" and "iss_sub" subjects on CAEP events … this one is "complex"." See F5.

## Findings

**F1. A SET and a back-channel logout token are different wire formats for the same event (verified).** The pipeline has to keep *what happened* apart from *how each app is told*.

| | OIDC Back-Channel Logout (errata 1) | SSF / CAEP push |
|---|---|---|
| `typ` | `logout+jwt` (recommended) | `secevent+jwt` (SSF 4.1.1: MUST) |
| `exp` | REQUIRED | MUST NOT be present (SSF 4.1.7) |
| `sub` | optional, with `sid` | MUST NOT be present; the subject goes in `sub_id` (SSF 4.1.2, RFC 9493 §4.1) |
| Body | form field `logout_token=` | the raw JWT, `application/secevent+jwt` (RFC 8935 2.1) |
| Success | 200 (accept 204 too) | 202 with an empty body (RFC 8935 2.2) |
| Errors | 400 | 400 `{err, description}` + `Content-Language` (RFC 8935 2.3, 2.4) |
| Redelivery | our RP refuses a reused `jti` (400) | the receiver MUST answer as if the SET were new (RFC 8935 2) |

The last row is the important one. **Back-channel logout keeps minting a fresh token per attempt** (new `jti`, fresh `exp`), as the PoC does: otherwise a retry after a lost `200` gets a `400` and looks like a permanent failure. **A SET is signed once, and every retry sends the same bytes.** The receiver recognises the redelivery and must still answer `202`. The conformance suite's `openid-ssf-receiver-redelivered-set` module tests exactly this.

**F2. No `jti` store is needed on the receiver for session revocation (verified in tests).** The receiver only ends local sessions that began before `event_timestamp` (falling back to `iat`), plus the 30-second leeway. Then a redelivered, late or replayed SET can never sign someone out of a newer sign-in, and acting twice is harmless. A replay of a user-wide event within the 24-hour window would otherwise end a fresh session; the cutoff prevents that.

The receiver refuses SETs older than 24 hours (`max_security_event_age`). SETs have no `exp`, so this cap is what bounds how late a redelivery may come, and the transmitter's retry window must stay inside it.

Recommendation: event types whose effect isn't idempotent get a unique `jti` row written in the same transaction as the effect.

**F3. The relying party's sub-only logout only works with the database session driver (verified by reading the code).** `BackchannelLogoutController` without `sid` (and the spike's user-wide SET path, which copies it) finds sessions through `sessions.user_id`. With `SESSION_DRIVER=file`, `redis` or `cookie`, nothing is found. Recommendation for phase 2: the connector's `sid` table stores (issuer, `sub`, `sid`, session id, `created_at`). That way both receivers end sessions by table lookup on any session driver, and can check `sid` and `sub` together.

**F4. Cross-JWT confusion is closed by `typ` plus the missing claims (verified).**
- The SET receiver refuses ID tokens and logout tokens.
- The back-channel endpoint refuses SETs (new test).
- The ID-token validator refuses any `typ` other than `JWT`.

So SETs can share the ID-token signing key set (RFC 8417 §4, SSF 4.1.3). They need no key of their own.

**F5. The CAEP Interoperability Profile and session targeting pull in different directions (verified).**
- The profile only requires receivers to support `email` and `iss_sub` subjects (`opaque` only for verification events) (CAEP-IOP 2.5).
- A simple `iss_sub` subject on session-revoked means every session of that person at the app.
- Our complex subject `{user: iss_sub, session: opaque sid}` narrows the event to one IdP session. Our connector understands it; a strict profile receiver may reject it. The suite's comment says the profile "lets a receiver reject [a Complex Subject] on its own account".

Recommendation for phase 5: a per-stream subject format. `complex` is the default and the Lanyard connector's format. `iss_sub` is for profile-only receivers, where single-session events become user-wide; over-revoking is the safe direction. Never mark `session` as a critical member: SSF 3.6 would then make receivers that can't process it drop the event, which is under-revocation.

**F6. Privacy holds (verified).** The subject uses the pairwise `sub` this client already knows and the per-client random `sid`, so a SET reveals nothing that links people across apps (SSF 10.1). The `aud` is the client ID, one per SET; SSF 4.1.8 says to send distinct SETs, never one SET with several audiences, unless the receivers are known to be the same entity.

**F7. A management API is optional; a static stream is legitimate (verified).** SSF 8 says "It is OPTIONAL for Transmitters to implement a Management API, but it is RECOMMENDED", and trust may be established "some other method". The spike's per-client `ssf_endpoint_url` is such a stream. The profile, though, *requires* create, read and delete for streams, read status, verification, and OAuth client credentials with `ssf.read` and `ssf.manage` (CAEP-IOP 2.3, 2.7). That matters for v1 (see the stream model below).

**F8. Keys rotated while a SET waits (recommendation, derived from F1).** A SET signed once can wait in retries for hours. If phase 1's rotation drops the signing key from the JWKS before then, the receiver answers `invalid_key`, and that is permanent. Retired keys must stay published for at least the longest delivery window plus the receiver's maximum SET age (24 hours here). Alternatively, pending SETs are re-signed with the same claims and `jti` on rotation. Back-channel logout tokens are minted per attempt, so they're unaffected.

**F9. Smaller things.**
- **Verified.** With `QUEUE_CONNECTION=sync`, delivery happens inline in whatever ended the session (`keyring:sign-out` above) and there is no retry: the README's known gap applies to SETs too. Pending delivery rows plus a sweep close it (see the design note).
- **Verified.** RFC 8935 2 says to persist, answer, then process asynchronously. The spike acts before answering, a deliberate deviation: the action is two deletes, and a failure answers `500` so the IdP sends the event again, where answering first would lose it.
- **Verified.** The receiver answers `202` and does nothing in three cases: an event type it doesn't act on ("SETs are not commands", RFC 8935 3), a subject it doesn't know, or one from another issuer (SSF 9.3).
- **Verified.** The spike's IdP and relying party run on `http` on loopback. SSF 7.1 wants an https issuer, and RFC 8935 3 and 5.3 want TLS with certificate checks. Phase 1's "https outside local" rule must cover SSF endpoint URLs too.
- **Verified.** `response()->noContent(202)` sends `Content-Type: text/html` with the empty body. RFC 8935 2.2 only requires the body to be empty, so this is cosmetic.
- **Verified, test pitfall.** In a test whose `setUp()` already called `Http::fake(['*' => …])`, a later `Http::fake()` does not replace that stub; the first match wins. My first version of the "any 2xx" test was vacuous for exactly this reason. Swap the factory (`Http::swap(new Factory)`) before faking again, as `LogoutTest` already does.

## Open SSF/CAEP test services

| Service | Needs | Used? |
|---|---|---|
| **caep.dev** (SGNL; transmitter at `ssf.caep.dev`) | Registration (name, email, reCAPTCHA) for an access token. Its metadata says `spec_version: "1_0-ID2"`, not final. Its transmitter offers poll, which is outbound only, but needs the token. | No: needs an account |
| **OpenID conformance suite, hosted** (`certification.openid.net`, SSF plans alpha, "show early version tests") | Google or GitLab login. Push tests expose a dynamic endpoint on the suite. | No: account, and the hosted suite is off limits |
| **OpenID conformance suite, local** (`release-v5.3.4`, already cloned by agent 0.1) | Contains `openid-ssf-transmitter-test-plan`, `openid-ssf-transmitter-caep-test-plan`, `openid-ssf-receiver-test-plan`, `openid-ssf-receiver-caep-test-plan` (alpha, not certifiable). Runs locally in Docker, with nothing inbound from the internet. | Not run: Docker and port 8443 belong to agent 0.1 in this phase. **Recommendation:** phase 5 runs the CAEP-profile transmitter plan (push and poll) against the IdP and the receiver plan against the connector, in the same compose setup as the OIDC plans (decision 8). |
| **shared-signals.dev playground** (open source, Cloudflare worker) | Inspector: no account; it takes a pasted JWKS, so it needs nothing inbound. Transmitter: client credentials with any `client_id` and a 16+ character secret; push and poll; idle streams deleted after 7 days. Receiver: resolves the SET issuer's keys itself, so it would need our JWKS reachable from the internet. | **Inspector used** (above), with synthetic data and the throwaway spike public key only. The transmitter's poll mode could exercise a poll receiver later; the spike has none. The receiver is unusable: it needs inbound access. |

## Design note: one pipeline that carries security events to apps

Phase 2 builds this with back-channel logout as its only event type; phase 5 adds SSF streams and CAEP events. Everything in this section is a **recommendation** unless it cites a verified finding.

### Concepts

1. **Security event**: what happened at the IdP, independent of who is told or how. One row per occurrence, with:
   - a type (`session.ended` in phase 2; later `access.removed`, `credential.changed`, `assurance.changed`)
   - a target
   - `occurred_at`
   - an initiator and reason (CAEP `initiating_entity`, and `reason_admin`, which the profile requires non-empty)
   - a `txn`, one per occurrence and shared by every token it causes (SSF 4.1.9)
2. **Target**: what the event is about. Either:
   - **one IdP session**: phase 1's stable session reference (`oidc_sessions.id`, later `lanyard_sessions.id`); it fans out to every client with a session-client row in that session
   - **one (user, client) pair**: exactly that client, which is phase 4's "access removed"

   Phase 5 adds a third target, **one stream**, for SSF's verification and stream-updated events, whose subject is the stream itself (SSF 8.1.4.1, 8.1.5).
3. **Delivery**: one row per (event, client, channel). The channel is `backchannel` in phase 2, then `ssf_push` and `ssf_poll`. A client can have both `backchannel` and an SSF stream. The PoC's back-channel logout and the spike's SET are then two deliveries of one `session.ended` event.
4. **Wire mapping**: per channel, from the target plus the client's own identifiers (its `sub` from `oidc_subjects`, its `sid` from the session-client row):

| Target | `backchannel` | `ssf_*`, subject format `complex` | `ssf_*`, subject format `iss_sub` (F5) |
|---|---|---|---|
| session | logout token with `sub` and `sid` | session-revoked, `{user: iss_sub, session: opaque sid}` | session-revoked, `iss_sub` (user-wide) |
| (user, client) | logout token with `sub` only (BCL: no `sid` means all of that person's sessions at the RP) | session-revoked, `{user: iss_sub}` | session-revoked, `iss_sub` |
| stream | n/a | verification or stream-updated, `{format: opaque, id: stream_id}` | same |

### Tables (configurable `lanyard_` prefix)

```
lanyard_security_events
  id (ulid) · type · target_type (session|grant|stream) · session_id null · user_id (string) null
  · client_id null · stream_id null · txn · occurred_at · initiator null · reason (json) null · created_at

lanyard_event_deliveries
  id (ulid) · event_id · client_id · channel (backchannel|ssf_push|ssf_poll) · stream_id null
  · jti null (unique; SSF only) · token (text) null (SSF only: the SET as signed once)
  · status (pending|held|delivered|failed|cancelled) · attempts · next_attempt_at
  · last_status null · last_error null · delivered_at null · created_at · updated_at
  unique (event_id, client_id, channel)
```

- **Transactional outbox.** The session end (phase 1: session-client rows marked ended instead of deleted), the event row and its delivery rows are written in **one transaction**. Nothing is sent before it commits.
- **No deleting before sending.** This is phase 1's "pending rows instead of deleting", moved into the pipeline. `delivered` and `cancelled` rows are pruned after N days by `lanyard:prune`; `failed` rows are kept longer for audit.
- **Phase 2 builds only what back-channel needs**, but the shape must not assume it. `channel` has one value, and `jti`, `token` and `stream_id` stay null.

### Delivery rules

- **Success** is any 2xx. That includes 204 for back-channel logout (BCL §2.8: "OPs should be prepared to also process an HTTP 204") and 202 for SSF push (RFC 8935 2.2). Verified in `test_any_2xx_is_a_delivery` (200, 202, 204).
- **Retry only on network errors and 5xx.** Any other answer fails the delivery without a retry: a 4xx, and a 3xx too, since redirects are never followed (RFC 8935 4: "a retry is extremely unlikely to be successful"). Verified in `test_a_server_error_is_retried_with_the_same_set`, `test_a_network_error_is_retried`, `test_a_refusal_fails_without_a_retry`. Flagged: 429 and 408 are transient by definition; see Flags. (Resolved 2026-11-21: Robert decided Lanyard retries 429 and 408 like a 5xx, honouring `Retry-After`; PROGRESS.md, "Decisions taken, After the gates".)
- **Idempotency and `jti`** (F1):
  - `backchannel` mints a new logout token per attempt.
  - `ssf_*` signs the SET once, when the delivery row is created, stores it in `token`, and sends the same bytes every time.
  - Receivers must be idempotent, so a duplicate send is harmless either way. That's why no lock is needed against two workers sending the same row.
- **Ordering.** Nothing is promised across retries. Events carry `event_timestamp`, and receivers apply them only to state older than that (F2, verified for revocation). `session.ended` is monotonic anyway: a session ends once. SSF only constrains order for events held on a paused stream (SSF 8.1.2.1). There, the sweep releases `held` rows per stream in `created_at` order.
- **Backoff.** Increasing, with jitter: 10 s, 1 min, 5 min, 15 min, 1 h, 3 h, then failed. The window has to stay inside the receiver's maximum SET age (24 h in the spike) and inside the retired-key retention (F8).
- **Dead-lettering.** After the last attempt, or on a permanent refusal:
  - `status = failed`, with `last_status`, `last_error` and the receiver's `err` from the RFC 8935 body
  - an event through the seam's "logout sent or failed", which the keyring adapter writes to keyring's security log
  - `lanyard:deliveries --failed` lists them, and `lanyard:deliveries:retry {id}` re-queues one; for SSF it re-signs only when the old key was retired, keeping the `jti`

### How it fits Laravel queues (checked against `queued-jobs` and Laravel 13.43 in `vendor/`)

- **One job per delivery row**, `DeliverSecurityEvent($deliveryId)`, dispatched after commit (`ShouldQueueAfterCommit`).
  - Its payload is just the ID.
  - What must be frozen is frozen in the row: the SET with its `jti`, and the target.
  - The endpoint is resolved when the job runs. A client that was revoked or whose stream was disabled is `cancelled`, not sent to.
- **Guarded by the row, not the queue.**
  - The job starts with a conditional update: `where status = pending and next_attempt_at <= now`, so it claims the row.
  - It ends by marking `delivered`, or sets `attempts` and `next_attempt_at`, then re-throws so the queue retries.
  - `failed()` sets `failed` and covers a killed worker. A job can succeed and still run again; the receiver's idempotency (F1) covers that.
- **Attributes:** `#[Tries]`, `#[Backoff([...])]` and `#[Timeout(15)]`. The HTTP timeout is 5 s and the job timeout must stay under the connection's `retry_after` (90 s in `config/queue.php`). `#[FailOnTimeout]`.
- **Bulkhead and circuit breaker:**
  - A dedicated, configurable queue (`lanyard`), so a dead app can't starve the host app's own jobs.
  - `ThrottlesExceptions` keyed per client (`->by($clientId)`): after a few failures to one app, its deliveries back off instead of burning workers.
- **A scheduled sweep, `lanyard:deliver`, every minute.**
  - It re-dispatches `pending` rows whose `next_attempt_at` has passed, and rows stuck after a crash, a deploy, or a sync-queue failure.
  - This makes delivery reliable even under `QUEUE_CONNECTION=sync` (only slower), which closes the README's "retries need a queue worker" gap for embedded hosts that run no worker.
- **Poll delivery (phase 5) needs no job.**
  - `POST {poll endpoint}` returns the stream's `pending` `ssf_poll` rows as `{sets: {jti: token}}`.
  - `ack` marks them `delivered`, and `setErrs` marks them `failed` with the receiver's error (RFC 8936 2.2, 2.3).
  - This is why the outbox is rows rather than queue messages: poll would otherwise need a second store.
- **Payload privacy.** A SET holds a pairwise `sub` and a per-client `sid`, the same as today's logout jobs. Encrypt `token` at rest, or mark the job `ShouldBeEncrypted`, if the host's queue store is shared.

### Stream configuration model (SSF 8.1.1) and what v1 needs

```
lanyard_streams
  id (stream_id: random, URL-safe) · client_id (the receiver; aud = client_id, never updated)
  · delivery_method (urn:ietf:rfc:8935 | urn:ietf:rfc:8936) · endpoint_url null (push: the receiver's)
  · authorization_header (encrypted) null · events_requested (json) · events_delivered (json)
  · subject_format (complex|iss_sub) · status (enabled|paused|disabled) · status_reason null
  · description null · created_by (admin|receiver) · timestamps
```

| SSF / CAEP-IOP feature | v1 (phase 5) | Can wait |
|---|---|---|
| `/.well-known/ssf-configuration` with `spec_version 1_0`, `issuer`, `jwks_uri`, `delivery_methods_supported`, `configuration_endpoint`, `status_endpoint`, `verification_endpoint`, `authorization_schemes: [{spec_urn: urn:ietf:rfc:6749}]`, `default_subjects: ALL` | **yes** (CAEP-IOP 2.3.1 to 2.3.7) | |
| Stream create (POST, `201`; `409` for a second stream, since one per client), read, delete | **yes** (IOP 2.3.8.2) | multiple streams per receiver |
| Admin-made streams for first-party clients (the spike's static stream, via the client PHP API and `lanyard:client`) | **yes** | |
| Push (RFC 8935) and poll (RFC 8936); no `delivery` means poll (SSF 8.1.1.1) | **yes**; poll is cheap given the outbox, and suits apps that accept nothing inbound | long polling (`returnImmediately=false`) |
| Stream status: read (GET) | **yes** (IOP 2.3.5) | update (POST), paused/held events, `stream-updated` events |
| Verification endpoint plus verification event (`state` echoed, `sub_id` opaque `stream_id`) | **yes** (IOP 2.3.8.2) | transmitter-initiated verification, `min_verification_interval` |
| OAuth client credentials with `ssf.read` and `ssf.manage`, bearer only in the header, tokens of at most 60 min | **yes** (IOP 2.7; our tokens last 1 h) | |
| Subjects: implicit. Events only for subjects with a grant at that client (`default_subjects: ALL`; IOP 2.4.4 says receivers assume this) | **yes** | add/remove subject endpoints (OPTIONAL in SSF 7.1; mind SSF 9.1 subject probing) |
| Events: CAEP `session-revoked` (IOP 3.1) | **yes** | `credential-change` (IOP 3.2) once keyring's events carry the credential type, `assurance-level-change`, `token-claims-change`, RISC |
| Stream update or replace (PATCH/PUT), `inactivity_timeout`, JWE-encrypted SETs | | wait (IOP excludes update and replace from the transmitter plan) |

### Signing keys and audience

- Sign with **Lanyard's own key set** (phase 1: next, current or retired; never Passport's files), RS256 with at least a 2048-bit key (CAEP-IOP 2.6), `kid` in the header. In discovery, `jwks_uri` is the OIDC JWKS. With `typ`, no `exp` and no `sub` separating SETs from other JWTs (F4), no separate key is needed.
- **Retired keys stay published** for at least the longest SSF delivery window plus the receiver's maximum SET age (F8).
- `iss` is exactly the OIDC issuer, https outside local (SSF 7.1, 4.1.6). `aud` is the client ID, one per SET. For a client identified by an https URL (phase 5's client metadata documents), the `aud` is that URL, and client IDs are strings already.

### The connector's receiver (`lanyard/connect`, phase 2 for back-channel, phase 5 for SSF)

- **Validation.** One endpoint per protocol, validating as the spike does:
  - `typ secevent+jwt`
  - RS256 from the provider's JWKS, read from `ssf-configuration`'s `jwks_uri` (IOP 2.4.2); the connector checks that document's `issuer` equals the OIDC issuer
  - `iss`, `aud`
  - no `sub` or `exp`, a `jti`, `iat` within the maximum age
  - exactly one event, a `sub_id`
- **Error codes.** A signature or key failure is `invalid_key`; wrong `iss` is `invalid_issuer`; wrong `aud` is `invalid_audience`; anything else is `invalid_request`. That is the mapping the conformance suite grades (RFC 8935 2.4).
- **One "end local sessions" action** shared with back-channel logout: (issuer, `sub`, optional `sid`, before). It reads the `sid` table, which then has to hold `sub` (F3), and applies the time cutoff (F2). The standard profile accepts `iss_sub` and complex subjects (F5).
- **Asking for the event.** For streams it creates itself through the management API, the connector requests only `session-revoked` (`events_requested`, SSF 8.1.1).

## Links (all opened during this spike)

- Shared Signals Framework 1.0 final: https://openid.net/specs/openid-sharedsignals-framework-1_0-final.html (3.2 to 3.6, 4.1.1 to 4.1.9, 4.2.1, 6.1, 7.1, 7.2, 8, 8.1.1, 8.1.1.1, 8.1.2, 8.1.3, 8.1.4, 8.1.5, 9, 10.1)
- CAEP 1.0 final, session revoked: https://openid.net/specs/openid-caep-1_0-final.html (sections 2, 3.1)
- CAEP Interoperability Profile 1.0 (draft 01): https://openid.net/specs/openid-caep-interoperability-profile-1_0.html (2.3 to 2.8, 3.1)
- RFC 8417, Security Event Token: https://www.rfc-editor.org/rfc/rfc8417 (2.2, 2.3, 4)
- RFC 8935, push delivery: https://www.rfc-editor.org/rfc/rfc8935 (2, 2.1 to 2.4, 3, 4, 5)
- RFC 8936, poll delivery: https://www.rfc-editor.org/rfc/rfc8936 (2, 2.1 to 2.3)
- RFC 9493, subject identifiers: https://www.rfc-editor.org/rfc/rfc9493 (3, 3.2.3, 3.2.4, 4.1)
- OpenID Connect Back-Channel Logout 1.0 (errata 1, `exp` REQUIRED, 200/204): https://openid.net/specs/openid-connect-backchannel-1_0.html; final 2022 for comparison: https://openid.net/specs/openid-connect-backchannel-1_0-final.html
- OpenID SSF conformance testing: https://openid.net/certification/ssf_testing/
- Conformance suite SSF plans (local clone, `release-v5.3.4`): `src/main/java/net/openid/conformance/openid/ssf/` (`OIDSSFTransmitterTestPlanCaepInterop`, `OIDSSFReceiverRedeliveredSetTest`, `OIDSSFReceiverInvalidSetRejectionTest`)
- caep.dev: https://caep.dev/ and https://ssf.caep.dev/.well-known/ssf-configuration; source https://github.com/SGNL-ai/caep.dev
- shared-signals.dev playground: https://shared-signals.dev/playground/, inspector https://shared-signals.dev/playground/inspector/; source https://github.com/derrumbe/shared-signals.dev
- Laravel 13 queues: https://laravel.com/docs/13.x/queues (attributes, ThrottlesExceptions, timeout vs `retry_after`, WithoutOverlapping, ShouldBeEncrypted)
