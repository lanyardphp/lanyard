<?php

// The architecture test's proof that it finds each kind of reference.

use App\Models\User;
use Keyring\Facades\Keyring;
use Lanyard\Connect\OidcClient;

$coreClass = 'Lanyard\\Http\\BearerToken';
$facade = Keyring::class;
$hostClass = User::class;
$passport = '\\Laravel\\Passport\\Passport';
$connector = OidcClient::class;
