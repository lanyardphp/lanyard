<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\RefreshToken;
use Lanyard\Tests\TestCase;

final class PurgeTest extends TestCase
{
    public function test_it_deletes_only_codes_and_tokens_that_expired_more_than_the_given_hours_ago(): void
    {
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'app', redirectUris: ['https://app.example/callback']));

        foreach (['long-gone' => now()->subHours(25), 'just-expired' => now()->subHours(23), 'revoked-live' => now()->addHour()] as $id => $expiresAt) {
            $id = str_pad($id, 80, '0');
            (new AuthCode)->forceFill(['id' => $id, 'user_id' => '1', 'client_id' => $client->id, 'scopes' => [], 'revoked' => true, 'expires_at' => $expiresAt])->save();
            (new AccessToken)->forceFill(['id' => $id, 'user_id' => '1', 'client_id' => $client->id, 'scopes' => [], 'revoked' => true, 'expires_at' => $expiresAt])->save();
            (new RefreshToken)->forceFill(['id' => $id, 'access_token_id' => $id, 'revoked' => true, 'expires_at' => $expiresAt])->save();
        }

        $this->assertSame(0, Artisan::call('lanyard:purge', ['--expired' => true, '--hours' => 24]));

        foreach ([AuthCode::class, AccessToken::class, RefreshToken::class] as $model) {
            $this->assertEqualsCanonicalizing(
                [str_pad('just-expired', 80, '0'), str_pad('revoked-live', 80, '0')],
                $model::query()->pluck('id')->all(),
                "{$model}: a revoked code or token is still read until it expires, and an expired one is kept for the hours given.",
            );
        }
    }

    public function test_without_expired_it_refuses_and_says_why(): void
    {
        $this->assertSame(1, Artisan::call('lanyard:purge'));
        $this->assertStringContainsString('Only expired codes and tokens are purged: run it with --expired.', Artisan::output());
    }
}
