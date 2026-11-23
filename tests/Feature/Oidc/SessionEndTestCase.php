<?php

namespace Tests\Feature\Oidc;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Keyring\Contracts\SessionRegistry;
use Keyring\Facades\Keyring;
use Keyring\Sessions\RegisteredSession;
use Keyring\Sessions\Sessions;
use Lanyard\Models\Client;
use Lanyard\OAuth\OpaqueAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Every way a Keyring session can end today, on one session registry driver
 * (each subclass names one), the sweep of sessions that timed out included:
 * the session's access tokens stop working, and each client that had a
 * token in it gets one back-channel logout token, with the sid it knows the
 * session by.
 */
abstract class SessionEndTestCase extends OidcTestCase
{
    private Client $other;

    /** @var array<string, array{access_token: string, sid: string}> by client ID */
    private array $tokens = [];

    abstract protected function driver(): string;

    protected function setUp(): void
    {
        parent::setUp();

        config(['keyring.sessions.driver' => $this->driver(), 'keyring.sessions.store' => 'array']);

        $this->other = $this->makeClient('App B', 'http://b.test');

        Http::fake(['*' => Http::response('', 200)]);

        // Signed in to both clients in one IdP session.
        $this->signedIn();
        foreach ([$this->client, $this->other] as $client) {
            $this->tokens[$client->id] = $this->tokensFrom($this->exchange($this->codeFor($client), $client)->json());
        }
    }

    public function test_signing_out()
    {
        $this->post(route('logout'))->assertRedirect('/');

        $this->assertSessionEnded();
    }

    public function test_ending_it_from_the_session_list_elsewhere()
    {
        $ended = $this->registered();
        $elsewhere = $this->signedInElsewhere();

        $this->deleteJson(route('keyring.sessions.destroy', app(Sessions::class)->handle($ended)))->assertOk();

        $this->assertSessionEnded();
        $this->userinfo($elsewhere)->assertOk();
    }

    public function test_signing_out_everywhere_else()
    {
        $elsewhere = $this->signedInElsewhere();

        $this->deleteJson(route('keyring.sessions.destroy-others'))->assertOk();

        $this->assertSessionEnded();
        $this->userinfo($elsewhere)->assertOk();
    }

    public function test_ending_the_sessions_of_its_device()
    {
        $device = (string) Str::ulid();
        app(SessionRegistry::class)->update($this->registered()->id, ['deviceId' => $device]);
        $onAnotherDevice = $this->signedInElsewhere();

        // As forgetting or reporting the device does.
        app(Sessions::class)->revokeDevice($this->user, $device);

        $this->assertSessionEnded();
        $this->userinfo($onAnotherDevice)->assertOk();
    }

    public function test_deleting_the_user()
    {
        $this->user->delete();

        $this->assertSessionEnded();
    }

    public function test_signing_everyone_out()
    {
        $this->artisan('keyring:sign-out', ['--all' => true, '--force' => true])->assertSuccessful();

        $this->assertSessionEnded();
    }

    public function test_signing_everyone_out_leaves_a_session_that_signed_in_after_it_began()
    {
        // Signed in a little later, as on a server whose clock is ahead.
        $this->travel(1)->minute();
        $later = $this->signedInElsewhere();
        $this->travel(-30)->seconds();

        $this->artisan('keyring:sign-out', ['--all' => true, '--force' => true])->assertSuccessful();

        $this->assertSessionEnded();
        $this->userinfo($later)->assertOk();
    }

    public function test_a_session_that_moved_to_a_new_record_before_it_ended()
    {
        // As Keyring moves one (Sessions::reregister): the new record names
        // the one the session started on.
        $before = $this->registered();
        $moved = $before->with(['id' => Str::random(40), 'origin' => $before->origin()]);
        $this->assertTrue(app(SessionRegistry::class)->replace($before->id, $moved));

        // The browser carries on under the new record, in the same IdP session.
        $this->withSession([Sessions::KEY => $moved->id]);
        $afterwards = $this->tokensFrom($this->exchange($this->codeFor())->json());
        $this->assertSame($this->tokens[$this->client->id]['sid'], $afterwards['sid']);

        // Ended from a list loaded before it moved, as "End session" follows it.
        app(Sessions::class)->revoke($this->user, $before);

        $this->assertSessionEnded();
        $this->userinfo($afterwards['access_token'])->assertUnauthorized();
    }

    /** Since Keyring 0.3 the app's own sign out ends the registered session, as the account page's delete does before deleting. */
    public function test_the_app_signing_the_browser_out_itself()
    {
        Route::middleware('web')->post('/app-sign-out', function () {
            Auth::logout();

            return response()->noContent();
        });

        $this->post('/app-sign-out')->assertNoContent();

        $this->assertSessionEnded();
    }

    public function test_the_sweep_ends_a_session_that_idled_out()
    {
        config(['keyring.sessions.idle' => '10m']);
        $this->travel(11)->minutes();
        $live = $this->signedInElsewhere();

        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertSessionEnded();
        $this->userinfo($live)->assertOk();
    }

    public function test_the_sweep_ends_a_session_that_expired()
    {
        app(SessionRegistry::class)->update($this->registered()->id, ['expiresAt' => now()->getTimestamp()]);
        $live = $this->signedInElsewhere();

        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertSessionEnded();
        $this->userinfo($live)->assertOk();
    }

    public function test_the_sweep_ends_a_session_whose_record_is_gone()
    {
        // Expired, then gone: keyring:prune deletes the database record once
        // it's been expired a day with nothing ending it (since keyring 0.3,
        // which keeps it that long for keyring:sweep), and the cache driver's
        // runs out a minute after it expired.
        $registered = $this->registered();
        app(SessionRegistry::class)->update($registered->id, ['expiresAt' => now()->subDay()->getTimestamp()]);
        $this->travel(2)->minutes();
        $this->artisan('keyring:prune')->assertSuccessful();
        $this->assertNull(app(SessionRegistry::class)->find($registered->id));
        $live = $this->signedInElsewhere();

        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertSessionEnded();
        $this->userinfo($live)->assertOk();
    }

    public function test_the_sweep_ends_a_session_of_someone_the_app_stopped_letting_in()
    {
        Keyring::allowSignInWhen(fn () => false);

        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertSessionEnded();
    }

    /** The two writes that come after marking the session ended. */
    public static function writesAfterEnding(): array
    {
        return ['revoking its tokens' => ['lanyard_access_tokens'], 'owing its clients a logout token' => ['lanyard_session_clients']];
    }

    /** Keyring reports a failure in Lanyard's listener and signs the browser out all the same. */
    #[DataProvider('writesAfterEnding')]
    public function test_a_failure_while_ending_it_leaves_all_of_it_to_the_sweep(string $table)
    {
        Exceptions::fake();
        $this->failingOnce("/^update\\W+{$table}\\W/");

        $this->post(route('logout'))->assertRedirect('/');
        Exceptions::assertReported(fn (RuntimeException $exception) => str_starts_with($exception->getMessage(), 'Failing on purpose'));
        Http::assertNothingSent();

        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertSessionEnded();
    }

    public function test_the_sweep_reports_a_session_it_cant_check_and_carries_on_with_the_others()
    {
        Exceptions::fake();
        config(['keyring.sessions.idle' => '10m']);
        $before = DB::table('lanyard_sessions')->pluck('id');
        $this->signedInElsewhere();
        $elsewhere = DB::table('lanyard_sessions')->whereNotIn('id', $before)->value('id');
        DB::table('lanyard_sessions')->where('id', $elsewhere)->update(['encrypted_handle' => 'removed~'.Str::random(40)]);
        $this->travel(11)->minutes();

        $this->artisan('lanyard:sweep')->assertSuccessful();

        $this->assertSessionEnded();
        Exceptions::assertReported(fn (RuntimeException $exception) => str_contains($exception->getMessage(), 'OIDC secret "removed"'));
        $this->assertNull(DB::table('lanyard_sessions')->where('id', $elsewhere)->value('ended_at'));
    }

    public function test_the_sweep_leaves_live_sessions_alone()
    {
        $this->artisan('lanyard:sweep')->assertSuccessful();

        Http::assertNothingSent();
        foreach ($this->tokens as ['access_token' => $accessToken]) {
            $this->userinfo($accessToken)->assertOk();
        }
    }

    /**
     * @param  array<string, mixed>  $response  the token endpoint's
     * @return array{access_token: string, sid: string}
     */
    private function tokensFrom(array $response): array
    {
        return ['access_token' => $response['access_token'], 'sid' => $this->verify($response['id_token'])['sid']];
    }

    /** The first query matching the pattern fails, before it runs, as a lost connection or a deadlock would. */
    private function failingOnce(string $pattern): void
    {
        $failed = false;

        DB::connection()->beforeExecuting(function (string $query) use ($pattern, &$failed) {
            if (! $failed && preg_match($pattern, $query) === 1) {
                $failed = true;

                throw new RuntimeException("Failing on purpose: {$query}");
            }
        });
    }

    /** This browser's Keyring session. */
    private function registered(): RegisteredSession
    {
        return app(SessionRegistry::class)->find(session(Sessions::KEY));
    }

    /** Signed in in another browser, a session of its own with an access token for App A. */
    private function signedInElsewhere(): string
    {
        return $this->signedIn()->exchange($this->codeFor())->json('access_token');
    }

    private function assertSessionEnded(): void
    {
        Http::assertSentCount(2);

        foreach ([$this->client, $this->other] as $client) {
            ['access_token' => $accessToken, 'sid' => $sid] = $this->tokens[$client->id];

            Http::assertSent(fn (HttpRequest $request) => $request->url() === $client->backchannel_logout_uri
                && $this->verify($request['logout_token'])['sid'] === $sid);

            // Revoked, not just refused: a deleted user's token is refused either way.
            $this->assertTrue((bool) DB::table('lanyard_access_tokens')->where('id', app(OpaqueAccessToken::class)->idFrom($accessToken))->value('revoked'));
            $this->userinfo($accessToken)->assertUnauthorized();
        }
    }
}
