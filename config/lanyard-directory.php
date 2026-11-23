<?php

return [
    'routes' => [
        // The API at /api/directory/users and /api/directory/invites, and the
        // link an invitation emails at /invitations/continue: the paths this
        // app's directory has had since the proof of concept.
        'api' => 'api/directory',
        'invitation' => 'invitations/continue',
    ],

    // Someone opening an invitation without an account registers first
    // (Keyring's page), which App\Registration\WhoMayRegister lets the
    // invited address do.
    'registration_route' => 'register',

    // The most subjects one lookup may ask about.
    'max_batch' => 50,

    // Requests a minute, per client.
    'per_minute' => 60,
    'invites_per_minute' => 10,

    // Invitations one client may send one address in an hour. More are
    // answered the same way (202) and not sent.
    'invites_per_recipient_per_hour' => 5,
];
