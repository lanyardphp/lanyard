<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Lanyard\Sessions\IdpSessions;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * An adapter that keeps only the hash of each handle (lanyard/laravel) ends
 * IdP sessions by that hash: the same SHA-256 the IdP session is stored
 * under, so the sessions it names end as ended() would end them, and no other.
 */
final class EndedByHashTest extends TestCase
{
    use SignsIn;

    public function test_the_sessions_whose_handle_hashes_are_given_end_and_no_others(): void
    {
        Http::fake(['*' => Http::response(status: 204)]);
        $client = $this->registerApp('app');

        $this->host()->signIn(User::fixture('Ada'));
        $ended = $this->signInTo($client);
        $handle = (string) session('fake_host.handle');

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->host()->signIn(User::fixture('Grace'));
        $live = $this->signInTo($client);

        $this->assertDatabaseHas('lanyard_sessions', ['handle_hash' => IdpSessions::hashOf($handle), 'ended_at' => null]);

        app(IdpSessions::class)->endedByHash([IdpSessions::hashOf($handle)]);

        $this->withToken($ended['access_token'])->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->withToken($live['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        $this->assertSame([$ended['sid']], $this->logoutTokenSids($client));
    }
}
