<?php

return [
    'routes' => [
        // Where the API lives: {api}/users and {api}/invites. Null: under
        // Lanyard's own prefix, {lanyard.routes.prefix}/directory.
        'api' => null,

        // The link an invitation emails to an address without an account.
        // Null: {lanyard.routes.prefix}/invitations/continue.
        'invitation' => null,
    ],

    // The named route someone opening an invitation without an account is
    // sent to, to make one. Your registration should let the invited
    // address register: ask Lanyard\Directory\Contracts\Invitations.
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
