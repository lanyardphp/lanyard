<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\RotationTooSoon;
use Lanyard\Signing\SigningKeys;

/** @internal */
#[Signature('lanyard:keys:rotate {--if-missing : Only make the first keys, when there are none yet: with keys, change nothing} {--unless-too-soon : Leave the keys as they are while the next key is younger than the JWKS may be cached (an hour), as the schedule does}')]
#[Description('Rotate the signing keys: next becomes current, current is retired, a new next is made (the first run makes current and next)')]
final class RotateKeysCommand extends Command
{
    public function handle(SigningKeys $keys): int
    {
        if ($this->option('if-missing') && SigningKey::query()->exists()) {
            $this->components->info('Signing keys exist already, so nothing was rotated.');

            return self::SUCCESS;
        }

        try {
            if ($this->option('unless-too-soon')) {
                $keys->rotateUnlessTooSoon();
            } else {
                $keys->rotate();
            }
        } catch (RotationTooSoon $tooSoon) {
            $this->components->warn($tooSoon->getMessage());

            return self::SUCCESS;
        }

        $this->components->info('Signing keys rotated. The JWKS now publishes:');
        $this->table(['kid', 'state', 'retired at'], $keys->published()->map(fn (SigningKey $key) => [
            $key->kid,
            $key->state->value,
            $key->retired_at?->toIso8601String(),
        ]));

        return self::SUCCESS;
    }
}
