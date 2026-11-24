<?php

return [
    // The middleware group TrackHostSession is added to, at the end. On each
    // request there it keeps the browser's host session alive (seen at most
    // once a minute), notices a password confirmed, and signs out a browser
    // whose session ended elsewhere ("log out other devices", a deleted
    // account) or idled out. Only requests through it count as activity.
    // False: add Lanyard\Laravel\Http\Middleware\TrackHostSession to your
    // groups yourself, after StartSession.
    'middleware_group' => 'web',

    // The assurance levels your app can reach, weakest first, from aal1,
    // aal2 and aal3 (judged by Keyring's rules from what each session
    // proved), each with the route that steps a signed-in person up to it
    // and comes back to url.intended. Discovery lists only these. A level's
    // route proves everything the level needs, at that moment: aal1 the
    // password, aal2 the password and a second factor (or a passkey), which
    // your app records through Lanyard\Laravel\Proofs.
    'levels' => [
        'aal1' => 'password.confirm',
    ],

    // Each records what that package proved, and is on only while the
    // package is installed. fortify: its two-factor sign in records a code
    // (otp). passkeys: laravel/passkeys' sign in and confirmation (Fortify's
    // passkeys too) record the passkey (hwk or swk) in the password's place.
    // Each package's credential changes (a password updated, two-factor or a
    // passkey added or removed) reach apps with a stream whatever these say.
    // Both count only for users of lanyard.guard's provider: a package on a
    // guard of another user table proves and reports nothing.
    'hooks' => [
        'fortify' => true,
        'passkeys' => true,
    ],

    // False: this adapter's migrations don't run with your migrate; publish
    // them (php artisan vendor:publish --tag=lanyard-laravel-migrations) and
    // run your own copies.
    'run_migrations' => true,
];
