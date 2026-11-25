<?php

return [
    // The provider a route or a session uses when it names none.
    'default' => 'default',

    // The OpenID providers people sign in with, by a name of your choosing.
    // Keys a provider leaves out take the defaults shown in 'default'.
    'providers' => [
        'default' => [
            // standard: any OpenID provider, lenient where the specs allow (an
            // ID token without sid, an untyped logout token, and one without
            // exp when logout_token_exp is false).
            // lanyard: a Lanyard IdP, strictly (sid and typed logout tokens
            // with exp required), with the aal levels and the directory.
            // Both accept RS256 signatures only: never HS256, never none.
            'profile' => env('OIDC_PROFILE', 'standard'),

            // Its discovery document must name exactly this issuer, and every
            // token it signs must carry it. https outside the local and testing
            // environments, as every endpoint it publishes must be.
            'issuer' => env('OIDC_ISSUER'),
            'client_id' => env('OIDC_CLIENT_ID'),
            'client_secret' => env('OIDC_CLIENT_SECRET'),

            'scopes' => ['openid', 'email', 'profile'],

            // A CA bundle for calls to the provider, when it's served with a
            // private CA. Unset: the system's.
            'ca_bundle' => env('OIDC_CA_BUNDLE') ?: null,

            // Clock skew allowed on exp, iat and auth_time, in seconds.
            'leeway' => 30,

            // A token issued longer ago than this is refused, whatever its exp.
            'max_token_age' => 600,

            // How long discovery and the signing keys are cached, in seconds.
            // An unknown key ID fetches the keys again (at most once a minute).
            'cache_ttl' => 3600,

            // Standard profile only: false accepts logout tokens without exp,
            // from providers built before Back-Channel Logout 1.0 required it.
            'logout_token_exp' => true,

            // The provider's acr values, mapped to the names this app uses
            // (['urn:example:mfa' => 'mfa']). A value the map doesn't name is
            // dropped. Null: the lanyard profile keeps aal1 to aal3, and the
            // standard profile keeps every value as it is.
            'acr' => null,

            // Lanyard profile only: the directory API, under the issuer.
            'directory' => [
                'path' => '/api/directory',
                'cache_ttl' => 300,
            ],

            // True: a first sign in whose email this provider verified
            // (email_verified true; the email scope in scopes) is linked to
            // the existing user with exactly that email, if that user has no
            // password and verified the address here (MustVerifyEmail).
            // Never one with a password: whoever set it may have claimed the
            // address before its owner came. Only for a provider you trust
            // to verify addresses.
            'link_by_verified_email' => false,
        ],
    ],

    // SSO required per email domain: domain => provider name
    // (['company.com' => 'default']). People at a domain sign in through its
    // provider only: the email-first route sends them there, a password sign
    // in (Auth::attempt) is refused for a user whose email is at one, and a
    // sign in is refused when its email is at a domain of another provider,
    // or, when it started from an email, isn't a verified one at that domain.
    // OIDC_DOMAINS lists the default provider's, comma-separated.
    'domains' => array_fill_keys(array_filter(array_map(trim(...), explode(',', (string) env('OIDC_DOMAINS', '')))), 'default'),

    // Where people land after signing in or out, and where a refused sign in
    // is explained (the 'error' flash message).
    'home' => '/',

    // RequireRecentVerification sends people back to the provider when it
    // verified them longer ago than this, in seconds. A route can pass its
    // own: RequireRecentVerification::class.':60'.
    'max_age' => 300,

    // A path, or false to leave the route out. Signing in with another
    // OpenID client (Socialite, say): set sign_in, initiate_login and sign_out
    // to false, keep the callback (step-up comes back there) and the
    // back-channel route, and call SsoSessions::remember() once your client
    // has signed the person in.
    'routes' => [
        // For the browser routes: sign in, its start by the provider (the
        // GET), the callback and sign out.
        'middleware' => ['web'],

        'sign_in' => 'login',                                    // GET, named login
        // A sign in the provider starts (OIDC Core section 4), from its app
        // launcher, say: register this URL there as the initiate login URI.
        // GET, named oidc.initiate-login; a POST is sent on as that GET by a
        // 303, outside these middleware (no session, no CSRF check).
        'initiate_login' => 'auth/initiate-login',
        // The redirect URI, with one provider. With more, each provider's
        // is this path and its name (auth/callback/default,
        // auth/callback/other), and this path alone is refused. Register
        // each provider's exact URI there, never a wildcard or a parent
        // path. Every entry under providers counts, one left empty too.
        // GET, named oidc.callback.
        'callback' => 'auth/callback',
        'sign_out' => 'logout',                                  // POST, named logout
        // A signed-in user connects their SSO identity to their account here,
        // and disconnects it: form buttons the app shows (README, "Linking
        // accounts").
        'link' => 'auth/link',                                   // POST, named oidc.link; DELETE, named oidc.unlink
        // After auth on both: a recent password confirmation. Laravel's
        // password.confirm sends the person to the app's password.confirm
        // route (Breeze and Fortify have one) when they last confirmed more
        // than auth.password_timeout seconds ago. Middleware of your own
        // that does the same may take its place.
        'link_middleware' => ['password.confirm'],
        // Email first: an address at a domain in 'domains' goes to its
        // provider, any other back to the app's login with the email as old input.
        'email' => 'auth/email',                                 // POST, named oidc.email
        'backchannel_logout' => 'api/oidc/backchannel-logout',   // POST, named oidc.backchannel-logout
        // Where a provider pushes security events (Shared Signals, RFC 8935):
        // register this URL as the app's stream there. POST, named oidc.ssf-events.
        'ssf_events' => 'api/ssf/events',

        // The names of the sign in and sign out routes. Beside the app's own
        // login and logout routes, which have these names, name them
        // otherwise (oidc.login, oidc.logout): two routes of one name break
        // php artisan route:cache.
        'names' => [
            'sign_in' => 'login',
            'sign_out' => 'logout',
        ],
    ],

    // What the CAEP events a provider pushes to the ssf_events route do.
    // session-revoked always ends the sessions it names. An assurance level
    // that falls makes RequireRecentVerification ask again; one that rises
    // does nothing.
    'signals' => [
        // revoked: end the person's sessions here when a password is changed
        // or deleted, or any credential revoked or deleted, but not when one
        // is added. sign_out: on every change. ignore: never.
        'credential_change' => 'revoked',
    ],

    // EnsureSsoSessionIsLive, added to these middleware groups ahead of
    // authentication, signs out a session whose provider session ended. Add
    // 'api' when an SPA calls it with the session (Sanctum's statefulApi()):
    // on the cookie driver this check is what ends such a session.
    'live_sessions' => [
        'enabled' => true,
        'groups' => ['web'],
    ],

    // lanyard-connect:prune, daily on the host's scheduler (left out on the
    // cookie session driver, where it can't tell which sessions ended).
    // False: schedule it yourself.
    'schedule' => true,

    // The session store a back-channel logout ends sessions in. Null: the
    // app's (session.driver). On the cookie driver nothing can be ended from
    // outside, and the live-session middleware signs the browser out instead.
    'session_store' => null,

    // The connector's own tables (database/migrations), named otherwise when
    // the app already has a table by one of these names. Fixed once migrated.
    'tables' => [
        'sessions' => 'sso_sessions',
        'identities' => 'sso_identities',
    ],

    // False: migrate runs none of the connector's own migrations, only the
    // copies published with php artisan vendor:publish
    // --tag=lanyard-connect-migrations (docs/host-operations.md, "Running
    // your own copies of the migrations").
    'run_migrations' => true,

    // Shadow users: the app's own user for each person, holding nothing but
    // the provider's subject.
    'users' => [
        // Null: the model of the web guard's user provider.
        'model' => null,

        // Null: an sso_identities row per (issuer, sub) points at the user,
        // which is created empty. A column name (e.g. 'sub'): the users table
        // holds the subject itself, which only an app with one provider may
        // do, since two providers can give two people the same sub.
        'subject_column' => null,

        // The users table's email column, which link_by_verified_email and
        // 'domains' read.
        'email_column' => 'email',
    ],

    // AuthenticateAgent, the middleware for an MCP server's routes
    // (laravel/mcp's Mcp::web(…)->middleware(AuthenticateAgent::class)),
    // checks an agent's token at the default provider's introspection
    // endpoint as this app's client, and reuses the answer for at most 30
    // seconds, never past the token's exp.
    'agents' => [
        // The MCP server's resource: the https URL registered for it at the
        // provider (Lanyard: lanyard:client-settings --resource=…). Only
        // tokens bound to exactly this are let in.
        'resource' => env('OIDC_MCP_RESOURCE'),
    ],
];
