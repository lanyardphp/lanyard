<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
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

    /**
     * A body that isn't a form is refused (RequireFormBody) before the
     * limits read it: with the client's budget and the address's failures
     * used up, a JSON body still gets 400 invalid_request, not 429, at the
     * token and revocation endpoints, and the refusal counts against
     * neither.
     */
    public function test_a_body_that_isnt_a_form_is_refused_before_the_limits_are_checked(): void
    {
        config(['lanyard.rate_limits.token_per_minute' => 1, 'lanyard.rate_limits.failed_authentication_per_minute' => 1]);
        $app = $this->registerApp('app', clientCredentials: true);
        $right = ['grant_type' => 'client_credentials', 'client_id' => $app->id, 'client_secret' => $this->secretOf('app')];
        $wrong = [...$right, 'client_id' => 'nobody'];
        $json = fn (string $route, array $body) => $this->call('POST', route($route), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));

        $this->post(route('lanyard.token'), $right)->assertOk();
        $this->post(route('lanyard.token'), $right)->assertTooManyRequests();
        $this->post(route('lanyard.token'), $wrong)->assertUnauthorized();
        $this->post(route('lanyard.token'), $wrong)->assertTooManyRequests();

        foreach (['lanyard.token', 'lanyard.revoke'] as $route) {
            foreach ([$right, $wrong] as $body) {
                $json($route, [...$body, 'token' => 'a-token'])->assertStatus(400)->assertJson(['error' => 'invalid_request'])->assertHeaderMissing('Retry-After')->assertHeader('Cache-Control', 'no-store, private');
            }
        }

        $this->travel(61)->seconds();
        $this->post(route('lanyard.token'), $right)->assertOk();
        $this->post(route('lanyard.token'), $wrong)->assertUnauthorized();
    }

    /**
     * A form is a form in any case and with any parameters, multipart too;
     * a body without a type, or with one Laravel's isJson() reads as JSON
     * (a parameter containing /json), isn't.
     */
    public function test_the_token_endpoint_tells_a_form_by_its_type_as_php_parses_it_and_refuses_what_laravel_reads_as_json(): void
    {
        $app = $this->registerApp('app', clientCredentials: true);
        $body = ['grant_type' => 'client_credentials', 'client_id' => $app->id, 'client_secret' => $this->secretOf('app')];
        $send = fn (string $type) => $this->call('POST', route('lanyard.token'), $body, server: ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json']);

        foreach (['application/x-www-form-urlencoded; charset=UTF-8', 'Application/X-WWW-Form-Urlencoded', 'multipart/form-data; boundary=a-boundary'] as $type) {
            $send($type)->assertOk()->assertJsonStructure(['access_token']);
        }

        foreach (['', 'text/plain', 'application/x-www-form-urlencoded; x=/json'] as $type) {
            $send($type)->assertStatus(400)->assertJson(['error' => 'invalid_request'])->assertJsonMissingPath('access_token');
        }
    }

    /**
     * Revocation and introspection read the client's credentials from a
     * form only: under a JSON type Laravel's request bag is the JSON.
     * Introspection doesn't count the refusal as a failed authentication.
     */
    public function test_revocation_and_introspection_refuse_a_body_that_isnt_a_form(): void
    {
        config(['lanyard.rate_limits.failed_authentication_per_minute' => 1]);
        $app = $this->registerApp('app', clientCredentials: true);
        $credentials = ['client_id' => $app->id, 'client_secret' => $this->secretOf('app')];
        $json = fn (string $route) => $this->call('POST', route($route), server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode(['token' => 'a-token', ...$credentials], JSON_THROW_ON_ERROR));

        $json('lanyard.revoke')->assertStatus(400)->assertJson(['error' => 'invalid_request'])->assertHeader('Cache-Control', 'no-store, private');
        $json('lanyard.introspect')->assertStatus(400)->assertJson(['error' => 'invalid_request'])->assertHeader('Cache-Control', 'no-store, private');
        $json('lanyard.introspect')->assertStatus(400)->assertJson(['error' => 'invalid_request']);
        $this->post(route('lanyard.introspect'), ['token' => 'a-token', ...$credentials, 'client_secret' => 'wrong'])->assertUnauthorized();
        $this->travel(61)->seconds();

        $this->post(route('lanyard.revoke'), ['token' => 'a-token', ...$credentials])->assertOk();
        $this->post(route('lanyard.introspect'), ['token' => 'a-token', ...$credentials])->assertOk()->assertJson(['active' => false]);
    }

    /**
     * The client the limits name is the one league reads: client_id
     * trimmed, and an empty one taken as absent (then HTTP Basic), even on
     * a host without TrimStrings and ConvertEmptyStringsToNull.
     */
    public function test_a_padded_or_empty_client_id_is_held_to_the_clients_limit_without_the_hosts_input_middleware(): void
    {
        $this->withoutMiddleware([TrimStrings::class, ConvertEmptyStringsToNull::class]);
        config(['lanyard.rate_limits.token_per_minute' => 2]);
        $id = $this->registerApp('app', clientCredentials: true)->id;
        $body = ['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => $this->secretOf('app')];

        $this->post(route('lanyard.token'), $body)->assertOk();
        $this->post(route('lanyard.token'), $body)->assertOk();

        $this->post(route('lanyard.token'), [...$body, 'client_id' => " {$id} "])->assertTooManyRequests();
        $this->post(route('lanyard.token'), ['grant_type' => 'client_credentials', 'client_id' => ''], ['Authorization' => 'Basic '.base64_encode("{$id}:".$this->secretOf('app'))])->assertTooManyRequests();
    }

    /** Revocation and introspection authenticate the client the limits name: client_id trimmed, an empty one absent. */
    public function test_revocation_and_introspection_read_a_padded_or_empty_client_id_as_the_limits_do(): void
    {
        $this->withoutMiddleware([TrimStrings::class, ConvertEmptyStringsToNull::class]);
        $id = $this->registerApp('app', clientCredentials: true)->id;
        $padded = ['token' => 'a-token', 'client_id' => " {$id} ", 'client_secret' => $this->secretOf('app')];
        $basic = ['Authorization' => 'Basic '.base64_encode("{$id}:".$this->secretOf('app'))];

        $this->post(route('lanyard.revoke'), $padded)->assertOk();
        $this->post(route('lanyard.introspect'), $padded)->assertOk()->assertJson(['active' => false]);
        $this->post(route('lanyard.revoke'), ['token' => 'a-token', 'client_id' => ''], $basic)->assertOk();
        $this->post(route('lanyard.introspect'), ['token' => 'a-token', 'client_id' => " {$id}"], $basic)->assertOk();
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
