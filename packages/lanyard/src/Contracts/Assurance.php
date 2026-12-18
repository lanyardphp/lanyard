<?php

namespace Lanyard\Contracts;

use Illuminate\Http\Request;
use Lanyard\Assurance\AssuranceRequirement;
use Lanyard\Assurance\AuthenticationContext;
use Lanyard\Exceptions\CannotStepUp;
use Symfony\Component\HttpFoundation\Response;

/** How strongly the host verified the person, and how it asks for more. */
interface Assurance
{
    /** How this browser's session was verified, for the requirement it met (a host may count only what was proved since its moment): the ID token's acr, amr and auth_time, the oldest verification among the methods amr lists. */
    public function context(Request $request, AssuranceRequirement $requirement): AuthenticationContext;

    /**
     * The host's challenge (or enrollment) page when the session falls short of the requirement, or null when it meets it.
     *
     * @throws CannotStepUp when no step-up can meet it here (nothing the account has can confirm it, or the host won't let it): Lanyard sends the client access_denied
     */
    public function stepUp(Request $request, AssuranceRequirement $requirement): ?Response;

    /** Whether the session meets the requirement, asked without readying a page or changing the session: a silent request (prompt=none) never shows one. */
    public function meets(Request $request, AssuranceRequirement $requirement): bool;

    /** @return non-empty-list<non-empty-string> the acr values this host can establish, weakest first */
    public function levels(): array;
}
