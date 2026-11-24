<?php

namespace Lanyard\Directory\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Members;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\ClaimsResolver;
use Lanyard\Directory\Events\DirectoryCalled;
use Lanyard\Directory\Tests\Fixtures\User;
use Lanyard\Directory\Tests\TestCase;
use Lanyard\Directory\Tests\UsesTheDirectory;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;

/** Look-ups: a client resolves only the people who signed in to it, by the subject it knows them by. */
final class LookupTest extends TestCase
{
    use UsesTheDirectory;

    private Client $shop;

    private Client $forum;

    private User $ada;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = $this->registerApp('shop');
        $this->forum = $this->registerApp('forum');
        $this->ada = User::fixture('Ada Example', 'ada@example.test');
        $this->bob = User::fixture('Bob Example', 'bob@example.test');

        // Ada signs in to both, Bob only to the shop.
        $this->signInTo($this->shop, $this->ada);
        $this->signInTo($this->forum, $this->ada);
        $this->signInTo($this->shop, $this->bob);
    }

    public function test_a_client_resolves_the_people_who_signed_in_to_it(): void
    {
        $this->lookup($this->shop, [$this->subjectOf($this->ada, $this->shop), $this->subjectOf($this->bob, $this->shop)])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['data' => [
                ['sub' => $this->subjectOf($this->ada, $this->shop), 'name' => 'Ada Example', 'email' => 'ada@example.test'],
                ['sub' => $this->subjectOf($this->bob, $this->shop), 'name' => 'Bob Example', 'email' => 'bob@example.test'],
            ]]);
    }

    public function test_a_client_is_told_only_the_claims_its_scopes_would_give_it_at_sign_in(): void
    {
        foreach (['openid' => [null, null], 'email' => [null, 'ada@example.test'], 'profile' => ['Ada Example', null]] as $scope => [$name, $email]) {
            $app = app(Clients::class)->register(app(ClientRegistrations::class)->make(
                name: "{$scope}-app",
                redirectUris: ["https://{$scope}-app.example/callback"],
                scopes: array_values(array_unique(['openid', $scope, 'directory.read', 'directory.invite'])),
                clientCredentials: true,
                secret: $this->secretOf("{$scope}-app"),
                access: ClientAccess::Everyone,
            ));
            $this->signInTo($app, $this->ada, 'openid email profile');

            $this->lookup($app, [$this->subjectOf($this->ada, $app)])
                ->assertOk()
                ->assertExactJson(['data' => [['sub' => $this->subjectOf($this->ada, $app), 'name' => $name, 'email' => $email]]]);
        }
    }

    public function test_a_resolver_naming_sub_or_claims_no_scope_lists_changes_nothing_in_a_lookup(): void
    {
        $this->app->bind(ClaimsResolver::class, fn () => new class implements ClaimsResolver
        {
            public function claims(Authenticatable $user, Client $client, array $scopes): array
            {
                return ['sub' => 'raw-user', 'name' => 'Ada Example', 'email' => 'ada@example.test', 'phone_number' => '+15550100', 'employee_id' => 'E-1'];
            }
        });

        $this->lookup($this->shop, [$this->subjectOf($this->ada, $this->shop)])
            ->assertOk()
            ->assertExactJson(['data' => [['sub' => $this->subjectOf($this->ada, $this->shop), 'name' => 'Ada Example', 'email' => 'ada@example.test']]]);
    }

    public function test_a_client_is_told_only_the_claims_of_scopes_granted_at_the_persons_latest_sign_in(): void
    {
        $sub = $this->subjectOf($this->ada, $this->shop);

        foreach (['openid email' => [null, 'ada@example.test'], 'openid profile' => ['Ada Example', null], 'openid' => [null, null]] as $scope => [$name, $email]) {
            $this->signInTo($this->shop, $this->ada, $scope);

            $this->lookup($this->shop, [$sub])
                ->assertOk()
                ->assertExactJson(['data' => [['sub' => $sub, 'name' => $name, 'email' => $email]]]);
        }
    }

    public function test_a_client_is_told_only_the_claims_of_scopes_it_is_still_registered_for(): void
    {
        app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'shop',
            redirectUris: $this->shop->redirect_uris,
            scopes: ['openid', 'email', 'directory.read', 'directory.invite'],
            clientCredentials: true,
            id: $this->shop->id,
            secret: $this->secretOf('shop'),
        ));
        $sub = $this->subjectOf($this->ada, $this->shop);

        // Ada granted the shop profile when it still had it.
        $this->lookup($this->shop, [$sub])
            ->assertOk()
            ->assertExactJson(['data' => [['sub' => $sub, 'name' => null, 'email' => 'ada@example.test']]]);
    }

    public function test_a_grant_without_scopes_tells_the_client_the_subject_alone(): void
    {
        DB::table('lanyard_grants')->where('client_id', $this->shop->id)->update(['scopes' => null]);
        app(Subjects::class)->grant($this->forum, $this->bob);

        $this->lookup($this->shop, [$this->subjectOf($this->ada, $this->shop)])
            ->assertOk()
            ->assertExactJson(['data' => [['sub' => $this->subjectOf($this->ada, $this->shop), 'name' => null, 'email' => null]]]);
        $this->lookup($this->forum, [$this->subjectOf($this->bob, $this->forum)])
            ->assertOk()
            ->assertExactJson(['data' => [['sub' => $this->subjectOf($this->bob, $this->forum), 'name' => null, 'email' => null]]]);
    }

    public function test_a_client_cant_resolve_someone_by_another_clients_subject(): void
    {
        $this->lookup($this->forum, [$this->subjectOf($this->ada, $this->shop), $this->subjectOf($this->bob, $this->shop)])
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    public function test_a_client_cant_resolve_someone_who_never_signed_in_to_it(): void
    {
        $this->lookup($this->forum, [$this->subjectOf($this->bob, $this->forum)])->assertOk()->assertExactJson(['data' => []]);

        $this->lookup($this->forum, [$this->subjectOf($this->ada, $this->forum)])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_sharing_a_sector_doesnt_share_whom_a_client_may_resolve(): void
    {
        $blog = $this->registerApp('blog', sector: 'example.com');
        $wiki = $this->registerApp('wiki', sector: 'example.com');
        $this->signInTo($blog, $this->ada);
        $sub = $this->subjectOf($this->ada, $blog);

        $this->assertSame($sub, $this->subjectOf($this->ada, $wiki));
        $this->lookup($blog, [$sub])->assertOk()->assertJsonCount(1, 'data');
        $this->lookup($wiki, [$sub])->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_unknown_subjects_are_left_out_and_only_exact_matches_count(): void
    {
        $sub = $this->subjectOf($this->ada, $this->shop);

        $this->lookup($this->shop, ['nobody', substr($sub, 0, 10), strtoupper($sub), '%', $sub])
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sub', $sub);
    }

    public function test_someone_whose_account_is_gone_is_left_out(): void
    {
        $sub = $this->subjectOf($this->bob, $this->shop);
        User::query()->whereKey($this->bob->getKey())->delete();

        $this->lookup($this->shop, [$sub])->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_someone_without_access_to_the_client_is_left_out(): void
    {
        $this->admitOnlyMembersOf($this->shop, 'staff');
        app(Members::class)->add('staff', 'ada@example.test', null, null);

        // Bob signed in while the shop was open to everyone.
        $this->lookup($this->shop, [$this->subjectOf($this->ada, $this->shop), $this->subjectOf($this->bob, $this->shop)])
            ->assertOk()
            ->assertExactJson(['data' => [
                ['sub' => $this->subjectOf($this->ada, $this->shop), 'name' => 'Ada Example', 'email' => 'ada@example.test'],
            ]]);
    }

    public function test_a_former_member_is_left_out_as_someone_whose_account_is_gone_is(): void
    {
        $this->admitOnlyMembersOf($this->shop, 'staff');
        app(Members::class)->add('staff', 'ada@example.test', null, null);
        app(Members::class)->add('staff', 'bob@example.test', null, null);
        $subs = [$this->subjectOf($this->ada, $this->shop), $this->subjectOf($this->bob, $this->shop)];
        $this->lookup($this->shop, $subs)->assertOk()->assertJsonCount(2, 'data');

        app(Members::class)->remove('staff', 'bob@example.test', null);

        $this->lookup($this->shop, $subs)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sub', $subs[0]);
    }

    public function test_someone_whose_membership_has_expired_is_left_out(): void
    {
        $this->admitOnlyMembersOf($this->shop, 'staff');
        app(Members::class)->add('staff', 'bob@example.test', '+10 minutes', null);
        $sub = $this->subjectOf($this->bob, $this->shop);
        $this->lookup($this->shop, [$sub])->assertOk()->assertJsonCount(1, 'data');

        // Well inside the client's token hour, which league counts on PHP's own clock.
        $this->travel(10)->minutes();

        $this->lookup($this->shop, [$sub])->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_a_batch_has_a_limit(): void
    {
        $this->lookup($this->shop, array_map(fn (int $i) => "sub-{$i}", range(1, 50)))->assertOk();
        $this->lookup($this->shop, array_map(fn (int $i) => "sub-{$i}", range(1, 51)))->assertStatus(422);
        $this->lookup($this->shop, [])->assertStatus(422);

        config(['lanyard-directory.max_batch' => 2]);
        $this->lookup($this->shop, ['a', 'b', 'c'])->assertStatus(422);
    }

    public function test_an_invalid_lookup_is_a_problem_document_whatever_the_client_accepts(): void
    {
        $token = $this->clientToken($this->shop);

        foreach (['application/json', 'text/html', null] as $accept) {
            $this->withToken($token)->get(route('lanyard.directory.users', ['sub' => ['ok', str_repeat('x', 65)]]), array_filter(['Accept' => $accept]))
                ->assertStatus(422)
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertExactJson([
                    'type' => 'about:blank',
                    'title' => 'Unprocessable Content',
                    'status' => 422,
                    'detail' => 'The request has 1 invalid field.',
                    'errors' => [['field' => 'sub.1', 'code' => 'max', 'detail' => 'The sub.1 field must not be greater than 64 characters.']],
                ]);
        }
    }

    public function test_every_lookup_is_announced_with_what_was_asked_and_found(): void
    {
        Event::fake([DirectoryCalled::class]);

        $this->lookup($this->shop, [$this->subjectOf($this->bob, $this->shop), 'nobody']);

        Event::assertDispatched(DirectoryCalled::class, fn (DirectoryCalled $call) => $call->clientId === $this->shop->id
            && $call->clientName === 'shop'
            && $call->action === 'lookup'
            && $call->meta === ['asked' => 2, 'found' => 1]);
    }
}
