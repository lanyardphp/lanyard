<?php

use App\Support\TestClock;
use Illuminate\Support\Facades\File;

// The SSO browser tests' clock (the IdP's tests/e2e/sso.ts), in a storage
// folder of the test's own, so a clock the browser tests left in this
// checkout is never read or removed.
beforeEach(function () {
    $this->storage = sys_get_temp_dir().'/test-clock-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->storage.'/framework');
    $this->app->useStoragePath($this->storage);
});

afterEach(fn () => File::deleteDirectory($this->storage));

it('runs Laravel\'s clock ahead locally, and back again', function () {
    $this->app['env'] = 'local';

    $this->artisan('test-clock', ['seconds' => '90'])->expectsOutput('90')->assertSuccessful();
    TestClock::apply();

    expect(now()->getTimestamp())->toEqualWithDelta(time() + 90, 1);

    $this->artisan('test-clock', ['seconds' => '0'])->expectsOutput('0')->assertSuccessful();
    expect(storage_path('framework/test-clock'))->not->toBeFile();
});

it('keeps the clock running', function () {
    $this->app['env'] = 'local';
    TestClock::set(30);
    TestClock::apply();

    $before = now();
    usleep(10_000);

    expect(now()->greaterThan($before))->toBeTrue();
});

it('refuses outside local, and ignores a clock left behind', function () {
    File::put(storage_path('framework/test-clock'), '90');

    $this->artisan('test-clock', ['seconds' => '120'])->assertFailed();
    TestClock::apply();

    expect(TestClock::offset())->toBe(0)
        ->and(now()->getTimestamp())->toEqualWithDelta(time(), 1)
        ->and(File::get(storage_path('framework/test-clock')))->toBe('90');
});

it('takes whole seconds only', function () {
    $this->app['env'] = 'local';

    $this->artisan('test-clock', ['seconds' => '1.5'])->assertFailed();
    $this->artisan('test-clock', ['seconds' => 'soon'])->assertFailed();

    expect(storage_path('framework/test-clock'))->not->toBeFile();
});
