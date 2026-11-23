<?php

namespace Lanyard\Connect\Tests\Feature;

use Closure;
use Firebase\JWT\JWT;
use Lanyard\Connect\InvalidToken;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class IdTokenValidationTest extends TestCase
{
    #[Test]
    public function it_accepts_a_valid_id_token(): void
    {
        $idp = new FakeIdp;

        $claims = app(OidcClients::class)->for()->validateIdToken($idp->idToken(), 'the-nonce');

        $this->assertSame(['pairwise-sub-1', 'idp-session-1'], [$claims['sub'], $claims['sid']]);
    }

    #[Test]
    public function it_checks_the_times_on_laravels_clock(): void
    {
        $idp = new FakeIdp;
        $this->travel(1)->hour();
        $now = now()->getTimestamp();

        $claims = app(OidcClients::class)->for()->validateIdToken($idp->idToken(['iat' => $now, 'exp' => $now + 300, 'auth_time' => $now - 10]), 'the-nonce', 300);
        $this->assertSame($now, $claims['iat']);

        $this->assertThrows(
            fn () => app(OidcClients::class)->for()->validateIdToken($idp->idToken(['iat' => $now, 'exp' => $now + 300, 'auth_time' => $now - 400]), 'the-nonce', 300),
            InvalidToken::class,
            'The IdP did not verify you in the last 300 seconds.',
        );
        $this->assertThrows(
            fn () => app(OidcClients::class)->for()->validateIdToken($idp->idToken(['iat' => $now - 3600, 'exp' => $now + 300]), 'the-nonce'),
            InvalidToken::class,
            'Issued too long ago.',
        );

        $this->expectExceptionMessage('Signature or time check failed: Expired token');
        app(OidcClients::class)->for()->validateIdToken($idp->idToken(['iat' => time(), 'exp' => time() + 300]), 'the-nonce');
    }

    #[Test]
    public function it_counts_max_age_from_when_the_browser_was_sent_if_that_is_earlier(): void
    {
        $idp = new FakeIdp;
        $oidc = app(OidcClients::class)->for();
        $this->freezeSecond();
        $now = now()->getTimestamp();
        $verifiedAt = fn (int $authTime) => $idp->idToken(['iat' => $now, 'exp' => $now + 300, 'auth_time' => $authTime]);

        $this->assertSame($now - 430, $oidc->validateIdToken($verifiedAt($now - 430), 'the-nonce', 300, sentAt: $now - 400)['auth_time']);
        $this->assertSame($now - 330, $oidc->validateIdToken($verifiedAt($now - 330), 'the-nonce', 300, sentAt: $now)['auth_time']);

        $this->assertThrows(
            fn () => $oidc->validateIdToken($verifiedAt($now - 431), 'the-nonce', 300, sentAt: $now - 400),
            InvalidToken::class,
            'The IdP did not verify you in the last 300 seconds.',
        );
    }

    /** @param  Closure(FakeIdp): string  $token */
    #[Test]
    #[DataProvider('invalidIdTokens')]
    public function it_refuses_an_id_token(string $profile, Closure $token, string $reason): void
    {
        $idp = new FakeIdp(config: ['profile' => $profile]);

        $this->expectException(InvalidToken::class);
        $this->expectExceptionMessage($reason);

        app(OidcClients::class)->for()->validateIdToken($token($idp), 'the-nonce', 300);
    }

    /** @return iterable<string, array{string, Closure(FakeIdp): string, string}> */
    public static function invalidIdTokens(): iterable
    {
        foreach (['standard', 'lanyard'] as $profile) {
            yield "{$profile}: signed with HS256 under the public key" => [$profile, fn (FakeIdp $idp) => $idp->forged('HS256', $idp->idToken()), 'Only RS256 tokens are accepted.'];
            yield "{$profile}: unsigned (alg none)" => [$profile, fn (FakeIdp $idp) => $idp->forged('none', $idp->idToken()), 'Only RS256 tokens are accepted.'];
            yield "{$profile}: without iat" => [$profile, fn (FakeIdp $idp) => $idp->idToken(['iat' => null]), 'No issue time (iat).'];
        }

        yield 'with a bad signature' => ['standard', fn (FakeIdp $idp) => JWT::encode(['iss' => $idp->issuer], FakeIdp::keyPair(FakeIdp::KID)[0], 'RS256', FakeIdp::KID), 'Signature'];
        yield 'for another client' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['aud' => 'client-b']), 'Issued for another client.'];
        yield 'for several audiences without azp' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['aud' => [FakeIdp::CLIENT_ID, 'client-b']]), 'not the authorized party'];
        yield 'from another issuer' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['iss' => 'https://evil.example']), 'Issued by someone else.'];
        yield 'with the wrong nonce' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['nonce' => 'other-nonce']), 'The nonce does not match.'];
        yield 'without exp' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['exp' => null]), 'No expiry.'];
        yield 'issued too long ago' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['iat' => time() - 3600, 'exp' => time() + 60]), 'Issued too long ago.'];
        yield 'without a subject' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['sub' => null]), 'No subject.'];
        yield 'verified longer ago than max_age' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['auth_time' => time() - 600]), 'The IdP did not verify you in the last 300 seconds.'];
        yield 'with a malformed session ID' => ['standard', fn (FakeIdp $idp) => $idp->idToken(['sid' => 42]), 'Malformed session ID.'];
        yield 'that is a logout token' => ['standard', fn (FakeIdp $idp) => $idp->sign(['iss' => $idp->issuer], ['typ' => 'logout+jwt']), 'Not an ID token.'];
        yield 'signed with a key the provider does not publish' => ['standard', fn (FakeIdp $idp) => $idp->sign(['iss' => $idp->issuer], ['kid' => 'unknown']), 'Signed with a key the IdP does not publish.'];
    }
}
