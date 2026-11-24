<?php

// With the app's own login (auth.local_login), Fortify has login and logout.
$localLogin = (bool) env('AUTH_LOCAL_LOGIN', false);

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
            // The Lanyard IdP next door. OIDC_PROFILE=standard takes any
            // OpenID provider (the conformance suite's RP plans).
            'profile' => env('OIDC_PROFILE', 'lanyard'),

            // Its discovery document must name exactly this issuer, and every
            // token it signs must carry it.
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
            // standard profile keeps every value as it is. OIDC_ACR sets it, as
            // a JSON object ({"urn:example:mfa":"mfa"}).
            'acr' => json_decode((string) env('OIDC_ACR', 'null'), true),

            // Lanyard profile only: the directory API, under the issuer.
            'directory' => [
                'path' => '/api/directory',
                'cache_ttl' => 300,
            ],
        ],
    ],

    // SSO required per email domain: domain => provider name. People at one
    // sign in through its provider only, and the app's own login, password
    // reset and registration are closed for them. OIDC_DOMAINS lists the
    // default provider's, comma-separated.
    'domains' => array_fill_keys(array_filter(array_map(trim(...), explode(',', (string) env('OIDC_DOMAINS', '')))), 'default'),

    // Where people land after signing in or out, and where a refused sign in
    // is explained (the 'error' flash message).
    'home' => '/',

    // RequireRecentVerification sends people back to the provider when it
    // verified them longer ago than this, in seconds. A route can pass its
    // own: RequireRecentVerification::class.':60'.
    'max_age' => (int) env('OIDC_DANGER_ZONE_MAX_AGE', 300),

    // A path, or false to leave the route out. Signing in with another
    // OpenID client (Socialite, say): set sign_in and sign_out to false, keep
    // the callback (step-up comes back there) and the back-channel route, and
    // call SsoSessions::remember() once your client has signed the person in.
    'routes' => [
        // For the browser routes: sign in, the callback and sign out.
        'middleware' => ['web'],

        'sign_in' => $localLogin ? 'sso/login' : 'login',        // GET
        'callback' => 'auth/callback',                           // GET, named oidc.callback
        'sign_out' => $localLogin ? 'sso/logout' : 'logout',     // POST
        'backchannel_logout' => 'api/oidc/backchannel-logout',   // POST, named oidc.backchannel-logout

        // The sign in and sign out routes' names. The sign-out button posts
        // to sign_out's, which signs out both kinds of session.
        'names' => [
            'sign_in' => $localLogin ? 'oidc.login' : 'login',
            'sign_out' => $localLogin ? 'oidc.logout' : 'logout',
        ],
    ],

    // EnsureSsoSessionIsLive, added to these middleware groups ahead of
    // authentication, signs out a session whose provider session ended. Add
    // 'api' when an SPA calls it with the session (Sanctum's statefulApi()):
    // on the cookie driver this check is what ends such a session.
    'live_sessions' => [
        'enabled' => true,
        'groups' => ['web'],
    ],

    // The session store a back-channel logout ends sessions in. Null: the
    // app's (session.driver). On the cookie driver nothing can be ended from
    // outside, and the live-session middleware signs the browser out instead.
    // This app keeps its sessions in the database (SESSION_DRIVER=database).
    'session_store' => 'database',

    // The connector's own tables (database/migrations), named otherwise when
    // the app already has a table by one of these names. Fixed once migrated.
    'tables' => [
        'sessions' => 'sso_sessions',
        'identities' => 'sso_identities',
    ],

    // Shadow users: the app's own user for each person, holding nothing but
    // the provider's subject.
    'users' => [
        // Null: the model of the web guard's user provider.
        'model' => null,

        // Null: an sso_identities row per (issuer, sub) points at the user,
        // which is created empty. A column name (e.g. 'sub'): the users table
        // holds the subject itself, which only an app with one provider may
        // do, since two providers can give two people the same sub.
        // This app has one provider, and users.sub holds its subject.
        'subject_column' => 'sub',
    ],

    // AuthenticateAgent, the middleware for an MCP server's routes
    // (laravel/mcp's Mcp::web(…)->middleware(AuthenticateAgent::class)),
    // checks an agent's token at the default provider's introspection
    // endpoint as this app's client, and reuses the answer for at most 30
    // seconds, never past the token's exp.
    'agents' => [
        // The MCP server's resource: the https URL registered for it at the
        // provider (Lanyard: lanyard:client-settings --resource=…). Only
        // tokens bound to exactly this are let in. routes/ai.php serves the
        // MCP server only when this is set.
        'resource' => env('OIDC_MCP_RESOURCE'),
    ],
];
