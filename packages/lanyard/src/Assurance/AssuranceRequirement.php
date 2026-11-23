<?php

namespace Lanyard\Assurance;

use InvalidArgumentException;

/** What a session has to meet: at least this acr, and a verification at or after $verifiedSince (a Unix time) when there is one. */
final readonly class AssuranceRequirement
{
    public function __construct(public string $acr, public ?int $verifiedSince) {}

    /**
     * This requirement, raised to the level when it asks for less: a
     * minimum is never lowered. A level the host doesn't declare can't be
     * compared, so it can't be a minimum either.
     *
     * @throws InvalidArgumentException when the host doesn't declare the level
     */
    public function atLeast(string $acr, AcrLevels $levels): self
    {
        if (! in_array($acr, $levels->all(), true)) {
            throw new InvalidArgumentException("\"{$acr}\" isn't a level the host declares, so it can't be a minimum.");
        }

        return $levels->meets($this->acr, $acr) ? $this : new self($acr, $this->verifiedSince);
    }
}
