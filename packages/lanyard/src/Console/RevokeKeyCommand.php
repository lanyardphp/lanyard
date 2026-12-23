<?php

namespace Lanyard\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Lanyard\Models\SigningKey;
use Lanyard\Signing\SigningKeys;

/** @internal */
#[Signature('lanyard:keys:revoke {kid : The kid of the signing key, as the JWKS publishes it}')]
#[Description('Revoke a signing key at once (its private key may have leaked): it leaves the JWKS and nothing signs with or accepts it again; a current key is replaced by the next one')]
final class RevokeKeyCommand extends Command
{
    public function handle(SigningKeys $keys): int
    {
        try {
            $keys->revoke($this->argument('kid'));
        } catch (InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('Signing key revoked. The JWKS now publishes:');
        $this->table(['kid', 'state', 'retired at'], $keys->published()->map(fn (SigningKey $key) => [
            $key->kid,
            $key->state->value,
            $key->retired_at?->toIso8601String(),
        ]));
        $this->components->warn('Relying parties keep a JWKS they cached until it expires (an hour by this IdP\'s Cache-Control): ask them to fetch it again.');

        return self::SUCCESS;
    }
}
