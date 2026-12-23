<?php

namespace Lanyard\Keyring\Tests\Feature;

use DateTimeImmutable;
use Illuminate\Auth\SessionGuard;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Keyring\Contracts\SessionRegistry;
use Keyring\Enums\Assurance;
use Keyring\Facades\Keyring;
use Keyring\Risk\RiskLocks;
use Keyring\Sessions\RegisteredSession;
use Keyring\Sessions\Sessions;
use Lanyard\Clients\Clients;
use Lanyard\Keyring\Tests\Fixtures\User;
use Lanyard\Keyring\Tests\SignsIn;
use Lanyard\Keyring\Tests\TestCase;
use Lanyard\Lanyard;
use Lanyard\Models\AccessToken;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every way a Keyring session ends, on one registry driver (each subclass
 * names one): each session it ends, and only those, ends its IdP session
 * once, revoking its tokens and sending each of its clients one logout
 * token with the sid that client knows it by.
 */
abstract class SessionEndTestCase extends TestCase
{
    use SignsIn;

    private Client $firstApp;

    private Client $otherApp;

    private User $ada;

    /** @var array<string, array{session: RegisteredSession, tokens: list<array{access_token: string, sid: string}>}> */
    private array $browsers = [];

    abstract protected function driver(): string;

    protected function setUp(): void
    {
        parent::setUp();

        config(['keyring.sessions.driver' => $this->driver(), 'keyring.sessions.store' => 'array']);

        $this->firstApp = $this->registerApp('app');
        $this->otherApp = $this->registerApp('other-app');
        $this->ada = User::fixture('Ada');

        $this->signInIn('laptop', $this->ada, [$this->firstApp, $this->otherApp]);
        $this->signInIn('phone', $this->ada, [$this->firstApp]);
        $this->signInIn('grace', User::fixture('Grace'), [$this->firstApp]);
    }

    public function test_signing_out(): void
    {
        $this->inBrowser('laptop')->post(route('logout'))->assertRedirect();

        $this->assertEnded('laptop');
    }

    public function test_ending_it_from_the_session_list_elsewhere(): void
    {
        app(Sessions::class)->revoke($this->ada, $this->browsers['laptop']['session']);

        $this->assertEnded('laptop');
    }

    public function test_signing_out_everywhere_else(): void
    {
        app(SessionRegistry::class)->revokeAll($this->ada, except: $this->browsers['phone']['session']->id);

        $this->assertEnded('laptop');
    }

    public function test_signing_out_everywhere(): void
    {
        app(SessionRegistry::class)->revokeAll($this->ada);

        $this->assertEnded('laptop', 'phone');
    }

    public function test_ending_the_sessions_of_a_device(): void
    {
        $device = (string) Str::ulid();
        app(SessionRegistry::class)->update($this->browsers['phone']['session']->id, ['deviceId' => $device]);

        app(Sessions::class)->revokeDevice($this->ada, $device);

        $this->assertEnded('phone');
    }

    public function test_signing_everyone_out(): void
    {
        $this->assertSame(0, Artisan::call('keyring:sign-out', ['--all' => true, '--force' => true]));

        $this->assertEnded('laptop', 'phone', 'grace');
    }

    /** Ends what signed in up to that moment on Lanyard's clock, which is where Carbon's test time is: a system clock would leave Lin's session, years ahead of it, alone. */
    public function test_signing_everyone_out_on_a_clock_set_ahead(): void
    {
        $this->travelTo(new DateTimeImmutable('2031-02-03 04:05:06'));
        $this->signInIn('later', User::fixture('Lin'), [$this->firstApp]);
        $this->travel(1)->minutes();

        $this->assertSame(0, Artisan::call('keyring:sign-out', ['--all' => true, '--force' => true]));

        $this->assertEnded('laptop', 'phone', 'grace', 'later');
    }

    /**
     * What restoring an older backup counts on (docs/host-operations.md):
     * once everyone is signed out, no access or refresh token of anyone's
     * works, a refreshed chain's newest too, and a code given out before
     * redeems nothing, since each was issued in an IdP session.
     */
    public function test_signing_everyone_out_leaves_no_access_or_refresh_token_of_anyones_live(): void
    {
        $app = $this->registerApp('refreshing-app');
        app(Clients::class)->setRefreshTokens($app, true);
        $this->inABrowserOf(User::fixture('Lin'));
        $refreshed = $this->refresh($app, $this->redeem($app, $this->codeFor($app))->assertOk()->json('refresh_token'))->assertOk();
        $code = $this->codeFor($app);
        $this->assertGreaterThan(0, $this->liveTokensOfPeople(AccessToken::class));
        $this->assertGreaterThan(0, $this->liveTokensOfPeople(RefreshToken::class));

        $this->assertSame(0, Artisan::call('keyring:sign-out', ['--all' => true, '--force' => true]));

        // Counted before anything is tried: a refresh refused on its ended session revokes its chain itself.
        $this->assertSame(0, $this->liveTokensOfPeople(AccessToken::class));
        $this->assertSame(0, $this->liveTokensOfPeople(RefreshToken::class));
        $this->refresh($app, $refreshed->json('refresh_token'))->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->withToken($refreshed->json('access_token'))->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        $this->redeem($app, $code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->assertSame(0, $this->liveTokensOfPeople(AccessToken::class));
        $this->assertSame(0, $this->liveTokensOfPeople(RefreshToken::class));
    }

    public function test_a_session_that_moved_keeps_its_sid_and_ends_from_its_old_record(): void
    {
        // As Keyring moves one (Sessions::reregister): the new record names
        // the one the session started on, so its handle stays.
        $before = $this->browsers['laptop']['session'];
        $moved = $before->with(['id' => Str::random(40), 'origin' => $before->origin()]);
        $this->assertTrue(app(SessionRegistry::class)->replace($before->id, $moved));
        $this->assertSame([], $this->logoutTokenSids());

        $this->inBrowser('laptop')->withSession([Sessions::KEY => $moved->id]);
        $this->assertSame($this->browsers['laptop']['tokens'][0]['sid'], $this->signInTo($this->firstApp)['sid']);

        app(Sessions::class)->revoke($this->ada, $before);

        $this->assertEnded('laptop');
    }

    public function test_soft_deleting_the_user_signs_them_out_and_keeps_who_they_are_to_each_app(): void
    {
        $subjects = $this->subjectsOf($this->ada);

        $this->ada->delete();

        $this->assertEnded('laptop', 'phone');
        $this->assertSame($subjects, $this->subjectsOf($this->ada));

        $this->ada->restore();
        $this->assertSame($subjects, $this->subjectsOf($this->ada));
    }

    public function test_deleting_the_user_for_good_forgets_who_they_were_to_each_app(): void
    {
        $this->ada->forceDelete();

        $this->assertEnded('laptop', 'phone');
        $this->assertSame([], $this->subjectsOf($this->ada));
    }

    public function test_the_sweep_ends_a_session_that_idled_out(): void
    {
        config(['keyring.sessions.idle' => '10m']);
        $this->travel(11)->minutes();
        $this->signInIn('later', $this->ada, [$this->firstApp]);

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('laptop', 'phone', 'grace');
    }

    public function test_the_sweep_ends_a_session_that_expired(): void
    {
        app(SessionRegistry::class)->update($this->browsers['phone']['session']->id, ['expiresAt' => now()->getTimestamp()]);

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('phone');
    }

    public function test_the_sweep_ends_a_session_whose_record_is_gone(): void
    {
        // keyring:prune deletes an expired database record that nothing
        // ended once it's been expired a day (since keyring 0.3, which keeps
        // it that long for keyring:sweep), and the cache driver's runs out a
        // minute after it expired.
        $phone = $this->browsers['phone']['session']->id;
        app(SessionRegistry::class)->update($phone, ['expiresAt' => now()->subDay()->getTimestamp()]);
        $this->travel(2)->minutes();
        $this->assertSame(0, Artisan::call('keyring:prune'));
        $this->assertNull(app(SessionRegistry::class)->find($phone));

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('phone');
    }

    public function test_the_sweep_ends_the_sessions_of_someone_the_app_stopped_letting_in(): void
    {
        Keyring::allowSignInWhen(fn (User $user) => $user->isNot($this->ada));

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('laptop', 'phone');
    }

    public function test_the_sweep_ends_the_sessions_of_someone_the_guard_no_longer_finds(): void
    {
        // Trashed by a query, which no model event announces.
        User::query()->whereKey($this->ada->getKey())->delete();

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('laptop', 'phone');
    }

    public function test_the_sweep_ends_a_session_of_another_user_model_with_the_same_id(): void
    {
        // Keyring's guard finds Ada by the ID, but the record is someone else's.
        app(SessionRegistry::class)->update($this->browsers['phone']['session']->id, ['userType' => 'testing:admins']);

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('phone');
    }

    /** Sessions::stillSignedIn() counts only sessions on Keyring's guard. */
    public function test_the_sweep_ends_a_session_on_another_guard(): void
    {
        app(SessionRegistry::class)->update($this->browsers['phone']['session']->id, ['guard' => 'admin']);

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('phone');
    }

    public function test_a_risk_lock_leaves_signed_in_sessions_alone_as_keyring_does(): void
    {
        // Keyring checks a lock only where "remember me" signs a browser back
        // in. A lock someone with only the password set must not sign the
        // owner out of their apps.
        app(RiskLocks::class)->lock($this->ada, 3600);
        $code = $this->inBrowser('laptop')->codeFor($this->firstApp);

        $this->redeem($this->firstApp, $code)->assertOk();
        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded();
    }

    public function test_a_code_redeems_nothing_once_the_app_stopped_letting_its_user_in(): void
    {
        $code = $this->inBrowser('laptop')->codeFor($this->firstApp);
        Keyring::allowSignInWhen(fn (User $user) => $user->isNot($this->ada));

        $this->redeem($this->firstApp, $code)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
    }

    public function test_the_sweep_reports_a_session_it_cant_check_and_carries_on_with_the_others(): void
    {
        Exceptions::fake();
        app(SessionRegistry::class)->update($this->browsers['grace']['session']->id, ['expiresAt' => now()->getTimestamp()]);
        Keyring::allowSignInWhen(fn (User $user) => $user->is($this->ada) ? throw new RuntimeException('Ada has no team.') : true);

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('grace');
        Exceptions::assertReported(fn (RuntimeException $exception) => $exception->getMessage() === 'Ada has no team.');
    }

    /**
     * A failure in Lanyard's listener doesn't stop Keyring's sign out, which
     * reports it, and Keyring announces the session only once however often
     * it revokes the record (since 0.3 the guard's own sign out revokes it
     * again): nothing is sent until the sweep ends the IdP session.
     */
    public function test_a_failure_while_ending_it_leaves_it_to_the_sweep(): void
    {
        Exceptions::fake();
        $this->failingOnce('access_tokens');

        $this->inBrowser('laptop')->post(route('logout'))->assertRedirect();
        Exceptions::assertReported(fn (RuntimeException $exception) => str_starts_with($exception->getMessage(), 'Failing on purpose'));
        $this->assertSame([], $this->logoutTokenSids());

        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded('laptop');
    }

    /** @return array<string, array{string}> */
    public static function appSignOuts(): array
    {
        return ['Auth::logout()' => ['logout'], 'Auth::logoutCurrentDevice()' => ['logoutCurrentDevice']];
    }

    /** Since Keyring 0.3 an app's own sign out on Keyring's guard ends the registered session, and with it the IdP session. */
    #[DataProvider('appSignOuts')]
    public function test_the_app_signing_the_browser_out_itself(string $method): void
    {
        Route::middleware('web')->post('/app-sign-out', function () use ($method) {
            $guard = Auth::guard();
            $this->assertInstanceOf(SessionGuard::class, $guard);
            $guard->{$method}();

            return response()->noContent();
        });

        $this->inBrowser('laptop')->post('/app-sign-out')->assertNoContent();

        $this->assertEnded('laptop');
    }

    /** Keyring announces a session under its handle for every app key, so one Lanyard kept before APP_KEY was rotated still ends, and stays live till then. */
    public function test_a_session_from_before_the_app_key_was_rotated(): void
    {
        config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertSame(0, Artisan::call('lanyard:sweep'));
        $this->assertEnded();

        $this->inBrowser('laptop')->post(route('logout'))->assertRedirect();

        $this->assertEnded('laptop');
    }

    /** As Keyring 0.3 keeps them off the queue (#114): a logout token's job holds its delivery's ID, and Lanyard queues no listener. */
    public function test_nothing_lanyard_queues_holds_the_sessions_registry_id_or_the_persons_password(): void
    {
        Queue::fake();
        $laptop = $this->browsers['laptop']['session'];

        $this->inBrowser('laptop')->post(route('logout'))->assertRedirect();

        $lanyards = collect(Queue::pushedJobs())->flatten(1)->pluck('job')
            ->filter(fn (object $job) => str_starts_with($job instanceof CallQueuedListener ? $job->class : $job::class, 'Lanyard\\'));
        $this->assertCount(2, $lanyards, 'A logout token for each app the laptop signed in to.');
        foreach ($lanyards as $job) {
            $this->assertStringNotContainsString($laptop->id, serialize($job));
            $this->assertStringNotContainsString($this->ada->getAuthPassword(), serialize($job));
        }
    }

    public function test_the_sweep_leaves_live_sessions_alone(): void
    {
        $this->assertSame(0, Artisan::call('lanyard:sweep'));

        $this->assertEnded();
    }

    /** The first update of this Lanyard table fails, before it runs, as a lost connection or a deadlock would. */
    protected function failingOnce(string $table): void
    {
        $failed = false;
        DB::connection()->beforeExecuting(function (string $query) use ($table, &$failed) {
            if (! $failed && preg_match('/^update\W+'.Lanyard::table($table).'\W/', $query) === 1) {
                $failed = true;

                throw new RuntimeException("Failing on purpose: {$query}");
            }
        });
    }

    /** @param  list<Client>  $clients */
    private function signInIn(string $browser, User $user, array $clients): void
    {
        $this->inABrowserOf($user);
        $tokens = array_map($this->signInTo(...), $clients);

        $this->browsers[$browser] = ['session' => $this->currentSession(), 'tokens' => $tokens];
    }

    /** @return TestResponse<Response> the token endpoint's answer to the app refreshing with this token */
    private function refresh(Client $client, string $refreshToken): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
        ]);
    }

    /**
     * How many of a person's tokens (not a client's own) still work.
     *
     * @param  class-string<AccessToken|RefreshToken>  $model
     */
    private function liveTokensOfPeople(string $model): int
    {
        return $model::query()->whereNotNull('user_id')->where('revoked', false)->where('expires_at', '>', now())->count();
    }

    /** Carry on in that browser, with its session. */
    protected function inBrowser(string $browser): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->withSession([Sessions::KEY => $this->browsers[$browser]['session']->id])
            ->actingAs($this->ada)->withAssurance(Assurance::AAL1);
    }

    protected function browserSession(string $browser): RegisteredSession
    {
        return $this->browsers[$browser]['session'];
    }

    /** Exactly these browsers' sessions ended: each of their tokens refused, each of their sids sent once, nobody else's. */
    protected function assertEnded(string ...$browsers): void
    {
        $ended = collect($this->browsers)->only($browsers)->flatMap(fn (array $browser) => $browser['tokens']);
        $live = collect($this->browsers)->except($browsers)->flatMap(fn (array $browser) => $browser['tokens']);

        $this->assertEqualsCanonicalizing($ended->pluck('sid')->all(), $this->logoutTokenSids());

        foreach ($ended as ['access_token' => $accessToken]) {
            $this->withToken($accessToken)->getJson(route('lanyard.userinfo'))->assertUnauthorized();
        }

        foreach ($live as ['access_token' => $accessToken]) {
            $this->withToken($accessToken)->getJson(route('lanyard.userinfo'))->assertOk();
        }
    }

    /**
     * @return array<int, mixed>
     *
     * @phpstan-impure
     */
    private function subjectsOf(User $user): array
    {
        return DB::table(Lanyard::table('subjects'))->where('user_id', (string) $user->getKey())->orderBy('sub')->pluck('sub')->all();
    }
}
