<?php

namespace Lanyard\Tests\Feature;

use Closure;
use Illuminate\Support\Facades\DB;
use Lanyard\Access\Assignments;
use Lanyard\Access\ClientAccess;
use Lanyard\Access\Groups;
use Lanyard\Access\Members;
use Lanyard\Clients\Clients;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Security\Secrets;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every code redemption, with openid or without, holds only while its IdP
 * session lives, its user and client are still there and the user may still
 * use the client (Redemptions). A refusal leaves nothing live from the code,
 * the refresh token stored with its access token included.
 */
final class RedemptionsTest extends TestCase
{
    use SignsIn;

    private Client $client;

    private User $ada;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = $this->registerApp('app');
        $this->ada = User::fixture('Ada');
        $this->host()->signIn($this->ada);
        app(Clients::class)->setRefreshTokens($this->client, true);
    }

    /** @param  Closure(self): mixed  $change  what happens between the code and the token */
    #[DataProvider('refusals')]
    public function test_a_refused_redemption_leaves_no_live_token_from_the_code(Closure $change, bool $openid): void
    {
        $code = $openid ? $this->codeFor($this->client) : $this->codeWithoutOpenid();

        $change($this);

        $this->redeem($this->client, $code)->assertBadRequest()->assertJson(['error' => 'invalid_grant']);
        $this->assertTrue(AccessToken::query()->exists(), 'League stored the access token before the redemption was refused.');
        $this->assertTrue(RefreshToken::query()->exists(), 'And the refresh token.');
        $this->assertFalse(AccessToken::query()->where('revoked', false)->exists());
        $this->assertFalse(RefreshToken::query()->where('revoked', false)->exists());
    }

    /** @return iterable<string, array{Closure(self): mixed, bool}> */
    public static function refusals(): iterable
    {
        $changes = [
            'the session ended' => fn (self $test) => $test->host()->endTheHostsWay(),
            'the user is gone' => fn (self $test) => $test->ada->delete(),
            // Clients::find() refuses a revoked client before league stores
            // anything, so it's revoked while the redemption is under way.
            'the client is revoked' => fn (self $test) => AccessToken::created(fn () => $test->client->forceFill(['revoked' => true])->save()),
            'access is lost' => fn (self $test) => app(Assignments::class)->setAccess($test->client, ClientAccess::Assigned, null),
            // Raised after the code was issued at the weakest level, while
            // "apply now" runs say, which revokes codes only before it.
            'the client\'s minimum is raised' => fn (self $test) => app(Clients::class)->setMinimumAcr($test->client, 'high', null),
            'a group\'s minimum is raised' => function (self $test) {
                app(Groups::class)->create('devs', null, null);
                app(Members::class)->add('devs', $test->ada->email, null, null);
                app(Groups::class)->setMinimumAcr('devs', 'high', null);
            },
            'the provider\'s minimum is raised' => fn () => config(['lanyard.minimum_acr' => 'high']),
        ];

        foreach ($changes as $name => $change) {
            yield "{$name}, with openid" => [$change, true];
            yield "{$name}, without openid" => [$change, false];
        }
    }

    /**
     * The minimums are held against the level the session met, not the ID
     * token's acr: an app asking for the weakest level as essential gets
     * that acr back from a session that met a higher minimum, and redeems.
     */
    public function test_a_code_from_a_session_that_met_the_minimum_redeems_whatever_acr_the_app_asked_for(): void
    {
        app(Clients::class)->setMinimumAcr($this->client, 'high', null);
        $this->host()->signIn($this->ada, 'high');
        $location = (string) $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $this->client->id,
            'redirect_uri' => $this->client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'claims' => json_encode(['id_token' => ['acr' => ['essential' => true, 'values' => ['low']]]]),
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertIsString($query['code'] ?? null);

        $idToken = $this->redeem($this->client, $query['code'])->assertOk()->json('id_token');

        $this->assertSame('low', $this->claim($idToken, 'acr'));
    }

    public function test_a_code_without_openid_redeems_an_access_token_and_signs_nobody_in(): void
    {
        $tokens = $this->redeem($this->client, $this->codeWithoutOpenid())->assertOk()->json();

        $this->assertArrayHasKey('access_token', $tokens);
        $this->assertArrayNotHasKey('id_token', $tokens);
        $this->assertFalse(DB::table('lanyard_grants')->exists());
        $this->assertFalse(DB::table('lanyard_session_clients')->exists());
    }

    /**
     * A code for the signed-in person without the openid scope, as
     * requests for a resource issue: the authorize endpoint's code and row,
     * with openid taken out of both.
     */
    private function codeWithoutOpenid(): string
    {
        $secrets = app(Secrets::class);
        $code = $this->codeFor($this->client);
        $payload = [...json_decode($secrets->decrypt(Secrets::AUTH_CODES, $code), true), 'scopes' => ['email']];
        AuthCode::query()->whereKey($payload['auth_code_id'])->sole()->forceFill(['scopes' => ['email']])->save();

        return $secrets->encrypt(Secrets::AUTH_CODES, (string) json_encode($payload));
    }
}
