# Picking an adapter

The core, `lanyard/lanyard`, knows nothing of how your app signs people in. An adapter tells it: whose session a browser has, how strongly they were verified, how to ask for more, and when a session ends. Pick it by what your app signs in with:

| Your app signs in with | Adapter |
|---|---|
| [Keyring](https://packagist.org/packages/keyring/keyring) | [`lanyard/keyring`](#lanyardkeyring) |
| Laravel's session guard: Breeze, Fortify, or sign-in code of its own | [`lanyard/laravel`](#lanyardlaravel) |
| anything else | [your own](#your-own) |

Whichever you pick, the protocol, access governance, minimum levels, refresh tokens, agents and the audit log are the core's, and work the same. [What Keyring adds](../packages/keyring/WHAT-KEYRING-ADDS.md) sets the two packages side by side, job by job, with the tests that show each.

## `lanyard/keyring`

Keyring verifies each factor itself, so the adapter hands Lanyard everything it keeps:

- `acr` as `aal1`, `aal2` or `aal3` from what was verified and when, after NIST SP 800-63B, with levels that lapse after their idle and absolute limits, and `amr` per RFC 8176;
- Keyring's own step-up and enrollment pages, so `acr_values`, `max_age` and a minimum level need no code of yours, and the authorize request carries on afterwards;
- single logout from every way a Keyring session ends (reliably on its `database` registry driver), and signing a person out everywhere;
- every password and authenticator change reported to apps with a stream, and Lanyard's events in each person's security log;
- who may hold an admin role, answered as `Keyring::allowSignInWhen()` answers who may sign in.

lanyardphp/server runs on it. [Its README](../packages/keyring/README.md) says which Keyring versions it takes and what to set up.

## `lanyard/laravel`

It needs only Laravel's session guard. It follows the guard's sign ins and sign outs as host sessions, so signing out, logging out other devices and deleting an account sign people out of every app at once. Assurance is what your app records:

- a sign in counts the password: `aal1`, with `amr` `["pwd"]`, the one level declared out of the box, stepped up to on `password.confirm`;
- for `aal2` or `aal3`, declare each level with the route that steps a person up to it, and record the second factor or the passkey through `Lanyard\Laravel\Proofs`, or let the Fortify and `laravel/passkeys` hooks record them;
- a proof lasts as long as the session, so only `max_age` and `prompt=login` ask again;
- a session ends only in the ways the guard shows it: a cleared session store, a deleted cookie or a password reset that signs nobody out idles out instead;
- there's no security log, risk check or device list: those are Keyring's.

CI installs it as its README says in a fresh Breeze app and runs the core's protocol suite and the OpenID conformance suite's provider plans against it. [Its README](../packages/laravel/README.md) has the install, the levels and the hooks, and "What you get without Keyring".

## Your own

Any other sign in (a guard of its own, another auth package) takes an adapter of your own: classes implementing the five contracts in `Lanyard\Contracts`.

| Contract | What it answers | Bound by | Default |
|---|---|---|---|
| `HostSessions` | the browser's session, whether a session is still alive, signing out the host's way, and `signOutEverywhere()` | `lanyard.adapter.sessions` | none |
| `Assurance` | `acr`, `amr` and `auth_time`; the step-up page, or whether the session meets a requirement without one (`prompt=none`); the levels, weakest first | `lanyard.adapter.assurance` | none |
| `People` | people by ID and by login (`login_hint`) | `lanyard.adapter.people` | the guard's user provider |
| `SignInGate` | whether the host still lets a person sign in, asked before they may hold an admin role | the container | everyone may |
| `ClaimsResolver` | a person's claim values for one client and its granted scopes | `lanyard.claims` | `email`, `email_verified`, `name`, `updated_at` from the user model |

The config keys are in `config/lanyard.php`; bind `SignInGate` in a service provider of yours (`$this->app->bind(SignInGate::class, YourGate::class)`). Without the first two, Lanyard throws `Lanyard\Exceptions\MissingAdapter`. "What the host provides" in [the core's README](../packages/lanyard/README.md#what-the-host-provides) and each contract's docblocks say what every method must do. Beyond them, an adapter:

- reports what happens to its sessions to `Lanyard\Sessions\IdpSessions`: `moved()` when a session gets a new handle, `ended()` (or `endedByHash()`, when it keeps only each handle's SHA-256) and `everyoneSignedOut()`. These are direct calls, never events: a handle may be a secret, and a queued listener would write it into the queue;
- closes the ways back in (a "remember me" cookie) when it signs someone out everywhere;
- reports credential changes for apps with a stream: `credentialChanged($userId, $credentialType, $changeType)` on `Lanyard\SecurityEvents\SecurityEvents`, with CAEP's types;
- reports as `auth_time` the oldest verification among the methods its `amr` lists, and for a requirement with a `verifiedSince` counts only what was proved at or after it, as both adapters do;
- throws `Lanyard\Exceptions\CannotStepUp` from `stepUp()` when nothing the account has can meet the requirement, and Lanyard sends the app `access_denied`.

Test it with `Lanyard\Testing\ProtocolConformance`, the protocol end to end as a trait: the code flow, userinfo, step-up, `prompt=none`, every way a session ends, access, minimum levels, claims, refresh tokens, consent, agents, signing out everywhere, a received signal and the CAEP events. Use it in a test case extending Laravel's and implement its seven hooks:

| Hook | What it does |
|---|---|
| `lanyardUser()` | makes a new person the host can sign in |
| `signInAt($user, $acr)` | signs them in to the host at that level, in this browser |
| `answerStepUp($challenge)` | does what the person does on the host's step-up page, to its strongest level, and returns the authorize request's answer afterwards |
| `endHostSessionTheHostsWay()` | ends this browser's session the host's way (signing out, an admin revoking it) |
| `moveHostSession()` | moves this browser's session to a new handle |
| `lapseHostSession()` | ends the session at the host without anything saying so |
| `changePasswordTheHostsWay($user)` | changes or resets the person's password the host's way |

On a host with one level, the tests that ask for a level above the session skip, saying why. `KeyringProtocolTest` (`packages/keyring/tests/Feature/`) and `LaravelProtocolTest` and `TwoLevelProtocolTest` (`packages/laravel/tests/Feature/`) are worked examples, and `Lanyard\Testing\FakeHost` is the in-memory adapter the core's own suite runs it on.
