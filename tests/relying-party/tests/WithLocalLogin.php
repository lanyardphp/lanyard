<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use PragmaRX\Google2FA\Google2FA;

/**
 * Boots the app with its own login on (AUTH_LOCAL_LOGIN): Fortify's routes and
 * the local-login migrations. The schema differs from the switch's off state,
 * so the database is migrated afresh before such a test and after it.
 */
trait WithLocalLogin
{
    public function createApplication(): Application
    {
        RefreshDatabaseState::$migrated = false;
        $_ENV['AUTH_LOCAL_LOGIN'] = $_SERVER['AUTH_LOCAL_LOGIN'] = 'true';

        try {
            return parent::createApplication();
        } finally {
            unset($_ENV['AUTH_LOCAL_LOGIN'], $_SERVER['AUTH_LOCAL_LOGIN']);
        }
    }

    protected function tearDownWithLocalLogin(): void
    {
        RefreshDatabaseState::$migrated = false;
    }

    /** Fortify's TOTP engine, reading Carbon's clock instead of the real one. */
    protected function totpOnCarbonsClock(): Google2FA
    {
        $engine = new class extends Google2FA
        {
            public function getTimestamp()
            {
                return intdiv(Carbon::now()->getTimestamp(), $this->getKeyRegeneration());
            }
        };

        $this->app->instance(Google2FA::class, $engine);

        return $engine;
    }
}
