<?php

use Laravel\Fortify\Features;

// The app's own login, on only with AUTH_LOCAL_LOGIN (auth.local_login; see
// App\Providers\FortifyServiceProvider). Keys left out keep Fortify's defaults.
return [
    'home' => '/',

    'features' => [
        Features::registration(),
        Features::resetPasswords(),
        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]),
    ],
];
