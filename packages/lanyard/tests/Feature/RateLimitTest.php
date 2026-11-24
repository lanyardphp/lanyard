<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\Event;
use Lanyard\Access\ClientAccess;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Events\TokenIssued;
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

    /**
     * League's PSR bridge decodes an application/x-json body, which
     * Laravel's request bag leaves empty, so the limits would count a
     * client other than the one league authenticates. Only a form is taken:
     * wrong secrets sent another way behind a public client's name are
     * refused before any secret is checked, the right one gets no token,
     * and a form is held to the limits as before.
     */
    public function test_a_token_request_whose_body_isnt_a_form_is_refused_so_the_limits_read_what_league_reads(): void
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 2]);
        Event::fake([TokenIssued::class]);
        $app = $this->registerApp('app', clientCredentials: true);
        $public = app(Clients::class)->register(app(ClientRegistrations::class)->make(name: 'spa', redirectUris: ['https://spa.example/callback'], access: ClientAccess::Everyone, public: true));
        $send = fn (string $type, array $body, array $server = []) => $this->call('POST', route('lanyard.token'), server: ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json', ...$server], content: json_encode($body, JSON_THROW_ON_ERROR));
        $wrong = ['grant_type' => 'client_credentials', 'client_id' => $app->id, 'client_secret' => 'wrong'];
        $behindPublic = ['PHP_AUTH_USER' => $public->id, 'PHP_AUTH_PW' => ''];

        foreach (range(1, 4) as $attempt) {
            $send('application/x-json', $wrong, $behindPublic)->assertStatus(400)->assertJson(['error' => 'invalid_request']);
        }
        foreach (['application/x-json', 'application/json'] as $type) {
            $send($type, [...$wrong, 'client_secret' => $this->secretOf('app')])->assertStatus(400)->assertJson(['error' => 'invalid_request'])->assertJsonMissingPath('access_token');
        }
        Event::assertNotDispatched(TokenIssued::class);

        config(['lanyard.rate_limits.token_per_minute' => 2]);
        $right = [...$wrong, 'client_secret' => $this->secretOf('app')];
        $this->post(route('lanyard.token').'?grant_type=authorization_code', $right)->assertOk();
        Event::assertDispatched(TokenIssued::class, fn (TokenIssued $event) => $event->grantType === 'client_credentials');
        $this->post(route('lanyard.token'), $right)->assertOk();
        $this->post(route('lanyard.token'), $right)->assertTooManyRequests();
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
