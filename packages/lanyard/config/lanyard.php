<?php

return [
    // The issuer: the exact value in discovery, in every token's iss, and
    // what relying parties are configured with. https outside local and
    // testing.
    'issuer' => rtrim((string) env('LANYARD_ISSUER', env('APP_URL')), '/'),

    // Lanyard's own secrets, never APP_KEY: they MAC access tokens and
    // encrypt what is stored (Lanyard\Security\Secrets). A comma-separated
    // list of "id:base64-secret" (at least 32 random bytes each), the current
    // one first. To rotate, put a new one in front and run
    // lanyard:keys:rotate --unless-too-soon; remove the old one only once
    // nothing made with it is left (refresh chains, IdP sessions, stream
    // headers): the steps are in docs/host-operations.md.
    'secrets' => env('LANYARD_SECRETS'),

    // A CA bundle for the provider's own calls to clients (back-channel
    // logout), for clients served with a private CA. Unset: the system's.
    'ca_bundle' => env('LANYARD_CA_BUNDLE') ?: null,

    // The least assurance level anyone signs in to any client at, one of
    // the levels the host declares (discovery's acr_values_supported). A
    // client's or a group's minimum (lanyard:client-settings --min-acr,
    // lanyard:group --min-acr) and an app's acr_values only raise it. Unset:
    // the weakest level. One the host doesn't declare refuses every sign in
    // with access_denied, and logs why.
    'minimum_acr' => env('LANYARD_MINIMUM_ACR') ?: null,

    // Every table Lanyard owns is named with this prefix. Fixed once
    // migrated: changing it later points Lanyard at tables that don't exist.
    'table_prefix' => 'lanyard_',

    // False: migrate runs none of Lanyard's own migrations, only the copies
    // published with php artisan vendor:publish --tag=lanyard-migrations
    // (docs/host-operations.md, "Running your own copies of the migrations").
    'run_migrations' => true,

    'routes' => [
        // Where the endpoints live: {prefix}/authorize, {prefix}/token...
        // Discovery is always at the issuer's /.well-known/openid-configuration.
        'prefix' => 'oidc',

        // The browser routes (authorize, logout, asking for access): the
        // host's session and CSRF check, and the guard below.
        'middleware' => ['web'],
    ],

    // The host's guard people are signed in with.
    'guard' => 'web',

    // The pages Lanyard shows: the logout question, an error page, the page
    // for someone who may not use the app they're signing in to, and the
    // consent page (Lanyard\Consent\Consents says when it's shown).
    'views' => [
        'logout' => 'lanyard::logout',
        'error' => 'lanyard::error',
        'no_access' => 'lanyard::no-access',
        'consent' => 'lanyard::consent',
    ],

    // A frontend of your own that shows those pages instead, such as a
    // single-page app on this site: the path it serves them under (such as
    // /interaction), where the browser goes to {frontend}/{consent,
    // no-access,logout,error}?handle=… and the page reads and answers the
    // handle at {prefix}/interactions/{kind}/{handle}. A path on this site
    // only. Null: the views above.
    'interactions' => [
        'frontend' => null,
    ],

    // The host's page that shows a person their apps (Lanyard\Access\Launcher):
    // asking for access there comes back to this path.
    'launcher_path' => '/dashboard',

    // The host's page that lists a person's agents (Lanyard\Agents\YourAgents):
    // revoking one there comes back to this path.
    'agents_path' => env('LANYARD_AGENTS_PATH', '/agents'),

    // The scopes clients may be registered for, with what each lets them do.
    'scopes' => [
        'openid' => 'Sign you in',
        'email' => 'See your email address',
        'profile' => 'See your name',
    ],

    // A class implementing Lanyard\Contracts\ClaimsResolver. Null: the
    // user's email, email_verified, name and updated_at attributes.
    'claims' => null,

    // The host adapter: classes implementing Lanyard\Contracts\HostSessions,
    // Assurance and People. An adapter package (lanyard/keyring) binds its
    // own; set these only to use classes of your own instead. Null for
    // people: the guard's user provider.
    'adapter' => [
        'sessions' => null,
        'assurance' => null,
        'people' => null,
    ],

    'signing_keys' => [
        // How long a retired key stays in the JWKS before lanyard:keys:rotate
        // drops it. Never less than the longest delivery window plus 24
        // hours: a shorter setting is raised to that.
        'retired_retention_hours' => (int) env('LANYARD_RETIRED_KEY_RETENTION_HOURS', 24 * 7),
    ],

    'id_token_ttl' => 300,

    'logout_token_ttl' => 120,

    // The longest a replaced client secret may keep working next to the new
    // one (lanyard:client --keep-previous-secret-for).
    'previous_secret_max_hours' => 24 * 7,

    // Refresh tokens, for the clients registered for them (lanyard:client
    // --refresh-tokens). Each works once: a refresh replaces it, and a
    // second use revokes every token refreshed from that sign in. None
    // outlives the IdP session it was issued in. How long each lasts, in
    // seconds (14 days).
    'refresh_tokens' => [
        'ttl' => (int) env('LANYARD_REFRESH_TOKEN_TTL', 14 * 24 * 60 * 60),
    ],

    // The audit log (Lanyard\Audit\AuditLog): governance changes, app sign
    // ins and what Lanyard sent and received, with who did each, by ID. How
    // many days a row is kept; lanyard:prune deletes older ones. Null or 0
    // keeps every row.
    'audit' => [
        'keep_for' => 365,
    ],

    // Admin roles (Lanyard\Admin\AdminRoles), held just in time: the
    // longest an eligible person may activate one for, in minutes (4 hours).
    // Standing roles instead make a grant active until it's revoked, with
    // nothing to activate (README, Admin roles, says what that gives up).
    // Only true turns that on, so a value meant as off (off, no) leaves
    // roles just in time.
    'admin' => [
        'max_activation' => 240,
        'standing_roles' => env('LANYARD_ADMIN_STANDING_ROLES', false) === true,
    ],

    // Security event tokens pushed by registered signal senders
    // (lanyard:signal-sender): how long, in seconds, one is accepted after
    // its iat (24 hours). Its jti is kept that long, so a replay does
    // nothing (lanyard:prune forgets it after).
    'signals' => [
        'max_age' => (int) env('LANYARD_SIGNALS_MAX_AGE', 24 * 60 * 60),
    ],

    // Requests a minute at the token endpoint and userinfo, counted per
    // client: the client that authenticated, the client the access token was
    // issued to. A request that fails to authenticate counts against its
    // address instead. Userinfo also counts per access token, so one token
    // (a stolen one, say) can't use up its client's limit. Asking for
    // access on the no-access page counts per person, refused or not.
    // Introspection counts per client that authenticated, as the token
    // endpoint does.
    'rate_limits' => [
        'token_per_minute' => 600,
        'userinfo_per_minute' => 600,
        'userinfo_per_token_per_minute' => 60,
        'failed_authentication_per_minute' => 20,
        'access_requests_per_person_per_hour' => 10,
        // Pushed signals: every request per address, before it's verified;
        // per sender only for a SET that passed every check and is new.
        'signals_per_address_per_minute' => 120,
        'signals_per_sender_per_minute' => 60,
        'introspection_per_minute' => 600,
        // Fetches of a client's metadata document (an unknown or expired
        // one) that requests which haven't authenticated make, wherever they
        // name it (authorize, logout, token, revocation), per address.
        'metadata_document_fetches_per_address_per_minute' => 30,
    ],

    // Where back-channel logout jobs go. Null: the host's default
    // connection and queue. A queue of their own (LANYARD_QUEUE=lanyard)
    // keeps a slow client from delaying the host's other jobs, but then a
    // worker must listen to it (queue:work --queue=lanyard,default), or no
    // logout token is sent at all.
    'queue' => [
        'connection' => env('LANYARD_QUEUE_CONNECTION'),
        'name' => env('LANYARD_QUEUE'),
    ],

    // The sweep (every minute), prune and purge (hourly) and key rotation
    // (monthly) on the host's scheduler. False: schedule them yourself.
    'schedule' => true,

    // Agents known by the URL of their client metadata document, which they
    // send as their client_id (draft-ietf-oauth-client-id-metadata-document):
    // public, third party, open to everyone, and only for a resource
    // (Lanyard\Clients\MetadataDocuments). Off unless enabled, and then
    // only on the hosts listed (comma-separated in the env). A document is
    // kept for its Cache-Control max-age, never less than the minimum nor
    // more than the maximum (seconds); one that fails is never kept.
    'client_metadata_documents' => [
        'enabled' => (bool) env('LANYARD_CLIENT_METADATA_DOCUMENTS', false),
        'allowed_hosts' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('LANYARD_CLIENT_METADATA_DOCUMENT_HOSTS', ''))))),
        'min_cache_seconds' => (int) env('LANYARD_CLIENT_METADATA_DOCUMENT_MIN_CACHE', 300),
        'max_cache_seconds' => (int) env('LANYARD_CLIENT_METADATA_DOCUMENT_MAX_CACHE', 3600),
    ],

    // Refuses, before the session starts, a request from another site whose
    // new session cookie would replace the browser's and sign it out of the
    // provider: on the host's pages a request by another method than GET
    // (a form posted from another site), on Lanyard's anything but a top-level
    // GET navigation. Prepended to the group below; "except" lists paths (as
    // for $request->is()) the host takes cross-site posts on, such as its own
    // form_post callbacks.
    'cross_site_refusal' => [
        'enabled' => true,
        'group' => 'web',
        'except' => [],
    ],
];
