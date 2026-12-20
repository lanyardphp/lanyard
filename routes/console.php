<?php

use App\Http\Controllers\DemoStateController;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Lanyard\Directory\Invitations;

Artisan::command('example:reset', function () {
    if (! app()->environment(DatabaseSeeder::ENVIRONMENTS)) {
        $this->components->error('The demo accounts only exist with APP_ENV='.implode(', ', DatabaseSeeder::ENVIRONMENTS).'.');

        return 1;
    }

    // Deleting a user removes their Keyring data too (sign-in methods,
    // devices, sessions, pending email changes).
    User::query()->whereIn('email', ['demo@keyring.test', '2fa@keyring.test', 'second@keyring.test'])->get()->each->delete();

    $this->call('db:seed', ['--class' => DatabaseSeeder::class]);
})->purpose('Put the two demo accounts back the way they started');

Artisan::command('example:links {--base= : Where the app is reached, if not APP_URL} {--hours=24 : How long the links work}', function () {
    abort_unless(app()->isLocal(), 1, 'The links only work with APP_ENV=local.');

    $base = rtrim($this->option('base') ?: config('app.url'), '/');
    $until = now()->addHours((int) $this->option('hours'));

    foreach (DemoStateController::STATES as $state => $about) {
        $this->line("<info>{$about}</info>");
        $this->line($base.URL::temporarySignedRoute('demo.state', $until, ['state' => $state], absolute: false));
        $this->newLine();
    }

    $this->comment("The links work until {$until->toDayDateTimeString()} UTC. Each one signs the browser out first.");
})->purpose('Print signed links straight into each state of the app, like halfway through a sign in');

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
