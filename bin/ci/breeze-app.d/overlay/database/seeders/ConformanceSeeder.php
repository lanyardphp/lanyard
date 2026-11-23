<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The OpenID conformance suite's accounts (conformance/accounts.json in the
 * IdP repo, copied here by bin/ci/breeze-app), seeded by conformance/setup.sh:
 * conformance/bridge.ts signs each new IdP session in as the next one,
 * through Breeze's sign-in form. Their password, "password", is published.
 */
class ConformanceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('The conformance accounts have a published password, so they\'re only seeded with APP_ENV=local or testing.');
        }

        /** @var list<array{email: string}> $accounts */
        $accounts = json_decode(File::get(database_path('seeders/conformance-accounts.json')), true, flags: JSON_THROW_ON_ERROR);

        foreach ($accounts as $number => ['email' => $email]) {
            if (User::query()->where('email', $email)->exists()) {
                continue;
            }

            User::factory()->create(['name' => 'Conformance User '.($number + 1), 'email' => $email]);
        }
    }
}
