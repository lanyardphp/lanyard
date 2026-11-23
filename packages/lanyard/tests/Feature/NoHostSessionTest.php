<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Models\AuthCode;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\Fixtures\User;
use Lanyard\Tests\SignsIn;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * A browser whose guard has a user the host has no session for (the user
 * changed without a sign in: an impersonation, Auth::setUser()) gets
 * login_required, silent or not: no step-up the host offers would give it
 * a session to vouch for, so asking for one would only send it round.
 */
final class NoHostSessionTest extends TestCase
{
    use SignsIn;

    /** @param  array<string, string>  $parameters */
    #[TestWith([[]])]
    #[TestWith([['prompt' => 'none']])]
    #[TestWith([['max_age' => '0']])]
    public function test_a_signed_in_user_the_host_has_no_session_for_gets_login_required(array $parameters): void
    {
        $client = $this->registerApp('app');
        $this->actingAs(User::fixture());

        $response = $this->get(route('lanyard.authorize', [
            'response_type' => 'code',
            'client_id' => $client->id,
            'redirect_uri' => $client->redirect_uris[0],
            'scope' => 'openid',
            'state' => 'the-state',
            'code_challenge' => Base64Url::encode(hash('sha256', self::VERIFIER, true)),
            'code_challenge_method' => 'S256',
            ...$parameters,
        ]));

        $response->assertRedirectContains('https://app.example/callback?')->assertRedirectContains('error=login_required');
        $this->assertSame(0, AuthCode::query()->count());
        $this->assertNull(session('url.intended'));
    }
}
