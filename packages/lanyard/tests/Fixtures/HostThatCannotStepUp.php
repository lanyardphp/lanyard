<?php

namespace Lanyard\Tests\Fixtures;

use Illuminate\Http\Request;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Contracts\Assurance;
use Lanyard\Exceptions\CannotStepUp;
use Lanyard\Testing\FakeHost;
use Symfony\Component\HttpFoundation\Response;

/** The fake host's assurance for an account nothing can step up: a session that falls short stays short. */
final readonly class HostThatCannotStepUp implements Assurance
{
    public function __construct(private FakeHost $host) {}

    public function context(Request $request, AssuranceRequirement $requirement): AuthenticationContext
    {
        return $this->host->context($request, $requirement);
    }

    public function stepUp(Request $request, AssuranceRequirement $requirement): ?Response
    {
        if ($this->host->meets($request, $requirement)) {
            return null;
        }

        throw new CannotStepUp;
    }

    public function meets(Request $request, AssuranceRequirement $requirement): bool
    {
        return $this->host->meets($request, $requirement);
    }

    public function levels(): array
    {
        return $this->host->levels();
    }
}
