<?php

use App\Models\Team;
use App\Models\TeamInvite;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\FakeIdp;

beforeEach(function () {
    $this->idp = new FakeIdp;
    $this->alice = User::factory()->create(['sub' => 'sub-alice']);
    $this->bob = User::factory()->create(['sub' => 'sub-bob']);
    $this->team = Team::query()->create(['name' => 'Platform']);
    $this->team->members()->attach($this->alice);

    // The IdP's directory API: what it answers next, then the people.
    $this->directoryAnswers = [];
    $this->inviteStatus = 202;

    Http::fake(function (HttpRequest $request) {
        return match (true) {
            str_starts_with($request->url(), FakeIdp::ISSUER.'/api/directory/users') => array_shift($this->directoryAnswers) ?? Http::response(['data' => [
                ['sub' => 'sub-alice', 'name' => 'Alice', 'email' => 'alice@example.com'],
                ['sub' => 'sub-bob', 'name' => 'Bob', 'email' => 'bob@example.com'],
            ]]),
            $request->url() === FakeIdp::ISSUER.'/api/directory/invites' => Http::response(['status' => 'accepted'], $this->inviteStatus),
            default => null,
        };
    });
});

function signedInAs(User $user, $test)
{
    return $test->actingAs($user)->withSession(['oidc.claims' => ['sid' => 'sid-'.$user->sub, 'auth_time' => time()]]);
}

beforeEach(fn () => DB::table('sso_sessions')->insert([
    ['sid' => 'sid-sub-alice', 'session_id' => 'a', 'created_at' => gmdate('Y-m-d H:i:s')],
    ['sid' => 'sid-sub-bob', 'session_id' => 'b', 'created_at' => gmdate('Y-m-d H:i:s')],
]));

it('creates a team with its creator in it', function () {
    signedInAs($this->bob, $this)->post('/teams', ['name' => 'Design'])->assertRedirect();

    expect(Team::query()->where('name', 'Design')->sole()->hasMember($this->bob))->toBeTrue();
});

it('shows the members by name, from the directory, cached', function () {
    signedInAs($this->alice, $this)->get("/teams/{$this->team->id}")->assertOk()->assertSee('Alice')->assertSee('alice@example.com');
    signedInAs($this->alice, $this)->get("/teams/{$this->team->id}")->assertOk();

    Http::assertSentCount(3); // discovery, the client credentials token, and one lookup
    Http::assertSent(fn (HttpRequest $request) => str_starts_with($request->url(), FakeIdp::ISSUER.'/api/directory/users')
        && $request->hasHeader('Authorization', 'Bearer client-token-1')
        && $request->data() === ['sub' => ['sub-alice']]);
});

it('keeps the members of a team for its members', function () {
    signedInAs($this->bob, $this)->get("/teams/{$this->team->id}")->assertForbidden();
    signedInAs($this->bob, $this)->post("/teams/{$this->team->id}/invites", ['email' => 'x@example.com'])->assertForbidden();
});

it('has the IdP send the invitation and keeps only a hash of the token', function () {
    signedInAs($this->alice, $this)->post("/teams/{$this->team->id}/invites", ['email' => 'bob@example.com'])
        ->assertSessionHas('status', 'Invitation sent to bob@example.com.');

    $sent = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->first(fn (HttpRequest $request) => $request->url() === FakeIdp::ISSUER.'/api/directory/invites');
    $token = str($sent['invite_url'])->after('/invites/')->toString();

    expect($sent['email'])->toBe('bob@example.com')
        ->and($sent['invite_url'])->toBe(route('invites.show', $token))
        ->and(TeamInvite::sole()->token_hash)->toBe(hash('sha256', $token))
        ->and(Schema::getColumnListing('team_invites'))->not->toContain('email')
        ->and(json_encode(DB::table('team_invites')->get()))->not->toContain('bob@example.com');
});

it('drops the invite when the IdP does not take it', function () {
    $this->inviteStatus = 500;

    signedInAs($this->alice, $this)->post("/teams/{$this->team->id}/invites", ['email' => 'bob@example.com'])
        ->assertSessionHas('error');

    expect(TeamInvite::count())->toBe(0);
});

it('lets the invited person join, once', function () {
    [, $token] = TeamInvite::issue($this->team);

    signedInAs($this->bob, $this)->get("/invites/{$token}")->assertOk()->assertSee('Join Platform');
    signedInAs($this->bob, $this)->post("/invites/{$token}")->assertRedirect(route('teams.show', $this->team));

    expect($this->team->hasMember($this->bob))->toBeTrue();

    $carol = User::factory()->create(['sub' => 'sub-carol']);
    DB::table('sso_sessions')->insert(['sid' => 'sid-sub-carol', 'session_id' => 'c', 'created_at' => gmdate('Y-m-d H:i:s')]);
    signedInAs($carol, $this)->post("/invites/{$token}")->assertNotFound();
    expect($this->team->hasMember($carol))->toBeFalse();
});

it('refuses an expired or made-up invitation', function () {
    [$invite, $token] = TeamInvite::issue($this->team);
    $invite->update(['expires_at' => now()->subMinute()]);

    signedInAs($this->bob, $this)->get("/invites/{$token}")->assertNotFound();
    signedInAs($this->bob, $this)->post("/invites/{$token}")->assertNotFound();
    signedInAs($this->bob, $this)->get('/invites/made-up')->assertNotFound();
});

it('sends someone who is not signed in to sign in first, and back', function () {
    [, $token] = TeamInvite::issue($this->team);

    $this->get("/invites/{$token}")->assertRedirect(route('login'));
    expect(session('url.intended'))->toBe(route('invites.show', $token));
});

it('gets a new client token once when the IdP stops taking the old one', function () {
    $this->directoryAnswers = [Http::response([], 401)];

    signedInAs($this->alice, $this)->get("/teams/{$this->team->id}")->assertOk()->assertSee('Alice');

    $lookups = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (HttpRequest $request) => str_contains($request->url(), '/api/directory/users'));
    expect($lookups->map(fn (HttpRequest $request) => $request->header('Authorization')[0])->values()->all())
        ->toBe(['Bearer client-token-1', 'Bearer client-token-2']);
});

it('keeps directory answers encrypted, and clears out expired ones', function () {
    config(['cache.default' => 'database']);

    signedInAs($this->alice, $this)->get("/teams/{$this->team->id}")->assertOk()->assertSee('alice@example.com');

    $rows = DB::table('cache')->where('key', 'like', '%directory.%')->get();
    expect($rows)->toHaveCount(1)
        ->and($rows->first()->value)->not->toContain('alice@example.com');

    // Membership changes, so the next lookup has another key; the old entry expires.
    $this->travel(10)->minutes();
    $this->team->members()->attach($this->bob);
    signedInAs($this->alice, $this)->get("/teams/{$this->team->id}")->assertOk()->assertSee('bob@example.com');

    expect(DB::table('cache')->where('key', 'like', '%directory.%')->count())->toBe(1);
});

it('treats a session logged out by back-channel as a guest on pages that need sign in', function () {
    DB::table('sso_sessions')->where('sid', 'sid-sub-alice')->delete();

    signedInAs($this->alice, $this)->get('/teams')->assertRedirect(route('login'));
    $this->assertGuest();
});
