<?php

namespace Lanyard\Keyring\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/** Every way a session ends, on Keyring's cache session registry (the array store), which can't list sessions. */
final class CacheRegistrySessionEndTest extends SessionEndTestCase
{
    protected function driver(): string
    {
        return 'cache';
    }

    /** Best effort: a cleared cache ends every Keyring session without a word, and Keyring can't sweep a cache, so only Lanyard's sweep ends their IdP sessions. */
    public function test_a_cleared_cache_ends_nothing_until_lanyards_sweep(): void
    {
        Cache::store('array')->flush();

        $this->assertEnded();

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('laptop', 'phone', 'grace');
    }
}
