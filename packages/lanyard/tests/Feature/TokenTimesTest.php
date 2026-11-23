<?php

namespace Lanyard\Tests\Feature;

use Lanyard\Signing\Tokens;
use Lanyard\Tests\PremadeSigningKeys;
use Lanyard\Tests\TestCase;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;

/**
 * ID and logout tokens are dated by Laravel's clock, as the host's auth_time
 * is: a host that fakes the time (travel() in its tests) gets tokens that
 * agree with it.
 */
class TokenTimesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        PremadeSigningKeys::install();
        $this->travel(1)->hour();
    }

    public function test_an_id_token_is_issued_and_expires_on_laravels_clock(): void
    {
        $token = $this->parse(app(Tokens::class)->idToken('client-1', 'subject-1', 'sid-1', [], [
            'acr' => 'aal1', 'amr' => ['pwd'], 'auth_time' => now()->getTimestamp(),
        ]));

        $this->assertSame(now()->getTimestamp(), $token->claims()->get('iat')->getTimestamp());
        $this->assertSame(now()->getTimestamp() + config('lanyard.id_token_ttl'), $token->claims()->get('exp')->getTimestamp());
    }

    public function test_a_logout_token_is_issued_and_expires_on_laravels_clock(): void
    {
        $token = $this->parse(app(Tokens::class)->logoutToken('client-1', 'subject-1', 'sid-1', 'delivery-1'));

        $this->assertSame(now()->getTimestamp(), $token->claims()->get('iat')->getTimestamp());
        $this->assertSame(now()->getTimestamp() + config('lanyard.logout_token_ttl'), $token->claims()->get('exp')->getTimestamp());
    }

    private function parse(string $jwt): UnencryptedToken
    {
        if ($jwt === '') {
            $this->fail('No token.');
        }

        $token = (new Parser(new JoseEncoder))->parse($jwt);
        $this->assertInstanceOf(UnencryptedToken::class, $token);

        return $token;
    }
}
