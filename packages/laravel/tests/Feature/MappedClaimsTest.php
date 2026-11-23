<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Validation\ValidationException;
use Lanyard\Clients\Clients;
use Lanyard\Laravel\Tests\Fixtures\TwoFactorUser;
use Lanyard\Laravel\Tests\SignsIn;
use Lanyard\Laravel\Tests\TestCase;

/**
 * Claims mapped to laravel/fortify's two-factor secrets, on a user model
 * that uses its TwoFactorAuthenticatable and doesn't hide them, which
 * Fortify leaves to the host (handoff 3, assumed choice 14): refused when
 * the map is set, and released by no map stored without that check.
 */
final class MappedClaimsTest extends TestCase
{
    use SignsIn;

    private const array SECRETS = ['two_factor_secret', 'two_factor_recovery_codes'];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.providers.users.model', TwoFactorUser::class);
    }

    public function test_fortifys_two_factor_secrets_are_never_mapped_though_the_model_doesnt_hide_them(): void
    {
        $this->assertSame([], array_intersect(self::SECRETS, (new TwoFactorUser)->getHidden()));
        $client = $this->registerApp('app');

        foreach (self::SECRETS as $path) {
            try {
                app(Clients::class)->mapClaims($client, ['second_factor' => $path], null);
                $this->fail("{$path} was mapped.");
            } catch (ValidationException $exception) {
                $this->assertSame(['claims' => ["The claim \"second_factor\" can't be mapped to \"{$path}\" (claims): \"{$path}\" is never released."]], $exception->errors());
            }
        }

        $this->assertNull($client->refresh()->claim_map);
    }

    public function test_a_map_stored_without_the_check_releases_neither_secret(): void
    {
        $user = TwoFactorUser::fixture();
        $user->forceFill(['two_factor_secret' => 'the-secret', 'two_factor_recovery_codes' => '["a-recovery-code"]'])->save();
        $client = $this->registerApp('app');
        $client->forceFill(['claim_map' => ['secret' => 'two_factor_secret', 'codes' => 'two_factor_recovery_codes', 'work_email' => 'email']])->save();
        $this->signIn($user);

        $userinfo = $this->withToken($this->signInTo($client)['access_token'])->getJson(route('lanyard.userinfo'))->assertOk()->json();

        $this->assertSame($user->email, $userinfo['work_email']);
        $this->assertArrayNotHasKey('secret', $userinfo);
        $this->assertArrayNotHasKey('codes', $userinfo);
    }
}
