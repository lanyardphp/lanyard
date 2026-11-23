<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClaimGroups;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Access\Models\ClientClaimGroup;
use Lanyard\Access\Models\Group;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Contracts\ClaimsResolver;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;

/**
 * The groups claim (handoff 3, assumed choice 15): with the groups scope, the
 * names of the person's live groups among those the client may see, which
 * are the groups named for it (ClaimGroups), held by ID, or, when none are,
 * the groups assigned to it now; from userinfo by scope, and in the ID token
 * or userinfo when asked for by name, only to a client registered for the
 * scope. The commands' side is in ClientSettingsCommandTest.
 */
final class GroupsClaimTest extends TestCase
{
    use SignsIn;

    private const array SCOPES = ['openid', 'email', 'profile', 'groups'];

    private Client $client;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->client = $this->register('app', self::SCOPES);
        $this->ada = User::fixture('Ada');

        foreach (['contractors', 'ops', 'sales', 'staff'] as $group) {
            app(Groups::class)->create($group, null, null);
        }

        foreach (['contractors', 'ops', 'staff'] as $group) {
            app(Assignments::class)->assignGroup($this->client, $group, null, null);
        }

        app(Members::class)->add('staff', $this->ada->email, null, null);
        app(Members::class)->add('sales', $this->ada->email, null, null);
        app(Members::class)->add('contractors', $this->ada->email, '+30 minutes', null);
        $this->host()->signIn($this->ada);
    }

    public function test_with_the_groups_scope_userinfo_lists_the_persons_live_groups_assigned_to_the_app_and_the_id_token_none_unasked(): void
    {
        [$idToken, $userinfo] = $this->claimsGiven($this->client);

        $this->assertSame(['contractors', 'staff'], $userinfo['groups'] ?? null, 'Never sales, which isn\'t assigned to the app, nor ops, which Ada isn\'t in.');
        $this->assertArrayNotHasKey('groups', $idToken);
    }

    public function test_an_expired_membership_is_never_listed(): void
    {
        $this->travel(1799)->seconds();
        $this->assertSame(['contractors', 'staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);

        $this->travel(1)->second();
        $this->assertSame(['staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);
    }

    public function test_a_group_whose_assignment_expired_is_no_longer_the_apps_to_see(): void
    {
        app(Assignments::class)->assignGroup($this->client, 'sales', '+30 minutes', null);

        $this->travel(1799)->seconds();
        $this->assertSame(['contractors', 'sales', 'staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);

        $this->travel(1)->second();
        $this->assertSame(['staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);
    }

    public function test_with_groups_named_for_its_claim_the_app_sees_only_those_assigned_or_not(): void
    {
        app(ClaimGroups::class)->set($this->client, ['sales', 'ops'], null);

        $this->assertSame(['sales'], $this->claimsGiven($this->client)[1]['groups'] ?? null, 'Never staff or contractors, assigned but not named.');
    }

    public function test_a_named_membership_that_expired_is_never_listed(): void
    {
        app(ClaimGroups::class)->set($this->client, ['contractors'], null);
        $this->travel(1800)->seconds();

        $this->assertArrayNotHasKey('groups', $this->claimsGiven($this->client)[1]);
    }

    public function test_a_rename_keeps_the_group_and_the_name_it_goes_by_and_a_changed_name_is_the_one_sent(): void
    {
        app(ClaimGroups::class)->set($this->client, ['staff'], null);

        app(Groups::class)->rename('staff', 'Everyone on staff', null);
        $this->assertSame(['staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null, 'A rename changes the display name, never the name the claim sends.');

        Group::query()->where('name', 'staff')->update(['name' => 'crew']);
        $this->assertSame(['crew'], $this->claimsGiven($this->client)[1]['groups'] ?? null, 'Held by ID: the group\'s name as it is now.');
    }

    public function test_a_deleted_group_is_gone_and_one_made_again_with_its_name_isnt_the_apps_to_see(): void
    {
        app(ClaimGroups::class)->set($this->client, ['staff', 'sales'], null);

        app(Groups::class)->delete('sales', null);
        $this->assertSame(['staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);
        $this->assertSame(['staff'], app(ClaimGroups::class)->of($this->client)->pluck('name')->all());

        app(Groups::class)->create('sales', null, null);
        app(Members::class)->add('sales', $this->ada->email, null, null);
        $this->assertSame(['staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);
    }

    /**
     * Naming groups is the client's setting, not its rows: deleting the last
     * one it names leaves it seeing none of the groups the operator kept
     * from it, until its list is cleared (--claim-groups=none).
     */
    public function test_once_its_last_named_group_is_deleted_the_app_sees_none_until_its_list_is_cleared(): void
    {
        app(ClaimGroups::class)->set($this->client, ['sales'], null);

        app(Groups::class)->delete('sales', null);

        $this->assertSame(0, ClientClaimGroup::query()->count());
        $this->assertNull($this->claimsGiven($this->client)[1]['groups'] ?? null);

        app(ClaimGroups::class)->set($this->client, [], null);
        $this->assertSame(['contractors', 'staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);
    }

    public function test_without_the_groups_scope_there_is_no_claim(): void
    {
        [$idToken, $userinfo] = $this->claimsGiven($this->client, ['scope' => 'openid email profile']);

        $this->assertArrayNotHasKey('groups', $idToken);
        $this->assertArrayNotHasKey('groups', $userinfo);
        $this->assertSame($this->ada->email, $userinfo['email']);
    }

    public function test_asked_for_by_name_the_claim_goes_in_the_id_token_or_from_userinfo_whatever_the_scopes(): void
    {
        [$idToken, $userinfo] = $this->claimsGiven($this->client, ['scope' => 'openid', 'claims' => json_encode(['id_token' => ['groups' => null]], JSON_THROW_ON_ERROR)]);
        $this->assertSame(['contractors', 'staff'], $idToken['groups'] ?? null);
        $this->assertArrayNotHasKey('groups', $userinfo);

        [$idToken, $userinfo] = $this->claimsGiven($this->client, ['scope' => 'openid', 'claims' => json_encode(['userinfo' => ['groups' => null]], JSON_THROW_ON_ERROR)]);
        $this->assertArrayNotHasKey('groups', $idToken);
        $this->assertSame(['contractors', 'staff'], $userinfo['groups'] ?? null);
    }

    public function test_a_client_not_registered_for_the_groups_scope_gets_no_claim_even_asked_for_by_name(): void
    {
        $client = $this->register('limited', ['openid', 'email', 'profile']);
        app(Assignments::class)->assignGroup($client, 'staff', null, null);
        $asked = ['groups' => ['essential' => true]];

        [$idToken, $userinfo] = $this->claimsGiven($client, ['scope' => 'openid email profile groups', 'claims' => json_encode(['id_token' => $asked, 'userinfo' => $asked], JSON_THROW_ON_ERROR)]);

        $this->assertArrayNotHasKey('groups', $idToken);
        $this->assertArrayNotHasKey('groups', $userinfo);
        $this->assertSame($this->ada->email, $userinfo['email']);
    }

    public function test_someone_in_none_of_the_groups_the_app_sees_gets_no_claim_rather_than_an_empty_one(): void
    {
        $bob = User::fixture('Bob');
        app(Members::class)->add('sales', $bob->email, null, null);
        app(Assignments::class)->assignPerson($this->client, $bob->email, null, null);
        $this->host()->signIn($bob);

        $asked = json_encode(['id_token' => ['groups' => null]], JSON_THROW_ON_ERROR);
        [$idToken, $userinfo] = $this->claimsGiven($this->client, ['claims' => $asked]);

        $this->assertArrayNotHasKey('groups', $idToken);
        $this->assertArrayNotHasKey('groups', $userinfo);
    }

    public function test_a_groups_claim_from_the_hosts_resolver_is_replaced_by_the_groups_the_app_may_see(): void
    {
        $this->app->bind(ClaimsResolver::class, fn () => new class implements ClaimsResolver
        {
            public function claims(Authenticatable $user, Client $client, array $scopes): array
            {
                return ['groups' => ['payroll', 'board']];
            }
        });

        $this->assertSame(['contractors', 'staff'], $this->claimsGiven($this->client)[1]['groups'] ?? null);

        app(ClaimGroups::class)->set($this->client, ['ops'], null);
        $this->assertArrayNotHasKey('groups', $this->claimsGiven($this->client)[1]);
    }

    public function test_discovery_lists_the_groups_scope_and_claim(): void
    {
        $discovery = $this->getJson('/.well-known/openid-configuration')->assertOk();

        $this->assertContains('groups', $discovery->json('scopes_supported'));
        $this->assertContains('groups', $discovery->json('claims_supported'));
    }

    public function test_naming_groups_replaces_those_named_exactly_by_id_and_none_names_none(): void
    {
        $operator = (string) User::fixture('Op')->getKey();
        $id = fn (string $name) => Group::query()->where('name', $name)->sole()->id;
        Event::fake([AccessChanged::class]);

        app(ClaimGroups::class)->set($this->client, ['staff', 'sales', 'staff'], $operator);
        app(ClaimGroups::class)->set($this->client, ['sales', 'ops'], null);
        app(ClaimGroups::class)->set($this->client, ['ops', 'sales'], null);
        $this->assertSame(['ops', 'sales'], app(ClaimGroups::class)->of($this->client)->pluck('name')->all());
        $this->assertEqualsCanonicalizing([$id('ops'), $id('sales')], ClientClaimGroup::query()->where('client_id', $this->client->id)->pluck('group_id')->all());

        app(ClaimGroups::class)->set($this->client, [], $operator);
        $this->assertSame(0, ClientClaimGroup::query()->count());

        $changed = fn (string $change, string $group, ?string $actor) => new AccessChanged($change, null, $actor, ['client_id' => $this->client->id, 'group_id' => $id($group), 'group' => $group]);
        $this->assertEqualsCanonicalizing([
            $changed(AccessChanged::CLAIM_GROUP_ADDED, 'staff', $operator),
            $changed(AccessChanged::CLAIM_GROUP_ADDED, 'sales', $operator),
            $changed(AccessChanged::CLAIM_GROUP_ADDED, 'ops', null),
            $changed(AccessChanged::CLAIM_GROUP_REMOVED, 'staff', null),
            $changed(AccessChanged::CLAIM_GROUP_REMOVED, 'ops', $operator),
            $changed(AccessChanged::CLAIM_GROUP_REMOVED, 'sales', $operator),
        ], Event::dispatched(AccessChanged::class)->flatten()->all());
    }

    public function test_naming_a_group_that_doesnt_exist_is_refused_naming_it_and_changes_nothing(): void
    {
        app(ClaimGroups::class)->set($this->client, ['staff'], null);

        try {
            app(ClaimGroups::class)->set($this->client, ['ops', 'qa', 'interns'], null);
            $this->fail('Not refused.');
        } catch (ValidationException $refusal) {
            $this->assertSame(['claim_groups' => ['There is no group "qa" (claim_groups).', 'There is no group "interns" (claim_groups).']], $refusal->errors());
        }

        $this->assertSame(['staff'], app(ClaimGroups::class)->of($this->client)->pluck('name')->all());
    }

    /** @param  list<string>  $scopes */
    private function register(string $name, array $scopes): Client
    {
        return app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: $name,
            redirectUris: ["https://{$name}.example/callback"],
            scopes: $scopes,
            secret: $this->secretOf($name),
            access: ClientAccess::Assigned,
        ));
    }

    /**
     * Signed in to the client: the claims of its ID token, and what userinfo
     * answers with its access token.
     *
     * @phpstan-impure
     *
     * @param  array<string, string>  $parameters  the authorize request's, on top of the groups scope and the others
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function claimsGiven(Client $client, array $parameters = []): array
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => implode(' ', self::SCOPES),
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query, $location);

        $tokens = $this->post(route('lanyard.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => $client->redirect_uris[0],
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
            'code_verifier' => self::VERIFIER,
        ])->assertOk();

        $idToken = (new Parser(new JoseEncoder))->parse($tokens->json('id_token'));
        $this->assertInstanceOf(UnencryptedToken::class, $idToken);

        return [$idToken->claims()->all(), $this->withToken((string) $tokens->json('access_token'))->getJson(route('lanyard.userinfo'))->assertOk()->json()];
    }
}
