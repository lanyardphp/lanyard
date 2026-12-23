<?php

namespace Lanyard\Assurance;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Lanyard\Contracts\Assurance;

/**
 * A minimum level (a client's, a group's) has to be one the host declares
 * (Assurance::levels()): a floor it can't reach would be refused at every
 * sign in, never lowered. The host's levels are read only when there is a
 * level to check.
 *
 * @internal
 */
final readonly class DeclaredLevel implements ValidationRule
{
    public function __construct(private Assurance $assurance) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $levels = $this->assurance->levels();

        if (in_array($value, $levels, true)) {
            return;
        }

        $given = is_string($value) ? $value : get_debug_type($value);
        $fail("A minimum level ({$attribute}) is one of the levels this provider declares (".implode(', ', $levels)."), not \"{$given}\".");
    }
}
