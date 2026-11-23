<?php

namespace Tests\Feature\Oidc;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Keyring\Activity\SecurityLog;
use Keyring\Facades\Keyring;
use Keyring\Models\Authenticator;
use Keyring\Models\SecurityEvent;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Directory\Notifications\DirectoryInvitation;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;

/**
 * The directory API: client credentials, grant-scoped lookups by the sub a
 * client knows people by, and invitations that never say whether an address
 * has an account.
 */
class DirectoryTest extends OidcTestCase
{
    /** What a client has to be registered with to use the directory: neither is given by default. */
    private const array WITH_DIRECTORY = [
        'scopes' => ['openid', 'email', 'profile', 'directory.read', 'directory.invite'],
        'clientCredentials' => true,
    ];

    private Client $appB;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->makeClient('App A', 'http://a.test', ...self::WITH_DIRECTORY, id: $this->client->id);
        $this->appB = $this->makeClient('App B', 'http://b.test', ...self::WITH_DIRECTORY);
        $this->bob = User::factory()->create(['name' => 'Bob Example', 'email' => 'bob@example.test']);

        // Alice signs in to A and B, Bob only to A.
        $this->signedIn()->exchange($this->codeFor())->assertOk();
        $this->exchange($this->codeFor($this->appB), $this->appB)->assertOk();

        $bobsTotp = Authenticator::factory()->totp()->default()->for($this->bob, 'authenticatable')->create();
        $this->signedIn($this->bob, $bobsTotp)->exchange($this->codeFor())->assertOk();
    }

    public function test_a_client_resolves_the_people_who_signed_in_to_it()
    {
        $this->lookup($this->client, [$this->sub($this->client, $this->user), $this->sub($this->client, $this->bob)])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['data' => [
                ['sub' => $this->sub($this->client, $this->user), 'name' => 'Alice Example', 'email' => 'alice@example.test'],
                ['sub' => $this->sub($this->client, $this->bob), 'name' => 'Bob Example', 'email' => 'bob@example.test'],
            ]]);
    }

    public function test_app_b_cannot_resolve_someone_by_their_app_a_sub()
    {
        $this->lookup($this->appB, [$this->sub($this->client, $this->bob), $this->sub($this->client, $this->user)])
            ->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_a_client_cannot_resolve_someone_who_never_signed_in_to_it()
    {
        // Even with the sub Bob would have at B: he has no grant there.
        $this->lookup($this->appB, [$this->sub($this->appB, $this->bob)])->assertOk()->assertExactJson(['data' => []]);

        $this->lookup($this->appB, [$this->sub($this->appB, $this->user)])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_a_client_sharing_a_sector_only_resolves_the_people_who_signed_in_to_it()
    {
        $shop = $this->makeClient('Shop', 'http://shop.test', ...self::WITH_DIRECTORY, sector: 'example.com');
        $forum = $this->makeClient('Forum', 'http://forum.test', ...self::WITH_DIRECTORY, sector: 'example.com');
        $this->signedIn()->exchange($this->codeFor($shop), $shop)->assertOk();
        $sub = $this->sub($shop, $this->user);

        $this->assertSame($sub, $this->sub($forum, $this->user));
        $this->lookup($shop, [$sub])->assertOk()->assertJsonCount(1, 'data');
        $this->lookup($forum, [$sub])->assertOk()->assertExactJson(['data' => []]);

        $this->signedIn()->exchange($this->codeFor($forum), $forum)->assertOk();
        $this->lookup($forum, [$sub])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_unknown_subjects_are_left_out_and_only_exact_matches_count()
    {
        $sub = $this->sub($this->client, $this->user);

        $this->lookup($this->client, ['nobody', substr($sub, 0, 10), strtoupper($sub), '%', $sub])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sub', $sub);
    }

    public function test_a_client_does_not_resolve_someone_without_access_to_it()
    {
        $this->admitOnlyStaffTo($this->client);
        app(Members::class)->add('staff', 'alice@example.test', null, null);

        // Bob signed in to A while it was open to everyone.
        $this->lookup($this->client, [$this->sub($this->client, $this->user), $this->sub($this->client, $this->bob)])
            ->assertOk()
            ->assertExactJson(['data' => [
                ['sub' => $this->sub($this->client, $this->user), 'name' => 'Alice Example', 'email' => 'alice@example.test'],
            ]]);
    }

    public function test_a_former_member_is_not_resolved_as_someone_deleted_is_not()
    {
        $this->admitOnlyStaffTo($this->client);
        app(Members::class)->add('staff', 'alice@example.test', null, null);
        app(Members::class)->add('staff', 'bob@example.test', null, null);
        $subs = [$this->sub($this->client, $this->user), $this->sub($this->client, $this->bob)];
        $this->lookup($this->client, $subs)->assertOk()->assertJsonCount(2, 'data');

        app(Members::class)->remove('staff', 'bob@example.test', null);
        $removed = $this->lookup($this->client, $subs)->assertOk()->json();
        $this->bob->forceDelete();

        $this->assertSame([$subs[0]], array_column($removed['data'], 'sub'));
        $this->assertSame($removed, $this->lookup($this->client, $subs)->assertOk()->json());
    }

    public function test_a_batch_has_a_limit()
    {
        $this->lookup($this->client, array_map(fn ($i) => "sub-{$i}", range(1, 51)))->assertStatus(422);
        $this->lookup($this->client, [])->assertStatus(422);
    }

    public function test_a_users_access_token_cannot_call_the_directory()
    {
        $userToken = $this->signedIn()->exchange($this->codeFor(overrides: ['scope' => 'openid directory.read']))->json('access_token');

        // Passport's EnsureClientIsResourceOwner: not a client's own token.
        $this->asClient($userToken)->getJson('/api/directory/users?sub[]=x')->assertUnauthorized();
    }

    public function test_the_scope_is_required()
    {
        $noDirectory = $this->makeClient('No directory', 'http://c.test', clientCredentials: true);

        $this->lookup($noDirectory, ['x'])->assertForbidden();
        $this->invite($noDirectory, 'alice@example.test', 'http://c.test/invites/x')->assertForbidden();
    }

    public function test_without_a_token_there_is_no_directory()
    {
        $this->getJson('/api/directory/users?sub[]=x')->assertUnauthorized();
        $this->asClient('not-a-token')->getJson('/api/directory/users?sub[]=x')->assertUnauthorized();
    }

    public function test_the_directory_is_rate_limited_per_client()
    {
        config(['lanyard-directory.per_minute' => 2]);

        $this->lookup($this->client, ['x'])->assertOk();
        $this->lookup($this->client, ['x'])->assertOk();
        $this->lookup($this->client, ['x'])->assertTooManyRequests();
        $this->lookup($this->appB, ['x'])->assertOk();
    }

    public function test_an_invite_is_accepted_the_same_way_whether_or_not_the_address_has_an_account()
    {
        Notification::fake();

        $known = $this->invite($this->client, 'Bob@Example.test', 'http://a.test/invites/token-1');
        $unknown = $this->invite($this->client, 'nobody@example.test', 'http://a.test/invites/token-2');

        $known->assertStatus(202);
        $unknown->assertStatus(202);
        $this->assertSame($known->getContent(), $unknown->getContent());
        $this->assertSame($known->headers->get('Cache-Control'), $unknown->headers->get('Cache-Control'));

        Notification::assertSentTo($this->bob, DirectoryInvitation::class, fn (DirectoryInvitation $invite) => $invite->hasAccount
            && $invite->url === 'http://a.test/invites/token-1' && $invite->clientName === 'App A');

        Notification::assertSentTo(new AnonymousNotifiable, DirectoryInvitation::class, function (DirectoryInvitation $invite, array $channels, AnonymousNotifiable $notifiable) {
            return $notifiable->routes['mail'] === 'nobody@example.test' && ! $invite->hasAccount
                && str_contains($invite->url, '/invitations/continue?') && str_contains($invite->url, 'signature=');
        });
    }

    /** The address is looked up for the log after the answer, so a client can't time whether it has an account. */
    public function test_an_invite_asks_the_database_the_same_before_answering_whether_or_not_the_address_has_an_account()
    {
        Notification::fake();

        $this->assertSame($this->queriesBeforeTheAnswer('bob@example.test'), $this->queriesBeforeTheAnswer('nobody@example.test'));
    }

    /** Only to someone who could sign in to the app; the answer is 202 either way, and the log says which. */
    public function test_an_invite_goes_only_to_someone_who_could_sign_in_to_the_app()
    {
        Notification::fake();
        $this->admitOnlyStaffTo($this->client);
        app(Members::class)->add('staff', 'bob@example.test', null, null);

        $this->invite($this->client, 'bob@example.test', 'http://a.test/invites/1')->assertStatus(202);
        $this->invite($this->client, 'alice@example.test', 'http://a.test/invites/2')->assertStatus(202);
        $this->invite($this->client, 'nobody@example.test', 'http://a.test/invites/3')->assertStatus(202);
        $this->invite($this->appB, 'newcomer@example.test', 'http://b.test/invites/4')->assertStatus(202);

        Notification::assertSentTo($this->bob, DirectoryInvitation::class, fn (DirectoryInvitation $invite) => $invite->url === 'http://a.test/invites/1');
        Notification::assertNotSentTo($this->user, DirectoryInvitation::class);
        Notification::assertSentOnDemandTimes(DirectoryInvitation::class, 1);
        Notification::assertSentOnDemand(DirectoryInvitation::class, fn (DirectoryInvitation $invite, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'newcomer@example.test');
        $this->assertSame([
            ['bob@example.test', true],
            ['alice@example.test', false],
            ['nobody@example.test', false],
            ['newcomer@example.test', true],
        ], DB::table('keyring_events')->where('type', 'lanyard.directory.invite')->orderBy('id')->pluck('meta')
            ->map(fn (string $meta) => [json_decode($meta, true)['email'], json_decode($meta, true)['sent']])->all());
    }

    /** As whose address it is: whether they may use the app is asked after the answer too. */
    public function test_an_invite_asks_the_database_the_same_before_answering_whether_or_not_the_address_may_use_the_app()
    {
        Notification::fake();
        $this->admitOnlyStaffTo($this->client);

        $withoutAccess = $this->queriesBeforeTheAnswer('bob@example.test');
        $newAddress = $this->queriesBeforeTheAnswer('nobody@example.test');
        app(Members::class)->add('staff', 'bob@example.test', null, null);
        $withAccess = $this->queriesBeforeTheAnswer('bob@example.test');

        $this->assertSame($withAccess, $withoutAccess);
        $this->assertSame($withAccess, $newAddress);
        $this->assertSame([], array_filter($withAccess, fn (string $sql) => str_contains($sql, 'group_members') || str_contains($sql, 'client_assignments')));
        Notification::assertSentTo($this->bob, DirectoryInvitation::class);
        Notification::assertSentOnDemandTimes(DirectoryInvitation::class, 0);
    }

    public function test_an_invite_link_has_to_point_at_the_clients_own_origin()
    {
        Notification::fake();

        foreach (['http://evil.test/invites/x', 'http://b.test/invites/x', 'http://a.test:8080/invites/x', 'https://a.test/invites/x', 'javascript:alert(1)'] as $url) {
            $this->invite($this->client, 'bob@example.test', $url)->assertStatus(422);
        }

        Notification::assertNothingSent();
        $this->invite($this->client, 'bob@example.test', 'http://a.test/invites/x')->assertStatus(202);
    }

    public function test_directory_calls_are_in_the_security_log()
    {
        Notification::fake();

        $this->lookup($this->client, [$this->sub($this->client, $this->bob)]);
        $this->invite($this->client, 'nobody@example.test', 'http://a.test/invites/x');

        $entries = DB::table('keyring_events')->whereIn('type', ['lanyard.directory.lookup', 'lanyard.directory.invite'])->get()
            ->map(fn ($entry) => [$entry->type, json_decode($entry->meta, true)]);

        $this->assertEqualsCanonicalizing([
            ['lanyard.directory.lookup', ['client_id' => $this->client->id, 'client' => 'App A', 'asked' => 1, 'found' => 1]],
            ['lanyard.directory.invite', ['client_id' => $this->client->id, 'client' => 'App A', 'email' => 'nobody@example.test', 'sent' => true]],
        ], $entries->all());
    }

    /** Bob's entry, so it goes if he's deleted for good, but an app did it, so it isn't on his security page. */
    public function test_an_invite_to_someone_with_an_account_is_logged_as_theirs_but_left_off_their_activity()
    {
        Notification::fake();

        $this->invite($this->client, 'bob@example.test', 'http://a.test/invites/x')->assertStatus(202);
        app(SecurityLog::class)->record('signed_out', $this->bob);

        $this->assertTrue(SecurityEvent::query()->where('type', 'lanyard.directory.invite')->sole()->authenticatable?->is($this->bob));
        $this->assertSame(['signed_out'], Keyring::activity($this->bob)->pluck('type')->all());
    }

    public function test_the_register_link_only_works_signed()
    {
        $this->app['auth']->forgetGuards();
        auth()->logout();

        $this->get('/invitations/continue?to=http://evil.test/')->assertForbidden();

        $link = URL::temporarySignedRoute('lanyard.directory.invitation', now()->addDay(), ['to' => 'http://a.test/invites/x']);

        // Register first; url.intended stays on the IdP: this signed link.
        $this->get($link)->assertRedirect(route('register'));
        $this->assertStringContainsString('/invitations/continue?', session('url.intended'));

        // Back after signing in: an Inertia visit becomes a full page load, then on to the app.
        $this->signedIn();
        $this->get($link, ['X-Inertia' => 'true'])->assertStatus(409);
        $this->get($link)->assertRedirect('http://a.test/invites/x');
    }

    public function test_an_emailed_invitation_lets_only_its_own_address_register()
    {
        Notification::fake();
        $this->invite($this->client, 'Nobody@Example.test', 'http://a.test/invites/x')->assertStatus(202);

        $link = '';
        Notification::assertSentOnDemand(DirectoryInvitation::class, function (DirectoryInvitation $invite) use (&$link) {
            $link = $invite->url;

            return true;
        });

        $this->withoutToken()->app['auth']->forgetGuards();
        auth()->logout();
        $this->get($link)->assertRedirect(route('register'));

        $this->register('somebody@example.test')->assertSessionHasErrors('email');
        $this->register('nobody@example.test')->assertSessionHasNoErrors()->assertSessionHas('status', 'registration-received');

        $this->assertTrue(User::query()->where('email', 'nobody@example.test')->exists());
        $this->assertFalse(User::query()->where('email', 'somebody@example.test')->exists());
    }

    public function test_one_address_gets_only_a_few_invitations_an_hour_from_a_client()
    {
        Notification::fake();

        foreach (range(1, 7) as $attempt) {
            $this->invite($this->client, 'nobody@example.test', "http://a.test/invites/{$attempt}")->assertStatus(202);
        }

        Notification::assertSentOnDemandTimes(DirectoryInvitation::class, 5);
    }

    /** The app admits only the members of a staff group from now on; whoever signed in to it did so while it was open. */
    private function admitOnlyStaffTo(Client $client): void
    {
        app(Assignments::class)->setAccess($client, ClientAccess::Assigned, null);
        app(Groups::class)->create('staff', null, null);
        app(Assignments::class)->assignGroup($client, 'staff', null, null);
    }

    private function sub(Client $client, User $user): string
    {
        return app(Subjects::class)->of($client, $user);
    }

    private function clientToken(Client $client): string
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $client->id,
            'client_secret' => self::SECRET,
            'scope' => 'directory.read directory.invite',
        ])->assertOk()->json('access_token');
    }

    /** A request with only the bearer token, no signed-in user. */
    private function asClient(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    /** @param  list<string>  $subs */
    private function lookup(Client $client, array $subs): TestResponse
    {
        return $this->asClient($this->clientToken($client))->getJson('/api/directory/users?'.http_build_query(['sub' => $subs]));
    }

    private function invite(Client $client, string $email, string $url): TestResponse
    {
        return $this->asClient($this->clientToken($client))->postJson('/api/directory/invites', ['email' => $email, 'invite_url' => $url]);
    }

    /** @return list<string> */
    private function queriesBeforeTheAnswer(string $email): array
    {
        $token = $this->clientToken($this->client);
        $queries = [];
        $answered = false;
        DB::listen(function (QueryExecuted $query) use (&$queries, &$answered) {
            if (! $answered) {
                $queries[] = $query->sql;
            }
        });
        Event::listen(RequestHandled::class, function () use (&$answered) {
            $answered = true;
        });

        $this->asClient($token)->postJson('/api/directory/invites', ['email' => $email, 'invite_url' => 'http://a.test/invites/x'])->assertStatus(202);

        return $queries;
    }

    private function register(string $email): TestResponse
    {
        return $this->post(route('register.store'), [
            'name' => 'New Person',
            'email' => $email,
            'password' => 'a-long-new-passphrase',
            'password_confirmation' => 'a-long-new-passphrase',
        ]);
    }
}
