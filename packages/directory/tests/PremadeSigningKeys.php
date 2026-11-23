<?php

namespace Lanyard\Directory\Tests;

use Lanyard\Models\SigningKey;
use Lanyard\Security\Secrets;
use Lanyard\Signing\SigningKeyState;

/**
 * A current and a next signing key, as the first rotation leaves them, for
 * tests that need keys but aren't about making them: a 2048-bit RSA key takes
 * tens of milliseconds to make, and a rotation makes two. Each key is made
 * once per test process and saved again in every test's database, encrypted
 * with that test's OIDC secret. Lanyard's own suite proves rotation.
 */
final class PremadeSigningKeys
{
    /** @var array<value-of<SigningKeyState>, array{kid: string, public_key: string, private_key: string}> private keys in PEM, unencrypted */
    private static array $keys = [];

    public static function install(): void
    {
        foreach ([SigningKeyState::Current, SigningKeyState::Next] as $state) {
            $key = self::$keys[$state->value] ??= self::make();

            (new SigningKey)->forceFill([
                'kid' => $key['kid'],
                'state' => $state,
                'public_key' => $key['public_key'],
                'private_key' => app(Secrets::class)->encrypt(Secrets::SIGNING_KEYS, $key['private_key']),
            ])->save();
        }
    }

    /** @return array{kid: string, public_key: string, private_key: string} */
    private static function make(): array
    {
        $key = SigningKey::generate(app(Secrets::class));

        return ['kid' => $key->kid, 'public_key' => $key->public_key, 'private_key' => $key->privateKey(app(Secrets::class))];
    }
}
