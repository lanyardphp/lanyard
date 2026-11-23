<?php

namespace Tests\Feature\Oidc;

/** Every way a session ends, on Keyring's database session registry. */
class DatabaseRegistrySessionEndTest extends SessionEndTestCase
{
    protected function driver(): string
    {
        return 'database';
    }
}
