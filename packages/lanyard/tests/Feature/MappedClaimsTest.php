<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Events\AccessChanged;
use Lanyard\Clients\ClientRegistrations;
use Lanyard\Clients\Clients;
use Lanyard\Models\Client;
use Lanyard\Subjects\Subjects;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\Fixtures\UserShowingLittle;
use Lanyard\Tests\Fixtures\UserWithProfile;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Claims a client maps to paths on the host's user model (handoff 3,
 * assumed choice 14): released with the profile scope, from userinfo by
 * scope and in the ID token or userinfo when asked for by name, and only to
 * a client registered for profile; refused when the map is set, and every
 * claim checked again when it's read. The commands' side is in
 * ClientSettingsCommandTest.
 */
final class MappedClaimsTest extends TestCase
{
    use SignsIn;

    /** By name, as byName() compares them. */
    private const array MAP = [
        'cost_center' => 'profile.finance.cost_center',
        'department' => 'profile.department',
        'initials' => 'initials',
        'languages' => 'profile.languages',
        'work_email' => 'email',
    ];

    private const array RELEASED = [
        'cost_center' => 42,
        'department' => 'Engines',
        'initials' => 'AL',
        'languages' => ['en', 'fr'],
        'work_email' => 'ada@example.test',
    ];

    private const string MODEL = UserWithProfile::class;

    private Client $client;

    private UserWithProfile $ada;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', UserWithProfile::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
        $this->ada = UserWithProfile::fixture('Ada Lovelace');
        $this->ada->forceFill([
            'email' => 'ada@example.test',
            'profile' => ['department' => 'Engines', 'languages' => ['en', 'fr'], 'finance' => ['cost_center' => 42]],
            'note' => 'Not for the apps.',
        ])->save();
        $this->host()->signIn($this->ada);
    }

    public function test_with_profile_userinfo_has_every_mapped_claim_and_the_id_token_none_unasked(): void
    {
        app(Clients::class)->mapClaims($this->client, self::MAP, null);

        [$idToken, $userinfo] = $this->claimsGiven($this->client);

        $this->assertSame(self::RELEASED, self::byName(array_intersect_key($userinfo, self::MAP)));
        $this->assertSame([], array_intersect_key($idToken, self::MAP));
        $this->assertSame('Ada Lovelace', $userinfo['name'], 'The standard claims go as they did.');
    }

    public function test_each_mapped_claim_asked_for_by_name_goes_in_the_id_token_or_from_userinfo_whatever_the_scopes(): void
    {
        app(Clients::class)->mapClaims($this->client, self::MAP, null);
        $asked = array_fill_keys(array_keys(self::MAP), null);

        [$idToken, $userinfo] = $this->claimsGiven($this->client, ['scope' => 'openid', 'claims' => json_encode(['id_token' => $asked], JSON_THROW_ON_ERROR)]);
        $this->assertSame(self::RELEASED, self::byName(array_intersect_key($idToken, self::MAP)));
        $this->assertSame([], array_intersect_key($userinfo, self::MAP));

        [$idToken, $userinfo] = $this->claimsGiven($this->client, ['scope' => 'openid', 'claims' => json_encode(['userinfo' => $asked], JSON_THROW_ON_ERROR)]);
        $this->assertSame([], array_intersect_key($idToken, self::MAP));
        $this->assertSame(self::RELEASED, self::byName(array_intersect_key($userinfo, self::MAP)));
    }

    public function test_without_the_profile_scope_userinfo_has_no_mapped_claim(): void
    {
        app(Clients::class)->mapClaims($this->client, self::MAP, null);

        [, $userinfo] = $this->claimsGiven($this->client, ['scope' => 'openid email']);

        $this->assertSame([], array_intersect_key($userinfo, self::MAP));
        $this->assertSame('ada@example.test', $userinfo['email']);
    }

    public function test_a_client_not_registered_for_profile_gets_no_mapped_claim_even_asked_for_by_name(): void
    {
        $client = app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'limited',
            redirectUris: ['https://limited.example/callback'],
            scopes: ['openid', 'email'],
            secret: $this->secretOf('limited'),
            access: ClientAccess::Everyone,
            claimMap: self::MAP,
        ));
        $asked = array_fill_keys(array_keys(self::MAP), ['essential' => true]);

        [$idToken, $userinfo] = $this->claimsGiven($client, ['scope' => 'openid email', 'claims' => json_encode(['id_token' => $asked, 'userinfo' => $asked], JSON_THROW_ON_ERROR)]);

        $this->assertSame([], array_intersect_key($idToken, self::MAP));
        $this->assertSame([], array_intersect_key($userinfo, self::MAP));
        $this->assertSame('ada@example.test', $userinfo['email']);
    }

    public function test_an_empty_value_or_one_that_is_neither_a_scalar_nor_a_list_of_scalars_is_left_out(): void
    {
        $this->ada->forceFill(['profile' => [
            'department' => '',
            'languages' => [],
            'finance' => ['cost_center' => null],
            'address' => ['city' => 'London'],
            'tags' => ['engines', ['nested']],
            'remote' => false,
        ]])->save();
        app(Clients::class)->mapClaims($this->client, [
            ...self::MAP,
            'nowhere' => 'profile.finance.nowhere',
            'home' => 'profile.address',
            'tags' => 'profile.tags',
            'remote' => 'profile.remote',
            'joined' => 'created_at',
        ], null);

        [, $userinfo] = $this->claimsGiven($this->client);

        $this->assertSame(['initials' => 'AL', 'remote' => false, 'work_email' => 'ada@example.test'], self::byName(array_diff_key($userinfo, array_flip(['sub', 'email', 'email_verified', 'name', 'updated_at']))));
    }

    /**
     * A map stored without the checks (by hand, or before the model hid an
     * attribute) still releases nothing it couldn't be set to: each claim is
     * checked again on the person's model when it's read, a segment at a
     * time, and an accessor's value is checked too. A protocol claim's name
     * replaces nothing.
     */
    public function test_each_claim_is_checked_again_when_it_is_read(): void
    {
        $manager = UserWithProfile::fixture('Charles Babbage');
        $manager->forceFill(['note' => 'Not for the apps either.'])->save();
        $this->ada->forceFill(['manager_id' => $manager->id])->save();
        app(Clients::class)->mapClaims($this->client, ['boss' => 'boss', 'colleagues' => 'colleagues'], null);
        $refused = [
            'note' => 'note',
            'hint' => 'recoveryHint',
            'vault' => '_vault_code',
            'password' => 'password',
            'remember' => 'remember_token',
            'manager' => 'manager',
            'manager_note' => 'manager.note',
            'every_language' => 'profile.*',
            'first_name' => 'name.first',
            'Mixed' => 'email',
            'sub' => 'email',
            'acr' => 'name',
        ];
        $this->client->forceFill(['claim_map' => [...$this->client->claim_map ?? [], ...$refused]])->save();
        $asked = array_fill_keys(['boss', 'colleagues', ...array_keys($refused)], null);

        [$idToken, $userinfo] = $this->claimsGiven($this->client, ['claims' => json_encode(['id_token' => $asked, 'userinfo' => $asked], JSON_THROW_ON_ERROR)]);

        $this->assertSame(['sub', 'acr'], array_keys(array_intersect_key($idToken, $asked)));
        $this->assertSame($this->subjectOf($this->client), $idToken['sub']);
        $this->assertSame('low', $idToken['acr']);
        $this->assertSame(['sub'], array_keys(array_intersect_key($userinfo, $asked)));
        $this->assertSame($this->subjectOf($this->client), $userinfo['sub']);
    }

    public function test_mapped_claims_are_not_listed_in_discovery(): void
    {
        app(Clients::class)->mapClaims($this->client, self::MAP, null);

        $this->assertSame([], array_intersect(array_keys(self::MAP), $this->getJson('/.well-known/openid-configuration')->json('claims_supported')));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusals(): iterable
    {
        $model = self::MODEL;
        $refused = fn (string $name, string $path, string $why) => [[$name => $path], "The claim \"{$name}\" can't be mapped to \"{$path}\" (claims): {$why}."];

        yield 'a hidden attribute' => $refused('private_note', 'note', "\"note\" is hidden on {$model}");

        foreach (['recovery_hint', 'recoveryHint', 'RecoveryHint', 'recoveryhint', '_recovery_hint', 'vault_code', 'vaultCode', '_vault_code', 'VAULT_CODE'] as $spelling) {
            yield "a hidden accessor spelt {$spelling}" => $refused('leak', $spelling, "\"{$spelling}\" is hidden on {$model}");
        }
        yield 'a hidden attribute two hops deep' => $refused('managers_note', 'manager.manager.note', "\"manager\" is a relation of {$model}, and a path never goes through one");
        yield 'a path ending on a model' => $refused('boss', 'manager', "\"manager\" is a relation of {$model}, and a path never goes through one");
        yield 'a "*"' => $refused('languages', 'profile.*', 'a path has no "*"');
        yield 'a "*" first' => $refused('anything', '*', 'a path has no "*"');
        yield 'an empty segment' => $refused('department', 'profile..department', 'a path has no empty segment');
        yield 'neither an attribute nor an accessor' => $refused('nick', 'nickname', "\"nickname\" is neither an attribute nor an accessor of {$model}");
        yield 'into what no array or JSON cast gives' => $refused('first_name', 'name.first', "a path goes on only into an array or JSON cast, and \"name\" isn't one on {$model}");
        yield 'into an accessor' => $refused('initial', 'initials.0', "a path goes on only into an array or JSON cast, and \"initials\" isn't one on {$model}");

        foreach (['sub', 'iss', 'aud', 'exp', 'nbf', 'iat', 'jti', 'nonce', 'acr', 'amr', 'auth_time', 'azp', 'at_hash', 'c_hash', 's_hash', 'sid',
            'email', 'email_verified', 'name', 'locale', 'updated_at', 'address', 'phone_number', 'phone_number_verified',
            '_claim_names', '_claim_sources', 'events', 'cnf', 'scope', 'client_id', 'groups'] as $name) {
            yield "the protocol name {$name}" => $refused($name, 'email', 'it is a registered, protocol or standard claim');
        }

        foreach (['Department', 'cost-center', '1st_language', 'département', str_repeat('a', 65), ''] as $name) {
            yield "the name \"{$name}\"" => $refused($name, 'email', 'a claim\'s name is 1 to 64 lowercase letters, digits and underscores, starting with a letter');
        }
    }

    /** @param  array<string, string>  $map */
    #[DataProvider('refusals')]
    public function test_a_map_is_refused_when_it_is_set_and_nothing_is_stored(array $map, string $refusal): void
    {
        app(Clients::class)->mapClaims($this->client, ['department' => 'profile.department'], null);

        foreach ($this->waysToSet($map) as $how => $set) {
            $this->assertRefused($set, $refusal, $how);
        }

        $this->assertSame(['department' => 'profile.department'], $this->client->refresh()->claim_map);
        $this->assertFalse(Client::query()->where('name', 'mapped')->exists());
    }

    /** Never released, whether the model hides them or not: here it hides none. */
    public function test_a_password_remember_token_or_two_factor_secret_is_never_mapped_hidden_or_not(): void
    {
        config(['auth.providers.users.model' => User::class]);
        $this->assertSame([], (new User)->getHidden());

        foreach (['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'Password'] as $path) {
            foreach ($this->waysToSet(['secret' => $path]) as $how => $set) {
                $this->assertRefused($set, "The claim \"secret\" can't be mapped to \"{$path}\" (claims): \"{$path}\" is never released.", "{$path}, {$how}");
            }
        }
    }

    /** A model that lists what it shows ($visible) hides everything else. */
    public function test_an_attribute_the_model_doesnt_list_among_those_it_shows_is_refused(): void
    {
        config(['auth.providers.users.model' => UserShowingLittle::class]);
        $refusal = 'The claim "joined" can\'t be mapped to "created_at" (claims): "created_at" is hidden on '.UserShowingLittle::class.'.';

        foreach ($this->waysToSet(['joined' => 'created_at']) as $how => $set) {
            $this->assertRefused($set, $refusal, $how);
        }

        app(Clients::class)->mapClaims($this->client, ['department' => 'profile.department'], null);
        $this->assertSame(['department' => 'profile.department'], $this->client->refresh()->claim_map);
    }

    public function test_a_map_needs_the_guards_people_to_come_from_an_eloquent_model(): void
    {
        app(Clients::class)->mapClaims($this->client, ['department' => 'profile.department'], null);
        config(['auth.providers.users' => ['driver' => 'database', 'table' => 'users']]);
        $refusal = 'Mapped claims (claims) are read from an Eloquent user model, and the user provider of Lanyard\'s guard "web" (lanyard.guard) isn\'t Eloquent.';

        foreach ($this->waysToSet(['work_email' => 'email']) as $how => $set) {
            $this->assertRefused($set, $refusal, $how);
        }

        app(Clients::class)->mapClaims($this->client, ['department' => null], null);
        $this->assertSame([], $this->client->refresh()->claim_map, 'A claim can still be unmapped.');
    }

    public function test_mapping_changes_only_the_claims_named_and_says_so_once_each(): void
    {
        Event::fake([AccessChanged::class]);
        $clients = app(Clients::class);

        $clients->mapClaims($this->client, ['department' => 'profile.department', 'work_email' => 'email'], 'actor-id');
        $clients->mapClaims($this->client, ['department' => 'profile.department', 'initials' => 'initials', 'work_email' => null, 'never_mapped' => null], null);

        $this->assertSame(['department' => 'profile.department', 'initials' => 'initials'], self::byName($this->client->refresh()->claim_map ?? []));
        $changes = [];
        Event::assertDispatched(AccessChanged::class, function (AccessChanged $event) use (&$changes) {
            $changes[] = [$event->change, $event->userId, $event->actorId, $event->details];

            return true;
        });
        $this->assertSame([
            [AccessChanged::CLIENT_CLAIM_MAPPED, null, 'actor-id', ['client_id' => $this->client->id, 'claim' => 'department', 'path' => 'profile.department']],
            [AccessChanged::CLIENT_CLAIM_MAPPED, null, 'actor-id', ['client_id' => $this->client->id, 'claim' => 'work_email', 'path' => 'email']],
            [AccessChanged::CLIENT_CLAIM_MAPPED, null, null, ['client_id' => $this->client->id, 'claim' => 'initials', 'path' => 'initials']],
            [AccessChanged::CLIENT_CLAIM_MAPPED, null, null, ['client_id' => $this->client->id, 'claim' => 'work_email', 'path' => null]],
        ], $changes);
    }

    public function test_registering_a_client_again_keeps_its_map_unless_the_registration_gives_one(): void
    {
        $register = fn (?array $claimMap) => app(Clients::class)->register(app(ClientRegistrations::class)->make(
            name: 'app',
            redirectUris: ['https://app.example/callback'],
            id: $this->client->id,
            secret: $this->secretOf('app'),
            claimMap: $claimMap,
        ));
        app(Clients::class)->mapClaims($this->client, ['department' => 'profile.department'], null);

        $this->assertSame(['department' => 'profile.department'], $register(null)->claim_map);
        $this->assertSame(['work_email' => 'email'], $register(['work_email' => 'email'])->claim_map);
        $this->assertSame([], $register([])->claim_map);
    }

    /**
     * Every way to set a map: registering a new client with it, registering
     * the client again with it, and mapping its claims.
     *
     * @param  array<string, string>  $map
     * @return array<string, Closure(): mixed>
     */
    private function waysToSet(array $map): array
    {
        $registration = fn (string $name, ?string $id) => app(ClientRegistrations::class)->make(name: $name, redirectUris: ["https://{$name}.example/callback"], id: $id, secret: $this->secretOf($name), claimMap: $map);

        return [
            'registering a new client' => fn () => app(Clients::class)->register($registration('mapped', null)),
            'registering it again' => fn () => app(Clients::class)->register($registration('app', $this->client->id)),
            'mapping its claims' => fn () => app(Clients::class)->mapClaims($this->client, $map, null),
        ];
    }

    private function assertRefused(Closure $set, string $refusal, string $how): void
    {
        try {
            $set();
            $this->fail("{$how}: the map was taken.");
        } catch (ValidationException $exception) {
            $this->assertSame(['claims' => [$refusal]], $exception->errors(), $how);
        }
    }

    /**
     * Claims compared by name: MySQL keeps a JSON object's keys in an order
     * of its own, so a stored map, and the claims read through it, may come
     * back in another order there.
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private static function byName(array $claims): array
    {
        ksort($claims);

        return $claims;
    }

    private function subjectOf(Client $client): string
    {
        return app(Subjects::class)->of($client, $this->ada);
    }

    /**
     * The person signed in to the client: its ID token's claims, unverified
     * (the protocol suite proves the signatures), and userinfo's.
     *
     * @param  array<string, string>  $parameters
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function claimsGiven(Client $client, array $parameters = []): array
    {
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid email profile',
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
