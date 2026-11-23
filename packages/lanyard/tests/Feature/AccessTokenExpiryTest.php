<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Models\AccessToken;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

/**
 * An access token expires on Laravel's clock, which BearerToken checks it
 * by, as ID and logout tokens are dated (TokenTimesTest): a host that fakes
 * the time (travel() in its tests, the starter's test clock) gets tokens
 * that agree with it, though league's own clock, the system's, never moves.
 */
final class AccessTokenExpiryTest extends TestCase
{
    use SignsIn;

    public function test_an_access_token_issued_after_the_clock_moved_expires_an_hour_later_on_laravels_clock(): void
    {
        $client = $this->registerApp('app');
        $this->travel(2)->hours();
        $this->host()->signIn(User::fixture('Ada'));
        $token = $this->signInTo($client)['access_token'];

        $this->assertSame(now()->addHour()->getTimestamp(), AccessToken::query()->sole()->expires_at->getTimestamp());
        $this->withToken($token)->getJson(route('lanyard.userinfo'))->assertOk();

        $this->travel(3599)->seconds();
        $this->withToken($token)->getJson(route('lanyard.userinfo'))->assertOk();

        $this->travel(1)->second();
        $this->withToken($token)->getJson(route('lanyard.userinfo'))->assertUnauthorized();
    }
}
