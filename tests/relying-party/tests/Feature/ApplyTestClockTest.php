<?php

use Illuminate\Console\Application as Artisan;
use Illuminate\Support\Facades\File;

// The SSO browser tests' clock is set before each request is routed and when
// artisan starts, in an app whose environment is local from the start; an
// app a test switches to local keeps the real clock, so a clock file left in
// this checkout never moves Pest's. In a storage folder of the test's own, as
// TestClockTest's.
beforeEach(function () {
    $this->storage = sys_get_temp_dir().'/apply-test-clock-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->storage.'/framework');
    $this->app->useStoragePath($this->storage);
    File::put(storage_path('framework/test-clock'), '90');
});

afterEach(fn () => File::deleteDirectory($this->storage));

// As APP_ENV=local in .env does.
function startLocal(): void
{
    config(['app.env' => 'local']);
    app()['env'] = 'local';
}

// As the console kernel does for each `php artisan` run.
function startArtisan(): void
{
    new Artisan(app(), app('events'), app()->version());
}

it('runs Laravel\'s clock ahead locally before a request is routed', function () {
    startLocal();

    $this->get('/up');

    expect(now()->getTimestamp())->toEqualWithDelta(time() + 90, 1);
});

it('runs it ahead locally when artisan starts', function () {
    startLocal();

    startArtisan();

    expect(now()->getTimestamp())->toEqualWithDelta(time() + 90, 1);
});

it('keeps the real clock in an app a test switches to local', function () {
    $this->app['env'] = 'local';

    $this->get('/up');
    startArtisan();

    expect(now()->getTimestamp())->toEqualWithDelta(time(), 1);
});
