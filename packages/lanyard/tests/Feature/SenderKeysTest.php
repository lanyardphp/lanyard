<?php

namespace Lanyard\Tests\Feature;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Http;
use Lanyard\Models\SignalSender;
use Lanyard\Signals\SenderKeys;
use Lanyard\Signals\Senders;
use Lanyard\Signals\UnusableJwks;
use Lanyard\Support\Base64Url;
use Lanyard\Tests\AnswersOverTheWire;
use Lanyard\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A signal sender's keys (SenderKeys): inline or from its JWKS URI, fetched
 * as every request of the IdP's own is, cached, and fetched again for an
 * unknown kid at most once a minute per sender, on Laravel's clock. RS256
 * for RSA keys, ES256 for EC P-256 ones; a JWKS holding a secret is refused.
 */
final class SenderKeysTest extends TestCase
{
    use AnswersOverTheWire;

    private const string URI = 'https://vendor.example/jwks';

    /** @var array<string, array{0: string, 1: array<string, string>}> by name: a private key in PEM and its public JWK */
    private static array $keyPairs = [];

    /** @var array<mixed> what the vendor's JWKS URI answers */
    private array $published = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['vendor.example/*' => fn () => Http::response($this->published)]);
    }

    public function test_an_inline_jwks_verifies_rs256_with_its_rsa_key_and_es256_with_its_ec_p256_key(): void
    {
        $sender = $this->inline(['keys' => [self::jwk('rsa', 'r1'), self::jwk('ec', 'e1')]]);

        $this->assertVerifies(app(SenderKeys::class)->find($sender, 'r1'), 'rsa', 'RS256');
        $this->assertVerifies(app(SenderKeys::class)->find($sender, 'e1'), 'ec', 'ES256');
        $this->assertNull(app(SenderKeys::class)->find($sender, 'unknown'));
        $this->assertNull(app(SenderKeys::class)->find($sender, null), 'Without a kid, only a sender with one key has a key to check with.');
        Http::assertNothingSent();
    }

    public function test_without_a_kid_a_sender_with_one_key_is_checked_with_it(): void
    {
        $this->assertVerifies(app(SenderKeys::class)->find($this->inline(['keys' => [self::jwk('rsa')]]), null), 'rsa', 'RS256');
    }

    public function test_a_jwks_uri_is_fetched_once_and_kept(): void
    {
        $this->published = ['keys' => [self::jwk('rsa', 'r1'), self::jwk('ec', 'e1')]];
        $sender = $this->atUri();

        $this->assertVerifies(app(SenderKeys::class)->find($sender, 'r1'), 'rsa', 'RS256');
        $this->assertVerifies(app(SenderKeys::class)->find($sender, 'e1'), 'ec', 'ES256');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === self::URI && $request->hasHeader('Accept', 'application/json') && $request->hasHeader('Accept-Encoding', 'identity'));

        $this->travel(SenderKeys::CACHED_FOR)->seconds();
        app(SenderKeys::class)->find($sender, 'r1');
        Http::assertSentCount(2);
    }

    public function test_an_unknown_kid_fetches_the_jwks_again_at_most_once_a_minute_per_sender(): void
    {
        $this->freezeTime();
        $this->published = ['keys' => [self::jwk('rsa', 'one')]];
        $sender = $this->atUri();
        $keys = app(SenderKeys::class);
        $this->assertNotNull($keys->find($sender, 'one'));

        $this->published = ['keys' => [self::jwk('rsa', 'one'), self::jwk('ec', 'two')]];
        $this->assertNull($keys->find($sender, 'two'));
        $this->travel(59)->seconds();
        $this->assertNull($keys->find($sender, 'two'));
        Http::assertSentCount(1);

        $this->travel(1)->seconds();
        $this->assertVerifies($keys->find($sender, 'two'), 'ec', 'ES256');
        Http::assertSentCount(2);

        $this->assertNull($keys->find($sender, 'three'));
        Http::assertSentCount(2);

        // Another sender has a limit of its own.
        $other = app(Senders::class)->save('https://other-vendor.example', ['jwks_uri' => self::URI]);
        $this->assertNotNull($keys->find($other, 'two'));
        Http::assertSentCount(3);
    }

    public function test_outside_local_and_testing_a_jwks_uri_reaching_a_special_use_address_is_refused_before_anything_is_sent(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($listener);
        $port = (int) parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
        // Registered as a public host, which has come to resolve to this machine since.
        $sender = $this->atUri();
        $sender->forceFill(['jwks_uri' => "http://localhost:{$port}/jwks"])->save();
        Http::allowStrayRequests();

        $this->app?->detectEnvironment(fn () => 'production');

        $this->assertRefused($sender, 'a special-use address');
        $connection = stream_socket_accept($listener, 1);
        $this->assertNotFalse($connection, 'curl never connected');
        stream_set_timeout($connection, 1);
        $this->assertSame('', stream_get_contents($connection), 'The request was sent');
    }

    public function test_on_a_real_connection_a_compressed_jwks_is_never_inflated_past_32_kb(): void
    {
        // About a kilobyte as sent, a mebibyte inflated: curl isn't asked to inflate it, so it stays a kilobyte, which isn't JSON.
        $inflated = (string) gzencode(str_repeat(' ', 1 << 20), 9);
        [$server, $port] = $this->answeringOnce(self::rawAnswer('200 OK', $inflated, "Content-Encoding: gzip\r\n"));
        $sizes = [];
        $this->recordBufferedSizes($sizes);
        $sender = $this->atUri();
        $sender->forceFill(['jwks_uri' => "http://127.0.0.1:{$port}/jwks"])->save();

        try {
            app(SenderKeys::class)->find($sender, 'any');
            $this->fail('A compressed JWKS was used');
        } catch (UnusableJwks) {
            // Refused, as it isn't JSON as sent.
        } finally {
            proc_close($server);
        }

        $this->assertSame([strlen($inflated)], $sizes, 'The answer was inflated');
    }

    public function test_a_redirect_is_refused_and_not_followed(): void
    {
        Http::fake(['moved.example/*' => Http::response('', 302, ['Location' => 'https://elsewhere.example/jwks'])]);

        $this->assertRefused($this->atUri('https://moved.example/jwks'), 'it answered 302, not 200');
        Http::assertSentCount(1);
    }

    public function test_a_jwks_over_the_size_limit_is_refused(): void
    {
        $this->published = ['keys' => [self::jwk('rsa', 'r1')], 'padding' => str_repeat('x', SenderKeys::MAX_BYTES)];

        $this->assertRefused($this->atUri(), 'is over '.SenderKeys::MAX_BYTES.' bytes');
    }

    /** @param  array<string, mixed>  $entry */
    #[DataProvider('secrets')]
    public function test_a_fetched_jwks_holding_a_secret_is_refused_whole_and_not_kept(array $entry): void
    {
        $this->published = ['keys' => [self::jwk('rsa', 'r1'), $entry]];
        $sender = $this->atUri();

        $this->assertRefused($sender, 'holds a secret');

        $this->travel(SenderKeys::FETCH_EVERY)->seconds();
        $this->published = ['keys' => [self::jwk('rsa', 'r1')]];
        $this->assertNotNull(app(SenderKeys::class)->find($sender, 'r1'), 'Nothing of the refused JWKS was kept.');
    }

    /** @param  array<string, mixed>  $entry */
    #[DataProvider('secrets')]
    public function test_an_inline_jwks_holding_a_secret_is_refused(array $entry): void
    {
        $sender = new SignalSender;
        $sender->forceFill(['issuer' => 'https://vendor.example', 'jwks' => json_encode(['keys' => [$entry]])]);

        $this->expectException(UnusableJwks::class);
        $this->expectExceptionMessage('holds a secret');

        app(SenderKeys::class)->find($sender, null);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function secrets(): iterable
    {
        yield 'a symmetric key' => [['kty' => 'oct', 'kid' => 'o1', 'k' => Base64Url::encode(random_bytes(32))]];
        yield 'an RSA private key' => [[...self::jwk('rsa', 'p1'), 'd' => Base64Url::encode(random_bytes(256))]];
        yield 'an EC private key' => [[...self::jwk('ec', 'p2'), 'd' => Base64Url::encode(random_bytes(32))]];
        yield 'an RSA key with a prime' => [[...self::jwk('rsa', 'p3'), 'p' => Base64Url::encode(random_bytes(128))]];
    }

    public function test_a_key_for_another_algorithm_curve_or_use_is_skipped(): void
    {
        $sender = $this->inline(['keys' => [
            [...self::jwk('rsa', 'rs512'), 'alg' => 'RS512'],
            [...self::jwk('rsa', 'enc'), 'use' => 'enc'],
            ['kty' => 'EC', 'kid' => 'p384', 'crv' => 'P-384', 'x' => Base64Url::encode(random_bytes(48)), 'y' => Base64Url::encode(random_bytes(48))],
            ['kty' => 'OKP', 'kid' => 'ed', 'crv' => 'Ed25519', 'x' => Base64Url::encode(random_bytes(32))],
            [...self::jwk('rsa', 'rs256'), 'alg' => 'RS256'],
        ]]);

        foreach (['rs512', 'enc', 'p384', 'ed'] as $kid) {
            $this->assertNull(app(SenderKeys::class)->find($sender, $kid), "{$kid} is skipped");
        }

        $this->assertVerifies(app(SenderKeys::class)->find($sender, null), 'rsa', 'RS256');
    }

    /** @param  array<mixed>  $jwks */
    private function inline(array $jwks): SignalSender
    {
        return app(Senders::class)->save('https://vendor.example', ['jwks' => (string) json_encode($jwks)]);
    }

    private function atUri(string $uri = self::URI): SignalSender
    {
        return app(Senders::class)->save('https://vendor.example', ['jwks_uri' => $uri]);
    }

    private function assertRefused(SignalSender $sender, string $because): void
    {
        try {
            app(SenderKeys::class)->find($sender, 'r1');
            $this->fail('The JWKS was used.');
        } catch (UnusableJwks $refusal) {
            $this->assertStringContainsString($because, $refusal->getMessage());
        }
    }

    /** A token signed with the named key pair's private key verifies with the key found, which takes only the algorithm its type has. */
    private function assertVerifies(?Key $key, string $pair, string $algorithm): void
    {
        $this->assertNotNull($key);
        $this->assertSame($algorithm, $key->getAlgorithm());
        $this->assertSame('signed', JWT::decode(JWT::encode(['sub' => 'signed'], self::keyPair($pair)[0], $algorithm), $key)->sub);
    }

    /** @return array<string, string> the named key pair's public JWK, with this kid */
    private static function jwk(string $pair, ?string $kid = null): array
    {
        return [...self::keyPair($pair)[1], ...($kid === null ? [] : ['kid' => $kid])];
    }

    /** @return array{0: string, 1: array<string, string>} made once per run: an RSA or EC P-256 private key, and its public JWK */
    private static function keyPair(string $name): array
    {
        return self::$keyPairs[$name] ??= (function () use ($name) {
            $key = openssl_pkey_new($name === 'rsa'
                ? ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]
                : ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            if ($key === false || ! openssl_pkey_export($key, $pem) || ! is_string($pem) || ! is_array($details = openssl_pkey_get_details($key))) {
                throw new RuntimeException('OpenSSL made no key: '.openssl_error_string());
            }

            return [$pem, $name === 'rsa'
                ? ['kty' => 'RSA', 'n' => Base64Url::encode($details['rsa']['n']), 'e' => Base64Url::encode($details['rsa']['e'])]
                : ['kty' => 'EC', 'crv' => 'P-256', 'x' => Base64Url::encode(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => Base64Url::encode(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT))]];
        })();
    }
}
