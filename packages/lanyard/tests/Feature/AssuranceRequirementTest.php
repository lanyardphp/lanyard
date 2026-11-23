<?php

namespace Lanyard\Tests\Feature;

use InvalidArgumentException;
use Lanyard\Assurance\AcrLevels;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Contracts\Assurance;
use Lanyard\Tests\TestCase;

/** A minimum raises a requirement and never lowers it, and only a level the host declares can be one (the fake host's: low, high). */
final class AssuranceRequirementTest extends TestCase
{
    public function test_a_minimum_raises_a_weaker_requirement_keeping_its_moment_and_leaves_a_stronger_one(): void
    {
        $levels = AcrLevels::of(app(Assurance::class));
        $low = new AssuranceRequirement('low', 1234);
        $high = new AssuranceRequirement('high', null);

        $this->assertEquals(new AssuranceRequirement('high', 1234), $low->atLeast('high', $levels));
        $this->assertSame($low, $low->atLeast('low', $levels));
        $this->assertSame($high, $high->atLeast('low', $levels));
    }

    public function test_a_level_the_host_doesnt_declare_cant_be_a_minimum(): void
    {
        $this->expectExceptionObject(new InvalidArgumentException('"aal2" isn\'t a level the host declares, so it can\'t be a minimum.'));

        (new AssuranceRequirement('low', null))->atLeast('aal2', AcrLevels::of(app(Assurance::class)));
    }
}
