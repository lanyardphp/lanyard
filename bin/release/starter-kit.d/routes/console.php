<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Validator;
use Lanyard\Directory\Invitations;

// The first account (nobody can invite yet), and anyone after it without an
// app that invites through the directory.
Artisan::command('invite {email : The address that may make an account}', function (Invitations $invitations, string $email) {
    if (Validator::make(['email' => $email], ['email' => ['email', 'max:255']])->fails()) {
        $this->components->error('Give an email address.');

        return 1;
    }

    $this->line($invitations->link($email, route('dashboard')));
    $this->comment('It lets this address alone make an account, for '.Invitations::DAYS.' days; nothing is emailed, so open or send it yourself. The address is verified as they register.');
})->purpose('Print a link that lets an address make an account (registration takes an invitation)');
