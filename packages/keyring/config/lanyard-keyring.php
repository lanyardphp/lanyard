<?php

return [
    // Keyring's answer to adding a sign-in method or choosing a new password
    // (StatusResponse), swapped for the adapter's (Keyring::respondWith) to
    // carry on to a page Lanyard kept while the person was still a guest: an
    // invitation opened before registering. False: your app swaps it itself
    // (extend Lanyard\Keyring\Responses\StatusResponse).
    'responses' => true,

    // Keyring's keyring:sweep every minute on the database registry driver,
    // unless keyring.sessions.sweep_every is set (Keyring leaves it off): it
    // ends the sessions that timed out and announces again an ending that
    // was lost, so each reaches Lanyard at least once. False leaves Keyring's
    // setting as your config has it.
    'sweep' => true,
];
