<?php

namespace Lanyard\Connect\Tests\Feature;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Lanyard\Connect\Directory;
use Lanyard\Connect\OidcClient;
use Lanyard\Connect\OidcClients;
use Lanyard\Connect\ProviderUnavailable;
use Lanyard\Connect\ProviderUnreachable;
use Lanyard\Connect\Tests\FakeIdp;
use Lanyard\Connect\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * No answer from the provider is read past OidcClient::MAX_BYTES (its
 * directory's past API_MAX_BYTES) or inflated (ASVS 15.3.2), whether or not
 * its size is announced: a hostile provider can't send a gzip bomb as
 * discovery, its keys, a token, userinfo or directory answer. On a real
 * port of this machine, as fakes never reach curl.
 */
class AnswerSizeTest extends TestCase
{
    /** About a kilobyte as sent, a mebibyte inflated. */
    private string $compressed;

    /** @var list<int|null> the size of each answer from the real port as it was buffered */
    private array $sizes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->compressed = (string) gzencode(str_repeat(' ', 1 << 20), 9);
        Http::allowStrayRequests();
        Http::globalMiddleware(fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
            return $handler($request, $options)->then(function (ResponseInterface $response) use ($request) {
                if ($request->getUri()->getHost() === '127.0.0.1') {
                    $this->sizes[] = $response->getBody()->getSize();
                }

                return $response;
            });
        });
    }

    #[Test]
    public function a_compressed_discovery_document_is_never_inflated(): void
    {
        $this->assertNeverInflated(function (string $listener) {
            config(['lanyard-connect.providers.default' => ['issuer' => $listener, 'client_id' => 'a', 'client_secret' => 's']]);

            try {
                app(OidcClients::class)->for()->discovery();
                $this->fail('A compressed discovery document was used');
            } catch (ProviderUnavailable) {
                // It isn't JSON as sent, so it names no issuer.
            }
        });
    }

    /** @return array<string, array{string}> */
    public static function signInEndpoints(): array
    {
        return ['token' => ['token_endpoint'], 'userinfo' => ['userinfo_endpoint']];
    }

    #[Test]
    #[DataProvider('signInEndpoints')]
    public function a_compressed_sign_in_answer_is_never_inflated(string $endpoint): void
    {
        $this->assertNeverInflated(function (string $listener) use ($endpoint) {
            $idp = new FakeIdp;
            $idp->metadata[$endpoint] = "{$listener}/{$endpoint}";

            $this->signIn($idp);

            $this->assertGuest();
        });
    }

    #[Test]
    public function a_compressed_jwks_is_never_inflated(): void
    {
        $this->assertNeverInflated(function (string $listener) {
            $idp = new FakeIdp;
            $idp->metadata['jwks_uri'] = "{$listener}/jwks";

            $this->assertNotSame(200, $this->postLogoutToken($idp->logoutToken())->getStatusCode());
        });
    }

    #[Test]
    public function a_discovery_document_over_the_limit_isnt_read(): void
    {
        [$server, $port] = $this->answeringOnce(self::rawAnswer((string) json_encode([
            'issuer' => 'http://127.0.0.1',
            'padding' => str_repeat('x', OidcClient::MAX_BYTES),
        ])));
        config(['lanyard-connect.providers.default' => ['issuer' => "http://127.0.0.1:{$port}", 'client_id' => 'a', 'client_secret' => 's']]);

        try {
            app(OidcClients::class)->for()->discovery();
            $this->fail('A discovery document over the limit was read');
        } catch (ProviderUnreachable) {
            // curl stopped reading it.
        } finally {
            proc_close($server);
        }

        $this->assertSame([], $this->sizes, 'The answer was read');
    }

    #[Test]
    public function a_discovery_document_over_the_limit_whose_size_isnt_announced_isnt_read(): void
    {
        [$server, $port] = $this->answeringOnce(self::chunkedAnswer((string) json_encode([
            'issuer' => 'http://127.0.0.1',
            'padding' => str_repeat('x', OidcClient::MAX_BYTES),
        ])));
        config(['lanyard-connect.providers.default' => ['issuer' => "http://127.0.0.1:{$port}", 'client_id' => 'a', 'client_secret' => 's']]);

        try {
            app(OidcClients::class)->for()->discovery();
            $this->fail('A discovery document over the limit was read');
        } catch (ProviderUnreachable) {
            // curl stopped reading it.
        } finally {
            proc_close($server);
        }

        $this->assertSame([], $this->sizes, 'The answer was read');
    }

    #[Test]
    public function a_compressed_directory_answer_is_never_inflated(): void
    {
        $this->assertNeverInflated(function (string $listener) {
            $this->directoryAt($listener);

            $this->assertSame([], app(Directory::class)->people(['sub-bob']), 'It isn\'t JSON as sent, so it names nobody.');
        });
    }

    #[Test]
    public function a_directory_answer_over_its_limit_isnt_read(): void
    {
        $people = array_fill(0, intdiv(OidcClient::API_MAX_BYTES, 64) + 1, ['sub' => 'sub-bob', 'name' => str_repeat('x', 40)]);
        [$server, $port] = $this->answeringOnce(self::chunkedAnswer((string) json_encode(['data' => $people])));
        $this->directoryAt("http://127.0.0.1:{$port}");

        try {
            app(Directory::class)->people(['sub-bob']);
            $this->fail('A directory answer over the limit was read');
        } catch (ConnectionException) {
            // curl stopped reading it.
        } finally {
            proc_close($server);
        }

        $this->assertSame([], $this->sizes, 'The answer was read');
    }

    #[Test]
    public function a_token_answer_over_the_limit_isnt_read(): void
    {
        $idp = new FakeIdp;
        [$server, $port] = $this->answeringOnce(self::rawAnswer((string) json_encode([
            'token_type' => 'Bearer', 'access_token' => str_repeat('x', OidcClient::MAX_BYTES), 'id_token' => 'x',
        ])));
        $idp->metadata['token_endpoint'] = "http://127.0.0.1:{$port}/token";

        try {
            $this->signIn($idp);
        } finally {
            proc_close($server);
        }

        $this->assertGuest();
        $this->assertSame([], $this->sizes, 'The answer was read');
    }

    /** @param  Closure(string): void  $use  given the listener's base URL */
    private function assertNeverInflated(Closure $use): void
    {
        [$server, $port] = $this->answeringOnce(self::rawAnswer($this->compressed, "Content-Encoding: gzip\r\n"));

        try {
            $use("http://127.0.0.1:{$port}");
        } finally {
            proc_close($server);
        }

        $this->assertSame([strlen($this->compressed)], $this->sizes, 'The answer was inflated');
    }

    /**
     * A process of its own that reads one request and answers it with these
     * bytes, as they are (as core's AnswersOverTheWire).
     *
     * @return array{resource, int} the process and its port
     */
    private function answeringOnce(string $raw): array
    {
        $server = <<<'PHP'
            $server = stream_socket_server('tcp://127.0.0.1:0');
            echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
            $answer = stream_get_contents(STDIN);
            $client = stream_socket_accept($server, 10);
            stream_set_timeout($client, 10);
            $request = '';
            while (! str_contains($request, "\r\n\r\n") && ! feof($client)) {
                $request .= fread($client, 8192);
            }
            [$head, $body] = explode("\r\n\r\n", $request, 2) + ['', ''];
            $length = preg_match('/^content-length: *(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;
            while (strlen($body) < $length && ! feof($client)) {
                $body .= fread($client, 8192);
            }
            @fwrite($client, $answer);
            fclose($client);
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $server], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $port = (int) fgets($pipes[1]);
        fwrite($pipes[0], $raw);
        fclose($pipes[0]);

        return [$process, $port];
    }

    private static function rawAnswer(string $body, string $headers = ''): string
    {
        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n{$headers}Content-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n{$body}";
    }

    /** As rawAnswer(), with no Content-Length: the body comes in 1 KB chunks, so its size is never announced. */
    private static function chunkedAnswer(string $body): string
    {
        $chunks = implode('', array_map(fn (string $chunk) => dechex(strlen($chunk))."\r\n{$chunk}\r\n", str_split($body, 1024)));

        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n{$chunks}0\r\n\r\n";
    }

    /**
     * A Lanyard provider whose directory API is at this base URL, as its
     * issuer: discovery and its client token are faked, and fetched already,
     * so the only answer from the real port is the directory's.
     */
    private function directoryAt(string $issuer): void
    {
        new FakeIdp(issuer: $issuer, config: ['profile' => 'lanyard', 'directory' => ['path' => '/api/people', 'cache_ttl' => 60]]);
        app(OidcClients::class)->for()->clientToken();
        $this->sizes = [];
    }
}
