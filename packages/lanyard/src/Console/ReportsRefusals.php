<?php

namespace Lanyard\Console;

use Illuminate\Validation\ValidationException;

/**
 * Why a command was refused, an error a line. The API names what it refused
 * in brackets, by its own word for it ("There is no group "qa" (groups)."),
 * and each command puts its own option or argument there ("(--access)"),
 * for every word it knows in the message ("A public client (--public) has no
 * secret (--secret)."). A message can quote what someone else chose (a
 * metadata document's client name), so it is printed as stored text.
 *
 * @internal
 */
trait ReportsRefusals
{
    use PrintsStoredText;

    /** @param  array<string, string>  $names  the API's word for each argument => the command's */
    private function refused(ValidationException $refusal, array $names = []): int
    {
        $brackets = array_combine(
            array_map(fn (string $word) => "({$word})", array_keys($names)),
            array_map(fn (string $option) => "({$option})", $names),
        );

        foreach ($refusal->errors() as $messages) {
            foreach ($messages as $message) {
                $this->components->error(self::printable(strtr($message, $brackets)));
            }
        }

        return self::FAILURE;
    }
}
