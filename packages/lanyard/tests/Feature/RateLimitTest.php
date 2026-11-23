<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;

final class RateLimitTest extends TestCase
{
    use SignsIn;

    public function test_failed_client_authentication_is_limited_per_address_and_never_holds_back_a_client_that_authenticates(): void
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 2]);
        $app = $this->registerApp('app', clientCredentials: true);
        $wrong = ['grant_type' => 'client_credentials', 'client_id' => $app->id, 'client_secret' => 'wrong'];

        $this->post(route('lanyard.token'), $wrong)->assertUnauthorized();
        $this->post(route('lanyard.token'), $wrong)->assertUnauthorized();
        $this->post(route('lanyard.token'), $wrong)->assertTooManyRequests()->assertHeader('Retry-After')->assertJson(['error' => 'invalid_request']);

        $this->post(route('lanyard.token'), [...$wrong, 'client_secret' => $this->secretOf('app'), 'scope' => 'profile'])->assertOk();
    }

    public function test_userinfo_is_limited_per_access_token(): void
    {
        config(['lanyard.rate_limits.userinfo_per_token_per_minute' => 2]);
        $this->host()->signIn(User::fixture());
        $app = $this->registerApp('app');
        $first = $this->signInTo($app)['access_token'];
        $second = $this->signInTo($app)['access_token'];

        $this->withToken($first)->getJson(route('lanyard.userinfo'))->assertOk();
        $this->withToken($first)->getJson(route('lanyard.userinfo'))->assertOk();
        $this->withToken($first)->getJson(route('lanyard.userinfo'))->assertTooManyRequests()->assertHeader('Retry-After');

        $this->withToken($second)->getJson(route('lanyard.userinfo'))->assertOk();
    }
}
