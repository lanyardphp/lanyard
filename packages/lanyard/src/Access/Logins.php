<?php

namespace Lanyard\Access;

use Illuminate\Validation\ValidationException;
use Lanyard\Contracts\People;

/**
 * The people the governance API is given, named by what they sign in with (People::findByLogin()).
 *
 * @internal
 */
final readonly class Logins
{
    public function __construct(private People $people) {}

    /**
     * @param  string  $argument  what the caller calls it, named in the refusal
     *
     * @throws ValidationException when nobody signs in with it
     */
    public function userIdOf(string $login, string $argument = 'person'): string
    {
        $person = $this->people->findByLogin($login)
            ?? throw ValidationException::withMessages([$argument => "Nobody signs in as \"{$login}\" ({$argument})."]);

        return (string) $person->getAuthIdentifier();
    }
}
