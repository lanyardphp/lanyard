<?php

namespace Lanyard\Support;

use Illuminate\Contracts\Config\Repository;

/**
 * The name of the user provider behind a guard, as Laravel's auth manager
 * finds it, read from config/auth.php: lanyard/keyring checks at boot that
 * its guard and Lanyard's share one, and lanyard/laravel whether a guard's
 * user is one of the session owner's provider.
 *
 * @internal
 */
final class UserProviderNames
{
    /** The provider's name: a null guard is the default guard, and a guard without a provider has the default provider. */
    public static function ofGuard(Repository $config, mixed $guard): string
    {
        $guard ??= $config->get('auth.defaults.guard');

        return self::text($config->get('auth.guards.'.self::text($guard).'.provider') ?? $config->get('auth.defaults.provider'));
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
