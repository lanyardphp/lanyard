<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Http\Request;
use Lanyard\Lanyard;
use Lanyard\OAuth\Servers;
use Lanyard\Signing\SigningKeys;
use Lanyard\Tests\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/** Nothing of one request is left for the next in a long-lived process (Octane, a queue worker). */
final class OctaneStateTest extends TestCase
{
    public function test_no_class_keeps_state_in_a_static_property(): void
    {
        $statics = collect(Finder::create()->files()->in(dirname(__DIR__, 2).'/src')->name('*.php'))
            ->map(fn (SplFileInfo $file) => 'Lanyard\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()))
            ->filter(fn (string $class) => class_exists($class) || trait_exists($class))
            ->flatMap(fn (string $class) => collect((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_STATIC))
                ->filter(fn (ReflectionProperty $property) => $property->getDeclaringClass()->getName() === $class)
                ->map(fn (ReflectionProperty $property) => "{$class}::\${$property->getName()}"));

        // The one exception, by design (docs/lanyard/dependency-injection.md, spot 2): the table
        // prefix for models and the migration, set once at boot from config, which no request changes.
        $this->assertSame([Lanyard::class.'::$tablePrefix'], $statics->values()->all());
    }

    public function test_each_request_gets_an_authorization_server_of_its_own(): void
    {
        app(SigningKeys::class)->rotate();
        $servers = app(Servers::class);

        $this->assertNotSame($servers->authorization(Request::create('/one')), $servers->authorization(Request::create('/two')));
    }
}
