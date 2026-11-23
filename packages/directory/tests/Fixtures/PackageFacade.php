<?php

namespace Lanyard\Directory\Tests\Fixtures;

use Illuminate\Support\Facades\Facade;

/** A facade outside Illuminate\Support\Facades, as a package might ship, for ArchitectureTest to catch. */
final class PackageFacade extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'lanyard.directory.package-facade';
    }
}
