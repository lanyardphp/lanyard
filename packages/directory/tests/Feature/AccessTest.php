<?php

namespace Lanyard\Directory\Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Lanyard\Directory\Tests\Fixtures\User;
use Lanyard\Directory\Tests\TestCase;
use Lanyard\Directory\Tests\UsesTheDirectory;

/**
 * Who may call the directory: a client with a token of its own and the
 * scope, refused as RFC 6750 says by Lanyard's own bearer middleware, and
 * only so often a minute.
 */
final class AccessTest extends TestCase
{
    use UsesTheDirectory;

    private const string INVALID_TOKEN = 'Bearer error="invalid_token", error_description="The access token is invalid, expired or revoked, or not meant for this resource."';

    public function test_without_a_token_there_is_no_directory(): void
    {
        $this->asGuest()->getJson(route('lanyard.directory.users', ['sub' => ['x']]))
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="https://idp.example"');

        $this->asGuest()->withToken('not-a-token')->postJson(route('lanyard.directory.invites'))
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', self::INVALID_TOKEN);
    }

    public function test_its_answers_are_never_sniffed(): void
    {
        $token = $this->clientToken($this->registerApp('shop'));

        $this->withToken($token)->getJson(route('lanyard.directory.users', ['sub' => ['x']]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->asGuest()->postJson(route('lanyard.directory.invites'))->assertUnauthorized()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_persons_access_token_cant_call_the_directory(): void
    {
        $userToken = $this->signInTo($this->registerApp('shop'), User::fixture('Ada', 'ada@example.test'), scope: 'openid directory.read');

        $this->asGuest()->withToken($userToken)->getJson(route('lanyard.directory.users', ['sub' => ['x']]))
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', self::INVALID_TOKEN);
    }

    /**
     * A token bound to a resource is good only there: the token endpoint never
     * binds a client's own token, so the binding is written here.
     */
    public function test_a_token_bound_to_a_resource_cant_call_the_directory(): void
    {
        $shop = $this->registerApp('shop');
        $token = $this->clientToken($shop);
        $this->withToken($token)->getJson(route('lanyard.directory.users', ['sub' => ['x']]))->assertOk();

        DB::table('lanyard_access_tokens')->update(['resource' => 'https://shop.example/mcp']);

        $this->asGuest()->withToken($token)->getJson(route('lanyard.directory.users', ['sub' => ['x']]))
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', self::INVALID_TOKEN);
    }

    public function test_each_call_needs_its_own_scope(): void
    {
        $noDirectory = $this->registerApp('plain', withDirectory: false);

        $this->lookup($noDirectory, ['x'])
            ->assertForbidden()
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="directory.read"');
        $this->invite($noDirectory, 'ada@example.test', 'https://plain.example/invites/1')
            ->assertForbidden()
            ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="directory.invite"');
    }

    public function test_lookups_are_rate_limited_per_client_with_a_problem_document(): void
    {
        // Retry-After counts from the first lookup: a second ticking over between the lookups would make it 59.
        $this->freezeTime();
        config(['lanyard-directory.per_minute' => 2]);
        $shop = $this->registerApp('shop');

        $this->lookup($shop, ['x'])->assertOk();
        $this->lookup($shop, ['x'])->assertOk();
        $this->lookup($shop, ['x'])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '60')
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertExactJson([
                'type' => 'about:blank',
                'title' => 'Too Many Requests',
                'status' => 429,
                'detail' => 'This client made too many directory requests. Try again in 60 seconds.',
            ]);

        $this->lookup($this->registerApp('forum'), ['x'])->assertOk();
    }

    /** Under Octane each request runs in a copy of the app, with a config of its own. */
    public function test_a_limiter_made_in_a_copy_of_the_app_reads_the_copys_config(): void
    {
        $copy = clone $this->app;
        $copy->forgetInstance(RateLimiter::class);
        $copy->instance('config', clone $this->app['config']);
        $copy['config']->set('lanyard-directory.per_minute', 7);

        $limit = $copy->make(RateLimiter::class)->limiter('lanyard-directory')(Request::create('/'));

        $this->assertSame(7, $limit->maxAttempts);
    }

    public function test_invites_have_a_limit_a_minute_of_their_own(): void
    {
        config(['lanyard-directory.invites_per_minute' => 2]);
        $shop = $this->registerApp('shop');

        $this->invite($shop, 'ada@example.test', 'https://shop.example/invites/1')->assertStatus(202);
        $this->invite($shop, 'bob@example.test', 'https://shop.example/invites/2')->assertStatus(202);
        $this->invite($shop, 'eve@example.test', 'https://shop.example/invites/3')->assertTooManyRequests();
        $this->lookup($shop, ['x'])->assertOk();
    }
}
