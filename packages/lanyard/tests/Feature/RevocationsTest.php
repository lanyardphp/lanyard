<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Lanyard\Clients\Clients;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\SecurityEvents\SecurityEvents;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * A refresh token goes with what its access token goes with (Revocations):
 * its IdP session, its person at its client, its code redeemed again.
 */
final class RevocationsTest extends TestCase
{
    use SignsIn;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
        $this->host()->signIn(User::fixture('Ada'));
    }

    public function test_an_ended_session_takes_its_refresh_tokens(): void
    {
        $this->signInTo($this->registerRefreshingApp('app'));

        $this->host()->endTheHostsWay();

        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    public function test_signing_a_person_out_of_a_client_takes_their_refresh_tokens_there_and_nowhere_else(): void
    {
        $appA = $this->registerRefreshingApp('app-a');
        $appB = $this->registerRefreshingApp('app-b');
        $this->signInTo($appA);
        $this->signInTo($appB);
        [$atA, $atB] = [$this->refreshTokenAt($appA), $this->refreshTokenAt($appB)];

        app(SecurityEvents::class)->accessRemoved((string) User::query()->value('id'), $appA);

        $this->assertTrue($atA->refresh()->revoked);
        $this->assertFalse($atB->refresh()->revoked);
    }

    public function test_a_code_redeemed_again_takes_its_refresh_token(): void
    {
        $app = $this->registerRefreshingApp('app');
        $code = $this->codeFor($app);
        $this->redeem($app, $code)->assertOk();

        $this->redeem($app, $code)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);

        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    public function test_the_tokens_working_at_a_client_are_found_through_indexes(): void
    {
        // A removal reads who holds them while it holds the client locked
        // (Removals), and "apply now" once per client (RaisedMinimums): a
        // scan of every token each time holds the lock, or runs, for seconds.
        foreach (['lanyard_access_tokens', 'lanyard_refresh_tokens'] as $table) {
            $this->assertTrue(Schema::hasIndex($table, ['client_id']), "{$table}.client_id");
            $this->assertTrue(Schema::hasIndex($table, ['resource']), "{$table}.resource");
        }
    }

    private function refreshTokenAt(Client $client): RefreshToken
    {
        return RefreshToken::query()->whereIn('access_token_id', AccessToken::query()->where('client_id', $client->id)->select('id'))->sole();
    }

    private function registerRefreshingApp(string $name): Client
    {
        $client = $this->registerApp($name);
        app(Clients::class)->setRefreshTokens($client, true);

        return $client;
    }
}
