<?php

namespace Tests\Feature\Oidc;

/** Every way a session ends, on Keyring's cache session registry (the array store). */
class CacheRegistrySessionEndTest extends SessionEndTestCase
{
    protected function driver(): string
    {
        return 'cache';
    }
}
