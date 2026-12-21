<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Lanyard\Connect\OidcClient;
use Tests\FakeIdp;

beforeEach(function () {
    $this->idp = new FakeIdp;
    $this->user = User::factory()->create(['sub' => 'pairwise-sub-1']);

    foreach (['s1' => 'idp-session-1', 's2' => 'idp-session-1', 's3' => 'idp-session-2'] as $session => $sid) {
        DB::table('sessions')->insert(['id' => $session, 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        DB::table('sso_sessions')->insert(['sid' => $sid, 'session_id' => $session, 'created_at' => gmdate('Y-m-d H:i:s')]);
    }
});

function postLogoutToken($test, string $token)
{
    return $test->post('/api/oidc/backchannel-logout', ['logout_token' => $token]);
}

it('ends every local session of the IdP session', function () {
    postLogoutToken($this, $this->idp->logoutToken())->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['s3'])
        ->and(DB::table('sso_sessions')->pluck('session_id')->all())->toBe(['s3']);
});

it('ends every session of the user when only sub is given', function () {
    postLogoutToken($this, $this->idp->logoutToken(['sid' => null]))->assertOk();

    expect(DB::table('sessions')->count())->toBe(0);
});

it('refuses a logout token used before', function () {
    $token = $this->idp->logoutToken(['sid' => 'idp-session-2']);

    postLogoutToken($this, $token)->assertOk();
    postLogoutToken($this, $token)->assertStatus(400)->assertJson(['error' => 'invalid_request']);
});

it('answers 200 when the IdP sends a logout it already carried out again, and does not carry it out twice', function () {
    // The IdP signs a new token for every attempt, with the delivery's jti,
    // so a delivery whose answer got lost comes again as another token.
    postLogoutToken($this, $this->idp->logoutToken(['jti' => 'delivery-1', 'iat' => time() - 5]))->assertOk();
    DB::table('sessions')->insert(['id' => 's4', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
    DB::table('sso_sessions')->insert(['sid' => 'idp-session-1', 'session_id' => 's4', 'created_at' => gmdate('Y-m-d H:i:s')]);

    postLogoutToken($this, $this->idp->logoutToken(['jti' => 'delivery-1']))->assertOk();

    expect(DB::table('sessions')->orderBy('id')->pluck('id')->all())->toBe(['s3', 's4']);
});

it('carries out a logout token sent again after it failed here', function () {
    // The IdP sends a token again with the same jti after a 5xx. The failure
    // is thrown before the query reaches the database: a failed statement
    // aborts RefreshDatabase's transaction on PostgreSQL, and renaming a
    // table commits it on MySQL.
    $token = $this->idp->logoutToken();
    $deletingSessionsFails = true;
    DB::beforeExecuting(function (string $query) use (&$deletingSessionsFails) {
        if ($deletingSessionsFails && preg_match('/^delete from [`"]sessions[`"]/', $query)) {
            throw new RuntimeException('The sessions table is unavailable.');
        }
    });
    postLogoutToken($this, $token)->assertServerError();
    $deletingSessionsFails = false;

    postLogoutToken($this, $token)->assertOk();

    expect(DB::table('sessions')->pluck('id')->all())->toBe(['s3']);
});

it('carries out every logout token of a burst from the IdP', function () {
    // Signing everyone out, or a sweep ending many sessions at once, sends
    // them all from the IdP's one address; one held back would never come again.
    foreach (range(1, 100) as $i) {
        DB::table('sessions')->insert(['id' => "burst-{$i}", 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => time()]);
        DB::table('sso_sessions')->insert(['sid' => "burst-sid-{$i}", 'session_id' => "burst-{$i}", 'created_at' => gmdate('Y-m-d H:i:s')]);

        postLogoutToken($this, $this->idp->logoutToken(['sid' => "burst-sid-{$i}", 'jti' => "burst-jti-{$i}"]))->assertOk();
    }

    expect(DB::table('sessions')->where('id', 'like', 'burst-%')->count())->toBe(0);
});

it('refuses a logout token', function (Closure $token) {
    postLogoutToken($this, $token($this->idp))->assertStatus(400);

    expect(DB::table('sessions')->count())->toBe(3);
})->with([
    'with a nonce' => [fn (FakeIdp $idp) => $idp->logoutToken(['nonce' => 'n'])],
    'without the logout event' => [fn (FakeIdp $idp) => $idp->logoutToken(['events' => ['other' => new stdClass]])],
    'without sid or sub' => [fn (FakeIdp $idp) => $idp->logoutToken(['sid' => null, 'sub' => null])],
    'without jti' => [fn (FakeIdp $idp) => $idp->logoutToken(['jti' => null])],
    'for another client' => [fn (FakeIdp $idp) => $idp->logoutToken(['aud' => 'client-b'])],
    'from another issuer' => [fn (FakeIdp $idp) => $idp->logoutToken(['iss' => 'https://evil.example'])],
    'that expired' => [fn (FakeIdp $idp) => $idp->logoutToken(['exp' => time() - 120])],
    'with a bad signature' => [fn (FakeIdp $idp) => $idp->sign(['iss' => FakeIdp::ISSUER, 'aud' => FakeIdp::CLIENT_ID, 'iat' => time(), 'exp' => time() + 60, 'jti' => 'j', 'sid' => 'idp-session-1', 'events' => [OidcClient::BACKCHANNEL_LOGOUT_EVENT => new stdClass]], FakeIdp::keyPair(FakeIdp::KID)[0], ['typ' => 'logout+jwt'])],
    'that is an ID token' => [fn (FakeIdp $idp) => $idp->idToken()],
    'that is missing' => [fn () => ''],
]);

it('signs out a browser whose IdP session was logged out', function () {
    $this->actingAs($this->user);
    DB::table('sso_sessions')->insert(['sid' => 'idp-session-9', 'session_id' => session()->getId(), 'created_at' => gmdate('Y-m-d H:i:s')]);
    session()->put('oidc.claims', ['auth_time' => time(), 'name' => 'Alice', 'sid' => 'idp-session-9']);
    $this->get('/')->assertOk()->assertSee('Alice');

    postLogoutToken($this, $this->idp->logoutToken(['sid' => 'idp-session-9']))->assertOk();

    $this->get('/');
    $this->assertGuest();
});
