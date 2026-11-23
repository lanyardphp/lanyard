<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Keyring\Models\Authenticator;
use RuntimeException;

/**
 * The OpenID conformance suite's accounts (conformance/accounts.json), seeded
 * by conformance/setup.sh: conformance/bridge.ts signs each new IdP session
 * in as the next one, so no sign-in waits for another's TOTP window. Like
 * the demo's, their passwords and TOTP secrets are published.
 */
class ConformanceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(DatabaseSeeder::ENVIRONMENTS)) {
            throw new RuntimeException('The conformance accounts have published passwords and TOTP secrets, so they\'re only seeded with APP_ENV='.implode(', ', DatabaseSeeder::ENVIRONMENTS).'.');
        }

        /** @var list<array{email: string, totpSecret: string}> $accounts */
        $accounts = json_decode(File::get(base_path('conformance/accounts.json')), true, flags: JSON_THROW_ON_ERROR);

        foreach ($accounts as $number => ['email' => $email, 'totpSecret' => $secret]) {
            if (User::query()->where('email', $email)->exists()) {
                continue;
            }

            $user = User::factory()->create([
                'name' => 'Conformance User '.($number + 1),
                'email' => $email,
                'profile_claims' => DatabaseSeeder::PROFILE_CLAIMS,
            ]);

            Authenticator::factory()->totp($secret)->default()->for($user, 'authenticatable')->create();
        }
    }
}
