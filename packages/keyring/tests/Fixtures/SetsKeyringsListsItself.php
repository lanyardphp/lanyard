<?php

namespace Lanyard\Keyring\Tests\Fixtures;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\ServiceProvider;

/** An app's own provider, which boots after the packages', setting two of Keyring's lists instead of pushing to them. */
final class SetsKeyringsListsItself extends ServiceProvider
{
    public function boot(Repository $config): void
    {
        $config->set('keyring.sessions.continue_as_guest', ['welcome']);
        $config->set('keyring.security_log.unlisted', ['acme.report_exported']);
    }
}
