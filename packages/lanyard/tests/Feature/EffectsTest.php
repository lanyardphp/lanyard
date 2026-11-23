<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Lanyard\Clients\Clients;
use Lanyard\Models\AccessToken;
use Lanyard\Models\AuthCode;
use Lanyard\Models\Client;
use Lanyard\Models\RefreshToken;
use Lanyard\Signals\Effects;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a received event does (Lanyard\Signals\Effects, handoff 4, assumed
 * choice 31): a compromised credential, a disabled account or a revoked
 * session signs the person out everywhere, every host session, IdP session
 * and token of theirs; a verification, or any other type, touches nobody.
 */
final class EffectsTest extends TestCase
{
    use SignsIn;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*.example/backchannel' => Http::response(status: 204)]);
    }

    #[DataProvider('signingOut')]
    public function test_it_signs_the_person_out_everywhere_and_revokes_every_code_and_token_of_theirs(string $type): void
    {
        $app = $this->registerApp('app');
        $otherApp = $this->registerApp('other-app');
        app(Clients::class)->setRefreshTokens($app, true);
        $ada = User::fixture('Ada');

        $this->host()->signIn($ada);
        $here = $this->signInTo($otherApp);
        $rotated = $this->refresh($app, (string) $this->redeem($app, $this->codeFor($app))->assertOk()->json('refresh_token'))->assertOk()->json('refresh_token');
        $this->host()->signIn($ada);
        $elsewhere = $this->signInTo($otherApp);
        $this->codeFor($app);
        $this->host()->signIn(User::fixture('Grace'));
        $grace = $this->signInTo($app);

        app(Effects::class)->apply($type, (string) $ada->getAuthIdentifier());

        $this->assertEqualsCanonicalizing([$here['sid'], $elsewhere['sid']], $this->logoutTokenSids($otherApp));
        $this->assertCount(1, $this->logoutTokenSids($app));
        $this->assertSame(1, DB::table('lanyard_sessions')->whereNull('ended_at')->count(), 'Only Grace\'s IdP session is left.');

        foreach ([AuthCode::class, AccessToken::class, RefreshToken::class] as $model) {
            $this->assertFalse($model::query()->where('user_id', $ada->getAuthIdentifier())->where('revoked', false)->exists(), "Every {$model} of Ada's is revoked.");
        }

        $this->refresh($app, (string) $rotated)->assertStatus(400)->assertJson(['error' => 'invalid_grant']);
        $this->withToken($grace['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
    }

    /** @return iterable<string, array{string}> */
    public static function signingOut(): iterable
    {
        yield 'credential compromise' => [Effects::CREDENTIAL_COMPROMISE];
        yield 'account disabled' => [Effects::ACCOUNT_DISABLED];
        yield 'session revoked' => [Effects::SESSION_REVOKED];
    }

    #[DataProvider('touchingNobody')]
    public function test_a_verification_or_any_other_type_touches_nobody(string $type): void
    {
        $app = $this->registerApp('app');
        $ada = User::fixture('Ada');
        $this->host()->signIn($ada);
        $tokens = $this->signInTo($app);

        app(Effects::class)->apply($type, (string) $ada->getAuthIdentifier());

        $this->withToken($tokens['access_token'])->getJson(route('lanyard.userinfo'))->assertOk();
        $this->assertSame([], $this->logoutTokenSids($app));
        $this->assertSame(1, DB::table('lanyard_sessions')->whereNull('ended_at')->count());
    }

    /** @return iterable<string, array{string}> */
    public static function touchingNobody(): iterable
    {
        yield 'verification' => [Effects::VERIFICATION];
        yield 'credential change' => ['https://schemas.openid.net/secevent/caep/event-type/credential-change'];
        yield 'anything else' => ['https://vendor.example/event/other'];
    }

    public function test_each_type_says_what_it_does(): void
    {
        $effects = app(Effects::class);

        foreach ([Effects::CREDENTIAL_COMPROMISE, Effects::ACCOUNT_DISABLED, Effects::SESSION_REVOKED] as $type) {
            $this->assertTrue($effects->signsOut($type));
            $this->assertSame('signs the person out everywhere: their host sessions, IdP sessions and tokens', $effects->describe($type));
        }

        $this->assertFalse($effects->signsOut(Effects::VERIFICATION));
        $this->assertSame('acknowledged: it checks the stream, and touches nobody', $effects->describe(Effects::VERIFICATION));
        $this->assertFalse($effects->signsOut('https://vendor.example/event/other'));
        $this->assertSame('accepted, with no effect', $effects->describe('https://vendor.example/event/other'));
    }

    /** @return TestResponse<Response> */
    private function refresh(Client $client, string $refreshToken): TestResponse
    {
        return $this->post(route('lanyard.token'), [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $client->id,
            'client_secret' => $this->secretOf($client->name),
        ]);
    }
}
