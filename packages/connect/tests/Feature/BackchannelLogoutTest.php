<?php

namespace Lanyard\Connect\Tests\Feature;

use Closure;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use SessionHandlerInterface;
use stdClass;

class BackchannelLogoutTest extends TestCase
{
    private bool $sessionsTableFails = false;

    #[Test]
    #[DataProvider('sessionStores')]
    public function it_ends_every_local_session_of_the_provider_session_in_any_session_store(string $store): void
    {
        config(['lanyard-connect.session_store' => $store, 'session.files' => sys_get_temp_dir()]);
        $idp = new FakeIdp;
        $this->localSession('s1', 'idp-session-1');
        $this->localSession('s2', 'idp-session-1');
        $this->localSession('s3', 'idp-session-2');

        $this->postLogoutToken($idp->logoutToken())->assertOk()->assertExactJson([])->assertHeader('Cache-Control', 'no-store, private');

        $this->assertSame(['', '', 'payload of s3'], [$this->store()->read('s1'), $this->store()->read('s2'), $this->store()->read('s3')]);
        $this->assertSame(['s3'], DB::table('sso_sessions')->pluck('session_id')->all());
    }

    /** @return array<string, array{string}> */
    public static function sessionStores(): array
    {
        return ['database' => ['database'], 'file' => ['file'], 'cache' => ['array']];
    }

    #[Test]
    public function the_route_is_in_no_middleware_group_so_it_gets_no_session_and_no_csrf_check(): void
    {
        $router = app('router');

        $this->assertSame([], $router->gatherRouteMiddleware($router->getRoutes()->getByName('oidc.backchannel-logout')));
    }

    #[Test]
    public function without_a_sid_it_ends_every_session_of_the_person(): void
    {
        $idp = new FakeIdp;
        $this->localSession('s1', 'idp-session-1');
        $this->localSession('s2', null);
        $this->localSession('someone-else', 'idp-session-3', sub: 'pairwise-sub-2');

        $this->postLogoutToken($idp->logoutToken(['sid' => null]))->assertOk();

        $this->assertSame(['someone-else'], DB::table('sso_sessions')->pluck('session_id')->all());
        $this->assertSame(['someone-else'], DB::table('sessions')->pluck('id')->all());
    }

    #[Test]
    #[DefineEnvironment('withTwoProviders')]
    public function it_only_ends_sessions_of_the_provider_that_signed_the_token(): void
    {
        $idp = new FakeIdp;
        $other = new FakeIdp('other', 'https://other.example');
        $this->localSession('from-idp', 'same-sid');
        $this->localSession('from-other', 'same-sid', provider: 'other');

        $this->postLogoutToken($other->logoutToken(['sid' => 'same-sid']), 'other')->assertOk();
        $this->postLogoutToken($other->logoutToken(['sid' => null]))->assertStatus(400);

        $this->assertSame(['from-idp'], DB::table('sso_sessions')->pluck('session_id')->all());

        $this->postLogoutToken($idp->logoutToken(['sid' => null]))->assertOk();

        $this->assertSame(0, DB::table('sso_sessions')->count());
        $this->post('/api/oidc/backchannel-logout/unknown', ['logout_token' => $idp->logoutToken()])->assertNotFound();
    }

    #[Test]
    public function it_leaves_a_session_that_began_after_the_logout_token_was_issued(): void
    {
        $idp = new FakeIdp;
        $this->localSession('older', 'idp-session-1', createdAt: time() - 100);
        $this->localSession('newer', 'idp-session-1', createdAt: time());

        $this->postLogoutToken($idp->logoutToken(['iat' => time() - 60]))->assertOk();

        $this->assertSame(['newer'], DB::table('sso_sessions')->pluck('session_id')->all());
    }

    #[Test]
    public function it_answers_200_to_a_logout_it_already_carried_out_sent_again_as_another_token(): void
    {
        $idp = new FakeIdp;
        $this->postLogoutToken($idp->logoutToken(['jti' => 'delivery-1', 'iat' => time() - 5]))->assertOk();
        $this->localSession('signed-in-again', 'idp-session-1');

        $this->postLogoutToken($idp->logoutToken(['jti' => 'delivery-1']))->assertOk();

        $this->assertSame(['signed-in-again'], DB::table('sso_sessions')->pluck('session_id')->all());
    }

    #[Test]
    public function it_refuses_the_same_logout_token_a_second_time(): void
    {
        $idp = new FakeIdp;
        $token = $idp->logoutToken();

        $this->postLogoutToken($token)->assertOk();

        $this->postLogoutToken($token)->assertStatus(400)->assertExactJson(['error' => 'invalid_request', 'error_description' => 'This logout token was used before.']);
    }

    #[Test]
    public function it_carries_out_a_logout_token_sent_again_after_it_failed_here(): void
    {
        $idp = new FakeIdp;
        $this->localSession('s1', 'idp-session-1');
        $token = $idp->logoutToken();
        $this->sessionsTableFails = true;
        DB::beforeExecuting(function (string $query) {
            if ($this->sessionsTableFails && preg_match('/^delete from [`"]sessions[`"]/', $query)) {
                throw new RuntimeException('The sessions table is unavailable.');
            }
        });

        $this->postLogoutToken($token)->assertServerError();
        $this->sessionsTableFails = false;

        $this->postLogoutToken($token)->assertOk();
        $this->assertSame(0, DB::table('sessions')->count());
    }

    #[Test]
    public function the_standard_profile_takes_an_untyped_logout_token_and_the_lanyard_profile_refuses_it(): void
    {
        $idp = new FakeIdp(config: ['profile' => 'lanyard']);
        $this->localSession('s1', 'idp-session-1');
        $untyped = ['typ' => null];

        $this->postLogoutToken($idp->logoutToken(header: $untyped))->assertStatus(400)->assertJson(['error_description' => 'Not a logout token.']);
        $this->assertSame(1, DB::table('sso_sessions')->count());

        config(['lanyard-connect.providers.default.profile' => 'standard']);
        $this->postLogoutToken($idp->logoutToken(header: $untyped))->assertOk();
        $this->assertSame(0, DB::table('sso_sessions')->count());
    }

    #[Test]
    public function a_standard_provider_can_be_let_off_exp_and_a_lanyard_one_cannot(): void
    {
        $idp = new FakeIdp;
        $withoutExp = ['exp' => null];

        $this->postLogoutToken($idp->logoutToken($withoutExp))->assertStatus(400)->assertJson(['error_description' => 'No expiry.']);

        config(['lanyard-connect.providers.default.profile' => 'lanyard', 'lanyard-connect.providers.default.logout_token_exp' => false]);
        $this->postLogoutToken($idp->logoutToken($withoutExp))->assertStatus(400)->assertJson(['error_description' => 'No expiry.']);

        config(['lanyard-connect.providers.default.profile' => 'standard']);
        $this->postLogoutToken($idp->logoutToken($withoutExp))->assertOk();
    }

    /** @param  Closure(FakeIdp): string  $token */
    #[Test]
    #[DataProvider('invalidLogoutTokens')]
    public function it_refuses_a_logout_token(string $profile, Closure $token, string $reason): void
    {
        $idp = new FakeIdp(config: ['profile' => $profile]);
        $this->localSession('s1', 'idp-session-1');

        $this->postLogoutToken($token($idp))->assertStatus(400)->assertExactJson(['error' => 'invalid_request', 'error_description' => $reason]);

        $this->assertSame(1, DB::table('sso_sessions')->count());
    }

    /** @return iterable<string, array{string, Closure(FakeIdp): string, string}> */
    public static function invalidLogoutTokens(): iterable
    {
        foreach (['standard', 'lanyard'] as $profile) {
            yield "{$profile}: signed with HS256 under the public key" => [$profile, fn (FakeIdp $idp) => $idp->forged('HS256', $idp->logoutToken()), 'Only RS256 tokens are accepted.'];
            yield "{$profile}: unsigned (alg none)" => [$profile, fn (FakeIdp $idp) => $idp->forged('none', $idp->logoutToken()), 'Only RS256 tokens are accepted.'];
            yield "{$profile}: typed as something else" => [$profile, fn (FakeIdp $idp) => $idp->logoutToken(header: ['typ' => 'JWT']), 'Not a logout token.'];
            yield "{$profile}: without iat" => [$profile, fn (FakeIdp $idp) => $idp->logoutToken(['iat' => null]), 'No issue time (iat).'];
        }

        yield 'with a nonce' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['nonce' => 'n']), 'A logout token must not have a nonce.'];
        yield 'without the logout event' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['events' => ['other' => new stdClass]]), 'No back-channel logout event.'];
        yield 'without sid or sub' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['sid' => null, 'sub' => null]), 'Neither sid nor sub.'];
        yield 'with a malformed sid' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['sid' => '']), 'Malformed session ID.'];
        yield 'without jti' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['jti' => null]), 'No jti.'];
        yield 'for another client' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['aud' => 'client-b']), 'Issued for another client.'];
        yield 'from another issuer' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['iss' => 'https://evil.example']), 'Issued by someone else.'];
        yield 'that expired' => ['standard', fn (FakeIdp $idp) => $idp->logoutToken(['exp' => time() - 120]), 'Signature or time check failed: Expired token'];
        yield 'that is an ID token' => ['standard', fn (FakeIdp $idp) => $idp->idToken(), 'Not a logout token.'];
        yield 'that is an untyped ID token' => ['standard', fn (FakeIdp $idp) => $idp->idToken(header: ['typ' => null]), 'No back-channel logout event.'];
        yield 'that is missing' => ['standard', fn () => '', 'Malformed token.'];
    }

    #[Test]
    public function it_refuses_a_logout_token_that_isnt_text(): void
    {
        new FakeIdp;

        $this->post('/api/oidc/backchannel-logout', ['logout_token' => ['x']])
            ->assertStatus(400)->assertExactJson(['error' => 'invalid_request', 'error_description' => 'Malformed token.']);
    }

    private function localSession(string $id, ?string $sid, string $sub = 'pairwise-sub-1', string $provider = 'default', ?int $createdAt = null): void
    {
        $store = $this->store();

        // The database handler takes every write after its first for an update of that one session.
        if ($store instanceof DatabaseSessionHandler) {
            $store->setExists(false);
        }

        $store->write($id, "payload of {$id}");

        DB::table('sso_sessions')->insert([
            'provider' => $provider,
            'sub' => $sub,
            'sid' => $sid,
            'session_id' => $id,
            'created_at' => now()->setTimestamp($createdAt ?? time()),
        ]);
    }

    private function store(): SessionHandlerInterface
    {
        return app('session')->driver(config('lanyard-connect.session_store'))->getHandler();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-connect.session_store', 'database');
    }
}
