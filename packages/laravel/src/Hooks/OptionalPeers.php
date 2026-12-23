<?php

namespace Lanyard\Laravel\Hooks;

/**
 * Whether a package the adapter has a hook for is installed, asked once at
 * boot. A class of its own only so a test can say "not installed":
 * class_exists() can't be faked.
 *
 * @internal
 */
class OptionalPeers
{
    public function installed(string $class): bool
    {
        return class_exists($class);
    }
}
